<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AC3: a claim's status shows who verified, approved or declined it and when, the payroll
 * month it goes into and, once paid, which payroll paid it and the pay date — only to the
 * people who could already see that claim.
 */
class ClaimStatusTimelineTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private int $seq = 0;

    private Employee $manager;

    private Employee $director;

    private Employee $hr;

    private Employee $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        $this->director = $this->member('director', 'Dato Shahril');
        $this->manager = $this->member('manager', 'Kussairi Manager', $this->director->id);
        $this->hr = $this->member('hr', 'Hidayah HR', $this->director->id);
        $this->staff = $this->member('employee', 'Shazwan Staff', $this->manager->id);
    }

    private function member(string $role, string $name, ?int $reportsToId = null, ?Tenant $tenant = null): Employee
    {
        $tenant ??= $this->tenant;
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => $role]);

        $employee = Employee::create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'name' => $name, 'status' => 'active', 'workload' => 'green',
            'reports_to_id' => $reportsToId, 'nric' => '900101-14-5501', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01', 'salary' => 4000]);
        // Payroll-ready, so HR can run December for the paid-state test.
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

    /** A claim submitted on 3 Dec, verified on the 10th and approved on the 11th through the real routes. */
    private function approvedClaim(): Claim
    {
        $claim = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'expense',
            'title' => 'Client lunch Putrajaya', 'amount' => 88.40, 'status' => 'submitted', 'date' => '2026-12-03', 'created_at' => '2026-12-03 08:05:00']);
        $this->at('2026-12-10 09:15:00');
        $this->as($this->manager)->post("/app/claims/{$claim->id}/verify")->assertRedirect();
        $this->at('2026-12-11 14:30:00');
        $this->as($this->director)->post("/app/claims/{$claim->id}/approve")->assertRedirect();

        return $claim->fresh();
    }

    public function test_the_claimant_sees_who_verified_and_approved_it_when_and_the_payroll_month(): void
    {
        $claim = $this->approvedClaim();
        $this->at('2026-12-12 10:00:00');

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('data-claim-timeline="'.$claim->id.'"', false)
            ->assertSee('Kussairi Manager')->assertSee('10 Dec 2026, 9:15am')
            ->assertSee('Dato Shahril')->assertSee('11 Dec 2026, 2:30pm')
            ->assertSee('Goes into the December 2026 payroll');
    }

    public function test_a_pending_claim_already_names_its_payroll_month(): void
    {
        $this->at('2026-12-27 09:00:00');
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'expense',
            'title' => 'Parking KLCC', 'amount' => 12, 'status' => 'submitted', 'date' => '2026-12-27']);

        // Submitted after the 25th: January's payroll.
        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('Waiting for your manager to verify. Goes into the January 2027 payroll once approved.');
    }

    public function test_in_payroll_then_paid_with_the_runs_pay_date_only_once_finalized(): void
    {
        $claim = $this->approvedClaim();
        $this->at('2026-12-26 10:00:00');
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $run = PayrollRun::where('period', '2026-12')->firstOrFail();

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('In the December 2026 payroll. Paid when HR confirms that payroll.')
            ->assertSee('Pay date 31 Dec 2026')
            ->assertSee('Tarikh bayaran 31 Dis 2026')
            ->assertSee('cannot be cancelled now that it is in a payroll')
            ->assertDontSee('Paid in the December 2026 payroll');

        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame('paid', $claim->fresh()->status);

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('Paid in the December 2026 payroll on 31 Dec 2026.');
    }

    public function test_a_claim_approved_after_its_month_was_run_says_which_month_it_moved_to(): void
    {
        $claim = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'expense',
            'title' => 'Late taxi', 'amount' => 40, 'status' => 'verified', 'date' => '2026-12-10', 'created_at' => '2026-12-10 09:00:00']);
        $this->at('2026-12-20 10:00:00');
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->as($this->director)->post("/app/claims/{$claim->id}/approve")->assertRedirect();

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('Moved to the January 2027 payroll')
            ->assertSee('Approved. Goes into the January 2027 payroll. Moved from the December 2026 payroll, which HR ran before this claim was approved.');
    }

    public function test_a_claim_moved_by_a_new_cut_off_day_just_names_its_month(): void
    {
        // Submitted 27 Nov and approved the same day; HR ran November on the 30th without it.
        $claim = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'expense',
            'title' => 'Grab airport', 'amount' => 55, 'status' => 'approved', 'date' => '2026-11-27', 'created_at' => '2026-11-27 09:00:00']);
        $claim->forceFill(['approved_at' => '2026-11-27 10:00:00'])->save();
        $this->at('2026-11-30 10:00:00');
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-11', 'payment_date' => '2026-11-30'])->assertSessionHasNoErrors();

        // Then HR moves the cut-off to the 28th: under it, the claim would have been November's.
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.cutoff_day', 28);
        $this->at('2026-12-02 10:00:00');

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('Approved. Goes into the December 2026 payroll.')
            ->assertDontSee('Moved from the November 2026 payroll')
            ->assertDontSee('had already been run');
    }

    public function test_times_are_malaysian_even_when_the_server_runs_in_utc(): void
    {
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        try {
            $claim = $this->approvedClaim();
            $this->assertSame('2026-12-10 01:15:00', $claim->verified_at->format('Y-m-d H:i:s'), 'stored in UTC');
            $this->at('2026-12-12 10:00:00');

            $this->as($this->staff)->get('/app/claims')->assertOk()
                ->assertSee('10 Dec 2026, 9:15am')
                ->assertSee('11 Dec 2026, 2:30pm')
                ->assertDontSee('10 Dec 2026, 1:15am');
        } finally {
            date_default_timezone_set('Asia/Kuala_Lumpur');
        }
    }

    public function test_a_declined_claim_names_who_declined_it_and_when(): void
    {
        $claim = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'expense',
            'title' => 'Hotel upgrade', 'amount' => 300, 'status' => 'submitted', 'date' => '2026-12-03']);
        $this->at('2026-12-09 16:45:00');
        $this->as($this->manager)->post("/app/claims/{$claim->id}/reject")->assertRedirect();

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('Declined')->assertSee('Kussairi Manager')->assertSee('9 Dec 2026, 4:45pm')
            ->assertSee('Declined by Kussairi Manager. No reason given.')
            ->assertSee('Ditolak oleh Kussairi Manager. Tiada sebab diberikan.')
            ->assertSee('?again='.$claim->id, false);
    }

    public function test_claim_again_fills_the_form_from_your_own_declined_claim_only(): void
    {
        $mine = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'travel',
            'title' => 'Hotel upgrade Penang', 'amount' => 350, 'status' => 'rejected', 'date' => '2026-12-05', 'reason' => 'Late check-in']);
        $colleague = $this->member('employee', 'Other Staff', $this->manager->id);
        $theirs = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $colleague->id, 'type' => 'expense',
            'title' => 'Secret dinner', 'amount' => 99, 'status' => 'rejected', 'date' => '2026-12-05']);

        $this->as($this->staff)->get('/app/claims?again='.$mine->id)->assertOk()
            ->assertSee("title: 'Hotel upgrade Penang'", false)
            ->assertSee('value="Late check-in"', false);
        $this->as($this->staff)->get('/app/claims?again='.$theirs->id)->assertOk()
            ->assertDontSee('Secret dinner');
    }

    public function test_an_approved_claim_without_a_run_says_its_pay_date_is_not_set_yet(): void
    {
        $this->approvedClaim();

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('Pay date not set yet')
            ->assertSee('Akan masuk gaji Disember 2026.');
    }

    public function test_the_claimant_reads_a_plain_cancelled_line_in_both_languages(): void
    {
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'expense',
            'title' => 'Dropped', 'amount' => 10, 'status' => 'cancelled', 'date' => '2026-12-05']);

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('You cancelled this claim.')
            ->assertSee('Anda telah membatalkan tuntutan ini.')
            ->assertSee('Disahkan oleh pengurus', false)
            ->assertDontSee('penyelia');
    }

    public function test_the_verifier_and_final_approver_see_the_same_trail(): void
    {
        $claim = $this->approvedClaim();

        foreach ([$this->manager, $this->director] as $viewer) {
            $this->as($viewer)->get('/app/claims?tab=approvals')->assertOk()
                ->assertSee('data-claim-timeline="'.$claim->id.'"', false)
                ->assertSee('11 Dec 2026, 2:30pm')
                ->assertSee('Goes into the December 2026 payroll');
        }
    }

    public function test_a_colleague_and_another_company_never_see_the_claims_trail(): void
    {
        $claim = $this->approvedClaim();
        $colleague = $this->member('employee', 'Other Staff', $this->director->id);
        $otherTenant = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $outsider = $this->member('hr', 'Outside HR', null, $otherTenant);

        $this->as($colleague)->get('/app/claims')->assertOk()
            ->assertDontSee('data-claim-timeline="'.$claim->id.'"', false)
            ->assertDontSee('Client lunch Putrajaya');
        $this->as($outsider, $otherTenant)->get('/app/claims')->assertOk()
            ->assertDontSee('data-claim-timeline="'.$claim->id.'"', false)
            ->assertDontSee('Client lunch Putrajaya');
    }

    // ── The page: cut-off banner and the in-payroll state ────────

    public function test_the_claim_form_says_which_payroll_a_new_claim_enters_around_the_cut_off(): void
    {
        $this->at('2026-12-25 23:59:00');
        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('data-claim-cutoff', false)
            ->assertSee('Submit by 25 Dec 2026, 11:59pm, and this claim goes into the <b>December 2026 payroll</b> once it is approved.', false)
            ->assertSee('Hantar sebelum 25 Dis 2026, 11:59 malam');

        $this->at('2026-12-26 00:00:00');
        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('Today is after 25 Dec, so this claim goes into the <b>January 2027 payroll</b> once it is approved. Next cut-off: 25 Jan 2027.', false);
    }

    public function test_the_claim_form_says_when_hr_already_ran_this_months_payroll(): void
    {
        $this->at('2026-12-20 10:00:00');
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('HR has already run the December 2026 payroll')
            ->assertSee('goes into the <b>January 2027 payroll</b>', false);
    }

    public function test_a_claim_in_a_draft_run_reads_in_payroll_and_offers_no_cancel(): void
    {
        $claim = $this->approvedClaim();
        $this->as($this->staff)->get('/app/claims')->assertOk()->assertSee(route('claims.cancel', $claim), false);

        $this->at('2026-12-26 10:00:00');
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee('In payroll')
            ->assertDontSee(route('claims.cancel', $claim), false);
    }

    public function test_a_claim_sent_without_a_receipt_gets_one_plain_message(): void
    {
        $this->as($this->staff)->post(route('claims.store'), ['type' => 'expense', 'title' => 'Courier', 'amount' => 45, 'date' => '2026-12-20'])
            ->assertSessionHasErrors(['receipt' => 'Every claim needs a receipt or supporting document. Attach it in step 3, then submit again.']);
    }

    public function test_the_receipt_message_follows_the_malay_screen(): void
    {
        // An encrypted cookie, as SetLocale reads it today.
        $this->as($this->staff)->withUnencryptedCookie('amanahku-lang', 'ms')
            ->post(route('claims.store'), ['type' => 'expense', 'title' => 'Courier', 'amount' => 45, 'date' => '2026-12-20'])
            ->assertSessionHasErrors(['receipt' => 'Setiap tuntutan perlu ada resit atau dokumen sokongan. Lampirkan di langkah 3, kemudian hantar semula.']);
    }

    public function test_the_receipt_box_stays_neutral_on_claim_again_and_turns_red_once_refused(): void
    {
        $mine = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'travel',
            'title' => 'Hotel upgrade Penang', 'amount' => 350, 'status' => 'rejected', 'date' => '2026-12-05']);

        $this->as($this->staff)->get('/app/claims?again='.$mine->id)->assertOk()
            ->assertSee('receiptRefused: false', false)
            ->assertSee('Lampirkan resit atau dokumen sokongan untuk tuntutan ini.');

        $this->as($this->staff)->from('/app/claims')->followingRedirects()
            ->post(route('claims.store'), ['type' => 'expense', 'title' => 'Courier', 'amount' => 45, 'date' => '2026-12-20'])->assertOk()
            ->assertSee('receiptRefused: true', false)
            ->assertSee('Resit diperlukan — tuntutan ini tidak boleh dihantar tanpanya.');
    }

    public function test_categories_and_stage_chips_read_in_malay_on_a_malay_screen(): void
    {
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'expense',
            'title' => 'Printer toner', 'amount' => 60, 'status' => 'submitted', 'date' => '2026-12-05']);
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'medical',
            'title' => 'Clinic', 'amount' => 40, 'status' => 'verified', 'date' => '2026-12-06']);

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee("'Expense' : 'Perbelanjaan'", false)
            ->assertSee("'Medical' : 'Perubatan'", false)
            ->assertSee('Dengan pengurus anda')
            ->assertSee('Dengan pihak pengurusan')
            ->assertSee('Klinik atau farmasi, dikira daripada had tahunan.')
            ->assertDontSee('ditolak daripada had tahunan');

        // The manager's queue names the category in both languages too; the stored value is unchanged.
        $this->as($this->manager)->get('/app/claims?tab=approvals')->assertOk()
            ->assertSee("'Expense' : 'Perbelanjaan'", false);
        $this->assertDatabaseHas('claims', ['title' => 'Printer toner', 'type' => 'expense']);
    }

    public function test_claim_dates_and_step_times_carry_malay_month_names_on_a_malay_screen(): void
    {
        $claim = $this->approvedClaim();
        $this->at('2026-12-12 10:00:00');

        $this->as($this->staff)->get('/app/claims')->assertOk()
            ->assertSee("'10 Dec 2026, 9:15am' : '10 Dis 2026, 9:15 pagi'", false)
            ->assertSee("'11 Dec 2026, 2:30pm' : '11 Dis 2026, 2:30 petang'", false)
            ->assertSee("'3 Dec 2026' : '3 Dis 2026'", false);
    }
}
