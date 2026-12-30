<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\IndividualTransaction;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PayrollTp1Claim;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmploymentRecordService;
use App\Services\Payroll\EpfCalculator;
use App\Services\Payroll\PayslipPdfData;
use App\Services\Payroll\PcbCalculator;
use App\Services\Payroll\PcbInputs;
use App\Services\Payroll\PcbRules;
use App\Services\Payroll\PcbYearToDate;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * PCB rules follow the payroll period's year (PcbRules, Tp1Reliefs). The 2026 figures
 * below are pinned to the cent: if a change moves any of them, these tests fail.
 *
 * Reference employee: single, citizen, born 1988, RM8,000 basic, EPF RM880 (Part A).
 * January, no earlier pay: K2 = (4,000 − 880) / 11 = 283.63,
 * P = 7,120 + 7,716.37 × 11 − relief = 92,000.07 − relief.
 *   2026: P 83,000.07 → (13,000.07 × 19% + 3,700) / 12 = 514.16 → RM514.20.
 *   2027: P 80,000.07 → (10,000.07 × 18% + 3,700) / 12 = 458.33 → RM458.35.
 */
class PayrollTaxYearTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        PayrollItem::seedFor($this->tenant);
        $hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->actingAs($hr)->withSession(['current_tenant' => $this->tenant->id]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributes */
    private function employee(string $name, float $salary = 8000, array $attributes = []): Employee
    {
        $emp = Employee::create(array_merge([
            'tenant_id' => $this->tenant->id, 'name' => $name, 'staff_id' => 'AC-'.$name, 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => '2020-01-01', 'salary' => $salary, 'marital_status' => 'single',
        ], $attributes));
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $emp->id, 'basic_salary' => $salary, 'nationality' => 'citizen',
            'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG'.$emp->id]);

        return $emp;
    }

    /** @param  array<string, mixed>  $extra */
    private function createRun(string $period, string $payDate, array $extra = []): PayrollRun
    {
        $kind = $extra['kind'] ?? 'monthly';
        $this->post(route('payroll.runs.create'), array_merge(['period' => $period, 'payment_date' => $payDate], $extra))->assertSessionHasNoErrors();

        return PayrollRun::where('period', $period)->where('kind', $kind)->latest('id')->firstOrFail();
    }

    private function finalize(PayrollRun $run, string $payDate): void
    {
        $this->post(route('payroll.runs.finalize', $run), ['payment_date' => $payDate])->assertSessionHasNoErrors();
    }

    private function slip(PayrollRun $run, Employee $employee): Payslip
    {
        return Payslip::where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->firstOrFail();
    }

    // ── 2026 stays exactly as it was ────────────────────────────────────────────

    public function test_a_2026_january_run_keeps_the_2026_figure(): void
    {
        $aida = $this->employee('Aida');

        $this->assertSame(514.20, (float) $this->slip($this->createRun('2026-01', '2026-01-28'), $aida)->pcb);
    }

    public function test_a_december_2026_run_processed_in_january_2027_keeps_the_2026_rules(): void
    {
        // RM80,000 in December with no earlier pay: P = (80,000 − 4,000 EPF cap) − 9,000
        // = 67,000 → 17,000 × 11% + 1,500 = RM3,370.00. The 2027 rules would give 3,040.00.
        $aida = $this->employee('Aida', 80000);
        $this->travelTo('2027-01-05 10:00:00');

        $run = $this->createRun('2026-12', '2026-12-31');

        $this->assertSame(3370.00, (float) $this->slip($run, $aida)->pcb);
    }

    public function test_a_finalized_2026_payslip_reprints_the_same_after_year_end(): void
    {
        $aida = $this->employee('Aida', 80000);
        $december = $this->createRun('2026-12', '2026-12-31');
        $this->finalize($december, '2026-12-31');

        $this->travelTo('2027-01-20 10:00:00');
        $this->createRun('2027-01', '2027-01-30');

        $slip = $this->slip($december, $aida)->fresh();
        $this->assertSame(3370.00, (float) $slip->pcb);
        $pcbRow = collect(app(PayslipPdfData::class)->build($slip)['deductions'])->firstWhere('description', 'PCB');
        $this->assertSame(3370.00, $pcbRow['total']);
    }

    // ── 2027 uses the 2027 rules ────────────────────────────────────────────────

    public function test_a_january_2027_run_uses_the_2027_rules(): void
    {
        $aida = $this->employee('Aida');
        $this->travelTo('2027-01-20 10:00:00');

        $this->assertSame(458.35, (float) $this->slip($this->createRun('2027-01', '2027-01-30'), $aida)->pcb);
    }

    public function test_2026_pay_does_not_count_in_the_2027_year_to_date(): void
    {
        $aida = $this->employee('Aida');
        $this->finalize($this->createRun('2026-12', '2026-12-31'), '2026-12-31');

        $this->travelTo('2027-01-20 10:00:00');

        $this->assertSame(458.35, (float) $this->slip($this->createRun('2027-01', '2027-01-30'), $aida)->pcb);
    }

    public function test_a_2027_bonus_run_is_taxed_with_the_2027_rules(): void
    {
        $aida = $this->employee('Aida');
        (new IndividualTransaction)->forceFill([
            'tenant_id' => $this->tenant->id, 'employee_id' => $aida->id,
            'payroll_item_id' => PayrollItem::where('tenant_id', $this->tenant->id)->where('code', 'bonus')->value('id'),
            'period' => '2027-03', 'for_bonus_run' => true, 'amount' => 5000,
        ])->save();
        $this->travelTo('2027-03-20 10:00:00');

        $slip = $this->slip($this->createRun('2027-03', '2027-03-30', ['kind' => 'bonus']), $aida);

        $epf = app(EpfCalculator::class);
        $inputs = fn (int $year) => new PcbInputs(
            category: 1,
            currentGrossY1: 8000.0,
            currentEpfK1: $epf->contribution(8000.0, 'A')['employee'],
            monthsRemainingAfterCurrent: 9,
            currentAdditionalGrossYt: 5000.0,
            currentAdditionalEpfKt: $epf->contribution(5000.0, 'A')['employee'],
            taxYear: $year,
        );
        $expected2027 = (new PcbCalculator)->calculate($inputs(2027))->additionalMtd;

        $this->assertNotSame((new PcbCalculator)->calculate($inputs(2026))->additionalMtd, $expected2027);
        $this->assertSame($expected2027, (float) $slip->pcb_additional);
    }

    public function test_a_2027_final_pay_is_taxed_with_the_2027_rules(): void
    {
        $leaver = $this->employee('Aida', 8000, ['last_working_day' => '2027-01-31']);
        $this->travelTo('2027-01-25 10:00:00');

        $slip = $this->slip($this->createRun('2027-01', '2027-01-31', ['kind' => 'final', 'employee_id' => $leaver->id]), $leaver);

        $this->assertSame(8000.0, (float) $slip->gross);
        $this->assertSame(458.35, (float) $slip->pcb);
    }

    public function test_back_pay_for_2026_paid_in_a_2027_run_is_taxed_with_the_2027_rules(): void
    {
        $aida = $this->employee('Aida');
        $this->finalize($this->createRun('2026-12', '2026-12-31'), '2026-12-31');

        $this->travelTo('2027-01-10 10:00:00');
        app(CurrentTenant::class)->set($this->tenant);
        app(EmploymentRecordService::class)->update($aida->fresh(), '2026-12-01', ['salary' => 8500], null, null);
        $backPay = IndividualTransaction::where('employee_id', $aida->id)->sole();
        $this->assertSame('2027-01', $backPay->period);

        $slip = $this->slip($this->createRun('2027-01', '2027-01-30', ['pull_fixed' => '1']), $aida);
        $this->assertGreaterThan(8500.0, (float) $slip->gross); // January salary plus December's arrears

        $expected = (new PcbCalculator)->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: (float) $slip->gross,
            currentEpfK1: (float) $slip->epf_employee,
            monthsRemainingAfterCurrent: 11,
            taxYear: 2027,
        ));
        $this->assertSame($expected->normalMtd, (float) $slip->pcb);
    }

    // ── TP1 by year ─────────────────────────────────────────────────────────────

    public function test_tp1_caps_follow_the_claims_year_and_2026_claims_stay_readable(): void
    {
        $aida = $this->employee('Aida');
        $this->travelTo('2027-01-10 10:00:00');
        $claim = fn (array $fields) => $this->post(route('payroll.tp1.store'), array_merge(['employee_id' => $aida->id, 'month' => 1], $fields));

        // A 2026-only relief is accepted for 2026, refused for 2027.
        $claim(['year' => 2026, 'relief_code' => 'breastfeeding-equipment', 'amount' => 800])->assertSessionHasNoErrors();
        $claim(['year' => 2027, 'relief_code' => 'breastfeeding-equipment', 'amount' => 800])->assertSessionHasErrors('relief_code');
        // SOCSO: RM350 in 2026, RM500 in 2027.
        $claim(['year' => 2026, 'relief_code' => 'socso', 'amount' => 600])->assertSessionHasNoErrors();
        $claim(['year' => 2027, 'relief_code' => 'socso', 'amount' => 600])->assertSessionHasNoErrors();

        $ytd = app(PcbYearToDate::class);
        $this->assertSame(1150.0, $ytd->tp1YearTotals($aida, 2026)['optional']); // 800 + 350
        $this->assertSame(500.0, $ytd->tp1YearTotals($aida, 2027)['optional']);
        $this->assertSame(2, PayrollTp1Claim::where('year', 2026)->count());

        $this->get(route('app.screen', ['screen' => 'payroll-transaction', 'tab' => 'tp1', 'tp1_year' => 2026]))
            ->assertOk()
            ->assertSee('Purchase of breastfeeding equipment')
            ->assertSee('2026 figures, LHDN MTD specification');
    }

    // ── Warning on Payroll Process ──────────────────────────────────────────────

    public function test_payroll_process_warns_for_an_open_run_newer_than_the_reviewed_rules(): void
    {
        $this->employee('Aida');
        $newer = PcbRules::REVIEWED_THROUGH + 1;
        PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => $newer.'-01', 'kind' => 'monthly', 'label' => 'Jan '.$newer, 'status' => 'draft']);

        $this->get(route('app.screen', ['screen' => 'payroll-process']))
            ->assertOk()
            ->assertSee('data-test="tax-rules-stale-runs"', false)
            ->assertSee('Open payroll runs for '.$newer.' use the tax and statutory rules last checked for '.PcbRules::REVIEWED_THROUGH)
            ->assertSee('Run gaji terbuka bagi tahun '.$newer, false);
    }

    public function test_payroll_process_has_no_run_warning_for_reviewed_years(): void
    {
        $this->employee('Aida');
        $this->createRun('2026-12', '2026-12-31');
        PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => PcbRules::REVIEWED_THROUGH.'-01', 'kind' => 'monthly', 'label' => 'Jan', 'status' => 'draft']);

        $response = $this->get(route('app.screen', ['screen' => 'payroll-process']))->assertOk();

        $response->assertDontSee('data-test="tax-rules-stale-runs"', false);
        // The wizard's own notices are always in the page and shown by Alpine for the chosen period / pay date.
        $response->assertSee('data-test="tax-rules-stale"', false)
            ->assertSee('data-test="pay-date-next-year"', false)
            ->assertSee('Income Tax Act s.25(1)', false);
    }
}
