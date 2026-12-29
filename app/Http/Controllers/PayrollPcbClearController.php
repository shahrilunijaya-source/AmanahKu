<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PayrollOpeningFigure;
use App\Models\PayrollPcbClear;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The PCB reminder's "no other pay this year" button and its undo. Only takes the person
 * off the reminder (PcbMissingPay); no tax figure reads PayrollPcbClear.
 */
class PayrollPcbClearController extends Controller
{
    /** @var list<string> */
    private const ADMIN_ROLES = ['management', 'hr'];

    public function store(Request $request): RedirectResponse
    {
        [$employee, $year] = $this->target($request);
        PayrollPcbClear::firstOrCreate(['employee_id' => $employee->id, 'year' => $year], ['cleared_by_id' => $request->user()?->id]);
        // A TP3 joiner with our own months missing is "checked", not "no other pay" (PcbMissingPay tp3_gap).
        if ($this->hasTp3($employee, $year)) {
            AuditLog::record('Marked checked (PCB reminder)', $employee->name.' · '.$year);

            return back()->with('ok', ['en' => $employee->name.': checked for '.$year.'. Taken off the PCB reminder.', 'ms' => $employee->name.': sudah disemak bagi '.$year.'. Dikeluarkan daripada peringatan PCB.']);
        }
        AuditLog::record('Marked no other pay this year (PCB reminder)', $employee->name.' · '.$year);

        return back()->with('ok', ['en' => $employee->name.': no other pay in '.$year.'. Taken off the PCB reminder.', 'ms' => $employee->name.': tiada gaji lain pada '.$year.'. Dikeluarkan daripada peringatan PCB.']);
    }

    public function destroy(Request $request): RedirectResponse
    {
        [$employee, $year] = $this->target($request);
        PayrollPcbClear::where('employee_id', $employee->id)->where('year', $year)->delete();
        AuditLog::record($this->hasTp3($employee, $year) ? 'Undid checked (PCB reminder)' : 'Undid no other pay this year (PCB reminder)', $employee->name.' · '.$year);

        return back()->with('ok', ['en' => $employee->name.' is back on the PCB reminder for '.$year.'.', 'ms' => $employee->name.' kembali dalam peringatan PCB bagi '.$year.'.']);
    }

    private function hasTp3(Employee $employee, int $year): bool
    {
        return PayrollOpeningFigure::where('employee_id', $employee->id)->where('year', $year)
            ->whereNotNull('previous_employer')->where('previous_employer', '!=', '')->exists();
    }

    /** @return array{0: Employee, 1: int} */
    private function target(Request $request): array
    {
        $this->authorizeTenantRole($request, self::ADMIN_ROLES);
        $tid = app(CurrentTenant::class)->id();
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $tid)],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        return [Employee::findOrFail($data['employee_id']), (int) $data['year']];
    }
}
