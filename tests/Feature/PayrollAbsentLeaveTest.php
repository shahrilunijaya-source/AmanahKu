<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollItem;
use App\Models\PublicHoliday;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The absent list's leave cross-check: a leave status on each day without clock in, and the
 * popup behind a name. Read only: listed and cuttable days stay as AbsentDays decides.
 */
class PayrollAbsentLeaveTest extends TestCase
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

    /** @return array<string, array<string, mixed>> keyed by date */
    private function days(): array
    {
        $person = collect($this->asRole('hr')->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->assertOk()->json('people'))
            ->firstWhere('id', $this->worker->id);

        return collect($person['days'])->keyBy('date')->map(fn (array $d) => [...$d, 'leave' => $person['leave'][$d['date']] ?? null])->all();
    }

    public function test_each_day_shows_no_request_rejected_cancelled_or_waiting(): void
    {
        $this->leave('Annual', '2026-12-08', '2026-12-08', 'rejected', extra: ['rejected_at' => '2026-12-05 10:00']);
        $this->leave('Emergency', '2026-12-09', '2026-12-09', 'cancelled');
        $this->leave('Annual', '2026-12-10', '2026-12-10', 'submitted');
        $this->leave('Annual', '2026-12-17', '2026-12-17', 'verified');

        $days = $this->days();

        $this->assertNull($days['2026-12-03']['leave']);
        $this->assertSame(['rejected', 'Annual'], [$days['2026-12-08']['leave']['status'], $days['2026-12-08']['leave']['type']['en']]);
        $this->assertSame(['cancelled', 'Emergency', 'Kecemasan'], [$days['2026-12-09']['leave']['status'], $days['2026-12-09']['leave']['type']['en'], $days['2026-12-09']['leave']['type']['ms']]);
        $this->assertSame('waiting', $days['2026-12-10']['leave']['status']);
        $this->assertTrue($days['2026-12-10']['pending']);
        $this->assertSame('waiting', $days['2026-12-17']['leave']['status']);
        $this->assertFalse($days['2026-12-08']['pending']);
    }

    public function test_several_requests_on_one_day_waiting_beats_rejected_beats_cancelled_newest_first(): void
    {
        // 3 Dec: cancelled then rejected, rejected wins.
        $this->leave('Emergency', '2026-12-03', '2026-12-03', 'cancelled', '2026-12-04 09:00');
        $this->leave('Annual', '2026-12-03', '2026-12-03', 'rejected', '2026-12-02 09:00');
        // 8 Dec: rejected and waiting, waiting wins even though older.
        $this->leave('Annual', '2026-12-08', '2026-12-08', 'rejected', '2026-12-09 09:00');
        $this->leave('Emergency', '2026-12-08', '2026-12-08', 'submitted', '2026-12-01 09:00');
        // 9 Dec: two rejected, the newest wins.
        $this->leave('Annual', '2026-12-09', '2026-12-09', 'rejected', '2026-12-01 09:00');
        $this->leave('Emergency', '2026-12-09', '2026-12-09', 'rejected', '2026-12-06 09:00');

        $days = $this->days();

        $this->assertSame(['rejected', 'Annual'], [$days['2026-12-03']['leave']['status'], $days['2026-12-03']['leave']['type']['en']]);
        $this->assertSame(['waiting', 'Emergency'], [$days['2026-12-08']['leave']['status'], $days['2026-12-08']['leave']['type']['en']]);
        $this->assertSame(['rejected', 'Emergency'], [$days['2026-12-09']['leave']['status'], $days['2026-12-09']['leave']['type']['en']]);
    }

    public function test_listed_and_cuttable_days_are_unchanged_and_statuses_take_one_query(): void
    {
        $this->leave('Annual', '2026-12-08', '2026-12-08', 'rejected');
        $this->leave('Annual', '2026-12-10', '2026-12-10', 'submitted');
        $second = $this->employee('Second');
        AttendanceRecord::create(['tenant_id' => $this->tenant->id, 'employee_id' => $second->id, 'date' => '2026-12-02', 'clock_in' => '09:00:00', 'status' => 'on_time']);

        DB::enableQueryLog();
        $days = $this->days();
        $leaveQueries = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'from "leave_requests"'))->count();

        $this->assertSame(['2026-12-03', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-17'], array_keys($days));
        $this->assertSame([false, false, false, true, false], array_column(array_values($days), 'pending'));
        // AbsentDays' own query plus one for every person's statuses, never one per person.
        $this->assertSame(2, $leaveQueries);
    }

    public function test_popup_lists_the_month_then_the_rest_of_the_year_without_attachments(): void
    {
        $approver = $this->employee('Director');
        $this->leave('Annual', '2026-12-08', '2026-12-08', 'rejected', extra: ['reason' => 'Family', 'rejected_by_id' => $approver->id, 'rejected_at' => '2026-12-05 10:00', 'attachment_path' => 'mc/secret.pdf']);
        $this->leave('Medical', '2026-03-02', '2026-03-03', 'approved', extra: ['days' => 2, 'approved_by_id' => $approver->id, 'approved_at' => '2026-03-04 10:00']);
        $this->leave('Annual', '2025-12-29', '2025-12-30', 'approved');

        $json = $this->asRole('hr')->getJson(route('payroll.absent-days.leave', ['employee' => $this->worker->id, 'period' => '2026-12']))->assertOk()->json();

        $this->assertCount(1, $json['month']);
        $this->assertSame(['rejected', 'Family', 'Director', '2026-12-05'], [$json['month'][0]['status'], $json['month'][0]['reason'], $json['month'][0]['decided_by'], $json['month'][0]['decided_at']]);
        $this->assertCount(1, $json['year']);
        $this->assertSame(['approved', '2026-03-02', 2.0], [$json['year'][0]['status'], $json['year'][0]['from'], (float) $json['year'][0]['days']]);
        $this->assertStringNotContainsString('secret.pdf', json_encode($json));
        $this->assertStringContainsString('approvals-leave', $json['approvals_url']);
        $this->assertStringContainsString('AC-Worker', $json['approvals_url']);
    }

    public function test_the_month_comes_day_by_day_for_the_calendar_from_the_attendance_rows(): void
    {
        AttendanceRecord::where('employee_id', $this->worker->id)->whereDate('date', '2026-12-02')->update(['status' => 'late']);
        AttendanceRecord::where('employee_id', $this->worker->id)->whereDate('date', '2026-12-04')->update(['clock_out' => null]);
        $this->leave('Annual', '2026-12-17', '2026-12-17', 'approved');
        $this->leave('Medical', '2026-12-08', '2026-12-08', 'rejected');
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Hari Raya', 'date' => '2026-12-10']);

        $days = collect($this->asRole('hr')->getJson(route('payroll.absent-days.leave', ['employee' => $this->worker->id, 'period' => '2026-12']))
            ->assertOk()->json('calendar'))->keyBy('date');

        $this->assertCount(31, $days);
        $this->assertSame(['s' => 'ontime', 't' => null], array_diff_key($days['2026-12-01'], ['date' => 1]));
        $this->assertSame('late', $days['2026-12-02']['s']);
        $this->assertSame('absent', $days['2026-12-03']['s']);
        $this->assertSame('miss', $days['2026-12-04']['s']);
        $this->assertSame('off', $days['2026-12-05']['s']);
        // Rejected leave does not cover a day: it stays a day without clock in, the one to decide.
        $this->assertSame('absent', $days['2026-12-08']['s']);
        $this->assertSame(['holiday', 'Hari Raya'], [$days['2026-12-10']['s'], $days['2026-12-10']['t']]);
        $this->assertSame(['leave', 'Annual'], [$days['2026-12-17']['s'], $days['2026-12-17']['t']]);
    }

    public function test_a_late_day_carries_the_reports_minutes_clock_in_and_reason_and_needs_no_decision(): void
    {
        AttendanceRecord::where('employee_id', $this->worker->id)->whereDate('date', '2026-12-02')
            ->update(['status' => 'late', 'clock_in' => '09:45:00', 'clock_in_justification' => 'Hantar anak ke klinik']);

        $day = collect($this->asRole('hr')->getJson(route('payroll.absent-days.leave', ['employee' => $this->worker->id, 'period' => '2026-12']))->json('calendar'))
            ->firstWhere('date', '2026-12-02');
        $report = collect($this->asRole('hr')->getJson(route('payroll.attendance', ['period' => '2026-12', 'kind' => 'monthly', 'lens' => 'late']))->assertOk()->json('rows'))
            ->firstWhere('date', '2026-12-02');

        $this->assertSame('late', $day['s']);
        $this->assertSame($report['late_minutes'], $day['m']);
        $this->assertSame([$report['in'], 'Hantar anak ke klinik'], [$day['in'], $day['note']]);
        // Not a day to decide: the absent list is unchanged.
        $this->assertArrayNotHasKey('2026-12-02', $this->days());
    }

    public function test_days_not_counted_yet_are_future_and_days_before_joining_are_blank(): void
    {
        $this->worker->update(['joined_at' => '2026-12-15']);
        $days = collect($this->asRole('hr')->getJson(route('payroll.absent-days.leave', ['employee' => $this->worker->id, 'period' => '2026-12']))->json('calendar'))->keyBy('date');
        $this->assertSame('none', $days['2026-12-14']['s']);
        $this->assertSame('ontime', $days['2026-12-15']['s']);

        // Today is 4 Jan 2027: the month is counted up to 3 Jan.
        $jan = collect($this->asRole('hr')->getJson(route('payroll.absent-days.leave', ['employee' => $this->worker->id, 'period' => '2027-01']))->json('calendar'))->keyBy('date');
        $this->assertSame('off', $jan['2027-01-02']['s']);
        $this->assertSame('future', $jan['2027-01-05']['s']);
        $this->assertSame('off', $jan['2027-01-09']['s']);
    }

    public function test_popup_is_empty_when_there_is_no_request(): void
    {
        $this->asRole('hr')->getJson(route('payroll.absent-days.leave', ['employee' => $this->worker->id, 'period' => '2026-12']))
            ->assertOk()->assertJson(['month' => [], 'year' => []]);
    }

    public function test_another_companys_employee_is_404(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $stranger = $this->employee('Stranger', $other);

        $this->asRole('hr')->getJson(route('payroll.absent-days.leave', ['employee' => $stranger->id, 'period' => '2026-12']))->assertNotFound();
    }

    public function test_manager_and_staff_are_403(): void
    {
        foreach (['manager', 'employee'] as $role) {
            $this->asRole($role)->getJson(route('payroll.absent-days.leave', ['employee' => $this->worker->id, 'period' => '2026-12']))->assertForbidden();
            $this->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->assertForbidden();
        }
    }
}
