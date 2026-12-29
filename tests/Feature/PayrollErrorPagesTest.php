<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\FixedTransaction;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * With APP_DEBUG off, a refused payroll action must say why and offer a way back,
 * not Symfony's generic "Oops! An Error Occurred" page.
 */
class PayrollErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Employee $emp;

    private string $payout;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        PayrollItem::seedFor($this->tenant);
        $hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->emp = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Siti Worker', 'staff_id' => 'AC-1', 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => '2020-01-01', 'salary' => 2000]);
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->emp->id, 'basic_salary' => 2000,
            'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG1']);
        $this->actingAs($hr)->withSession(['current_tenant' => $this->tenant->id]);
        $this->payout = route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout']);
    }

    private function loan(float $amount): void
    {
        $item = PayrollItem::where('tenant_id', $this->tenant->id)->where('code', 'staff-loan')->firstOrFail();
        FixedTransaction::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->emp->id, 'payroll_item_id' => $item->id,
            'amount' => $amount, 'start_period' => '2026-01', 'prorate' => false]);
    }

    private function makeRun(): PayrollRun
    {
        $this->post(route('payroll.runs.create'), ['period' => '2026-06', 'payment_date' => '2026-06-30']);

        return PayrollRun::firstOrFail();
    }

    private function slipUrl(PayrollRun $run, Payslip $p): string
    {
        return route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $run->id, 'payslip' => $p->id]);
    }

    public function test_finalize_over_the_s24_cap_goes_back_naming_the_person_with_a_link_to_the_payslip(): void
    {
        $this->loan(1100);   // 55% of 2,000
        $run = $this->makeRun();
        $p = Payslip::firstOrFail();

        $this->from($this->payout)->post(route('payroll.runs.finalize', $run))
            ->assertRedirect($this->payout)
            ->assertSessionHasErrors(['finalize' => 'Not finalized. Deductions are over 50% of wages (Employment Act s.24) with no written consent recorded for: Siti Worker. Open each payslip in Payroll Review and press "Employee consented in writing" once you hold their written consent, or lower the deductions.'])
            ->assertSessionHas('finalizeSlips', [$run->id => [['name' => 'Siti Worker', 'url' => $this->slipUrl($run, $p)]]]);
        $this->assertSame('draft', $run->fresh()->status);

        $this->followingRedirects()->from(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'run' => $run->id]))
            ->post(route('payroll.runs.finalize', $run))
            ->assertOk()
            ->assertSee('Employee consented in writing')
            ->assertSee('href="'.e($this->slipUrl($run, $p)).'"', false);
    }

    public function test_finalize_refusal_is_in_bm_when_the_page_is_in_bm(): void
    {
        $this->loan(1100);
        $run = $this->makeRun();

        $this->withUnencryptedCookie('amanahku-lang', 'ms')->from($this->payout)->post(route('payroll.runs.finalize', $run))
            ->assertSessionHasErrors(['finalize' => 'Belum difinalize. Potongan melebihi 50% gaji (Akta Kerja s.24) tanpa kebenaran bertulis direkod untuk: Siti Worker. Buka slip gaji setiap seorang di Semakan Gaji dan tekan "Pekerja beri kebenaran bertulis" selepas anda terima kebenaran bertulis mereka, atau kurangkan potongan.']);
    }

    public function test_finalize_with_negative_net_says_to_carry_to_next_month(): void
    {
        $this->loan(2500);
        $run = $this->makeRun();
        $p = Payslip::firstOrFail();
        $this->post(route('payroll.payslips.consent', $p))->assertSessionHasNoErrors();

        $this->from($this->payout)->post(route('payroll.runs.finalize', $run))
            ->assertRedirect($this->payout)
            ->assertSessionHasErrors(['finalize' => 'Not finalized. Net pay is below zero for: Siti Worker. Open each payslip in Payroll Review and press "Carry to next month" so the shortfall is taken from next month\'s pay.']);
        $this->assertSame('draft', $run->fresh()->status);

        $this->withUnencryptedCookie('amanahku-lang', 'ms')->from($this->payout)->post(route('payroll.runs.finalize', $run))
            ->assertSessionHasErrors(['finalize' => 'Belum difinalize. Gaji bersih di bawah sifar untuk: Siti Worker. Buka slip gaji setiap seorang di Semakan Gaji dan tekan "Bawa ke bulan depan" supaya kekurangan itu dipotong daripada gaji bulan depan.']);
    }

    public function test_payroll_422_and_423_show_their_message_and_a_way_back(): void
    {
        $run = $this->makeRun();
        $p = Payslip::firstOrFail();
        $refusals = [
            [route('payroll.runs.mark-paid', $run), [], 'Only a finalized run can be marked paid.'],
            [route('payroll.runs.unlock', $run), ['reason' => 'Wrong allowance'], 'Only a finalized run can be unlocked.'],
            [route('payroll.payslips.carry-forward', $p), [], 'Net pay is not negative.'],
        ];
        foreach ($refusals as [$url, $data, $message]) {
            $this->from($this->payout)->post($url, $data)->assertStatus(422)
                ->assertSee($message)->assertSee('Go back')->assertSee('href="'.e($this->payout).'"', false)
                ->assertDontSee('Something is broken');
        }

        $this->post(route('payroll.payslips.lock', $p));
        $this->assertNotNull($p->fresh()->locked_at);
        $this->from($this->payout)->post(route('payroll.payslips.reset', $p))->assertStatus(423)
            ->assertSee('This payslip is locked. Unlock it first.')->assertSee('Go back');
        $this->from($this->payout)->post(route('payroll.runs.delete', $run))->assertStatus(423)
            ->assertSee('A payslip in this run is locked. Unlock it before deleting the run.');
        $this->withUnencryptedCookie('amanahku-lang', 'ms')->from($this->payout)->post(route('payroll.runs.delete', $run))->assertStatus(423)
            ->assertSee('Tidak dapat diteruskan')->assertSee('Kembali');
    }

    public function test_an_abort_without_a_message_gets_the_plain_fallback(): void
    {
        $run = $this->makeRun();
        $run->forceFill(['status' => 'finalized', 'finalized_at' => now()])->save();

        $this->from($this->payout)->post(route('payroll.runs.approve', $run))->assertStatus(422)
            ->assertSee('This action cannot be done right now.')->assertSee('Go back');
    }

    public function test_json_answers_are_unchanged(): void
    {
        $run = $this->makeRun();

        $this->postJson(route('payroll.runs.mark-paid', $run))->assertStatus(422)
            ->assertExactJson(['message' => 'Only a finalized run can be marked paid.']);
    }

    public function test_the_message_is_escaped(): void
    {
        $html = view('errors.422', ['exception' => new HttpException(422, '<script>alert(1)</script>')])->render();

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }
}
