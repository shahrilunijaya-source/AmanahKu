<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * HR corrects (amount down, receipt date) or cancels an approved claim in one place, and
 * payroll follows: no payslip, a draft payslip recalculated, a finalised run refused until
 * unlocked. HR only, never their own claim; audited, and the claimant gets a bell.
 */
class ClaimHrCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private int $seq = 0;

    private Employee $director;

    private Employee $manager;

    private Employee $hr;

    private Employee $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        app(FeatureManager::class)->setTenant($this->tenant, 'module.payroll', true);
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_cap', 500);
        $this->director = $this->member('director', 'Dato Shahril');
        $this->manager = $this->member('manager', 'Kussairi Manager', $this->director->id);
        $this->hr = $this->member('hr', 'Hidayah HR', $this->director->id);
        $this->staff = $this->member('employee', 'Shazwan Staff', $this->manager->id);
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'Asia/Kuala_Lumpur'));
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

    private function claim(float $amount = 100, string $type = 'medical', ?Employee $for = null, string $date = '2026-12-05'): Claim
    {
        $claim = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => ($for ?? $this->staff)->id, 'type' => $type, 'title' => 'Klinik '.$amount,
            'amount' => $amount, 'status' => 'approved', 'date' => $date, 'approved_by_id' => $this->director->id, 'approved_at' => '2026-12-06 09:00:00']);
        $claim->forceFill(['created_at' => Carbon::parse('2026-12-05 09:00:00', 'Asia/Kuala_Lumpur')])->save();

        return $claim;
    }

    private function draftRun(): PayrollRun
    {
        $this->as($this->hr)->post('/app/payroll/runs', ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();

        return PayrollRun::where('period', '2026-12')->firstOrFail();
    }

    private function slip(PayrollRun $run): Payslip
    {
        return $run->payslips()->where('employee_id', $this->staff->id)->firstOrFail();
    }

    public function test_hr_cancels_an_approved_claim_in_no_payslip_with_a_reason_audit_and_bell(): void
    {
        $claim = $this->claim(120);

        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'Duplicate receipt'])->assertSessionHasNoErrors()->assertRedirect();

        $claim->refresh();
        $this->assertSame('cancelled', $claim->status);
        $this->assertSame($this->hr->id, $claim->hr_changed_by_id);
        $this->assertSame('Duplicate receipt', $claim->hr_change_reason);
        $this->assertTrue(AuditLog::where('action', 'HR cancelled approved claim')->where('target', 'like', '%RM 120.00%Duplicate receipt%')->exists());
        $this->assertTrue(AppNotification::where('user_id', $this->staff->user_id)->where('title', 'Claim cancelled by HR')->exists());
        // The yearly medical cap frees up.
        $this->assertSame(0.0, $this->staff->medicalClaimedIn(2026));
        // The timeline names HR and the reason, for the claimant too.
        $this->as($this->staff)->get('/app/claims?tab=mine')->assertOk()
            ->assertSee('Cancelled by HR, Hidayah')->assertSee(': Duplicate receipt.')
            ->assertDontSee('You cancelled this claim.');
        // The All claims row and its CSV name HR too, never the claimant.
        $this->as($this->hr)->get('/app/claims?tab=all&pm=2026-12')->assertOk()
            ->assertSee('Cancelled by HR, Hidayah')->assertSee('Dibatalkan oleh HR, Hidayah')
            ->assertDontSee('Cancelled by the claimant')->assertDontSee('Dibatalkan oleh penuntut');
        $csv = $this->as($this->hr)->get('/app/claims/export?pm=2026-12')->assertOk()->streamedContent();
        $this->assertStringContainsString('by HR, Hidayah', $csv);
        $this->assertStringNotContainsString('by the claimant', $csv);
    }

    public function test_a_claimant_cancel_still_names_the_claimant_in_all_claims(): void
    {
        $claim = $this->claim(30, 'expense');
        $this->as($this->staff)->post("/app/claims/{$claim->id}/cancel")->assertSessionHasNoErrors();

        $this->as($this->hr)->get('/app/claims?tab=all&pm=2026-12')->assertOk()
            ->assertSee('Cancelled by the claimant')->assertDontSee('Cancelled by HR');
    }

    public function test_a_claimant_cancel_after_an_hr_correction_names_the_claimant(): void
    {
        $claim = $this->claim(100, 'expense');
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 80, 'date' => '2026-12-05', 'hr_reason' => 'Receipt says RM 80'])->assertSessionHasNoErrors();
        $this->as($this->staff)->post("/app/claims/{$claim->id}/cancel")->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $claim->fresh()->status);
        $this->assertNull($claim->fresh()->hr_changed_at);
        $this->assertTrue(AuditLog::where('action', 'HR corrected approved claim')->exists());
        $this->as($this->staff)->get('/app/claims?tab=mine')->assertOk()
            ->assertSee('You cancelled this claim.')->assertDontSee('Cancelled by HR');
        $this->as($this->hr)->get('/app/claims?tab=all&pm=2026-12')->assertOk()
            ->assertSee('Cancelled by the claimant')->assertDontSee('Cancelled by HR');
        $csv = $this->as($this->hr)->get('/app/claims/export?pm=2026-12')->assertOk()->streamedContent();
        $this->assertStringContainsString('by the claimant', $csv);
        $this->assertStringNotContainsString('by HR', $csv);
    }

    public function test_a_reason_is_required(): void
    {
        $claim = $this->claim();
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => ''])->assertSessionHasErrors('hr_reason');
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 50, 'date' => '2026-12-05'])->assertSessionHasErrors('hr_reason');
        $this->assertSame('approved', $claim->fresh()->status);
        $this->assertSame(100.0, $claim->fresh()->amount);
    }

    public function test_only_hr_may_and_never_on_their_own_claim_and_the_buttons_follow(): void
    {
        $claim = $this->claim();
        foreach ([$this->director, $this->manager, $this->staff] as $who) {
            $this->as($who)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'x'])->assertForbidden();
            $this->as($who)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 50, 'date' => '2026-12-05', 'hr_reason' => 'x'])->assertForbidden();
        }
        $own = $this->claim(80, 'expense', $this->hr);
        $this->as($this->hr)->post("/app/claims/{$own->id}/hr-cancel", ['hr_reason' => 'x'])->assertForbidden();
        $this->assertSame('approved', $claim->fresh()->status);
        $this->assertSame('approved', $own->fresh()->status);

        // Another company's claim is not found at all.
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $foreign = Claim::create(['tenant_id' => $other->id, 'employee_id' => $this->staff->id, 'type' => 'expense', 'title' => 'X', 'amount' => 10, 'status' => 'approved', 'date' => '2026-12-05']);
        $this->as($this->hr)->post("/app/claims/{$foreign->id}/hr-cancel", ['hr_reason' => 'x'])->assertNotFound();

        $this->as($this->hr)->get('/app/claims?tab=all')->assertOk()
            ->assertSee('data-hr-correct="'.$claim->id.'"', false)
            ->assertDontSee('data-hr-correct="'.$own->id.'"', false);
        $this->as($this->director)->get('/app/claims?tab=all')->assertOk()->assertDontSee('data-hr-correct=', false);
        $this->as($this->manager)->get('/app/claims?tab=approvals')->assertOk()->assertDontSee('data-hr-correct=', false);
    }

    public function test_hr_with_a_limited_data_scope_may_not_and_sees_no_buttons(): void
    {
        $claim = $this->claim();
        $this->hr->user->tenants()->updateExistingPivot($this->tenant->id, ['data_scope' => 'department']);

        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'x'])->assertForbidden();
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 50, 'date' => '2026-12-05', 'hr_reason' => 'x'])->assertForbidden();
        $this->assertSame('approved', $claim->fresh()->status);
        $this->as($this->hr)->get('/app/claims?tab=approvals')->assertOk()->assertDontSee('data-hr-correct=', false);
    }

    public function test_whoever_may_not_change_an_approved_claim_is_told_who_can(): void
    {
        $claim = $this->claim();
        $own = $this->claim(80, 'expense', $this->hr);
        $notHr = ['Only HR can correct or cancel this claim.', 'Hanya HR boleh betulkan atau batalkan tuntutan ini.'];

        $director = $this->as($this->director)->get('/app/claims?tab=all')->assertOk();
        $director->assertSee('data-hr-who-may', false)->assertSee($notHr[0])->assertSee($notHr[1]);

        // HR on their own claim: buttons on the other claim, the line on their own.
        $this->as($this->hr)->get('/app/claims?tab=all')->assertOk()
            ->assertSee('data-hr-correct="'.$claim->id.'"', false)
            ->assertSee('Another HR person must change your own claim.')->assertSee('HR lain perlu mengubah tuntutan anda sendiri.')
            ->assertDontSee($notHr[0]);

        // Only for approved: a cancelled claim says nothing.
        $claim->forceFill(['status' => 'cancelled'])->save();
        $own->forceFill(['status' => 'cancelled'])->save();
        $this->as($this->director)->get('/app/claims?tab=all')->assertOk()->assertDontSee('data-hr-who-may', false);
    }

    public function test_hr_with_a_limited_data_scope_is_told_they_need_all_staff(): void
    {
        $this->claim();
        $this->hr->user->tenants()->updateExistingPivot($this->tenant->id, ['data_scope' => 'department']);

        $this->as($this->hr)->get('/app/claims?tab=all')->assertOk()
            ->assertSee('You need access to all staff to change this claim.')->assertSee('Anda perlu akses kepada semua staf untuk mengubah tuntutan ini.')
            ->assertDontSee('data-hr-correct=', false);
    }

    public function test_the_claimant_sees_no_who_may_line_on_my_claims(): void
    {
        $this->claim();

        $this->as($this->staff)->get('/app/claims')->assertOk()->assertDontSee('data-hr-who-may', false);
    }

    public function test_correct_lowers_amount_and_moves_date_but_never_raises_the_sum(): void
    {
        $claim = $this->claim(100);

        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 150, 'date' => '2026-12-05', 'hr_reason' => 'Typo'])->assertSessionHasErrors('amount');
        $this->assertSame(100.0, $claim->fresh()->amount);

        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 60, 'date' => '2026-12-04', 'hr_reason' => 'Receipt says RM 60'])->assertSessionHasNoErrors();
        $claim->refresh();
        $this->assertSame(60.0, $claim->amount);
        $this->assertSame('2026-12-04', $claim->date->toDateString());
        $this->assertSame('approved', $claim->status);
        $this->assertTrue(AuditLog::where('action', 'HR corrected approved claim')->where('target', 'like', '%RM 100.00 → RM 60.00 · 2026-12-05 → 2026-12-04%')->exists());
        $this->assertTrue(AppNotification::where('user_id', $this->staff->user_id)->where('title', 'Claim corrected by HR')->exists());
        $this->as($this->staff)->get('/app/claims?tab=mine')->assertSee('Corrected by HR, Hidayah')->assertSee(': Receipt says RM 60.');
    }

    public function test_a_mileage_amount_is_cancel_only(): void
    {
        $claim = $this->claim(30, 'mileage');
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 20, 'date' => '2026-12-05', 'hr_reason' => 'x'])->assertStatus(422);
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'Wrong trip'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $claim->fresh()->status);
    }

    public function test_a_new_medical_date_meets_the_sending_rules(): void
    {
        $this->staff->forceFill(['confirmed_at' => '2026-12-01'])->save();
        $claim = $this->claim(100);
        // Before confirmation.
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 100, 'date' => '2026-11-20', 'hr_reason' => 'x'])->assertSessionHasErrors('date');
        // After the last receipt date.
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', '2026-12-10');
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 100, 'date' => '2026-12-15', 'hr_reason' => 'x'])->assertSessionHasErrors('date');
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', '');
        // Into a year whose cap is already used up.
        $this->staff->forceFill(['confirmed_at' => '2025-01-01'])->save();
        $this->claim(450, 'medical', null, '2025-06-01');
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 100, 'date' => '2025-12-20', 'hr_reason' => 'x'])->assertSessionHasErrors('amount');
        $this->assertSame('2026-12-05', $claim->fresh()->date->toDateString());
        // Within the same year its own old amount does not count against it.
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 50, 'date' => '2025-12-20', 'hr_reason' => 'Right year'])->assertSessionHasNoErrors();
        $this->assertSame('2025-12-20', $claim->fresh()->date->toDateString());
    }

    public function test_in_a_draft_run_cancel_takes_the_claim_off_the_payslip_and_net_pay_follows(): void
    {
        $keep = $this->claim(40, 'expense');
        $claim = $this->claim(100);
        $run = $this->draftRun();
        $before = $this->slip($run);
        $this->assertEqualsCanonicalizing([$keep->id, $claim->id], $before->claim_ids);
        $this->assertSame(140.0, $before->claims_reimbursement);

        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'Not a medical receipt'])->assertSessionHasNoErrors();

        $after = $before->fresh();
        $this->assertSame([$keep->id], $after->claim_ids);
        $this->assertSame(40.0, $after->claims_reimbursement);
        $this->assertEqualsWithDelta($before->net_pay - 100, $after->net_pay, 0.001);
        $this->assertEqualsWithDelta(40.0, (float) $after->lines()->where('source', 'claim')->value('amount'), 0.001);
        $this->assertSame('cancelled', $claim->fresh()->status);
        $this->assertEqualsWithDelta($run->fresh()->totals['net'] ?? 0, $run->payslips()->sum('net_pay'), 0.01);
        fwrite(STDERR, sprintf("\n[draft cancel] payslip net before RM %.2f, after RM %.2f; claims RM %.2f -> RM %.2f\n", $before->net_pay, $after->net_pay, $before->claims_reimbursement, $after->claims_reimbursement));

        // Finalising later never pays it.
        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $claim->fresh()->status);
        $this->assertSame('paid', $keep->fresh()->status);
    }

    public function test_in_a_draft_run_correct_uses_the_new_amount_and_clears_a_claims_override(): void
    {
        $claim = $this->claim(100);
        $run = $this->draftRun();
        $slip = $this->slip($run);
        $slip->forceFill(['claims_reimbursement_override' => 100, 'claims_reimbursement' => 100])->save();
        $this->as($this->hr)->get('/app/claims?tab=all')->assertSee('data-hr-override', false);
        $before = $slip->fresh();

        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 70, 'date' => '2026-12-05', 'hr_reason' => 'Part not covered'])->assertSessionHasNoErrors();

        $after = $slip->fresh();
        $this->assertNull($after->claims_reimbursement_override);
        $this->assertSame([$claim->id], $after->claim_ids);
        $this->assertSame(70.0, $after->claims_reimbursement);
        $this->assertEqualsWithDelta($before->net_pay - 30, $after->net_pay, 0.001);
        fwrite(STDERR, sprintf("\n[draft correct] payslip net before RM %.2f, after RM %.2f\n", $before->net_pay, $after->net_pay));
    }

    public function test_a_claims_figure_of_0_stays_0_when_one_claim_is_cancelled(): void
    {
        $other = $this->claim(150, 'expense');
        $claim = $this->claim(100);
        $run = $this->draftRun();
        $slip = $this->slip($run);
        $this->as($this->hr)->post("/app/payroll/payslips/{$slip->id}", ['bonus' => 0, 'claims_reimbursement_override' => 0])->assertSessionHasNoErrors();
        $before = $slip->fresh();
        $this->assertSame(0.0, $before->claims_reimbursement);
        $this->as($this->hr)->get('/app/claims?tab=all')->assertSee('data-hr-override-zero', false)->assertDontSee('data-hr-override=', false);

        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'Not covered'])->assertSessionHasNoErrors();

        $after = $slip->fresh();
        $this->assertSame(0.0, $after->claims_reimbursement_override);
        $this->assertSame(0.0, $after->claims_reimbursement);
        $this->assertSame([$other->id], $after->claim_ids);
        $this->assertEqualsWithDelta($before->net_pay, $after->net_pay, 0.001);

        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame('approved', $other->fresh()->status);
        $this->assertNull($other->fresh()->paid_at);
    }

    public function test_a_finalised_run_is_refused_with_the_way_out_and_works_after_unlock(): void
    {
        $claim = $this->claim(100);
        $run = $this->draftRun();
        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame('paid', $claim->fresh()->status);
        $net = $this->slip($run)->net_pay;

        $this->as($this->hr)->get('/app/approvals-claims')->assertSee('Unlock December 2026 in Payroll &gt; Payment first', false)->assertDontSee('data-hr-action=', false);
        $response = $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'x']);
        $response->assertStatus(422);
        $this->assertStringContainsString('Unlock December 2026 in Payroll > Payment first', $response->exception->getMessage());
        $this->assertSame('paid', $claim->fresh()->status);
        $this->assertSame($net, $this->slip($run)->net_pay);

        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/unlock", ['reason' => 'Claim fix'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $claim->fresh()->status);
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'After unlock'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $claim->fresh()->status);
        $this->assertNull($this->slip($run)->claim_ids);
        $this->assertEqualsWithDelta($net - 100, $this->slip($run)->net_pay, 0.001);
    }

    public function test_extra_payslip_fields_posted_as_json_never_reach_the_payslip(): void
    {
        $claim = $this->claim(100);
        $slip = $this->slip($this->draftRun());
        $basic = $slip->basic;

        $this->as($this->hr)->postJson("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'x', 'basic' => 1, 'pcb_override' => 0, 'claims_reimbursement_override' => 999])->assertRedirect();

        $after = $slip->fresh();
        $this->assertSame($basic, $after->basic);
        $this->assertNull($after->claims_reimbursement_override);
        $this->assertNull($after->pcb_override);
        $this->assertSame(0.0, $after->claims_reimbursement);
    }

    public function test_a_double_post_changes_once(): void
    {
        $claim = $this->claim(100);
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-correct", ['amount' => 80, 'date' => '2026-12-05', 'hr_reason' => 'x'])->assertSessionHasNoErrors();
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'x'])->assertSessionHasNoErrors();
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'x'])->assertStatus(409);
        $this->assertSame(1, AuditLog::where('action', 'HR cancelled approved claim')->count());
        $this->assertSame(1, AuditLog::where('action', 'HR corrected approved claim')->count());
    }

    public function test_a_zero_claims_override_is_not_marked_paid_and_frees_the_claim(): void
    {
        $claim = $this->claim(100);
        $run = $this->draftRun();
        $slip = $this->slip($run);
        $this->as($this->hr)->post("/app/payroll/payslips/{$slip->id}", ['bonus' => 0, 'claims_reimbursement_override' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $slip->fresh()->claims_reimbursement);

        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();

        $this->assertSame('approved', $claim->fresh()->status);
        $this->assertNull($claim->fresh()->paid_at);
        $this->assertNull($slip->fresh()->claim_ids);
        // Unlock keeps it approved and out of the payslip; HR may cancel it.
        $this->as($this->hr)->post("/app/payroll/runs/{$run->id}/unlock", ['reason' => 'Check'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $claim->fresh()->status);
        $this->assertSame(0.0, $slip->fresh()->claims_reimbursement);
        $this->as($this->hr)->post("/app/claims/{$claim->id}/hr-cancel", ['hr_reason' => 'Paid in cash'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $claim->fresh()->status);
    }
}
