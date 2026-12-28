<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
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

        // The audit line is tenant-owned; a write path with no active tenant (an import
        // command) borrows the employee's for the duration.
        $context = app(CurrentTenant::class);
        $borrowed = ! $context->check();
        if ($borrowed) {
            $context->set($employee->tenant);
        }

        $moved = 0;
        try {
            DB::transaction(function () use ($employee, $before, &$moved): void {
                self::followJoinedDateRows($employee, $before, $moved);
            });
        } finally {
            if ($borrowed) {
                $context->set(null);
            }
        }

        return $moved;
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

            $row->update(['balance' => max(0, (float) $row->balance + $now - $was)]);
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

    /** The type applies to this person: HR ticked it on Leave Setup, stored as a balance row in some year. */
    public static function isEligible(Employee $employee, LeaveType $type): bool
    {
        return LeaveBalance::where('employee_id', $employee->id)->where('leave_type_id', $type->id)->exists();
    }

    /**
     * The person's balance row for $type and $year, opened from the rules on first use, with
     * last year's carry-forward added once that year is over. Null when the type does not
     * apply to them. With $create false a missing row comes back unsaved (for previews that
     * must not write); with $lock the row is locked for the rest of the transaction.
     */
    public static function rowFor(Employee $employee, LeaveType $type, int $year, bool $lock = false, bool $create = true): ?LeaveBalance
    {
        $query = fn () => LeaveBalance::where('employee_id', $employee->id)->where('leave_type_id', $type->id)
            ->when($type->is_hr_granted_only, fn ($q) => $q->whereNull('year'), fn ($q) => $q->where('year', $year));

        $row = ($lock ? $query()->lockForUpdate() : $query())->first();

        if ($row === null) {
            if ($type->is_hr_granted_only || ! self::isEligible($employee, $type)) {
                return null;
            }

            $values = ['balance' => self::openingBalance($employee, $type, $year)];
            if (! $create) {
                return new LeaveBalance(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year] + $values);
            }

            LeaveBalance::createOrFirst(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year], $values);
            $row = ($lock ? $query()->lockForUpdate() : $query())->first();
        }

        if ($create && $row !== null) {
            self::rollIn($row, $type);
        }

        return $row;
    }

    /**
     * Add last year's unused days to this year's row, up to the type's max_carry_forward
     * (empty = nothing carries), once last year is over. Runs once per row: the
     * carried_forward stamp is set in the same conditional update that adds the days.
     *
     * shortcut: a change to last year's balance after it was carried (a late cancel) does
     * not move the carry; HR adjusts on Leave Setup. Upgrade if that becomes common.
     */
    public static function rollIn(LeaveBalance $row, LeaveType $type): void
    {
        if ($row->year === null || $row->carried_forward !== null || $row->year > now()->year) {
            return;
        }

        $previous = LeaveBalance::where('employee_id', $row->employee_id)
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
     * Open this year's row of every yearly type the person holds, so screens read this
     * year's numbers even before the 1 January job has run. Idempotent.
     */
    public static function openYear(Employee $employee, int $year): void
    {
        $typeIds = LeaveBalance::where('employee_id', $employee->id)->whereNotNull('year')->distinct()->pluck('leave_type_id');

        foreach (LeaveType::whereIn('id', $typeIds)->where('is_hr_granted_only', false)->whereNull('deducts_from_leave_type_id')->get() as $type) {
            self::rowFor($employee, $type, $year);
        }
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

        $hasQuota = array_filter($rows) !== [] || ($type?->deducts_from_leave_type_id !== null);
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
                if ($row === null || ($year < now()->year && ! $row->exists)) {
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
}
