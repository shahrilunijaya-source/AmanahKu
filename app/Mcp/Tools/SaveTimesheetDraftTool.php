<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PreviewsWrites;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Timesheet;
use App\Models\TimesheetCategory;
use App\Models\TimesheetDay;
use App\Models\WorkItem;
use App\Services\FeatureManager;
use App\Support\ApiCaller;
use App\Tenancy\CurrentTenant;
use App\Timesheet\BoardSuggestions;
use App\Timesheet\DayRules;
use App\Timesheet\WeekWriter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Preview-only: saves a change to one or more days of the caller's OWN
 * timesheet week as a draft, through WeekWriter — the exact pipeline
 * TimesheetController::store() uses. Never submits (submit_now is not a
 * thing this tool does), and only ever touches a draft — a submitted week
 * is refused, same as the browser.
 *
 * Board-first, like the capture screen: a row names a board card
 * (work_item_id), not a category/project pair. The card carries its own
 * effort type and project (set once, in the board drawer), and this tool
 * derives both server-side from the card rather than trusting them from the
 * caller — see resolveCardEntries(). A card the caller does not own or
 * participate in is refused rather than guessed at. A card with no effort
 * type set on the board yet takes the row's own category_id instead — the
 * capture overlay's fallback, landing on the entry and never the card.
 *
 * The preview always renders the FULL resulting week, day by day, after the
 * change is merged with whatever is already saved (WeekWriter::mergePartialIntoExisting())
 * and then run through the exact same WeekWriter::resolveWeek() pipeline
 * save() persists — locked-day filtering, the in-week date check, normalisation
 * and all — so the preview can never show a week that confirm then refuses or
 * silently stores differently. Days not mentioned in `entries` are shown
 * exactly as they are stored today; a day that IS mentioned gets its rows
 * ADDED to (not replaced by) whatever was already saved for that day — see
 * mergePartialIntoExisting() — since this tool is called once per project
 * folder, and each call only knows about its own project. Each row in
 * `changes.resulting_week` is tagged so the model can tell what was already
 * stored from what this call added. A typed row a locked day overrides is
 * dropped from the resulting week, same as save() would drop it, and named
 * in `changes.dropped` so the model can tell the user which days were
 * overridden and why.
 *
 * A merge that would push a day over its capacity (WeekWriter::DayCapacity,
 * 100% normally, 50% on the TOT Saturday) is refused outright at preview,
 * and re-checked at confirm since the stored week can change inside the
 * token's 10-minute TTL.
 */
#[Name('save_timesheet_draft')]
#[IsReadOnly]
#[Description("Preview saving a change to one or more days of YOUR OWN timesheet week, as a draft. Each row names a board card (work_item_id) — the card's own effort type and project are used, they are not picked here; only when the card has NO effort type set on the board does the row's own category_id fill in for it (timesheet_options lists the ids), landing on the entry without touching the card. Unmentioned days keep whatever is already saved. A mentioned day gets its rows ADDED to whatever is already saved for that day — this tool merges, it never wipes the week or a day. Re-saving the same card on the same day updates that line rather than duplicating it; two different cards on the same day (even the same project) both survive. To deliberately remove a line you did not just send (e.g. correcting a day that was wrongly split across two cards), pass its date in replace_days to fully replace that day instead of merging into it. A card that is not yours is refused; so is a row where neither the card nor the row supplies an effort type. A card the screen prefills that you did not work on that day can be struck off with dismiss (the screen's ×, restorable there) — it matters most for a prefilled card with no category, the kind of empty line that blocks Submit on the screen; entries may be left out when a call only strikes lines off a week that already has a saved timesheet. A day pushed over its capacity (100%, or 50% on the first Saturday of the month) is refused. Only works on a draft week (a submitted week is refused). Never submits. Requires timesheets:write. Returns a summary and a confirm_token, with the FULL resulting week shown day by day — nothing is saved until confirm_write is called.")]
class SaveTimesheetDraftTool extends Tool
{
    use PreviewsWrites;

    /** Built at most once per request by categoryMenu(). */
    private ?string $categoryMenu = null;

    public function __construct(private WeekWriter $weekWriter, private DayRules $dayRules) {}

    public function handle(Request $request): Response
    {
        $httpRequest = request();

        if (! ApiCaller::can($httpRequest, 'timesheets:write')) {
            return Response::error('This token lacks the timesheets:write scope.');
        }

        $employee = ApiCaller::employee($httpRequest);
        if (! $employee) {
            return Response::error('No employee profile in this workspace.');
        }

        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            'week_start' => ['required', 'date'],
            'entries' => ['array', 'required_without:dismiss'],
            'entries.*.entry_date' => ['required', 'date'],
            'entries.*.work_item_id' => ['required', 'integer'],
            // Fallback only — resolveCardEntries() ignores it whenever the card carries
            // its own effort type, and validates it there (not here) so a stray value on
            // a row that never needs it stays harmless, as it always was.
            'entries.*.category_id' => ['nullable', 'integer'],
            'entries.*.sub_pillar_id' => ['nullable', 'integer', Rule::exists('sub_pillars', 'id')->where('tenant_id', $tid)],
            'entries.*.percentage' => ['required', 'numeric', 'min:0', 'max:100'],
            'entries.*.description' => ['nullable', 'string', 'max:10000'],
            'replace_days' => ['array'],
            'replace_days.*' => ['date'],
            'dismiss' => ['array'],
            'dismiss.*.entry_date' => ['required', 'date_format:Y-m-d'],
            'dismiss.*.work_item_id' => ['required', 'integer'],
        ]);
        $data['entries'] ??= [];
        $data['dismiss'] ??= [];

        $weekStart = Carbon::parse($data['week_start']);
        if (! $weekStart->isMonday()) {
            return Response::error("week_start must be a Monday; {$weekStart->toDateString()} is a {$weekStart->format('l')}.");
        }

        $existing = Timesheet::where('employee_id', $employee->id)->where('week_start', $weekStart)->first();
        if ($existing && $existing->status !== 'draft') {
            return Response::error('This week has already been submitted and cannot be edited.');
        }

        $replaceDays = $data['replace_days'] ?? [];

        // Every row names a card, not a typed category/project pair — the category
        // and project are derived from the card here, not trusted from the caller.
        // Refused early (ownership, missing effort type) so the model gets a message
        // pointing at the board rather than a raw validation exception further down
        // the pipeline.
        $resolved = $this->guarded(fn () => ['entries' => $this->resolveCardEntries($data['entries'], $employee)]);
        if (isset($resolved['error'])) {
            return Response::error($resolved['error']);
        }
        $entries = $resolved['entries'];

        // Striking lines off a week nothing is saved for would create an empty sheet,
        // and a sheet's creation day starts the backdate window (DayRules::windowApplies)
        // — a model tidying several unfilled past weeks would freeze every one of them.
        if ($existing === null && $data['entries'] === [] && $data['dismiss'] !== []) {
            return Response::error("Nothing is saved for the week of {$weekStart->toDateString()} yet — send that week's entries in the same call as dismiss.");
        }

        // Refused before anything else runs — a day pushed over capacity is not
        // a "resulting week that happens to look wrong", it is a request that
        // must not be previewed as if it were fine.
        $capCheck = $this->guarded(function () use ($employee, $weekStart, $entries, $replaceDays) {
            $this->weekWriter->assertMergeWithinCapacity($employee, $weekStart, $entries, $replaceDays);

            return ['ok' => true];
        });
        if (isset($capCheck['error'])) {
            return Response::error($capCheck['error']);
        }

        $existingKeys = array_map(
            fn (array $row) => WeekWriter::lineKey($row),
            $this->weekWriter->existingUserEntries($employee, $weekStart),
        );
        $existingKeys = array_flip($existingKeys);

        $merged = $this->weekWriter->mergePartialIntoExisting($employee, $weekStart, $entries, $replaceDays);

        $struck = $this->guarded(fn () => ['days' => $this->resolveDismissals($data['dismiss'], $employee, $weekStart->toDateString(), $existing, $merged)]);
        if (isset($struck['error'])) {
            return Response::error($struck['error']);
        }
        $struckOff = $struck['days'];

        // resolveWeek() is the exact same pipeline save() runs (locked-day filtering,
        // the in-week date check, normalisation, the locked-row merge), so the preview
        // can never render a week that confirm then refuses or stores differently.
        $result = $this->guarded(fn () => $this->weekWriter->resolveWeek($employee, $weekStart, $merged));
        if (isset($result['error'])) {
            return Response::error($result['error']);
        }
        $resulting = $result['entries'];

        $payload = [
            'employee_id' => $employee->id,
            'week_start' => $weekStart->toDateString(),
            'week_label' => $existing?->week_label,
            // The RAW, un-derived rows the caller sent (still just work_item_id +
            // percentage + sub_pillar_id + description + entry_date) — applyConfirmed()
            // re-runs resolveCardEntries() against these rather than trusting the
            // category/project this preview derived, the same reasoning
            // assertMergeWithinCapacity()'s re-check already uses: the token can sit for
            // up to ten minutes, long enough for the card's effort type or ownership to
            // have changed on the board in between.
            'partial_entries' => $data['entries'],
            'replace_days' => $replaceDays,
            // Raw too, and re-resolved at confirm for the same reason as the rows.
            'dismiss' => $data['dismiss'],
        ];

        $struckCount = array_sum(array_map('count', $struckOff));

        return $this->preview(
            $httpRequest,
            $payload,
            'Save '.$weekStart->toDateString().' as a draft — resulting week has '.count($resulting).' '.(count($resulting) === 1 ? 'entry' : 'entries').' across '.count($this->byDate($resulting)).' day(s).'
                .($struckCount > 0 ? ' Strikes off '.$struckCount.' prefilled '.($struckCount === 1 ? 'line' : 'lines').' on the timesheet screen (restorable there).' : ''),
            [
                'week_start' => $weekStart->toDateString(),
                'resulting_week' => $this->renderByDate($resulting, $tid, $existingKeys),
                'dropped' => $this->renderDropped($result['dropped'], $tid),
                'struck_off' => array_map('array_values', $struckOff),
            ],
        );
    }

    /**
     * @return array{error: string}|array{ok: true, status: string}
     */
    public function applyConfirmed(array $payload, HttpRequest $httpRequest, int $tenantId): array
    {
        return $this->guarded(function () use ($payload, $httpRequest) {
            $employee = ApiCaller::employee($httpRequest);
            abort_unless($employee !== null, 403, 'No employee profile in this workspace.');
            abort_unless($employee->id === $payload['employee_id'], 403, 'You can only save your own timesheet.');

            $weekStart = $payload['week_start'];

            // The week can be submitted while the token sits; preview's refusal must hold here too.
            $timesheet = Timesheet::where('employee_id', $employee->id)->forWeek($weekStart)->first();
            abort_if($timesheet !== null && $timesheet->status !== 'draft', 422, 'This week has already been submitted and cannot be edited.');

            $entries = $this->resolveCardEntries($payload['partial_entries'], $employee);
            $replaceDays = $payload['replace_days'] ?? [];

            // Re-checked against whatever is stored right now, not trusted from the
            // preview: the confirm_token can sit for up to ten minutes, long enough
            // for another save (from this tool, another project folder, or the
            // browser) to have changed the day in between.
            $this->weekWriter->assertMergeWithinCapacity($employee, $weekStart, $entries, $replaceDays);

            $merged = $this->weekWriter->mergePartialIntoExisting($employee, $weekStart, $entries, $replaceDays);

            // Merged onto what is struck off NOW, not at preview: the browser may have
            // struck off or restored a line while the token sat. Null leaves the column
            // alone when this call strikes nothing off — see WeekWriter::save().
            $struckOff = $this->resolveDismissals($payload['dismiss'] ?? [], $employee, $weekStart, $timesheet, $merged);
            $dismissed = null;
            if ($struckOff !== []) {
                $dismissed = $timesheet->dismissed_suggestions ?? [];
                foreach ($struckOff as $iso => $cards) {
                    $dismissed[$iso] = array_values(array_unique([...($dismissed[$iso] ?? []), ...array_keys($cards)]));
                }
                ksort($dismissed);
            }

            $result = $this->weekWriter->save(
                $employee,
                $weekStart,
                $merged,
                $payload['week_label'],
                false,
                $dismissed,
            );

            AuditLog::record('Saved timesheet draft'.$this->keySuffix($httpRequest), $weekStart.' · '.count($result['entries']).' entries');

            return ['ok' => true, 'status' => $result['timesheet']->status, 'entries' => count($result['entries'])];
        });
    }

    /**
     * Turn the caller's card-first rows into the category/project/sub-pillar shape
     * WeekWriter expects, deriving category and project from each card rather than
     * trusting them from the request — the identifying line under board-first IS the
     * card, so there is nothing else here worth validating against a stray value.
     *
     * Ownership check: a card the caller does not own or participate in is refused
     * here with a plain message, the same membership rule BoardSuggestions applies —
     * WeekWriter::resolveWeek() enforces this too on the merged week, but that runs
     * later in the pipeline and would only produce a raw "that task is not yours"
     * validation exception rather than pointing the model at the actual problem row.
     *
     * A card whose timesheet_category_id is null has not answered the board's question
     * — but the capture screen does not dead-end there: its row overlay asks the
     * staffer instead, and the choice lands on the entry, never the card (see
     * BoardSuggestions::categoryFor()). The row's own category_id is that overlay's
     * MCP twin: used ONLY when the card carries no effort type of its own — a card
     * that HAS answered always wins, so a stray category_id cannot re-cost a card
     * someone already booked — and validated only when actually used, so a stray
     * value on a row that never needs it stays harmless. A row where neither the
     * card nor the caller supplies one is still refused rather than defaulted to
     * Others: filing an unanswered card under the one bucket the director reads as
     * overhead would quietly cost it as something nobody chose.
     *
     * A card carrying (or falling back to) a category that DOES require a project
     * (Development, Maintenance, ...) but has no project of its own is refused the
     * same way: normaliseEntries() would otherwise throw "Choose a project for X", a
     * message that names a field this tool does not accept — there is nowhere for the
     * caller to put an answer. That fix stays on the board: a project_id is an
     * identity this tool must not invent.
     *
     * @param  array<int, array{entry_date:string, work_item_id:int, percentage:float|int|string, category_id?:?int, sub_pillar_id?:?int, description?:?string}>  $rawEntries
     * @return array<int, array{entry_date:string, category_id:int, project_id:?int, sub_pillar_id:?int, percentage:float|int|string, description:?string, work_item_id:int}>
     */
    /**
     * The categories a row may name, inline in the refusal that needs them, so a
     * caller learns the ids from the error itself instead of spending a round trip
     * on timesheet_options to find out. Mirrors that tool's own list exactly —
     * same active filter, same order, same leave-module exclusions — because two
     * lists that can disagree eventually will.
     *
     * Memoised: several rows can hit the same refusal, and the list cannot change
     * mid-request.
     */
    private function categoryMenu(): string
    {
        if ($this->categoryMenu !== null) {
            return $this->categoryMenu;
        }

        $leaveModuleOn = app(FeatureManager::class)->enabled(app(CurrentTenant::class)->get(), 'module.leave');

        return $this->categoryMenu = TimesheetCategory::where('is_active', true)->orderBy('sort')->orderBy('name')->get()
            ->reject(fn (TimesheetCategory $c) => $leaveModuleOn && in_array($c->name, ['On Leave', 'Public Holiday'], true))
            // Flagged, because a category that needs a project is no use on a card that
            // has none — that row is refused a second time, one step further along.
            ->map(fn (TimesheetCategory $c) => $c->id.' '.$c->name.($c->requires_project ? ' (needs a project)' : ''))
            ->join(', ');
    }

    private function resolveCardEntries(array $rawEntries, Employee $employee): array
    {
        $cardIds = collect($rawEntries)->pluck('work_item_id')->map(fn ($id) => (int) $id)->unique();

        /** @var Collection<int, WorkItem> $cards */
        $cards = WorkItem::query()
            ->whereIn('id', $cardIds)
            ->where(fn ($q) => $q->where('employee_id', $employee->id)
                ->orWhereHas('participants', fn ($p) => $p->where('employees.id', $employee->id)))
            ->get(['id', 'title', 'project_id', 'timesheet_category_id'])
            ->keyBy(fn (WorkItem $c) => (int) $c->id);

        // Every offending row, not the first — the same reasoning
        // WeekWriter::assertDatesInWindow() and assertNoBlankLines() spell out. A
        // developer drafting a week from a project folder can easily be holding three
        // cards nobody has given an effort type; reporting one at a time costs them
        // three trips to the board and three retries to learn what a single message
        // could have told them. Deduplicated at throw time: the same card logged on
        // two days earns its message once.
        $problems = [];

        foreach ($cardIds as $id) {
            if (! $cards->has($id)) {
                $problems[] = "Card id {$id} is not yours to log time against.";
            }
        }

        $cardCategories = app(BoardSuggestions::class)->categoryFor($cards);

        // The effort type each ROW is costed as: the card's own answer when it has
        // one, else the row's fallback. Per row, not per card — two rows naming the
        // same unanswered card may disagree, and each is judged on what it sent.
        $rowCategories = [];
        foreach ($rawEntries as $i => $e) {
            $id = (int) $e['work_item_id'];
            $rowCategories[$i] = $cards->has($id)
                ? ($cardCategories[$id] ?? (isset($e['category_id']) ? (int) $e['category_id'] : null))
                : null;
        }

        // Tenant-scoped via BelongsToTenant, so a category_id from another workspace
        // simply fails to resolve and is refused below like any other unknown id.
        $categoryModels = TimesheetCategory::whereIn('id', collect($rowCategories)->filter()->unique())->get()->keyBy('id');

        foreach ($rawEntries as $i => $e) {
            $id = (int) $e['work_item_id'];

            if (! $cards->has($id)) {
                continue;
            }

            $card = $cards[$id];
            $categoryId = $rowCategories[$i];

            if ($categoryId === null) {
                $problems[] = "'{$card->title}' has no category set — pass the row a category_id and try saving this again. Choose from: ".$this->categoryMenu().'. (Setting it on the card in the board works too, and then every row from that card inherits it.)';

                continue;
            }

            $category = $categoryModels->get($categoryId);

            if (! $category) {
                $problems[] = "category_id {$categoryId} is not one of this workspace's timesheet categories. Choose from: ".$this->categoryMenu().'.';

                continue;
            }

            if ($category->requires_project && ! $card->project_id) {
                $problems[] = "'{$card->title}' is booked to {$category->name}, which needs a project — set one on the card in the board first, then try saving this again.";
            }
        }

        if ($problems !== []) {
            throw ValidationException::withMessages(['entries' => array_values(array_unique($problems))]);
        }

        $out = [];
        foreach ($rawEntries as $i => $e) {
            $card = $cards[(int) $e['work_item_id']];

            $out[] = [
                'entry_date' => $e['entry_date'],
                'category_id' => $rowCategories[$i],
                'project_id' => $card->project_id ? (int) $card->project_id : null,
                'sub_pillar_id' => $e['sub_pillar_id'] ?? null,
                'percentage' => $e['percentage'],
                'description' => $e['description'] ?? null,
                'work_item_id' => (int) $card->id,
            ];
        }

        return $out;
    }

    /**
     * The prefilled lines this call strikes off — the capture screen's × — as
     * date => [card id => title]. A struck-off card is kept off the grid and so off
     * the cost report, which makes it a claim like a logged row: refused for a card
     * the caller neither owns nor participates in (BoardSuggestions' membership rule).
     * Refused too on any day the screen's × is not offered — outside the week, not a
     * working day, not yet happened, or frozen the way WeekWriter::save() freezes it
     * (submitted/approved, or past the backdate window without an unlock): the
     * browser's next save keeps editable days' dismissals only and would quietly undo
     * it. And refused for a card logged that day: on the screen × deletes that line,
     * so a card both logged and struck off is a state the screen cannot show.
     * Refused rather than silently dropped the way TimesheetController::cleanDismissed()
     * does, since a model needs to be told.
     *
     * @param  array<int, array{entry_date:string, work_item_id:int|string}>  $rows
     * @param  array<int, array<string, mixed>>  $merged  the week's rows after this call's merge
     * @return array<string, array<int, string>>
     */
    private function resolveDismissals(array $rows, Employee $employee, string $weekStart, ?Timesheet $timesheet, array $merged): array
    {
        if ($rows === []) {
            return [];
        }

        $start = Carbon::parse($weekStart)->startOfDay();
        $today = Carbon::now()->startOfDay();
        $workingDays = array_flip($this->dayRules->weekWorkingDays($start));
        $windowApplies = $this->dayRules->windowApplies($timesheet, $today);
        $earliestEditable = $this->dayRules->earliestEditable($today);
        $days = $timesheet === null ? collect() : $timesheet->days()->get()->keyBy(fn (TimesheetDay $d) => $d->entry_date->toDateString());

        $logged = [];
        foreach ($merged as $row) {
            if (! empty($row['work_item_id'])) {
                $logged[Carbon::parse($row['entry_date'])->toDateString()][(int) $row['work_item_id']] = true;
            }
        }

        $titles = WorkItem::query()
            ->whereIn('id', collect($rows)->pluck('work_item_id')->map(fn ($id) => (int) $id)->unique())
            ->where(fn ($q) => $q->where('employee_id', $employee->id)
                ->orWhereHas('participants', fn ($p) => $p->where('employees.id', $employee->id)))
            ->pluck('title', 'id');

        $problems = [];
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['work_item_id'];
            $date = Carbon::parse($row['entry_date'])->startOfDay();

            $iso = $date->toDateString();
            $day = $days->get($iso);

            if (! $titles->has($id)) {
                $problems[] = "Card id {$id} is not yours to strike off.";
            } elseif (! isset($workingDays[$iso]) || $date->gt($today)) {
                $problems[] = "{$iso} is not a working day of the week of {$start->toDateString()} that has happened yet.";
            } elseif ($day !== null && $day->isLockedForStaff()) {
                $problems[] = $date->format('D, j M').' is submitted and locked — ask your manager to return it for correction.';
            } elseif ($windowApplies && $date->lt($earliestEditable) && ($day === null || $day->unlocked_at === null)) {
                $problems[] = $date->format('D, j M').' is more than '.((int) config('manday.edit_window_working_days', 3)).' working days back — ask your manager to unlock it.';
            } elseif (isset($logged[$iso][$id])) {
                $problems[] = "'{$titles[$id]}' is logged on {$iso} — drop or replace that line instead of striking it off.";
            } else {
                $out[$iso][$id] = $titles[$id];
            }
        }

        if ($problems !== []) {
            throw ValidationException::withMessages(['dismiss' => array_values(array_unique($problems))]);
        }

        ksort($out);

        return $out;
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function byDate(array $entries): array
    {
        $byDate = [];
        foreach ($entries as $e) {
            $byDate[$e['entry_date']][] = $e;
        }
        ksort($byDate);

        return $byDate;
    }

    /**
     * Human-readable day-by-day rendering of the resulting week, for the preview.
     * Each row is tagged so the model can point out a day that GAINED rows rather
     * than one that merely changed — the whole point of a merge preview is making
     * that distinction obvious, since the split-day bug this tool exists to avoid
     * looked exactly like an ordinary, silent, one-line change.
     *
     * Carries the card TITLE alongside category and project: under board-first most
     * cards on one project share a category, so category/project no longer tell two
     * cards apart on their own — the title is what makes a day with two lines
     * reviewable by a human.
     *
     * @param  array<string, int>  $existingKeys  WeekWriter::lineKey() => (irrelevant), for
     *                                            every row that was ALREADY stored (source=null) before this call, so a row
     *                                            can be told apart from one this call added or corrected
     */
    private function renderByDate(array $entries, int $tenantId, array $existingKeys): array
    {
        $categories = TimesheetCategory::whereIn('id', collect($entries)->pluck('category_id')->filter()->unique())->get()->keyBy('id');
        $projects = Project::whereIn('id', collect($entries)->pluck('project_id')->filter()->unique())->get()->keyBy('id');
        $titles = WorkItem::whereIn('id', collect($entries)->pluck('work_item_id')->filter()->unique())->pluck('title', 'id');

        $out = [];
        foreach ($this->byDate($entries) as $date => $rows) {
            $out[$date] = array_map(fn (array $e) => [
                'card' => ($e['work_item_id'] ?? null) ? $titles->get($e['work_item_id']) : null,
                'category' => $categories->get($e['category_id'])?->name,
                // project_id is an OPTIONAL schema key — some categories don't take a
                // project, so a normal caller is entitled to omit it entirely rather
                // than send null.
                'project' => ($e['project_id'] ?? null) ? $projects->get($e['project_id'])?->name : null,
                'percentage' => (float) $e['percentage'],
                'description' => $e['description'] ?? null,
                'status' => isset($e['source'])
                    ? 'locked (holiday/leave, generated)'
                    : (isset($existingKeys[WeekWriter::lineKey($e)]) ? 'already stored' : 'added by this change'),
            ], $rows);
        }

        return $out;
    }

    /**
     * The typed rows a whole-day approved leave overrode, for the preview to say why the
     * resulting week differs from what was submitted — see WeekWriter::resolveWeek(). A
     * public holiday no longer drops typed rows (see LockedDays::keepsTypedRows()), so this
     * is whole-day leave only now. These are raw, un-normalised rows straight from the
     * request, same as $entries in renderByDate() before normalisation.
     *
     * @param  array<int, array<string, mixed>>  $dropped
     * @return array<int, array<string, mixed>>
     */
    private function renderDropped(array $dropped, int $tenantId): array
    {
        if ($dropped === []) {
            return [];
        }

        $categories = TimesheetCategory::whereIn('id', collect($dropped)->pluck('category_id')->filter()->unique())->get()->keyBy('id');
        $projects = Project::whereIn('id', collect($dropped)->pluck('project_id')->filter()->unique())->get()->keyBy('id');
        $titles = WorkItem::whereIn('id', collect($dropped)->pluck('work_item_id')->filter()->unique())->pluck('title', 'id');

        return array_values(array_map(fn (array $e) => [
            'entry_date' => Carbon::parse($e['entry_date'])->toDateString(),
            'card' => ($e['work_item_id'] ?? null) ? $titles->get($e['work_item_id']) : null,
            'category' => $categories->get($e['category_id'])?->name,
            'project' => ($e['project_id'] ?? null) ? $projects->get($e['project_id'])?->name : null,
            'percentage' => (float) $e['percentage'],
            'reason' => 'Overridden by a whole-day approved leave.',
        ], $dropped));
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'week_start' => $schema->string()->description('The Monday that starts the week, YYYY-MM-DD.')->required(),
            'entries' => $schema->array()->items($schema->object([
                'entry_date' => $schema->string(),
                'work_item_id' => $schema->integer(),
                'category_id' => $schema->integer(),
                'sub_pillar_id' => $schema->integer(),
                'percentage' => $schema->number(),
                'description' => $schema->string(),
            ]))->description('The changed day(s) only. Each row names a board card (work_item_id) — its category and project are read off the card, not supplied here; category_id is a fallback used ONLY when the card has no effort type set on the board (timesheet_options lists the ids), and is ignored whenever the card carries its own. Any day not mentioned here keeps whatever is already saved for that day. A day that IS mentioned gets these rows ADDED to what is already saved for it — re-sending the same card on the same day updates that line, a different card is kept alongside it. May be left out when the call only strikes lines off with dismiss, on a week that already has a saved timesheet.'),
            'replace_days' => $schema->array()->items($schema->string())->description('Dates (YYYY-MM-DD, must also appear in entries) whose stored rows should be fully REPLACED rather than merged into — the only way to remove a line this call did not itself send, e.g. correcting a day that was wrongly split across two cards.'),
            'dismiss' => $schema->array()->items($schema->object([
                'entry_date' => $schema->string(),
                'work_item_id' => $schema->integer(),
            ]))->description('Prefilled lines to strike off: a card timesheet_week lists in `suggested` for a day you did not work on it. The same as × on the timesheet screen, and restorable there. Added to whatever is already struck off. Only your own cards, never a card logged that day, and only days the screen still lets you edit (a working day of this week that has happened, not submitted, not past the backdate window).'),
        ];
    }
}
