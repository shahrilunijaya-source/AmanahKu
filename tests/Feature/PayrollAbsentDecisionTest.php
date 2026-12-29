<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollAbsentDecision;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\AbsentDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Every day without clock in gets HR's decision, Unpaid or Paid with a remark, saved at once
 * (SPEC-20261229-absent-remark). The run cuts the Unpaid days AbsentDays still allows, never Paid ones.
 */
class PayrollAbsentDecisionTest extends TestCase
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
        $this->worker = $this->employee('Worker');
        // Absent on 3, 8, 9, 10 and 17 Dec; clocked in on every other weekday.
        for ($d = CarbonImmutable::parse('2026-12-01'); $d->toDateString() <= '2026-12-31'; $d = $d->addDay()) {
            if ($d->isWeekday() && ! in_array($d->toDateString(), ['2026-12-03', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-17'], true)) {
                AttendanceRecord::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'date' => $d->toDateString(),
                    'clock_in' => '09:00:00', 'clock_out' => '18:00:00', 'worked_minutes' => 540, 'status' => 'on_time']);
            }
        }
    }

    private function employee(string $name, ?Tenant $tenant = null): Employee
    {
        $tid = ($tenant ?? $this->tenant)->id;
        $emp = Employee::create(['tenant_id' => $tid, 'name' => $name, 'staff_id' => 'AC-'.$name, 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => '2020-01-01', 'salary' => 3100, 'marital_status' => 'single']);
        SalaryStructure::forceCreate(['tenant_id' => $tid, 'employee_id' => $emp->id, 'basic_salary' => 3100, 'nationality' => 'citizen',
            'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG'.$emp->id]);

        return $emp;
    }

    /** @param  array<string, mixed>  $extra */
    private function leave(string $type, string $from, string $to, string $status, string $created = '2026-12-01 09:00', array $extra = []): LeaveRequest
    {
        $leaveType = LeaveType::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => $type], ['entitlement' => 14]);

        return LeaveRequest::forceCreate(array_merge(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'leave_type_id' => $leaveType->id,
            'date_from' => $from, 'date_to' => $to, 'days' => 1, 'status' => $status, 'created_at' => $created, 'updated_at' => $created], $extra));
    }

    private function asRole(string $role): self
    {
        $user = $role === 'hr' ? $this->hr : User::create(['name' => ucfirst($role), 'email' => $role.'@example.com', 'password' => Hash::make('password')]);
        if ($role !== 'hr') {
            $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        }
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    /** @param  list<string>  $dates */
    private function decide(string $decision, array $dates, ?string $remark = null, ?Employee $employee = null): TestResponse
    {
        return $this->asRole('hr')->postJson(route('payroll.absent-days.decide'), ['period' => '2026-12', 'decision' => $decision, 'remark' => $remark,
            'days' => array_map(fn (string $d) => ['employee_id' => ($employee ?? $this->worker)->id, 'date' => $d], $dates)]);
    }

    /**
     * As the page posts a day opened with Change: the flag and the decision HR saw there (by default the saved one).
     *
     * @param  list<string>  $dates
     * @param  array{decision: string, remark: string|null}|null  $seen
     */
    private function change(string $decision, array $dates, ?string $remark = null, ?array $seen = null): TestResponse
    {
        $days = array_map(function (string $d) use ($seen) {
            $row = PayrollAbsentDecision::where('employee_id', $this->worker->id)->whereDate('date', $d)->first();

            return ['employee_id' => $this->worker->id, 'date' => $d, 'change' => true, 'seen' => $seen ?? ($row ? ['decision' => $row->decision, 'remark' => $row->remark] : null)];
        }, $dates);

        return $this->asRole('hr')->postJson(route('payroll.absent-days.decide'), ['period' => '2026-12', 'decision' => $decision, 'remark' => $remark, 'days' => $days]);
    }

    private function createRun(): TestResponse
    {
        return $this->asRole('hr')->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31', 'pull_absent' => '1']);
    }

    private function slip(): Payslip
    {
        return Payslip::where('employee_id', $this->worker->id)->latest('id')->firstOrFail();
    }

    /** @return list<string> */
    private function allDays(): array
    {
        return ['2026-12-03', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-17'];
    }

    public function test_unpaid_and_paid_are_saved_at_once_shown_on_the_list_and_cleared(): void
    {
        $this->decide('unpaid', ['2026-12-03', '2026-12-08'])->assertOk()->assertJsonPath('decisions.'.$this->worker->id.'.2026-12-03.decision', 'unpaid');
        $this->decide('paid', ['2026-12-09'], 'Terlupa clock in')->assertOk();

        $person = collect($this->asRole('hr')->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->json('people'))->firstWhere('id', $this->worker->id);
        $this->assertSame(['decision' => 'paid', 'remark' => 'Terlupa clock in'], $person['decisions']['2026-12-09']);
        $this->assertSame('unpaid', $person['decisions']['2026-12-08']['decision']);
        $this->assertArrayNotHasKey('2026-12-10', $person['decisions']);

        // Change a decided day, then clear one.
        $this->change('paid', ['2026-12-08'], 'Kerja luar pejabat')->assertOk();
        $this->change('clear', ['2026-12-03'])->assertOk();
        $this->assertSame(['2026-12-08' => 'paid', '2026-12-09' => 'paid'], PayrollAbsentDecision::orderBy('date')->get()->mapWithKeys(fn ($d) => [$d->date->toDateString() => $d->decision])->all());
        $this->assertSame(4, AuditLog::where('action', 'Decided days without clock in')->count());
        // The remark stays in the decisions table only (line managers can read Audit Logs).
        $paidLine = AuditLog::where('action', 'Decided days without clock in')->orderBy('id')->skip(1)->first()->target;
        $this->assertSame('Paid · 1 days for 1 staff · 2026-12 · with remark', $paidLine);
    }

    public function test_paid_needs_a_remark_of_at_most_200_characters(): void
    {
        $this->decide('paid', ['2026-12-03'])->assertUnprocessable()->assertJsonValidationErrors('remark');
        $this->decide('paid', ['2026-12-03'], str_repeat('a', 201))->assertUnprocessable()->assertJsonValidationErrors('remark');
        $this->decide('paid', ['2026-12-03'], str_repeat('a', 200))->assertOk();
    }

    public function test_a_day_with_leave_waiting_cannot_be_unpaid_but_can_be_paid(): void
    {
        $this->leave('Annual', '2026-12-10', '2026-12-10', 'submitted');

        $this->decide('unpaid', ['2026-12-03', '2026-12-10'])->assertUnprocessable();
        $this->assertSame(0, PayrollAbsentDecision::count());
        $this->decide('paid', ['2026-12-10'], 'Cuti belum diluluskan')->assertOk();
    }

    public function test_only_listed_days_can_be_decided(): void
    {
        $this->decide('unpaid', ['2026-12-04'])->assertUnprocessable();
        $this->assertSame(0, PayrollAbsentDecision::count());
    }

    public function test_another_company_is_404_and_manager_and_staff_are_403(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $this->decide('unpaid', ['2026-12-03'], null, $this->employee('Stranger', $other))->assertNotFound();
        foreach (['manager', 'employee'] as $role) {
            $this->asRole($role)->postJson(route('payroll.absent-days.decide'), ['period' => '2026-12', 'decision' => 'unpaid',
                'days' => [['employee_id' => $this->worker->id, 'date' => '2026-12-03']]])->assertForbidden();
        }
        $this->assertSame(0, PayrollAbsentDecision::count());
    }

    public function test_attendance_and_leave_do_not_change(): void
    {
        $this->leave('Annual', '2026-12-08', '2026-12-08', 'rejected');
        [$records, $leave] = [AttendanceRecord::count(), LeaveRequest::query()->get(['id', 'status', 'updated_at'])->toArray()];

        $this->decide('paid', ['2026-12-08', '2026-12-03'], 'Terlupa clock in')->assertOk();

        $this->assertSame($records, AttendanceRecord::count());
        $this->assertSame($leave, LeaveRequest::query()->get(['id', 'status', 'updated_at'])->toArray());
    }

    public function test_the_run_is_refused_until_every_listed_day_is_decided_and_creates_nothing(): void
    {
        $this->decide('unpaid', ['2026-12-03', '2026-12-08', '2026-12-09', '2026-12-10'])->assertOk();

        $this->createRun()->assertSessionHasErrors(['absent_days' => '1 day without clock in still has no decision (Unpaid or Paid). Nothing was created.']);
        $this->assertSame(0, PayrollRun::count());

        $this->decide('paid', ['2026-12-17'], 'Masalah sistem')->assertOk();
        $this->createRun()->assertSessionHasNoErrors();
        $this->assertSame(1, PayrollRun::count());
    }

    public function test_without_pulling_absent_days_or_for_people_left_out_no_decision_is_needed(): void
    {
        $this->asRole('hr')->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        PayrollRun::query()->delete();

        $second = $this->employee('Second');
        $this->asRole('hr')->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31', 'pull_absent' => '1',
            'include_employee_ids' => [$second->id]])->assertSessionHasErrors('absent_days');
        AttendanceRecord::create(['tenant_id' => $this->tenant->id, 'employee_id' => $second->id, 'date' => '2026-12-01', 'clock_in' => '09:00:00', 'status' => 'on_time']);
        // Second is listed too now (every other day): decide them all; the worker, left out, stays undecided.
        $days = collect(app(AbsentDays::class)->candidates(collect([$second]), '2026-12')[$second->id]['days'])->pluck('date')->all();
        $this->decide('paid', $days, 'Kerja luar pejabat', $second)->assertOk();
        $this->asRole('hr')->post(route('payroll.runs.create'), ['period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31', 'pull_absent' => '1',
            'include_employee_ids' => [$second->id]])->assertSessionHasNoErrors();
    }

    public function test_paid_days_are_never_cut_and_all_unpaid_gives_todays_figures(): void
    {
        $this->decide('unpaid', ['2026-12-03', '2026-12-17'])->assertOk();
        $this->decide('paid', ['2026-12-08', '2026-12-09', '2026-12-10'], 'Terlupa clock in')->assertOk();

        $this->createRun()->assertSessionHasNoErrors();

        $slip = $this->slip();
        $this->assertSame(['2026-12-03', '2026-12-17'], $slip->absent_dates);
        // Same as the worked example with two ticked days: 3,100 / 31 x 2 = 200.00.
        $this->assertEqualsWithDelta(2.0, (float) $slip->unpaid_days, 0.001);
        $this->assertEqualsWithDelta(200.00, (float) $slip->unpaid_deduction, 0.001);
    }

    public function test_recalculating_a_draft_follows_the_decisions_both_ways_after_the_warning(): void
    {
        $this->decide('unpaid', ['2026-12-03', '2026-12-17'])->assertOk();
        $this->decide('paid', ['2026-12-08', '2026-12-09', '2026-12-10'], 'Terlupa clock in')->assertOk();
        $this->createRun()->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();

        $this->change('unpaid', ['2026-12-08'])->assertOk();
        $this->change('paid', ['2026-12-17'], 'Masalah sistem')->assertOk();
        // The payslip keeps its days until HR recalculates; finalize warns and refuses meanwhile.
        $this->assertSame(['2026-12-03', '2026-12-17'], $this->slip()->absent_dates);
        $stale = app(AbsentDays::class)->staleForRun($run);
        $this->assertSame(['2026-12-08', '2026-12-17'], array_keys(array_values($stale)[0]['dates']));
        $this->assertStringContainsString('Masalah sistem', array_values($stale)[0]['dates']['2026-12-17'][0]);
        $this->asRole('hr')->post(route('payroll.runs.finalize', $run), ['payment_date' => '2026-12-31'])->assertSessionHasErrors('absent_stale');

        $this->asRole('hr')->post(route('payroll.runs.recheck-absent', $run))->assertRedirect()
            ->assertSessionHas('ok', fn (string $m) => str_contains($m, 'Days now cut: Worker: 2026-12-08. / Hari kini dipotong: Worker: 2026-12-08.')
                && str_contains($m, 'Days no longer cut: Worker: 2026-12-17. / Hari tidak lagi dipotong: Worker: 2026-12-17.'));

        $this->assertSame(['2026-12-03', '2026-12-08'], $this->slip()->absent_dates);
        $this->assertEqualsWithDelta(200.00, (float) $this->slip()->unpaid_deduction, 0.001);
        $this->assertSame([], app(AbsentDays::class)->staleForRun($run->fresh()));
    }

    public function test_a_finalized_run_never_changes(): void
    {
        $this->decide('unpaid', $this->allDays())->assertOk();
        $this->createRun()->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->asRole('hr')->post(route('payroll.runs.finalize', $run), ['payment_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $before = $this->slip()->only(['absent_dates', 'unpaid_days', 'unpaid_deduction', 'net_pay']);

        // A day on a finalized payslip is no longer listed and cannot be decided again.
        $this->decide('paid', ['2026-12-03'], 'Terlupa clock in')->assertUnprocessable();

        $this->assertSame('finalized', $run->fresh()->status);
        $this->assertSame($before, $this->slip()->fresh()->only(['absent_dates', 'unpaid_days', 'unpaid_deduction', 'net_pay']));
        $this->assertSame(5, PayrollAbsentDecision::count());
    }

    public function test_deleting_a_draft_keeps_the_decisions(): void
    {
        $this->decide('unpaid', $this->allDays())->assertOk();
        $this->createRun()->assertSessionHasNoErrors();
        $this->asRole('hr')->post(route('payroll.runs.delete', PayrollRun::firstOrFail()))->assertRedirect();

        $this->assertSame(0, PayrollRun::count());
        $this->assertSame(5, PayrollAbsentDecision::where('decision', 'unpaid')->count());
        $this->createRun()->assertSessionHasNoErrors();
        $this->assertSame($this->allDays(), $this->slip()->absent_dates);
    }

    public function test_a_locked_payslip_only_ever_loses_days_on_recheck(): void
    {
        $this->decide('unpaid', ['2026-12-03'])->assertOk();
        $this->decide('paid', ['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-17'], 'Terlupa clock in')->assertOk();
        $this->createRun()->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->asRole('hr')->post(route('payroll.payslips.lock', $this->slip()))->assertRedirect();

        $this->change('unpaid', ['2026-12-17'])->assertOk();
        $this->assertSame([], app(AbsentDays::class)->staleForRun($run));
        $this->asRole('hr')->post(route('payroll.runs.recheck-absent', $run))->assertRedirect();
        $this->assertSame(['2026-12-03'], $this->slip()->absent_dates);
    }

    public function test_a_recheck_that_only_adds_days_does_not_say_no_longer_cut(): void
    {
        $this->decide('unpaid', ['2026-12-03'])->assertOk();
        $this->decide('paid', ['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-17'], 'Terlupa clock in')->assertOk();
        $this->createRun()->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->change('unpaid', ['2026-12-17'])->assertOk();

        $this->asRole('hr')->post(route('payroll.runs.recheck-absent', $run))
            ->assertSessionHas('ok', fn (string $m) => str_contains($m, 'Days now cut: Worker: 2026-12-17. / Hari kini dipotong: Worker: 2026-12-17.')
                && ! str_contains($m, 'no longer cut') && ! str_contains($m, 'tidak lagi dipotong'));
        $this->assertSame(['2026-12-03', '2026-12-17'], $this->slip()->absent_dates);
    }

    public function test_a_recheck_that_only_removes_days_says_so_in_both_languages(): void
    {
        $this->decide('unpaid', ['2026-12-03', '2026-12-17'])->assertOk();
        $this->decide('paid', ['2026-12-08', '2026-12-09', '2026-12-10'], 'Terlupa clock in')->assertOk();
        $this->createRun()->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->change('paid', ['2026-12-17'], 'Masalah sistem')->assertOk();

        $this->asRole('hr')->post(route('payroll.runs.recheck-absent', $run))
            ->assertSessionHas('ok', fn (string $m) => str_contains($m, 'Days no longer cut: Worker: 2026-12-17. / Hari tidak lagi dipotong: Worker: 2026-12-17.')
                && ! str_contains($m, 'now cut') && ! str_contains($m, 'kini dipotong'));
    }

    /** A management user limited to one branch, who works there; the worker sits in another branch. */
    private function asBranchManager(): Employee
    {
        $mk = fn (string $name) => Branch::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'latitude' => 3.10, 'longitude' => 101.60,
            'radius_m' => 200, 'work_start' => '09:00:00', 'work_end' => '18:00:00', 'min_hours' => 8]);
        [$north, $south] = [$mk('North'), $mk('South')];
        $this->worker->forceFill(['branch_id' => $south->id])->save();
        $user = User::create(['name' => 'Branch head', 'email' => 'branch@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => 'management', 'data_scope' => 'branch']);
        $mine = $this->employee('Mine');
        $mine->forceFill(['branch_id' => $north->id, 'user_id' => $user->id])->save();
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $mine;
    }

    public function test_a_branch_limited_manager_gets_403_for_people_outside_their_branch(): void
    {
        $mine = $this->asBranchManager();
        $this->worker->forceFill(['last_working_day' => '2026-12-31'])->save();

        $this->postJson(route('payroll.absent-days.decide'), ['period' => '2026-12', 'decision' => 'unpaid',
            'days' => [['employee_id' => $this->worker->id, 'date' => '2026-12-03']]])->assertForbidden();
        $this->getJson(route('payroll.absent-days.leave', ['employee' => $this->worker->id, 'period' => '2026-12']))->assertForbidden();
        $this->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'final', 'employee_id' => $this->worker->id]))->assertForbidden();
        // The monthly list shows only their branch; their own branch's popup opens.
        $listed = collect($this->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->assertOk()->json('people'))->pluck('id')->all();
        $this->assertNotContains($this->worker->id, $listed);
        $this->getJson(route('payroll.absent-days.leave', ['employee' => $mine->id, 'period' => '2026-12']))->assertOk();
        $this->assertSame(0, PayrollAbsentDecision::count());
    }

    public function test_unpaid_is_refused_on_a_held_draft_day_that_now_has_leave_waiting(): void
    {
        $this->decide('unpaid', ['2026-12-03', '2026-12-17'])->assertOk();
        $this->decide('paid', ['2026-12-08', '2026-12-09', '2026-12-10'], 'Terlupa clock in')->assertOk();
        $this->createRun()->assertSessionHasNoErrors();
        $this->change('paid', ['2026-12-03'], 'Cuti dipohon')->assertOk();
        // Leave applied for 3 Dec after the draft held it.
        $this->leave('Annual', '2026-12-03', '2026-12-03', 'submitted');

        $this->decide('unpaid', ['2026-12-03'])->assertUnprocessable()
            ->assertJsonPath('message', 'A day under leave waiting for a decision cannot be Unpaid. Decide the leave first, or mark it Paid. / Hari dengan cuti yang belum diputuskan tidak boleh Tanpa gaji. Putuskan cuti dahulu, atau tandakan Bergaji.');
        $this->assertSame('paid', PayrollAbsentDecision::whereDate('date', '2026-12-03')->sole()->decision);
        // Posted under another month's period, the same day is still refused.
        $this->asRole('hr')->postJson(route('payroll.absent-days.decide'), ['period' => '2027-01', 'decision' => 'unpaid',
            'days' => [['employee_id' => $this->worker->id, 'date' => '2026-12-03']]])->assertUnprocessable();
        $this->assertSame('paid', PayrollAbsentDecision::whereDate('date', '2026-12-03')->sole()->decision);
        // Another held day without leave still changes as before.
        $this->change('paid', ['2026-12-17'], 'Masalah sistem')->assertOk();
    }

    public function test_two_saves_of_the_same_day_at_once_leave_one_row_the_first_decision_and_no_500(): void
    {
        // The other save inserts the same day between this save's lookup and its insert: this insert hits the unique key,
        // the transaction rolls back, the other save's row is there when it runs again, and this one is skipped.
        $raced = false;
        $inserted = false;
        PayrollAbsentDecision::creating(function () use (&$raced) {
            if (! $raced) {
                $raced = true;
                throw new UniqueConstraintViolationException('sqlite', 'insert into payroll_absent_decisions', [], new \PDOException('UNIQUE constraint failed'));
            }
        });
        Event::listen(TransactionRolledBack::class, function () use (&$raced, &$inserted) {
            if ($raced && ! $inserted) {
                $inserted = true;
                DB::table('payroll_absent_decisions')->insert(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'date' => '2026-12-03',
                    'decision' => 'paid', 'remark' => 'Other tab', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->decide('unpaid', ['2026-12-03'])->assertOk()
            ->assertJsonPath('decisions.'.$this->worker->id.'.2026-12-03.decision', 'paid')
            ->assertJsonPath('skipped', [['employee_id' => $this->worker->id, 'date' => '2026-12-03', 'decision' => 'paid', 'remark' => 'Other tab']]);
        $this->assertTrue($inserted);
        $this->assertSame(['paid', 'Other tab'], [PayrollAbsentDecision::sole()->decision, PayrollAbsentDecision::sole()->remark]);
    }

    public function test_a_stale_tab_does_not_overwrite_a_day_decided_since_it_loaded(): void
    {
        // Tab B saves 3 Dec; tab A loaded earlier, still shows it undecided, and posts it without Change.
        $this->decide('paid', ['2026-12-03'], 'tabB')->assertOk();
        $this->decide('paid', ['2026-12-03'], 'tabA')->assertOk()
            ->assertJsonPath('skipped', [['employee_id' => $this->worker->id, 'date' => '2026-12-03', 'decision' => 'paid', 'remark' => 'tabB']])
            ->assertJsonPath('decisions.'.$this->worker->id.'.2026-12-03.remark', 'tabB');
        $this->assertSame('tabB', PayrollAbsentDecision::sole()->remark);
        // Clear without Change is refused the same way.
        $this->decide('clear', ['2026-12-03'])->assertOk()->assertJsonCount(1, 'skipped');
        $this->assertSame(1, PayrollAbsentDecision::count());
    }

    public function test_a_second_hr_person_does_not_overwrite_the_first(): void
    {
        $other = User::create(['name' => 'HR Two', 'email' => 'hr2@example.com', 'password' => Hash::make('password')]);
        $other->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->decide('unpaid', ['2026-12-08'])->assertOk();

        $this->actingAs($other)->withSession(['current_tenant' => $this->tenant->id])->postJson(route('payroll.absent-days.decide'), ['period' => '2026-12', 'decision' => 'paid',
            'remark' => 'Terlupa clock in', 'days' => [['employee_id' => $this->worker->id, 'date' => '2026-12-08']]])->assertOk()->assertJsonCount(1, 'skipped');
        $row = PayrollAbsentDecision::sole();
        $this->assertSame(['unpaid', $this->hr->id], [$row->decision, $row->decided_by_id]);
    }

    public function test_change_then_save_changes_the_day_when_what_hr_saw_is_still_current(): void
    {
        $this->decide('unpaid', ['2026-12-08'])->assertOk();
        $this->change('paid', ['2026-12-08'], 'Kerja luar pejabat')->assertOk()->assertJsonPath('skipped', []);
        $this->assertSame(['paid', 'Kerja luar pejabat'], [PayrollAbsentDecision::sole()->decision, PayrollAbsentDecision::sole()->remark]);
        // The flag alone, without the decision HR saw, does not change it.
        $this->asRole('hr')->postJson(route('payroll.absent-days.decide'), ['period' => '2026-12', 'decision' => 'unpaid',
            'days' => [['employee_id' => $this->worker->id, 'date' => '2026-12-08', 'change' => true]]])->assertOk()->assertJsonCount(1, 'skipped');
        $this->assertSame('paid', PayrollAbsentDecision::sole()->decision);
        // Change then Clear removes it.
        $this->change('clear', ['2026-12-08'])->assertOk()->assertJsonPath('skipped', []);
        $this->assertSame(0, PayrollAbsentDecision::count());
    }

    public function test_change_on_a_day_someone_else_changed_meanwhile_is_skipped(): void
    {
        $this->decide('paid', ['2026-12-08'], 'first')->assertOk();
        // HR opened it with Change while it read Paid "first"; meanwhile someone else made it Paid "second".
        $this->change('paid', ['2026-12-08'], 'second')->assertOk();
        $this->change('unpaid', ['2026-12-08'], null, ['decision' => 'paid', 'remark' => 'first'])->assertOk()
            ->assertJsonPath('skipped', [['employee_id' => $this->worker->id, 'date' => '2026-12-08', 'decision' => 'paid', 'remark' => 'second']]);
        $this->assertSame(['paid', 'second'], [PayrollAbsentDecision::sole()->decision, PayrollAbsentDecision::sole()->remark]);
        // Someone else changed only the decision: also skipped.
        $this->change('unpaid', ['2026-12-08'])->assertOk();
        $this->change('paid', ['2026-12-08'], 'x', ['decision' => 'paid', 'remark' => 'second'])->assertOk()->assertJsonCount(1, 'skipped');
        $this->assertSame('unpaid', PayrollAbsentDecision::sole()->decision);
    }

    public function test_a_mixed_list_saves_the_open_and_changed_days_and_names_only_the_skipped_ones(): void
    {
        $this->decide('paid', ['2026-12-03'], 'kept')->assertOk();
        $this->decide('unpaid', ['2026-12-08'])->assertOk();

        // 3 Dec: decided, posted stale (no Change). 8 Dec: opened with Change, still current. 9 and 10 Dec: undecided.
        $this->asRole('hr')->postJson(route('payroll.absent-days.decide'), ['period' => '2026-12', 'decision' => 'paid', 'remark' => 'Masalah sistem', 'days' => [
            ['employee_id' => $this->worker->id, 'date' => '2026-12-03'],
            ['employee_id' => $this->worker->id, 'date' => '2026-12-08', 'change' => true, 'seen' => ['decision' => 'unpaid', 'remark' => null]],
            ['employee_id' => $this->worker->id, 'date' => '2026-12-09'],
            ['employee_id' => $this->worker->id, 'date' => '2026-12-10'],
        ]])->assertOk()->assertJsonPath('skipped', [['employee_id' => $this->worker->id, 'date' => '2026-12-03', 'decision' => 'paid', 'remark' => 'kept']]);

        $this->assertSame(['2026-12-03' => 'kept', '2026-12-08' => 'Masalah sistem', '2026-12-09' => 'Masalah sistem', '2026-12-10' => 'Masalah sistem'],
            PayrollAbsentDecision::orderBy('date')->get()->mapWithKeys(fn ($d) => [$d->date->toDateString() => $d->remark])->all());
        $this->assertSame('Paid · 3 days for 1 staff · 2026-12 · with remark · 1 skipped, decided by someone else', AuditLog::where('action', 'Decided days without clock in')->latest('id')->first()->target);
    }

    public function test_the_same_decision_and_remark_twice_is_not_a_conflict(): void
    {
        $this->decide('paid', ['2026-12-03'], 'Terlupa clock in')->assertOk();
        $this->decide('unpaid', ['2026-12-08'])->assertOk();
        // A stale tab posting what is already saved: nothing is skipped and nothing changes.
        $this->decide('paid', ['2026-12-03'], ' Terlupa clock in ')->assertOk()->assertJsonPath('skipped', []);
        $this->decide('unpaid', ['2026-12-08'])->assertOk()->assertJsonPath('skipped', []);
        $this->assertSame(['paid', 'unpaid'], PayrollAbsentDecision::orderBy('date')->pluck('decision')->all());
        // The same decision with another remark is a change, so it needs Change.
        $this->decide('paid', ['2026-12-03'], 'Other remark')->assertOk()->assertJsonCount(1, 'skipped');
    }

    public function test_a_repeat_of_the_same_decision_is_not_counted_in_the_audit(): void
    {
        $this->decide('paid', ['2026-12-03', '2026-12-08'], 'Terlupa clock in')->assertOk();
        // Posting the same again changes nothing and logs nothing.
        $this->decide('paid', ['2026-12-03', '2026-12-08'], 'Terlupa clock in')->assertOk();
        // One day already Paid with that remark, one new: only the new day is counted.
        $this->decide('paid', ['2026-12-08', '2026-12-09'], 'Terlupa clock in')->assertOk();
        // Clearing a day that has no decision is not a change either.
        $this->decide('clear', ['2026-12-17'])->assertOk();

        $this->assertSame(['Paid · 2 days for 1 staff · 2026-12 · with remark', 'Paid · 1 days for 1 staff · 2026-12 · with remark'],
            AuditLog::where('action', 'Decided days without clock in')->orderBy('id')->pluck('target')->all());
    }
}
