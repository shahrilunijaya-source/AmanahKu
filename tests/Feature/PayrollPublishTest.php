<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\PayslipPublished;
use App\Services\FeatureManager;
use App\Services\Payroll\PayslipPdfData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Tests\TestCase;

/**
 * Spec F13: finalize and publish are two steps, staff see a payslip only after publish,
 * the PDF carries the full pay-statement particulars, and acknowledgement is optional.
 */
class PayrollPublishTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private User $staffUser;

    private Employee $staff;

    private Employee $noLogin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A1234567890']);
        PayrollItem::seedFor($this->tenant);

        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);

        $this->staffUser = User::create(['name' => 'Worker', 'email' => 'worker@example.com', 'password' => Hash::make('password')]);
        $this->staffUser->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        $this->staff = $this->employee('Worker', $this->staffUser->id);
        $this->noLogin = $this->employee('Nobody', null);

        $this->actingHr();
    }

    private function employee(string $name, ?int $userId): Employee
    {
        $emp = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $userId, 'name' => $name, 'staff_id' => 'AC-'.$name,
            'status' => 'active', 'workload' => 'green', 'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01',
            'joined_at' => '2020-01-01', 'salary' => 3000]);
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $emp->id, 'basic_salary' => 3000,
            'nationality' => 'citizen', 'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1',
            'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG1']);

        return $emp;
    }

    private function actingHr(): self
    {
        $this->actingAs($this->hr->fresh())->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    private function actingStaff(): self
    {
        $this->actingAs($this->staffUser->fresh())->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    /** Creates and finalizes a run, leaving it unpublished unless $publishNow. */
    private function finalizedRun(bool $publishNow = false): PayrollRun
    {
        $this->actingHr()->post(route('payroll.runs.create'), ['period' => '2026-06', 'payment_date' => '2026-06-30'])
            ->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->actingHr()->post(route('payroll.runs.finalize', $run), array_filter([
            'payment_date' => '2026-06-30',
            'publish_now' => $publishNow ? '1' : null,
        ]))->assertSessionHasNoErrors();

        return $run->fresh();
    }

    private function slipFor(Employee $employee): Payslip
    {
        return Payslip::where('employee_id', $employee->id)->firstOrFail();
    }

    public function test_finalizing_does_not_publish_and_staff_cannot_see_the_payslip(): void
    {
        $run = $this->finalizedRun();
        $this->assertNull($run->published_at);

        $slip = $this->slipFor($this->staff);
        $this->actingStaff()->get(route('payroll.payslips.pdf', $slip))->assertForbidden();
        $this->actingStaff()->get('/app/payroll-my')->assertOk()->assertDontSee('?payslip='.$slip->id, false);

        // HR is still free to check the finalized figures before releasing them.
        $this->actingHr()->get(route('payroll.payslips.pdf', $slip))->assertOk();

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('app_notifications', ['title' => 'Payslip ready']);
    }

    public function test_publishing_releases_the_payslips_and_notifies_once_per_employee_with_a_login(): void
    {
        $run = $this->finalizedRun();

        $this->actingHr()->post(route('payroll.runs.publish', $run))->assertSessionHasNoErrors();

        $this->assertNotNull($run->fresh()->published_at);
        $slip = $this->slipFor($this->staff);
        $this->actingStaff()->get(route('payroll.payslips.pdf', $slip))->assertOk();
        $this->actingStaff()->get('/app/payroll-my')->assertOk()->assertSee('?payslip='.$slip->id, false);

        // One in-app notice and one email, only their own slip, for the employee with a login; nothing for the one without.
        Notification::assertSentToTimes($this->staffUser, PayslipPublished::class, 1);
        Notification::assertSentTo($this->staffUser, PayslipPublished::class, fn (PayslipPublished $n) => $n->payslipId === $slip->id);
        Notification::assertCount(1);
        $this->assertSame(1, AppNotification::where('title', 'Payslip ready')->count());
        $this->assertSame($this->staffUser->id, AppNotification::where('title', 'Payslip ready')->value('user_id'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'Published payroll run']);
    }

    public function test_a_second_publish_is_rejected(): void
    {
        $run = $this->finalizedRun();
        $this->actingHr()->post(route('payroll.runs.publish', $run))->assertSessionHasNoErrors();

        $this->actingHr()->post(route('payroll.runs.publish', $run->fresh()))->assertStatus(422);
        $this->assertSame(1, AppNotification::where('title', 'Payslip ready')->count());
        Notification::assertSentToTimes($this->staffUser, PayslipPublished::class, 1);
    }

    public function test_a_draft_run_cannot_be_published(): void
    {
        $this->actingHr()->post(route('payroll.runs.create'), ['period' => '2026-06', 'payment_date' => '2026-06-30'])
            ->assertSessionHasNoErrors();

        $this->actingHr()->post(route('payroll.runs.publish', PayrollRun::firstOrFail()))->assertStatus(422);
    }

    public function test_publish_now_on_finalize_does_both(): void
    {
        $run = $this->finalizedRun(publishNow: true);

        $this->assertNotNull($run->published_at);
        $this->actingStaff()->get(route('payroll.payslips.pdf', $this->slipFor($this->staff)))->assertOk();
        Notification::assertSentToTimes($this->staffUser, PayslipPublished::class, 1);
        Notification::assertSentTo($this->staffUser, PayslipPublished::class, fn (PayslipPublished $n) => $n->payslipId === $this->slipFor($this->staff)->id);
        Notification::assertCount(1);
        $this->assertSame(1, AppNotification::where('title', 'Payslip ready')->count());
    }

    public function test_a_publish_that_fails_sends_no_email_and_no_notice(): void
    {
        $run = $this->finalizedRun();
        AuditLog::creating(function (AuditLog $log) {
            if ($log->action === 'Published payroll run') {
                throw new \RuntimeException('database went away');
            }
        });

        $this->actingHr()->post(route('payroll.runs.publish', $run))->assertServerError();

        $this->assertNull($run->fresh()->published_at);
        $this->assertSame(0, AppNotification::where('title', 'Payslip ready')->count());
        Notification::assertNothingSent();
    }

    public function test_a_mail_failure_does_not_block_or_undo_publishing(): void
    {
        $run = $this->finalizedRun();
        Notification::swap(new class extends NotificationFake
        {
            public function send($notifiables, $notification): void
            {
                throw new \RuntimeException('queue is down');
            }
        });

        $this->actingHr()->post(route('payroll.runs.publish', $run))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotNull($run->fresh()->published_at);
        $this->assertSame(1, AppNotification::where('title', 'Payslip ready')->count());
    }

    public function test_publishing_again_after_unlock_sends_a_new_email(): void
    {
        $run = $this->finalizedRun(publishNow: true);
        $this->actingHr()->post(route('payroll.runs.unlock', $run), ['reason' => 'Wrong allowance'])->assertSessionHasNoErrors();
        $this->assertNull($run->fresh()->published_at);

        $this->actingHr()->post(route('payroll.runs.finalize', $run), ['payment_date' => '2026-06-30'])->assertSessionHasNoErrors();
        $this->actingHr()->post(route('payroll.runs.publish', $run))->assertSessionHasNoErrors();

        Notification::assertSentToTimes($this->staffUser, PayslipPublished::class, 2);
        Notification::assertCount(2);
    }

    public function test_a_publish_that_loses_the_race_sends_nothing_and_is_rejected(): void
    {
        $run = $this->finalizedRun();
        // Another request publishes the run after this one loaded it but before it writes:
        // the route-bound model still reads unpublished, only the row in the database knows.
        $raced = false;
        PayrollRun::retrieved(function (PayrollRun $loaded) use (&$raced) {
            if (! $raced) {
                $raced = true;
                PayrollRun::whereKey($loaded->id)->toBase()->update(['published_at' => now()]);
            }
        });

        $this->actingHr()->post(route('payroll.runs.publish', $run))->assertStatus(422);

        $this->assertTrue($raced);
        Notification::assertNothingSent();
        $this->assertSame(0, AppNotification::where('title', 'Payslip ready')->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'Published payroll run']);
    }

    public function test_publish_now_at_finalize_that_loses_the_race_sends_nothing(): void
    {
        $this->actingHr()->post(route('payroll.runs.create'), ['period' => '2026-06', 'payment_date' => '2026-06-30'])
            ->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        // Published by another request the moment finalize commits, before publish() runs.
        AuditLog::created(function (AuditLog $log) use ($run) {
            if ($log->action === 'Finalized payroll run') {
                PayrollRun::whereKey($run->id)->toBase()->update(['published_at' => now()]);
            }
        });

        $this->actingHr()->post(route('payroll.runs.finalize', $run), ['payment_date' => '2026-06-30', 'publish_now' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();

        Notification::assertNothingSent();
        $this->assertSame(0, AppNotification::where('title', 'Payslip ready')->count());
    }

    public function test_an_archived_leaver_gets_the_email_and_its_link_opens_the_pdf(): void
    {
        $run = $this->finalizedRun();
        // Item 1354: a leaver can still open their own payslip, so the email goes out and opens the PDF.
        $this->staff->forceFill(['archived_at' => now()])->save();

        $this->actingHr()->post(route('payroll.runs.publish', $run))->assertSessionHasNoErrors();

        $slip = $this->slipFor($this->staff);
        Notification::assertSentTo($this->staffUser, PayslipPublished::class, function (PayslipPublished $n) use ($slip) {
            return $n->toMail($this->staffUser)->actionUrl === route('leaver.payslips', ['payslip' => $slip->id]);
        });
        $this->assertSame(1, AppNotification::where('title', 'Payslip ready')->where('user_id', $this->staffUser->id)->count());
    }

    public function test_the_email_leaves_out_the_payment_date_for_final_pay_held_for_cp22a(): void
    {
        $this->finalizedRun();
        $slip = $this->slipFor($this->staff);

        $normal = (new PayslipPublished($slip))->toMail($this->staffUser)->render();
        $this->assertStringContainsString('Payment date: 30 June 2026', (string) $normal);

        $slip->forceFill(['held_for_cp22a' => true])->save();
        $held = (string) (new PayslipPublished($slip->fresh()))->toMail($this->staffUser)->render();
        $this->assertStringNotContainsString('Payment date', $held);
        $this->assertStringContainsString('View payslip', $held);
    }

    public function test_the_email_and_its_queued_job_carry_no_money_amount(): void
    {
        $run = $this->finalizedRun();
        $slip = $this->slipFor($this->staff);
        $slip->forceFill(['net_pay' => 2468.13])->save();

        $notification = new PayslipPublished($slip->fresh());
        $mail = $notification->toMail($this->staffUser);
        $html = (string) $mail->render();
        $text = implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines, $mail->actionText]);

        foreach ([$html, $text] as $body) {
            $this->assertDoesNotMatchRegularExpression('/\bRM\b|\d[\d,]*\.\d{2}/', strip_tags($body));
        }
        $this->assertStringContainsString($run->label, $mail->subject);
        $this->assertSame('View payslip', $mail->actionText);
        $this->assertStringContainsString('payroll-my?payslip='.$slip->id, $mail->actionUrl);

        // The queued job holds only the payslip id and the words for the email, not the payslip itself.
        $payload = serialize(clone $notification);
        $this->assertStringNotContainsString('2468', $payload);
        $this->assertStringNotContainsString('net_pay', $payload);
    }

    public function test_the_job_on_the_5th_does_not_repeat_an_email_sent_at_publish(): void
    {
        $run = $this->finalizedRun();
        $this->actingHr()->post(route('payroll.runs.publish', $run))->assertSessionHasNoErrors();

        $this->travelTo('2026-07-05 08:00:00');
        $this->artisan('payroll:payslip-ready')->assertExitCode(0);

        Notification::assertSentToTimes($this->staffUser, PayslipPublished::class, 1);
    }

    public function test_a_backfilled_run_stays_visible_to_staff(): void
    {
        // What the migration does to runs finalized before publishing existed.
        $run = $this->finalizedRun();
        $run->forceFill(['published_at' => $run->finalized_at])->save();

        $this->actingStaff()->get(route('payroll.payslips.pdf', $this->slipFor($this->staff)))->assertOk();
    }

    public function test_publish_cannot_cross_tenants(): void
    {
        $run = $this->finalizedRun();
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $intruder = User::create(['name' => 'Intruder', 'email' => 'intruder@example.com', 'password' => Hash::make('password')]);
        $intruder->tenants()->attach($other->id, ['role' => 'hr']);

        $this->actingAs($intruder)->withSession(['current_tenant' => $other->id])
            ->post(route('payroll.runs.publish', $run))->assertForbidden();
        $this->assertNull($run->fresh()->published_at);
    }

    public function test_pdf_data_carries_the_pay_statement_particulars(): void
    {
        $run = $this->finalizedRun(publishNow: true);
        $slip = $this->slipFor($this->staff)->load(['employee.salaryStructure', 'payrollRun', 'lines']);

        $data = app(PayslipPdfData::class)->build($slip);
        $p = $data['particulars'];

        $this->assertSame(3000.0, $p['monthlyRate']);
        $this->assertSame(30, $p['daysEmployed']);
        $this->assertSame(30, $p['daysInMonth']);
        $this->assertSame('30/06/2026', $p['paymentDate']);
        $this->assertSame('12345678', $p['employerEpfNo']);
        $this->assertSame('A1234567890', $p['employerSocsoNo']);
        $this->assertSame($run->label, $slip->payrollRun->label);
    }

    public function test_unpaid_leave_shows_a_calendar_day_rate_and_overtime_shows_the_26_day_rates(): void
    {
        $this->finalizedRun(publishNow: true);
        $slip = $this->slipFor($this->staff);
        $slip->forceFill(['unpaid_days' => 2, 'unpaid_deduction' => 200.0])->save();

        $p = app(PayslipPdfData::class)->build($slip->fresh()->load(['employee.salaryStructure', 'payrollRun', 'lines']))['particulars'];

        // Unpaid leave is docked at basic ÷ calendar days in the month (3000 ÷ 30).
        $this->assertSame(100.0, $p['unpaidDailyRate']);
        $this->assertSame(2.0, $p['unpaidDays']);
        // The 26-day ordinary rate (s.60I) is only for overtime, so it stays hidden here.
        $this->assertNull($p['dailyRate']);

        PayslipLine::forceCreate([
            'tenant_id' => $slip->tenant_id, 'payslip_id' => $slip->id, 'name' => 'Overtime 1.5×',
            'type' => 'earning', 'amount' => 100, 'quantity' => 5, 'source' => 'overtime', 'sort_order' => 9,
        ]);
        $p = app(PayslipPdfData::class)->build($slip->fresh()->load(['employee.salaryStructure', 'payrollRun', 'lines']))['particulars'];

        $this->assertSame(115.38, $p['dailyRate']);
        $this->assertSame(14.42, $p['hourlyRate']);
    }

    public function test_my_payroll_screen_mirrors_the_pdf_with_unpaid_leave_and_claims(): void
    {
        $this->finalizedRun(publishNow: true);
        $slip = $this->slipFor($this->staff);
        $deductions = (float) $slip->total_deductions;
        // Basic 3000 stays whole on the earnings side, 100 unpaid sits in deductions, 50 of claims is earned.
        $slip->forceFill([
            'unpaid_days' => 1, 'unpaid_deduction' => 100, 'days_in_month' => 30, 'gross' => 2900,
            'claims_reimbursement' => 50, 'net_pay' => 3000 + 50 - ($deductions + 100),
        ])->save();

        $data = app(PayslipPdfData::class)->build($slip->fresh()->load(['employee.salaryStructure', 'payrollRun', 'lines']));
        $this->assertEqualsWithDelta((float) $slip->net_pay, $data['totalEarnings'] - $data['totalDeductions'], 0.001);

        $html = $this->actingStaff()->get('/app/payroll-my?payslip='.$slip->id)->assertOk()->getContent();

        $this->assertStringContainsString('Unpaid Leave', $html);
        $this->assertStringContainsString('Claim Reimbursement (from Claim)', $html);
        $this->assertStringContainsString('MYR '.number_format($data['totalEarnings'], 2), $html);
        $this->assertStringContainsString('MYR '.number_format($data['totalDeductions'], 2), $html);
        $this->assertStringContainsString('MYR '.number_format((float) $slip->net_pay, 2), $html);
    }

    public function test_acknowledgement_is_rejected_while_the_setting_is_off_and_works_when_on(): void
    {
        $run = $this->finalizedRun(publishNow: true);
        $slip = $this->slipFor($this->staff);

        $this->actingStaff()->post(route('payroll.payslips.acknowledge', $slip))->assertStatus(422);
        $this->assertNull($slip->fresh()->acknowledged_at);
        $this->actingStaff()->get('/app/payroll-my?payslip='.$slip->id)->assertOk()
            ->assertDontSee(route('payroll.payslips.acknowledge', $slip), false);

        app(FeatureManager::class)->setTenant($this->tenant, 'payroll.payslip_acknowledgement', true);

        $this->actingStaff()->get('/app/payroll-my?payslip='.$slip->id)->assertOk()
            ->assertSee(route('payroll.payslips.acknowledge', $slip), false);
        $this->actingStaff()->post(route('payroll.payslips.acknowledge', $slip))->assertSessionHasNoErrors();
        $this->assertNotNull($slip->fresh()->acknowledged_at);

        // The run review names whoever has not pressed it yet.
        $this->actingHr()->get('/app/payroll-payment?tab=payout&run='.$run->id)->assertOk()
            ->assertSee('Not acknowledged yet')->assertSee('Nobody');
    }

    public function test_acknowledgement_needs_a_published_run(): void
    {
        app(FeatureManager::class)->setTenant($this->tenant, 'payroll.payslip_acknowledgement', true);
        $this->finalizedRun();

        $this->actingStaff()->post(route('payroll.payslips.acknowledge', $this->slipFor($this->staff)))->assertStatus(422);
    }
}
