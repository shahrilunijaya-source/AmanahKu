<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\EnsurePayrollFullScope;
use App\Models\Employee;
use App\Models\PayrollAbsentDecision;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Only a member whose data scope covers all staff may process payroll (addition, 29 Dec 18:51).
 */
class PayrollFullScopeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00'));
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        PayrollItem::seedFor($this->tenant);
        foreach (['Worker', 'Other'] as $name) {
            $emp = Employee::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'staff_id' => 'AC-'.$name, 'status' => 'active', 'workload' => 'green',
                'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => '2020-01-01', 'salary' => 3100, 'marital_status' => 'single']);
            SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $emp->id, 'basic_salary' => 3100, 'nationality' => 'citizen',
                'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG'.$emp->id]);
        }
    }

    private function member(string $role, ?string $scope = null): self
    {
        $this->seq++;
        $user = User::create(['name' => ucfirst($role), 'email' => "u{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role] + ($scope ? ['data_scope' => $scope] : []));
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    private function draftRun(): PayrollRun
    {
        $this->member('hr')->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();

        return PayrollRun::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> route name => [url, body] */
    private function writeRoutes(PayrollRun $run): array
    {
        $slip = Payslip::query()->where('payroll_run_id', $run->id)->firstOrFail();

        return [
            'payroll.runs.create' => [route('payroll.runs.create'), ['period' => '2026-11', 'kind' => 'monthly', 'payment_date' => '2026-11-30']],
            'payroll.runs.approve' => [route('payroll.runs.approve', $run), []],
            'payroll.runs.finalize' => [route('payroll.runs.finalize', $run), ['payment_date' => '2026-12-31']],
            'payroll.runs.recheck-absent' => [route('payroll.runs.recheck-absent', $run), []],
            'payroll.runs.publish' => [route('payroll.runs.publish', $run), []],
            'payroll.runs.mark-paid' => [route('payroll.runs.mark-paid', $run), []],
            'payroll.runs.delete' => [route('payroll.runs.delete', $run), []],
            'payroll.runs.unlock' => [route('payroll.runs.unlock', $run), []],
            'payroll.payslips.update' => [route('payroll.payslips.update', $slip), ['overtime' => 100]],
            'payroll.payslips.lock' => [route('payroll.payslips.lock', $slip), []],
            'payroll.payslips.unlock' => [route('payroll.payslips.unlock', $slip), []],
            'payroll.payslips.reset' => [route('payroll.payslips.reset', $slip), []],
            'payroll.payslips.remark' => [route('payroll.payslips.remark', $slip), ['remark' => 'x']],
            'payroll.payslips.release-hold' => [route('payroll.payslips.release-hold', $slip), []],
            'payroll.payslips.carry-forward' => [route('payroll.payslips.carry-forward', $slip), []],
            'payroll.payslips.consent' => [route('payroll.payslips.consent', $slip), []],
            'payroll.absent-days.decide' => [route('payroll.absent-days.decide'), ['period' => '2026-12', 'decision' => 'paid', 'remark' => 'x',
                'days' => [['employee_id' => $slip->employee_id, 'date' => '2026-12-03']]]],
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [PayrollRun::query()->orderBy('id')->get(['id', 'status', 'totals'])->toArray(),
            Payslip::query()->orderBy('id')->get(['id', 'net_pay', 'gross_pay', 'pcb', 'locked_at', 'remark', 'deduction_consent_confirmed'])->toArray(), PayrollAbsentDecision::count()];
    }

    public function test_every_limited_scope_is_refused_on_every_write_route_and_nothing_changes(): void
    {
        $run = $this->draftRun();
        $routes = $this->writeRoutes($run);
        $this->assertCount(17, $routes);
        $before = $this->snapshot();

        foreach (['own', 'team', 'department', 'branch'] as $scope) {
            foreach (['hr', 'management', 'director'] as $role) {
                foreach ($routes as $name => [$url, $body]) {
                    $this->member($role, $scope)->postJson($url, $body)->assertForbidden()
                        ->assertJsonPath('message', EnsurePayrollFullScope::MESSAGE, "$role/$scope on $name");
                }
            }
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_hr_and_director_on_the_default_scope_process_as_today_with_identical_money(): void
    {
        $nets = [];
        foreach (['hr', 'director'] as $role) {
            $this->member($role)->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
            $run = PayrollRun::query()->latest('id')->firstOrFail();
            $nets[$role] = Payslip::query()->where('payroll_run_id', $run->id)->orderBy('employee_id')->get(['employee_id', 'gross_pay', 'net_pay', 'pcb', 'epf_employee'])
                ->map(fn (Payslip $p) => $p->only(['gross_pay', 'net_pay', 'pcb', 'epf_employee']))->all();
            $this->post(route('payroll.runs.approve', $run))->assertSessionHasNoErrors();
            $this->post(route('payroll.runs.delete', $run));
        }
        $this->assertSame($nets['hr'], $nets['director']);
        // Management runs no payroll at all (Permissions::PAY_ROLES, Adri 29 Dec 22:41).
        $this->member('management')->post(route('payroll.runs.create'), ['period' => '2026-11', 'kind' => 'monthly', 'payment_date' => '2026-11-30'])->assertForbidden();
        $this->assertNotEmpty($nets['hr']);
    }

    public function test_default_scopes_are_full_for_payroll_roles_and_team_for_managers(): void
    {
        foreach (['hr' => 'company', 'management' => 'company', 'director' => 'company', 'manager' => 'team', 'employee' => 'company'] as $role => $scope) {
            $this->assertSame($scope, Permissions::defaultScopeForRole($role), $role);
        }
    }

    public function test_process_shows_a_plain_message_instead_of_the_wizard_to_a_limited_member(): void
    {
        $this->member('hr', 'branch')->get('/app/payroll-process')->assertOk()
            ->assertSee('Payroll needs access to all staff')->assertSee('Gaji perlu akses kepada semua staf')
            ->assertSee('Pentadbiran, Peranan & Kebenaran', false)
            ->assertDontSee(route('payroll.runs.create'));
        $this->member('hr')->get('/app/payroll-process')->assertOk()->assertDontSee('Payroll needs access to all staff')->assertSee(route('payroll.runs.create'));
    }

    public function test_review_and_payment_hide_the_refused_actions_from_a_limited_member_and_keep_them_for_company_scope(): void
    {
        $run = $this->draftRun();
        $slip = Payslip::query()->where('payroll_run_id', $run->id)->firstOrFail();
        $slip->forceFill(['deduction_cap_exceeded' => true, 'deduction_consent_confirmed' => true])->save();
        $review = '/app/payroll-review?run='.$run->id;
        $payment = '/app/payroll-payment?year=2026';
        $draftActions = [route('payroll.runs.approve', $run), route('payroll.runs.finalize', $run), route('payroll.runs.delete', $run)];
        $slipActions = [route('payroll.payslips.lock', $slip), route('payroll.payslips.unlock', $slip), route('payroll.payslips.reset', $slip), route('payroll.payslips.remark', $slip), route('payroll.payslips.consent', $slip)];

        $this->member('hr')->get($payment)->assertOk()->assertSee($draftActions);
        $this->member('hr')->get($review)->assertOk()->assertSee($slipActions)->assertSee('Save & recalculate', false);

        foreach (['own', 'team', 'department', 'branch'] as $scope) {
            $page = $this->member('director', $scope)->get($payment)->assertOk()->assertSee('Payroll needs access to all staff')->assertSee($run->label);
            foreach ($draftActions as $url) {
                $page->assertDontSee($url);
            }
            $page = $this->member('hr', $scope)->get($review)->assertOk()->assertSee('Payroll needs access to all staff')->assertSee($slip->employee->name);
            foreach ($slipActions as $url) {
                $page->assertDontSee($url);
            }
            $page->assertDontSee('Save & recalculate', false)->assertDontSee('Reset to Default')->assertDontSee('More adjustments');
        }

        // Finalized: unlock and delete are offered to company scope only; publish and mark paid likewise.
        $this->member('hr')->post(route('payroll.runs.finalize', $run), ['payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->assertSame('finalized', $run->fresh()->status);
        $finalActions = [route('payroll.runs.unlock', $run), route('payroll.runs.publish', $run), route('payroll.runs.mark-paid', $run), route('payroll.runs.delete', $run)];
        $this->member('hr')->get($payment)->assertOk()->assertSee($finalActions);
        $page = $this->member('director', 'branch')->get($payment)->assertOk();
        foreach ($finalActions as $url) {
            $page->assertDontSee($url);
        }
    }

    public function test_deduction_consent_is_refused_for_every_limited_scope_and_works_for_company_scope(): void
    {
        $slip = Payslip::query()->where('payroll_run_id', $this->draftRun()->id)->firstOrFail();
        $slip->forceFill(['deduction_cap_exceeded' => true, 'deduction_consent_confirmed' => false])->save();

        foreach (['own', 'team', 'department', 'branch'] as $scope) {
            $this->member('hr', $scope)->post(route('payroll.payslips.consent', $slip))->assertForbidden();
        }
        $this->assertFalse($slip->fresh()->deduction_consent_confirmed);

        $this->member('hr')->post(route('payroll.payslips.consent', $slip))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($slip->fresh()->deduction_consent_confirmed);
    }
}
