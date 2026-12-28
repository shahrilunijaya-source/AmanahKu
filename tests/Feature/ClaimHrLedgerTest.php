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
use App\Support\ClaimLedger;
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

    public function test_the_month_comes_first_and_its_three_steps_add_up_to_its_total(): void
    {
        $this->scenario();

        $page = $this->ledger();
        $ledger = $page->viewData('claimLedger');
        // December's run is not made yet, so December is the month to act on.
        $this->assertSame('2026-12', $ledger['focusPeriod']);
        $flow = $ledger['flow'];
        $this->assertSame('2026-12', $flow['period']);
        $this->assertSame([130.0, 2, 2], [$flow['steps']['waiting']['amount'], $flow['steps']['waiting']['count'], $flow['steps']['waiting']['stuck']]);
        $this->assertSame([40.0, 1], [$flow['steps']['ready']['amount'], $flow['steps']['ready']['count']]);
        $this->assertSame([0.0, 0], [$flow['steps']['paid']['amount'], $flow['steps']['paid']['count']]);
        $this->assertSame(['amount' => 170.0, 'count' => 3], $flow['total']);
        $this->assertSame('2026-12-25 23:59:59', $flow['deadline']->format('Y-m-d H:i:s'));
        $this->assertNull($flow['run'], 'December not made yet');
        $this->assertSame(['2026-11', '2027-01'], [$flow['prev'], $flow['next']]);
        // The list adds up what the steps add up; rejected and cancelled are listed, not added.
        $this->assertSame([170.0, 3, 2], [$ledger['totals']['amount'], $ledger['totals']['count'], $ledger['totals']['excluded']]);

        $page->assertSee('December 2026 payroll')->assertSee('Gaji Disember 2026')
            ->assertSee('Claims up to 25 Dec 2026.')->assertSee('Tuntutan hingga 25 Dis 2026.')->assertSee('Payroll not made yet.')->assertSee('Gaji belum dibuat.')
            ->assertDontSee('2 waiting 5 days or more')
            ->assertSee('Waiting for: Kussairi (1), management (1)')->assertSee('Tunggu: Kussairi (1), pengurusan (1)')
            ->assertSee('Goes into December pay')->assertSee('Masuk gaji Disember')
            ->assertSee('Waiting for December pay')->assertSee('Tunggu gaji Disember')
            ->assertSee('Total: RM 170.00 (3 claims)')->assertSee('Jumlah: RM 170.00 (3 tuntutan)')
            ->assertSee('pm=2026-11', false)->assertSee('pm=2027-01', false);

        // The next month, through the heading's arrow.
        $next = $this->ledger('&pm=2027-01')->viewData('claimLedger');
        $this->assertSame([20.0, 1], [$next['flow']['steps']['waiting']['amount'], $next['flow']['total']['count']]);
        $this->assertSame(['Parking KLCC'], $next['list']->pluck('title')->all());

        // November: its run is finalised and paid, so its claim is in step 3 with the pay date.
        $nov = $this->ledger('&pm=2026-11');
        $novFlow = $nov->viewData('claimLedger')['flow'];
        $this->assertSame([60.0, 1], [$novFlow['steps']['paid']['amount'], $novFlow['steps']['paid']['count']]);
        $this->assertSame('finalized', $novFlow['run']);
        $nov->assertSee('November pay, paid 30 Nov 2026')->assertSee('Gaji November, dibayar 30 Nov 2026')->assertSee('Paid on 30 Nov 2026.')->assertSee('Dibayar pada 30 Nov 2026.')->assertSee('November pay, paid 30 Nov')->assertSee('Gaji November, dibayar 30 Nov');
    }

    public function test_every_claim_of_the_month_is_in_exactly_one_step_and_each_step_equals_its_list_and_csv(): void
    {
        $this->scenario();
        $this->at('2026-12-28 10:00:00');
        // A leaver's final pay for December, finalised: something in step 3 next to the other two.
        $leaver = $this->member('employee', 'Leaver Person', $this->manager->id);
        $this->claim($leaver, 'approved', 33.10, '2026-12-04 08:00:00', ['title' => 'Leaver taxi', 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-05 09:00:00']);
        $leaver->forceFill(['last_working_day' => '2026-12-20'])->save();
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id, 'payment_date' => '2026-12-20'])->assertSessionHasNoErrors();
        $final = PayrollRun::where('kind', 'final')->firstOrFail();
        $this->as($this->hr)->post("/app/payroll/runs/{$final->id}/finalize")->assertSessionHasNoErrors();

        $ledger = $this->ledger()->viewData('claimLedger');
        $flow = $ledger['flow'];
        $this->assertGreaterThan(0, $flow['steps']['waiting']['count']);
        $this->assertGreaterThan(0, $flow['steps']['ready']['count']);
        $this->assertGreaterThan(0, $flow['steps']['paid']['count']);
        $counted = $ledger['list']->filter(fn ($c) => in_array($ledger['meta'][$c->id]['step'], ClaimLedger::STEPS, true));
        $this->assertSame($flow['total']['count'], $counted->count());
        $this->assertSame($flow['total']['amount'], round((float) $counted->sum('amount'), 2));
        $this->assertSame($flow['total']['amount'], round(array_sum(array_map(fn ($s) => $s['amount'], $flow['steps'])), 2));
        // Step 3 names the date of the claims in it, here the leaver's final pay, and the row says why.
        $this->assertSame([1, 0], [$flow['steps']['paid']['finals'], $flow['steps']['paid']['monthly']]);
        $this->ledger()->assertSee('final pay, paid 20 Dec 2026')->assertSee('Gaji akhir Leaver, dibayar 20 Dis 2026')
            ->assertSee('Final pay, paid 20 Dec')->assertSee('Gaji akhir, dibayar 20 Dis')
            ->assertSee('Their own final pay on leaving, apart from the monthly pay');
        // Each claim in exactly one group.
        $this->assertSame($ledger['list']->count(), array_sum(array_column($ledger['groups'], 'count')));

        foreach (ClaimLedger::STEPS as $step) {
            $list = $this->ledger('&cst='.$step)->viewData('claimLedger');
            $this->assertSame([$flow['steps'][$step]['amount'], $flow['steps'][$step]['count']], [$list['totals']['amount'], $list['totals']['count']], "$step step vs its list");
            $this->assertTrue($list['list']->every(fn ($c) => $list['meta'][$c->id]['step'] === $step), "$step list holds only its step");

            $csv = $this->as($this->hr)->get('/app/claims/export?pm=2026-12&cst='.$step)->assertOk()->streamedContent();
            $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF")))));
            $total = array_pop($rows);
            array_shift($rows);
            $this->assertSame(number_format($flow['steps'][$step]['amount'], 2, '.', ''), $total[7], "$step step vs its CSV total");
            $this->assertCount($flow['steps'][$step]['count'], $rows, "$step step vs its CSV rows");
        }

        // The chosen step is marked, and a second click on it shows all again.
        $chosen = $this->ledger('&cst=waiting')->getContent();
        $this->assertMatchesRegularExpression('/data-step="waiting"\s+data-on aria-current="true"/', $chosen);
        preg_match('/<a href="([^"]+)" role="listitem" class="uj-card uj-ch-step" data-step="waiting"/', $chosen, $m);
        $this->assertStringNotContainsString('cst=', html_entity_decode($m[1]));
    }

    public function test_once_the_month_is_finalised_the_page_opens_on_the_next(): void
    {
        $this->scenario();
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12', $this->ledger()->viewData('claimLedger')['focusPeriod'], 'a draft is still this month');
        $this->ledger()->assertSee('Payroll in draft.');

        $run = PayrollRun::where('period', '2026-12')->where('kind', 'monthly')->firstOrFail();
        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $ledger = $this->ledger()->viewData('claimLedger');
        $this->assertSame('2027-01', $ledger['focusPeriod']);
        $this->assertSame('2027-01', $ledger['flow']['period']);
    }

    public function test_a_month_paid_by_its_pay_and_a_final_pay_names_both(): void
    {
        $this->at('2026-12-10 10:00:00');
        $leaver = $this->member('employee', 'Leaver Person', $this->manager->id);
        $this->claim($leaver, 'approved', 30, '2026-12-04 08:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-12-05 09:00:00']);
        $this->claim($this->staff, 'approved', 20, '2026-12-04 08:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-12-05 09:00:00']);
        $leaver->forceFill(['last_working_day' => '2026-12-12'])->save();
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id, 'payment_date' => '2026-12-12'])->assertSessionHasNoErrors();
        $final = PayrollRun::where('kind', 'final')->firstOrFail();
        $this->as($this->hr)->post("/app/payroll/runs/{$final->id}/finalize")->assertSessionHasNoErrors();
        $this->at('2026-12-28 10:00:00');
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-28'])->assertSessionHasNoErrors();
        $monthly = PayrollRun::where('kind', 'monthly')->firstOrFail();
        $this->as($this->hr)->post("/app/payroll/runs/{$monthly->id}/finalize")->assertSessionHasNoErrors();

        $page = $this->ledger('&pm=2026-12');
        $paid = $page->viewData('claimLedger')['flow']['steps']['paid'];
        $this->assertSame([2, 1, 1], [$paid['count'], $paid['monthly'], $paid['finals']]);
        $page->assertSee('December pay and 1 final pay')->assertSee('Gaji Disember dan 1 gaji akhir')
            // Step 2 is empty because everything went into the pay, not because nothing was approved.
            ->assertSee('All included in payroll')->assertSee('Semua sudah masuk gaji')->assertDontSee('Nothing approved yet')
            ->assertSee('December pay, paid 28 Dec')->assertSee('Gaji Disember, dibayar 28 Dis')->assertSee('Final pay, paid 12 Dec');
    }

    public function test_a_finalised_pay_is_not_called_paid_before_its_pay_date(): void
    {
        $this->at('2026-12-20 10:00:00');
        $claim = $this->claim($this->staff, 'approved', 20, '2026-12-04 08:00:00', ['title' => 'Taxi', 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-05 09:00:00']);
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-30'])->assertSessionHasNoErrors();
        $run = PayrollRun::where('kind', 'monthly')->firstOrFail();
        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        // The stored status is paid (finalising does that); the page waits for the pay date.
        $this->assertSame('paid', $claim->fresh()->status);

        $this->at('2026-12-28 10:00:00');
        $page = $this->ledger('&pm=2026-12');
        $ledger = $page->viewData('claimLedger');
        $this->assertSame('ready', $ledger['meta'][$claim->id]['step']);
        $this->assertSame([20.0, 0.0], [$ledger['flow']['steps']['ready']['amount'], $ledger['flow']['steps']['paid']['amount']]);
        $page->assertSee('Goes into December pay, to be paid 30 Dec')->assertSee('Masuk gaji Disember, akan dibayar 30 Dis')
            ->assertSee('Payroll finalised, to be paid on 30 Dec 2026.')->assertSee('Waiting for December pay')
            ->assertDontSee('December pay, paid');
        $csv = $this->as($this->hr)->get('/app/claims/export?pm=2026-12&cst=ready')->streamedContent();
        $this->assertStringContainsString(',Taxi,No,20.00,', $csv);
        $this->assertStringContainsString(',Approved,"In payroll",', $csv);

        // On the pay date it moves to step 3.
        $this->at('2026-12-30 09:00:00');
        $after = $this->ledger('&pm=2026-12');
        $this->assertSame('paid', $after->viewData('claimLedger')['meta'][$claim->id]['step']);
        $after->assertSee('December pay, paid 30 Dec 2026')->assertSee('Gaji Disember, dibayar 30 Dis 2026')->assertSee('December pay, paid 30 Dec');
    }

    public function test_a_finalised_pay_with_no_pay_date_says_finalised_and_no_date(): void
    {
        $this->at('2026-12-20 10:00:00');
        $claim = $this->claim($this->staff, 'approved', 20, '2026-12-04 08:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-12-05 09:00:00']);
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-30'])->assertSessionHasNoErrors();
        $run = PayrollRun::where('kind', 'monthly')->firstOrFail();
        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $run->forceFill(['payment_date' => null])->save();

        $page = $this->ledger('&pm=2026-12');
        $this->assertSame('ready', $page->viewData('claimLedger')['meta'][$claim->id]['step']);
        $page->assertSee('Payroll finalised, no pay date.')->assertSee('Gaji dimuktamadkan, tiada tarikh bayaran.')
            ->assertSee('December pay finalised, no pay date')->assertDontSee('to be paid');
    }

    public function test_each_row_says_who_what_for_how_much_and_one_plain_sentence(): void
    {
        $this->scenario();

        $page = $this->ledger()
            ->assertSee('Who')->assertSee('What for')->assertSee('Amount')->assertSee('Now')
            ->assertSee('Siapa')->assertSee('Untuk apa')->assertSee('Jumlah')->assertSee('Sekarang')
            // Who has to do what, in one sentence.
            ->assertSee('Waiting for Kussairi to verify, 25 days')->assertSee('Tunggu Kussairi sahkan, 25 hari')
            ->assertSee('Waiting for management to approve, 8 days')->assertSee('Tunggu pengurusan lulus, 8 hari')
            ->assertSee('Goes into December pay')->assertSee('Masuk gaji Disember')
            ->assertSee('Rejected by Kussairi Manager')->assertSee('Ditolak oleh Kussairi Manager')
            ->assertSee('Cancelled by the claimant')
            // Groups by step with count and amount; rejected and cancelled closed at the end.
            ->assertSee('Not approved yet, 2 claims, RM 130.00')->assertSee('Belum lulus, 2 tuntutan, RM 130.00')
            ->assertSee('Approved, 1 claim, RM 40.00')->assertSee('Sudah lulus, 1 tuntutan, RM 40.00')
            ->assertSee('Rejected and cancelled, 2 claims, RM 1,200.00')
            ->assertSee('<details class="uj-ch-grp-x" data-group="excluded">', false)
            // Everything else is in the opened row, labelled.
            ->assertSee('Claim date')->assertSee('Verified by')->assertSee('Approved by')->assertSee('Receipt')->assertSee('Payroll month')
            ->assertSee('Dato Shahril')->assertSee('None attached')
            ->assertSee('Download claim form (December 2026)')
            ->assertSee('Engineering')
            ->assertSee('Nur Aina Binti Abdullah Rahman Al-Hafiz')
            ->assertSee('data-claim-timeline=', false)
            // The timeline names the manager for HR, not "your manager".
            ->assertSee('Waiting for Kussairi Manager to verify.')
            ->assertDontSee('Waiting for your manager to verify.')
            ->assertSee('data-stuck', false);

        // The longest wait first in the first group; the closed group last.
        $ledger = $page->viewData('claimLedger');
        $this->assertSame(['Client lunch Putrajaya', 'Claim 30', 'Klinik Seri'], $ledger['list']->take(3)->pluck('title')->all());
        $this->assertSame(['excluded', 'excluded'], $ledger['list']->slice(3)->map(fn ($c) => $ledger['meta'][$c->id]['step'])->values()->all());
    }

    public function test_filters_by_step_status_type_search_and_all_months(): void
    {
        $this->scenario();
        $titles = fn (string $q) => $this->ledger($q)->viewData('claimLedger')['list']->pluck('title')->sort()->values()->all();

        $this->assertSame(['Claim 30', 'Client lunch Putrajaya', 'Parking KLCC'], $titles('&pm=all&cst=waiting'));
        $this->assertSame(['Klinik Seri'], $titles('&cst=ready'));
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

        // Search stays in view; status, type and all months sit behind one Filter button that counts them.
        $this->ledger()->assertSee('data-filter-toggle', false)->assertDontSee('data-filter-count', false)->assertSee('Tapis');
        $this->ledger('&pm=all&cst=submitted&ctype=medical')->assertSee('data-filter-count>3<', false);
        // The checkbox for all months comes after the month, so ticking it wins.
        $this->assertMatchesRegularExpression('/name="pm" value="2026-12">.*name="pm" value="all"/s', $this->ledger()->getContent());
        // The export says what it exports.
        $this->ledger()->assertSee('Export CSV (5)')->assertSee('Eksport CSV (5)')->assertSee('Export 5 claims (the December 2026 payroll) to CSV');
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
        $this->assertSame(2000.0, $ledger['flow']['steps']['ready']['amount']);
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
        $this->assertSame('"Claim date",Employee,"Staff ID",Department,Type,Claim,Receipt,"Amount (RM)","Approved by","Payroll month",Step,Status,"Paid on"', $lines[0]);
        $this->assertCount(1 + 5 + 1, $lines, 'header, five December rows, total');
        $this->assertStringContainsString('2026-12-03,"Shazwan Staff",UJ-014,Engineering,Expense,"Client lunch Putrajaya",No,100.00,,"December 2026","Not approved yet","Waiting for Kussairi Manager · since 3 Dec 2026 · 25 days",', $csv);
        $this->assertStringContainsString('"Klinik Seri",No,40.00,"Dato Shahril · Verified by Kussairi Manager","December 2026",Approved,Approved,', $csv);
        $this->assertStringContainsString('TOTAL,,,,,,,170.00', $csv);
        $this->assertStringContainsString('"the December 2026 payroll; excludes rejected, cancelled and claims not in any payroll"', $csv);
        $this->assertStringContainsString('"all months; excludes rejected, cancelled and claims not in any payroll"', $this->as($this->hr)->get('/app/claims/export?pm=all')->streamedContent());
        $this->assertStringContainsString('"rejected and cancelled claims are not added up"', $this->as($this->hr)->get('/app/claims/export?pm=2026-12&cst=rejected')->streamedContent());
        $this->assertStringNotContainsString('Other company claim', $csv);

        $medical = $this->as($this->hr)->get('/app/claims/export?pm=2026-12&ctype=medical')->streamedContent();
        $this->assertStringContainsString('Klinik Seri', $medical);
        $this->assertStringNotContainsString('Client lunch', $medical);
        $this->assertStringContainsString('TOTAL,,,,,,,40.00', $medical);

        $paid = $this->as($this->hr)->get('/app/claims/export?pm=2026-11&cst=paid')->streamedContent();
        $this->assertStringContainsString('"Hotel Ipoh",No,60.00,"Dato Shahril · Approved without manager verification","November 2026","Paid in payroll",Paid,"30 Nov 2026"', $paid);

        $this->assertDatabaseHas('audit_logs', ['action' => 'Exported company claims']);
    }

    public function test_the_csv_neutralises_cells_that_would_run_as_formulas(): void
    {
        $this->at('2026-12-28 10:00:00');
        $this->claim($this->staff, 'submitted', 20, '2026-12-03 08:00:00', ['title' => '=HYPERLINK("http://x","y")']);

        $csv = $this->as($this->hr)->get('/app/claims/export?pm=2026-12')->streamedContent();
        $this->assertStringContainsString('"\'=HYPERLINK(""http://x"",""y"")"', $csv);
        $this->assertStringNotContainsString(',"=HYPERLINK', $csv);
    }

    public function test_another_companys_claims_never_appear(): void
    {
        $this->scenario();

        $page = $this->ledger('&pm=all');
        $this->assertFalse($page->viewData('claimLedger')['list']->contains('title', 'Other company claim'));
        $page->assertDontSee('Other company claim')->assertDontSee('Outsider Person');
        $this->assertSame(150.0, $page->viewData('claimLedger')['flow']['steps']['waiting']['amount']);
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

    public function test_a_leavers_claim_no_payroll_takes_gets_an_attention_line_a_filter_and_no_payroll_total(): void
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
        $this->assertSame(['amount' => 80.0, 'count' => 1, 'people' => [['name' => 'Nur Aina Binti Abdullah Rahman Al-Hafiz', 'amount' => 80.0, 'count' => 1, 'redo' => '2026-12', 'approved' => true]]], $ledger['summary']['unpaid']);
        // Never in a payroll's steps, whichever month it names.
        $this->assertSame(0.0, $ledger['flow']['total']['amount']);
        $this->assertSame(25.0, $this->ledger('&pm=2027-01')->viewData('claimLedger')['flow']['total']['amount']);
        // One calm box with one line and its button, in place of the old red line.
        $page->assertSee('data-attention', false)->assertSee('Needs attention')->assertSee('Perlu perhatian')
            ->assertSee('Nur Aina Binti Abdullah Rahman Al-Hafiz (has left): RM 80.00 not in pay yet. Redo the December pay.')
            ->assertSee('Nur Aina Binti Abdullah Rahman Al-Hafiz (sudah berhenti): RM 80.00 belum masuk gaji. Buat semula gaji Disember.')
            ->assertSee('data-unpaid-alert', false)
            ->assertSee('cst=unpaid', false)
            ->assertDontSee('HR has to pay or redo it');

        $only = $this->ledger('&pm=all&cst=unpaid');
        $this->assertSame(['Last taxi'], $only->viewData('claimLedger')['list']->pluck('title')->all());
        // The row says what to do; the how-to is in the opened row.
        $only->assertSee('data-pay-state="rebuild"', false)->assertSee('Not in any payroll')
            ->assertSee('Redo the December pay')->assertSee('Buat semula gaji Disember')
            ->assertSee('What HR does')->assertSee('HR to delete and recreate the December 2026 payroll');

        $csv = $this->as($this->hr)->get('/app/claims/export?pm=all&cst=unpaid')->streamedContent();
        $this->assertStringContainsString('"Not in any payroll","Not in any payroll · HR to delete and recreate the December 2026 payroll"', $csv);
    }

    public function test_claims_still_waiting_in_other_months_get_an_attention_line(): void
    {
        $this->scenario();
        // Open January: December still has two claims waiting, and they are not hidden.
        $page = $this->ledger('&pm=2027-01');
        $this->assertSame(['amount' => 130.0, 'count' => 2, 'months' => ['2026-12' => ['count' => 2, 'amount' => 130.0]]], $page->viewData('claimLedger')['summary']['otherWaiting']);
        $page->assertSee('December 2026: 2 claims not approved yet, RM 130.00.')
            ->assertSee('Disember 2026: 2 tuntutan belum lulus, RM 130.00.')
            ->assertSee('data-attention-line="other-waiting"', false);
        $html = $page->getContent();
        preg_match('/data-attention-line="other-waiting".*?<a href="([^"]+)"/s', $html, $m);
        $opened = $this->as($this->hr)->get(html_entity_decode($m[1]))->viewData('claimLedger');
        $this->assertSame(['Claim 30', 'Client lunch Putrajaya'], $opened['list']->pluck('title')->sort()->values()->all());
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

    public function test_a_waiting_leaver_claim_keeps_its_wait_first_with_the_payroll_line_under_it(): void
    {
        $this->scenario();
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $leftWaiting = $this->claim($this->aina, 'submitted', 15.25, '2026-12-27 08:00:00', ['title' => 'Leaver waiting']);
        $this->aina->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();

        $page = $this->ledger('&pm=all&cst=unpaid');
        $meta = $page->viewData('claimLedger')['meta'][$leftWaiting->id];
        $this->assertSame('unpaid', $meta['step']);
        $now = ClaimLedger::nowLine($page->viewData('claimLedger')['list']->firstWhere('id', $leftWaiting->id), $meta);
        $this->assertSame('Waiting for Kussairi Manager to verify, 1 day', $now['text'][0]);
        // The row note says the same as the attention line: approval comes first.
        $this->assertSame(['Approve first, then redo the December pay', 'Luluskan dahulu, kemudian buat semula gaji Disember'], $now['note']);
        $page->assertSee('data-unpaid-reason', false);
        // None of her claims outside the pay is approved yet: redoing the pay now would take none.
        $page->assertSee('RM 45.25 not in pay yet. Approve first, then redo the December pay.')
            ->assertSee('RM 45.25 belum masuk gaji. Luluskan dahulu, kemudian buat semula gaji Disember.');
    }

    /**
     * Checker case S3: November finalised with no pay date keeps its claims on their way, so
     * the page's own month stays early. January still holds claims: it must stay in the
     * month list, and its Needs attention button must open January on its rows.
     */
    public function test_every_month_with_claims_stays_reachable_when_last_month_has_no_pay_date(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->claim($this->aina, 'approved', 60, '2026-11-10 09:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-11-11 09:00:00']);
        $this->at('2026-11-27 10:00:00');
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-11', 'payment_date' => '2026-11-30'])->assertSessionHasNoErrors();
        $nov = PayrollRun::where('period', '2026-11')->firstOrFail();
        $this->as($this->hr)->post("/app/payroll/runs/{$nov->id}/finalize")->assertSessionHasNoErrors();
        $nov->forceFill(['payment_date' => null])->save();

        $this->at('2026-12-28 10:00:00');
        $this->claim($this->staff, 'approved', 40, '2026-12-05 08:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-12-07 09:00:00']);
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        // After the 25th cut-off: January's, still waiting.
        $this->claim($this->staff, 'submitted', 20, '2026-12-26 08:00:00', ['title' => 'January taxi']);
        $this->claim($this->aina, 'submitted', 30, '2026-12-27 08:00:00', ['title' => 'January parking']);

        $page = $this->ledger();
        $ledger = $page->viewData('claimLedger');
        $this->assertSame('2026-11', $ledger['thisPeriod'], 'November is still on its way: no pay date');
        $this->assertSame('2026-12', $ledger['focusPeriod']);
        $this->assertContains('2027-01', $ledger['months']);
        $this->assertSame('2027-01', $ledger['flow']['next']);
        $page->assertSee('January 2027: 2 claims not approved yet, RM 50.00.');

        preg_match('/data-attention-line="other-waiting".*?<a href="([^"]+)"/s', $page->getContent(), $m);
        $opened = $this->as($this->hr)->get(html_entity_decode($m[1]))->assertOk()->viewData('claimLedger');
        $this->assertSame('2027-01', $opened['flow']['period']);
        $this->assertSame(['January parking', 'January taxi'], $opened['list']->pluck('title')->sort()->values()->all());
        // And the arrow back from January reaches December.
        $this->assertSame('2026-12', $opened['flow']['prev']);
    }

    /**
     * Checker case S5: December is finalised, and Ravi, who left on the 20th, is not in it. His
     * approved claim waits for his own final pay, which HR has not made: it must not say
     * the December pay takes it, and Needs attention says to make the final pay.
     */
    public function test_a_leavers_approved_claim_waiting_for_a_final_pay_not_made_says_so(): void
    {
        $this->at('2026-12-10 10:00:00');
        $ravi = $this->member('employee', 'Ravi Kumar', $this->manager->id);
        $theirs = $this->claim($ravi, 'approved', 287.50, '2026-12-10 08:00:00', ['title' => 'Laptop bag',
            'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-11 09:00:00']);
        $this->claim($this->staff, 'approved', 20, '2026-12-04 08:00:00', ['title' => 'Taxi', 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-05 09:00:00']);
        $ravi->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();
        $this->at('2026-12-21 10:00:00');
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $run = PayrollRun::where('kind', 'monthly')->firstOrFail();
        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame('approved', $theirs->fresh()->status, 'the December run does not hold it');

        $this->at('2026-12-28 10:00:00');
        $page = $this->ledger('&pm=2026-12');
        $ledger = $page->viewData('claimLedger');
        $this->assertTrue($ledger['payroll'][$theirs->id]['finalPay']);
        $meta = $ledger['meta'][$theirs->id];
        $this->assertSame(['ready', true], [$meta['step'], $meta['finalPay']]);
        // Still counted in December's step 2, and the card says one of them is not the December pay's.
        $this->assertSame(['amount' => 307.5, 'count' => 2], array_intersect_key($ledger['flow']['steps']['ready'], ['amount' => 1, 'count' => 1]));
        $this->assertSame(['count' => 1, 'names' => ['Ravi']], $ledger['flow']['steps']['ready']['finalPay']);
        $page->assertSee('Masuk gaji Disember, akan dibayar 31 Dis 2026. 1 tunggu gaji akhir.');

        $row = ClaimLedger::nowLine($ledger['list']->firstWhere('id', $theirs->id), $meta);
        $this->assertSame(["Waiting for Ravi's final pay. HR to make it.", 'Tunggu gaji akhir Ravi. HR perlu buat gaji akhir.'], $row['text']);
        $page->assertSee('Tunggu gaji akhir Ravi. HR perlu buat gaji akhir.')->assertSee('Buat gaji akhir Ravi');
        $this->assertSame(['Approved', "Waiting for Ravi's final pay"], [ClaimLedger::statusLine($theirs, $meta)['chip'][0], ClaimLedger::statusLine($theirs, $meta)['note'][0]]);

        // Needs attention names it, with a button to just that claim.
        $this->assertSame([['name' => 'Ravi Kumar', 'first' => 'Ravi', 'amount' => 287.5, 'count' => 1, 'month' => '2026-12']], $ledger['summary']['finalPay']);
        $page->assertSee('data-attention-line="final-pay"', false)
            ->assertSee('Ravi Kumar (sudah berhenti): RM 287.50 tunggu gaji akhir. Buat gaji akhir Ravi.');
        preg_match('/data-attention-line="final-pay".*?<a href="([^"]+)"/s', $page->getContent(), $m);
        $opened = $this->as($this->hr)->get(html_entity_decode($m[1]))->assertOk()->viewData('claimLedger');
        $this->assertSame([$theirs->id], $opened['list']->pluck('id')->all());

        // The opened row's timeline names the final pay, not the December pay. (The approver's
        // own Approvals panel keeps its shared wording.)
        $hrPanel = substr($page->getContent(), (int) strpos($page->getContent(), 'data-claims-hr'));
        $this->assertStringContainsString('Akan masuk gaji akhir Ravi', $hrPanel);
        $this->assertStringContainsString('Gaji akhir belum dibuat', $hrPanel);
        $this->assertStringContainsString('Diluluskan. Akan masuk gaji akhir Ravi, yang belum dibuat oleh HR.', $hrPanel);
        $this->assertStringNotContainsString('Akan masuk gaji Disember 2026', $hrPanel);

        $csv = $this->as($this->hr)->get('/app/claims/export?pm=2026-12&cst=ready')->streamedContent();
        $this->assertStringContainsString("Approved · Waiting for Ravi's final pay", $csv);

        // Once HR makes his final pay, it holds the claim and the line goes.
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $ravi->id, 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $after = $this->ledger('&pm=2026-12');
        $this->assertFalse($after->viewData('claimLedger')['meta'][$theirs->id]['finalPay']);
        $this->assertSame([], $after->viewData('claimLedger')['summary']['finalPay']);
        $after->assertDontSee('data-attention-line="final-pay"', false);
    }

    /** Step 2's card does not count a claim in a leaver's final pay draft as in the month's draft. */
    public function test_the_step_two_card_names_claims_a_final_pay_draft_holds_apart(): void
    {
        $this->at('2026-12-10 10:00:00');
        $leaver = $this->member('employee', 'Leaver Person', $this->manager->id);
        $this->claim($leaver, 'approved', 30, '2026-12-04 08:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-12-05 09:00:00']);
        $leaver->forceFill(['last_working_day' => '2026-12-12'])->save();
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id, 'payment_date' => '2026-12-12'])->assertSessionHasNoErrors();

        // Only the final pay draft so far: the card names it, not the December draft.
        $only = $this->ledger('&pm=2026-12');
        $this->assertSame(['count' => 1, 'names' => ['Leaver']], $only->viewData('claimLedger')['flow']['steps']['ready']['finalRun']);
        $only->assertSee('Dalam gaji akhir Leaver')->assertDontSee('Dalam draf gaji Disember');

        // With a December draft holding another claim, the card says both.
        $this->claim($this->staff, 'approved', 20, '2026-12-04 08:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-12-05 09:00:00']);
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->ledger('&pm=2026-12')->assertSee('Dalam draf gaji Disember. 1 dalam gaji akhir.')->assertSee('In the December pay draft. 1 in a final pay.');
    }

    /** Checker point 3: a query value sent as an array is ignored on every tab and the export, never a 500. */
    public function test_array_query_values_are_ignored_not_a_server_error(): void
    {
        $this->scenario();
        $keys = ['pm', 'claims_month', 'cst', 'ctype', 'cq', 'claims_page', 'tab', 'st', 'q', 'from', 'to', 'period', 'again', 'for'];
        foreach ([$this->hr, $this->director] as $who) {
            foreach ($keys as $key) {
                foreach (['all', 'mine', 'approvals'] as $tab) {
                    $this->as($who)->get("/app/claims?tab={$tab}&{$key}[]=x")->assertOk();
                }
                $this->as($who)->get("/app/claims/export?{$key}[]=x")->assertOk();
            }
        }
        // Ignored means the default: this month, no status, type or search.
        $filters = $this->ledger('&pm[]=2026-11&cst[]=waiting&ctype[]=travel&cq[]=Aina')->viewData('claimLedger')['filters'];
        $this->assertSame(['pm' => '2026-12', 'status' => '', 'type' => '', 'q' => ''], $filters);
    }

    public function test_no_attention_box_when_nothing_needs_it(): void
    {
        $this->at('2026-12-28 10:00:00');
        $this->claim($this->staff, 'submitted', 20, '2026-12-03 08:00:00');

        $this->ledger()->assertDontSee('data-attention', false)->assertDontSee('data-unpaid-alert', false);
    }

    public function test_an_empty_payroll_links_to_the_next_one_and_the_intro_and_help_speak_to_hr(): void
    {
        $this->at('2026-12-28 10:00:00');
        $this->claim($this->staff, 'submitted', 20, '2026-12-27 08:00:00', ['title' => 'Parking KLCC']);

        $this->ledger()
            ->assertSee('No claims for the December 2026 payroll')
            ->assertSee('data-next-payroll-link', false)
            ->assertSee('See the January 2027 payroll')
            ->assertSee('pm=2027-01', false)
            ->assertSee('claims: who they wait for, what goes into the payroll and what is paid.', false)
            // "What is this screen for?" explains this tab in three short steps.
            ->assertSee('Pick the payroll month at the top. It opens on the month to act on next.')
            ->assertSee('Baca tiga langkah: belum lulus, sudah lulus, dibayar dalam gaji. Klik langkah untuk melihat tuntutannya.')
            ->assertSee('uj-guide-alt', false);
    }

    public function test_a_claim_marked_paid_without_a_payroll_names_no_month_and_counts_in_no_month(): void
    {
        $this->at('2026-12-28 10:00:00');
        // Older data: paid, but no payslip holds it and no paid date.
        $this->claim($this->staff, 'paid', 88, '2026-12-27 09:00:00', ['title' => 'Sales calls', 'approved_by_id' => $this->director->id]);

        $page = $this->ledger();
        $ledger = $page->viewData('claimLedger');
        $this->assertNull($ledger['meta'][$ledger['list']->first()?->id ?? 0]['month'] ?? null);
        $this->assertSame(0.0, $ledger['flow']['total']['amount']);
        $this->assertSame(0.0, $this->ledger('&pm=2027-01')->viewData('claimLedger')['flow']['total']['amount']);

        $all = $this->ledger('&pm=all');
        $this->assertSame(['Sales calls'], $all->viewData('claimLedger')['list']->pluck('title')->all());
        // No pay date is stored, so step 3 says no date at all.
        $all->assertDontSee('Paid to staff on')->assertDontSee('Last payment on');
        $csv = $this->as($this->hr)->get('/app/claims/export?pm=all')->streamedContent();
        $this->assertStringContainsString('"Sales calls",No,88.00,"Dato Shahril",,"Paid in payroll",Paid,', $csv);
    }

    public function test_empty_company_shows_an_empty_payroll_not_an_error(): void
    {
        $this->at('2026-12-28 10:00:00');

        $this->ledger()
            ->assertSee('No claims for the December 2026 payroll')
            ->assertSee('RM 0.00')
            ->assertSee('Payroll not made yet.')
            ->assertSee('Nothing waiting')->assertSee('Nothing approved yet')->assertSee('Waiting for December pay')
            ->assertDontSee('Showing ');
    }

    public function test_one_claim_and_the_malay_labels(): void
    {
        $this->at('2026-12-28 10:00:00');
        $this->claim($this->staff, 'approved', 12.5, '2026-12-02 08:00:00', ['approved_by_id' => $this->director->id, 'approved_at' => '2026-12-03 08:00:00']);

        $this->ledger()
            ->assertSee('Showing 1–1 of 1')
            ->assertSee('1 claim')
            ->assertSee('Gaji Disember 2026')
            ->assertSee('Diluluskan oleh')
            ->assertSee('2 Dis 2026');
    }
}
