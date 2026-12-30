<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\EnsurePayrollFullScope;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\FeatureManager;
use App\Support\ClaimPayroll;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * HR corrects (lower amount, receipt date) or cancels an approved claim, and payroll follows:
 * a claim in no payslip just changes; one in a draft run's payslip changes together with that
 * payslip, recalculated the existing way; one in a finalised or paid run is refused with the
 * way out. HR only, never on their own claim. Old and new values go to the audit log.
 */
class ClaimCorrectionController extends Controller
{
    public function cancel(Request $request, Claim $claim): RedirectResponse
    {
        $actor = $this->assertHrMayChange($request, $claim);
        $data = $request->validate(['hr_reason' => ['required', 'string', 'max:500']]);

        $label = $this->apply($request, $claim, ['status' => 'cancelled']);

        $ms = app()->isLocale('ms');
        AuditLog::record('HR cancelled approved claim', $claim->employee->name.' · '.$claim->title.' · RM '.number_format($claim->amount, 2).' · '.$claim->date->format('Y-m-d').($label ? ' · out of '.$label : '').' · '.$data['hr_reason']);
        AppNotification::send($claim->employee->user_id, 'Claim cancelled by HR', $claim->title.' · RM '.number_format($claim->amount, 2).' · '.$actor->name.': '.$data['hr_reason'], route('app.screen', 'claims'));

        return back()->with('ok', $ms
            ? 'Tuntutan '.$claim->employee->name.' dibatalkan.'.($label ? ' Dikeluarkan daripada gaji '.$label.'.' : '')
            : 'Claim cancelled for '.$claim->employee->name.'.'.($label ? ' Taken off the '.$label.' payroll.' : ''));
    }

    public function correct(Request $request, Claim $claim): RedirectResponse
    {
        $actor = $this->assertHrMayChange($request, $claim);
        $ms = app()->isLocale('ms');
        abort_if($claim->type === 'mileage', 422, $ms
            ? 'Jumlah tuntutan batu dikira daripada jarak. Batalkan dan hantar semula.'
            : 'A mileage amount is worked out from the distance. Cancel it and send it again.');
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'date' => ['required', 'date'],
            'hr_reason' => ['required', 'string', 'max:500'],
        ]);
        $amount = round((float) $data['amount'], 2);
        $date = Carbon::parse($data['date'])->toDateString();
        $oldDate = $claim->date->toDateString();

        // To pay more, cancel and send again: nobody raises a sum after approval.
        if ($amount > round((float) $claim->amount, 2)) {
            throw ValidationException::withMessages(['amount' => $ms
                ? 'Jumlah hanya boleh dikurangkan. Untuk bayar lebih, batalkan dan hantar tuntutan baharu.'
                : 'The amount can only go down. To pay more, cancel this claim and send a new one.']);
        }
        if ($amount === round((float) $claim->amount, 2) && $date === $oldDate) {
            throw ValidationException::withMessages(['amount' => $ms ? 'Tiada apa yang berubah.' : 'Nothing changed.']);
        }
        if ($claim->type === 'medical') {
            $this->assertMedicalRules($claim, $amount, $date, $ms);
        }

        $label = $this->apply($request, $claim, ['amount' => $amount, 'date' => $date]);

        $change = 'RM '.number_format($claim->amount, 2).' → RM '.number_format($amount, 2).' · '.$oldDate.' → '.$date;
        AuditLog::record('HR corrected approved claim', $claim->employee->name.' · '.$claim->title.' · '.$change.($label ? ' · '.$label.' recalculated' : '').' · '.$data['hr_reason']);
        AppNotification::send($claim->employee->user_id, 'Claim corrected by HR', $claim->title.' · '.$change.' · '.$actor->name.': '.$data['hr_reason'], route('app.screen', 'claims'));

        return back()->with('ok', $ms
            ? 'Tuntutan '.$claim->employee->name.' dibetulkan.'.($label ? ' Gaji '.$label.' dikira semula.' : '')
            : 'Claim corrected for '.$claim->employee->name.'.'.($label ? ' The '.$label.' payroll was recalculated.' : ''));
    }

    /** HR of this company, acting on someone else's approved claim. Everyone else, and a forged post, gets 403. */
    private function assertHrMayChange(Request $request, Claim $claim): Employee
    {
        abort_unless($claim->tenant_id === app(CurrentTenant::class)->id(), 404);
        abort_unless($this->hasTenantRole($request, ['hr']), 403);
        // It changes payroll, which needs access to all staff, the same gate as the payroll routes.
        abort_if(EnsurePayrollFullScope::limited($request), 403, EnsurePayrollFullScope::MESSAGE);
        $actor = $request->attributes->get('employee');
        abort_unless($actor instanceof Employee && $actor->id !== $claim->employee_id, 403);

        return $actor;
    }

    /** The rules a new receipt date meets when sending: confirmation, last receipt date, that year's cap. */
    private function assertMedicalRules(Claim $claim, float $amount, string $date, bool $ms): void
    {
        $employee = $claim->employee;
        if ($date !== $claim->date->toDateString() && ($refusal = $employee->medicalClaimRefusal($date)) !== null) {
            throw ValidationException::withMessages(['date' => $refusal[$ms ? 'ms' : 'en']]);
        }
        $last = Claim::medicalLastDate(app(CurrentTenant::class)->get());
        if ($last !== null && $date > $last && $date !== $claim->date->toDateString()) {
            throw ValidationException::withMessages(['date' => $ms
                ? 'Tuntutan perubatan hanya untuk resit sehingga '.Carbon::parse($last)->format('d/m/Y').'.'
                : 'Medical claims are only for receipts up to '.Carbon::parse($last)->format('d/m/Y').'.']);
        }
        $year = (int) substr($date, 0, 4);
        $cap = (float) app(FeatureManager::class)->value(app(CurrentTenant::class)->get(), 'claims.medical_cap');
        // This claim's old amount leaves that year's total when it stays in the same year.
        $used = $employee->medicalClaimedIn($year) - ($claim->date->year === $year ? (float) $claim->amount : 0.0);
        if ($used + $amount > $cap) {
            throw ValidationException::withMessages(['amount' => $ms
                ? 'Melebihi had perubatan RM '.number_format($cap, 2).' untuk '.$year.'. Baki RM '.number_format(max(0, $cap - $used), 2).'.'
                : 'Over the RM '.number_format($cap, 2).' medical cap for '.$year.'. RM '.number_format(max(0, $cap - $used), 2).' left.']);
        }
    }

    /**
     * Writes $changes to the claim in one transaction with its payroll: under the company lock
     * a run takes while it is created, and the run's own row lock finalising takes. Returns the
     * label of the draft run whose payslip was recalculated, or null when no payslip held it.
     *
     * @param  array<string, mixed>  $changes
     */
    private function apply(Request $request, Claim $claim, array $changes): ?string
    {
        $ms = app()->isLocale('ms');

        return DB::transaction(function () use ($request, $claim, $changes, $ms) {
            ClaimPayroll::lockForTenant();
            $payslip = Payslip::with(['payrollRun', 'employee'])->whereJsonContains('claim_ids', $claim->id)->first();
            $run = $payslip !== null ? PayrollRun::whereKey($payslip->payroll_run_id)->lockForUpdate()->firstOrFail() : null;
            if ($run !== null && ! $run->isEditable()) {
                abort(422, $run->paid_at !== null
                    ? ($ms ? 'Tuntutan ini sudah dibayar dalam gaji '.$run->label.'. Ia tidak boleh diubah di sini.' : 'This claim was paid in the '.$run->label.' payroll. It cannot be changed here.')
                    : ($ms ? 'Tuntutan ini dalam gaji '.$run->label.' yang sudah dimuktamadkan. Buka kunci '.$run->label.' di Gaji > Bayaran dahulu.' : 'This claim is in the finalised '.$run->label.' payroll. Unlock '.$run->label.' in Payroll > Payment first.'));
            }
            abort_if($payslip?->locked_at !== null, 423, $ms
                ? 'Slip gaji '.$claim->employee->name.' dalam '.$run?->label.' dikunci. Buka kunci di Semakan Gaji dahulu.'
                : $claim->employee->name.'\'s payslip in '.$run?->label.' is locked. Unlock it in Payroll Review first.');

            // Compare-and-set on what HR saw: a double click, a second HR or payroll paying it
            // meanwhile finds nothing to change, and nothing half-changes.
            $flipped = Claim::whereKey($claim->id)->where('status', 'approved')->whereNull('paid_at')
                ->where('amount', $claim->amount)->whereDate('date', $claim->date->toDateString())
                ->update($changes + ['hr_changed_by_id' => $request->attributes->get('employee')->id, 'hr_changed_at' => now(), 'hr_change_reason' => $request->input('hr_reason')]);
            abort_if($flipped === 0, 409, $ms
                ? 'Tuntutan ini sudah berubah. Muat semula halaman.'
                : 'This claim changed in the meantime. Reload the page.');

            if ($payslip === null) {
                return null;
            }

            // Off the payslip (or at its new amount). HR's claims figure above 0 is cleared so it
            // cannot bring the old sum back; a 0 (pay no claims now) stays 0, or the payslip's
            // other claims would start being paid. The recalculation then puts net pay in step.
            $ids = array_values(array_filter($payslip->claim_ids ?? [], fn ($id) => (int) $id !== $claim->id || ($changes['status'] ?? null) !== 'cancelled'));
            $keepsZero = $payslip->claims_reimbursement_override !== null && (float) $payslip->claims_reimbursement_override === 0.0;
            $payslip->forceFill([
                'claim_ids' => $ids ?: null,
                'claims_reimbursement' => $keepsZero ? 0.0 : round((float) Claim::whereIn('id', $ids)->sum('amount'), 2),
                'claims_reimbursement_override' => $keepsZero ? 0.0 : null,
            ])->save();
            // Only these four values reach the recalculation, whatever else was posted (form or JSON).
            $values = [
                'bonus' => $payslip->bonus,
                'overtime_hours' => $payslip->overtime_overridden ? $payslip->overtime_hours : '',
                'overtime_multiplier' => $payslip->overtime_overridden ? $payslip->overtime_multiplier : '',
                'unpaid_days' => $payslip->unpaid_days_overridden ? $payslip->unpaid_days : '',
            ];
            $recalc = $request->duplicate([], $values);
            $recalc->setJson(new InputBag($values));
            // The overtime and unpaid leave the payslip holds stay as they are; only the claim changes.
            $recalc->attributes->set('absent_recheck', true);
            app(PayrollController::class)->updatePayslip($recalc, $payslip);

            return $run->label;
        });
    }
}
