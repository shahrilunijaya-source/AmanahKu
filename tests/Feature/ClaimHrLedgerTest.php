<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\Department;
use App\Models\Employee;
use App\Models\OffboardingCase;
use App\Models\PayrollRun;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The All claims tab, HR view: summary by payroll month, a filtered and paged list whose
 * totals are the cards' totals, the CSV export of the same rows, one company only, and
 * only for the people who saw All claims before.
 */
class ClaimHrLedgerTest extends TestCase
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
        // The HR view by payroll ships switched off; these tests are about it switched on.
        config(['amanahku.claims_hr_ledger' => true]);

        $this->tenant = $this->company('acme', 'Acme');
        app(FeatureManager::class)->setTenant($this->tenant, 'module.payroll', true);
        $dept = Department::create(['tenant_id' => $this->tenant->id, 'name' => 'Engineering']);
        $this->director = $this->member('director', 'Dato Shahril');
        $this->manager = $this->member('manager', 'Kussairi Manager', $this->director->id);
        $this->hr = $this->member('hr', 'Hidayah HR', $this->director->id);
        $this->staff = $this->member('employee', 'Shazwan Staff', $this->manager->id);
        $this->staff->forceFill(['staff_id' => 'UJ-014', 'department_id' => $dept->id])->save();
        $this->aina = $this->member('employee', 'Nur Aina binti Abdullah Rahman Al-Hafiz', $this->manager->id);
    }

    private function company(string $slug, string $name): Tenant
    {
        return Tenant::create(['slug' => $slug, 'name' => $name, 'initials' => strtoupper(substr($slug, 0, 2)),
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
    }

    private function member(string $role, string $name, ?int $reportsToId = null, ?Tenant $tenant = null): Employee
    {
        $tenant ??= $this->tenant;
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => $role]);

        $employee = Employee::create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'name' => $name, 'status' => 'active', 'workload' => 'green',
            'reports_to_id' => $reportsToId, 'nric' => '900101-14-5501', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01', 'salary' => 4000]);
        SalaryStructure::forceCreate(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'basic_salary' => 4000,
            'epf_no' => '1', 'socso_no' => '1', 'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'tax_no' => 'SG'.$employee->id]);

        return $employee;
    }

    private function as(Employee $e, ?Tenant $tenant = null): self
    {
        $this->actingAs($e->user)->withSession(['current_tenant' => ($tenant ?? $this->tenant)->id]);

        return $this;
    }

    private function at(string $local): void
    {
        $this->travelTo(Carbon::parse($local, 'Asia/Kuala_Lumpur'));
    }

    /** @param array<string, mixed> $extra */
    private function claim(Employee $e, string $status, float $amount, string $submitted, array $extra = []): Claim
    {
        $claim = Claim::create(['tenant_id' => $e->tenant_id, 'employee_id' => $e->id, 'type' => 'expense', 'title' => 'Claim '.$amount,
            'amount' => $amount, 'status' => $status, 'date' => substr($submitted, 0, 10), ...$extra]);
        $claim->forceFill(['created_at' => Carbon::parse($submitted, 'Asia/Kuala_Lumpur')])->save();

        return $claim;
    }

    /**
     * November paid in a finalized run; in December (today, the 28th): two waiting past five
     * days, one waiting a day (after the cut-off, so January's), one approved, one declined
     * and one cancelled. Another company has a claim too.
     */
    private function scenario(): void
    {
        $this->at('2026-11-10 09:00:00');
        $paid = $this->claim($this->aina, 'approved', 60, '2026-11-10 09:00:00', ['title' => 'Hotel Ipoh', 'type' => 'travel']);
        $paid->forceFill(['approved_at' => now(), 'approved_by_id' => $this->director->id])->save();
        $this->at('2026-11-27 10:00:00');
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-11', 'payment_date' => '2026-11-30'])->assertSessionHasNoErrors();
        $run = PayrollRun::where('period', '2026-11')->firstOrFail();
        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame('paid', $paid->fresh()->status);

        $this->at('2026-12-28 10:00:00');
        $this->claim($this->staff, 'submitted', 100, '2026-12-03 08:00:00', ['title' => 'Client lunch Putrajaya']);
        $this->claim($this->staff, 'submitted', 20, '2026-12-27 08:00:00', ['title' => 'Parking KLCC']);
        $this->claim($this->aina, 'verified', 30, '2026-12-10 08:00:00', ['verified_at' => '2026-12-20 09:00:00', 'verified_by_id' => $this->manager->id]);
        $this->claim($this->aina, 'approved', 40, '2026-12-05 08:00:00', ['type' => 'medical', 'title' => 'Klinik Seri',
            'verified_by_id' => $this->manager->id, 'verified_at' => '2026-12-06 09:00:00', 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-07 09:00:00']);
        $this->claim($this->staff, 'rejected', 500, '2026-12-06 08:00:00', ['rejected_by_id' => $this->manager->id, 'rejected_at' => '2026-12-07 09:00:00']);
        $this->claim($this->staff, 'cancelled', 700, '2026-12-07 08:00:00');

        $other = $this->company('other', 'Other Sdn Bhd');
        $outsider = $this->member('employee', 'Outsider Person', null, $other);
        $this->claim($outsider, 'submitted', 999, '2026-12-03 08:00:00', ['title' => 'Other company claim']);
    }

    private function ledger(string $query = ''): TestResponse
    {
        return $this->as($this->hr)->get('/app/claims?tab=all'.$query)->assertOk();
    }

    public function test_the_summary_is_by_payroll_and_each_total_equals_its_list(): void
    {
        $this->scenario();

        $page = $this->ledger();
        $ledger = $page->viewData('claimLedger');
        $this->assertSame('2026-12', $ledger['thisPeriod']);
        $this->assertSame('2027-01', $ledger['nextPeriod']);
        $sum = $ledger['summary'];
        $this->assertSame([170.0, 3, 2], [$sum['this']['amount'], $sum['this']['count'], $sum['this']['waiting']]);
        $this->assertSame('2026-12-25 23:59:59', $sum['this']['deadline']->format('Y-m-d H:i:s'));
        $this->assertSame([20.0, 1], [$sum['next']['amount'], $sum['next']['count']]);
        $this->assertSame([150.0, 3, 2], [$sum['waiting']['amount'], $sum['waiting']['count'], $sum['waiting']['stuck']]);
        $this->assertNull($sum['this']['run'], 'December not run yet');

        // This payroll's list: its three counted claims plus the declined and cancelled ones, which are listed but not added in.
        $this->assertSame(170.0, $ledger['totals']['amount']);
        $this->assertSame(3, $ledger['totals']['count']);
        $this->assertSame(2, $ledger['totals']['excluded']);
        $this->assertSame($sum['this']['amount'], round($ledger['list']->reject(fn ($c) => in_array($c->status, ['rejected', 'cancelled'], true))->sum('amount'), 2));
        $page->assertSee('This payroll · December 2026')->assertSee('RM 170.00')->assertSee('Closed 25 Dec 2026')->assertSee('not run yet')
            ->assertSee('2 waiting 5 days or more');

        // Next payroll, through its card's own link.
        $next = $this->ledger('&pm=2027-01')->viewData('claimLedger');
        $this->assertSame($sum['next']['amount'], $next['totals']['amount']);
        $this->assertSame(['Parking KLCC'], $next['list']->pluck('title')->all());

        // Paid in November: the November run's claim, with the run's pay date.
        $nov = $this->ledger('&pm=2026-11&cst=paid');
        $novLedger = $nov->viewData('claimLedger');
        $this->assertSame([60.0, 1], [$novLedger['summary']['paid']['amount'], $novLedger['summary']['paid']['count']]);
        $this->assertSame(['Hotel Ipoh'], $novLedger['list']->pluck('title')->all());
        $nov->assertSee('Paid 30 Nov 2026')->assertSee('Dibayar 30 Nov 2026');
    }

    public function test_rows_say_who_holds_a_claim_who_approved_it_and_open_the_shared_timeline(): void
    {
        $this->scenario();

        $this->ledger()
            // Who has a waiting claim, and since when: submitted for the manager, verified for management.
            ->assertSee('Waiting for Kussairi Manager')->assertSee('since 3 Dec 2026 · 25 days')->assertSee('sejak 3 Dis 2026 · 25 hari')
            ->assertSee('Waiting for management')->assertSee('since 20 Dec 2026 · 8 days')
            // Approved by holds only the approver, the verifier under it.
            ->assertSee('Dato Shahril')->assertSee('Verified by Kussairi Manager')
            ->assertDontSee('With Kussairi Manager')->assertDontSee('With management')
            ->assertSee('Rejected')->assertSee('by Kussairi Manager')->assertSee('Cancelled')->assertSee('by the claimant')
            ->assertSee('Download claim form (December 2026)')
            ->assertSee('Engineering · UJ-014')
            ->assertSee('Nur Aina Binti Abdullah Rahman Al-Hafiz')
            ->assertSee('data-claim-timeline=', false)
            // The timeline names the manager for HR, not "your manager".
            ->assertSee('Waiting for Kussairi Manager to verify.')
            ->assertDontSee('Waiting for your manager to verify.')
            ->assertSee('data-stuck', false);
    }

    public function test_filters_by_status_type_search_and_all_months(): void
    {
        $this->scenario();
        $titles = fn (string $q) => $this->ledger($q)->viewData('claimLedger')['list']->pluck('title')->sort()->values()->all();

        $this->assertSame(['Claim 30', 'Client lunch Putrajaya', 'Parking KLCC'], $titles('&pm=all&cst=waiting'));
        $this->assertSame(['Client lunch Putrajaya'], $titles('&cst=submitted'));
        $this->assertSame(['Klinik Seri'], $titles('&ctype=medical'));
        $this->assertSame(['Claim 500'], $titles('&cst=rejected'));
        $this->assertSame(['Claim 500', 'Claim 700', 'Client lunch Putrajaya'], $titles('&cq=uj-014'));
        $this->assertSame(['Claim 500', 'Claim 700', 'Client lunch Putrajaya'], $titles('&cq=engineering'));
        $this->assertSame(['Claim 30', 'Klinik Seri'], $titles('&cq=aina'));
        // An unknown status or type is ignored rather than emptying the list.
        $this->assertCount(5, $titles('&cst=bogus&ctype=bogus'));
        // The Approvals tab's own filters do not touch this list.
        $this->assertCount(5, $titles('&q=nobody&st=approved'));
    }

    public function test_two_hundred_claims_page_fifty_at_a_time_and_totals_cover_every_page(): void
    {
        $this->at('2026-12-28 10:00:00');
        for ($i = 0; $i < 200; $i++) {
            $this->claim($this->staff, 'approved', 10, '2026-12-0'.(1 + $i % 9).' 08:00:00');
        }

        $first = $this->ledger();
        $ledger = $first->viewData('claimLedger');
        $this->assertSame(200, $ledger['page']->total());
        $this->assertCount(50, $ledger['page']->items());
        $this->assertSame(2000.0, $ledger['summary']['this']['amount']);
        $this->assertSame(2000.0, $ledger['totals']['amount']);
        $first->assertSee('Showing 1–50 of 200')->assertSee('claims_page=2', false);

        $last = $this->ledger('&claims_page=4');
        $this->assertCount(50, $last->viewData('claimLedger')['page']->items());
        $last->assertSee('Showing 151–200 of 200');
    }

    public function test_the_list_runs_the_same_number_of_queries_for_three_claims_or_forty(): void
    {
        $this->scenario();
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->ledger();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $count(); // the first request of a session sets up caches once; measure after it
        $before = $count();
        for ($i = 0; $i < 12; $i++) {
            $p = $this->member('employee', 'Extra '.$i, $this->manager->id);
            $this->claim($p, 'submitted', 5, '2026-12-04 08:00:00');
            $this->claim($p, 'approved', 5, '2026-12-04 08:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-12-05 08:00:00']);
            $this->claim($p, 'rejected', 5, '2026-12-04 08:00:00', ['rejected_by_id' => $this->manager->id]);
        }

        $this->assertSame($before, $count());
    }

    public function test_export_has_the_screens_columns_and_follows_its_filters(): void
    {
        $this->scenario();

        $csv = $this->as($this->hr)->get('/app/claims/export?pm=2026-12')->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')->streamedContent();
        $lines = array_values(array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF"))));
        $this->assertSame('"Claim date",Employee,"Staff ID",Department,Type,Claim,Receipt,"Amount (RM)","Approved by","Payroll month",Status,"Paid on"', $lines[0]);
        $this->assertCount(1 + 5 + 1, $lines, 'header, five December rows, total');
        $this->assertStringContainsString('2026-12-03,"Shazwan Staff",UJ-014,Engineering,Expense,"Client lunch Putrajaya",No,100.00,,"December 2026","Waiting for Kussairi Manager · since 3 Dec 2026 · 25 days",', $csv);
        $this->assertStringContainsString('"Klinik Seri",No,40.00,"Dato Shahril · Verified by Kussairi Manager","December 2026",Approved,', $csv);
        $this->assertStringContainsString('TOTAL,,,,,,,170.00', $csv);
        $this->assertStringContainsString('"the December 2026 payroll; excludes rejected, cancelled and claims not in any payroll"', $csv);
        $this->assertStringContainsString('"all months; excludes rejected and cancelled"', $this->as($this->hr)->get('/app/claims/export?pm=all')->streamedContent());
        $this->assertStringContainsString('"rejected and cancelled claims are not added up"', $this->as($this->hr)->get('/app/claims/export?pm=2026-12&cst=rejected')->streamedContent());
        $this->assertStringNotContainsString('Other company claim', $csv);

        $medical = $this->as($this->hr)->get('/app/claims/export?pm=2026-12&ctype=medical')->streamedContent();
        $this->assertStringContainsString('Klinik Seri', $medical);
        $this->assertStringNotContainsString('Client lunch', $medical);
        $this->assertStringContainsString('TOTAL,,,,,,,40.00', $medical);

        $paid = $this->as($this->hr)->get('/app/claims/export?pm=2026-11&cst=paid')->streamedContent();
        $this->assertStringContainsString('"Hotel Ipoh",No,60.00,"Dato Shahril · Approved without manager verification","November 2026",Paid,"30 Nov 2026"', $paid);

        $this->assertDatabaseHas('audit_logs', ['action' => 'Exported company claims']);
    }

    public function test_another_companys_claims_never_appear(): void
    {
        $this->scenario();

        $page = $this->ledger('&pm=all');
        $this->assertFalse($page->viewData('claimLedger')['list']->contains('title', 'Other company claim'));
        $page->assertDontSee('Other company claim')->assertDontSee('Outsider Person');
        $this->assertSame(150.0, $page->viewData('claimLedger')['summary']['waiting']['amount']);
    }

    public function test_only_management_and_hr_get_the_ledger_or_its_export(): void
    {
        $this->scenario();

        foreach ([$this->staff, $this->manager] as $who) {
            $this->as($who)->get('/app/claims?tab=all')->assertOk()->assertViewMissing('claimLedger')->assertDontSee('data-claims-hr', false);
            $this->as($who)->get('/app/claims/export')->assertForbidden();
        }
        $this->as($this->director)->get('/app/claims?tab=all')->assertOk()->assertViewHas('claimLedger');
        $this->as($this->director)->get('/app/claims/export')->assertOk();
    }

    public function test_a_leavers_claim_no_payroll_takes_gets_one_line_a_filter_and_no_payroll_total(): void
    {
        $this->at('2026-12-28 10:00:00');
        $late = $this->claim($this->aina, 'approved', 80, '2026-12-26 09:00:00', ['title' => 'Last taxi', 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-27 09:00:00']);
        $this->claim($this->staff, 'approved', 25, '2026-12-27 09:00:00', ['title' => 'Stationery']);
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        // She left on the 20th; the December draft was made without her late claim.
        $this->aina->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();

        $page = $this->ledger();
        $ledger = $page->viewData('claimLedger');
        $this->assertSame('rebuild', $ledger['payroll'][$late->id]['state']);
        $this->assertSame(['amount' => 80.0, 'count' => 1], $ledger['summary']['unpaid']);
        // Never counted in a payroll's total, whichever month it names.
        $this->assertSame(25.0, $ledger['summary']['this']['amount'] + $ledger['summary']['next']['amount']);
        $page->assertSee('data-unpaid-alert', false)
            ->assertSee('1 claim from someone who has left is not in any payroll (RM 80.00). HR to check.')
            ->assertSee('cst=unpaid', false);

        $only = $this->ledger('&pm=all&cst=unpaid');
        $this->assertSame(['Last taxi'], $only->viewData('claimLedger')['list']->pluck('title')->all());
        $only->assertSee('data-pay-state="rebuild"', false)->assertSee('Not in any payroll')
            ->assertSee('Needs the December 2026 payroll redone: HR to delete it and create it again');

        $csv = $this->as($this->hr)->get('/app/claims/export?pm=all&cst=unpaid')->streamedContent();
        $this->assertStringContainsString('"Not in any payroll · Needs the December 2026 payroll redone: HR to delete it and create it again"', $csv);
    }

    public function test_a_row_says_why_its_payroll_is_not_the_one_its_date_gives(): void
    {
        $this->at('2026-12-20 10:00:00');
        $moved = $this->claim($this->staff, 'verified', 40, '2026-12-10 09:00:00', ['title' => 'Late taxi', 'verified_at' => '2026-12-11 09:00:00']);
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->at('2026-12-28 10:00:00');

        $page = $this->ledger('&pm=all');
        $this->assertSame('Moved from Dec 2026: that payroll was made before approval', $page->viewData('claimLedger')['meta'][$moved->id]['payNote'][0]);
        $page->assertSee('Moved from Dec 2026: that payroll was made before approval');
    }

    public function test_a_leavers_row_says_the_last_payroll_takes_it(): void
    {
        $this->at('2026-12-28 10:00:00');
        // Leaving on the 31st: her last payroll, December, takes a claim the cut-off gives January.
        $this->aina->forceFill(['last_working_day' => '2026-12-31'])->save();
        $leaver = $this->claim($this->aina, 'submitted', 30, '2026-12-27 09:00:00', ['title' => 'Farewell lunch']);
        $other = $this->claim($this->staff, 'submitted', 20, '2026-12-27 09:00:00', ['title' => 'Parking KLCC']);

        $page = $this->ledger('&pm=all');
        $meta = $page->viewData('claimLedger')['meta'];
        $this->assertSame(['2026-12', '2027-01'], [$meta[$leaver->id]['month'], $meta[$other->id]['month']]);
        $this->assertSame(['Leaving 31 Dec 2026: paid in the last payroll', 'Berhenti 31 Dis 2026: dibayar dalam gaji terakhir'], $meta[$leaver->id]['payNote']);
        $this->assertNull($meta[$other->id]['payNote']);
        $page->assertSee('Leaving 31 Dec 2026: paid in the last payroll');
    }

    public function test_the_leaver_line_shows_only_when_leaving_gave_the_month(): void
    {
        $this->at('2026-12-28 10:00:00');
        // Siti is known to be leaving only from her offboarding case; the cut-off gives her
        // 27 Dec claim January, her last day gives it December.
        $siti = $this->member('employee', 'Siti Offboarding', $this->manager->id);
        OffboardingCase::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $siti->id, 'reason' => 'resignation',
            'last_day' => '2026-12-31', 'status' => 'in_progress']);
        $sitiClaim = $this->claim($siti, 'submitted', 30, '2026-12-27 09:00:00', ['title' => 'Siti lunch']);
        // Farah leaves on the 31st too, but her 5 Dec claim is December's by its own date.
        $farah = $this->member('employee', 'Farah Leaver', $this->manager->id);
        $farah->forceFill(['last_working_day' => '2026-12-31'])->save();
        $farahClaim = $this->claim($farah, 'submitted', 20, '2026-12-05 09:00:00', ['title' => 'Farah parking']);

        $page = $this->ledger('&pm=all');
        $meta = $page->viewData('claimLedger')['meta'];
        $this->assertSame(['2026-12', '2026-12'], [$meta[$sitiClaim->id]['month'], $meta[$farahClaim->id]['month']]);
        $this->assertSame(['Leaving 31 Dec 2026: paid in the last payroll', 'Berhenti 31 Dis 2026: dibayar dalam gaji terakhir'], $meta[$sitiClaim->id]['payNote']);
        $this->assertNull($meta[$farahClaim->id]['payNote']);
        $page->assertSee('Leaving 31 Dec 2026: paid in the last payroll');
    }

    public function test_a_leaver_whose_claim_missed_a_payroll_already_made_reads_moved_from(): void
    {
        // Lim leaves on 15 Jan. December is run while his 22 Dec claim still waits.
        $lim = $this->member('employee', 'Lim Leaver', $this->manager->id);
        $lim->forceFill(['last_working_day' => '2027-01-15'])->save();
        $this->at('2026-12-23 10:00:00');
        $moved = $this->claim($lim, 'verified', 40, '2026-12-22 09:00:00', ['title' => 'Lim taxi', 'verified_at' => '2026-12-22 15:00:00']);
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->at('2026-12-28 10:00:00');
        $january = $this->claim($lim, 'submitted', 25, '2026-12-27 09:00:00', ['title' => 'Lim parking']);

        $page = $this->ledger('&pm=all');
        $meta = $page->viewData('claimLedger')['meta'];
        $this->assertSame(['2027-01', '2027-01'], [$meta[$moved->id]['month'], $meta[$january->id]['month']]);
        $this->assertSame(['Moved from Dec 2026: that payroll was made before approval', 'Dipindah dari Dis 2026: gaji itu dibuat sebelum kelulusan'], $meta[$moved->id]['payNote']);
        $this->assertNull($meta[$january->id]['payNote']);
        $page->assertSee('Moved from Dec 2026: that payroll was made before approval')->assertDontSee('Leaving 15 Jan 2027');
    }

    public function test_every_card_equals_its_own_list_and_csv_with_every_state_present(): void
    {
        $this->scenario();
        // December is run (a draft), then Aina leaves on the 20th: her claims the run left
        // out are in no payroll, two of them still waiting for approval.
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $leftWaiting = $this->claim($this->aina, 'submitted', 15.25, '2026-12-27 08:00:00', ['title' => 'Leaver waiting']);
        $leftApproved = $this->claim($this->aina, 'approved', 33.10, '2026-12-27 08:00:00', ['title' => 'Leaver approved', 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-27 09:00:00']);
        $this->aina->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();
        // Older data: marked paid with no payslip.
        $this->claim($this->staff, 'paid', 88, '2026-12-27 09:00:00', ['title' => 'Paid outside payroll']);
        $this->claim($this->staff, 'approved', 70, '2026-12-27 09:00:00', ['title' => 'Next month approved', 'approved_by_id' => $this->director->id]);

        $page = $this->ledger();
        $ledger = $page->viewData('claimLedger');
        $meta = $ledger['meta'];
        $this->assertTrue($meta[$leftWaiting->id]['unpaid'] && $meta[$leftApproved->id]['unpaid']);
        $this->assertContains('in_payroll', array_column($meta, 'stage'));
        $html = $page->getContent();
        $link = function (string $marker) use ($html): string {
            $this->assertMatchesRegularExpression('/<a href="([^"]+)"[^>]*'.preg_quote($marker, '/').'/', $html, $marker);
            preg_match('/<a href="([^"]+)"[^>]*'.preg_quote($marker, '/').'/', $html, $m);

            return html_entity_decode($m[1]);
        };
        $alert = (function () use ($html): string {
            preg_match('/data-unpaid-alert.*?<a href="([^"]+)"/s', $html, $m);

            return html_entity_decode($m[1]);
        })();
        $cards = [
            'this' => [$link('data-card="this"'), $ledger['summary']['this']],
            'next' => [$link('data-card="next"'), $ledger['summary']['next']],
            'waiting' => [$link('data-card="waiting"'), $ledger['summary']['waiting']],
            'paid' => [$link('data-card="paid"'), $ledger['summary']['paid']],
            'unpaid' => [$alert, $ledger['summary']['unpaid']],
        ];
        // Her two new claims and her verified one from 10 Dec.
        $this->assertSame(3, $ledger['summary']['unpaid']['count']);

        foreach ($cards as $name => [$href, $card]) {
            $query = (string) parse_url($href, PHP_URL_QUERY);
            $list = $this->as($this->hr)->get('/app/claims?'.$query)->assertOk()->viewData('claimLedger');
            $this->assertSame([$card['amount'], $card['count']], [$list['totals']['amount'], $list['totals']['count']], "$name card vs its list");

            $csv = $this->as($this->hr)->get('/app/claims/export?'.$query)->assertOk()->streamedContent();
            $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF")))));
            $total = array_pop($rows);
            array_shift($rows);
            $this->assertSame(number_format($card['amount'], 2, '.', ''), $total[7], "$name card vs its CSV total");
            $this->assertCount($list['page']->total(), $rows, "$name list vs its CSV rows");
        }

        // The waiting card holds both leaver claims still waiting, and their rows say why no payroll takes them.
        $waiting = $this->ledger('&pm=all&cst=waiting');
        $this->assertTrue($waiting->viewData('claimLedger')['list']->contains('id', $leftWaiting->id));
        $waiting->assertSee('data-unpaid-reason', false)->assertSee('Needs the December 2026 payroll redone');
        // On a phone the reason has its own full-width line in the card.
        $this->assertStringContainsString('class="c-why"', $waiting->getContent());
    }

    public function test_no_leaver_line_when_every_claim_has_a_payroll(): void
    {
        $this->scenario();

        $this->ledger()->assertDontSee('data-unpaid-alert', false);
    }

    public function test_an_empty_payroll_links_to_the_next_one_and_the_intro_speaks_to_hr(): void
    {
        $this->at('2026-12-28 10:00:00');
        $this->claim($this->staff, 'submitted', 20, '2026-12-27 08:00:00', ['title' => 'Parking KLCC']);

        $this->ledger()
            ->assertSee('No claims for the December 2026 payroll')
            ->assertSee('data-next-payroll-link', false)
            ->assertSee('See the January 2027 payroll: 1 claim, RM 20.00')
            ->assertSee('pm=2027-01', false)
            ->assertSee('See which payroll pays each claim, and what still waits for approval.');
    }

    public function test_a_claim_marked_paid_without_a_payroll_names_no_month_and_counts_in_no_month(): void
    {
        $this->at('2026-12-28 10:00:00');
        // Older data: paid, but no payslip holds it and no paid date.
        $this->claim($this->staff, 'paid', 88, '2026-12-27 09:00:00', ['title' => 'Sales calls', 'approved_by_id' => $this->director->id]);

        $page = $this->ledger();
        $ledger = $page->viewData('claimLedger');
        $this->assertNull($ledger['meta'][$ledger['list']->first()?->id ?? 0]['month'] ?? null);
        $this->assertSame([0.0, 0.0, 0.0], [$ledger['summary']['this']['amount'], $ledger['summary']['next']['amount'], $ledger['summary']['paid']['amount']]);
        $this->assertSame(0.0, $this->ledger('&pm=2027-01&cst=paid')->viewData('claimLedger')['summary']['paid']['amount']);

        $all = $this->ledger('&pm=all');
        $this->assertSame(['Sales calls'], $all->viewData('claimLedger')['list']->pluck('title')->all());
        $csv = $this->as($this->hr)->get('/app/claims/export?pm=all')->streamedContent();
        $this->assertStringContainsString('"Sales calls",No,88.00,"Dato Shahril",,Paid,', $csv);
    }

    public function test_empty_company_shows_an_empty_payroll_not_an_error(): void
    {
        $this->at('2026-12-28 10:00:00');

        $this->ledger()
            ->assertSee('No claims for the December 2026 payroll')
            ->assertSee('RM 0.00')
            ->assertSee('not run yet')
            ->assertDontSee('Showing ');
    }

    public function test_one_claim_and_the_malay_labels(): void
    {
        $this->at('2026-12-28 10:00:00');
        $this->claim($this->staff, 'approved', 12.5, '2026-12-02 08:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-12-03 08:00:00']);

        $this->ledger()
            ->assertSee('Showing 1–1 of 1')
            ->assertSee('1 claim')
            ->assertSee('Gaji bulan ini · Disember 2026')
            ->assertSee('Diluluskan oleh')
            ->assertSee('2 Dis 2026');
    }
}
