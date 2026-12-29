<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may see pay (Adri, 29 Dec 22:41): the person themselves, and HR and director
 * (Permissions::PAY_ROLES). Staff, managers (including the subject's own manager) and
 * management see only their own. One case per role for each way a pay figure goes out of
 * the people and payroll screens.
 */
class PayVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Employee $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
    }

    /** Log in as $role; the subject (salary RM 7,354) reports to whoever logs in. */
    private function loginAs(string $role): Employee
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        $viewer = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => 'Viewer '.$role,
            'status' => 'active', 'workload' => 'green', 'joined_at' => '2025-01-06', 'salary' => 1111,
        ]);
        $this->subject = Employee::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Demo Subjek', 'status' => 'active', 'workload' => 'green',
            'joined_at' => '2025-01-06', 'salary' => 7354, 'reports_to_id' => $viewer->id,
        ]);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $viewer;
    }

    private function publishedPayslipFor(Employee $employee): Payslip
    {
        $run = PayrollRun::forceCreate([
            'tenant_id' => $this->tenant->id, 'period' => '2026-06', 'label' => 'June 2026', 'status' => 'finalized',
            'finalized_at' => now(), 'published_at' => now(),
        ]);

        return Payslip::forceCreate([
            'tenant_id' => $this->tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id,
            'basic' => 7354, 'gross' => 7354, 'total_deductions' => 0, 'net_pay' => 7354, 'employer_cost' => 7354,
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function payRoles(): array
    {
        return ['hr' => ['hr'], 'director' => ['director']];
    }

    /** @return array<string, array{0: string}> */
    public static function otherRoles(): array
    {
        return ['staff' => ['employee'], 'manager' => ['manager'], 'management' => ['management']];
    }

    public function test_the_pay_roles_are_one_list_matched_without_the_director_collapse(): void
    {
        $this->assertSame(['director', 'hr'], Permissions::PAY_ROLES);
        foreach (['director', 'hr'] as $role) {
            $this->assertTrue(Permissions::canSeePay($role));
        }
        foreach (['management', 'employee', 'manager', null, 'supervisor'] as $role) {
            $this->assertFalse(Permissions::canSeePay($role));
        }
    }

    #[DataProvider('payRoles')]
    public function test_a_pay_role_sees_salary_in_the_directory_and_profile(string $role): void
    {
        $this->loginAs($role);

        $this->get('/app/directory')->assertOk()->assertSee('RM 7,354');
        $this->get('/app/profile?emp='.$this->subject->id)->assertOk()->assertSee('MYR 7,354.00');
    }

    #[DataProvider('otherRoles')]
    public function test_staff_managers_and_management_see_no_salary_of_others(string $role): void
    {
        $this->loginAs($role);

        $directory = $this->get('/app/directory');
        if ($directory->status() === 200) {
            $directory->assertDontSee('7,354');
        }
        $this->get('/app/profile?emp='.$this->subject->id)->assertOk()->assertDontSee('7,354');
    }

    public function test_management_gets_no_salary_in_the_progression_batch_picker(): void
    {
        $this->loginAs('management');

        $this->get('/app/progression?batch=update')->assertOk()
            ->assertSee('data-emp="'.$this->subject->id.'"', false)
            ->assertDontSee('data-salary=', false);
    }

    #[DataProvider('payRoles')]
    public function test_a_pay_role_sets_salary_on_the_employment_tab(string $role): void
    {
        $this->loginAs($role);

        $this->post("/app/employees/{$this->subject->id}/employment", ['effective_on' => '2026-03-01', 'salary' => 8000])->assertRedirect();
        $this->assertSame(8000.0, (float) $this->subject->fresh()->salary);
    }

    #[DataProvider('otherRoles')]
    public function test_a_forged_salary_post_from_staff_managers_or_management_changes_nothing(string $role): void
    {
        $this->loginAs($role);

        // Management may still edit the employment record and progression, just not salary.
        $this->post("/app/employees/{$this->subject->id}/employment", ['effective_on' => '2026-03-01', 'salary' => 1]);
        $this->post("/app/progression/{$this->subject->id}/update", ['effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => 'x', 'salary' => 1]);
        $this->post('/app/progression/batch/salary', ['employee_ids' => [$this->subject->id], 'effective_on' => '2026-03-01', 'mode' => 'set_amount', 'value' => 1])->assertForbidden();
        $this->assertSame(7354.0, (float) $this->subject->fresh()->salary);
    }

    #[DataProvider('payRoles')]
    public function test_a_pay_role_opens_the_payslip_and_ea_form_of_others(string $role): void
    {
        $this->loginAs($role);
        $payslip = $this->publishedPayslipFor($this->subject);

        $this->get(route('payroll.payslips.pdf', $payslip))->assertOk();
        $this->get("/app/payroll/employees/{$this->subject->id}/ea-form/2026")->assertOk();
    }

    #[DataProvider('otherRoles')]
    public function test_staff_managers_and_management_open_only_their_own_payslip_and_ea_form(string $role): void
    {
        $viewer = $this->loginAs($role);

        $this->get(route('payroll.payslips.pdf', $this->publishedPayslipFor($this->subject)))->assertForbidden();
        $this->get("/app/payroll/employees/{$this->subject->id}/ea-form/2026")->assertForbidden();

        $own = Payslip::forceCreate([
            'tenant_id' => $this->tenant->id, 'payroll_run_id' => PayrollRun::firstOrFail()->id, 'employee_id' => $viewer->id,
            'basic' => 1111, 'gross' => 1111, 'total_deductions' => 0, 'net_pay' => 1111, 'employer_cost' => 1111,
        ]);
        $this->get(route('payroll.payslips.pdf', $own))->assertOk();
        $this->get("/app/payroll/employees/{$viewer->id}/ea-form/2026")->assertOk();
        $this->get('/app/payroll-my')->assertOk();
        $this->get(route('app.screen', ['screen' => 'payroll-my', 'payslip' => $own->id]))->assertOk()->assertSee('1,111');
        $this->get(route('app.screen', ['screen' => 'payroll-my', 'payslip' => $own->id - 1]))->assertOk()->assertDontSee('7,354');
    }

    #[DataProvider('payRoles')]
    public function test_a_pay_role_reaches_payroll_processing_director_included(string $role): void
    {
        $this->loginAs($role);

        foreach (['payroll-process', 'payroll-review', 'payroll-transaction', 'payroll-payment', 'payroll-form'] as $screen) {
            $this->get("/app/{$screen}")->assertOk();
        }
        $this->get('/app/payroll')->assertRedirect(route('app.screen', 'payroll-process'));
    }

    #[DataProvider('otherRoles')]
    public function test_staff_managers_and_management_are_refused_payroll_screens(string $role): void
    {
        $this->loginAs($role);

        foreach (['payroll-process', 'payroll-review', 'payroll-transaction', 'payroll-payment', 'payroll-form'] as $screen) {
            $this->get("/app/{$screen}")->assertForbidden();
        }
        $this->get('/app/payroll')->assertRedirect(route('app.screen', 'payroll-my'));
    }

    /**
     * Every payroll route group of the FINAL RULE point 2, one or more routes each:
     * attendance review, transactions, opening figures, salary structure, PCB clear, TP1,
     * CP38, notices, runs, payslips, PDFs, exports and files, forms.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function payrollRoutes(PayrollRun $run, Payslip $payslip): array
    {
        $e = $this->subject->id;

        return [
            ['GET', '/app/payroll/absent-days'], ['GET', '/app/payroll/attendance'], ['GET', "/app/payroll/absent-days/{$e}/leave"], ['POST', '/app/payroll/absent-days/decide'],
            ['GET', '/app/payroll/pull-preview'],
            ['POST', '/app/payroll/salary'], ['POST', '/app/payroll/opening'], ['POST', '/app/payroll/opening/preview'], ['POST', '/app/payroll/opening/import'],
            ['POST', '/app/payroll/pcb-clear'], ['POST', '/app/payroll/fixed-transactions'], ['POST', '/app/payroll/individual-transactions'],
            ['POST', '/app/payroll/cp38'], ['POST', '/app/payroll/tp1-claims'], ['POST', "/app/payroll/employees/{$e}/cp21"], ['POST', "/app/payroll/employees/{$e}/forms/cp22/2026"],
            ['POST', '/app/payroll/runs'], ['POST', "/app/payroll/runs/{$run->id}/approve"], ['POST', "/app/payroll/runs/{$run->id}/finalize"], ['POST', "/app/payroll/runs/{$run->id}/publish"],
            ['POST', "/app/payroll/runs/{$run->id}/mark-paid"], ['POST', "/app/payroll/runs/{$run->id}/unlock"], ['POST', "/app/payroll/runs/{$run->id}/delete"], ['POST', "/app/payroll/runs/{$run->id}/recheck-absent"],
            ['POST', "/app/payroll/payslips/{$payslip->id}"], ['POST', "/app/payroll/payslips/{$payslip->id}/lock"], ['POST', "/app/payroll/payslips/{$payslip->id}/reset"], ['POST', "/app/payroll/payslips/{$payslip->id}/remark"],
            ['GET', "/app/payroll/payslips/{$payslip->id}/preview"], ['GET', "/app/payroll/runs/{$run->id}/payslips-pdf"],
            ['GET', "/app/payroll/runs/{$run->id}/bank-file"], ['GET', "/app/payroll/runs/{$run->id}/register"], ['GET', "/app/payroll/runs/{$run->id}/statutory-report"], ['GET', "/app/payroll/runs/{$run->id}/journal"],
            ['GET', '/app/payroll/summary/2026'], ['GET', '/app/payroll/zakat/2026-06'],
            ['GET', '/app/payroll/ea-forms/2026'], ['GET', '/app/payroll/form-e/2026'], ['GET', '/app/payroll/form-e/2026/pdf'], ['GET', '/app/payroll/form-e/2026/cp8d'],
            ['GET', '/app/payroll/forms/cp22/2026/pdf'], ['GET', '/app/payroll/forms/sip2/pdf'],
        ];
    }

    #[DataProvider('otherRoles')]
    public function test_every_payroll_route_refuses_staff_managers_and_management(string $role): void
    {
        $this->loginAs($role);
        $payslip = $this->publishedPayslipFor($this->subject);

        foreach ($this->payrollRoutes($payslip->payrollRun, $payslip) as [$method, $uri]) {
            $this->assertSame(403, $this->call($method, $uri)->getStatusCode(), "{$role} {$method} {$uri}");
        }
    }

    #[DataProvider('payRoles')]
    public function test_every_payroll_route_lets_hr_and_director_in(string $role): void
    {
        $this->loginAs($role);
        $payslip = $this->publishedPayslipFor($this->subject);

        foreach ($this->payrollRoutes($payslip->payrollRun, $payslip) as [$method, $uri]) {
            $this->assertNotSame(403, $this->call($method, $uri)->getStatusCode(), "{$role} {$method} {$uri}");
        }
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function apiPayslipCount(): array
    {
        return ['staff' => ['employee', 1], 'manager' => ['manager', 1], 'management' => ['management', 1], 'director' => ['director', 2], 'hr' => ['hr', 2]];
    }

    #[DataProvider('apiPayslipCount')]
    public function test_api_payslips_follow_the_pay_roles(string $role, int $expected): void
    {
        $viewer = $this->loginAs($role);
        $this->publishedPayslipFor($this->subject);
        Payslip::forceCreate([
            'tenant_id' => $this->tenant->id, 'payroll_run_id' => PayrollRun::firstOrFail()->id, 'employee_id' => $viewer->id,
            'basic' => 1111, 'gross' => 1111, 'total_deductions' => 0, 'net_pay' => 1111, 'employer_cost' => 1111,
        ]);
        $token = $viewer->user->mintApiToken($this->tenant, 'test')->plainTextToken;

        $this->getJson('/api/v1/payslips', ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonCount($expected, 'data');
    }
}
