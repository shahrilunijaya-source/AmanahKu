<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\Payroll\AbsentDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Process Payroll wizard, step 3: the no-clock-in days HR may confirm as unpaid.
 * Read-only; createRun() decides again on submit.
 */
class PayrollAbsentController extends Controller
{
    public function candidates(Request $request, AbsentDays $absentDays): JsonResponse
    {
        $this->authorizeTenantRole($request, ['management', 'hr']);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'kind' => ['required', Rule::in(['monthly', 'final'])],
            'employee_id' => ['nullable', 'integer'],
        ]);

        // Tenant-scoped (BelongsToTenant), the same people createRun() can pay.
        $employees = $data['kind'] === 'final'
            // The wizard only offers leavers with a last working day recorded; without one, show nothing.
            ? Employee::whereKey($data['employee_id'] ?? 0)->whereNotNull('last_working_day')->whereHas('salaryStructure')->get()
            : Employee::active()->whereHas('salaryStructure')->whereIn('status', ['active', 'probation', 'on_leave'])->whereNull('final_pay_run_id')->get();

        $candidates = $absentDays->candidates($employees, $data['period']);
        $byId = $employees->keyBy('id');
        $requests = $this->monthRequests(array_keys($candidates), $data['period'], ['submitted', 'verified', 'rejected', 'cancelled'])->groupBy('employee_id');
        $people = collect($candidates)->map(fn (array $c, int $id) => [
            'id' => $id,
            'name' => $byId[$id]->name,
            'staff_id' => $byId[$id]->staff_id,
            'department' => $byId[$id]->department?->name,
            ...$c,
            // Leave status per listed day (waiting, rejected, cancelled), dates without a request left out; days itself is untouched.
            'leave' => (object) array_filter(array_combine(array_column($c['days'], 'date'), array_map(fn (array $d) => self::dayStatus($requests[$id] ?? collect(), $d['date']), $c['days']))),
        ])->sortBy('name')->values();

        $last = $absentDays->lastDayCounted($data['period']);
        $monthOver = $last !== null && $last->isSameDay($last->endOfMonth());

        // "Days after <until> are not counted yet" while the month is not over.
        $until = $monthOver ? null : ($last ?? CarbonImmutable::parse($data['period'].'-01')->subDay())->toDateString();

        return response()->json(['people' => $people, 'until' => $until]);
    }

    /**
     * The popup behind a name in the absent list: this person's leave requests in the payroll
     * month, then the rest of that year. Read only; attachments are never sent.
     */
    public function leave(Request $request, int $employee): JsonResponse
    {
        $this->authorizeTenantRole($request, ['management', 'hr']);
        // Resolved here, not by route binding, so the tenant scope is on: another company's person is a 404.
        $employee = Employee::query()->findOrFail($employee);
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
