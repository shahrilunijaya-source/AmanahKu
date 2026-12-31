<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\Employee;
use App\Models\OffboardingCase;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureManager;
use App\Support\ClaimPayroll;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Claims close on the 25th (claims.cutoff_day), Malaysian time: up to 23:59:59 goes into
 * that month's payroll, from 00:00 on the 26th into next month's. Every claim enters
 * exactly one payroll and nothing is lost when it is approved late.
 */
class ClaimPayrollCutoffTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private User $staffUser;

    private Employee $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        app(CurrentTenant::class)->set($this->tenant);

        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->staffUser = User::create(['name' => 'Worker', 'email' => 'worker@example.com', 'password' => Hash::make('password')]);
        $this->staffUser->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $this->staff = $this->employee('Worker', $this->staffUser->id);
    }

    private function employee(string $name, ?int $userId = null, array $attributes = []): Employee
    {
        $employee = Employee::create(array_merge(['tenant_id' => $this->tenant->id, 'user_id' => $userId, 'name' => $name, 'status' => 'active',
            'workload' => 'green', 'nric' => '900101-14-5501', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01', 'salary' => 4000], $attributes));
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $employee->id, 'basic_salary' => 4000,
            'epf_no' => '1', 'socso_no' => '1', 'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'tax_no' => 'SG'.$employee->id]);

        return $employee;
    }

    private function claim(string $submittedAt, string $status = 'approved', float $amount = 100, ?Employee $employee = null): Claim
    {
        return Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => ($employee ?? $this->staff)->id, 'type' => 'expense',
            'title' => 'Taxi '.$submittedAt, 'amount' => $amount, 'status' => $status, 'date' => substr($submittedAt, 0, 10), 'created_at' => $submittedAt]);
    }

    private function actingHr(): self
    {
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    private function createRun(string $period, array $extra = []): PayrollRun
    {
        $payDate = Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->toDateString();
        $this->actingHr()->post('/app/payroll/runs', ['period' => $period, 'payment_date' => $payDate] + $extra)->assertSessionHasNoErrors();

        return PayrollRun::where('period', $period)->latest('id')->firstOrFail();
    }

    private function finalize(PayrollRun $run): void
    {
        $this->actingHr()->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
    }

    /** @return list<int> */
    private function claimIdsIn(PayrollRun $run): array
    {
        return $run->payslips()->get()->flatMap(fn (Payslip $p) => $p->claim_ids ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    // ── AC1: the cut-off itself ──────────────────────────────────

    public function test_the_25th_at_2359_belongs_to_this_month_and_the_26th_at_midnight_to_next_month(): void
    {
        $at = fn (string $local) => Carbon::parse($local, 'Asia/Kuala_Lumpur');

        $this->assertSame('2026-11', ClaimPayroll::periodFor($at('2026-11-25 23:59:59')));
        $this->assertSame('2026-12', ClaimPayroll::periodFor($at('2026-11-26 00:00:00')));
        $this->assertSame('2026-11', ClaimPayroll::periodFor($at('2026-11-01 00:00:00')));
        $this->assertSame('2026-12', ClaimPayroll::periodFor($at('2026-12-25 23:59:59')));
        // December rolls into January of the next year.
        $this->assertSame('2027-01', ClaimPayroll::periodFor($at('2026-12-26 00:00:00')));
        $this->assertSame('2027-01', ClaimPayroll::periodFor($at('2026-12-31 23:59:59')));
    }

    public function test_the_cut_off_is_malaysian_time_even_for_a_utc_timestamp(): void
    {
        // 16:30 UTC on the 25th is 00:30 on the 26th in Kuala Lumpur: already next month.
        $this->assertSame('2027-01', ClaimPayroll::periodFor(Carbon::parse('2026-12-25 16:30:00', 'UTC')));
        // 15:59:59 UTC is 23:59:59 in Kuala Lumpur: still December.
        $this->assertSame('2026-12', ClaimPayroll::periodFor(Carbon::parse('2026-12-25 15:59:59', 'UTC')));
        $this->assertSame('2026-12-25 23:59:59', ClaimPayroll::deadlineFor('2026-12')->setTimezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s'));
    }

    public function test_the_cut_off_day_is_a_tenant_setting_defaulting_to_the_25th(): void
    {
        $this->assertSame(25, ClaimPayroll::cutoffDay());

        app(FeatureManager::class)->setTenant($this->tenant, 'claims.cutoff_day', 20);

        $this->assertSame(20, ClaimPayroll::cutoffDay());
        $this->assertSame('2027-01', ClaimPayroll::periodFor(Carbon::parse('2026-12-21 08:00:00', 'Asia/Kuala_Lumpur')));
    }

    public function test_a_run_takes_claims_up_to_the_25th_and_leaves_the_26th_for_next_month(): void
    {
        $onTime = $this->claim('2026-12-25 23:59:59');
        $late = $this->claim('2026-12-26 00:00:00');

        $december = $this->createRun('2026-12');
        $this->assertSame([$onTime->id], $this->claimIdsIn($december));

        $this->finalize($december);
        $this->assertSame('paid', $onTime->fresh()->status);
        $this->assertSame('approved', $late->fresh()->status);

        $january = $this->createRun('2027-01');
        $this->assertSame([$late->id], $this->claimIdsIn($january));
    }

    // ── Late approval and runs created before the 25th ───────────

    public function test_a_claim_approved_after_its_month_was_run_rolls_into_the_next_run(): void
    {
        // The expected month is never one already behind today: keep today at the approval.
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));
        $claim = $this->claim('2026-12-10 09:00:00', 'verified');
        $december = $this->createRun('2026-12');
        $this->assertSame([], $this->claimIdsIn($december));

        $claim->forceFill(['status' => 'approved', 'approved_at' => '2026-12-28 10:00:00'])->save();

        // The status page now points it at January, and January takes it.
        $this->assertSame('2027-01', ClaimPayroll::forClaims(collect([$claim->fresh()]))[$claim->id]['period']);
        $this->assertSame([$claim->id], $this->claimIdsIn($this->createRun('2027-01')));
    }

    public function test_a_claim_submitted_after_an_early_run_moves_to_next_month_and_a_new_claim_is_told_so(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'Asia/Kuala_Lumpur'));
        $this->assertSame('2026-12', ClaimPayroll::periodForNewClaim());

        $this->createRun('2026-12');   // HR ran December before the 25th

        $this->assertSame('2027-01', ClaimPayroll::periodForNewClaim());
        $claim = $this->claim('2026-12-20 11:00:00');
        $this->assertSame('2027-01', ClaimPayroll::forClaims(collect([$claim]))[$claim->id]['period']);
    }

    public function test_an_older_claim_still_waiting_is_swept_into_the_next_run(): void
    {
        $old = $this->claim('2026-09-14 09:00:00');

        $this->assertSame([$old->id], $this->claimIdsIn($this->createRun('2026-12')));
    }

    public function test_a_run_for_an_earlier_month_does_not_take_a_later_claim(): void
    {
        $this->claim('2026-12-02 09:00:00');

        $this->assertSame([], $this->claimIdsIn($this->createRun('2026-11')));
    }

    public function test_a_final_pay_run_takes_a_leavers_claims_past_the_cut_off(): void
    {
        $leaver = $this->employee('Aida', null, ['last_working_day' => '2026-12-20']);
        $claim = $this->claim('2026-12-27 09:00:00', 'approved', 80, $leaver);

        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])->assertSessionHasNoErrors();
        $final = PayrollRun::where('kind', 'final')->firstOrFail();

        $this->assertSame([$claim->id], $this->claimIdsIn($final));
    }

    // ── AC2: exactly one payroll, never paid twice ───────────────

    public function test_a_claim_enters_exactly_one_payroll_across_unlock_refinalize_and_the_next_run(): void
    {
        $claim = $this->claim('2026-12-05 09:00:00', 'approved', 150);
        $december = $this->createRun('2026-12');
        $this->finalize($december);
        $paidAt = $claim->fresh()->paid_at;

        $this->actingHr()->post("/app/payroll/runs/{$december->id}/unlock", ['reason' => 'Fix a typo'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $claim->fresh()->status);
        $this->finalize($december);
        $this->assertSame('paid', $claim->fresh()->status);
        $this->assertNotNull($paidAt);

        $january = $this->createRun('2027-01');
        $this->assertSame([], $this->claimIdsIn($january));

        $holding = Payslip::get()->filter(fn (Payslip $p) => in_array($claim->id, $p->claim_ids ?? [], true));
        $this->assertCount(1, $holding);
        $this->assertEqualsWithDelta(150.0, (float) Payslip::sum('claims_reimbursement'), 0.001);
    }

    public function test_deleting_and_recreating_a_draft_run_takes_the_claim_again_only_once(): void
    {
        $claim = $this->claim('2026-12-05 09:00:00');
        $december = $this->createRun('2026-12');
        $this->actingHr()->post("/app/payroll/runs/{$december->id}/delete")->assertSessionHasNoErrors();

        $again = $this->createRun('2026-12');

        $this->assertSame([$claim->id], $this->claimIdsIn($again));
        $this->assertSame(1, Payslip::count());
    }

    public function test_a_claim_in_a_draft_run_cannot_be_cancelled_by_the_claimant(): void
    {
        $claim = $this->claim('2026-12-05 09:00:00');
        $december = $this->createRun('2026-12');

        $this->actingAs($this->staffUser)->withSession(['current_tenant' => $this->tenant->id])
            ->post(route('claims.cancel', $claim))
            ->assertStatus(422)
            ->assertSee('This claim is already in the December 2026 payroll, so it can no longer be cancelled.');
        $this->assertSame('approved', $claim->fresh()->status);

        // Once HR takes the draft away, the claim is the claimant's to cancel again.
        $this->actingHr()->post("/app/payroll/runs/{$december->id}/delete")->assertSessionHasNoErrors();
        $this->actingAs($this->staffUser)->withSession(['current_tenant' => $this->tenant->id])
            ->post(route('claims.cancel', $claim))->assertRedirect();
        $this->assertSame('cancelled', $claim->fresh()->status);
    }

    public function test_a_claim_in_a_finalized_run_cannot_be_cancelled_and_says_why(): void
    {
        $claim = $this->claim('2026-12-05 09:00:00');
        $this->finalize($this->createRun('2026-12'));

        $this->actingAs($this->staffUser)->withSession(['current_tenant' => $this->tenant->id])
            ->post(route('claims.cancel', $claim))
            ->assertStatus(422)
            ->assertSee('This claim is already in the December 2026 payroll, so it can no longer be cancelled.');
        $this->assertSame('paid', $claim->fresh()->status);
    }

    public function test_rejected_and_cancelled_claims_get_no_payroll_month(): void
    {
        $rejected = $this->claim('2026-12-05 09:00:00', 'rejected');
        $cancelled = $this->claim('2026-12-06 09:00:00', 'cancelled');
        $pending = $this->claim('2026-12-07 09:00:00', 'submitted');

        $map = ClaimPayroll::forClaims(collect([$rejected, $cancelled, $pending]));

        $this->assertArrayNotHasKey($rejected->id, $map);
        $this->assertArrayNotHasKey($cancelled->id, $map);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Asia/Kuala_Lumpur'));
        $map = ClaimPayroll::forClaims(collect([$rejected, $cancelled, $pending]));
        $this->assertSame(['period' => '2026-12', 'due' => '2026-12', 'late' => false, 'state' => 'waiting', 'run' => null, 'leaverDay' => null, 'finalPay' => false], $map[$pending->id]);
    }

    // ── Never a month already behind us ──────────────────────────

    public function test_an_old_waiting_claim_never_names_a_past_month_and_the_named_run_takes_it(): void
    {
        // Approved claim from 14 Sep, no September run, today 28 Dec: December pays it.
        $old = $this->claim('2026-09-14 09:00:00');
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));

        $entry = ClaimPayroll::forClaims(collect([$old]))[$old->id];
        $this->assertSame('2026-12', $entry['period']);
        $this->assertFalse($entry['late'], 'September was never run, so nothing says it was.');
        $this->assertSame([$old->id], $this->claimIdsIn($this->createRun('2026-12')));
    }

    public function test_last_month_without_a_run_is_named_only_until_this_months_cut_off(): void
    {
        // Runs up to August, September skipped.
        PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-08', 'kind' => 'monthly', 'label' => 'August 2026', 'status' => 'finalized']);
        $dueAugust = $this->claim('2026-08-10 09:00:00');
        $dueSeptember = $this->claim('2026-09-14 09:00:00');
        $period = fn (Claim $c) => ClaimPayroll::forClaims(collect([$c]))[$c->id]['period'];

        // Up to 25 Oct HR may still run September late, so September is still the month.
        $this->travelTo(Carbon::parse('2026-10-25 23:59:00', 'Asia/Kuala_Lumpur'));
        $this->assertSame('2026-09', $period($dueAugust));
        $this->assertSame('2026-09', $period($dueSeptember));

        // From the 26th, September is skipped for good: both read October.
        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'Asia/Kuala_Lumpur'));
        $this->assertSame('2026-10', $period($dueAugust));
        $this->assertSame('2026-10', $period($dueSeptember));

        // Once October has been run, November.
        PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-10', 'kind' => 'monthly', 'label' => 'October 2026', 'status' => 'draft']);
        $this->assertSame('2026-11', $period($dueSeptember));
    }

    public function test_an_old_waiting_claim_after_a_long_gap_reads_this_month_or_the_next_one_run(): void
    {
        // Only run is May; a claim from 14 Sep on 28 Dec reads December.
        PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-05', 'kind' => 'monthly', 'label' => 'May 2026', 'status' => 'finalized']);
        $old = $this->claim('2026-09-14 09:00:00');
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));
        $this->assertSame('2026-12', ClaimPayroll::forClaims(collect([$old]))[$old->id]['period']);

        // HR has already run December: January it is, the same month a new claim is told.
        PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-12', 'kind' => 'monthly', 'label' => 'December 2026', 'status' => 'draft']);
        $this->assertSame('2027-01', ClaimPayroll::forClaims(collect([$old]))[$old->id]['period']);
        $this->assertSame(ClaimPayroll::periodForNewClaim(), ClaimPayroll::forClaims(collect([$old]))[$old->id]['period']);
    }

    // ── Why a claim moved ────────────────────────────────────────

    public function test_a_claim_moved_by_a_new_cut_off_day_is_not_said_to_have_missed_a_run(): void
    {
        // 27 Nov under the 25th belongs to December; approved before HR ran November.
        $claim = $this->claim('2026-11-27 09:00:00');
        $claim->forceFill(['approved_at' => '2026-11-27 10:00:00'])->save();
        $this->travelTo(Carbon::parse('2026-11-30 10:00:00', 'Asia/Kuala_Lumpur'));
        $this->assertSame([], $this->claimIdsIn($this->createRun('2026-11')));

        // HR moves the cut-off to the 28th: under it the claim would be November's.
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.cutoff_day', 28);
        $this->travelTo(Carbon::parse('2026-12-02 10:00:00', 'Asia/Kuala_Lumpur'));

        $entry = ClaimPayroll::forClaims(collect([$claim->fresh()]))[$claim->id];
        $this->assertSame('2026-12', $entry['period']);
        $this->assertFalse($entry['late']);
    }

    public function test_a_claim_approved_after_its_months_run_is_marked_late(): void
    {
        $claim = $this->claim('2026-12-10 09:00:00', 'verified');
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'Asia/Kuala_Lumpur'));
        $this->createRun('2026-12');
        $claim->forceFill(['status' => 'approved', 'approved_at' => now()->addHour()])->save();

        $entry = ClaimPayroll::forClaims(collect([$claim->fresh()]))[$claim->id];
        $this->assertSame(['2027-01', '2026-12', true], [$entry['period'], $entry['due'], $entry['late']]);
    }

    // ── Leavers paid through the monthly run ─────────────────────

    public function test_a_leavers_monthly_run_takes_claims_submitted_after_the_cut_off_and_the_status_says_so(): void
    {
        $leaver = $this->employee('Aida', null, ['last_working_day' => '2026-12-20']);
        $late = $this->claim('2026-12-26 09:00:00', 'approved', 80, $leaver);
        $staysLate = $this->claim('2026-12-26 09:00:00');   // someone staying: January, as before
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));

        $map = ClaimPayroll::forClaims(collect([$late, $staysLate]));
        $this->assertSame('2026-12', $map[$late->id]['period']);
        $this->assertSame('2027-01', $map[$staysLate->id]['period']);

        $december = $this->createRun('2026-12');
        $this->finalize($december);

        $this->assertSame([$late->id], $this->claimIdsIn($december));
        $this->assertSame('paid', $late->fresh()->status);
        $this->assertSame('approved', $staysLate->fresh()->status);
    }

    public function test_a_leaver_known_only_from_an_offboarding_case_is_treated_the_same(): void
    {
        $leaver = $this->employee('Aida');
        OffboardingCase::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $leaver->id, 'reason' => 'resignation',
            'last_day' => '2026-12-20', 'status' => 'in_progress']);
        $late = $this->claim('2026-12-26 09:00:00', 'approved', 80, $leaver);
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));

        $this->assertSame('2026-12', ClaimPayroll::forClaims(collect([$late]))[$late->id]['period']);
        $this->assertSame([$late->id], $this->claimIdsIn($this->createRun('2026-12')));
    }

    public function test_an_offboarding_case_in_an_earlier_month_gives_the_run_and_the_status_the_same_month(): void
    {
        // Last day 15 Nov on the case, still active and in the December run.
        $leaver = $this->employee('Aida');
        OffboardingCase::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $leaver->id, 'reason' => 'resignation',
            'last_day' => '2026-11-15', 'status' => 'in_progress']);
        $late = $this->claim('2026-12-26 09:00:00', 'approved', 80, $leaver);
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));

        // Before the run the status already names December, the run that will take it.
        $before = ClaimPayroll::forClaims(collect([$late]))[$late->id];
        $this->assertSame([ClaimPayroll::STATE_WAITING, '2026-12'], [$before['state'], $before['period']]);
        $december = $this->createRun('2026-12');

        $this->assertContains($leaver->id, $december->payslips()->pluck('employee_id')->all());
        $this->assertContains($late->id, $this->claimIdsIn($december));
        $entry = ClaimPayroll::forClaims(collect([$late->fresh()]))[$late->id];
        $this->assertSame([ClaimPayroll::STATE_IN_PAYROLL, '2026-12'], [$entry['state'], $entry['period']]);
    }

    public function test_leaving_date_set_after_december_was_finalised_unlock_delete_and_create_again_pays_the_claim(): void
    {
        $leaver = $this->employee('Aida');
        $late = $this->claim('2026-12-26 09:00:00', 'approved', 80, $leaver);
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));
        $december = $this->createRun('2026-12');
        $this->finalize($december);
        $this->assertNotContains($late->id, $this->claimIdsIn($december));

        // HR records the leaving date afterwards; Aida is still active until the nightly sweep.
        $leaver->forceFill(['last_working_day' => '2026-12-20'])->save();

        $this->actingHr()->post("/app/payroll/runs/{$december->id}/unlock", ['reason' => 'Leaver claim'])->assertSessionHasNoErrors();
        $this->actingHr()->post("/app/payroll/runs/{$december->id}/delete")->assertSessionHasNoErrors();
        $again = $this->createRun('2026-12');

        $this->assertContains($late->id, $this->claimIdsIn($again));
    }

    public function test_once_the_leaver_is_resigned_the_steps_end_in_a_final_run_that_pays_the_claim(): void
    {
        $leaver = $this->employee('Aida');
        $late = $this->claim('2026-12-26 09:00:00', 'approved', 80, $leaver);
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));
        $december = $this->createRun('2026-12');
        $this->finalize($december);
        $leaver->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();

        // A final run is refused while December holds a payslip for Aida.
        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])
            ->assertSessionHasErrors('employee_id');

        $this->actingHr()->post("/app/payroll/runs/{$december->id}/unlock", ['reason' => 'Leaver claim'])->assertSessionHasNoErrors();
        $this->actingHr()->post("/app/payroll/runs/{$december->id}/delete")->assertSessionHasNoErrors();
        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])->assertSessionHasNoErrors();
        $final = PayrollRun::where('kind', 'final')->firstOrFail();
        $monthly = $this->createRun('2026-12');

        $this->assertSame([$late->id], $this->claimIdsIn($final));
        $this->assertNotContains($leaver->id, $monthly->payslips()->pluck('employee_id')->all());
    }

    public function test_once_december_is_marked_paid_there_is_no_way_left_to_pay_the_leavers_claim(): void
    {
        $leaver = $this->employee('Aida');
        $late = $this->claim('2026-12-26 09:00:00', 'approved', 80, $leaver);
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));
        $december = $this->createRun('2026-12');
        $this->finalize($december);
        $december->forceFill(['paid_at' => now()])->save();
        $leaver->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();

        $this->actingHr()->post("/app/payroll/runs/{$december->id}/unlock", ['reason' => 'Leaver claim'])->assertStatus(422);
        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])->assertSessionHasErrors('employee_id');
        $this->actingHr()->post('/app/payroll/runs', ['period' => '2027-01', 'kind' => 'final', 'employee_id' => $leaver->id])->assertSessionHasErrors('employee_id');
        $january = $this->createRun('2027-01');

        $this->assertNotContains($leaver->id, $january->payslips()->pluck('employee_id')->all());
        $this->assertSame('approved', $late->fresh()->status);

        // So the status says so plainly, instead of promising January.
        $map = ClaimPayroll::forClaims(collect([$late->fresh()]));
        $this->assertSame(ClaimPayroll::STATE_OUTSIDE, $map[$late->id]['state']);
        $this->assertSame(['Not in any payroll: HR to check', 'Tiada dalam mana-mana gaji: HR perlu semak'], ClaimPayroll::stateText($map[$late->id]));
        $this->assertSame([$late->id], ClaimPayroll::outsidePayroll($map));
    }

    /** A leaver's claim left out of their last payroll, which is in the given condition. */
    private function leftOutOfLastPayroll(callable $condition): Claim
    {
        $leaver = $this->employee('Aida');
        $late = $this->claim('2026-12-26 09:00:00', 'approved', 80, $leaver);
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));
        $december = $this->createRun('2026-12');
        $condition($december);
        // The nightly sweep has set them resigned: no monthly run includes them any more.
        $leaver->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();

        return $late->fresh();
    }

    public function test_a_leavers_claim_left_out_of_a_payroll_that_can_be_redone_says_it_needs_redoing(): void
    {
        foreach (['draft' => fn () => null, 'finalised, not paid' => fn (PayrollRun $run) => $this->finalize($run)] as $case => $condition) {
            $late = $this->leftOutOfLastPayroll($condition);
            $entry = ClaimPayroll::forClaims(collect([$late]))[$late->id];

            $this->assertSame([ClaimPayroll::STATE_REBUILD, '2026-12'], [$entry['state'], $entry['period']], $case);
            $this->assertSame(['HR to delete and recreate the December 2026 payroll', 'HR perlu padam dan buat semula gaji Disember 2026'],
                ClaimPayroll::stateText($entry), $case);
            $this->assertSame([], ClaimPayroll::outsidePayroll([$late->id => $entry]), $case);

            PayrollRun::query()->each(function (PayrollRun $run) {
                $run->payslips()->delete();
                $run->delete();
            });
            Claim::query()->delete();
        }
    }

    public function test_a_resigned_leaver_with_only_an_earlier_paid_month_waits_for_their_final_run_not_outside(): void
    {
        // November paid with Aida in it; she leaves 20 Dec, resigned, no December payslip.
        $leaver = $this->employee('Aida');
        $this->travelTo(Carbon::parse('2026-11-28 10:00:00', 'Asia/Kuala_Lumpur'));
        $november = $this->createRun('2026-11');
        $this->finalize($november);
        $november->forceFill(['paid_at' => now()])->save();
        $leaver->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();
        $late = $this->claim('2026-12-26 09:00:00', 'approved', 80, $leaver);
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));

        $entry = ClaimPayroll::forClaims(collect([$late]))[$late->id];
        $this->assertSame([ClaimPayroll::STATE_WAITING, '2026-12'], [$entry['state'], $entry['period']]);
        $this->assertNull(ClaimPayroll::stateText($entry));

        // And the December final pay run does take it.
        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])->assertSessionHasNoErrors();
        $this->assertSame([$late->id], $this->claimIdsIn(PayrollRun::where('kind', 'final')->firstOrFail()));
    }

    public function test_a_later_finalised_month_also_leaves_the_claim_outside_any_payroll(): void
    {
        $late = $this->leftOutOfLastPayroll(fn (PayrollRun $run) => $this->finalize($run));
        PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2027-01', 'kind' => 'monthly', 'label' => 'January 2027', 'status' => 'finalized']);

        $this->assertSame(ClaimPayroll::STATE_OUTSIDE, ClaimPayroll::forClaims(collect([$late]))[$late->id]['state']);
    }

    public function test_the_staff_list_and_timeline_read_the_same_line_for_a_claim_outside_any_payroll(): void
    {
        $late = $this->leftOutOfLastPayroll(function (PayrollRun $run) {
            $this->finalize($run);
            $run->forceFill(['paid_at' => now()])->save();
        });
        $this->staff->forceFill(['last_working_day' => null])->save();
        $leaverUser = User::create(['name' => 'Aida', 'email' => 'aida@example.com', 'password' => Hash::make('password')]);
        $leaverUser->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        $late->employee->forceFill(['user_id' => $leaverUser->id])->save();

        // Since item 1354 a person who has left opens only their payslips, so the claims screen
        // that drew this line for them is refused; the line itself is unchanged.
        $this->actingAs($leaverUser)->withSession(['current_tenant' => $this->tenant->id])->get('/app/claims')->assertForbidden();

        $entry = ClaimPayroll::forClaims(collect([$late]))[$late->id];
        $this->assertSame(ClaimPayroll::STATE_OUTSIDE, $entry['state']);
        $this->assertSame(['Not in any payroll: HR to check', 'Tiada dalam mana-mana gaji: HR perlu semak'], ClaimPayroll::stateText($entry));
    }

    // ── A final run and a monthly run for the same month ─────────

    /**
     * Plays the other run committing at the moment this one takes the company lock: the
     * checks made before the lock all passed, so only the checks inside it can catch it.
     */
    private function whenTheLockIsTaken(callable $otherRunCommits): void
    {
        $fired = false;
        DB::listen(function ($query) use (&$fired, $otherRunCommits) {
            if (! $fired && DB::transactionLevel() > 0 && str_contains($query->sql, 'from "tenants" where "id" = ?')) {
                $fired = true;
                $otherRunCommits();
            }
        });
    }

    private function payslipIn(string $kind, Employee $employee): PayrollRun
    {
        $run = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-12', 'kind' => $kind, 'status' => 'draft',
            'label' => 'December 2026'.($kind === 'final' ? ' final pay' : ''), 'employee_id' => $kind === 'final' ? $employee->id : null]);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id, 'basic' => 4000, 'gross' => 4000, 'net_pay' => 3500]);

        return $run;
    }

    public function test_a_monthly_run_racing_a_final_run_leaves_the_leaver_to_the_final_run(): void
    {
        $leaver = $this->employee('Aida', null, ['last_working_day' => '2026-12-20']);
        $this->whenTheLockIsTaken(fn () => $this->payslipIn('final', $leaver));

        $monthly = $this->createRun('2026-12');

        $this->assertSame([$this->staff->id], $monthly->payslips()->pluck('employee_id')->all());
        $this->assertSame(1, Payslip::where('employee_id', $leaver->id)->count());
    }

    public function test_a_final_run_racing_a_monthly_run_is_refused_with_the_plain_message(): void
    {
        $leaver = $this->employee('Aida', null, ['last_working_day' => '2026-12-20']);
        $this->whenTheLockIsTaken(fn () => $this->payslipIn('monthly', $leaver));

        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])
            ->assertSessionHasErrors(['employee_id' => 'Aida already has a payslip in the 2026-12 monthly run. Delete that draft run and create it again after this final pay run, or pay them through the monthly run.']);

        // Nothing of the final run is kept (the stand-in monthly payslip rolls back with it here).
        $this->assertSame(0, PayrollRun::where('kind', 'final')->count());
    }

    public function test_a_second_final_run_for_the_same_leaver_is_refused_while_the_first_is_a_draft(): void
    {
        $leaver = $this->employee('Aida', null, ['last_working_day' => '2026-12-20']);
        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])->assertSessionHasNoErrors();

        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])
            ->assertSessionHasErrors(['employee_id' => 'Aida already has a draft final pay run (December 2026 final pay). Review and finalise that draft, or delete it first to start again.']);
        $this->actingHr()->withUnencryptedCookie('amanahku-lang', 'ms')->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])
            ->assertSessionHasErrors(['employee_id' => 'Aida sudah ada draf gaji akhir (December 2026 final pay). Semak dan muktamadkan draf itu, atau padamkannya dahulu jika mahu bermula semula.']);
        $this->assertSame(1, PayrollRun::where('kind', 'final')->count());

        // Once it is finalised, the leaver has been paid out.
        $this->finalize(PayrollRun::where('kind', 'final')->firstOrFail());
        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id])
            ->assertSessionHasErrors(['employee_id' => 'Aida has already been paid out in a final pay run.']);
    }

    public function test_a_mid_month_run_racing_the_monthly_run_is_refused(): void
    {
        $this->whenTheLockIsTaken(fn () => PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-12', 'kind' => 'monthly', 'status' => 'draft', 'label' => 'December 2026']));

        $this->actingHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'mid_month', 'mid_month_basis' => 'percentage', 'mid_month_value' => 50])
            ->assertSessionHasErrors(['period' => 'The 2026-12 month-end run already exists. A mid-month run has to come before it.']);
        $this->assertSame(0, PayrollRun::where('kind', 'mid_month')->count());
    }

    // ── One payroll step at a time per company ───────────────────

    public function test_creating_a_run_and_cancelling_a_claim_both_take_the_company_row_lock(): void
    {
        $claim = $this->claim('2026-12-05 09:00:00');
        $locksTenantRow = function (callable $step): bool {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $step();
            $sql = collect(DB::getQueryLog())->pluck('query');
            DB::disableQueryLog();

            return $sql->contains(fn (string $q) => str_contains($q, 'from "tenants" where "id" = ?'));
        };

        $this->assertTrue($locksTenantRow(function () use ($claim) {
            $this->actingAs($this->staffUser)->withSession(['current_tenant' => $this->tenant->id])
                ->post(route('claims.cancel', $claim))->assertRedirect();
        }));
        $this->assertTrue($locksTenantRow(fn () => $this->createRun('2026-12')));
    }
}
