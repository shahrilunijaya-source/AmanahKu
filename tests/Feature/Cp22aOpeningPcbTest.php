<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollNotice;
use App\Models\PayrollOpeningFigure;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\LifecycleNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A leaver this company taxed earlier in the year before AmanahKu (take-on opening figures) is
 * on PCB too: no CP22A to-do and no held final pay, the same as PCB on a finalized payslip.
 */
class Cp22aOpeningPcbTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-01');
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        PayrollItem::seedFor($this->tenant);
        $hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->actingAs($hr)->withSession(['current_tenant' => $this->tenant->id]);
    }

    private function employee(): Employee
    {
        $emp = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Aida', 'staff_id' => 'AC-1', 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => '2020-01-01', 'salary' => 3000, 'marital_status' => 'single']);
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $emp->id, 'basic_salary' => 3000, 'nationality' => 'citizen',
            'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG1']);

        return $emp;
    }

    private function opening(Employee $emp, float $pcb, int $year = 2026, string $kind = PayrollOpeningFigure::TAKEON, ?int $tenantId = null): void
    {
        (new PayrollOpeningFigure)->forceFill(['tenant_id' => $tenantId ?? $this->tenant->id, 'employee_id' => $emp->id, 'year' => $year,
            'kind' => $kind, 'gross' => 15000, 'epf' => 1650, 'pcb_paid' => $pcb])->save();
    }

    private function leave(Employee $emp): void
    {
        $emp->update(['last_working_day' => '2026-06-15']);
    }

    private function cp22a(Employee $emp): ?PayrollNotice
    {
        return PayrollNotice::where('employee_id', $emp->id)->where('type', 'cp22a')->first();
    }

    private function finalPay(Employee $emp): Payslip
    {
        $this->post(route('payroll.runs.create'), ['period' => '2026-06', 'kind' => 'final', 'employee_id' => $emp->id])->assertSessionHasNoErrors();
        $run = PayrollRun::where('kind', 'final')->latest('id')->firstOrFail();
        $this->post(route('payroll.runs.finalize', $run), ['payment_date' => '2026-06-15'])->assertSessionHasNoErrors();

        return $run->payslips()->firstOrFail();
    }

    public function test_pcb_only_in_the_take_on_figures_opens_no_cp22a_and_holds_nothing(): void
    {
        $emp = $this->employee();
        $this->opening($emp, 450);
        $this->leave($emp);

        $this->assertNull($this->cp22a($emp));
        $this->assertFalse((bool) $this->finalPay($emp->fresh())->held_for_cp22a);
    }

    public function test_pcb_only_in_a_previous_employers_tp3_does_not_count_and_the_final_pay_is_held(): void
    {
        $emp = $this->employee();
        $this->opening($emp, 300, kind: PayrollOpeningFigure::TP3);
        $this->leave($emp);

        $this->assertFalse(LifecycleNotices::onPcb($emp, 2026));
        $this->assertNotNull($this->cp22a($emp));
        $this->assertTrue((bool) $this->finalPay($emp->fresh())->held_for_cp22a);
    }

    public function test_tp3_pcb_saved_after_the_last_working_day_leaves_the_open_cp22a(): void
    {
        $emp = $this->employee();
        $this->leave($emp);

        $this->post(route('payroll.opening'), ['employee_id' => $emp->id, 'year' => 2026, 'kind' => 'tp3', 'previous_employer' => 'Old Co', 'gross' => 15000, 'epf' => 1650, 'pcb_paid' => 450])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($this->cp22a($emp));
    }

    public function test_pcb_only_on_a_finalized_payslip_still_counts(): void
    {
        $emp = $this->employee();
        $run = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-03', 'label' => 'March 2026', 'status' => 'finalized', 'finalized_at' => now()]);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $emp->id,
            'basic' => 3000, 'gross' => 3000, 'epf_employee' => 330, 'epf_employer' => 390, 'pcb' => 40, 'net_pay' => 1]);
        $this->leave($emp);

        $this->assertNull($this->cp22a($emp));
    }

    public function test_no_pcb_anywhere_still_opens_the_cp22a_and_holds_the_final_pay(): void
    {
        $emp = $this->employee();
        $this->opening($emp, 0);
        $this->leave($emp);

        $this->assertNotNull($this->cp22a($emp));
        $this->assertTrue((bool) $this->finalPay($emp->fresh())->held_for_cp22a);
    }

    public function test_another_years_opening_pcb_does_not_count(): void
    {
        $emp = $this->employee();
        $this->opening($emp, 450, 2025);
        $this->leave($emp);

        $this->assertFalse(LifecycleNotices::onPcb($emp, 2026));
        $this->assertNotNull($this->cp22a($emp));
    }

    public function test_another_companys_opening_pcb_does_not_count(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $emp = $this->employee();
        $this->opening($emp, 450, tenantId: $other->id);
        $this->leave($emp);

        $this->assertFalse(LifecycleNotices::onPcb($emp, 2026));
        $this->assertNotNull($this->cp22a($emp));
    }

    public function test_opening_pcb_saved_after_the_last_working_day_closes_the_open_cp22a_and_the_final_pay_is_not_held(): void
    {
        $emp = $this->employee();
        $this->leave($emp);
        $this->assertNotNull($this->cp22a($emp));

        $this->post(route('payroll.opening'), ['employee_id' => $emp->id, 'year' => 2026, 'kind' => 'takeon', 'gross' => 15000, 'epf' => 1650, 'pcb_paid' => 450])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->cp22a($emp));
        $this->assertFalse((bool) $this->finalPay($emp->fresh())->held_for_cp22a);
    }

    public function test_opening_pcb_taken_back_to_zero_reopens_the_cp22a(): void
    {
        $emp = $this->employee();
        $this->opening($emp, 450);
        $this->leave($emp);
        $this->assertNull($this->cp22a($emp));

        $this->post(route('payroll.opening'), ['employee_id' => $emp->id, 'year' => 2026, 'kind' => 'takeon', 'pcb_paid' => 0])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($this->cp22a($emp));
    }

    public function test_opening_pcb_another_year_leaves_the_open_cp22a_alone(): void
    {
        $emp = $this->employee();
        $this->leave($emp);
        $dueOn = $this->cp22a($emp)?->due_on?->toDateString();

        $this->opening($emp, 450, 2025);

        $this->assertSame($dueOn, $this->cp22a($emp)?->due_on?->toDateString());
    }

    public function test_an_open_overdue_cp22a_keeps_its_due_date_when_figures_without_pcb_are_saved(): void
    {
        $emp = $this->employee();
        $this->leave($emp);
        $this->travelTo('2026-05-25');

        $this->opening($emp, 0);

        $this->assertSame('2026-05-16', $this->cp22a($emp)?->due_on?->toDateString());
    }

    public function test_a_filed_cp22a_stays_as_history_when_opening_pcb_arrives(): void
    {
        $emp = $this->employee();
        $this->leave($emp);
        $this->cp22a($emp)?->forceFill(['filed_on' => '2026-05-10'])->save();

        $this->opening($emp, 450);

        $this->assertSame('2026-05-10', $this->cp22a($emp)?->filed_on?->toDateString());
    }

    public function test_a_payslip_already_held_stays_held_when_opening_pcb_arrives_later(): void
    {
        $emp = $this->employee();
        $this->leave($emp);
        $slip = $this->finalPay($emp->fresh());
        $this->assertTrue((bool) $slip->held_for_cp22a);

        $this->opening($emp, 450);

        $this->assertNull($this->cp22a($emp));
        $this->assertTrue((bool) $slip->fresh()?->held_for_cp22a, 'HR releases a held payslip by hand');
    }
}
