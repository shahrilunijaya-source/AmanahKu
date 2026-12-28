<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\Employee;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * While the HR view by payroll is switched off (config amanahku.claims_hr_ledger, the
 * default), All claims is the company list production has had since 8ec5f9eb: the same tab
 * and URL, the same people, and an approved claim naming its payroll under the cut-off
 * rules. The server export is not there. Switched on, the HR view comes back.
 */
class ClaimAllListTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private int $seq = 0;

    private Employee $director;

    private Employee $manager;

    private Employee $hr;

    private Employee $staff;

    private Employee $aina;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        app(FeatureManager::class)->setTenant($this->tenant, 'module.payroll', true);
        $this->director = $this->member('director', 'Dato Director');
        $this->manager = $this->member('manager', 'Kussairi Manager', $this->director->id);
        $this->hr = $this->member('hr', 'Hidayah HR', $this->director->id);
        $this->staff = $this->member('employee', 'Shazwan Staff', $this->manager->id);
        $this->aina = $this->member('employee', 'Nur Aina', $this->manager->id);
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));
    }

    private function member(string $role, string $name, ?int $reportsToId = null): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        $employee = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => $name, 'status' => 'active', 'workload' => 'green',
            'reports_to_id' => $reportsToId, 'nric' => '900101-14-5501', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01', 'salary' => 4000]);
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $employee->id, 'basic_salary' => 4000,
            'epf_no' => '1', 'socso_no' => '1', 'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'tax_no' => 'SG'.$employee->id]);

        return $employee;
    }

    private function as(Employee $e): self
    {
        $this->actingAs($e->user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    /** @param  array<string, mixed>  $extra */
    private function claim(Employee $e, string $status, float $amount, string $submitted, array $extra = []): Claim
    {
        $claim = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'type' => 'expense', 'title' => 'Claim '.$amount,
            'amount' => $amount, 'status' => $status, 'date' => substr($submitted, 0, 10), ...$extra]);
        $claim->forceFill(['created_at' => Carbon::parse($submitted, 'Asia/Kuala_Lumpur')])->save();

        return $claim;
    }

    public function test_the_hr_view_ships_switched_off(): void
    {
        $this->assertFalse(config('amanahku.claims_hr_ledger'));
    }

    public function test_hr_and_management_get_the_company_list_production_has(): void
    {
        $this->claim($this->staff, 'submitted', 100, '2026-12-03 08:00:00', ['title' => 'Client lunch']);
        $this->claim($this->aina, 'cancelled', 700, '2026-12-07 08:00:00');
        $this->claim($this->staff, 'approved', 50, '2026-11-20 08:00:00', ['title' => 'November taxi']);

        foreach ([$this->hr, $this->director] as $who) {
            $page = $this->as($who)->get('/app/claims?tab=all')->assertOk()
                ->assertViewMissing('claimLedger')
                ->assertDontSee('data-claims-hr', false)
                ->assertSee('Company claims')
                ->assertSee('Every claim across the company for the month')
                ->assertSee('Export CSV')
                ->assertSee("tab: 'all'", false);
            // This month by claim date, every status listed (the totals leave out declined and cancelled).
            $this->assertSame(['Claim 700', 'Client lunch'], $page->viewData('allClaims')->pluck('title')->all());
            $this->assertSame('2026-12', $page->viewData('claimsMonth'));
        }

        // The month picker's parameter still works.
        $november = $this->as($this->hr)->get('/app/claims?tab=all&claims_month=2026-11')->assertOk();
        $this->assertSame(['November taxi'], $november->viewData('allClaims')->pluck('title')->all());
    }

    public function test_an_approved_claim_names_its_payroll_under_the_cut_off_and_a_leavers_says_hr_to_check(): void
    {
        // Submitted the 27th, after the cut-off on the 25th: January's payroll, not "next run".
        $this->claim($this->staff, 'approved', 25, '2026-12-27 09:00:00', ['title' => 'Stationery', 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-27 10:00:00']);
        $this->claim($this->staff, 'approved', 35, '2026-12-05 09:00:00', ['title' => 'Parking', 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-06 10:00:00']);
        $late = $this->claim($this->aina, 'approved', 80, '2026-12-26 09:00:00', ['title' => 'Last taxi', 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-27 09:00:00']);
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        // She left on the 20th; the December draft was made without her late claim.
        $this->aina->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();

        $page = $this->as($this->hr)->get('/app/claims?tab=all')->assertOk();

        $this->assertSame('rebuild', $page->viewData('claimPayroll')[$late->id]['state']);
        $page->assertSee('Jan 2027 payroll')
            ->assertSee('Dec 2026 payroll')
            ->assertSee('Needs the December 2026 payroll redone: HR to delete it and create it again')
            ->assertSee('Nur Aina')
            ->assertDontSee('pays next run');
    }

    public function test_the_browser_csv_neutralises_cells_that_would_run_as_formulas(): void
    {
        $html = $this->as($this->hr)->get('/app/claims?tab=all')->assertOk()->getContent();

        preg_match_all('/x-data="([^"]*)"/', $html, $attributes);
        $script = collect($attributes[1])->first(fn (string $js) => str_contains($js, 'exportCsv()'));
        $this->assertNotNull($script, 'The All claims script is whole.');
        $this->assertStringContainsString('/^[=+\\-@\\t\\r]/.test(s)', html_entity_decode($script));
        $this->assertStringContainsString('esc(r.name)', $script);
    }

    public function test_staff_get_no_all_claims_and_its_url_opens_their_own_tab(): void
    {
        // HR's own claim: neither the staff member nor the manager has any reason to see it.
        $this->claim($this->hr, 'submitted', 100, '2026-12-03 08:00:00', ['title' => 'Someone elses lunch']);

        foreach ([$this->staff, $this->manager] as $who) {
            $this->as($who)->get('/app/claims?tab=all')->assertOk()
                ->assertViewMissing('allClaims')
                ->assertViewMissing('claimLedger')
                ->assertDontSee('Company claims')
                ->assertDontSee('Someone elses lunch')
                ->assertDontSee("tab: 'all'", false);
        }
    }

    public function test_the_server_export_is_not_there_while_the_hr_view_is_off(): void
    {
        $this->as($this->hr)->get('/app/claims/export')->assertNotFound();
        $this->as($this->director)->get('/app/claims/export?pm=all')->assertNotFound();
        $this->as($this->staff)->get('/app/claims/export')->assertForbidden();
    }

    public function test_the_links_into_claims_open_the_list(): void
    {
        $this->claim($this->staff, 'submitted', 100, '2026-12-03 08:00:00', ['title' => 'Client lunch']);

        // Notifications and the dashboard link to the claims screen; the old approvals slug
        // with ?tab=all is what earlier links carried.
        $this->as($this->hr)->get(route('app.screen', 'claims'))->assertOk()->assertSee('All claims')->assertViewHas('allClaims');
        $this->as($this->hr)->get('/app/claim-approvals?tab=all')->assertOk()->assertSee("tab: 'all'", false)->assertSee('Company claims');
        $this->as($this->hr)->get('/app/dash')->assertOk();
    }

    public function test_switched_on_hr_gets_the_view_by_payroll_and_its_export(): void
    {
        config(['amanahku.claims_hr_ledger' => true]);
        $this->claim($this->staff, 'submitted', 100, '2026-12-03 08:00:00', ['title' => 'Client lunch']);

        $this->as($this->hr)->get('/app/claims?tab=all')->assertOk()
            ->assertViewHas('claimLedger')
            ->assertSee('data-claims-hr', false)
            ->assertDontSee('Every claim across the company for the month');
        $this->as($this->hr)->get('/app/claims/export')->assertOk();
        $this->as($this->staff)->get('/app/claims/export')->assertForbidden();
    }
}
