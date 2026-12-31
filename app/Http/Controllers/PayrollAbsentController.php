<?php

namespace App\Http\Controllers;

use App\Attendance\LedgerTotals;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollAbsentDecision;
use App\Models\Payslip;
use App\Services\DataScope;
use App\Services\Payroll\AbsentDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Process Payroll wizard, step 3: the no-clock-in days HR may confirm as unpaid.
 * Read-only; createRun() decides again on submit.
 */
class PayrollAbsentController extends Controller
{
    public function candidates(Request $request, AbsentDays $absentDays): JsonResponse
    {
        $this->authorizePay($request);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'kind' => ['required', Rule::in(['monthly', 'final'])],
            'employee_id' => ['nullable', 'integer'],
            'employee_ids' => ['nullable', 'array', 'max:200'],
            'employee_ids.*' => ['integer'],
        ]);

        $runPeople = $this->runPeople($data);
        $employees = $this->inScope($request, $runPeople);
        // A leaver outside the viewer's data scope is refused, not shown as an empty list.
        abort_if($employees->count() !== $runPeople->count() && $data['kind'] === 'final', 403);

        $candidates = $absentDays->candidates($employees, $data['period']);
        $byId = $employees->keyBy('id');
        $requests = $this->monthRequests(array_keys($candidates), $data['period'], ['submitted', 'verified', 'rejected', 'cancelled'])->groupBy('employee_id');
        $decisions = PayrollAbsentDecision::forMonth(array_keys($candidates), $data['period']);
        $people = collect($candidates)->map(fn (array $c, int $id) => [
            'id' => $id,
            'name' => $byId[$id]->name,
            'staff_id' => $byId[$id]->staff_id,
            'department' => $byId[$id]->department?->name,
            ...$c,
            // Leave status per listed day (waiting, rejected, cancelled), dates without a request left out; days itself is untouched.
            // HR's saved Unpaid / Paid decision per listed day; a decision on a day no longer listed has no effect.
            'decisions' => (object) array_intersect_key($decisions[$id] ?? [], array_flip(array_column($c['days'], 'date'))),
            'leave' => (object) array_filter(array_combine(array_column($c['days'], 'date'), array_map(fn (array $d) => self::dayStatus($requests[$id] ?? collect(), $d['date']), $c['days']))),
        ])->sortBy('name')->values();

        $last = $absentDays->lastDayCounted($data['period']);
        $monthOver = $last !== null && $last->isSameDay($last->endOfMonth());

        // "Days after <until> are not counted yet" while the month is not over.
        $until = $monthOver ? null : ($last ?? CarbonImmutable::parse($data['period'].'-01')->subDay())->toDateString();

        return response()->json(['people' => $people, 'until' => $until]);
    }

    /**
     * The Review step's lens filters in the absent list: late, short hours, no clock-out and with
     * remark, straight from the attendance report's ledger and lenses (AbsentDays::ledgerRows,
     * LedgerTotals::applyLens). Counts per person for every lens and the people in any lens, from one
     * set of queries; rows only for the lens asked. Nothing here cuts pay or blocks the run. No location data.
     */
    public function attendance(Request $request, AbsentDays $absentDays): JsonResponse
    {
        $this->authorizePay($request);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'kind' => ['required', Rule::in(['monthly', 'final'])],
            'employee_id' => ['nullable', 'integer'],
            'employee_ids' => ['nullable', 'array', 'max:200'],
            'employee_ids.*' => ['integer'],
            'lens' => ['nullable', Rule::in(self::READING_LENSES)],
        ]);

        $employees = $this->inScope($request, $this->runPeople($data));
        $rows = $absentDays->ledgerRows($employees, $data['period']);
        $staffIds = $employees->pluck('staff_id', 'id');
        $last = $absentDays->lastDayCounted($data['period']);

        $counts = collect(self::READING_LENSES)->mapWithKeys(fn (string $lens) => [$lens => LedgerTotals::applyLens($rows, $lens)->countBy('employeeId')->all()]);
        $inALens = $counts->flatMap(fn (array $by) => array_keys($by))->unique()->all();

        return response()->json([
            // Per lens, per person, so the screen can leave out people switched off in the run.
            'counts' => $counts->map(fn (array $by) => (object) $by),
            // Everyone with a day in some lens, so the list can show those without an absent day "for reference" (one call, no per-person query).
            'people' => $rows->whereIn('employeeId', $inALens)->unique('employeeId')->sortBy('name')->map(fn (array $r) => [
                'id' => $r['employeeId'],
                'name' => $r['name'],
                'staff_id' => $staffIds[$r['employeeId']] ?? null,
                'department' => $r['dept'],
            ])->values(),
            'rows' => isset($data['lens']) ? LedgerTotals::applyLens($rows, $data['lens'])->sortBy([['name', 'asc'], ['date', 'asc']])->map(fn (array $r) => [
                'id' => $r['employeeId'],
                'name' => $r['name'],
                'staff_id' => $staffIds[$r['employeeId']] ?? null,
                'department' => $r['dept'],
                'date' => $r['date'],
                'in' => $r['in'],
                'out' => $r['out'],
                'hours' => $r['hours'],
                'late_minutes' => $r['lateMinutes'] ?? null,
                'flags' => array_values(array_intersect($r['flags'], ['short', 'early', 'amended', 'auto', 'visit'])),
                'note_in' => $r['noteIn'],
                'note_out' => $r['noteOut'],
            ])->values() : [],
            // The same window, for the "Open Attendance Report" link.
            'from' => $data['period'].'-01',
            'to' => $last?->toDateString(),
        ]);
    }

    /** The attendance report lenses shown in the absent list's filter menu and as calendar marks. */
    private const READING_LENSES = ['late', 'short', 'miss', 'remark'];

    /**
     * The attendance report's data scope: a branch/department-restricted viewer reads only their slice (AK-AUTHZ-01).
     *
     * @param  Collection<int, Employee>  $employees
     * @return Collection<int, Employee>
     */
    private function inScope(Request $request, Collection $employees): Collection
    {
        $visible = app(DataScope::class)->visibleEmployeeIds($request->attributes->get('tenantScope', 'company'), $request->attributes->get('employee'));

        return $visible === null ? $employees : $employees->whereIn('id', $visible)->values();
    }

    /**
     * Tenant-scoped (BelongsToTenant), the same people createRun() can pay.
     *
     * Final Pay for several leavers (employee_ids) lists those whose last working day is in the
     * chosen month: days are decided one month at a time, so earlier months are decided by
     * choosing that month.
     *
     * @param  array{kind: string, period: string, employee_id?: int|string|null, employee_ids?: array<int, int|string>|null}  $data
     * @return Collection<int, Employee>
     */
    private function runPeople(array $data): Collection
    {
        if ($data['kind'] === 'final' && isset($data['employee_ids'])) {
            $month = CarbonImmutable::parse($data['period'].'-01');

            return Employee::whereIn('id', array_map('intval', $data['employee_ids']))->whereHas('salaryStructure')
                ->whereDate('last_working_day', '>=', $month->toDateString())->whereDate('last_working_day', '<=', $month->endOfMonth()->toDateString())->get();
        }

        return $data['kind'] === 'final'
            // The wizard only offers leavers with a last working day recorded; without one, show nothing.
            ? Employee::whereKey($data['employee_id'] ?? 0)->whereNotNull('last_working_day')->whereHas('salaryStructure')->get()
            : Employee::active()->whereHas('salaryStructure')->whereIn('status', ['active', 'probation', 'on_leave'])->whereNull('final_pay_run_id')->get();
    }

    /**
     * Save HR's decision on the chosen days at once: Unpaid, Paid with a remark, or clear.
     * Only days AbsentDays lists now; a day under leave waiting for a decision cannot be Unpaid.
     * Not attendance and not leave: nothing else changes. One audit line per action.
     * A day that already has a different decision changes only when it was opened with Change
     * (`change`) and the decision HR saw there (`seen`) is still the saved one; otherwise it is
     * skipped, the other days are saved, and `skipped` names it with the decision it now has.
     */
    public function decide(Request $request, AbsentDays $absentDays): JsonResponse
    {
        $this->authorizePay($request);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'decision' => ['required', Rule::in([...PayrollAbsentDecision::DECISIONS, 'clear'])],
            'remark' => ['nullable', 'required_if:decision,paid', 'string', 'max:200'],
            'days' => ['required', 'array', 'max:3000'],
            'days.*.employee_id' => ['required', 'integer'],
            'days.*.date' => ['required', 'date_format:Y-m-d'],
            'days.*.change' => ['sometimes', 'boolean'],
            'days.*.seen' => ['nullable', 'array'],
            'days.*.seen.decision' => ['nullable', Rule::in(PayrollAbsentDecision::DECISIONS)],
            'days.*.seen.remark' => ['nullable', 'string', 'max:200'],
        ]);

        // Tenant-scoped: someone from another company is simply not found.
        $ids = collect($data['days'])->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->values();
        $employees = Employee::query()->whereIn('id', $ids)->get();
        abort_if($employees->count() !== $ids->count(), 404);
        abort_if($this->inScope($request, $employees)->count() !== $employees->count(), 403);
        $candidates = $absentDays->candidates($employees, $data['period']);

        $days = collect($data['days'])->map(fn (array $d) => ['employee_id' => (int) $d['employee_id'], 'date' => (string) $d['date'],
            'change' => (bool) ($d['change'] ?? false), 'seen' => $d['seen'] ?? null])->unique(fn (array $d) => $d['employee_id'].'|'.$d['date']);
        // A day already held on a payslip of a run not yet finalized can still change (recalculation then follows it).
        $heldOnDraft = Payslip::query()->whereIn('employee_id', $ids)->whereNotNull('absent_dates')
            ->whereHas('payrollRun', fn ($q) => $q->where('status', '!=', 'finalized'))->get(['employee_id', 'absent_dates'])
            ->flatMap(fn (Payslip $p) => array_map(fn (string $d) => $p->employee_id.'|'.$d, $p->absent_dates ?? []))->flip();
        // Leave still waiting on a held day blocks Unpaid there too, as AbsentDays marks it on a listed day.
        // Over the posted dates, not the period: a held day may sit in another month's draft.
        $waiting = LeaveRequest::query()->whereIn('employee_id', $ids)->whereIn('status', ['submitted', 'verified'])
            ->whereDate('date_from', '<=', $days->max('date'))->whereDate('date_to', '>=', $days->min('date'))->get();
        foreach ($days as $d) {
            $listed = collect($candidates[$d['employee_id']]['days'] ?? [])->firstWhere('date', $d['date'])
                ?? (isset($heldOnDraft[$d['employee_id'].'|'.$d['date']]) ? ['date' => $d['date'], 'pending' => $waiting->contains(fn (LeaveRequest $l) => $l->employee_id === $d['employee_id'] && $d['date'] >= $l->date_from->toDateString() && $d['date'] <= $l->date_to->toDateString())] : null);
            if ($listed === null) {
                return response()->json(['message' => 'A chosen day is no longer a day without clock in. Reload the list.'], 422);
            }
            if ($data['decision'] === 'unpaid' && $listed['pending']) {
                return response()->json(['message' => 'A day under leave waiting for a decision cannot be Unpaid. Decide the leave first, or mark it Paid. / Hari dengan cuti yang belum diputuskan tidak boleh Tanpa gaji. Putuskan cuti dahulu, atau tandakan Bergaji.'], 422);
            }
        }

        $remark = $data['decision'] === 'paid' ? trim((string) $data['remark']) : null;
        $skipped = [];
        $changed = [];
        $save = function () use ($days, $data, $remark, $request, &$skipped, &$changed) {
            $skipped = [];
            $changed = [];
            foreach ($days as $d) {
                // Locked, so a save of the same day running at once waits and then sees this one's decision.
                $row = PayrollAbsentDecision::query()->where('employee_id', $d['employee_id'])->whereDate('date', $d['date'])->lockForUpdate()->first();
                if ($row !== null && $row->decision === $data['decision'] && (string) $row->remark === (string) $remark) {
                    continue; // The same decision again: nothing to change, and not a conflict.
                }
                if ($row !== null && ! ($d['change'] && is_array($d['seen'])
                    && ($d['seen']['decision'] ?? null) === $row->decision && (string) ($d['seen']['remark'] ?? '') === (string) $row->remark)) {
                    $skipped[] = ['employee_id' => $d['employee_id'], 'date' => $d['date'], 'decision' => $row->decision, 'remark' => $row->remark];

                    continue;
                }
                if ($data['decision'] === 'clear') {
                    if ($row !== null) {
                        $row->delete();
                        $changed[] = $d['employee_id'];
                    }

                    continue;
                }
                ($row ?? new PayrollAbsentDecision(['employee_id' => $d['employee_id'], 'date' => $d['date']]))->fill([
                    'decision' => $data['decision'],
                    'remark' => $remark,
                    'decided_by_id' => $request->user()?->id,
                ])->save();
                $changed[] = $d['employee_id'];
            }
        };
        try {
            DB::transaction($save, 3);
        } catch (UniqueConstraintViolationException) {
            // Another save of the same day won the insert: run again, which now sees that row and skips it unless it matches.
            DB::transaction($save, 3);
        }

        // Only days that really changed are counted; the same decision again changes nothing and logs nothing.
        if ($changed !== [] || $skipped !== []) {
            $label = ['unpaid' => 'Unpaid', 'paid' => 'Paid', 'clear' => 'Cleared'][$data['decision']];
            AuditLog::record('Decided days without clock in', $label.' · '.count($changed).(count($changed) === 1 ? ' day for ' : ' days for ').count(array_unique($changed)).' staff · '.$data['period']
                .($data['decision'] === 'paid' ? ' · with remark' : '').($skipped !== [] ? ' · '.count($skipped).' skipped, decided by someone else' : ''));
        }

        return response()->json([
            'decisions' => (object) collect(PayrollAbsentDecision::forMonth($ids->all(), $data['period']))->map(fn (array $d) => (object) $d)->all(),
            'skipped' => $skipped,
        ]);
    }

    /**
     * The popup behind a name in the absent list: this person's leave requests in the payroll
     * month, then the rest of that year, and the month day by day for the calendar on Review. Read only; attachments are never sent.
     */
    public function leave(Request $request, int $employee, AbsentDays $absentDays): JsonResponse
    {
        $this->authorizePay($request);
        // Resolved here, not by route binding, so the tenant scope is on: another company's person is a 404.
        $employee = Employee::query()->findOrFail($employee);
        abort_if($this->inScope($request, new Collection([$employee]))->isEmpty(), 403);
        $period = $request->validate(['period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']])['period'];
        $monthStart = CarbonImmutable::parse($period.'-01');
        $from = $monthStart->startOfYear()->toDateString();
        $to = $monthStart->endOfYear()->toDateString();

        $rows = LeaveRequest::query()->where('employee_id', $employee->id)
            ->where('date_from', '<=', $to)->where('date_to', '>=', $from)
            ->with(['leaveType:id,name', 'approvedBy:id,name', 'rejectedBy:id,name'])
            ->orderByDesc('date_from')->orderByDesc('id')->get()
            ->map(function (LeaveRequest $l) use ($monthStart) {
                [$by, $at] = match ($l->status) {
                    'approved' => [$l->approvedBy?->name, $l->approved_at],
                    'rejected' => [$l->rejectedBy?->name, $l->rejected_at],
                    default => [null, null],
                };

                return [
                    'id' => $l->id,
                    'type' => LeaveType::tileNames($l->leaveType->name ?? 'Leave'),
                    'from' => $l->date_from->toDateString(),
                    'to' => $l->date_to->toDateString(),
                    'days' => (float) $l->days,
                    'status' => self::statusKey($l->status),
                    'reason' => $l->reason,
                    'decided_by' => $by,
                    'decided_at' => $at?->toDateString(),
                    'in_month' => $l->date_from->toDateString() <= $monthStart->endOfMonth()->toDateString() && $l->date_to->toDateString() >= $monthStart->toDateString(),
                ];
            });

        return response()->json([
            'month' => $rows->where('in_month', true)->values(),
            'year' => $rows->where('in_month', false)->values(),
            'approvals_url' => url('/app/leave').'?'.http_build_query(['tab' => 'approvals', 'q' => $employee->staff_id ?: $employee->name]),
            // The month day by day for the calendar on Review, loaded when the person's row opens.
            'calendar' => $absentDays->calendar($employee, $period),
        ]);
    }

    /**
     * Leave requests of these people that touch the month, newest first: one query for everyone.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $statuses
     * @return Collection<int, LeaveRequest>
     */
    private function monthRequests(array $ids, string $period, array $statuses): Collection
    {
        if ($ids === []) {
            return new Collection;
        }
        $monthStart = CarbonImmutable::parse($period.'-01');

        return LeaveRequest::query()->whereIn('employee_id', $ids)->whereIn('status', $statuses)
            ->where('date_from', '<', $monthStart->addMonth()->toDateString())->where('date_to', '>=', $monthStart->toDateString())
            ->with('leaveType:id,name')->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /**
     * The leave status shown on one absent day: waiting wins over rejected, rejected over
     * cancelled, the newest request first within each. Null when no request touches the day.
     *
     * @param  \Illuminate\Support\Collection<int, LeaveRequest>  $requests  newest first
     * @return array{status: string, type: array{en: string, ms: string, enFull: string, msFull: string}}|null
     */
    private static function dayStatus(\Illuminate\Support\Collection $requests, string $date): ?array
    {
        $order = ['waiting' => 0, 'rejected' => 1, 'cancelled' => 2];
        $hit = $requests->filter(fn (LeaveRequest $l) => $date >= $l->date_from->toDateString() && $date <= $l->date_to->toDateString())
            ->sortBy(fn (LeaveRequest $l) => $order[self::statusKey($l->status)] ?? 9)->first();

        return $hit === null ? null : ['status' => self::statusKey($hit->status), 'type' => LeaveType::tileNames($hit->leaveType->name ?? 'Leave')];
    }

    /** submitted and verified both read "waiting". */
    private static function statusKey(string $status): string
    {
        return in_array($status, ['submitted', 'verified'], true) ? 'waiting' : $status;
    }
}
