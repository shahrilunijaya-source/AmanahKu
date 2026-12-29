<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveGrant;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Services\LeaveLedger;
use App\Tenancy\CurrentTenant;
use App\Timesheet\WeekReconciler;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * HR "Leave Setup" — set each employee's opening leave balance per leave type.
 *
 * This is the migration path for carry-forward: balances from a previous system are
 * entered here as the starting point. Balances are written to the per-type
 * leave_balances table — the same rows accrual, carry-forward and leave approval
 * read and write — NOT the legacy employees.leave_balance scalar (which the profile
 * and dashboard cards now also read from leave_balances). Privileged (management / HR) only.
 */
class LeaveSetupController extends Controller
{
    private const PRIVILEGED_ROLES = ['management', 'hr'];

    /** Data for the Leave Setup screen: the staff × leave-type opening-balance matrix. */
    public function screenData(Request $request): array
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);

        // The grid edits this year: open it for everyone even if the 1 January job did not run.
        LeaveLedger::openYearForStaff(now()->year);
        $types = LeaveType::orderBy('name')->get();
        $staff = Employee::active()->with(['leaveBalances', 'department'])->orderBy('name')->get();

        // Pre-fill grid: [employee_id][leave_type_id] => current balance (missing row => no key).
        $matrix = $staff->mapWithKeys(fn (Employee $e) => [
            $e->id => $e->leaveBalances->keyBy('leave_type_id')->map(fn ($b) => (float) $b->balance),
        ]);

        // Per-person totals HR set by hand: [employee_id][leave_type_id] => days. A missing
        // key means the person follows the leave type's default.
        $entitlementMatrix = $staff->mapWithKeys(fn (Employee $e) => [
            $e->id => $e->leaveBalances->whereNotNull('entitlement')
                ->keyBy('leave_type_id')->map(fn ($b) => (float) $b->entitlement),
        ]);

        return [
            'leaveTypes' => $types,
            'setupStaff' => $staff,
            'balanceMatrix' => $matrix,
            'entitlementMatrix' => $entitlementMatrix,
            // Read-only: approved Unpaid days this year per person, never part of the save.
            'unpaidUsed' => LeaveLedger::unpaidDaysUsed($staff->pluck('id')->all(), now()->year),
            // Types with history cannot be deleted (deleteLeaveType); the card says so up front.
            'leaveTypesInUse' => LeaveBalance::distinct()->pluck('leave_type_id')
                ->merge(LeaveRequest::distinct()->pluck('leave_type_id'))->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'holidays' => PublicHoliday::orderBy('date')->get(),
            // Recent quota grants for the Replacement tab, so HR can see what it has
            // already handed out before granting more. Capped: this is a running log,
            // not a report — the audit trail holds the full history.
            'leaveGrants' => LeaveGrant::with(['employee', 'leaveType', 'grantedBy'])
                ->latest('id')->limit(50)->get(),
        ];
    }

    /**
     * Save the whole grid. Each filled cell is an opening balance that OVERWRITES the
     * current per-type balance (upsert on employee_id + leave_type_id). Blank cells are
     * left untouched. Only ids belonging to this tenant's active staff and leave types
     * are honoured; a forged employee/type id in the payload is ignored, so the grid can
     * never write a balance across tenants.
     */
    public function save(Request $request): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        $this->unpackChanges($request);

        $validated = $request->validate([
            'balances' => ['array'],
            'balances.*' => ['array'],
            'balances.*.*' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'applies' => ['array'],
            'applies.*' => ['array'],
            'applies.*.*' => ['nullable', 'boolean'],
            'entitlements' => ['array'],
            'entitlements.*' => ['array'],
            'entitlements.*.*' => ['nullable', 'numeric', 'min:0', 'max:9999'],
        ]);

        // Whitelist writable ids from the tenant's own data (both models are tenant-scoped).
        // A type that spends another type's balance (Emergency off Annual) has no balance
        // of its own — writing one would create a row nothing ever reads or deducts. Nor
        // does a granted type (Replacement): HR books those days outright, so there is no
        // running total to open. Nor does Unpaid leave: it is not an entitlement anyone
        // is allotted, it is salary not paid for a day not worked, so it carries no quota
        // and is open to everyone — see the 2026_09_01 unpaid-carries-no-quota migration.
        $staffIds = Employee::active()->pluck('id')->flip();
        $types = LeaveType::whereNull('deducts_from_leave_type_id')
            ->where('is_hr_granted_only', false)
            ->where('is_unpaid', false)
            ->get()->keyBy('id');
        $typeIds = $types->map(fn () => true);

        $updated = 0;
        $removed = [];
        $kept = [];

        // Which types each person is entitled to at all. A cleared tick box means the type
        // does not apply to them (an intern gets no annual leave), and that is stored as
        // the absence of a balance row — the same state as "never set up", which is what
        // the Apply form already hides. Every rendered cell posts a 0 or 1 here, so an
        // absent key means the cell was not on the page and nothing is touched.
        $applies = $validated['applies'] ?? [];

        DB::transaction(function () use ($validated, $applies, $staffIds, $typeIds, $types, &$updated, &$removed, &$kept) {
            // Every person posted, in id order, before anything is read (see LeaveLedger::lockPerson).
            $posted = collect(array_keys($applies + ($validated['balances'] ?? []) + ($validated['entitlements'] ?? [])))
                ->map(fn ($id) => (int) $id)->filter(fn (int $id) => $staffIds->has($id))->unique()->sort();
            foreach ($posted as $employeeId) {
                LeaveLedger::lockPerson($employeeId);
            }
            $people = Employee::whereIn('id', $posted)->get()->keyBy('id');
            $year = now()->year;

            // Unticking stops the type for this year on: this year's row is kept, marked
            // opted_out, so it is not opened again from the rules; later years opened early
            // are removed. Earlier years are history and stay. A year with leave booked
            // against the type is left as it is, and HR is told.
            foreach ($applies as $employeeId => $byType) {
                if (! is_array($byType) || ! $people->has((int) $employeeId)) {
                    continue;
                }
                $person = $people[(int) $employeeId];

                foreach ($byType as $typeId => $on) {
                    if ((bool) $on || ! $typeIds->has((int) $typeId)) {
                        continue;
                    }
                    $type = $types[(int) $typeId];
                    $rows = LeaveBalance::where('employee_id', $person->id)->where('leave_type_id', $type->id)->where('year', '>=', $year)->get()->keyBy('year');
                    $current = $rows->get($year);
                    if ($current?->opted_out || ($current === null && ! LeaveLedger::isEligible($person, $type))) {
                        continue;
                    }

                    if ($this->hasBookedLeave($person, $type, $year)) {
                        $kept[] = $person->name.' · '.$type->name.' '.$year;

                        continue;
                    }
                    $current === null
                        ? LeaveBalance::create(['employee_id' => $person->id, 'leave_type_id' => $type->id, 'year' => $year, 'balance' => 0, 'carried_forward' => 0, 'opted_out' => true])
                        : $current->update(['opted_out' => true]);
                    $removed[] = $person->name.' · '.$type->name.' '.$year;

                    foreach ($rows->filter(fn (LeaveBalance $r) => $r->year > $year) as $later) {
                        if ($this->hasBookedLeave($person, $type, $later->year)) {
                            $kept[] = $person->name.' · '.$type->name.' '.$later->year;

                            continue;
                        }
                        $later->delete();
                        $removed[] = $person->name.' · '.$type->name.' '.$later->year;
                    }
                }
            }

            foreach ($validated['balances'] ?? [] as $employeeId => $byType) {
                if (! is_array($byType) || ! $staffIds->has((int) $employeeId)) {
                    continue;
                }

                foreach ($byType as $typeId => $value) {
                    if (! $typeIds->has((int) $typeId)) {
                        continue;
                    }

                    // No tick box posted at all (an API-shaped post, or an older form)
                    // means the cell is simply a balance edit, not an eligibility change.
                    $ticked = (bool) ($applies[$employeeId][$typeId] ?? true);
                    if (! $ticked) {
                        continue;
                    }

                    $existing = LeaveBalance::where('employee_id', (int) $employeeId)
                        ->where('leave_type_id', (int) $typeId)->where('year', now()->year)->first();

                    // Ticked but left blank: an existing balance is left exactly as it was.
                    // A new one (or one HR had unticked) opens from the rules, with last
                    // year's carry, the same as the 1 January job would open it.
                    if ($value === null || $value === '') {
                        if ($existing !== null && ! $existing->opted_out) {
                            continue;
                        }
                        $person = $people[(int) $employeeId] ?? null;
                        if ($person === null) {
                            continue;
                        }
                        $existing?->delete();
                        LeaveBalance::create(['employee_id' => $person->id, 'leave_type_id' => (int) $typeId, 'year' => now()->year,
                            'balance' => LeaveLedger::openingBalance($person, $types[(int) $typeId], now()->year)]);
                        LeaveLedger::rowFor($person, $types[(int) $typeId], now()->year);
                        $updated++;

                        continue;
                    }

                    // Stamp the month: an opening balance imported from the old system
                    // already includes that month's grant, so leave:accrue must not
                    // credit it again on the next run.
                    // The grid edits this year's balance; other years keep their own rows.
                    LeaveBalance::updateOrCreate(
                        ['employee_id' => (int) $employeeId, 'leave_type_id' => (int) $typeId, 'year' => now()->year],
                        ['balance' => (float) $value, 'last_accrued_on' => now()->startOfDay(), 'opted_out' => false],
                    );
                    $updated++;
                }
            }

            // A person's own yearly total. Blank, or the same as the type's default, is
            // stored as NULL so the person keeps following the default if HR changes it
            // later. Only an existing row (or one the loop above just opened) takes one:
            // a total on a type the person is not offered would mean nothing.
            foreach ($validated['entitlements'] ?? [] as $employeeId => $byType) {
                if (! is_array($byType) || ! $staffIds->has((int) $employeeId)) {
                    continue;
                }

                foreach ($byType as $typeId => $value) {
                    if (! $typeIds->has((int) $typeId) || ! (bool) ($applies[$employeeId][$typeId] ?? true)) {
                        continue;
                    }

                    $row = LeaveBalance::with('employee')->where('employee_id', (int) $employeeId)
                        ->where('leave_type_id', (int) $typeId)->where('year', now()->year)->first();
                    if ($row === null || $row->employee === null) {
                        continue;
                    }

                    // The same as what the rules give this person is no override at all.
                    $custom = ($value === null || $value === '') ? null : (float) $value;
                    if ($custom !== null && abs($custom - LeaveLedger::ruleEntitlement($row->employee, $types[(int) $typeId], now()->year)) < 0.001) {
                        $custom = null;
                    }

                    if ($row->entitlement !== $custom) {
                        $row->update(['entitlement' => $custom]);
                        $updated++;
                    }
                }
            }
        });

        AuditLog::record('Set opening leave balances', $updated.' balance(s) updated');
        foreach ($removed as $what) {
            AuditLog::record('Marked leave type not applicable', $what);
        }

        $ms = app()->isLocale('ms');
        $response = back()->with('ok', $ms
            ? "Baki cuti disimpan ({$updated} dikemas kini".($removed !== [] ? ', '.count($removed).' dibuang' : '').').'
            : "Leave balances saved ({$updated} updated".($removed !== [] ? ', '.count($removed).' removed' : '').').');

        return $kept === [] ? $response : $response->withErrors(['applies' => $ms
            ? 'Tidak dinyahtanda kerana ada cuti yang ditempah padanya: '.implode('; ', $kept).'. Batalkan atau tolak cuti itu dahulu.'
            : 'Not unticked, because leave is booked against it: '.implode('; ', $kept).'. Cancel or reject that leave first.']);
    }

    /**
     * The balances page posts every change as one JSON field, `changes`, holding the same
     * applies / balances / entitlements arrays the old grid posted as separate inputs. One
     * field cannot be cut short by PHP's max_input_vars (1000), which silently dropped the
     * rest of a large save. The decoded arrays then go through the same validation and
     * whitelists as before; a post in the old shape (no `changes`) is still accepted.
     * A `changes` value that is not a JSON object is refused before anything is written.
     */
    private function unpackChanges(Request $request): void
    {
        if (! $request->has('changes')) {
            return;
        }

        // changes[]=… arrives as an array, not the JSON string the form sends: refuse it like unreadable JSON.
        $changes = is_string($request->input('changes')) ? json_decode($request->input('changes'), true) : null;
        if (! is_array($changes) || array_is_list($changes) && $changes !== []) {
            throw ValidationException::withMessages(['changes' => app()->isLocale('ms')
                ? 'Perubahan tidak dapat dibaca, jadi tiada apa disimpan. Muat semula halaman dan cuba lagi.'
                : 'The changes could not be read, so nothing was saved. Reload the page and try again.']);
        }

        $request->merge([
            'applies' => $changes['applies'] ?? [],
            'balances' => $changes['balances'] ?? [],
            'entitlements' => $changes['entitlements'] ?? [],
        ]);
    }

    /** Pending or approved leave that spends $type's balance on a day in $year. */
    private function hasBookedLeave(Employee $employee, LeaveType $type, int $year): bool
    {
        return LeaveRequest::where('employee_id', $employee->id)
            ->whereIn('status', [...LeaveLedger::PENDING, 'approved'])
            ->whereHas('leaveType', fn ($t) => $t->where(fn ($w) => $w->whereKey($type->id)->orWhere('deducts_from_leave_type_id', $type->id)))
            ->whereDate('date_from', '<=', $year.'-12-31')->whereDate('date_to', '>=', $year.'-01-01')
            ->exists();
    }

    // ---- Leave types (the master list balances are set against) ------------

    public function storeLeaveType(Request $request): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);

        $type = LeaveType::create($this->validateType($request) + ['tenant_id' => app(CurrentTenant::class)->id()]);
        AuditLog::record('Added leave type', $type->name.' · '.$this->ruleLabel($type));

        return back()->with('ok', app()->isLocale('ms') ? 'Jenis cuti '.$type->name.' ditambah.' : $type->name.' leave type added.');
    }

    public function updateLeaveType(Request $request, LeaveType $leaveType): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        $this->assertTenant($leaveType);

        $data = $this->validateType($request, $leaveType->id);

        // Unpaid leave carries no quota, so an entitlement typed into the form is ignored
        // rather than written back — that figure is what created the phantom balance rows
        // the 2026_09_01 migration cleared.
        if ($leaveType->is_unpaid) {
            $data['entitlement'] = 0;
        }

        $before = $leaveType->replicate();
        $leaveType->fill($data);
        // The same rows in a different key or row order (MySQL stores JSON keys sorted) are the
        // same rule, not a change.
        if ($leaveType->isDirty('service_tiers') && $before->serviceTiers() === $leaveType->serviceTiers()) {
            $leaveType->service_tiers = $before->service_tiers;
            $leaveType->syncOriginalAttribute('service_tiers');
        }
        // Saved without a change: nothing is written and nothing is added to the audit log.
        if (! $leaveType->isDirty()) {
            return back()->with('ok', app()->getLocale() === 'ms' ? 'Tiada perubahan untuk disimpan.' : 'Nothing changed, so nothing was saved.');
        }
        $leaveType->save();
        AuditLog::record('Updated leave type', $leaveType->name);

        $rebased = 0;
        if ($this->ruleLabel($before) !== $this->ruleLabel($leaveType)) {
            $rebased = $this->rebaseOpenYears($before, $leaveType);
            AuditLog::record('Changed leave entitlement rule', $leaveType->name.' · '.$this->ruleLabel($before)
                .' → '.$this->ruleLabel($leaveType).' · '.$rebased.' balance(s) moved');
        }

        return back()->with('ok', app()->isLocale('ms')
            ? $leaveType->name.' dikemas kini'.($rebased > 0 ? ' ('.$rebased.' baki ikut peraturan baharu)' : '').'.'
            : $leaveType->name.' updated'.($rebased > 0 ? ' ('.$rebased.' balances follow the new rule)' : '').'.');
    }

    /**
     * Read-only: how many people's balance for the rules year would move if the form as
     * it stands now were saved. Same permission and checks as the save, writes nothing.
     * The screen shows it beside Save and never waits on it.
     */
    public function previewLeaveType(Request $request, LeaveType $leaveType): JsonResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        $this->assertTenant($leaveType);

        $year = max(now()->year, LeaveLedger::RULES_FROM);
        try {
            $data = $this->validateType($request, $leaveType->id);
        } catch (ValidationException) {
            return response()->json(['year' => $year, 'staff' => null, 'kept' => 0]);
        }
        if ($leaveType->is_unpaid) {
            $data['entitlement'] = 0;
        }

        $after = $leaveType->replicate()->fill($data);
        if ($after->is_hr_granted_only || $after->deducts_from_leave_type_id !== null) {
            return response()->json(['year' => $year, 'staff' => 0, 'kept' => 0]);
        }

        $differs = fn (float $was, float $now): bool => abs($now - $was) > 0.001;
        $rows = LeaveBalance::where('leave_type_id', $leaveType->id)->where('year', '>=', $year)
            ->whereNull('entitlement')->with('employee')->get()->filter(fn (LeaveBalance $row) => $row->employee !== null);

        // Rows already open for that year or later move on save by the change in the rule
        // (rebaseOpenYears), unless the type will earn monthly; a total HR typed by hand never moves.
        $moved = $after->accrues() ? collect() : $rows->filter(fn (LeaveBalance $row) => $differs(
            LeaveLedger::ruleEntitlement($row->employee, $leaveType, (int) $row->year),
            LeaveLedger::ruleEntitlement($row->employee, $after, (int) $row->year),
        ))->pluck('employee_id');

        // Switching monthly earning on or off changes what a year opens at (0, or the rule),
        // but rows already open keep their figure: those are told apart, not counted as moved.
        $kept = $leaveType->accrues() === $after->accrues() ? collect() : $rows
            ->filter(fn (LeaveBalance $row) => $differs(
                LeaveLedger::openingBalance($row->employee, $leaveType, (int) $row->year),
                LeaveLedger::openingBalance($row->employee, $after, (int) $row->year),
            ))->pluck('employee_id')->diff($moved);

        // People whose year is still to open get what the new rule opens at.
        $opened = LeaveBalance::where('leave_type_id', $leaveType->id)->where('year', $year)->pluck('employee_id');
        $unopened = Employee::active()->whereNotIn('id', $opened)->get()
            ->filter(fn (Employee $employee) => LeaveLedger::isEligible($employee, $leaveType) && $differs(
                LeaveLedger::openingBalance($employee, $leaveType, $year),
                LeaveLedger::openingBalance($employee, $after, $year),
            ))->pluck('id');

        return response()->json([
            'year' => $year,
            'staff' => $moved->merge($unopened)->unique()->count(),
            'kept' => $kept->unique()->count(),
        ]);
    }

    /** The rule as one line for the audit log: "0y 15 · 5y 18" or "16 days flat". */
    private function ruleLabel(LeaveType $type): string
    {
        return $type->serviceTiersLabel() ?: rtrim(rtrim(number_format((float) $type->entitlement, 1), '0'), '.').' days flat';
    }

    /**
     * A rule change reaches the years still to be used: every open row of this year or a
     * later one moves by the difference between the new and the old total, so days already
     * taken stay taken. Rows with a total HR typed by hand keep it, and an accruing type
     * earns its days monthly, so neither moves. Years before LeaveLedger::RULES_FROM were
     * entered by hand before the rules existed and are left alone.
     */
    private function rebaseOpenYears(LeaveType $before, LeaveType $after): int
    {
        if ($after->accrues() || $after->is_hr_granted_only || $after->deducts_from_leave_type_id !== null) {
            return 0;
        }

        $moved = 0;
        DB::transaction(function () use ($before, $after, &$moved): void {
            $open = LeaveBalance::where('leave_type_id', $after->id)->whereNull('entitlement')
                ->where('year', '>=', max(now()->year, LeaveLedger::RULES_FROM));
            // The people first, in id order (see LeaveLedger::lockPerson).
            foreach ((clone $open)->distinct()->orderBy('employee_id')->pluck('employee_id') as $employeeId) {
                LeaveLedger::lockPerson((int) $employeeId);
            }
            $rows = $open->with('employee')->lockForUpdate()->get();

            foreach ($rows as $row) {
                if ($row->employee === null) {
                    continue;
                }
                $delta = LeaveLedger::ruleEntitlement($row->employee, $after, $row->year)
                    - LeaveLedger::ruleEntitlement($row->employee, $before, $row->year);
                if (abs($delta) > 0.001) {
                    // The real figure, below zero included: leave:year-report shows HR.
                    $row->update(['balance' => (float) $row->balance + $delta]);
                    $moved++;
                }
            }
        }, LeaveLedger::ATTEMPTS);

        return $moved;
    }

    public function deleteLeaveType(Request $request, LeaveType $leaveType): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        $this->assertTenant($leaveType);

        // A type carrying history (requests or opening balances) must not be deleted —
        // that would orphan those records. There is no is_active flag on leave types, so
        // the guard is a hard block rather than a soft deactivate.
        $inUse = LeaveRequest::where('leave_type_id', $leaveType->id)->exists()
            || LeaveBalance::where('leave_type_id', $leaveType->id)->exists();
        if ($inUse) {
            return back()->with('error', app()->isLocale('ms')
                ? $leaveType->name.' sedang digunakan (ada baki atau permohonan) — tidak boleh dipadam.'
                : $leaveType->name.' is in use (has balances or requests) — cannot delete.');
        }

        // Clear any "deducts from" references pointing at it first (e.g. Emergency → Annual).
        LeaveType::where('deducts_from_leave_type_id', $leaveType->id)->update(['deducts_from_leave_type_id' => null]);

        $name = $leaveType->name;
        $leaveType->delete();
        AuditLog::record('Removed leave type', $name);

        return back()->with('ok', $name.(app()->isLocale('ms') ? ' dibuang.' : ' removed.'));
    }

    /**
     * One-click Malaysian starter set (Employment Act 2022 shape). Idempotent — skips any
     * type whose name already exists — so it is safe to run on a partly-populated tenant.
     * Emergency carries no entitlement of its own and spends the Annual balance. Replacement
     * is HR-granted only — its balance is set on this screen, never applied for.
     */
    public function loadStandardTypes(Request $request): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        $tid = app(CurrentTenant::class)->id();

        // Days by completed years of service (company rule, 28 Dec 2026). Every tier is at or
        // above the Employment Act minimum (s.60E annual, s.60F sick leave).
        $tiers = [
            'Annual' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]],
            'Medical' => [['years' => 0, 'days' => 14], ['years' => 2, 'days' => 18], ['years' => 5, 'days' => 22]],
        ];

        // [name, entitlement, requires_attachment, is_unplanned, min_notice_days]
        $set = [
            ['Annual', 15, false, false, 3],
            ['Medical', 14, true, false, 0],
            ['Hospitalization', 60, true, false, 0],
            ['Maternity', 98, true, false, 0],
            ['Paternity', 7, true, false, 0],
            // No yearly entitlement: replacement quota is granted a day at a time.
            ['Replacement', 0, false, false, 0],
            ['Emergency', 0, false, true, 0],
            ['Compassionate', 3, false, false, 0],
            ['Marriage', 3, false, false, 0],
            ['Unpaid', 0, false, false, 0],
        ];

        $existing = LeaveType::pluck('name')->map(fn ($n) => strtolower($n))->flip();
        $added = 0;

        foreach ($set as $x) {
            if ($existing->has(strtolower($x[0]))) {
                continue;
            }
            LeaveType::create([
                'tenant_id' => $tid, 'name' => $x[0], 'entitlement' => $x[1],
                'service_tiers' => $tiers[$x[0]] ?? null,
                'requires_attachment' => $x[2], 'is_unplanned' => $x[3], 'min_notice_days' => $x[4],
                // Payroll's unpaid-leave pull matches this flag, not the name — see the
                // 2026_08_25_210000 migration.
                'is_unpaid' => $x[0] === 'Unpaid',
                // Replacement carries no yearly entitlement — HR grants its quota on the
                // Replacement tab and staff apply against it.
                'is_hr_granted_only' => $x[0] === 'Replacement',
                // Maternity is 98 consecutive days, weekends and public holidays included.
                'counts_calendar_days' => $x[0] === 'Maternity',
            ]);
            $added++;
        }

        // Wire Emergency to spend Annual, if both now exist and it is not already set.
        $annualId = LeaveType::where('name', 'Annual')->value('id');
        if ($annualId) {
            LeaveType::where('name', 'Emergency')->whereNull('deducts_from_leave_type_id')
                ->update(['deducts_from_leave_type_id' => $annualId]);
        }

        AuditLog::record('Loaded standard leave types', $added.' added');

        return back()->with($added > 0 ? 'ok' : 'error',
            app()->isLocale('ms')
                ? ($added > 0 ? "$added jenis cuti standard ditambah." : 'Jenis cuti standard sudah ada.')
                : ($added > 0 ? "$added standard leave types added." : 'Standard leave types already exist.'));
    }

    private function assertTenant(LeaveType $type): void
    {
        abort_unless($type->tenant_id === app(CurrentTenant::class)->id(), 403);
    }

    // ---- Public holidays (the calendar leave + attendance work against) ----

    public function storeHoliday(Request $request): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'date' => ['required', 'date'],
            'state' => ['nullable', 'string', 'max:80'],
            'greeting_en' => ['nullable', 'string', 'max:200'],
            'greeting_ms' => ['nullable', 'string', 'max:200'],
        ]);
        $data['state'] = ($data['state'] ?? null) ?: null;
        $data['greeting_en'] = ($data['greeting_en'] ?? null) ?: null;
        $data['greeting_ms'] = ($data['greeting_ms'] ?? null) ?: null;
        $this->rejectDuplicateHoliday($data['name'], $data['date']);

        $holiday = PublicHoliday::create($data + ['tenant_id' => app(CurrentTenant::class)->id()]);

        // Holiday->timesheet is otherwise pull-based: LockedDays only materialises the
        // "Public Holiday" row when a week is displayed or saved. A gazetted holiday lands
        // at short notice, so weeks already saved for that week would silently disagree
        // with it until each staffer re-saved. Push it into them here instead.
        $reconciled = app(WeekReconciler::class)->reconcileForHolidayDate($holiday->date);

        AuditLog::record('Added public holiday', $holiday->name.' '.$holiday->date->toDateString().' · '.$reconciled.' timesheet weeks reconciled');

        return back()->with('ok', $holiday->name.(app()->isLocale('ms') ? ' ditambah.' : ' added.'));
    }

    /**
     * Correct a holiday's name, date or state in place (a lunar date moved by the gazette).
     * Same checks as storeHoliday; the greeting stays. A date change reconciles stored
     * timesheet weeks for both dates, exactly as deleting and adding again would.
     */
    public function updateHoliday(Request $request, PublicHoliday $holiday): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        // Another workspace's holiday is "not found" here, not "forbidden": its id says nothing.
        abort_unless($holiday->tenant_id === app(CurrentTenant::class)->id(), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'date' => ['required', 'date'],
            'state' => ['nullable', 'string', 'max:80'],
        ]);
        $data['state'] = ($data['state'] ?? null) ?: null;
        $this->rejectDuplicateHoliday($data['name'], $data['date'], $holiday->id);

        $before = $holiday->name.' '.$holiday->date->toDateString().($holiday->state ? ' ('.$holiday->state.')' : '');
        $oldDate = $holiday->date->toDateString();
        $holiday->fill($data);
        if (! $holiday->isDirty()) {
            return back()->with('ok', app()->isLocale('ms') ? 'Tiada perubahan untuk disimpan.' : 'Nothing changed, so nothing was saved.');
        }
        $holiday->save();

        $reconciled = 0;
        if ($oldDate !== $holiday->date->toDateString()) {
            $reconciler = app(WeekReconciler::class);
            $reconciled = $reconciler->reconcileForHolidayDate($oldDate);
            // Same week (moved a day or two): one pass already rebuilt it.
            if (CarbonImmutable::parse($oldDate)->startOfWeek()->notEqualTo($holiday->date->toImmutable()->startOfWeek())) {
                $reconciled += $reconciler->reconcileForHolidayDate($holiday->date);
            }
        }

        $after = $holiday->name.' '.$holiday->date->toDateString().($holiday->state ? ' ('.$holiday->state.')' : '');
        AuditLog::record('Updated public holiday', $before.' → '.$after.' · '.$reconciled.' timesheet weeks reconciled');

        return back()->with('ok', $holiday->name.(app()->isLocale('ms') ? ' dikemas kini.' : ' updated.'));
    }

    /** The same name on the same date is the same holiday (the key loadStandardHolidays skips on). */
    private function rejectDuplicateHoliday(string $name, string $date, ?int $ignoreId = null): void
    {
        $taken = PublicHoliday::whereDate('date', CarbonImmutable::parse($date)->toDateString())
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['date' => app()->isLocale('ms')
                ? 'Cuti umum '.$name.' pada tarikh itu sudah ada.'
                : $name.' is already a public holiday on that date.']);
        }
    }

    /**
     * The one-line clock-out greeting (CR-20), one per language. Blank falls back to
     * the generic line in HolidayEve, so HR only writes the ones worth writing.
     */
    public function updateHolidayGreeting(Request $request, PublicHoliday $holiday): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        abort_unless($holiday->tenant_id === app(CurrentTenant::class)->id(), 403);

        $data = $request->validate([
            'greeting_en' => ['nullable', 'string', 'max:200'],
            'greeting_ms' => ['nullable', 'string', 'max:200'],
        ]);

        $holiday->update([
            'greeting_en' => ($data['greeting_en'] ?? null) ?: null,
            'greeting_ms' => ($data['greeting_ms'] ?? null) ?: null,
        ]);

        AuditLog::record('Updated holiday greeting', $holiday->name.' '.$holiday->date->toDateString());

        return back()->with('ok', app()->isLocale('ms') ? 'Ucapan '.$holiday->name.' disimpan.' : $holiday->name.' greeting saved.');
    }

    public function deleteHoliday(Request $request, PublicHoliday $holiday): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        abort_unless($holiday->tenant_id === app(CurrentTenant::class)->id(), 403);

        $name = $holiday->name;
        $date = $holiday->date;
        $holiday->delete();

        // Mirror of storeHoliday: with the row gone, reconciling strips the generated
        // "Public Holiday" rows back out of stored weeks, so a holiday entered by mistake
        // does not leave every timesheet locked at 100% on a normal working day.
        $reconciled = app(WeekReconciler::class)->reconcileForHolidayDate($date);

        AuditLog::record('Removed public holiday', $name.' · '.$reconciled.' timesheet weeks reconciled');

        return back()->with('ok', $name.(app()->isLocale('ms') ? ' dibuang.' : ' removed.'));
    }

    /**
     * One-click Malaysian 2026 federal/observed holiday set. Idempotent on (name, date).
     * Islamic + Hindu/Buddhist dates follow the lunar calendar and are best-estimates for
     * 2026 — HR should verify against the official gazette and adjust; hence they are fully
     * editable/deletable here.
     */
    public function loadStandardHolidays(Request $request): RedirectResponse
    {
        $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        $tid = app(CurrentTenant::class)->id();

        // [name, date] — fixed dates exact; lunar dates (CNY / Raya / Wesak / Deepavali /
        // Muharram / Maulidur Rasul) are 2026 estimates to be confirmed.
        $set = [
            ["New Year's Day", '2026-01-01'],
            ['Thaipusam', '2026-02-01'],
            ['Chinese New Year', '2026-02-17'],
            ['Chinese New Year (Day 2)', '2026-02-18'],
            ['Hari Raya Aidilfitri', '2026-03-20'],
            ['Hari Raya Aidilfitri (Day 2)', '2026-03-21'],
            ['Labour Day', '2026-05-01'],
            ['Hari Raya Aidiladha', '2026-05-27'],
            ['Wesak Day', '2026-05-31'],
            ['Awal Muharram', '2026-06-16'],
            ['Maulidur Rasul', '2026-08-25'],
            ['National Day', '2026-08-31'],
            ['Malaysia Day', '2026-09-16'],
            ['Deepavali', '2026-11-08'],
            ['Christmas Day', '2026-12-25'],
        ];

        $addedDates = [];
        $have = PublicHoliday::get(['name', 'date'])
            ->map(fn ($h) => strtolower($h->name).'|'.$h->date->toDateString())->flip();
        $added = 0;

        foreach ($set as [$name, $date]) {
            if ($have->has(strtolower($name).'|'.$date)) {
                continue;
            }
            PublicHoliday::create(['tenant_id' => $tid, 'name' => $name, 'date' => $date]);
            $addedDates[] = $date;
            $added++;
        }

        // Same back-fill as storeHoliday, one pass per affected week: two holidays in the
        // same week (Raya, CNY) would otherwise rebuild that week twice for no gain.
        $reconciler = app(WeekReconciler::class);
        $weeks = collect($addedDates)->map(fn (string $d) => CarbonImmutable::parse($d)->startOfWeek()->toDateString())->unique();

        foreach ($weeks as $week) {
            $reconciler->reconcileForHolidayDate($week);
        }

        AuditLog::record('Loaded standard public holidays', $added.' added');

        return back()->with($added > 0 ? 'ok' : 'error',
            app()->isLocale('ms')
                ? ($added > 0 ? "$added cuti umum ditambah (semak tarikh ikut kalendar bulan)." : 'Cuti umum itu sudah ada.')
                : ($added > 0 ? "$added public holidays added (verify the lunar-calendar dates)." : 'Those public holidays already exist.'));
    }

    /**
     * The leave type form's errors in plain words, without field names: the form checks
     * these first, so the server only says them when the browser was bypassed.
     *
     * @return array<string, string>
     */
    private static function typeMessages(bool $ms): array
    {
        $years = $ms ? 'Baris :position: guna tahun khidmat penuh dari 0 hingga 60.' : 'Row :position: use whole years of service from 0 to 60.';
        $days = $ms ? 'Baris :position: guna 0 hingga 366 hari, dalam setengah hari.' : 'Row :position: use 0 to 366 days, in half days.';
        $number = $ms ? 'Masukkan nombor 0 atau lebih.' : 'Enter a number of 0 or more.';

        return [
            'name.required' => $ms ? 'Beri nama jenis cuti ini.' : 'Give the leave type a name.',
            'name.max' => $ms ? 'Nama paling panjang 80 aksara.' : 'The name can be at most 80 characters.',
            'name.unique' => $ms ? 'Jenis cuti dengan nama ini sudah ada.' : 'A leave type with this name already exists.',
            'entitlement.*' => $number,
            'max_carry_forward.*' => $number,
            'monthly_accrual_days.*' => $ms ? 'Guna 0 hingga 31 hari sebulan.' : 'Use 0 to 31 days a month.',
            'min_notice_days.*' => $ms ? 'Guna hari penuh dari 0 hingga 365.' : 'Use whole days from 0 to 365.',
            'deducts_from_leave_type_id.*' => $ms ? 'Pilih jenis cuti daripada senarai.' : 'Pick a leave type from the list.',
            'service_tiers.max' => $ms ? 'Paling banyak 6 baris.' : 'At most 6 rows.',
            'service_tiers.*.years.distinct' => $ms ? 'Baris :position: tahun khidmat itu sudah ada di baris lain.' : 'Row :position: that year of service is already in another row.',
            'service_tiers.*.years.required_with' => $ms ? 'Baris :position: isi tahun khidmat.' : 'Row :position: enter the years of service.',
            'service_tiers.*.years.*' => $years,
            'service_tiers.*.days.required_with' => $ms ? 'Baris :position: isi bilangan hari.' : 'Row :position: enter the days.',
            'service_tiers.*.days.*' => $days,
        ];
    }

    /** @return array<string,mixed> */
    private function validateType(Request $request, ?int $ignoreId = null): array
    {
        $tid = app(CurrentTenant::class)->id();

        // Empty form fields arrive as '' — coerce to null so the nullable numeric / exists
        // rules skip them instead of failing ('' is not null, so `nullable` alone won't).
        foreach (['entitlement', 'min_notice_days', 'monthly_accrual_days', 'max_carry_forward', 'max_balance', 'deducts_from_leave_type_id'] as $f) {
            if ($request->input($f) === '') {
                $request->merge([$f => null]);
            }
        }

        $ms = app()->getLocale() === 'ms';
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('leave_types', 'name')->where('tenant_id', $tid)->ignore($ignoreId)],
            'entitlement' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'min_notice_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'monthly_accrual_days' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'max_carry_forward' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'max_balance' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'deducts_from_leave_type_id' => ['nullable', Rule::exists('leave_types', 'id')->where('tenant_id', $tid)],
            'requires_attachment' => ['nullable', 'boolean'],
            'is_unplanned' => ['nullable', 'boolean'],
            'is_hr_granted_only' => ['nullable', 'boolean'],
            'counts_calendar_days' => ['nullable', 'boolean'],
            // Days by length of service: rows of [from completed years, days a year]. Blank
            // rows are dropped; an empty list keeps the flat entitlement above.
            'service_tiers' => ['nullable', 'array', 'max:6'],
            'service_tiers.*.years' => ['nullable', 'required_with:service_tiers.*.days', 'integer', 'min:0', 'max:60', 'distinct:strict'],
            'service_tiers.*.days' => ['nullable', 'required_with:service_tiers.*.years', 'numeric', 'min:0', 'max:366', 'multiple_of:0.5'],
        ], self::typeMessages($ms));

        $tiers = collect($data['service_tiers'] ?? [])
            ->filter(fn ($t) => is_array($t) && ($t['years'] ?? null) !== null && ($t['days'] ?? null) !== null)
            ->map(fn (array $t) => ['years' => (int) $t['years'], 'days' => (float) $t['days']])
            ->sortBy('years')->values();
        if ($tiers->isNotEmpty() && $tiers->first()['years'] !== 0) {
            throw ValidationException::withMessages(['service_tiers' => $ms
         ? 'Baris pertama mesti bermula dari 0 tahun, supaya staf baharu juga dapat cuti ini.'
         : 'The first row must start at 0 years, so new staff get this leave too.']);
        }
        // A type that spends another type's balance, unpaid leave and granted quota carry no
        // yearly entitlement of their own, so no tiers either.
        $ownsEntitlement = empty($data['deducts_from_leave_type_id']) && ! $request->boolean('is_hr_granted_only')
            && ! LeaveType::whereKey($ignoreId)->where('is_unpaid', true)->exists();
        $data['service_tiers'] = $ownsEntitlement && $tiers->isNotEmpty() ? $tiers->all() : null;
        // Emergency-style types spend another type's balance and are never a quota themselves.
        // Their figure is never used, so a new one starts at 0 and an existing one keeps what
        // it holds (live Emergency holds 5): rewriting it would only add a false audit line.
        if (! empty($data['deducts_from_leave_type_id'])) {
            $data['entitlement'] = $ignoreId !== null ? (float) LeaveType::whereKey($ignoreId)->value('entitlement') : 0;
        }

        $data['entitlement'] = $data['entitlement'] ?? 0;
        $data['min_notice_days'] = $data['min_notice_days'] ?? 0;
        $data['monthly_accrual_days'] = $data['monthly_accrual_days'] ?? 0;
        $data['requires_attachment'] = $request->boolean('requires_attachment');
        $data['is_unplanned'] = $request->boolean('is_unplanned');
        $data['is_hr_granted_only'] = $request->boolean('is_hr_granted_only');
        $data['counts_calendar_days'] = $request->boolean('counts_calendar_days');
        $data['deducts_from_leave_type_id'] = $data['deducts_from_leave_type_id'] ?? null;

        return $data;
    }
}
