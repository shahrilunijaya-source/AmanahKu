<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Services\LeaveLedger;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only check of live leave records against the per-year rules (SPEC-20261228).
 *
 * Before the per-year ledger every approval came off one running balance, the one now
 * stamped as the 2026 row, so approved leave with days in another year was charged to
 * the wrong year. This lists that leave, then each person's balance as it stands and as
 * it would be under the new rules, people with no joined date, and Emergency leave that
 * still has a balance of its own. Nothing is written: the whole run sits in a
 * transaction that is rolled back. Correcting records is a separate, approved step.
 */
class LeaveYearReport extends Command
{
    protected $signature = 'leave:year-report
        {--tenant= : Company slug (default: every company)}
        {--legacy-year=2026 : The year the pre-ledger balances were stamped with}
        {--before= : Only leave approved before this date (Y-m-d), i.e. under the old code. Default: today}
        {--calendar-year= : Also list pending or approved leave touching this year whose stored day count differs from today\'s calendar (holidays, working Saturdays)}';

    protected $description = 'Read-only: leave charged to the wrong year, and each person\'s balance now vs under the new leave rules.';

    public function handle(CurrentTenant $context): int
    {
        $legacyYear = (int) $this->option('legacy-year');
        $before = $this->option('before') ? Carbon::parse((string) $this->option('before'))->startOfDay() : now()->startOfDay();
        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->orderBy('id')->get();

        if ($tenants->isEmpty()) {
            $this->error('Unknown --tenant slug.');

            return self::FAILURE;
        }

        // A typo must not read as "nothing to recount": (int) 'abc' is year 0.
        $calendarYear = $this->option('calendar-year');
        if ($calendarYear !== null && preg_match('/^[1-9]\d{3}$/', (string) $calendarYear) !== 1) {
            $this->error('--calendar-year must be a four-digit year, e.g. 2027.');

            return self::FAILURE;
        }

        DB::beginTransaction();
        try {
            foreach ($tenants as $tenant) {
                $context->set($tenant);
                $this->newLine();
                $this->info("== {$tenant->name} ({$tenant->slug}) ==");
                $wrong = $this->wrongYear($legacyYear, $before);
                $this->balances($legacyYear, $wrong);
                $this->emergency($legacyYear);
                $this->belowZero();
                $this->setupGaps();
                if ($calendarYear !== null) {
                    $this->dayCounts((int) $calendarYear);
                }
            }
        } finally {
            DB::rollBack();
            $context->set(null);
        }

        $this->newLine();
        $this->info('Read-only report: nothing was changed.');

        return self::SUCCESS;
    }

    /**
     * Approved leave, approved under the old code, whose days fall outside the legacy year
     * it was charged to.
     *
     * @return array<int, array<int, array<int, float>>> employee id => balance type id => year => days
     */
    private function wrongYear(int $legacyYear, Carbon $before): array
    {
        $rows = [];
        $wrong = [];

        $requests = LeaveRequest::with(['employee', 'leaveType'])
            ->where('status', 'approved')
            ->where('approved_at', '<', $before)
            ->where(fn ($q) => $q->whereDate('date_from', '<', $legacyYear.'-01-01')->orWhereDate('date_to', '>', $legacyYear.'-12-31'))
            ->orderBy('date_from')->get();

        foreach ($requests as $request) {
            $type = $request->leaveType;
            $balanceType = $type ? LeaveLedger::balanceTypeOf($type) : null;
            if ($request->employee === null || $balanceType === null || $balanceType->is_hr_granted_only || $type->is_unpaid) {
                continue;
            }

            $outside = collect(LeaveLedger::daysByYear($request))->reject(fn ($d, $y) => $y === $legacyYear || $d <= 0);
            if ($outside->isEmpty()) {
                continue;
            }

            foreach ($outside as $year => $days) {
                $wrong[$request->employee_id][$balanceType->id][$year] = ($wrong[$request->employee_id][$balanceType->id][$year] ?? 0.0) + $days;
            }

            $rows[] = [
                $request->employee->name,
                $type->name.($balanceType->id !== $type->id ? ' (off '.$balanceType->name.')' : ''),
                $request->date_from->toDateString().' – '.$request->date_to->toDateString(),
                $this->num((float) $request->days),
                $outside->map(fn ($d, $y) => $this->num($d).'d in '.$y)->implode(', '),
                $request->approved_at?->toDateString(),
            ];
        }

        $this->line("Leave charged to {$legacyYear} that falls in another year:");
        $rows === []
            ? $this->line('  none')
            : $this->table(['Person', 'Type', 'Dates', 'Days', 'Belongs to', 'Approved'], $rows);

        return $wrong;
    }

    /**
     * Per person and yearly type: the legacy balance as stored, what it would be with the
     * wrong-year days handed back, and next year under the rules (tier, carry-forward,
     * days already approved or pending in it).
     *
     * @param  array<int, array<int, array<int, float>>>  $wrong
     */
    private function balances(int $legacyYear, array $wrong): void
    {
        $nextYear = $legacyYear + 1;
        $types = LeaveType::where('is_hr_granted_only', false)->whereNull('deducts_from_leave_type_id')->where('is_unpaid', false)->get()->keyBy('id');
        $rows = [];

        $balances = LeaveBalance::with('employee')
            ->whereIn('leave_type_id', $types->keys())
            ->where('year', $legacyYear)
            ->whereIn('employee_id', Employee::active()->select('id'))
            ->get()
            ->sortBy(fn (LeaveBalance $b) => $b->employee?->name.'|'.$types[$b->leave_type_id]->name);

        foreach ($balances as $row) {
            $employee = $row->employee;
            $type = $types[$row->leave_type_id];
            if ($employee === null) {
                continue;
            }

            $total = (float) ($row->entitlement ?? $type->entitlement);
            $owed = (float) ($wrong[$employee->id][$type->id][$nextYear] ?? 0.0);
            $corrected = (float) $row->balance + $owed;
            // What the 1 January rollover will actually carry: the stored balance, capped.
            $carry = min(max(0.0, (float) $row->balance), (float) ($type->max_carry_forward ?? 0));
            $nextTotal = LeaveLedger::ruleEntitlement($employee, $type, $nextYear);
            $nextUsed = $this->approvedOrPendingIn($employee, $type, $nextYear);

            $rows[] = [
                $employee->name,
                $type->name,
                $employee->joined_at?->toDateString() ?? 'none',
                LeaveLedger::serviceYears($employee->joined_at, $nextYear),
                $this->num($total).($row->entitlement !== null ? ' (own)' : ''),
                $this->num((float) $row->balance),
                $owed > 0 ? '+'.$this->num($owed).' -> '.$this->num($corrected) : '—',
                $this->num($nextTotal),
                $this->num($carry),
                $this->num($nextUsed),
                $this->num($nextTotal + $carry - $nextUsed),
            ];
        }

        $this->newLine();
        $this->line("Balances: {$legacyYear} as stored (it does not change), and {$nextYear} under the rules. Carry = the stored {$legacyYear} balance up to the type's max carry forward; a total typed for {$legacyYear} is not copied into {$nextYear}; {$nextYear} used = approved and pending days that fall in {$nextYear} and will come off it (days the old code already took from {$legacyYear} are not counted again; they are in the list above):");
        $rows === []
            ? $this->line('  none')
            : $this->table([
                'Person', 'Type', 'Joined', 'Service yrs '.$nextYear,
                $legacyYear.' total', $legacyYear.' left', $legacyYear.' left if wrong-year days returned',
                $nextYear.' total by rule', 'Carry', $nextYear.' used', $nextYear.' left',
            ], $rows);

        $noJoined = Employee::active()->whereNull('joined_at')->orderBy('name')->pluck('name');
        $this->newLine();
        $this->line('Staff with no joined date (lowest tier until it is set): '.($noJoined->isEmpty() ? 'none' : $noJoined->implode(', ')));
    }

    /**
     * Leave already requested is never recounted when the calendar changes (a holiday or a
     * working Saturday added after it was sent). This lists the pending or approved requests
     * touching $year whose stored day count differs from what the same dates cost under
     * today's calendar, so HR can decide on each. Each stored row is compared on its own:
     * an approval split into paid and unpaid parts lists the part that differs, and names
     * the other parts so HR sees the whole application. No leave type: it can show health
     * or family details, and HR opens the request in the app.
     */
    private function dayCounts(int $year): void
    {
        $rows = [];
        $requests = LeaveRequest::with(['employee', 'parts', 'partOf.parts'])
            ->whereIn('status', [...LeaveLedger::PENDING, 'approved'])
            ->whereDate('date_from', '<=', $year.'-12-31')
            ->whereDate('date_to', '>=', $year.'-01-01')
            ->orderBy('date_from')->orderBy('id')
            ->get();

        foreach ($requests as $request) {
            // A half day costs 0.5 when its date is still a working day, nothing when it is not.
            $now = $request->isHalfDay()
                ? (LeaveRequest::dayFractions($request->date_from, $request->date_from) === [] ? 0.0 : 0.5)
                : (float) array_sum(LeaveLedger::fractionsOf($request));
            if (abs($now - (float) $request->days) < 0.001) {
                continue;
            }

            $whole = ($request->partOf ?? $request)->wholeRequest();

            $rows[] = [
                $request->id,
                $request->employee?->name,
                $request->status,
                $request->date_from->toDateString().($request->date_to->isSameDay($request->date_from) ? '' : ' – '.$request->date_to->toDateString())
                    .($request->isHalfDay() ? ' ('.$request->half_day_period.')' : ''),
                $this->num((float) $request->days),
                $this->num($now),
                $whole->pluck('id')->reject(fn (int $id) => $id === $request->id)->implode(', '),
            ];
        }

        $this->line("Leave touching {$year} whose stored days differ from today's calendar (not recounted):");
        $rows === []
            ? $this->line('  none')
            : $this->table(['Request', 'Person', 'Status', 'Dates', 'Stored days', 'Days now', 'Split with'], $rows);
    }

    /**
     * Whether each rule value is in place in this workspace (the release sets them for
     * Unijaya where it can match the type; HR sets the rest on Leave Setup).
     */
    private function setupGaps(): void
    {
        $this->newLine();
        $this->line('Leave rules in place:');

        $annual = LeaveType::whereIn('id', LeaveType::whereNotNull('deducts_from_leave_type_id')->select('deducts_from_leave_type_id'))->first()
            ?? LeaveType::where('name', 'like', 'Annual%')->first();
        $medical = LeaveType::where('name', 'like', 'Medical%')->orWhere('name', 'like', 'Sick%')->first();

        $check = function (bool $ok, string $what, string $fix): void {
            $ok ? $this->line("  in place  {$what}") : $this->warn("  MISSING   {$what}: {$fix}");
        };

        foreach ([[$annual, 'Annual', '0 years 15, 5 years 18'], [$medical, 'Medical', '0 years 14, 2 years 18, 5 years 22']] as [$type, $label, $values]) {
            $type === null
                ? $this->warn("  MISSING   No {$label} leave type found.")
                : $check($type->serviceTiers() !== [], "{$type->name} days by years of service".($type->serviceTiers() !== [] ? ' ('.$type->serviceTiersLabel().')' : ''), "set {$values}");
        }

        if ($annual !== null) {
            $check($annual->max_carry_forward !== null, "{$annual->name} max carry forward".($annual->max_carry_forward !== null ? ' ('.$this->num((float) $annual->max_carry_forward).')' : ''), 'empty means nothing carries on 1 January');
        }

        $emergencies = LeaveType::where('is_unplanned', true)->where('is_unpaid', false)->get();
        foreach ($emergencies as $type) {
            $check($type->deducts_from_leave_type_id !== null, "{$type->name} deducts from ".($annual->name ?? 'Annual'),
                'is unplanned leave but does not deduct from Annual: set "Deducts from" (it keeps its own '.$this->num((float) $type->entitlement).'-day quota until then)');
        }

        $check(LeaveType::where('is_unpaid', true)->exists(), 'Unpaid leave type', 'No Unpaid leave type: Emergency days beyond Annual cannot become unpaid leave');
    }

    /** Emergency-style leave that still holds a balance of its own. */
    private function emergency(int $legacyYear): void
    {
        $this->newLine();
        $emergencyIds = LeaveType::where('is_unplanned', true)->pluck('id');
        $rows = LeaveBalance::with(['employee', 'leaveType'])->whereIn('leave_type_id', $emergencyIds)->get()
            ->filter(fn (LeaveBalance $b) => $b->employee !== null)
            ->map(function (LeaveBalance $b) use ($legacyYear) {
                $taken = (float) LeaveRequest::where('employee_id', $b->employee_id)->where('leave_type_id', $b->leave_type_id)
                    ->where('status', 'approved')->whereYear('date_from', $legacyYear)->sum('days');
                $annual = $b->employee->annualLeaveRow();

                return [
                    $b->employee->name, $b->leaveType?->name, $this->num((float) $b->balance), $this->num($taken),
                    $annual ? $this->num((float) $annual->balance).' -> '.$this->num(max(0, (float) $annual->balance - $taken)) : 'no Annual row',
                ];
            })->values()->all();

        $this->line('Emergency leave balances of their own (should be none):');
        $rows === []
            ? $this->line('  none')
            : $this->table(['Person', 'Type', 'Own balance', "Taken {$legacyYear}", 'Annual if those days came off it'], $rows);
    }

    /**
     * Balances below zero: days already used from a carry that a late change to the year
     * before took away again (see LeaveLedger::recarry). HR decides how to settle them.
     */
    private function belowZero(): void
    {
        $this->newLine();
        $rows = LeaveBalance::with(['employee', 'leaveType'])->whereNotNull('year')->where('balance', '<', 0)
            ->orderBy('year')->get()
            ->filter(fn (LeaveBalance $b) => $b->employee !== null)
            ->map(fn (LeaveBalance $b) => [
                $b->employee->name, $b->leaveType?->name, $b->year, $this->num((float) $b->balance),
                $b->carried_forward === null ? '-' : $this->num((float) $b->carried_forward),
            ])->values()->all();

        $this->line('Balances below zero (days used from a carry that a later change took away; HR to settle):');
        $rows === []
            ? $this->line('  none')
            : $this->table(['Person', 'Type', 'Year', 'Left', 'Carried now'], $rows);
    }

    private function approvedOrPendingIn(Employee $employee, LeaveType $type, int $year): float
    {
        return (float) LeaveRequest::with('leaveType')->where('employee_id', $employee->id)
            ->whereIn('status', ['approved', ...LeaveLedger::PENDING])
            ->whereHas('leaveType', fn ($t) => $t->where(fn ($w) => $w->whereKey($type->id)->orWhere('deducts_from_leave_type_id', $type->id)))
            ->whereDate('date_from', '<=', $year.'-12-31')->whereDate('date_to', '>=', $year.'-01-01')
            // Approved by the old code (no charge recorded): those days came off the old
            // single balance, now the 2026 row, so they are not spent from $year again.
            ->where(fn ($q) => $q->where('status', '!=', 'approved')->orWhereNotNull('charged'))
            ->get()->sum(fn (LeaveRequest $r) => LeaveLedger::daysByYear($r)[$year] ?? 0.0);
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1), '0'), '.') ?: '0';
    }
}
