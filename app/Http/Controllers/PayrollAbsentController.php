<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\Payroll\AbsentDays;
use Carbon\CarbonImmutable;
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
        $people = collect($candidates)->map(fn (array $c, int $id) => [
            'id' => $id,
            'name' => $byId[$id]->name,
            'staff_id' => $byId[$id]->staff_id,
            'department' => $byId[$id]->department?->name,
            ...$c,
        ])->sortBy('name')->values();

        $last = $absentDays->lastDayCounted($data['period']);
        $monthOver = $last !== null && $last->isSameDay($last->endOfMonth());

        // "Days after <until> are not counted yet" while the month is not over.
        $until = $monthOver ? null : ($last ?? CarbonImmutable::parse($data['period'].'-01')->subDay())->toDateString();

        return response()->json(['people' => $people, 'until' => $until]);
    }
}
