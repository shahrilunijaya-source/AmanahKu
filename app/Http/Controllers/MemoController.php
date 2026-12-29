<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Memo;
use App\Models\MemoAttachment;
use App\Models\MemoRead;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Memos from HR to all staff, sent in the app so nobody has to be emailed. The pages
 * themselves are rendered by AppController (list, one memo, write, edit); this holds their
 * data and every action. See App\Models\Memo for who a memo is for and what a stamp means.
 */
class MemoController extends Controller
{
    public const MANAGE_ROLES = ['management', 'hr'];

    private const DISK = 'local';

    // ── Pages ─────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function screenData(Request $request, ?Employee $employee): array
    {
        $canManage = $this->hasTenantRole($request, self::MANAGE_ROLES);

        // ponytail: every memo on one page, folded after eight. Page it if a company ever
        // sends hundreds.
        $memos = Memo::withCount('attachments')
            ->with($canManage ? 'reads' : ['reads' => fn ($q) => $q->where('employee_id', $employee?->id)])
            ->latest()->latest('id')->get();

        return [
            'memos' => $memos,
            'memoCanManage' => $canManage,
            'memoWaiting' => $employee ? Memo::waitingFor($employee)->pluck('id') : collect(),
            'memoTally' => $canManage ? $this->tally($memos) : collect(),
        ];
    }

    /** Opening the page is what marks a plain memo as read. @return array<string, mixed> */
    public function show(Request $request, Memo $memo, ?Employee $employee): array
    {
        $this->assertTenant($memo);
        $canManage = $this->hasTenantRole($request, self::MANAGE_ROLES);
        $isMine = $employee !== null && $memo->isFor($employee);

        if ($isMine) {
            MemoRead::firstOrCreate(['memo_id' => $memo->id, 'employee_id' => $employee->id, 'version' => $memo->version]);
        }
        if ($employee?->user_id) {
            $this->bellRows($memo)->where('user_id', $employee->user_id)
                ->whereNull('read_at')->update(['read_at' => now()]);
        }

        $memo->load(['attachments', 'author', 'reads']);
        $people = $memo->recipientsFrom(Memo::roster());
        [$done, $waiting] = $people->partition(fn (Employee $e): bool => $memo->isDoneBy($e));

        return [
            'memo' => $memo,
            'memoCanManage' => $canManage,
            'memoIsMine' => $isMine,
            'memoMyRead' => $isMine ? $memo->doneRead($employee) : null,
            'memoPeopleCount' => $people->count(),
            'memoDone' => $canManage ? $done->values() : collect(),
            'memoNotYet' => $canManage ? $waiting->values() : collect(),
        ];
    }

    /** Data for the writing page, blank or filled with the memo being edited. @return array<string, mixed> */
    public function form(Request $request, ?Memo $memo, ?Employee $employee): array
    {
        $this->authorizeTenantRole($request, self::MANAGE_ROLES);
        abort_unless($employee !== null, 403, 'No employee profile in this workspace.');

        if ($memo) {
            $this->assertTenant($memo);
            $memo->load(['attachments', 'author', 'reads']);
        }
        $people = ($memo ?? new Memo(['employee_id' => $employee->id, 'needs_stamp' => true]))->recipientsFrom(Memo::roster());

        return [
            'memo' => $memo,
            'memoAuthor' => $memo ? $memo->author : $employee,
            'memoPeopleCount' => $people->count(),
            'memoStampCount' => $memo ? $this->stampers($memo)->count() : 0,
        ];
    }

    // ── Actions ───────────────────────────────────────────────────────

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::MANAGE_ROLES);
        $employee = $request->attributes->get('employee');
        abort_unless($employee, 403, 'No employee profile in this workspace.');

        $data = $this->validated($request);

        $memo = DB::transaction(function () use ($request, $data, $employee): Memo {
            $memo = Memo::create($data + ['employee_id' => $employee->id]);
            $this->addFiles($request, $memo);

            return $memo;
        });

        $people = $memo->recipientsFrom(Memo::roster());
        $this->notify($people, $memo, 'New memo: '.$memo->title);

        return redirect()->route('app.screen', 'memos')->with('ok', "Memo sent to {$people->count()} staff.");
    }

    /**
     * Any change to the wording or the documents starts a new version, so a stamp always
     * belongs to exactly what was read. People whose stamp stops counting are told, and so is
     * everyone still waiting when the memo starts to need a stamp. A plain memo stays quiet.
     */
    public function update(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::MANAGE_ROLES);
        $this->assertTenant($memo);

        $removing = $memo->attachments()->whereIn('id', (array) $request->input('remove_files', []))->get();
        $data = $this->validated($request, $memo->attachments()->count() - $removing->count());
        $stampers = $this->stampers($memo);

        DB::transaction(function () use ($request, $memo, $data, $removing): void {
            $memo->fill($data);
            if ($memo->isDirty(['title', 'body']) || $removing->isNotEmpty() || $request->hasFile('files')) {
                $memo->version++;
            }
            $memo->save();
            $removing->each(fn (MemoAttachment $file) => $file->delete());
            $this->addFiles($request, $memo);
        });

        foreach ($removing as $file) {
            AuditLog::record('Removed memo document', $memo->title.' · '.$file->name);
        }

        if ($memo->needs_stamp && $memo->wasChanged('needs_stamp')) {
            $this->notify($this->waitingPeople($memo), $memo, 'Please stamp this memo: '.$memo->title);
        } elseif ($memo->needs_stamp && $memo->wasChanged('version')) {
            $this->notify($stampers, $memo, 'Memo changed, please stamp it again: '.$memo->title);
        }

        return redirect()->route('memos.show', $memo)->with('ok', 'Changes saved.');
    }

    /** Hides the memo from everyone. The row, the files and the stamps all stay. */
    public function destroy(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::MANAGE_ROLES);
        $this->assertTenant($memo);

        $memo->delete();
        // The bell would otherwise keep leading to a page that no longer opens.
        $this->bellRows($memo)->whereNull('read_at')->update(['read_at' => now()]);
        $this->bellRows($memo)->update(['url' => route('app.screen', 'memos')]);

        return redirect()->route('app.screen', 'memos')->with('ok', 'Memo deleted.');
    }

    /** `version` is the one on the page they read, so a page left open cannot stamp newer wording. */
    public function stamp(Request $request, Memo $memo): RedirectResponse
    {
        $this->assertTenant($memo);
        $employee = $request->attributes->get('employee');
        abort_unless($employee, 403);
        abort_unless($memo->needs_stamp && $memo->isFor($employee), 404);

        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        if ($version !== $memo->version) {
            return redirect()->route('memos.show', $memo)
                ->withErrors(['version' => 'HR changed this memo while you were reading. Please read it again before you stamp it.']);
        }

        $read = MemoRead::firstOrCreate(['memo_id' => $memo->id, 'employee_id' => $employee->id, 'version' => $version]);
        if ($read->stamped_at === null) {
            $read->update(['stamped_at' => now()]);
        }

        return redirect()->to(route('memos.show', $memo).'#cop')->with('memo_stamped', true);
    }

    /** One bell a day at most to the people who still have not read or stamped it. */
    public function remind(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::MANAGE_ROLES);
        $this->assertTenant($memo);

        if ($memo->reminded_at?->isToday()) {
            return back()->with('ok', 'A reminder was already sent today.');
        }

        $people = $this->waitingPeople($memo);
        $memo->update(['reminded_at' => now()]);
        $this->notify($people, $memo, 'Reminder, please read this memo: '.$memo->title, 'memo-remind-'.$memo->id.'-'.now()->toDateString());
        AuditLog::record('Sent memo reminder', $memo->title);

        return back()->with('ok', "Reminder sent to {$people->count()} staff.");
    }

    /** Everyone in the company may open a memo's documents; a deleted memo or file is gone. */
    public function attachment(MemoAttachment $memoAttachment): StreamedResponse
    {
        abort_unless($memoAttachment->tenant_id === app(CurrentTenant::class)->id(), 404);
        abort_unless($memoAttachment->memo && Storage::disk(self::DISK)->exists($memoAttachment->path), 404);

        return Storage::disk(self::DISK)->response($memoAttachment->path, $memoAttachment->name);
    }

    // ── Helpers ───────────────────────────────────────────────────────

    private function assertTenant(Memo $memo): void
    {
        abort_unless($memo->tenant_id === app(CurrentTenant::class)->id(), 404);
    }

    /**
     * @param  int  $kept  documents that stay on the memo when it is being edited
     * @return array{title: string, body: ?string, needs_stamp: bool}
     */
    private function validated(Request $request, int $kept = 0): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:8000'],
            'needs_stamp' => ['nullable', 'boolean'],
            'files' => ['nullable', 'array', 'max:'.(Memo::MAX_FILES - $kept)],
            'files.*' => ['file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:8192'],
        ]);

        if (blank($data['body'] ?? null) && $kept === 0 && ! $request->hasFile('files')) {
            throw ValidationException::withMessages(['body' => 'Write a message or attach a document.']);
        }

        return [
            'title' => $data['title'],
            // Browsers send CRLF; keeping one form stops an untouched save looking like an edit.
            'body' => filled($data['body'] ?? null) ? str_replace("\r\n", "\n", $data['body']) : null,
            'needs_stamp' => $request->boolean('needs_stamp'),
        ];
    }

    private function addFiles(Request $request, Memo $memo): void
    {
        foreach ($request->file('files', []) as $file) {
            $path = $file->store('memo-files', self::DISK);
            abort_unless($path !== false, 500, 'File could not be stored.');

            $memo->attachments()->create([
                'path' => $path,
                'name' => $file->getClientOriginalName(),
                'mime' => $file->getMimeType(),
                'size' => $file->getSize(),
            ]);
        }
    }

    /**
     * Every bell row about this memo. Matched on the path, because the saved link starts with
     * whichever address the sender had the app open on.
     *
     * @return Builder<AppNotification>
     */
    private function bellRows(Memo $memo): Builder
    {
        return AppNotification::where('url', 'like', '%'.route('memos.show', $memo, false));
    }

    /** @param Collection<int, Employee> $people */
    private function notify(Collection $people, Memo $memo, string $title, ?string $dedupeKey = null): void
    {
        AppNotification::sendMany(
            $people->pluck('user_id'),
            $title,
            $memo->needs_stamp ? 'Read it and stamp it in Amanahku.' : null,
            route('memos.show', $memo),
            $dedupeKey,
        );
    }

    /** @return Collection<int, Employee> */
    private function waitingPeople(Memo $memo): Collection
    {
        $memo->load('reads');

        return $memo->recipientsFrom(Memo::roster())->reject(fn (Employee $e): bool => $memo->isDoneBy($e))->values();
    }

    /** Current staff whose stamp is on the present version. @return Collection<int, Employee> */
    private function stampers(Memo $memo): Collection
    {
        $ids = $memo->reads()->where('version', $memo->version)->whereNotNull('stamped_at')->pluck('employee_id');

        return Memo::roster()->whereIn('id', $ids)->values();
    }

    /**
     * @param  Collection<int, Memo>  $memos
     * @return Collection<int, array{done: int, total: int}>
     */
    private function tally(Collection $memos): Collection
    {
        $roster = Memo::roster();

        return $memos->mapWithKeys(function (Memo $memo) use ($roster): array {
            $people = $memo->recipientsFrom($roster);

            return [$memo->id => [
                'done' => $people->filter(fn (Employee $e): bool => $memo->isDoneBy($e))->count(),
                'total' => $people->count(),
            ]];
        });
    }
}
