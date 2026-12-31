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
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The Approvals tab names each claim's payroll in its own column (Pending and Approved),
 * from ClaimPayroll::forClaims, so nobody has to open a row to see it.
 */
class ClaimsPayrollColumnTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private Employee $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        app(CurrentTenant::class)->set($this->tenant);
        app(FeatureManager::class)->setTenant($this->tenant, 'module.payroll', true);

        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $staffUser = User::create(['name' => 'Worker', 'email' => 'worker@example.com', 'password' => Hash::make('password')]);
        $staffUser->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $this->staff = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $staffUser->id, 'name' => 'Worker', 'status' => 'active',
            'workload' => 'green', 'nric' => '900101-14-5501', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01', 'salary' => 4000]);
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'basic_salary' => 4000,
            'epf_no' => '1', 'socso_no' => '1', 'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'tax_no' => 'SG1']);

        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));
    }

    private function claim(string $submittedAt, string $status = 'approved'): Claim
    {
        return Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'expense',
            'title' => 'Taxi '.$submittedAt, 'amount' => 100, 'status' => $status, 'date' => substr($submittedAt, 0, 10), 'created_at' => $submittedAt]);
    }

    private function asHr(): self
    {
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    private function screen(): TestResponse
    {
        return $this->asHr()->get('/app/approvals-claims')->assertOk();
    }

    /** The text of one claim's Payroll cell, tags and spacing stripped; null when the row has none. */
    private function cell(TestResponse $response, Claim $claim): ?string
    {
        if (! preg_match('/data-pay-cell="'.$claim->id.'">(.*?)<\/span>\s*<span class="uj-ap-num/s', $response->getContent(), $m)) {
            return null;
        }

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($m[1])));
    }

    private function createRun(string $period): PayrollRun
    {
        $this->asHr()->post('/app/payroll/runs', ['period' => $period, 'payment_date' => Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->toDateString()])
            ->assertSessionHasNoErrors();

        return PayrollRun::where('period', $period)->latest('id')->firstOrFail();
    }

    public function test_an_approved_claim_shows_the_month_it_is_due_in(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'Asia/Kuala_Lumpur'));
        $claim = $this->claim('2026-12-10 09:00:00');

        $response = $this->screen()->assertSee('data-pay-cell', false);

        $this->assertSame('Dec 2026 due', $this->cell($response, $claim));
        $response->assertSee("'Dis 2026'", false)->assertSee("'akan dibayar'", false);
    }

    public function test_a_claim_after_the_cut_off_shows_next_month(): void
    {
        $claim = $this->claim('2026-12-26 09:00:00');

        $this->assertSame('Jan 2027 due', $this->cell($this->screen(), $claim));
    }

    public function test_a_claim_in_a_run_says_in_payroll(): void
    {
        $claim = $this->claim('2026-12-10 09:00:00');
        $this->createRun('2026-12');

        $this->assertSame('Dec 2026 in payroll', $this->cell($this->screen(), $claim));
    }

    public function test_a_paid_claim_names_the_run_that_paid_it_once(): void
    {
        $claim = $this->claim('2026-11-10 09:00:00');
        $run = $this->createRun('2026-11');
        $this->asHr()->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame('paid', $claim->fresh()->status);

        $response = $this->screen();

        $this->assertSame('Nov 2026 paid', $this->cell($response, $claim));
        // Said once: no paid stamp beside the remark any more.
        $response->assertDontSee('<span class="uj-stamp" x-text="$store.ui.lang===\'en\' ? \'paid\'', false);
    }

    public function test_a_paid_claim_no_payslip_holds_says_paid_with_no_month(): void
    {
        $claim = $this->claim('2026-12-10 09:00:00', 'paid');

        $response = $this->screen();

        $this->assertSame('Paid no payroll on record', $this->cell($response, $claim));
        $response->assertSee("'tiada rekod gaji'", false)->assertDontSee('outside payroll');
    }

    public function test_a_leavers_claim_waits_for_the_final_pay_then_is_in_it_then_paid_by_it(): void
    {
        $this->travelTo(Carbon::parse('2026-11-28 10:00:00', 'Asia/Kuala_Lumpur'));
        $november = $this->createRun('2026-11');
        $this->asHr()->post("/app/payroll/runs/{$november->id}/finalize")->assertSessionHasNoErrors();
        $this->staff->forceFill(['last_working_day' => '2026-12-20', 'status' => 'resigned'])->save();
        $claim = $this->claim('2026-12-26 09:00:00');
        $this->travelTo(Carbon::parse('2026-12-28 10:00:00', 'Asia/Kuala_Lumpur'));

        // Waiting: the row and the timeline under it both name the final pay.
        $response = $this->screen();
        $this->assertSame('Dec 2026 due in final pay', $this->cell($response, $claim));
        $response->assertSee("Goes into Worker's final pay")->assertSee("'menunggu gaji akhir'", false);

        $this->asHr()->post('/app/payroll/runs', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $this->staff->id])->assertSessionHasNoErrors();
        $final = PayrollRun::where('kind', 'final')->firstOrFail();
        $this->assertSame('Dec 2026 in final pay', $this->cell($this->screen(), $claim));

        $this->asHr()->post("/app/payroll/runs/{$final->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame('paid', $claim->fresh()->status);
        $this->assertSame('Dec 2026 paid in final pay', $this->cell($this->screen(), $claim));
    }

    public function test_a_pending_claim_shows_its_month_in_the_queue(): void
    {
        $claim = $this->claim('2026-12-10 09:00:00', 'verified');

        $response = $this->screen()->assertViewHas('claimsToApprove', fn ($c) => $c->contains('id', $claim->id));

        $this->assertSame('Dec 2026 due', $this->cell($response, $claim));
    }

    public function test_rejected_and_cancelled_claims_have_no_payroll_column(): void
    {
        $rejected = $this->claim('2026-12-10 09:00:00', 'rejected');
        $cancelled = $this->claim('2026-12-11 09:00:00', 'cancelled');

        $response = $this->screen()->assertViewHas('claimsRejected', fn ($c) => $c->contains('id', $rejected->id));

        $this->assertNull($this->cell($response, $rejected));
        $this->assertNull($this->cell($response, $cancelled));
        $response->assertDontSee('data-pay-cell', false);
    }

    public function test_no_payroll_column_when_claims_are_not_paid_through_payroll(): void
    {
        app(FeatureManager::class)->setTenant($this->tenant, 'module.payroll', false);
        $claim = $this->claim('2026-12-10 09:00:00');

        $response = $this->screen()->assertViewHas('payrollAllowed', false);

        $this->assertNull($this->cell($response, $claim));
        $response->assertDontSee('data-pay-cell', false)->assertDontSee("? 'Payroll' : 'Gaji'", false);
    }
}
