<?php

namespace App\Services\Payroll;

use App\Attendance\LedgerBuilder;
use App\Attendance\LedgerTotals;
use App\Attendance\ReportPeriod;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PayrollAbsentDecision;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PublicHoliday;
use App\Models\Shift;
use App\Support\WorkWeek;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * "Pull Absent As Unpaid": the days in a payroll month that HR may confirm as unpaid.
 *
 * A candidate is a day LedgerBuilder calls 'absent' (it already skips clock-exempt and
 * payroll-only staff, days off, holidays, approved leave and days after the last working
 * day), before today, on or after the joined date, and not already cut on another payslip.
 * A day under a leave request still waiting for a decision is listed but marked pending:
 * it can never be cut until that leave is decided. When in doubt, nothing is cut.
 */
final class AbsentDays
{
    /** Leave request statuses that are still waiting for a decision. */
    private const UNDECIDED = ['submitted', 'verified'];

    public function __construct(private readonly LedgerBuilder $ledger) {}

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  int|null  $exceptRunId  a run whose own confirmed days do not block (recalculating that run)
     * @param  string|null  $lastWorkingDay  Y-m-d cap for a leaver whose date lives on the offboarding case only
     * @return array<int, array{days: list<array{date: string, pending: bool}>, no_clock: bool, has_roster: bool}> keyed by employee id; people without a candidate day are left out
     */
    public function candidates(Collection $employees, string $period, ?int $exceptRunId = null, ?CarbonImmutable $today = null, ?string $lastWorkingDay = null): array
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $monthStart = CarbonImmutable::parse($period.'-01');
        $dayAfterMonth = $monthStart->addMonth();
        $lastDay = $this->lastDayCounted($period, $today);
        $employees = (new EloquentCollection($employees->all()))->loadMissing(['employmentType', 'department:id,name'])->filter(fn (Employee $e) => $e->mustClock())->values();
        if ($lastDay === null || $employees->isEmpty()) {
            return [];
        }
        $ids = $employees->pluck('id')->all();
        $from = $monthStart->toDateString();

        // Half-open upper bound, as AttendanceReportController does (sqlite date sorting).
        $records = AttendanceRecord::query()->whereIn('employee_id', $ids)
            ->where('date', '>=', $from)->where('date', '<', $dayAfterMonth->toDateString())->get();
        $leave = LeaveRequest::query()->whereIn('employee_id', $ids)->whereIn('status', ['approved', ...self::UNDECIDED])
            ->where('date_from', '<', $dayAfterMonth->toDateString())->where('date_to', '>=', $from)->get();
        $holidays = PublicHoliday::query()->where('date', '>=', $from)->where('date', '<', $dayAfterMonth->toDateString())
            ->pluck('date')->map(fn ($d) => $d->toDateString())->all();

        $workWeek = WorkWeek::for();
        $workingDays = [];
        for ($d = $monthStart; $d->lte($lastDay); $d = $d->addDay()) {
            // Full working days only: a half day (TOT Saturday) cut as a whole day would overpay the deduction.
            if ($workWeek->capacity($d) === 100) {
                $workingDays[] = $d->toDateString();
            }
        }

        $alreadyCut = Payslip::query()->whereIn('employee_id', $ids)->whereNotNull('absent_dates')
            ->when($exceptRunId !== null, fn ($q) => $q->where('payroll_run_id', '!=', $exceptRunId))
            ->get(['employee_id', 'absent_dates'])
            ->groupBy('employee_id')->map(fn ($slips) => $slips->flatMap(fn (Payslip $p) => $p->absent_dates ?? [])->all());
        $clockedIn = $records->whereNotNull('clock_in')->pluck('employee_id')->unique()->flip();
        // LedgerBuilder reads the company work week, not roster shifts: flag rostered people so HR checks before ticking.
        $rostered = Shift::query()->whereIn('employee_id', $ids)->where('status', '!=', 'cancelled')
            ->where('date', '>=', $from)->where('date', '<', $dayAfterMonth->toDateString())->pluck('employee_id')->unique()->flip();
        $undecided = $leave->whereIn('status', self::UNDECIDED);
        $byId = $employees->keyBy('id');

        $out = [];
        $rows = $this->ledger->build($employees, $records, $leave->where('status', 'approved')->values(), $workingDays, $today, $holidays);
        foreach ($rows->where('status', 'absent') as $row) {
            $id = $row['employeeId'];
            $date = $row['date'];
            $joined = $byId[$id]->joined_at?->toDateString();
            if (($joined !== null && $date < $joined) || ($lastWorkingDay !== null && $date > $lastWorkingDay) || in_array($date, $alreadyCut[$id] ?? [], true)) {
                continue;
            }
            $out[$id]['days'][] = [
                'date' => $date,
                'pending' => $undecided->contains(fn (LeaveRequest $l) => $l->employee_id === $id
                    && $date >= $l->date_from->toDateString() && $date <= $l->date_to->toDateString()),
            ];
            $out[$id]['no_clock'] = ! isset($clockedIn[$id]);
            $out[$id]['has_roster'] = isset($rostered[$id]);
        }

        return $out;
    }

    /**
     * The attendance report's ledger rows for a payroll run's people and dates: the month up to the
     * last day counted, built exactly as AttendanceReportController builds them (same LedgerBuilder,
     * working days, approved leave and holidays), so a lens there gives the same rows here. Days
     * before the joined date or after the last working day are left out, as candidates() does.
     * Reading only: nothing here is cut.
     *
     * @param  Collection<int, Employee>  $employees
     * @return Collection<int, array<string, mixed>>
     */
    public function ledgerRows(Collection $employees, string $period, ?CarbonImmutable $today = null, ?string $lastWorkingDay = null): Collection
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $lastDay = $this->lastDayCounted($period, $today);
        // The report leaves payroll-only staff out (attendanceTracked).
        $employees = (new EloquentCollection($employees->all()))->filter(fn (Employee $e) => ! $e->payroll_only)->loadMissing(['employmentType', 'department:id,name'])->values();
        if ($lastDay === null || $employees->isEmpty()) {
            return collect();
        }
        $window = ReportPeriod::fromRequest(['gran' => 'custom', 'from' => $period.'-01', 'to' => $lastDay->toDateString()], $today);
        $ids = $employees->pluck('id')->all();
        [$from, $dayAfter] = [$window->from->toDateString(), $window->to->addDay()->toDateString()];

        $records = AttendanceRecord::query()->whereIn('employee_id', $ids)->where('date', '>=', $from)->where('date', '<', $dayAfter)->get();
        $leave = LeaveRequest::query()->whereIn('employee_id', $ids)->where('status', 'approved')
            ->where('date_from', '<', $dayAfter)->where('date_to', '>=', $from)->with('leaveType:id,name')->get();
        $holidays = PublicHoliday::query()->where('date', '>=', $from)->where('date', '<', $dayAfter)
            ->pluck('date')->map(fn ($d) => $d->toDateString())->all();
        $workingDays = $window->workingDays($records->map(fn ($r) => $r->date->toDateString())->unique()->values()->all());
        $joined = $employees->mapWithKeys(fn (Employee $e) => [$e->id => $e->joined_at?->toDateString()]);

        return $this->ledger->build($employees, $records, $leave, $workingDays, $today, $holidays)
            ->reject(fn (array $r) => ($joined[$r['employeeId']] !== null && $r['date'] < $joined[$r['employeeId']]) || ($lastWorkingDay !== null && $r['date'] > $lastWorkingDay))
            ->values();
    }

    /**
     * Of the dates HR ticked, the ones that are still cuttable now, and the ones that are not.
     *
     * @param  array{days: list<array{date: string, pending: bool}>, no_clock: bool, has_roster: bool}|null  $candidate
     * @param  list<string>  $ticked
     * @return array{0: list<string>, 1: list<string>} [cut, refused]
     */
    public static function confirm(?array $candidate, array $ticked): array
    {
        $cuttable = collect($candidate['days'] ?? [])->reject(fn (array $d) => $d['pending'])->pluck('date')->all();
        $ticked = collect($ticked)->map(fn ($d) => (string) $d)->unique()->sort()->values();

        return [$ticked->intersect($cuttable)->values()->all(), $ticked->diff($cuttable)->values()->all()];
    }

    /**
     * The days a payslip should cut by HR's current decisions (PayrollAbsentDecision): its confirmed
     * days minus those since marked Paid, plus those since marked Unpaid when its run pulls absent
     * days. A day without a decision row keeps its old behaviour, so older payslips recalculate
     * unchanged. confirm() still decides which of these AbsentDays allows. $mayAdd is false for a locked
     * payslip or an approved run: there a later decision may only lower the cut, never raise it.
     *
     * @param  list<string>  $dates
     * @return list<string>
     */
    public static function decidedDates(int $employeeId, PayrollRun $run, array $dates, bool $mayAdd = true): array
    {
        $decided = PayrollAbsentDecision::forMonth([$employeeId], $run->period)[$employeeId] ?? [];
        $keep = array_filter($dates, fn (string $d) => ($decided[$d]['decision'] ?? null) !== 'paid');
        $added = $mayAdd && ($run->pull_options['absent'] ?? false) ? array_keys(array_filter($decided, fn (array $d) => $d['decision'] === 'unpaid')) : [];

        return collect($keep)->merge($added)->unique()->sort()->values()->all();
    }

    /**
     * Confirmed days on this run's payslips that are no longer days without clock in (leave
     * approved since, a clock in recorded later, ...), with the reason per date in EN and BM.
     * A handful of queries per run, never one per person.
     *
     * @param  string|null  $lastWorkingDay  a final run's last working day, the cap createRun() used
     * @return array<int, array{payslip_id: int, name: string, dates: array<string, array{0: string, 1: string}>, unpaid_by_hand: list<array{0: string, 1: string}>}> keyed by payslip id
     */
    public function staleForRun(PayrollRun $run, ?string $lastWorkingDay = null): array
    {
        $pullsAbsent = (bool) ($run->pull_options['absent'] ?? false);
        $slips = $run->payslips()->when(! $pullsAbsent, fn ($q) => $q->whereNotNull('absent_dates'))->with('employee')->get()
            ->filter(fn (Payslip $p) => $p->employee !== null && ($pullsAbsent || $p->absent_dates !== []));
        if ($slips->isEmpty()) {
            return [];
        }
        $candidates = $this->candidates($slips->pluck('employee'), $run->period, $run->id, null, $lastWorkingDay);

        $dropped = [];
        foreach ($slips as $slip) {
            $held = $slip->absent_dates ?? [];
            [$cut, $gone] = self::confirm($candidates[$slip->employee_id] ?? null, self::decidedDates($slip->employee_id, $run, $held, self::mayAddCut($slip, $run)));
            // A day since marked Paid drops; a day since marked Unpaid (and still cuttable) is added on recalculation.
            $gone = collect($gone)->intersect($held)->merge(array_diff($held, $cut))->merge(array_diff($cut, $held))->unique()->sort()->values()->all();
            if ($gone !== []) {
                $dropped[$slip->id] = [$slip, $gone];
            }
        }
        if ($dropped === []) {
            return [];
        }

        $ids = collect($dropped)->map(fn (array $d) => $d[0]->employee_id)->values()->all();
        $dates = collect($dropped)->flatMap(fn (array $d) => $d[1])->unique()->values();
        $clocked = AttendanceRecord::query()->whereIn('employee_id', $ids)->whereNotNull('clock_in')
            ->where('date', '>=', $dates->min())->where('date', '<', CarbonImmutable::parse($dates->max())->addDay()->toDateString())->get();
        $leave = LeaveRequest::query()->whereIn('employee_id', $ids)->whereIn('status', ['approved', ...self::UNDECIDED])
            ->where('date_from', '<', CarbonImmutable::parse($dates->max())->addDay()->toDateString())->where('date_to', '>=', $dates->min())->with('leaveType')->get();
        $holidays = PublicHoliday::query()->where('date', '>=', $dates->min())->where('date', '<', CarbonImmutable::parse($dates->max())->addDay()->toDateString())
            ->pluck('date')->map(fn ($d) => $d->toDateString())->all();

        $out = [];
        foreach ($dropped as $slipId => [$slip, $gone]) {
            $reasons = [];
            foreach ($gone as $date) {
                $day = CarbonImmutable::parse($date);
                [$en, $ms] = [$day->locale('en')->translatedFormat('j M'), $day->locale('ms')->translatedFormat('j M')];
                $covering = $leave->first(fn (LeaveRequest $l) => $l->employee_id === $slip->employee_id
                    && $date >= $l->date_from->toDateString() && $date <= $l->date_to->toDateString());
                // Unpaid leave HR must type in by hand: this run does not pull it, and no unpaid-days override is set yet.
                $unpaidByHand = $covering?->status === 'approved' && $covering->leaveType?->is_unpaid && ! $run->pulls('unpaid') && ! $slip->unpaid_days_overridden;
                $decision = PayrollAbsentDecision::forMonth([$slip->employee_id], $run->period)[$slip->employee_id][$date] ?? null;
                $reasons[$date] = match (true) {
                    ! in_array($date, $slip->absent_dates ?? [], true) => ['Marked Unpaid since for '.$en.': recalculate to cut it', 'Ditanda Tanpa gaji selepas itu untuk '.$ms.': kira semula untuk memotong'],
                    ($decision['decision'] ?? null) === 'paid' => ['Marked Paid for '.$en.': '.$decision['remark'], 'Ditanda Bergaji untuk '.$ms.': '.$decision['remark']],
                    $unpaidByHand => [
                        'Unpaid leave approved for '.$en.'. This run does not pull unpaid leave: enter the unpaid days on the payslip after recalculating.',
                        'Cuti tanpa gaji diluluskan untuk '.$ms.'. Run ini tidak menarik cuti tanpa gaji: isi Hari Tanpa Gaji pada slip selepas kira semula.',
                    ],
                    $covering?->status === 'approved' => ['Leave approved for '.$en, 'Cuti diluluskan untuk '.$ms],
                    $clocked->contains(fn (AttendanceRecord $r) => $r->employee_id === $slip->employee_id && $r->date->toDateString() === $date) => ['Clocked in on '.$en, 'Ada clock in pada '.$ms],
                    $covering !== null => ['Leave waiting for a decision on '.$en, 'Cuti belum diputuskan pada '.$ms],
                    in_array($date, $holidays, true) => ['Public holiday on '.$en, 'Cuti umum pada '.$ms],
                    default => ['No longer a day without clock in: '.$en, 'Bukan lagi hari tanpa clock in: '.$ms],
                };
            }
            $out[$slipId] = ['payslip_id' => $slipId, 'name' => $slip->employee->name, 'dates' => $reasons, 'unpaid_by_hand' => array_values(array_filter(
                $reasons, fn (array $r) => str_starts_with($r[0], 'Unpaid leave approved for ')
            ))];
        }

        return $out;
    }

    /** A later Unpaid decision may raise the cut only on an unlocked payslip of a draft run; elsewhere it can only drop days. */
    public static function mayAddCut(Payslip $slip, PayrollRun $run): bool
    {
        return $slip->locked_at === null && $run->status === 'draft';
    }

    /** Report lenses shown as marks in the calendar. */
    public const MARK_LENSES = ['late', 'short', 'miss', 'remark'];

    /**
     * One person's payroll month for the calendar on Review: what each day was, from the attendance report's own rows
     * (present, late, missing clock-out, half day, approved leave, holiday, no clock in), plus public holiday names, days
     * off and days not counted yet. Three queries for the month, whatever its length.
     *
     * @return list<array{date: string, s: string, t: string|null, k?: list<string>, m?: int|null, in?: string|null, out?: string|null, h?: float|null, note?: string|null, note_out?: string|null}>
     */
    public function calendar(Employee $employee, string $period, ?CarbonImmutable $today = null): array
    {
        $monthStart = CarbonImmutable::parse($period.'-01');
        $last = $this->lastDayCounted($period, $today);
        $rows = $this->ledgerRows(new EloquentCollection([$employee]), $period, $today)->keyBy('date');
        $holidays = PublicHoliday::query()->whereBetween('date', [$monthStart->toDateString(), $monthStart->endOfMonth()->toDateString()])
            ->get(['date', 'name'])->mapWithKeys(fn (PublicHoliday $h) => [$h->date->toDateString() => $h->name]);
        $workWeek = WorkWeek::for();
        // The same lens rules as the attendance report and the list's counts, so a mark and a count never disagree.
        $lensDates = collect(self::MARK_LENSES)->mapWithKeys(fn (string $lens) => [$lens => LedgerTotals::applyLens($rows, $lens)->keyBy('date')]);
        $joined = $employee->joined_at?->toDateString();
        $out = [];
        for ($day = $monthStart; $day->month === $monthStart->month; $day = $day->addDay()) {
            $date = $day->toDateString();
            $row = $rows->get($date);
            [$status, $text] = match (true) {
                $row !== null => [$row['status'] === 'pending' ? 'future' : $row['status'], $row['status'] === 'leave' ? $row['leaveType'] : ($row['status'] === 'holiday' ? $holidays->get($date) : null)],
                $holidays->has($date) => ['holiday', $holidays->get($date)],
                ($joined !== null && $date < $joined) => ['none', null],
                ! $workWeek->isWorkingDay($day) => ['off', null],
                $last === null || $date > $last->toDateString() => ['future', null],
                default => ['none', null],
            };
            $entry = ['date' => $date, 's' => $status, 't' => $text];
            // A day in a report lens (late, short hours, no clock-out, remark) carries the lenses and what the report shows for them.
            // Never a decision, never a cut.
            $lenses = array_values(array_filter(self::MARK_LENSES, fn (string $lens) => $lensDates[$lens]->has($date)));
            if ($lenses !== []) {
                $entry += ['k' => $lenses, 'm' => $row['status'] === 'late' ? ($row['lateMinutes'] ?? null) : null, 'in' => $row['in'], 'out' => $row['out'], 'h' => $row['hours'], 'note' => $row['noteIn'], 'note_out' => $row['noteOut']];
            }
            $out[] = $entry;
        }

        return $out;
    }

    /** The last day of $period that can be counted (yesterday at the latest), or null if none can. */
    public function lastDayCounted(string $period, ?CarbonImmutable $today = null): ?CarbonImmutable
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $monthStart = CarbonImmutable::parse($period.'-01');
        $last = $monthStart->endOfMonth()->startOfDay()->min($today->subDay());

        return $last->lt($monthStart) ? null : $last;
    }
}
