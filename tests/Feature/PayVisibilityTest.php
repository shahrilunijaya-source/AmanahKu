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
 * Who may see pay (Adri, 29 Dec): the person themselves, and HR, management and director
 * (Permissions::PAY_ROLES). Staff and managers, including the subject's own manager, see
 * only their own. One case per role for each way a pay figure goes out of the people and
 * payroll screens.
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
        return ['hr' => ['hr'], 'management' => ['management'], 'director' => ['director']];
    }

    /** @return array<string, array{0: string}> */
    public static function otherRoles(): array
    {
        return ['staff' => ['employee'], 'manager' => ['manager']];
    }

    public function test_the_pay_roles_are_one_list_matched_without_the_director_collapse(): void
    {
        $this->assertSame(['director', 'management', 'hr'], Permissions::PAY_ROLES);
        foreach (['director', 'management', 'hr'] as $role) {
            $this->assertTrue(Permissions::canSeePay($role));
        }
        foreach (['employee', 'manager', null, 'supervisor'] as $role) {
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
    public function test_staff_and_managers_see_no_salary_of_others(string $role): void
    {
        $this->loginAs($role);

        $directory = $this->get('/app/directory');
        if ($directory->status() === 200) {
            $directory->assertDontSee('7,354');
        }
        $this->get('/app/profile?emp='.$this->subject->id)->assertOk()->assertDontSee('7,354');
    }

    #[DataProvider('payRoles')]
    public function test_a_pay_role_sets_salary_on_the_employment_tab(string $role): void
    {
        $this->loginAs($role);

        $this->post("/app/employees/{$this->subject->id}/employment", ['effective_on' => '2026-03-01', 'salary' => 8000])->assertRedirect();
        $this->assertSame(8000.0, (float) $this->subject->fresh()->salary);
    }

    #[DataProvider('otherRoles')]
    public function test_a_forged_salary_post_from_staff_or_a_manager_changes_nothing(string $role): void
    {
        $this->loginAs($role);

        $this->post("/app/employees/{$this->subject->id}/employment", ['effective_on' => '2026-03-01', 'salary' => 1])->assertForbidden();
        $this->post("/app/progression/{$this->subject->id}/update", ['effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => 'x', 'salary' => 1])->assertForbidden();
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
    public function test_staff_and_managers_open_only_their_own_payslip_and_ea_form(string $role): void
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
    public function test_staff_and_managers_are_refused_payroll_screens(string $role): void
    {
        $this->loginAs($role);

        foreach (['payroll-process', 'payroll-review', 'payroll-transaction', 'payroll-payment', 'payroll-form'] as $screen) {
            $this->get("/app/{$screen}")->assertForbidden();
        }
        $this->get('/app/payroll')->assertRedirect(route('app.screen', 'payroll-my'));
    }
}
