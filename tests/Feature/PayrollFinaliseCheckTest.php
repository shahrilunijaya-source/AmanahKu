<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\FixedTransaction;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OffboardingCase;
use App\Models\OvertimeRequest;
use App\Models\PayrollAbsentDecision;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\FinaliseCheck;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PayrollFinaliseCheckTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-29 09:00'));
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        PayrollItem::seedFor($this->tenant);
        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->worker = $this->employee('Worker', '2020-01-01', 2000);
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);
    }

    private function employee(string $name, string $joined, float $salary): Employee
    {
        $e = Employee::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'staff_id' => 'AC-'.$name, 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => $joined, 'salary' => $salary]);
        // No clock in expected, so a month without attendance has no days to decide; the absent test switches it back.
        $e->forceFill(['payroll_only' => true])->save();
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'basic_salary' => $salary,
            'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG1']);

        return $e;
    }

    private function makeRun(): PayrollRun
    {
        $this->post(route('payroll.runs.create'), ['period' => '2026-12', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();

        return PayrollRun::where('period', '2026-12')->firstOrFail();
    }

    /** @return array<string, array{key: string, en: string, ms: string, names: list<string>, url: string|null}> */
    private function points(PayrollRun $run): array
    {
        return collect(app(FinaliseCheck::class)->forRun($run))->keyBy('key')->all();
    }

    private function unpaidType(): LeaveType
    {
        return LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Unpaid', 'entitlement' => 0, 'is_unpaid' => true]);
    }

    public function test_a_fresh_run_shows_only_the_uncounted_days(): void
    {
        $points = $this->points($this->makeRun());

        $this->assertSame(['uncounted'], array_keys($points));
        $this->assertSame('Hari 29 hingga 31 Dis belum dikira dan tidak akan masuk gaji Januari secara automatik.', $points['uncounted']['ms']);
        $this->assertSame('Days 29 to 31 Dec are not counted yet and do not go into January pay automatically.', $points['uncounted']['en']);
    }

    public function test_after_the_period_nothing_is_outstanding_and_the_panel_is_green(): void
    {
        $run = $this->makeRun();
        $this->travelTo(CarbonImmutable::parse('2027-01-02 09:00'));

        $this->assertSame([], app(FinaliseCheck::class)->forRun($run));
        $this->get('/app/payroll-payment?tab=payout&year=2026&run='.$run->id)->assertOk()
            ->assertSee('Semakan sebelum muktamad')->assertSee('Tiada apa yang tertinggal');
    }

    public function test_claim_approved_after_the_draft_is_listed(): void
    {
        $other = $this->employee('Other', '2020-01-01', 2500);
        $run = $this->makeRun();
        $claim = fn (Employee $e, string $title, string $at) => Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'type' => 'expense',
            'title' => $title, 'amount' => 40, 'status' => 'approved', 'date' => substr($at, 0, 10), 'created_at' => $at]);
        // One person with two claims: the number counts people, and EN says "person".
        $claim($this->worker, 'Taxi', '2026-12-10 10:00');
        $claim($this->worker, 'Parking', '2026-12-11 10:00');
        // Submitted after the cut-off: due next month, not a miss.
        $claim($this->worker, 'Late', '2026-12-27 10:00');

        $point = $this->points($run)['claims_late'];
        $this->assertSame(['Worker'], $point['names']);
        $this->assertSame('1 person has approved claims due this month that are not in this draft. They go into next month, or delete this draft and process it again.', $point['en']);
        $this->assertSame('1 orang ada tuntutan diluluskan yang patut dibayar bulan ini tetapi tiada dalam draf ini. Ia masuk bulan depan, atau padam draf ini dan proses semula.', $point['ms']);

        $claim($other, 'Fuel', '2026-12-12 10:00');
        $this->assertStringStartsWith('2 people have approved claims due this month', $this->points($run)['claims_late']['en']);
    }

    public function test_overtime_and_unpaid_leave_approved_after_calculation_ask_for_a_recalculate(): void
    {
        $run = $this->makeRun();
        OvertimeRequest::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'ot_date' => '2026-12-15',
            'hours' => 4, 'rate_multiplier' => 1.5, 'reason' => 'Backlog', 'status' => 'approved']);
        LeaveRequest::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'leave_type_id' => $this->unpaidType()->id,
            'date_from' => '2026-12-21', 'date_to' => '2026-12-21', 'days' => 1, 'status' => 'approved']);

        $point = $this->points($run)['recalculate'];
        $this->assertSame(['Worker'], $point['names']);
        $this->assertStringContainsString('Buka slip, Simpan & kira semula', $point['ms']);
    }

    public function test_requests_waiting_for_approval_in_the_month(): void
    {
        $run = $this->makeRun();
        LeaveRequest::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'leave_type_id' => $this->unpaidType()->id,
            'date_from' => '2026-12-22', 'date_to' => '2026-12-22', 'days' => 1, 'status' => 'submitted']);
        OvertimeRequest::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'ot_date' => '2026-12-16',
            'hours' => 2, 'rate_multiplier' => 1.5, 'reason' => 'Backlog', 'status' => 'verified']);
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'type' => 'expense',
            'title' => 'Taxi', 'amount' => 40, 'status' => 'submitted', 'date' => '2026-12-10', 'created_at' => '2026-12-10 10:00']);
        // Next month's leave is not this run's business.
        LeaveRequest::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'leave_type_id' => $this->unpaidType()->id,
            'date_from' => '2027-01-05', 'date_to' => '2027-01-05', 'days' => 1, 'status' => 'submitted']);

        $points = $this->points($run);
        foreach (['pending_leave', 'pending_overtime', 'pending_claims'] as $key) {
            $this->assertSame(['Worker'], $points[$key]['names'], $key);
        }
        $this->assertSame('1 person has leave this month still waiting for approval.', $points['pending_leave']['en']);
    }

    public function test_pcb_zero_for_a_joiner_this_year_without_tp3(): void
    {
        $this->employee('Newbie', '2026-06-01', 1800);
        $points = $this->points($this->makeRun());

        // Worker joined in 2020: the Take On reminder is theirs, but this point is for joiners only.
        $this->assertSame(['Newbie'], $points['pcb_zero']['names']);
    }

    public function test_leavers_still_in_the_run(): void
    {
        $other = $this->employee('Other', '2020-01-01', 2500);
        $run = $this->makeRun();
        $this->worker->forceFill(['last_working_day' => '2026-12-20'])->save();
        OffboardingCase::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $other->id, 'status' => 'in_progress', 'last_day' => '2027-01-31']);

        $this->assertSame(['Other', 'Worker'], $this->points($run)['leavers']['names']);
    }

    public function test_staff_missing_from_the_run_and_from_last_month(): void
    {
        $gone = $this->employee('Gone', '2020-01-01', 2500);
        $november = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-11', 'kind' => 'monthly', 'label' => 'November 2026', 'status' => 'finalized']);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $november->id, 'employee_id' => $gone->id]);
        $gone->forceFill(['status' => 'resigned'])->save();
        $run = $this->makeRun();
        $this->employee('Late Joiner', '2026-12-01', 2200);

        $points = $this->points($run);
        $this->assertSame(['Late Joiner'], $points['not_in_run']['names']);
        $this->assertStringEndsWith('Untuk masukkan mereka: padam draf dan proses semula. PCB manual dan angka yang ditindih perlu diisi semula.', $points['not_in_run']['ms']);
        $this->assertSame(['Gone'], $points['missing_since']['names']);
    }

    public function test_panel_shows_open_points_and_opening_it_changes_no_payslip(): void
    {
        $this->employee('Newbie', '2026-06-01', 1800);
        $run = $this->makeRun();
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'type' => 'expense',
            'title' => 'Taxi', 'amount' => 40, 'status' => 'approved', 'date' => '2026-12-10', 'created_at' => '2026-12-10 10:00']);
        $snapshot = fn () => [Payslip::orderBy('id')->get()->map->getAttributes()->all(), PayslipLine::orderBy('id')->get()->map->getAttributes()->all(), $run->fresh()->getAttributes()];
        $before = $snapshot();

        $this->get('/app/payroll-payment?tab=payout&year=2026&run='.$run->id)->assertOk()
            ->assertSee('Semakan sebelum muktamad')->assertSee('Before you finalise')
            ->assertSee('has approved claims due this month')->assertSee('Newbie')->assertDontSee('Tiada apa yang tertinggal');

        $this->assertSame($before, $snapshot());
    }

    public function test_days_without_clock_in_not_decided_when_the_run_pulls_absent_days(): void
    {
        $this->worker->forceFill(['payroll_only' => false])->save();
        for ($d = CarbonImmutable::parse('2026-12-01'); $d->toDateString() <= '2026-12-28'; $d = $d->addDay()) {
            if ($d->isWeekday() && ! in_array($d->toDateString(), ['2026-12-03'], true)) {
                AttendanceRecord::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'date' => $d->toDateString(),
                    'clock_in' => '09:00:00', 'clock_out' => '18:00:00', 'worked_minutes' => 540, 'status' => 'on_time']);
            }
        }
        PayrollAbsentDecision::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'date' => '2026-12-03', 'decision' => 'unpaid', 'remark' => null]);
        $this->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31',
            'pull_absent' => '1', 'absent_days' => [$this->worker->id => ['2026-12-03']]])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->assertSame(['2026-12-03'], Payslip::firstOrFail()->absent_dates);

        $this->assertArrayNotHasKey('absent_open', $this->points($run));

        // Two days later 29 and 30 Dec count, without a clock in and without a decision.
        $this->travelTo(CarbonImmutable::parse('2026-12-31 09:00'));
        $this->assertSame(['Worker'], $this->points($run)['absent_open']['names']);

        foreach (['2026-12-29', '2026-12-30'] as $date) {
            PayrollAbsentDecision::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'date' => $date, 'decision' => 'paid', 'remark' => 'Site visit']);
        }
        $this->assertArrayNotHasKey('absent_open', $this->points($run));
    }

    public function test_a_draft_made_without_a_box_that_has_records_waiting(): void
    {
        $item = PayrollItem::where('code', 'staff-loan')->firstOrFail();
        FixedTransaction::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'payroll_item_id' => $item->id,
            'amount' => 100, 'start_period' => '2026-01', 'prorate' => false]);
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'type' => 'expense',
            'title' => 'Taxi', 'amount' => 40, 'status' => 'approved', 'date' => '2026-12-10', 'created_at' => '2026-12-10 10:00']);
        $this->post(route('payroll.runs.create'), ['period' => '2026-12', 'payment_date' => '2026-12-31',
            'pull_fixed' => '0', 'pull_claims' => '0', 'pull_overtime' => '0', 'pull_unpaid' => '0'])->assertSessionHasNoErrors();

        $points = $this->points(PayrollRun::firstOrFail());

        $this->assertSame(['Worker'], $points['unticked']['names']);
        $this->assertSame('Draf ini dibuat tanpa: Elaun/Potongan bulanan (1 staf), Tuntutan (1 staf). Untuk memasukkannya, padam draf ini dan proses semula dengan kotak ditanda.', $points['unticked']['ms']);
        // Claims not pulled at all are this point, not "approved after the draft".
        $this->assertArrayNotHasKey('claims_late', $points);
    }

    public function test_a_draft_with_every_box_ticked_has_no_unticked_point(): void
    {
        $item = PayrollItem::where('code', 'staff-loan')->firstOrFail();
        FixedTransaction::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'payroll_item_id' => $item->id,
            'amount' => 100, 'start_period' => '2026-01', 'prorate' => false]);

        $this->assertArrayNotHasKey('unticked', $this->points($this->makeRun()));
    }

    public function test_wizard_review_warns_about_unticked_boxes_and_include_all_ticks_the_same_boxes(): void
    {
        $html = $this->get('/app/payroll-process?tab=monthly')->assertOk()->getContent();

        // The line shows only while a source is unticked and its Lihat count is above zero.
        $this->assertStringContainsString('x-show="untickedWaiting().length"', $html);
        $this->assertStringContainsString('filter(([src]) => ! this.pulls[src] && this.pvCount(src) > 0)', $html);
        // "Masukkan semua" sets the same pulls.* the step 1 boxes are bound to (x-model), so the post is the same as ticking by hand.
        $this->assertStringContainsString('@click="tickWaiting()"', $html);
        $this->assertStringContainsString('tickWaiting() { this.untickedWaiting().forEach(w => { this.pulls[w.src] = true; }); }', $html);
        $this->assertStringContainsString('They cannot be added after payroll is processed. Complete their details first.', $html);
        $this->assertStringContainsString('Mereka tidak boleh ditambah selepas gaji diproses. Lengkapkan butiran dahulu.', $html);
        foreach (['fixed', 'claims', 'overtime', 'unpaid', 'absent'] as $src) {
            $this->assertStringContainsString('name="pull_'.$src.'" value="1" x-model="pulls.'.$src.'"', $html);
        }
    }

    public function test_wizard_review_says_switched_off_staff_are_not_paid_and_cannot_be_added_later(): void
    {
        $html = $this->get('/app/payroll-process?tab=monthly')->assertOk()->getContent();

        // Shown while anyone on the list is switched off, gone when all are on; text only, nothing posted.
        $this->assertStringContainsString("x-show=\"kind !== 'final' && selection.filter(id => ! on[id]).length\"", $html);
        $this->assertStringContainsString('staff switched off. They are not paid in this run and cannot be added after payroll is processed.', $html);
        $this->assertStringContainsString('staf dimatikan. Mereka tidak dibayar dalam run ini dan tidak boleh ditambah selepas gaji diproses.', $html);
    }

    /** @return array<string, array{0: string}> */
    public static function leaverSources(): array
    {
        return ['last working day' => ['employee'], 'offboarding case' => ['offboarding']];
    }

    #[DataProvider('leaverSources')]
    public function test_a_leaver_this_month_counts_claims_after_the_cut_off_like_the_pull(string $source): void
    {
        $leave = fn () => $source === 'employee'
            ? $this->worker->forceFill(['last_working_day' => '2026-12-31'])->save()
            : OffboardingCase::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'status' => 'in_progress', 'last_day' => '2026-12-31']);
        $leave();
        $run = $this->makeRun();
        // Submitted after the 25th: due next month for anyone else, but a leaver has no next month.
        $claim = fn (string $status) => Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'type' => 'expense',
            'title' => 'Taxi '.$status, 'amount' => 40, 'status' => $status, 'date' => '2026-12-28', 'created_at' => '2026-12-28 10:00']);
        $claim('approved');
        $claim('submitted');

        $points = $this->points($run);
        $this->assertSame(['Worker'], $points['claims_late_leaver']['names']);
        $this->assertStringContainsString('padam draf ini dan proses semula', $points['claims_late_leaver']['ms']);
        $this->assertArrayNotHasKey('claims_late', $points);
        $this->assertSame(['Worker'], $points['pending_claims']['names']);

        // The same claim under point 9 when the draft was made without claims.
        $this->post(route('payroll.runs.delete', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.runs.create'), ['period' => '2026-12', 'payment_date' => '2026-12-31', 'pull_claims' => '0'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Tuntutan (1 staf)', $this->points(PayrollRun::firstOrFail())['unticked']['ms']);
    }

    public function test_a_finalized_run_has_no_panel(): void
    {
        $run = $this->makeRun();
        $run->forceFill(['status' => 'finalized'])->save();

        $this->get('/app/payroll-payment?tab=payout&year=2026')->assertOk()->assertDontSee('Semakan sebelum muktamad');
    }

    public function test_staff_cannot_open_the_payment_screen(): void
    {
        $this->makeRun();
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $staff->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $this->actingAs($staff)->get('/app/payroll-payment?tab=payout&year=2026')->assertForbidden();
    }
}
