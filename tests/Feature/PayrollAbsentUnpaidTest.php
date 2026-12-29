<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmploymentType;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OffboardingCase;
use App\Models\OvertimeRequest;
use App\Models\PayrollAbsentDecision;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PublicHoliday;
use App\Models\SalaryStructure;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkDayRule;
use App\Services\FeatureManager;
use App\Services\Payroll\AbsentDays;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * "Pull Absent As Unpaid": days with no clock in (LedgerBuilder 'absent'), minus leave and
 * holidays, listed per person in the wizard; only the days HR ticks are cut, through the
 * existing unpaid-day deduction (basic / calendar days).
 */
class PayrollAbsentUnpaidTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00'));
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        PayrollItem::seedFor($this->tenant);
        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->worker = $this->employee('Worker', 3100);
    }

    /** @param  array<string, mixed>  $attributes */
    private function employee(string $name, float $salary = 3100, array $attributes = [], ?Tenant $tenant = null): Employee
    {
        $tid = ($tenant ?? $this->tenant)->id;
        $emp = Employee::create(array_merge([
            'tenant_id' => $tid, 'name' => $name, 'staff_id' => 'AC-'.$name, 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => '2020-01-01', 'salary' => $salary, 'marital_status' => 'single',
        ], $attributes));
        SalaryStructure::forceCreate(['tenant_id' => $tid, 'employee_id' => $emp->id, 'basic_salary' => $salary, 'nationality' => 'citizen',
            'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG'.$emp->id]);

        return $emp;
    }

    private function actingHr(): self
    {
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    /** A clock in on every Monday-to-Friday of December 2026 except $skip. */
    private function clockAllExcept(Employee $employee, array $skip = [], string $last = '2026-12-31'): void
    {
        for ($d = CarbonImmutable::parse('2026-12-01'); $d->toDateString() <= $last; $d = $d->addDay()) {
            if ($d->isWeekday() && ! in_array($d->toDateString(), $skip, true)) {
                $this->clock($employee, $d->toDateString());
            }
        }
    }

    /** @param  array<string, mixed>  $extra */
    private function clock(Employee $employee, string $date, array $extra = []): AttendanceRecord
    {
        return AttendanceRecord::create(array_merge([
            'tenant_id' => $employee->tenant_id, 'employee_id' => $employee->id, 'date' => $date,
            'clock_in' => '09:00:00', 'clock_out' => '18:00:00', 'worked_minutes' => 540, 'status' => 'on_time',
        ], $extra));
    }

    private function leave(Employee $employee, string $from, string $to, string $status = 'approved', bool $unpaid = false, ?string $half = null): LeaveRequest
    {
        $type = LeaveType::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => $unpaid ? 'Cuti Tanpa Gaji' : 'Annual'], ['entitlement' => $unpaid ? 0 : 14, 'is_unpaid' => $unpaid]);

        return LeaveRequest::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id,
            'date_from' => $from, 'date_to' => $to, 'days' => $half ? 0.5 : 1, 'half_day_period' => $half, 'status' => $status]);
    }

    /** @return list<string> */
    private function candidateDates(Employee $employee, string $period = '2026-12'): array
    {
        $this->actingHr();
        $person = collect($this->getJson(route('payroll.absent-days', ['period' => $period, 'kind' => 'monthly']))->assertOk()->json('people'))
            ->firstWhere('id', $employee->id);

        return collect($person['days'] ?? [])->pluck('date')->all();
    }

    /**
     * HR's decisions as the wizard saves them: the posted days Unpaid, every other listed day Paid,
     * so a run can go ahead (every listed day needs a decision since SPEC-20261229-absent-remark).
     *
     * @param  array<int|string, list<string>>  $absentDays
     */
    private function decide(array $absentDays, string $period = '2026-12'): void
    {
        foreach (app(AbsentDays::class)->candidates(Employee::all(), $period) as $id => $c) {
            foreach ($c['days'] as $d) {
                PayrollAbsentDecision::query()->where('employee_id', $id)->whereDate('date', $d['date'])->delete();
                PayrollAbsentDecision::forceCreate(['tenant_id' => Employee::find($id)->tenant_id, 'employee_id' => $id, 'date' => $d['date'], 'decision' => 'paid', 'remark' => 'Test']);
            }
        }
        foreach ($absentDays as $id => $dates) {
            foreach ($dates as $date) {
                PayrollAbsentDecision::query()->where('employee_id', (int) $id)->whereDate('date', $date)->delete();
                PayrollAbsentDecision::forceCreate(['tenant_id' => Employee::find($id)->tenant_id ?? $this->tenant->id, 'employee_id' => (int) $id, 'date' => $date, 'decision' => 'unpaid']);
            }
        }
    }

    /** @param  array<string, mixed>  $extra */
    private function createRun(array $absentDays = [], bool $tick = true, array $extra = []): TestResponse
    {
        if ($tick) {
            $this->decide($absentDays, $extra['period'] ?? '2026-12');
        }

        return $this->actingHr()->post(route('payroll.runs.create'), array_merge([
            'period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31',
            'absent_days' => $absentDays,
        ], $tick ? ['pull_absent' => '1'] : [], $extra));
    }

    private function slip(?Employee $employee = null): Payslip
    {
        return Payslip::where('employee_id', ($employee ?? $this->worker)->id)->latest('id')->firstOrFail();
    }

    // ── Which days are listed (rules 1, 2, 11, 12) ─────────────────────

    public function test_only_working_days_without_any_clock_in_are_listed(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11']);
        // Late, half day and a missing clock out are not absent.
        $this->clock($this->worker, '2026-12-08', ['status' => 'late']);
        $this->clock($this->worker, '2026-12-09', ['clock_out' => '11:00:00', 'worked_minutes' => 120]);
        $this->clock($this->worker, '2026-12-10', ['clock_out' => null, 'worked_minutes' => null]);
        // Approved leave of any kind (here a half day) and a public holiday are not absent either.
        $this->leave($this->worker, '2026-12-11', '2026-12-11', half: 'AM');
        $this->clockAllExcept($this->employee('Other'), []);

        $this->assertSame(['2026-12-03', '2026-12-17'], $this->candidateDates($this->worker));
    }

    public function test_holidays_weekends_leave_and_unpaid_leave_are_never_listed(): void
    {
        // Nobody clocked in at all; weekends never count.
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Christmas', 'date' => '2026-12-25']);
        // A holiday for one state only still keeps the day out (when in doubt, do not cut).
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'State day', 'date' => '2026-12-11', 'state' => 'Selangor']);
        $this->leave($this->worker, '2026-12-01', '2026-12-02', unpaid: true);
        $this->leave($this->worker, '2026-12-07', '2026-12-07');

        $dates = $this->candidateDates($this->worker);

        foreach (['2026-12-25', '2026-12-11', '2026-12-01', '2026-12-02', '2026-12-07', '2026-12-05', '2026-12-06'] as $never) {
            $this->assertNotContains($never, $dates);
        }
        $this->assertContains('2026-12-03', $dates);
        $this->assertCount(23 - 5, $dates);
    }

    public function test_leave_waiting_for_a_decision_is_listed_but_cannot_be_cut(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-08', '2026-12-09']);
        $this->leave($this->worker, '2026-12-09', '2026-12-09', 'submitted');
        $this->actingHr();

        $days = $this->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->json('people.0.days');
        $this->assertSame([['date' => '2026-12-08', 'pending' => false], ['date' => '2026-12-09', 'pending' => true]], $days);

        $this->createRun([$this->worker->id => ['2026-12-08', '2026-12-09']])->assertSessionHas('ok', fn (string $m) => str_contains($m, 'Not cut') && str_contains($m, '2026-12-09'));
        $this->assertSame(['2026-12-08'], $this->slip()->absent_dates);
    }

    public function test_joined_mid_month_today_and_later_are_not_listed_and_the_open_month_says_so(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:00'));
        $newcomer = $this->employee('Newcomer', 3100, ['joined_at' => '2026-12-09']);
        $this->actingHr();

        $response = $this->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->assertOk();
        $person = collect($response->json('people'))->firstWhere('id', $newcomer->id);

        // 9 to 15 Dec: 9, 10, 11, 14, 15. Not the 16th (today), nothing after.
        $this->assertSame(['2026-12-09', '2026-12-10', '2026-12-11', '2026-12-14', '2026-12-15'], collect($person['days'])->pluck('date')->all());
        $this->assertSame('2026-12-15', $response->json('until'));
        $this->assertTrue($person['no_clock']);
    }

    public function test_a_finished_month_has_no_until_line_and_someone_who_clocked_once_is_not_flagged(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03']);
        $this->actingHr();

        $response = $this->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->assertOk();
        $this->assertNull($response->json('until'));
        $this->assertFalse($response->json('people.0.no_clock'));
    }

    public function test_clock_exempt_and_payroll_only_staff_are_never_listed(): void
    {
        $freelance = $this->employee('Freelance', 3100, ['employment_type_id' => EmploymentType::create(['tenant_id' => $this->tenant->id, 'name' => 'Freelance', 'clock_exempt' => true])->id]);
        $payrollOnly = $this->employee('Director', 3100, ['payroll_only' => true]);

        $this->assertSame([], $this->candidateDates($freelance));
        $this->assertSame([], $this->candidateDates($payrollOnly));
        $this->assertNotSame([], $this->candidateDates($this->worker));
    }

    public function test_a_full_replacement_saturday_counts(): void
    {
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id, 'weeks' => [1], 'month' => '2026-12', 'counts' => WorkDayRule::FULL]);
        $this->clockAllExcept($this->worker, []);

        $this->assertSame(['2026-12-05'], $this->candidateDates($this->worker));
    }

    public function test_a_half_day_saturday_is_not_listed_so_it_is_never_cut_as_a_whole_day(): void
    {
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id, 'weeks' => [1], 'month' => '2026-12', 'counts' => WorkDayRule::HALF]);
        $this->clockAllExcept($this->worker, []);

        $this->assertSame([], $this->candidateDates($this->worker));
    }

    // ── Confirming on submit (rules 3 to 7) ─────────────────────────────

    public function test_worked_example_two_confirmed_days_cut_rm_200_from_a_3100_basic_in_december(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);

        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17']])->assertSessionHasNoErrors();

        $slip = $this->slip();
        $this->assertSame(['2026-12-03', '2026-12-17'], $slip->absent_dates);
        $this->assertEqualsWithDelta(2.0, $slip->pulled_unpaid_days, 0.001);
        $this->assertEqualsWithDelta(2.0, (float) $slip->unpaid_days, 0.001);
        // 3,100 / 31 calendar days x 2 = 200.00, through the existing deduction (EPF etc. follow it).
        $this->assertEqualsWithDelta(200.00, (float) $slip->unpaid_deduction, 0.001);
        $this->assertTrue(PayrollRun::firstOrFail()->pull_options['absent']);
        $audit = AuditLog::where('action', 'Confirmed days without clock in as unpaid')->firstOrFail();
        $this->assertSame($this->hr->id, $audit->user_id);
        $this->assertStringContainsString('2 days for 1 staff', $audit->target);
    }

    public function test_the_cut_changes_statutory_deductions_like_any_unpaid_day(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);
        $this->createRun([$this->worker->id => []])->assertSessionHasNoErrors();
        $without = $this->slip();
        PayrollRun::firstOrFail()->payslips()->each(fn ($p) => $p->lines()->delete());
        PayrollRun::query()->each(function (PayrollRun $r) {
            $r->payslips()->delete();
            $r->delete();
        });

        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17']])->assertSessionHasNoErrors();
        $with = $this->slip();

        $this->assertLessThan((float) $without->epf_employee, (float) $with->epf_employee);
        $this->assertEqualsWithDelta(200.00, (float) $with->unpaid_deduction, 0.001);
        // Net drops by the RM 200 cut less the lower EPF/SOCSO/EIS on it.
        $drop = (float) $without->net_pay - (float) $with->net_pay;
        $this->assertGreaterThan(150, $drop);
        $this->assertLessThan(200, $drop);
    }

    public function test_unticked_days_are_never_cut(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);

        $this->createRun()->assertSessionHasNoErrors();

        $this->assertNull($this->slip()->absent_dates);
        $this->assertEqualsWithDelta(0.0, (float) $this->slip()->unpaid_deduction, 0.001);
        $this->assertSame(0, AuditLog::where('action', 'Confirmed days without clock in as unpaid')->count());
    }

    public function test_without_the_tick_posted_days_are_ignored_and_the_run_stores_no_absent_choice(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03']);

        $this->createRun([$this->worker->id => ['2026-12-03']], tick: false)->assertSessionHasNoErrors();

        $run = PayrollRun::firstOrFail();
        $this->assertArrayNotHasKey('absent', $run->pull_options);
        $this->assertNull($this->slip()->absent_dates);
        $this->assertEqualsWithDelta(0.0, (float) $this->slip()->unpaid_days, 0.001);
    }

    public function test_a_day_that_got_a_clock_in_since_the_screen_loaded_is_not_cut_and_hr_is_told(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);
        $this->clock($this->worker, '2026-12-17');

        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17']])
            ->assertSessionHas('ok', fn (string $m) => str_contains($m, 'Not cut, no longer a day without clock in: Worker: 2026-12-17'));

        $this->assertSame(['2026-12-03'], $this->slip()->absent_dates);
    }

    public function test_days_for_someone_outside_the_run_or_another_company_are_refused(): void
    {
        $left = $this->employee('LeftOut');
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $stranger = $this->employee('Stranger', 3100, [], $other);

        $this->createRun([$left->id => ['2026-12-03']], extra: ['include_employee_ids' => [$this->worker->id]])->assertSessionHasErrors('absent_days');
        $this->createRun([$stranger->id => ['2026-12-03']])->assertSessionHasErrors('absent_days');

        $this->assertSame(0, PayrollRun::count());
    }

    public function test_bonus_and_mid_month_runs_ignore_the_tick(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03']);

        $this->createRun([$this->worker->id => ['2026-12-03']], extra: ['kind' => 'mid_month', 'mid_month_basis' => 'cutoff', 'mid_month_value' => 15])->assertSessionHasNoErrors();

        $run = PayrollRun::firstOrFail();
        $this->assertArrayNotHasKey('absent', $run->pull_options);
        $this->assertNull($this->slip()->absent_dates);
        $this->actingHr()->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'bonus']))->assertStatus(422);
    }

    public function test_a_role_without_payroll_rights_can_neither_list_nor_cut(): void
    {
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $staff->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        $this->actingAs($staff)->withSession(['current_tenant' => $this->tenant->id]);

        $this->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->assertForbidden();
        $this->post(route('payroll.runs.create'), ['period' => '2026-12', 'pull_absent' => '1', 'absent_days' => [$this->worker->id => ['2026-12-03']]])->assertForbidden();
    }

    // ── Once only (rule 6) ──────────────────────────────────────────────

    public function test_a_day_cut_in_one_run_is_never_listed_or_cut_again(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03']);
        $this->createRun([$this->worker->id => ['2026-12-03']])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();

        // Another run (here: as seen from anywhere but this run) no longer offers the day.
        $this->assertSame([], app(AbsentDays::class)->candidates(collect([$this->worker]), '2026-12'));
        $this->assertSame(['2026-12-03'], collect(app(AbsentDays::class)->candidates(collect([$this->worker]), '2026-12', $run->id)[$this->worker->id]['days'])->pluck('date')->all());
    }

    public function test_a_retried_submit_does_not_cut_the_day_twice(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03']);

        $this->createRun([$this->worker->id => ['2026-12-03']])->assertSessionHasNoErrors();
        $this->createRun([$this->worker->id => ['2026-12-03']])->assertSessionHasErrors();

        $this->assertSame(1, PayrollRun::count());
        $this->assertSame(1, Payslip::where('employee_id', $this->worker->id)->count());
    }

    public function test_a_leaver_final_pay_only_lists_days_up_to_the_last_working_day(): void
    {
        $leaver = $this->employee('Leaver', 3100, ['last_working_day' => '2026-12-10']);
        $this->clockAllExcept($leaver, ['2026-12-08', '2026-12-14'], '2026-12-10');
        $this->actingHr();

        $days = $this->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id]))->json('people.0.days');
        $this->assertSame([['date' => '2026-12-08', 'pending' => false]], $days);

        $this->decide([$leaver->id => ['2026-12-08']]);
        $this->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id, 'pull_absent' => '1',
            'absent_days' => [$leaver->id => ['2026-12-08', '2026-12-14']]])->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-08'], $this->slip($leaver)->absent_dates);
    }

    // ── Recalculation, delete, unlock (rules 7 to 9) ────────────────────

    public function test_recalculating_a_draft_keeps_the_days_and_drops_one_with_leave_approved_since(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);
        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17']])->assertSessionHasNoErrors();
        $slip = $this->slip();

        $this->actingHr()->post("/app/payroll/payslips/{$slip->id}", [])->assertRedirect();
        $this->assertSame(['2026-12-03', '2026-12-17'], $slip->fresh()->absent_dates);
        $this->assertEqualsWithDelta(200.00, (float) $slip->fresh()->unpaid_deduction, 0.001);

        $this->leave($this->worker, '2026-12-17', '2026-12-17');
        $this->actingHr()->post("/app/payroll/payslips/{$slip->id}", [])
            ->assertSessionHas('ok', fn (string $m) => str_contains($m, 'No longer cut') && str_contains($m, '2026-12-17'));

        $slip->refresh();
        $this->assertSame(['2026-12-03'], $slip->absent_dates);
        $this->assertEqualsWithDelta(100.00, (float) $slip->unpaid_deduction, 0.001);
    }

    public function test_an_hr_override_of_unpaid_days_still_wins(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);
        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17']])->assertSessionHasNoErrors();
        $slip = $this->slip();

        $this->actingHr()->post("/app/payroll/payslips/{$slip->id}", ['unpaid_days' => 1])->assertRedirect();

        $slip->refresh();
        $this->assertEqualsWithDelta(1.0, (float) $slip->unpaid_days, 0.001);
        $this->assertEqualsWithDelta(100.00, (float) $slip->unpaid_deduction, 0.001);
        $this->assertSame(['2026-12-03', '2026-12-17'], $slip->absent_dates);
    }

    public function test_an_old_payslip_without_confirmed_days_recalculates_unchanged(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03']);
        $this->leave($this->worker, '2026-12-03', '2026-12-03', unpaid: true);
        $this->createRun(tick: false)->assertSessionHasNoErrors();
        $slip = $this->slip();
        $before = $slip->only(['unpaid_days', 'pulled_unpaid_days', 'unpaid_deduction', 'net_pay']);

        $this->actingHr()->post("/app/payroll/payslips/{$slip->id}", [])->assertRedirect();

        $slip->refresh();
        $this->assertSame($before, $slip->only(['unpaid_days', 'pulled_unpaid_days', 'unpaid_deduction', 'net_pay']));
        $this->assertNull($slip->absent_dates);
    }

    public function test_deleting_the_run_releases_its_days(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03']);
        $this->createRun([$this->worker->id => ['2026-12-03']])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();

        $this->actingHr()->post("/app/payroll/runs/{$run->id}/delete")->assertRedirect();

        $this->assertSame(['2026-12-03'], $this->candidateDates($this->worker));
    }

    public function test_a_finalized_payslip_does_not_change_when_leave_is_approved_later_and_unlocking_rechecks_its_days(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);
        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17']])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->actingHr()->post("/app/payroll/runs/{$run->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame('finalized', $run->fresh()->status);

        $this->leave($this->worker, '2026-12-17', '2026-12-17');
        $this->assertSame(['2026-12-03', '2026-12-17'], $this->slip()->absent_dates);
        $this->assertEqualsWithDelta(200.00, (float) $this->slip()->unpaid_deduction, 0.001);

        $this->actingHr()->post("/app/payroll/runs/{$run->id}/unlock", ['reason' => 'Leave approved late'])->assertRedirect();
        $this->actingHr()->post("/app/payroll/payslips/{$this->slip()->id}", [])->assertRedirect();
        $this->assertSame(['2026-12-03'], $this->slip()->absent_dates);
    }

    // ── Finalize checks the confirmed days again (fix 1) ─────────────────

    private function finalize(PayrollRun $run, array $extra = []): TestResponse
    {
        return $this->actingHr()->post(route('payroll.runs.finalize', $run), $extra + ['payment_date' => '2026-12-31']);
    }

    private function runWithTwoDays(): PayrollRun
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);
        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17']])->assertSessionHasNoErrors();

        return PayrollRun::firstOrFail();
    }

    public function test_finalize_refuses_when_leave_was_approved_for_a_confirmed_day_and_changes_nothing(): void
    {
        $run = $this->runWithTwoDays();
        $this->leave($this->worker, '2026-12-17', '2026-12-17');

        $this->finalize($run)->assertSessionHasErrors('absent_stale')
            ->assertSessionHas('absentStale', fn (array $s) => $s[$run->id][$this->slip()->id]['dates'] === ['2026-12-17' => ['Leave approved for 17 Dec', 'Cuti diluluskan untuk 17 Dis']]);

        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame(['2026-12-03', '2026-12-17'], $this->slip()->absent_dates);
        $this->assertEqualsWithDelta(200.00, (float) $this->slip()->unpaid_deduction, 0.001);
        $this->assertSame(0, AuditLog::where('action', 'Finalized payroll run')->count());
    }

    public function test_recalculating_these_payslips_drops_the_date_then_finalize_cuts_rm_100(): void
    {
        $run = $this->runWithTwoDays();
        $this->leave($this->worker, '2026-12-17', '2026-12-17');

        $this->actingHr()->post(route('payroll.runs.recheck-absent', $run))->assertSessionHas('ok', fn (string $m) => str_contains($m, 'Worker: 2026-12-17'));

        $this->assertSame(['2026-12-03'], $this->slip()->absent_dates);
        $this->assertEqualsWithDelta(100.00, (float) $this->slip()->unpaid_deduction, 0.001);
        $this->assertStringContainsString('Worker: 2026-12-17', AuditLog::where('action', 'Recalculated payslips for days no longer without clock in')->firstOrFail()->target);
        $this->finalize($run)->assertSessionHasNoErrors();
        $this->assertSame('finalized', $run->fresh()->status);
        $this->assertEqualsWithDelta(100.00, (float) $this->slip()->unpaid_deduction, 0.001);
    }

    public function test_finalize_after_unlock_checks_the_days_again(): void
    {
        $run = $this->runWithTwoDays();
        $this->finalize($run)->assertSessionHasNoErrors();
        $this->leave($this->worker, '2026-12-17', '2026-12-17');
        $this->actingHr()->post("/app/payroll/runs/{$run->id}/unlock", ['reason' => 'Leave approved late'])->assertRedirect();

        $this->finalize($run)->assertSessionHasErrors('absent_stale');

        $this->assertSame('draft', $run->fresh()->status);
        $this->assertEqualsWithDelta(200.00, (float) $this->slip()->unpaid_deduction, 0.001);
    }

    public function test_a_clock_in_recorded_later_blocks_finalize_with_its_own_reason(): void
    {
        $run = $this->runWithTwoDays();
        $this->clock($this->worker, '2026-12-17');

        $this->finalize($run)->assertSessionHas('absentStale', fn (array $s) => $s[$run->id][$this->slip()->id]['dates'] === ['2026-12-17' => ['Clocked in on 17 Dec', 'Ada clock in pada 17 Dis']]);
        $this->assertSame('draft', $run->fresh()->status);
    }

    public function test_leave_approved_then_cancelled_before_finalize_keeps_the_day_cut(): void
    {
        $run = $this->runWithTwoDays();
        $this->leave($this->worker, '2026-12-17', '2026-12-17')->forceFill(['status' => 'cancelled'])->save();

        $this->finalize($run)->assertSessionHasNoErrors();

        $this->assertSame('finalized', $run->fresh()->status);
        $this->assertSame(['2026-12-03', '2026-12-17'], $this->slip()->absent_dates);
        $this->assertEqualsWithDelta(200.00, (float) $this->slip()->unpaid_deduction, 0.001);
    }

    public function test_publish_now_at_finalize_publishes_nothing_when_refused(): void
    {
        $run = $this->runWithTwoDays();
        $this->leave($this->worker, '2026-12-17', '2026-12-17');

        $this->finalize($run, ['publish_now' => '1'])->assertSessionHasErrors('absent_stale');

        $this->assertNull($run->fresh()->published_at);
        $this->assertSame('draft', $run->fresh()->status);
    }

    public function test_with_two_people_only_the_affected_payslip_is_recalculated(): void
    {
        $other = $this->employee('Other');
        $this->clockAllExcept($other, ['2026-12-08']);
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);
        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17'], $other->id => ['2026-12-08']])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->leave($this->worker, '2026-12-17', '2026-12-17');
        $otherBefore = $this->slip($other)->only(['absent_dates', 'unpaid_deduction', 'net_pay']);

        $this->finalize($run)->assertSessionHas('absentStale', fn (array $s) => array_column($s[$run->id], 'name') === ['Worker']);
        $this->actingHr()->post(route('payroll.runs.recheck-absent', $run))->assertRedirect();

        $this->assertSame($otherBefore, $this->slip($other)->only(['absent_dates', 'unpaid_deduction', 'net_pay']));
        $this->assertSame(0, AuditLog::where('action', 'Updated payslip')->where('target', 'like', 'Other%')->count());
        $this->assertSame(1, AuditLog::where('action', 'Updated payslip')->where('target', 'like', 'Worker%')->count());
        $this->assertSame(['2026-12-03'], $this->slip()->absent_dates);
        $this->finalize($run)->assertSessionHasNoErrors();
    }

    public function test_final_pay_is_checked_again_at_finalize(): void
    {
        $leaver = $this->employee('Leaver', 3100, ['last_working_day' => '2026-12-10']);
        $this->clockAllExcept($leaver, ['2026-12-08'], '2026-12-10');
        $this->decide([$leaver->id => ['2026-12-08']]);
        $this->actingHr()->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id, 'payment_date' => '2026-12-10',
            'pull_absent' => '1', 'absent_days' => [$leaver->id => ['2026-12-08']]])->assertSessionHasNoErrors();
        $run = PayrollRun::where('kind', 'final')->firstOrFail();
        $this->leave($leaver, '2026-12-08', '2026-12-08');

        $this->actingHr()->post(route('payroll.runs.finalize', $run), ['payment_date' => '2026-12-10'])->assertSessionHasErrors('absent_stale');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertNull($leaver->fresh()->final_pay_run_id);
    }

    public function test_recalculate_keeps_hr_overrides_and_works_on_a_locked_payslip_in_an_approved_run(): void
    {
        app(FeatureManager::class)->setTenant($this->tenant, 'payroll.four_eyes', true);
        $run = $this->runWithTwoDays();
        $slip = $this->slip();
        $this->actingHr()->post("/app/payroll/payslips/{$slip->id}", ['overtime_hours' => 4, 'overtime_multiplier' => 2, 'bonus' => 150, 'pcb_override' => 12.5])->assertRedirect();
        $this->actingHr()->post(route('payroll.payslips.lock', $slip))->assertRedirect();
        $this->actingHr()->post(route('payroll.runs.approve', $run))->assertRedirect();
        $this->leave($this->worker, '2026-12-17', '2026-12-17');

        $this->actingHr()->post(route('payroll.runs.recheck-absent', $run))->assertSessionHasNoErrors();

        $slip->refresh();
        $this->assertSame(['2026-12-03'], $slip->absent_dates);
        $this->assertEqualsWithDelta(100.00, (float) $slip->unpaid_deduction, 0.001);
        $this->assertTrue((bool) $slip->overtime_overridden);
        $this->assertEqualsWithDelta(4.0, (float) $slip->overtime_hours, 0.001);
        $this->assertEqualsWithDelta(2.0, (float) $slip->overtime_multiplier, 0.001);
        $this->assertEqualsWithDelta(150.0, (float) $slip->bonus, 0.001);
        $this->assertEqualsWithDelta(12.5, (float) $slip->pcb_override, 0.001);
        $this->assertNotNull($slip->locked_at);
        // Existing rule for edits after approval: the approval stays, no second approval needed.
        $this->assertSame('approved', $run->fresh()->status);
        $this->finalize($run)->assertSessionHasNoErrors();
        $this->assertSame('finalized', $run->fresh()->status);
    }

    public function test_recalculate_ignores_anything_smuggled_in_the_query_string_on_a_locked_payslip(): void
    {
        $run = $this->runWithTwoDays();
        $slip = $this->slip();
        $this->actingHr()->post(route('payroll.payslips.lock', $slip))->assertRedirect();
        $before = $slip->fresh()->only(['basic', 'bonus', 'pcb_override', 'epf_employee_override']);
        $this->leave($this->worker, '2026-12-17', '2026-12-17');

        $this->actingHr()->post(route('payroll.runs.recheck-absent', $run).'?basic=9999&bonus=500&pcb_override=1&epf_employee_override=1&tx_known_ids[]=0')->assertRedirect();

        $slip->refresh();
        $this->assertSame($before, $slip->only(['basic', 'bonus', 'pcb_override', 'epf_employee_override']));
        $this->assertSame(['2026-12-03'], $slip->absent_dates);
        $this->assertEqualsWithDelta(100.00, (float) $slip->unpaid_deduction, 0.001);
        $this->assertNotNull($slip->locked_at);
        $this->assertStringNotContainsString('RM', AuditLog::where('action', 'Recalculated payslips for days no longer without clock in')->firstOrFail()->target);
    }

    public function test_recalculate_does_not_pull_overtime_approved_since(): void
    {
        $run = $this->runWithTwoDays();
        OvertimeRequest::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'ot_date' => '2026-12-15',
            'hours' => 4, 'rate_multiplier' => 1.5, 'reason' => 'Backlog', 'status' => 'approved']);
        $this->leave($this->worker, '2026-12-17', '2026-12-17');

        $this->actingHr()->post(route('payroll.runs.recheck-absent', $run))->assertRedirect();

        $this->assertEqualsWithDelta(0.0, (float) $this->slip()->overtime_amount, 0.001);
        $this->assertNull($this->slip()->overtime_request_ids);
    }

    public function test_finalize_uses_the_offboarding_last_day_for_a_final_run(): void
    {
        $leaver = $this->employee('Leaver');
        $case = OffboardingCase::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $leaver->id, 'reason' => 'resignation',
            'last_day' => '2026-12-10', 'status' => 'in_progress']);
        $this->clockAllExcept($leaver, ['2026-12-08'], '2026-12-10');
        $this->decide([$leaver->id => ['2026-12-08']]);
        $this->actingHr()->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $leaver->id, 'payment_date' => '2026-12-10',
            'pull_absent' => '1', 'absent_days' => [$leaver->id => ['2026-12-08']]])->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-08'], $this->slip($leaver)->absent_dates);
        $run = PayrollRun::where('kind', 'final')->firstOrFail();
        // The last day moves earlier: 8 Dec is now after it and must not be cut.
        $case->forceFill(['last_day' => '2026-12-07'])->save();

        $this->actingHr()->post(route('payroll.runs.finalize', $run), ['payment_date' => '2026-12-10'])->assertSessionHasErrors('absent_stale');
        $this->assertSame('draft', $run->fresh()->status);
    }

    // ── Fix 2: unpaid leave approved for a confirmed day moves the day to that leave ──

    private function recheck(PayrollRun $run): TestResponse
    {
        return $this->actingHr()->post(route('payroll.runs.recheck-absent', $run));
    }

    /** @return array<string, mixed> */
    private function money(): array
    {
        $slip = $this->slip();

        return ['unpaid_days' => (float) $slip->unpaid_days, 'pulled' => $slip->pulled_unpaid_days, 'deduction' => (float) $slip->unpaid_deduction,
            'net' => (float) $slip->net_pay, 'absent' => $slip->absent_dates, 'leave' => $slip->unpaid_leave_request_ids];
    }

    /** A normal open-and-save of the payslip gives the same figures as the recheck did. */
    private function assertSameAsANormalSave(): void
    {
        $after = $this->money();
        $this->actingHr()->post("/app/payroll/payslips/{$this->slip()->id}", ['unpaid_days' => $this->slip()->unpaid_days_overridden ? $this->slip()->unpaid_days : ''])->assertRedirect();
        $this->assertSame($after, $this->money());
    }

    public function test_unpaid_leave_approved_for_one_of_two_confirmed_days_is_pulled_and_the_day_still_cut_through_finalize_unlock_finalize(): void
    {
        $run = $this->runWithTwoDays();
        $leave = $this->leave($this->worker, '2026-12-17', '2026-12-17', unpaid: true);

        $this->finalize($run)->assertSessionHasErrors('absent_stale');
        $this->recheck($run)->assertSessionHasNoErrors();

        $this->assertSame(['unpaid_days' => 2.0, 'pulled' => 2.0, 'deduction' => 200.0], array_intersect_key($this->money(), array_flip(['unpaid_days', 'pulled', 'deduction'])));
        $this->assertSame(['2026-12-03'], $this->slip()->absent_dates);
        $this->assertSame([$leave->id], $this->slip()->unpaid_leave_request_ids);
        $this->assertSameAsANormalSave();

        $this->finalize($run)->assertSessionHasNoErrors();
        $this->assertNotNull($leave->fresh()->paid_at);
        $this->actingHr()->post("/app/payroll/runs/{$run->id}/unlock", ['reason' => 'Check'])->assertRedirect();
        $this->finalize($run)->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(200.00, (float) $this->slip()->unpaid_deduction, 0.001);
        $this->assertNotNull($leave->fresh()->paid_at);
    }

    public function test_unpaid_leave_covering_more_days_than_confirmed_counts_each_day_once(): void
    {
        $run = $this->runWithTwoDays();
        // 16 to 18 Dec: 16 and 18 were worked (clocked in), 17 was confirmed absent. The normal pull counts the request's 3 days.
        $leave = $this->leave($this->worker, '2026-12-16', '2026-12-18', unpaid: true);
        $leave->forceFill(['days' => 3])->save();

        $this->recheck($run)->assertSessionHasNoErrors();

        // 3 Dec absent + the 3-day leave = 4, never 5 (17 Dec is not counted twice).
        $this->assertEqualsWithDelta(4.0, (float) $this->slip()->unpaid_days, 0.001);
        $this->assertEqualsWithDelta(400.00, (float) $this->slip()->unpaid_deduction, 0.001);
        $this->assertSameAsANormalSave();
    }

    public function test_half_day_paid_leave_on_a_confirmed_day_drops_it_without_any_unpaid_pull(): void
    {
        $run = $this->runWithTwoDays();
        $this->leave($this->worker, '2026-12-17', '2026-12-17', half: 'AM');

        $this->recheck($run)->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(1.0, (float) $this->slip()->unpaid_days, 0.001);
        $this->assertNull($this->slip()->unpaid_leave_request_ids);
        $this->assertSameAsANormalSave();
    }

    public function test_half_day_unpaid_leave_on_a_full_absent_day_cuts_what_the_leave_says(): void
    {
        $run = $this->runWithTwoDays();
        $this->leave($this->worker, '2026-12-17', '2026-12-17', unpaid: true, half: 'PM');

        $this->recheck($run)->assertSessionHasNoErrors();

        // As a normal save: approved leave of any kind ends the absent day, the leave itself counts 0.5.
        $this->assertEqualsWithDelta(1.5, (float) $this->slip()->unpaid_days, 0.001);
        $this->assertEqualsWithDelta(150.00, (float) $this->slip()->unpaid_deduction, 0.001);
        $this->assertSameAsANormalSave();
    }

    public function test_unpaid_leave_is_pulled_on_a_locked_payslip_and_unrelated_leave_stays_out(): void
    {
        $run = $this->runWithTwoDays();
        $this->actingHr()->post(route('payroll.payslips.lock', $this->slip()))->assertRedirect();
        $this->leave($this->worker, '2026-12-17', '2026-12-17', unpaid: true);
        $unrelated = $this->leave($this->worker, '2026-12-22', '2026-12-22', unpaid: true);

        $this->recheck($run)->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(2.0, (float) $this->slip()->unpaid_days, 0.001);
        $this->assertNotContains($unrelated->id, $this->slip()->unpaid_leave_request_ids);
        $this->assertNotNull($this->slip()->locked_at);
    }

    public function test_unpaid_leave_held_by_another_payslip_is_not_pulled_twice(): void
    {
        $other = $this->employee('Holder');
        $this->clockAllExcept($other);
        $run = $this->runWithTwoDays();
        $leave = $this->leave($this->worker, '2026-12-17', '2026-12-17', unpaid: true);
        // Another payslip already reserves the request (as a parallel run would).
        $this->slip($other)->forceFill(['unpaid_leave_request_ids' => [$leave->id]])->save();

        $this->recheck($run)->assertSessionHasNoErrors();

        $this->assertNull($this->slip()->unpaid_leave_request_ids);
        $this->assertSame(['2026-12-03'], $this->slip()->absent_dates);
        $this->assertEqualsWithDelta(1.0, (float) $this->slip()->unpaid_days, 0.001);
    }

    public function test_an_hr_override_of_unpaid_days_still_wins_when_unpaid_leave_is_pulled(): void
    {
        $run = $this->runWithTwoDays();
        $this->actingHr()->post("/app/payroll/payslips/{$this->slip()->id}", ['unpaid_days' => 5])->assertRedirect();
        $leave = $this->leave($this->worker, '2026-12-17', '2026-12-17', unpaid: true);

        $this->recheck($run)->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(5.0, (float) $this->slip()->unpaid_days, 0.001);
        $this->assertSame([$leave->id], $this->slip()->unpaid_leave_request_ids);
        $this->assertSame(['2026-12-03'], $this->slip()->absent_dates);
        $this->finalize($run)->assertSessionHasNoErrors();
        $this->actingHr()->post("/app/payroll/runs/{$run->id}/unlock", ['reason' => 'Check'])->assertRedirect();
        $this->finalize($run)->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(500.00, (float) $this->slip()->unpaid_deduction, 0.001);
    }

    public function test_the_refusal_and_the_recheck_land_on_the_run_s_year_in_january(): void
    {
        // setUp travels to 4 Jan 2027; the run is December 2026.
        $run = $this->runWithTwoDays();
        $this->leave($this->worker, '2026-12-17', '2026-12-17');
        $payout = route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => '2026', 'run' => $run->id]);

        $this->finalize($run)->assertRedirect($payout);
        $this->recheck($run)->assertRedirect($payout);
        $this->finalize($run)->assertRedirect($payout);
    }

    // ── Fix 3 ─────────────────────────────────────────────────────────

    private function runWithoutUnpaidPull(): PayrollRun
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17']);
        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17']], extra: ['pull_unpaid' => '0'])->assertSessionHasNoErrors();

        return PayrollRun::firstOrFail();
    }

    public function test_unpaid_leave_in_a_run_that_does_not_pull_it_tells_hr_to_type_the_days(): void
    {
        $run = $this->runWithoutUnpaidPull();
        $this->leave($this->worker, '2026-12-17', '2026-12-17', unpaid: true);
        $hintMs = 'Cuti tanpa gaji diluluskan untuk 17 Dis. Run ini tidak menarik cuti tanpa gaji: isi Hari Tanpa Gaji pada slip selepas kira semula.';
        $hintEn = 'Unpaid leave approved for 17 Dec. This run does not pull unpaid leave: enter the unpaid days on the payslip after recalculating.';

        $this->finalize($run)->assertSessionHas('absentStale', fn (array $st) => $st[$run->id][$this->slip()->id]['dates'] === ['2026-12-17' => [$hintEn, $hintMs]]);
        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => 2026]))->assertSee($hintMs);

        $this->recheck($run)->assertSessionHas('ok', fn (string $m) => str_contains($m, $hintEn) && str_contains($m, $hintMs));
        // No change to how pulls work: the day leaves the cut and nothing pulls the leave.
        $this->assertSame(['2026-12-03'], $this->slip()->absent_dates);
        $this->assertNull($this->slip()->unpaid_leave_request_ids);
        $this->assertEqualsWithDelta(1.0, (float) $this->slip()->unpaid_days, 0.001);
    }

    public function test_the_type_it_in_hint_is_left_out_when_hr_already_overrode_unpaid_days(): void
    {
        $run = $this->runWithoutUnpaidPull();
        $this->actingHr()->post("/app/payroll/payslips/{$this->slip()->id}", ['unpaid_days' => 2])->assertRedirect();
        $this->leave($this->worker, '2026-12-17', '2026-12-17', unpaid: true);

        $this->finalize($run)->assertSessionHas('absentStale', fn (array $st) => $st[$run->id][$this->slip()->id]['dates'] === ['2026-12-17' => ['Leave approved for 17 Dec', 'Cuti diluluskan untuk 17 Dis']]);
        $this->recheck($run)->assertSessionHas('ok', fn (string $m) => ! str_contains($m, 'does not pull unpaid leave') && str_contains($m, 'Finalize when ready'));
        $this->assertEqualsWithDelta(2.0, (float) $this->slip()->unpaid_days, 0.001);
    }

    public function test_paid_leave_in_a_run_that_does_not_pull_unpaid_leave_gets_no_hint(): void
    {
        $run = $this->runWithoutUnpaidPull();
        $this->leave($this->worker, '2026-12-17', '2026-12-17');

        $this->finalize($run)->assertSessionHas('absentStale', fn (array $st) => $st[$run->id][$this->slip()->id]['unpaid_by_hand'] === []);
    }

    public function test_approve_publish_and_delete_land_on_the_run_s_year(): void
    {
        $run = $this->runWithTwoDays();
        $payout = fn (bool $withRun = true) => route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => '2026'] + ($withRun ? ['run' => $run->id] : []));

        $this->actingHr()->post(route('payroll.runs.approve', $run))->assertRedirect($payout());
        $this->finalize($run)->assertRedirect($payout());
        $this->actingHr()->post(route('payroll.runs.publish', $run))->assertRedirect($payout());

        $draft = $this->employee('Second');
        $this->actingHr()->post(route('payroll.runs.create'), ['period' => '2026-11', 'kind' => 'monthly', 'payment_date' => '2026-11-30', 'include_employee_ids' => [$draft->id]])->assertSessionHasNoErrors();
        $november = PayrollRun::where('period', '2026-11')->firstOrFail();
        $this->actingHr()->post(route('payroll.runs.delete', $november))->assertRedirect(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => '2026']));
    }

    public function test_someone_with_a_shift_roster_this_month_is_flagged(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03']);
        Shift::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'date' => '2026-12-05',
            'start_time' => '08:00', 'end_time' => '17:00', 'location' => 'HQ', 'status' => 'scheduled']);
        $plain = $this->employee('Plain');
        $this->clockAllExcept($plain, ['2026-12-04']);
        $this->actingHr();

        $people = collect($this->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->json('people'))->keyBy('name');
        $this->assertTrue($people['Worker']['has_roster']);
        $this->assertFalse($people['Plain']['has_roster']);
    }

    public function test_a_role_without_payroll_rights_cannot_recalculate(): void
    {
        $run = $this->runWithTwoDays();
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $staff->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $this->actingAs($staff)->withSession(['current_tenant' => $this->tenant->id])->post(route('payroll.runs.recheck-absent', $run))->assertForbidden();
    }

    public function test_the_run_screen_warns_before_finalize(): void
    {
        $run = $this->runWithTwoDays();
        $this->leave($this->worker, '2026-12-17', '2026-12-17');

        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => 2026]))->assertOk()
            ->assertSee('Cuti diluluskan untuk 17 Dis')
            ->assertSee('Kira semula slip ini')
            ->assertSee(route('payroll.runs.recheck-absent', $run), false);
    }

    // ── Screens (rule 10, wizard) ──────────────────────────────────────

    public function test_payslip_review_shows_the_dates_behind_the_number_apart_from_unpaid_leave(): void
    {
        $this->clockAllExcept($this->worker, ['2026-12-03', '2026-12-17', '2026-12-21']);
        $this->leave($this->worker, '2026-12-21', '2026-12-21', unpaid: true);
        $this->createRun([$this->worker->id => ['2026-12-03', '2026-12-17']], extra: ['pull_unpaid' => '1'])->assertSessionHasNoErrors();
        $slip = $this->slip();

        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $slip->payroll_run_id, 'payslip' => $slip->id]))
            ->assertOk()
            ->assertSee('Absent, confirmed by HR')
            ->assertSee(': 2 ', false)
            ->assertSee('3, 17', false)
            ->assertSee('Approved unpaid leave');
        $this->assertEqualsWithDelta(3.0, $slip->pulled_unpaid_days, 0.001);
    }

    public function test_the_wizard_offers_the_absent_tick_unticked_and_drops_the_dead_options(): void
    {
        $this->actingHr();
        $html = $this->get(route('app.screen', ['screen' => 'payroll-process']))->assertOk()->getContent();

        $this->assertStringContainsString('<input type="checkbox" name="pull_absent" value="1" x-model="pulls.absent"', $html);
        $this->assertStringContainsString('Hanya hari Tanpa gaji dipotong daripada gaji.', $html);
        // "Select all for everyone" skips people with no clock in all month, and says so.
        $this->assertStringContainsString('absentEveryone() { return this.absentPeople().filter(p => ! p.no_clock); }', $html);
        $this->assertStringContainsString('absentTickAll(absentEveryone(), $event.target.checked)', $html);
        $this->assertStringContainsString('tanda mereka seorang demi seorang.', $html);
        // "x / y hari" counts only the days that can be ticked (not those waiting for a leave decision).
        $this->assertStringContainsString('absentTickable(p) { return p.days.filter(d => ! d.pending); }', $html);
        $this->assertStringContainsString("absentCount(p) + ' / ' + absentTickable(p).length", $html);
        // Pull Attendance Data now works (a master over overtime, unpaid and absent); the dead options are gone.
        $this->assertStringContainsString('setAttendance($event.target.checked)', $html);
        $this->assertStringNotContainsString('Pull None-Shift As Unpaid', $html);
        $this->assertStringNotContainsString('Overwrite Pulled Transactions', $html);
    }
}
