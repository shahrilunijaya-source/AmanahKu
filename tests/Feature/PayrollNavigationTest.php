<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollCp38Month;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureManager;
use App\Support\Amanahku;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PayrollNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const HR_SCREENS = ['payroll-transaction', 'payroll-process', 'payroll-review', 'payroll-payment', 'payroll-form'];

    private const ALL_SCREENS = ['payroll', 'payroll-my', 'payroll-transaction', 'payroll-process', 'payroll-review', 'payroll-payment', 'payroll-form'];

    private Tenant $tenant;

    private User $hr;

    private User $manager;

    private User $empUser;

    private Employee $emp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);

        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->hr->id, 'name' => 'Boss', 'status' => 'active', 'workload' => 'green',
            'nric' => '900101-14-5501', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01']);

        $this->manager = User::create(['name' => 'Lead', 'email' => 'lead@example.com', 'password' => Hash::make('password')]);
        $this->manager->tenants()->attach($this->tenant->id, ['role' => 'manager']);
        Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->manager->id, 'name' => 'Lead', 'status' => 'active', 'workload' => 'green',
            'nric' => '900101-14-5502', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01']);

        $this->empUser = User::create(['name' => 'Worker', 'email' => 'worker@example.com', 'password' => Hash::make('password')]);
        $this->empUser->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        $this->emp = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->empUser->id, 'name' => 'Worker', 'status' => 'active', 'workload' => 'green', 'salary' => 4000,
            'nric' => '900101-14-5503', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01']);
    }

    private function acting(User $user): self
    {
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    public function test_hr_opens_every_payroll_screen(): void
    {
        foreach (array_merge(['payroll-my'], self::HR_SCREENS) as $screen) {
            $this->acting($this->hr)->get("/app/{$screen}")->assertOk();
        }
    }

    public function test_employee_opens_my_payroll_but_not_the_hr_screens(): void
    {
        $this->acting($this->empUser)->get('/app/payroll-my')->assertOk();

        foreach (self::HR_SCREENS as $screen) {
            $this->acting($this->empUser)->get("/app/{$screen}")->assertForbidden();
        }
    }

    public function test_manager_cannot_open_the_hr_screens(): void
    {
        foreach (self::HR_SCREENS as $screen) {
            $this->acting($this->manager)->get("/app/{$screen}")->assertForbidden();
        }
    }

    public function test_parent_payroll_lands_by_role(): void
    {
        $this->acting($this->hr)->get('/app/payroll')->assertRedirect('/app/payroll-process');
        $this->acting($this->empUser)->get('/app/payroll')->assertRedirect('/app/payroll-my');

        $director = User::create(['name' => 'Chief', 'email' => 'chief@example.com', 'password' => Hash::make('password')]);
        $director->tenants()->attach($this->tenant->id, ['role' => 'director']);
        $this->acting($director)->get('/app/payroll')->assertRedirect('/app/payroll-process');
        $this->acting($director)->get('/app/payroll-payment')->assertOk();
    }

    public function test_sidebar_lists_the_pay_pages_flat_for_hr_and_my_payroll_under_my_work_for_staff(): void
    {
        $hr = $this->acting($this->hr)->get('/app/dash')->assertOk()->getContent();
        foreach (self::HR_SCREENS as $screen) {
            $this->assertStringContainsString(route('app.screen', ['screen' => $screen]), $hr);
        }
        $this->assertStringContainsString(route('app.screen', ['screen' => 'payroll-my']), $hr);

        // Five flat pages in Payroll & Claims; a person's own payslips sit in My Work.
        $nav = collect($this->acting($this->hr)->get('/app/dash')->viewData('nav'));
        $this->assertSame(self::HR_SCREENS, $nav->where('section', 'Payroll & Claims')->pluck('id')->intersect(self::HR_SCREENS)->values()->all());
        $this->assertSame('My Work', $nav->firstWhere('id', 'payroll-my')['section']);

        $staff = $this->acting($this->empUser)->get('/app/dash')->assertOk()->getContent();
        $this->assertStringContainsString(route('app.screen', ['screen' => 'payroll-my']), $staff);
        foreach (self::HR_SCREENS as $screen) {
            $this->assertStringNotContainsString(route('app.screen', ['screen' => $screen]).'"', $staff);
        }
    }

    public function test_each_payroll_page_has_its_own_sidebar_icon(): void
    {
        $html = $this->acting($this->hr)->get('/app/dash')->assertOk()->getContent();
        $icons = collect(Amanahku::nav())->whereIn('id', array_merge(['payroll-my'], self::HR_SCREENS))->pluck('icon');

        $this->assertCount(6, $icons->filter()->unique());
        foreach ($icons as $d) {
            $this->assertStringContainsString('<path d="'.$d.'">', $html);
        }
    }

    public function test_module_off_hides_all_seven_ids(): void
    {
        app(FeatureManager::class)->setTenant($this->tenant, 'module.payroll', false);

        foreach (self::ALL_SCREENS as $screen) {
            $this->acting($this->hr)->get("/app/{$screen}")->assertNotFound();
        }

        $html = $this->acting($this->hr)->get('/app/dash')->assertOk()->getContent();
        $this->assertStringNotContainsString('>Payroll<', $html);
        $this->assertStringNotContainsString(route('app.screen', ['screen' => 'payroll-my']), $html);
    }

    /** @return array<string, list<string>> screen => tab ids that are stubs */
    private static function stubTabs(): array
    {
        return [
            'payroll-my' => ['tp1'],
            'payroll-process' => ['bonus', 'control'],
            'payroll-review' => ['batch-remove'],
            'payroll-payment' => ['audit'],
            'payroll-form' => ['bbcd'],
        ];
    }

    public function test_every_stub_tab_renders_the_not_yet_available_card(): void
    {
        foreach (self::stubTabs() as $screen => $tabs) {
            $html = $this->acting($this->hr)->get("/app/{$screen}")->assertOk()->getContent();
            foreach ($tabs as $tab) {
                $this->assertStringContainsString("x-show=\"tab === '{$tab}'\"", $html, "{$screen} lacks tab {$tab}");
            }
            $this->assertStringContainsString('Not yet available', $html);
            $this->assertMatchesRegularExpression('/Spec F\d+|Follow-up/', $html);
        }
    }

    public function test_transaction_screen_has_no_stub_tabs_left(): void
    {
        $this->acting($this->hr)->get('/app/payroll-transaction')->assertOk()
            ->assertDontSee('Not yet available')
            ->assertSee('No one has a monthly zakat deduction.');
    }

    public function test_transaction_screen_shows_the_cp38_grid_and_monthly_zakat(): void
    {
        $emp = Employee::where('tenant_id', $this->tenant->id)->firstOrFail();
        PayrollCp38Month::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $emp->id, 'period' => now()->format('Y-m'), 'amount' => 1818]);
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $emp->id, 'basic_salary' => 3000, 'zakat_monthly' => 88.5]);

        $this->acting($this->hr)->get('/app/payroll-transaction?tab=cp38')->assertOk()
            ->assertSee('action="'.route('payroll.cp38.update').'"', false)
            ->assertSee('1818')->assertSee('88.50');
    }

    public function test_tab_query_selects_the_opening_tab(): void
    {
        $this->acting($this->hr)->get('/app/payroll-form?tab=hrdf')->assertOk()->assertSee("x-data=\"{ tab: 'hrdf' }\"", false);
        $this->acting($this->hr)->get('/app/payroll-form?tab=nope')->assertOk()->assertSee("x-data=\"{ tab: 'form-e' }\"", false);
    }

    private function finalizedPayslipFor(Employee $employee, string $period = '2026-03'): Payslip
    {
        $run = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => $period, 'label' => 'Run '.$period, 'status' => 'finalized', 'finalized_at' => now(), 'published_at' => now()]);
        $slip = new Payslip(['employee_id' => $employee->id]);
        $slip->tenant_id = $this->tenant->id;
        $slip->payroll_run_id = $run->id;
        $slip->forceFill(['basic' => 4000, 'gross' => 4000, 'net_pay' => 3500])->save();

        return $slip;
    }

    public function test_my_payroll_shows_own_slip_and_acknowledges_it_once(): void
    {
        // Spec F13: acknowledgement is opt-in per company, off by default.
        app(FeatureManager::class)->setTenant($this->tenant, 'payroll.payslip_acknowledgement', true);
        $slip = $this->finalizedPayslipFor($this->emp);

        $this->acting($this->empUser)->get('/app/payroll-my?payslip='.$slip->id)->assertOk()
            ->assertSee(route('payroll.payslips.acknowledge', $slip), false)
            ->assertSee('EA Form');

        $this->acting($this->empUser)->post(route('payroll.payslips.acknowledge', $slip))
            ->assertRedirect(route('app.screen', ['screen' => 'payroll-my', 'payslip' => $slip->id]));
        $this->assertNotNull($slip->fresh()->acknowledged_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Acknowledged payslip']);

        $this->acting($this->empUser)->post(route('payroll.payslips.acknowledge', $slip))->assertStatus(422);
        $this->acting($this->empUser)->get('/app/payroll-my?payslip='.$slip->id)->assertOk()->assertSee('Acknowledged on');
    }

    public function test_cannot_acknowledge_another_persons_payslip(): void
    {
        app(FeatureManager::class)->setTenant($this->tenant, 'payroll.payslip_acknowledgement', true);
        $other = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->manager->id, 'name' => 'Lead2', 'status' => 'active', 'workload' => 'green',
            'nric' => '900101-14-5504', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01']);
        $slip = $this->finalizedPayslipFor($other);

        $this->acting($this->empUser)->post(route('payroll.payslips.acknowledge', $slip))->assertForbidden();
        $this->assertNull($slip->fresh()->acknowledged_at);
    }

    public function test_employee_can_view_own_ea_form_but_not_anothers(): void
    {
        $this->finalizedPayslipFor($this->emp);
        $this->acting($this->empUser)->get(route('payroll.ea-form.show', ['employee' => $this->emp->id, 'year' => 2026]))->assertOk();

        $other = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Other', 'status' => 'active', 'workload' => 'green',
            'nric' => '900101-14-5505', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01']);
        $this->acting($this->empUser)->get(route('payroll.ea-form.show', ['employee' => $other->id, 'year' => 2026]))->assertForbidden();
    }

    public function test_transaction_screen_carries_the_fixed_individual_takeon_and_items_forms(): void
    {
        $html = $this->acting($this->hr)->get('/app/payroll-transaction')->assertOk()->getContent();

        $this->assertStringContainsString(route('payroll.fixed-transactions.store'), $html);
        $this->assertStringContainsString(route('payroll.individual-transactions.store'), $html);
        $this->assertStringContainsString(route('payroll.opening'), $html);
        $this->assertStringContainsString('Payroll Figures Take On', $html);
        $this->assertStringContainsString(route('app.screen', 'directory'), $html);
        $this->assertStringNotContainsString(route('payroll.salary'), $html);
    }

    public function test_individual_transaction_period_filter_targets_the_transaction_screen(): void
    {
        $this->acting($this->hr)->get('/app/payroll-transaction?tab=individual&itx_period=2026-02')->assertOk()
            ->assertSee('action="'.route('app.screen', 'payroll-transaction').'"', false)
            ->assertSee("x-data=\"{ tab: 'individual' }\"", false);
    }

    public function test_process_screen_has_the_create_form_and_run_links(): void
    {
        $slip = $this->finalizedPayslipFor($this->emp, '2026-01');
        $runId = $slip->payroll_run_id;

        $html = $this->acting($this->hr)->get('/app/payroll-process')->assertOk()->getContent();
        $this->assertStringContainsString(route('payroll.runs.create'), $html);
        $this->assertStringContainsString('Month End', $html);
        $this->assertStringContainsString(e(route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $runId])), $html);
        $this->assertStringContainsString(e(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'run' => $runId])), $html);
    }

    public function test_review_screen_lists_the_run_and_its_payslips(): void
    {
        $slip = $this->finalizedPayslipFor($this->emp, '2026-02');

        $html = $this->acting($this->hr)->get('/app/payroll-review?tab=individual&run='.$slip->payroll_run_id)->assertOk()->getContent();
        // The run picker: a link to this run, marked current, with its status stamp.
        $this->assertStringContainsString(e(route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $slip->payroll_run_id])).'" aria-current="true"', $html);
        $this->assertStringContainsString('data-tone="success"', $html);
        $this->assertStringContainsString('Worker', $html);
        $this->assertStringContainsString(route('payroll.export.ea-forms', ['year' => 2026]), $html);
        $this->assertStringContainsString(route('payroll.ea-form.show', ['employee' => $this->emp->id, 'year' => 2026]), $html);
    }

    public function test_payment_screen_opened_from_a_run_in_january_shows_that_runs_december(): void
    {
        $this->travelTo('2027-01-05 09:00:00');
        $run = $this->finalizedPayslipFor($this->emp, '2026-12')->payrollRun;

        $html = $this->acting($this->hr)->get('/app/payroll-payment?tab=payout&run='.$run->id)->assertOk()->getContent();
        $this->assertStringContainsString('name="year" type="number" min="2020" max="2100" value="2026"', $html);
        $this->assertStringContainsString(route('payroll.export.bank', $run), $html);

        // An explicit year still wins over the run's own year.
        $html = $this->acting($this->hr)->get('/app/payroll-payment?tab=payout&year=2027&run='.$run->id)->assertOk()->getContent();
        $this->assertStringContainsString('name="year" type="number" min="2020" max="2100" value="2027"', $html);
    }

    public function test_payment_screen_lists_the_years_runs_with_actions_and_files(): void
    {
        $slip = $this->finalizedPayslipFor($this->emp, '2026-02');
        $run = $slip->payrollRun;

        $html = $this->acting($this->hr)->get('/app/payroll-payment?tab=payout&year=2026')->assertOk()->getContent();
        $this->assertStringContainsString($run->label, $html);
        $this->assertStringContainsString(route('payroll.export.bank', $run), $html);
        $this->assertStringContainsString(route('payroll.export.statutory', $run), $html);
        $this->assertStringContainsString(route('payroll.export.payslips-pdf', $run), $html);
        $this->assertStringContainsString(route('payroll.payslips.pdf', $slip), $html);
        $this->assertStringContainsString(route('payroll.form-e.cp8d', ['year' => 2026]), $html);
        // Spec F6: the agency upload files replaced the old "Spec F6" placeholder buttons.
        $this->assertStringContainsString(route('payroll.export.statutory-file', [$run, 'cp39']), $html);
        $this->assertStringContainsString(route('payroll.export.statutory-file', [$run, 'kwsp-form-a']), $html);

        $this->assertStringNotContainsString('No payroll runs in this year.', $html);
        $this->acting($this->hr)->get('/app/payroll-payment?tab=payout&year=2019')->assertOk()->assertSee('No payroll runs in this year.');
    }

    /** A finalized run not yet marked paid past its EA s.19 date says so in words, not just red. */
    public function test_payout_flags_an_unpaid_run_past_its_pay_by_date(): void
    {
        $run = $this->finalizedPayslipFor($this->emp, '2026-02')->payrollRun;

        $this->acting($this->hr)->get('/app/payroll-payment?tab=payout&year=2026')->assertOk()
            ->assertSee('Overdue · pay by')->assertSee($run->payByDate()->format('j M Y'));

        $run->forceFill(['paid_at' => now()])->save();
        $this->acting($this->hr)->get('/app/payroll-payment?tab=payout&year=2026')->assertOk()->assertDontSee('Overdue · pay by');
    }

    public function test_payment_date_is_saved_at_create_and_shown_on_payout(): void
    {
        // Everyone currently employed needs a structure and identifiers since the spec F2
        // readiness gate, not just the person under test.
        foreach (Employee::where('tenant_id', $this->tenant->id)->where('id', '!=', $this->emp->id)->get() as $other) {
            $other->update(['salary' => 3000]);
            SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $other->id, 'basic_salary' => 3000,
                'epf_no' => '1', 'socso_no' => '1', 'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'tax_no' => 'SG1']);
        }
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->emp->id, 'basic_salary' => 4000,
            'epf_no' => '1', 'socso_no' => '1', 'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'tax_no' => 'SG1']);

        $this->acting($this->hr)->get('/app/payroll-process')->assertSee('name="payment_date"', false);

        $this->acting($this->hr)->post(route('payroll.runs.create'), ['period' => '2026-03', 'payment_date' => '2026-03-25'])->assertRedirect();
        $run = PayrollRun::where('period', '2026-03')->firstOrFail();
        $this->assertSame('2026-03-25', $run->payment_date->toDateString());

        $this->acting($this->hr)->get('/app/payroll-payment?tab=payout&year=2026')->assertOk()->assertSee('25 Mar 2026');

        $this->acting($this->hr)->post(route('payroll.runs.create'), ['period' => '2026-04', 'payment_date' => 'not-a-date'])->assertSessionHasErrors('payment_date');
        $this->acting($this->hr)->post(route('payroll.runs.create'), ['period' => '2026-05'])->assertSessionHasNoErrors();
        $this->assertNull(PayrollRun::where('period', '2026-05')->firstOrFail()->payment_date);
    }

    public function test_run_actions_land_on_payout_management(): void
    {
        $slip = $this->finalizedPayslipFor($this->emp, '2026-02');
        $run = $slip->payrollRun;
        $run->forceFill(['status' => 'draft', 'finalized_at' => null])->save();

        $this->acting($this->hr)->post(route('payroll.runs.approve', $run))
            ->assertRedirect(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => '2026', 'run' => $run->id]));
        // The run's own year, so a December run still shows when HR works in January.
        $this->acting($this->hr)->post(route('payroll.runs.delete', $run))
            ->assertRedirect(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => '2026']));
    }

    public function test_form_screen_links_form_e_and_profile_links_my_payroll(): void
    {
        $slip = $this->finalizedPayslipFor($this->emp, '2026-02');

        $this->acting($this->hr)->get('/app/payroll-form')->assertOk()
            ->assertSee(route('payroll.form-e.show', ['year' => now()->year]), false)
            ->assertSee(route('payroll.form-e.pdf', ['year' => now()->year]), false);

        $this->acting($this->empUser)->get('/app/profile')->assertOk()
            ->assertSee(e(route('app.screen', ['screen' => 'payroll-my', 'payslip' => $slip->id])), false);
    }

    public function test_the_old_payroll_view_is_gone(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/screens/payroll.blade.php'));
    }
}
