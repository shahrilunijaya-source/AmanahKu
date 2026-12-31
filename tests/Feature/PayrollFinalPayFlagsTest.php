<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * SPEC-20261231 final pay flags (item 1302): every flagged leaver on the Final Pay list says in
 * plain words what it means and carries one button to that person's own payslip or field.
 */
class PayrollFinalPayFlagsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        PayrollItem::seedFor($this->tenant);
        $this->actingAsRole('hr');
    }

    private function actingAsRole(string $role): void
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);
    }

    private function leaver(string $name, string $lastDay = '2026-11-20', bool $structure = true): Employee
    {
        $emp = Employee::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'staff_id' => 'AC-'.$name, 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => '2020-01-01', 'salary' => 3000, 'marital_status' => 'single', 'last_working_day' => $lastDay]);
        if ($structure) {
            SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $emp->id, 'basic_salary' => 3000, 'nationality' => 'citizen',
                'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG'.$emp->id]);
        }

        return $emp;
    }

    /** @param  array<string, mixed>  $run */
    private function monthlySlip(Employee $e, array $run): Payslip
    {
        $r = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-11', 'kind' => 'monthly', 'label' => 'November 2026', ...$run]);

        return Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $r->id, 'employee_id' => $e->id, 'basic' => 3000, 'gross' => 3000, 'net_pay' => 3000]);
    }

    private function slipUrl(Payslip $p): string
    {
        return route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $p->payroll_run_id, 'payslip' => $p->id]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function leavers(): Collection
    {
        $leavers = null;
        $this->get('/app/payroll-process')->assertOk()->assertViewHas('payrollWizard', function (array $w) use (&$leavers) {
            $leavers = collect($w['leavers'])->keyBy('id');

            return true;
        });

        return $leavers;
    }

    public function test_a_payslip_in_a_draft_monthly_run_is_amber_with_open_payslip_and_the_hint(): void
    {
        $aida = $this->leaver('Aida');
        $slip = $this->monthlySlip($aida, ['status' => 'draft']);

        $l = $this->leavers()[$aida->id];
        $this->assertSame('monthly_draft', $l['flag']['state']);
        $this->assertSame(['In the November 2026 payroll draft.', 'Dalam draf gaji November 2026.'], $l['flag']['text']);
        $this->assertSame($l['flag']['text'], $l['reason']);
        $this->assertSame(['Open payslip', 'Buka slip gaji'], $l['flag']['label']);
        $this->assertSame(['Finish it there, or delete that draft to use Final Pay.', 'Selesaikan di sana, atau padam draf itu untuk guna Gaji Akhir.'], $l['flag']['hint']);
        $this->assertSame($this->slipUrl($slip), $l['flag']['link']);
    }

    public function test_a_payslip_in_a_finalised_monthly_run_is_neutral(): void
    {
        $aida = $this->leaver('Aida');
        $slip = $this->monthlySlip($aida, ['status' => 'finalized', 'finalized_at' => now()]);

        $l = $this->leavers()[$aida->id];
        $this->assertSame('monthly_final', $l['flag']['state']);
        $this->assertSame(['Already in the November 2026 payroll.', 'Sudah dalam gaji November 2026.'], $l['flag']['text']);
        $this->assertArrayNotHasKey('hint', $l['flag']);
        $this->assertSame($this->slipUrl($slip), $l['flag']['link']);
    }

    public function test_a_payslip_in_a_paid_monthly_run_is_green(): void
    {
        $aida = $this->leaver('Aida');
        $slip = $this->monthlySlip($aida, ['status' => 'finalized', 'finalized_at' => now(), 'paid_at' => now()]);

        $l = $this->leavers()[$aida->id];
        $this->assertSame('monthly_paid', $l['flag']['state']);
        $this->assertSame(['Paid in the November 2026 payroll.', 'Dibayar dalam gaji November 2026.'], $l['flag']['text']);
        $this->assertSame($this->slipUrl($slip), $l['flag']['link']);
    }

    public function test_a_draft_final_pay_opens_that_draft(): void
    {
        $aida = $this->leaver('Aida');
        $this->post(route('payroll.runs.final'), ['period' => '2026-11', 'leavers' => [['employee_id' => $aida->id]]])->assertSessionHasNoErrors();
        $slip = Payslip::where('employee_id', $aida->id)->firstOrFail();

        $l = $this->leavers()[$aida->id];
        $this->assertSame('draft_final', $l['flag']['state']);
        $this->assertSame(['Open draft', 'Buka draf'], $l['flag']['label']);
        $this->assertSame($this->slipUrl($slip), $l['flag']['link']);
        $this->assertNotNull($l['reason']);
    }

    public function test_missing_details_fix_opens_that_persons_own_tab(): void
    {
        $noStructure = $this->leaver('Dina', now()->toDateString(), false);
        $noBank = $this->leaver('Chong');
        $noBank->salaryStructure->update(['bank_account_no' => null]);
        $noNric = $this->leaver('Nora');
        $noNric->update(['nric' => null]);
        $noJoined = $this->leaver('Jamal');
        $noJoined->update(['joined_at' => null]);

        $leavers = $this->leavers();
        $profile = route('app.screen', 'profile');
        foreach ([[$noStructure, 'tab=bank&edit=bank'], [$noBank, 'tab=bank&edit=bank'], [$noNric, 'tab=personal'], [$noJoined, 'tab=employment']] as [$e, $tab]) {
            $this->assertSame('fix', $leavers[$e->id]['flag']['state'], $e->name);
            $this->assertSame(['Fix', 'Betulkan'], $leavers[$e->id]['flag']['label']);
            $this->assertSame($profile.'?emp='.$e->id.'&'.$tab, $leavers[$e->id]['flag']['link'], $e->name);
        }
        // Missing details alone never stopped a tick (the server names them on Create); that stays.
        $this->assertNull($leavers[$noBank->id]['reason']);
        $this->assertNotNull($leavers[$noStructure->id]['reason']);
    }

    public function test_no_payslip_in_the_last_month_stays_tickable_with_no_flag(): void
    {
        $eja = $this->leaver('Eja', '2026-11-05');
        // An October payslip is a different month: not a reason to stop final pay for November.
        $r = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-10', 'kind' => 'monthly', 'label' => 'October 2026', 'status' => 'draft']);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $r->id, 'employee_id' => $eja->id, 'basic' => 3000, 'gross' => 3000, 'net_pay' => 3000]);

        $l = $this->leavers()[$eja->id];
        $this->assertNull($l['reason']);
        $this->assertNull($l['flag']);
    }

    public function test_the_list_draws_the_monthly_group_and_the_buttons(): void
    {
        $this->leaver('Aida');

        $this->get('/app/payroll-process')->assertOk()
            ->assertSee('data-monthly-group', false)
            ->assertSee('data-leaver-flag-link', false)
            ->assertSee("t('Already in monthly payroll', 'Sudah dalam gaji bulanan')", false);
    }

    public function test_the_server_check_still_refuses_a_leaver_in_the_monthly_run(): void
    {
        $aida = $this->leaver('Aida');
        $this->monthlySlip($aida, ['status' => 'finalized', 'finalized_at' => now(), 'paid_at' => now()]);

        $this->post(route('payroll.runs.final'), ['period' => '2026-11', 'leavers' => [['employee_id' => $aida->id]]])->assertSessionHasErrors('leavers');
        $this->assertSame(0, PayrollRun::where('kind', 'final')->count());
    }

    public function test_access_is_unchanged_for_roles_without_pay(): void
    {
        $this->leaver('Aida');
        foreach (['employee', 'manager'] as $role) {
            $this->actingAsRole($role);
            $response = $this->get('/app/payroll-process');
            $this->assertTrue($response->status() === 403 || $response->viewData('payrollWizard') === null, $role);
            $response->assertDontSee('data-monthly-group', false);
        }
    }
}
