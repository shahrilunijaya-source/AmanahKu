<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Leave by calendar year. Every leave day is charged to the balance of the year it falls
 * in, whatever year it was applied or approved in, and a request crossing 31 December is
 * split by day between the two years. One leave_balances row per person, type and year
 * holds what is left of that year; HR-granted quota (Replacement) is not yearly and keeps
 * one row with no year.
 *
 * A year's total is the person's own figure when HR set one, otherwise the leave type's
 * length-of-service tier, otherwise its flat entitlement.
 */
class LeaveLedger
{
    /** Pending = still awaiting a decision; these days are counted as spent when applying. */
    public const PENDING = ['submitted', 'verified'];

    /**
     * The first year the length-of-service rules apply. 2026 balances were entered by hand
     * before the rules existed and keep the flat entitlement they were set against.
     */
    public const RULES_FROM = 2027;

    /**
     * The year the release stamped on every balance row that existed before it. The old
     * code kept one row per person and type, so whatever it charged came off this row.
     */
    public const LEGACY_YEAR = 2026;

    /** Tries for a transaction MySQL ends with a deadlock before the error reaches the person. */
    public const ATTEMPTS = 3;

    /**
     * Lock the person's employee row: the first statement of every transaction that reads
     * or writes their balances. MySQL's REPEATABLE READ fixes a transaction's snapshot at
     * its first plain read, so a lock taken later would still read the pending days as
     * they were before a parallel request committed. Taken first, it queues parallel
     * requests for the same person, and their first use of a new year row cannot deadlock.
     */
    public static function lockPerson(int $employeeId): void
    {
        Employee::withoutGlobalScopes()->whereKey($employeeId)->lockForUpdate()->value('id');
    }

    /**
     * Completed years of service on 31 December of $year, so a tier reached at any time in
     * the year counts for the whole year. No joined date counts as 0 (the lowest tier).
     */
    public static function serviceYears(?Carbon $joinedAt, int $year): int
    {
        if ($joinedAt === null) {
            return 0;
        }

        $asOf = Carbon::create($year, 12, 31);
        $years = $asOf->year - $joinedAt->year;
        if ($asOf->format('md') < $joinedAt->format('md')) {
            $years--;
        }

        return max(0, $years);
    }

    /** The tier's days for $years of service, or null when the type has no tiers. */
    public static function tierDays(LeaveType $type, int $years): ?float
    {
        $days = null;
        foreach ($type->serviceTiers() as $tier) {
            if ($years >= $tier['years']) {
                $days = $tier['days'];
            }
        }

        return $days;
    }

    /** What the rules give this person for the year, ignoring any total HR typed by hand. */
    public static function ruleEntitlement(Employee $employee, LeaveType $type, int $year): float
    {
        $tier = $year >= self::RULES_FROM ? self::tierDays($type, self::serviceYears($employee->joined_at, $year)) : null;

        return $tier ?? (float) $type->entitlement;
    }

    /**
     * A joined date changed: this year's and later rows that follow the rules move by the
     * difference in entitlement, so days already taken stay taken. Rows with a total HR
     * typed by hand, accruing types and granted quota do not move. Returns rows moved.
     */
    public static function followJoinedDate(Employee $employee, ?Carbon $previousJoinedAt): int
    {
        $before = $employee->replicate();
        $before->joined_at = $previousJoinedAt;

        $moved = 0;
        self::inTenantOf($employee, fn () => DB::transaction(function () use ($employee, $before, &$moved): void {
            self::lockPerson($employee->id);
            self::followJoinedDateRows($employee, $before, $moved);
        }, self::ATTEMPTS));

        return $moved;
    }

    /**
     * Audit lines are tenant-owned; a write path with no active tenant (an import or
     * console command) borrows the employee's for the duration.
     */
    private static function inTenantOf(Employee $employee, callable $callback): void
    {
        $context = app(CurrentTenant::class);
        $borrowed = ! $context->check();
        if ($borrowed) {
            $context->set($employee->tenant);
        }

        try {
            $callback();
        } finally {
            if ($borrowed) {
                $context->set(null);
            }
        }
    }

    private static function followJoinedDateRows(Employee $employee, Employee $before, int &$moved): void
    {
        $rows = LeaveBalance::with('leaveType')->where('employee_id', $employee->id)
            ->whereNull('entitlement')->where('year', '>=', max(now()->year, self::RULES_FROM))
            ->lockForUpdate()->get();

        foreach ($rows as $row) {
            $type = $row->leaveType;
            if ($type === null || $type->accrues() || $type->is_hr_granted_only) {
                continue;
            }

            $was = self::ruleEntitlement($before, $type, $row->year);
            $now = self::ruleEntitlement($employee, $type, $row->year);
            if (abs($now - $was) < 0.001) {
                continue;
            }

            // The real figure, below zero included: days already taken over the new total
            // are HR's to settle (leave:year-report lists them), not to write off here.
            $row->update(['balance' => (float) $row->balance + $now - $was]);
            AuditLog::record('Leave entitlement followed joined date', $employee->name.' · '.$type->name.' '.$row->year
                .' · '.rtrim(rtrim(number_format($was, 1), '0'), '.').' → '.rtrim(rtrim(number_format($now, 1), '0'), '.').' days');
            $moved++;
        }
    }

    /** The year's total: the person's own figure when HR set one, else the rule. */
    public static function entitlementFor(Employee $employee, LeaveType $type, int $year, ?LeaveBalance $row = null): float
    {
        if ($row?->entitlement !== null) {
            return (float) $row->entitlement;
        }

        return self::ruleEntitlement($employee, $type, $year);
    }

    /** A year row starts at the year's total; an accruing type starts at 0 and earns it monthly. */
    public static function openingBalance(Employee $employee, LeaveType $type, int $year): float
    {
        return $type->accrues() ? 0.0 : self::ruleEntitlement($employee, $type, $year);
    }

    /**
     * The type applies to this person: HR ticked it on Leave Setup, stored as a balance row.
     * Their latest row up to this year decides (HR unticking keeps the row, marked
     * opted_out); with only a later row (opened early), that row does.
     */
    public static function isEligible(Employee $employee, LeaveType $type): bool
    {
        $rows = fn () => LeaveBalance::where('employee_id', $employee->id)->where('leave_type_id', $type->id);
        if ($type->is_hr_granted_only) {
            return $rows()->whereNull('year')->exists();
        }

        // The latest year up to this one decides, so an untick is not undone by an older row.
        $latest = $rows()->whereNotNull('year')->where('year', '<=', now()->year)->orderByDesc('year')->first(['opted_out']);
        if ($latest !== null) {
            return ! $latest->opted_out;
        }

        return $rows()->where('opted_out', false)->exists();
    }

    /**
     * The person's balance row for $type and $year, opened from the rules on first use, with
     * last year's carry-forward added once that year is over. Null when the type does not
     * apply to them, and for a past year they have no row for: the rules never open a year
     * that is already over (its days were never granted). With $create false a missing row comes back unsaved (for previews that
     * must not write); with $lock the row is locked for the rest of the transaction.
     */
    public static function rowFor(Employee $employee, LeaveType $type, int $year, bool $lock = false, bool $create = true): ?LeaveBalance
    {
        $query = fn () => LeaveBalance::where('employee_id', $employee->id)->where('leave_type_id', $type->id)
            ->when($type->is_hr_granted_only, fn ($q) => $q->whereNull('year'), fn ($q) => $q->where('year', $year));

        $row = ($lock ? $query()->lockForUpdate() : $query())->first();

        if ($row === null) {
            if ($type->is_hr_granted_only || $year < now()->year || ! self::isEligible($employee, $type)) {
                return null;
            }

            $values = ['balance' => self::openingBalance($employee, $type, $year)];
            if (! $create) {
                return new LeaveBalance(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year] + $values);
            }

            LeaveBalance::createOrFirst(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year], $values);
            $row = ($lock ? $query()->lockForUpdate() : $query())->first();
        }

        // Unticked on Leave Setup: no entitlement to charge. A cancel hands days back to the
        // row itself (see refund()), never through here.
        if ($row?->opted_out) {
            return null;
        }

        if ($create && $row !== null) {
            self::rollIn($row, $type);
        }

        return $row;
    }

    /**
     * Add last year's unused days to this year's row, up to the type's max_carry_forward
     * (empty = nothing carries), once last year is over. Runs once per row: the
     * carried_forward stamp is set in the same conditional update that adds the days. A
     * later change to last year's balance reworks the carry (see recarry()).
     */
    public static function rollIn(LeaveBalance $row, LeaveType $type): void
    {
        if ($row->year === null || $row->carried_forward !== null || $row->opted_out || $row->year > now()->year) {
            return;
        }

        $previous = LeaveBalance::where('employee_id', $row->employee_id)->where('opted_out', false)
            ->where('leave_type_id', $row->leave_type_id)->where('year', $row->year - 1)->value('balance');
        $carried = min(max(0.0, (float) $previous), (float) ($type->max_carry_forward ?? 0));

        $done = LeaveBalance::whereKey($row->id)->whereNull('carried_forward')->update([
            'carried_forward' => $carried,
            'balance' => DB::raw('balance + '.sprintf('%.1F', $carried)),
        ]);

        if ($done > 0) {
            $row->refresh();
        }
    }

    /**
     * Last year's balance moved after it was carried into this one (2026 leave approved
     * in January, say): work the carry out again from the real balance, at the type's
     * current cap, and move this year's balance by the difference. Days already used from
     * a carry that no longer exists are not hidden: the balance may go below zero, which
     * the audit log and leave:year-report show HR. Called from LeaveBalance's updated event.
     */
    public static function recarry(LeaveBalance $previous): void
    {
        // Nothing carries into a year that has not started yet.
        if ($previous->year === null || $previous->year + 1 > now()->year) {
            return;
        }

        $row = LeaveBalance::with('leaveType')->where('employee_id', $previous->employee_id)
            ->where('leave_type_id', $previous->leave_type_id)->where('year', $previous->year + 1)
            ->whereNotNull('carried_forward')->lockForUpdate()->first();
        $type = $row?->leaveType;
        if ($row === null || $type === null) {
            return;
        }

        $carried = $previous->opted_out ? 0.0 : min(max(0.0, (float) $previous->balance), (float) ($type->max_carry_forward ?? 0));
        $was = (float) $row->carried_forward;
        if (abs($carried - $was) < 0.001) {
            return;
        }

        $employee = $row->employee;
        $row->update(['carried_forward' => $carried, 'balance' => (float) $row->balance + $carried - $was]);

        if ($employee !== null) {
            $num = fn (float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.');
            self::inTenantOf($employee, fn () => AuditLog::record('Carry-forward reworked',
                $employee->name.' · '.$type->name.' '.$row->year.' · carried '.$num($was).' → '.$num($carried)
                .' days · '.$num((float) $row->balance).' left'));
        }
    }

    /**
     * Hand back what an approved request took. A request approved by this code records
     * its charge, entry by entry. One approved before it took all its days from the
     * person's single balance row, now their LEGACY_YEAR row, so that is where they go
     * back, whatever year the dates are in.
     */
    public static function refund(LeaveRequest $request): void
    {
        $employee = $request->employee;
        if ($employee === null) {
            return;
        }

        if ($request->charged === null) {
            $type = $request->leaveType ? self::balanceTypeOf($request->leaveType) : null;
            $entries = $type ? [[$type->id, $type->is_hr_granted_only ? null : self::LEGACY_YEAR, (float) $request->days]] : [];
        } else {
            $entries = $request->charged;
        }

        foreach ($entries as [$typeId, $year, $days]) {
            $type = LeaveType::find($typeId);
            if ($type === null || $days <= 0) {
                continue;
            }

            $row = LeaveBalance::where('employee_id', $employee->id)->where('leave_type_id', $type->id)
                ->when($year === null, fn ($q) => $q->whereNull('year'), fn ($q) => $q->where('year', $year))
                ->lockForUpdate()->first();
            $row?->increment('balance', (float) $days);
        }
    }

    /**
     * The person's own pending or approved leave sharing a date with $from..$to, as the
     * shared stretch of each. Two half days on the same date do not clash when one is the
     * morning and the other the afternoon.
     *
     * @return list<array{from: Carbon, to: Carbon}>
     */
    public static function overlaps(Employee $employee, Carbon $from, Carbon $to, ?string $halfDayPeriod): array
    {
        return LeaveRequest::where('employee_id', $employee->id)
            ->whereIn('status', [...self::PENDING, 'approved'])
            ->whereDate('date_from', '<=', $to->toDateString())
            ->whereDate('date_to', '>=', $from->toDateString())
            ->orderBy('date_from')
            ->get()
            ->reject(fn (LeaveRequest $r) => $halfDayPeriod !== null && $r->isHalfDay() && $r->half_day_period !== $halfDayPeriod)
            ->map(fn (LeaveRequest $r) => [
                'from' => $r->date_from->max($from)->copy(),
                'to' => $r->date_to->min($to)->copy(),
            ])
            ->values()->all();
    }

    /**
     * Open $year for every active person who held a row last year and whose $year is not
     * open yet (no row, or a row opened early, in December, that has not taken its carry),
     * so Leave Setup, payslips, approval rows and the dashboard read the new year even when
     * the 1 January job did not run. Cheap when there is nothing to open. Returns people opened.
     */
    public static function openYearForStaff(int $year): int
    {
        if ($year > now()->year) {
            return 0;
        }

        $people = Employee::active()
            ->whereHas('allLeaveBalances', fn ($q) => $q->where('year', $year - 1)->where('opted_out', false)
                ->whereHas('leaveType', fn ($t) => $t->whereNull('deducts_from_leave_type_id')->where('is_hr_granted_only', false))
                ->whereNotExists(fn ($n) => $n->from('leave_balances as opened')
                    ->whereColumn('opened.employee_id', 'leave_balances.employee_id')
                    ->whereColumn('opened.leave_type_id', 'leave_balances.leave_type_id')
                    ->where('opened.year', $year)
                    ->where(fn ($w) => $w->whereNotNull('opened.carried_forward')->orWhere('opened.opted_out', true))))
            ->get();

        foreach ($people as $employee) {
            self::openYear($employee, $year);
        }

        return $people->count();
    }

    /**
     * Open this year's row of every yearly type the person holds, so screens read this
     * year's numbers even before the 1 January job has run. Idempotent.
     */
    public static function openYear(Employee $employee, int $year): void
    {
        $typeIds = LeaveBalance::where('employee_id', $employee->id)->whereNotNull('year')->distinct()->pluck('leave_type_id');
        $types = LeaveType::whereIn('id', $typeIds)->where('is_hr_granted_only', false)->whereNull('deducts_from_leave_type_id')->get();
        $missing = $types->pluck('id')->diff(
            LeaveBalance::where('employee_id', $employee->id)->where('year', $year)
                ->where(fn ($q) => $q->whereNotNull('carried_forward')->orWhere('opted_out', true))->pluck('leave_type_id')
        );
        if ($missing->isEmpty() && $year <= now()->year) {
            return;
        }

        DB::transaction(function () use ($employee, $types, $year): void {
            self::lockPerson($employee->id);
            foreach ($types as $type) {
                self::rowFor($employee, $type, $year);
            }
        }, self::ATTEMPTS);
    }

    /** The type whose balance a request of $type spends: its own, or the one it deducts from (Emergency → Annual). */
    public static function balanceTypeOf(LeaveType $type): ?LeaveType
    {
        return $type->deducts_from_leave_type_id ? LeaveType::find($type->deducts_from_leave_type_id) : $type;
    }

    /**
     * What a request costs on each date, Y-m-d => days, the same arithmetic as the day count
     * on the form: half day 0.5, calendar-day types every day, otherwise the work-day map.
     *
     * @return array<string, float>
     */
    public static function fractionsOf(LeaveRequest $request): array
    {
        if ($request->isHalfDay()) {
            return [$request->date_from->toDateString() => 0.5];
        }

        if ($request->leaveType?->counts_calendar_days) {
            $dates = [];
            for ($d = $request->date_from->copy(); $d->lte($request->date_to); $d->addDay()) {
                $dates[$d->toDateString()] = 1.0;
            }

            return $dates;
        }

        return LeaveRequest::dayFractions($request->date_from, $request->date_to);
    }

    /**
     * A request's days per calendar year. The stored day count is what was charged, so any
     * difference from today's calendar (a holiday added since) goes on the last year and
     * the total always matches what the approval took.
     *
     * @return array<int, float>
     */
    public static function daysByYear(LeaveRequest $request): array
    {
        $byYear = [];
        foreach (self::fractionsOf($request) as $date => $fraction) {
            $year = (int) substr($date, 0, 4);
            $byYear[$year] = ($byYear[$year] ?? 0.0) + $fraction;
        }

        if ($byYear === []) {
            return [$request->date_from->year => (float) $request->days];
        }

        $last = array_key_last($byYear);
        $byYear[$last] = max(0.0, $byYear[$last] + (float) $request->days - array_sum($byYear));

        return $byYear;
    }

    /**
     * Approved leave with days in the year after LEGACY_YEAR and no recorded charge: the old
     * code took all of it from the single balance, now the LEGACY_YEAR row. The one rule for
     * leave:correct-year-charges and HR's "2027 leave paid from 2026" filter. Pass the
     * balance type when it is already known, to save a lookup per request.
     */
    public static function paidFromLegacyYear(LeaveRequest $request, ?LeaveType $balanceType = null): bool
    {
        $type = $request->leaveType;
        if ($request->status !== 'approved' || $request->charged !== null || $type === null || $type->is_unpaid
            || $request->date_to->year <= self::LEGACY_YEAR) {
            return false;
        }
        $balanceType ??= self::balanceTypeOf($type);

        return $balanceType !== null && ! $balanceType->is_hr_granted_only && self::legacyChargedNextYearDays($request) > 0;
    }

    /** Days of the request dated in the year after LEGACY_YEAR, which an uncharged approval took from LEGACY_YEAR. */
    public static function legacyChargedNextYearDays(LeaveRequest $request): float
    {
        // Wholly inside the next year: every day is in it, no calendar lookup needed.
        if ($request->date_from->year === self::LEGACY_YEAR + 1 && $request->date_to->year === self::LEGACY_YEAR + 1) {
            return (float) $request->days;
        }

        return min((float) $request->days, (float) (self::daysByYear($request)[self::LEGACY_YEAR + 1] ?? 0.0));
    }

    /**
     * Approved Unpaid leave days per person that fall in $year, for every id given (0 when
     * none). Counts the Unpaid rows an approval split off when a balance ran short, since
     * each is a request of its own. A request inside the year counts its stored days, as
     * charged; one across 31 December is split by daysByYear(). One query for everyone.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, float>
     */
    public static function unpaidDaysUsed(array $employeeIds, int $year): array
    {
        $used = array_fill_keys($employeeIds, 0.0);
        if ($employeeIds === []) {
            return $used;
        }

        LeaveRequest::with('leaveType')->whereIn('employee_id', $employeeIds)->where('status', 'approved')
            ->whereHas('leaveType', fn ($q) => $q->where('is_unpaid', true))
            ->whereDate('date_from', '<=', "{$year}-12-31")->whereDate('date_to', '>=', "{$year}-01-01")
            ->get()
            ->each(function (LeaveRequest $r) use (&$used, $year): void {
                $days = $r->date_from->year === $year && $r->date_to->year === $year
                    ? (float) $r->days
                    : (self::daysByYear($r)[$year] ?? 0.0);
                $used[$r->employee_id] = ($used[$r->employee_id] ?? 0.0) + $days;
            });

        return $used;
    }

    /**
     * Days of pending requests that spend $balanceType's year $year, the request $exceptId
     * left out.
     */
    public static function pendingDays(Employee $employee, LeaveType $balanceType, int $year, ?int $exceptId = null): float
    {
        return (float) LeaveRequest::with('leaveType')
            ->where('employee_id', $employee->id)
            ->whereIn('status', self::PENDING)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->whereHas('leaveType', fn ($t) => $t->where(fn ($w) => $w->whereKey($balanceType->id)->orWhere('deducts_from_leave_type_id', $balanceType->id)))
            ->whereDate('date_from', '<=', $year.'-12-31')
            ->whereDate('date_to', '>=', $year.'-01-01')
            ->get()
            ->sum(fn (LeaveRequest $r) => self::daysByYear($r)[$year] ?? 0.0);
    }

    /**
     * Walk the dates in order: a date is paid while its year's balance still covers it,
     * and once a year runs short the rest of that year is unpaid (a stranded half day stays
     * on the balance rather than paying a later date). Consecutive dates with the same
     * outcome form one segment; a paid segment may cross 31 December.
     *
     * @param  array<string, float>  $fractions  Y-m-d => days
     * @param  array<int, float>  $available  year => days the balance can pay
     * @return list<array{from: string, to: string, paid: bool, days: float, byYear: array<int, float>}>
     */
    public static function split(array $fractions, array $available): array
    {
        ksort($fractions);
        $short = [];
        $segments = [];

        foreach ($fractions as $date => $fraction) {
            $year = (int) substr($date, 0, 4);
            $paid = ! isset($short[$year]) && ($available[$year] ?? 0.0) + 1e-9 >= $fraction;
            if ($paid) {
                $available[$year] = ($available[$year] ?? 0.0) - $fraction;
            } else {
                $short[$year] = true;
            }

            $last = array_key_last($segments);
            if ($last !== null && $segments[$last]['paid'] === $paid) {
                $segments[$last]['to'] = $date;
                $segments[$last]['days'] += $fraction;
                $segments[$last]['byYear'][$year] = ($segments[$last]['byYear'][$year] ?? 0.0) + $fraction;
            } else {
                $segments[] = ['from' => $date, 'to' => $date, 'paid' => $paid, 'days' => $fraction, 'byYear' => [$year => $fraction]];
            }
        }

        return $segments;
    }

    /**
     * How a request would be charged now: the year rows it spends, and its days split into
     * paid and unpaid segments. hasQuota is false for a type that carries no balance for
     * this person (Unpaid, a type with no rows), which is never split. With $countPending
     * the other pending requests' days are counted as spent (the applying view); approval
     * charges against the balance alone, first approved first served.
     *
     * @return array{balanceType: ?LeaveType, rows: array<int, ?LeaveBalance>, hasQuota: bool, segments: list<array{from: string, to: string, paid: bool, days: float, byYear: array<int, float>}>}
     */
    public static function plan(LeaveRequest $request, bool $lock = false, bool $countPending = false, bool $create = true): array
    {
        $type = $request->leaveType;
        $balanceType = $type ? self::balanceTypeOf($type) : null;
        $fractions = self::fractionsOf($request);

        // A request with no chargeable date (only days off) still belongs to its first day's year.
        $years = array_values(array_unique(array_map(fn (string $d) => (int) substr($d, 0, 4), array_keys($fractions)))) ?: [$request->date_from->year];
        sort($years);

        $rows = [];
        foreach ($years as $year) {
            $rows[$year] = $balanceType && ! $balanceType->is_hr_granted_only
                ? self::rowFor($request->employee, $balanceType, $year, $lock, $create)
                : null;
        }

        // An unticked (opted-out) row still means the type has a balance for this person,
        // one of zero: its days are refused or unpaid, never free.
        $hasQuota = array_filter($rows) !== [] || ($type?->deducts_from_leave_type_id !== null)
            || ($balanceType && ! $balanceType->is_hr_granted_only
                && LeaveBalance::where('employee_id', $request->employee_id)->where('leave_type_id', $balanceType->id)->where('opted_out', true)->exists());
        if (! $hasQuota) {
            $byYear = [];
            foreach ($fractions as $date => $fraction) {
                $byYear[(int) substr($date, 0, 4)] = ($byYear[(int) substr($date, 0, 4)] ?? 0.0) + $fraction;
            }

            return ['balanceType' => $balanceType, 'rows' => $rows, 'hasQuota' => false, 'segments' => $fractions === [] ? [] : [[
                'from' => array_key_first($fractions), 'to' => array_key_last($fractions), 'paid' => true,
                'days' => array_sum($fractions), 'byYear' => $byYear,
            ]]];
        }

        $available = [];
        foreach ($rows as $year => $row) {
            $available[$year] = $row === null ? 0.0 : max(0.0, (float) $row->balance
                - ($countPending && $balanceType ? self::pendingDays($request->employee, $balanceType, $year, $request->id) : 0.0));
        }

        // The stored day count is what was applied for; a calendar change since (a holiday
        // added) is settled on the last stretch, so the plan always adds up to it.
        $segments = self::split($fractions, $available);
        if ($segments !== []) {
            $last = array_key_last($segments);
            $diff = (float) $request->days - (float) array_sum(array_column($segments, 'days'));
            $lastYear = array_key_last($segments[$last]['byYear']);
            $segments[$last]['days'] = max(0.0, $segments[$last]['days'] + $diff);
            $segments[$last]['byYear'][$lastYear] = max(0.0, $segments[$last]['byYear'][$lastYear] + $diff);
        }

        return ['balanceType' => $balanceType, 'rows' => $rows, 'hasQuota' => true, 'segments' => $segments];
    }

    /**
     * What the apply form reasons about, per balance type the person holds and per year
     * from last year to two years ahead: the year's total, what is left, and what is free to
     * apply for once pending requests are counted. Nothing is written: a year not opened yet
     * shows what it will open with. A past year the person had no row for is left out.
     *
     * @return array<int, array<int, array{quota: float, left: float, free: float}>>
     */
    public static function yearsFor(Employee $employee): array
    {
        $typeIds = LeaveBalance::where('employee_id', $employee->id)->whereNotNull('year')->distinct()->pluck('leave_type_id');
        $types = LeaveType::whereIn('id', $typeIds)->where('is_hr_granted_only', false)->whereNull('deducts_from_leave_type_id')->get();

        $out = [];
        foreach ($types as $type) {
            for ($year = now()->year - 1; $year <= now()->year + 2; $year++) {
                $row = self::rowFor($employee, $type, $year, create: false);
                if ($row === null || $row->opted_out || ($year < now()->year && ! $row->exists)) {
                    continue;
                }

                $out[$type->id][$year] = [
                    'quota' => self::entitlementFor($employee, $type, $year, $row) + (float) $row->carried_forward,
                    'left' => (float) $row->balance,
                    'free' => max(0.0, (float) $row->balance - self::pendingDays($employee, $type, $year)),
                ];
            }
        }

        return $out;
    }

    /**
     * Paid days per year and unpaid days of a plan, for the one-line summary the person
     * and the approver read.
     *
     * @param  list<array{paid: bool, days: float, byYear: array<int, float>}>  $segments
     * @return array{paid: array<int, float>, unpaid: float}
     */
    public static function summary(array $segments): array
    {
        $paid = [];
        $unpaid = 0.0;
        foreach ($segments as $segment) {
            if (! $segment['paid']) {
                $unpaid += $segment['days'];

                continue;
            }
            foreach ($segment['byYear'] as $year => $days) {
                $paid[$year] = ($paid[$year] ?? 0.0) + $days;
            }
        }
        ksort($paid);

        return ['paid' => $paid, 'unpaid' => $unpaid];
    }

    /**
     * The request's days as the person and the approver read them: consecutive dates with
     * the same year and the same outcome (paid off the balance, or unpaid) form one line.
     *
     * @param  list<array{from: string, to: string, paid: bool, days: float, byYear: array<int, float>}>  $segments
     * @return list<array{from: string, to: string, year: int, paid: bool, days: float}>
     */
    public static function dayLines(LeaveRequest $request, array $segments): array
    {
        $lines = [];
        foreach (self::fractionsOf($request) as $date => $fraction) {
            $paid = true;
            foreach ($segments as $segment) {
                if ($date >= $segment['from'] && $date <= $segment['to']) {
                    $paid = $segment['paid'];
                    break;
                }
            }
            $year = (int) substr($date, 0, 4);
            $last = array_key_last($lines);
            if ($last !== null && $lines[$last]['year'] === $year && $lines[$last]['paid'] === $paid) {
                $lines[$last]['to'] = $date;
                $lines[$last]['days'] += $fraction;
            } else {
                $lines[] = ['from' => $date, 'to' => $date, 'year' => $year, 'paid' => $paid, 'days' => $fraction];
            }
        }

        return $lines;
    }

    /**
     * "29 Dec: Annual 2026. 30–31 Dec: Unpaid. 1–5 Jan: Annual 2027", in English or Malay.
     *
     * @param  list<array{from: string, to: string, year: int, paid: bool}>  $lines
     */
    public static function dayListText(array $lines, string $balanceName, string $lang): string
    {
        $ms = $lang === 'ms';
        $name = $ms ? LeaveType::malayName($balanceName) : LeaveType::bareName($balanceName);

        return collect($lines)->map(fn (array $line) => self::rangeText(Carbon::parse($line['from']), Carbon::parse($line['to']), $lang)
            .': '.($line['paid'] ? $name.' '.$line['year'] : ($ms ? 'Tanpa gaji' : 'Unpaid')))->implode('. ');
    }

    /**
     * The picture partials.leave-day-tiles draws, for a request already sent: a tile per
     * calendar day from the first day to the last, saying what pays for it, then each
     * year's balance before and after. Built from what the ledger already says, never a
     * second calculation: a pending request from plan() (what approving would do now), an
     * approved one from what its rows were charged. sr and unpaidText are the same facts as
     * words, in both languages, for screen readers and pages read without the tiles.
     *
     * @return array{tiles: list<array{d: string, k: string, y: string, f: float, h: ?string}>, name: array{en: string, ms: string, enFull: string, msFull: string}, bal: list<array{y: string, before: float, after: float}>, unpaid: float, sr: array{en: string, ms: string}, unpaidText: array{en: string, ms: string}}|null
     */
    public static function dayModel(LeaveRequest $request): ?array
    {
        $type = $request->leaveType;
        if (! $type || ! $request->employee) {
            return null;
        }

        $parts = $request->wholeRequest();
        $from = $request->date_from->copy();
        $to = $request->wholeDateTo()->copy();
        $holidays = PublicHoliday::whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->get(['date', 'name'])->mapWithKeys(fn (PublicHoliday $h) => [$h->date->toDateString() => $h->name])->all();

        // Y-m-d => [kind, year shown, days]: kind a/b paid off a balance (b a later year's),
        // u unpaid, p a type with no yearly balance.
        $charged = [];
        $bal = [];
        $balanceName = self::balanceTypeOf($type)->name ?? $type->name;
        $later = fn (int $year): string => $year > now()->year ? 'b' : 'a';

        if ($request->status === 'approved') {
            foreach ($parts as $part) {
                $partType = $part->leaveType;
                $entries = $part->charged;
                if ($entries === null && $partType && ! $partType->is_hr_granted_only && ! $partType->is_unpaid) {
                    // Approved before charges were recorded: it came off the 2026 balance.
                    $entries = [[self::balanceTypeOf($partType)?->id, self::LEGACY_YEAR, (float) $part->days]];
                }
                $years = collect($entries ?? [])->pluck(1)->filter()->map(fn ($y) => (int) $y)->unique()->all();
                if ($partType && ! $partType->is_unpaid) {
                    $balanceName = self::balanceTypeOf($partType)->name ?? $partType->name;
                }
                foreach (self::fractionsOf($part) as $date => $fraction) {
                    $year = (int) substr($date, 0, 4);
                    $charged[$date] = match (true) {
                        (bool) $partType?->is_unpaid => ['u', $year, $fraction],
                        $years === [] => ['p', $year, $fraction],
                        // A legacy row charged 2026 whatever the date.
                        default => in_array($year, $years, true)
                            ? [$later($year), $year, $fraction]
                            : [$later(max($years)), max($years), $fraction],
                    };
                }
            }
        } else {
            $plan = self::plan($request, create: false);
            if ($plan['hasQuota']) {
                $paidByYear = self::summary($plan['segments'])['paid'];
                $fractions = self::fractionsOf($request);
                foreach (self::dayLines($request, $plan['segments']) as $line) {
                    foreach ($fractions as $date => $fraction) {
                        if ($date >= $line['from'] && $date <= $line['to']) {
                            $charged[$date] = [$line['paid'] ? $later($line['year']) : 'u', $line['year'], $fraction];
                        }
                    }
                }
                foreach ($plan['rows'] as $year => $row) {
                    if ($row !== null && ! $row->opted_out) {
                        $bal[] = ['y' => (string) $year, 'before' => (float) $row->balance, 'after' => (float) $row->balance - ($paidByYear[$year] ?? 0.0)];
                    }
                }
            } else {
                $kind = $type->is_unpaid ? 'u' : 'p';
                foreach (self::fractionsOf($request) as $date => $fraction) {
                    $charged[$date] = [$kind, (int) substr($date, 0, 4), $fraction];
                }
                // A granted quota (Replacement) has one balance, not one per year.
                $row = $type->is_hr_granted_only ? self::rowFor($request->employee, $type, $request->date_from->year, create: false) : null;
                if ($row) {
                    $bal[] = ['y' => '', 'before' => (float) $row->balance, 'after' => (float) $row->balance - (float) $request->days];
                }
            }
        }

        $tiles = [];
        $unpaid = 0.0;
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $date = $d->toDateString();
            if (! isset($charged[$date])) {
                $tiles[] = ['d' => $date, 'k' => 'off', 'y' => (string) $d->year, 'f' => 0.0, 'h' => $holidays[$date] ?? null];

                continue;
            }
            [$kind, $year, $fraction] = $charged[$date];
            $unpaid += $kind === 'u' ? $fraction : 0.0;
            $tiles[] = ['d' => $date, 'k' => $kind, 'y' => (string) $year, 'f' => (float) $fraction, 'h' => null];
        }

        $num = fn (float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.');
        $lines = [];
        foreach ($tiles as $tile) {
            if ($tile['k'] === 'off') {
                continue;
            }
            $paid = $tile['k'] !== 'u';
            $last = array_key_last($lines);
            if ($last !== null && $lines[$last]['paid'] === $paid && $lines[$last]['year'] === (int) $tile['y'] && $lines[$last]['p'] === ($tile['k'] === 'p')) {
                $lines[$last]['to'] = $tile['d'];
            } else {
                $lines[] = ['from' => $tile['d'], 'to' => $tile['d'], 'year' => (int) $tile['y'], 'paid' => $paid, 'p' => $tile['k'] === 'p'];
            }
        }
        $sr = [];
        foreach (['en', 'ms'] as $lang) {
            // A type with no yearly balance reads without a year ("4 Jan: Medical").
            $sr[$lang] = collect($lines)->map(fn (array $line) => $line['p']
                ? self::rangeText(Carbon::parse($line['from']), Carbon::parse($line['to']), $lang).': '.($lang === 'ms' ? LeaveType::malayName($balanceName) : LeaveType::bareName($balanceName))
                : self::dayListText([$line], $balanceName, $lang))->implode('. ').'.';
        }

        return [
            'tiles' => $tiles,
            'name' => LeaveType::tileNames($balanceName),
            'bal' => $request->status === 'approved' ? [] : $bal,
            'unpaid' => $unpaid,
            'sr' => $sr,
            'unpaidText' => [
                'en' => $unpaid > 0 ? $num($unpaid).' '.($unpaid == 1 ? 'day' : 'days').' unpaid: no pay for '.($unpaid == 1 ? 'that day' : 'those days').'.' : '',
                'ms' => $unpaid > 0 ? $num($unpaid).' hari tanpa gaji: gaji tidak dibayar untuk hari itu.' : '',
            ],
        ];
    }

    /** "29 Dec", "30–31 Dec" or "29 Dec – 2 Jan", with Malay month names for 'ms'. */
    public static function rangeText(Carbon $from, Carbon $to, string $lang): string
    {
        $months = $lang === 'ms' ? ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'] : null;
        $day = fn (Carbon $d): string => $d->day.' '.($months ? $months[$d->month - 1] : $d->format('M'));

        return match (true) {
            $from->isSameDay($to) => $day($from),
            $from->month === $to->month && $from->year === $to->year => $from->day.'–'.$day($to),
            default => $day($from).' – '.$day($to),
        };
    }
}
