<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * `additions`, `other_deductions`, `claim_ids`, `overtime_request_ids` and
 * `unpaid_leave_request_ids` have an `array` cast, so they read back as arrays (or
 * null). Without this, static analysis takes the raw json column type and reports a
 * flatMap()/foreach over them as always-empty (same reasoning as the date casts
 * documented on Employee).
 *
 * @property list<array{name?: string, amount?: float|int|string}>|null $additions
 * @property list<array{name?: string, amount?: float|int|string}>|null $other_deductions
 * @property list<int>|null $claim_ids
 * @property array<string, float>|null $cp38_applied
 * @property list<int>|null $overtime_request_ids
 * @property list<int>|null $unpaid_leave_request_ids
 * @property list<string>|null $absent_dates days without clock in HR confirmed as unpaid (Y-m-d)
 *
 * pcb_exempt_amount is declared here because its migration adds the column from an arrow
 * function (2026_10_02_100002), which the schema reader does not follow — the column and
 * its float cast are real, this only tells static analysis about them.
 * @property float $pcb_exempt_amount
 */
class Payslip extends Model
{
    use BelongsToTenant;

    /**
     * Only the linkage columns are mass-assignable. Every earnings/statutory/total amount
     * is computed by PayrollCalculator and written with forceFill() from the controller, so
     * those columns are deliberately excluded here. tenant_id is set by BelongsToTenant.
     *
     * @var list<string>
     */
    protected $fillable = [
        'employee_id',
        'claim_ids',
    ];

    protected function casts(): array
    {
        return [
            'additions' => 'array',
            'other_deductions' => 'array',
            'claim_ids' => 'array',
            // Spec F9: {notice_id: amount} of CP38 actually taken, set at finalize.
            'cp38_applied' => 'array',
            'basic' => 'float',
            'days_employed' => 'integer',
            'days_in_month' => 'integer',
            'basic_overridden' => 'boolean',
            'allowances_total' => 'float',
            'overtime_hours' => 'float',
            'overtime_amount' => 'float',
            'overtime_multiplier' => 'float',
            'overtime_request_ids' => 'array',
            'pulled_overtime_hours' => 'float',
            'overtime_overridden' => 'boolean',
            'bonus' => 'float',
            'unpaid_days' => 'float',
            'unpaid_deduction' => 'float',
            'unpaid_leave_request_ids' => 'array',
            'pulled_unpaid_days' => 'float',
            'absent_dates' => 'array',
            'unpaid_days_overridden' => 'boolean',
            'fixed_deductions_total' => 'float',
            'hrdf_levy' => 'float',
            'deduction_cap_exceeded' => 'boolean',
            'held_for_cp22a' => 'boolean',
            'hold_released_at' => 'datetime',
            'deduction_consent_confirmed' => 'boolean',
            'carried_forward_amount' => 'float',
            'gross' => 'float',
            'epf_employee' => 'float',
            'epf_employer' => 'float',
            'socso_employee' => 'float',
            'socso_employer' => 'float',
            'eis_employee' => 'float',
            'eis_employer' => 'float',
            'skbbk_employee' => 'float',
            'pcb' => 'float',
            'pcb_additional' => 'float',
            'zakat' => 'float',
            'cp38' => 'float',
            'mid_month_advance' => 'float',
            'pcb_exempt_amount' => 'float',
            'pcb_override' => 'float',
            'epf_employee_override' => 'float',
            'epf_employer_override' => 'float',
            'socso_employee_override' => 'float',
            'socso_employer_override' => 'float',
            'eis_employee_override' => 'float',
            'eis_employer_override' => 'float',
            'unpaid_deduction_override' => 'float',
            'claims_reimbursement_override' => 'float',
            'claims_reimbursement' => 'float',
            'total_deductions' => 'float',
            'net_pay' => 'float',
            'employer_cost' => 'float',
            'acknowledged_at' => 'datetime',
            'locked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PayrollRun, $this> */
    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Itemised catalogue lines, additive to the lumped columns above. Empty on payslips
     * issued before this feature — views must fall back to the lumped columns for those.
     *
     * @return HasMany<PayslipLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PayslipLine::class)->orderBy('sort_order');
    }

    /** Total employee-side statutory contributions, including SKBBK. */
    public function statutoryEmployee(): float
    {
        return $this->epf_employee + $this->socso_employee + $this->eis_employee + $this->skbbk_employee;
    }
}
