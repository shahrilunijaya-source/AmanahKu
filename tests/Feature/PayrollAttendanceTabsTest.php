<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\AttendanceReportController;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\PayrollAbsentDecision;
use App\Models\PayrollItem;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DataScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Process Payroll, Review step: the reading tabs beside the absent list (late, short hours,
 * no clock-out, with remark). Same rows as the attendance report, the run's people only,
 * read only: nothing they show cuts pay or changes what blocks the run.
 */
class PayrollAttendanceTabsTest extends TestCase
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
        // Absent on 3 Dec; late with a reason on 2 Dec; short hours on 4 Dec; no clock-out on 7 Dec; a reason at clock-out on 11 Dec.
        for ($d = CarbonImmutable::parse('2026-12-01'); $d->toDateString() <= '2026-12-31'; $d = $d->addDay()) {
            $date = $d->toDateString();
            if (! $d->isWeekday() || $date === '2026-12-03') {
                continue;
            }
            $this->record($this->worker, $date, match ($date) {
                '2026-12-02' => ['clock_in' => '09:20:00', 'worked_minutes' => 520, 'status' => 'late', 'flags' => ['late'], 'clock_in_justification' => 'Jalan sesak'],
                '2026-12-04' => ['clock_out' => '15:30:00', 'worked_minutes' => 390, 'flags' => ['short_hours', 'early_out']],
                '2026-12-07' => ['clock_out' => null, 'worked_minutes' => null],
                '2026-12-11' => ['clock_out_justification' => 'Lawatan pelanggan'],
                default => [],
            });
        }
    }

    private function employee(string $name, ?Tenant $tenant = null, string $joined = '2020-01-01'): Employee
    {
        $tid = ($tenant ?? $this->tenant)->id;
        $emp = Employee::create(['tenant_id' => $tid, 'name' => $name, 'staff_id' => 'AC-'.$name, 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => $joined, 'salary' => 3100, 'marital_status' => 'single']);
        SalaryStructure::forceCreate(['tenant_id' => $tid, 'employee_id' => $emp->id, 'basic_salary' => 3100, 'nationality' => 'citizen',
            'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG'.$emp->id]);

        return $emp;
    }

    /** @param  array<string, mixed>  $extra */
    private function record(Employee $emp, string $date, array $extra = []): void
    {
        AttendanceRecord::create(array_merge(['tenant_id' => $emp->tenant_id, 'employee_id' => $emp->id, 'date' => $date,
            'clock_in' => '09:00:00', 'clock_out' => '18:00:00', 'worked_minutes' => 540, 'status' => 'on_time',
            'latitude' => 3.1, 'longitude' => 101.6], $extra));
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

    /** @return array<string, mixed> */
    private function tab(?string $lens = null): array
    {
        return $this->asRole('hr')->getJson(route('payroll.attendance', ['period' => '2026-12', 'kind' => 'monthly', 'lens' => $lens]))->assertOk()->json();
    }

    /** @return list<string> employee id|date of the attendance report's rows for December and this lens */
    private function reportRows(string $lens): array
    {
        $request = Request::create('/app/attendance-report', 'GET', ['gran' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-31', 'lens' => $lens]);
        $request->setUserResolver(fn () => $this->hr);
        $request->attributes->set('tenantScope', 'company');
        $request->attributes->set('tenantRole', 'hr');

        return app(AttendanceReportController::class)->screenData($request)['rows']
            ->map(fn (array $r) => $r['employeeId'].'|'.$r['date'])->sort()->values()->all();
    }

    public function test_each_tab_has_the_same_rows_as_the_attendance_report_for_the_same_dates_and_lens(): void
    {
        $colleague = $this->employee('Colleague');
        $this->record($colleague, '2026-12-02', ['clock_in' => '09:40:00', 'status' => 'late', 'clock_in_justification' => 'Banjir']);
        $this->record($colleague, '2026-12-09', ['clock_out' => null, 'worked_minutes' => null]);

        $expected = ['late' => 2, 'short' => 1, 'miss' => 2, 'remark' => 3];
        foreach ($expected as $lens => $count) {
            $rows = collect($this->tab($lens)['rows'])->map(fn (array $r) => $r['id'].'|'.$r['date'])->sort()->values()->all();
            $this->assertCount($count, $rows, $lens);
            $this->assertSame($this->reportRows($lens), $rows, $lens);
        }
    }

    public function test_a_row_carries_name_date_in_out_hours_late_minutes_and_reason_but_no_location(): void
    {
        $data = $this->tab('late');
        $row = $data['rows'][0];

        $this->assertSame(['id', 'name', 'staff_id', 'department', 'date', 'in', 'out', 'hours', 'late_minutes', 'flags', 'note_in', 'note_out'], array_keys($row));
        $this->assertSame(['Worker', 'AC-Worker', '2026-12-02', '09:20', '18:00', 8.67, 'Jalan sesak'], [$row['name'], $row['staff_id'], $row['date'], $row['in'], $row['out'], $row['hours'], $row['note_in']]);
        $this->assertTrue($row['late_minutes'] === null || is_int($row['late_minutes']));
        $this->assertSame(['2026-12-01', '2026-12-31'], [$data['from'], $data['to']]);
        $body = json_encode($this->tab('remark'));
        $this->assertStringNotContainsString('101.6', (string) $body);
        $this->assertStringNotContainsString('points', (string) $body);
        $this->assertStringNotContainsString('site', (string) $body);
    }

    public function test_counts_come_per_person_for_every_lens_and_rows_only_for_the_tab_opened(): void
    {
        $data = $this->tab();

        $this->assertSame([], $data['rows']);
        $id = (string) $this->worker->id;
        $this->assertSame([$id => 1], $data['counts']['late']);
        $this->assertSame([$id => 1], $data['counts']['short']);
        $this->assertSame([$id => 1], $data['counts']['miss']);
        $this->assertSame([$id => 2], $data['counts']['remark']);
    }

    public function test_days_before_joining_people_not_paid_and_other_tenants_are_left_out(): void
    {
        $joiner = $this->employee('Joiner', joined: '2026-12-15');
        $this->record($joiner, '2026-12-10', ['clock_in' => '09:30:00', 'status' => 'late']);
        $this->record($joiner, '2026-12-16', ['clock_in' => '09:30:00', 'status' => 'late']);
        $unpaid = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'No salary', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2020-01-01']);
        $this->record($unpaid, '2026-12-02', ['clock_in' => '09:30:00', 'status' => 'late']);
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $stranger = $this->employee('Stranger', $other);
        $this->record($stranger, '2026-12-02', ['clock_in' => '09:30:00', 'status' => 'late']);

        $rows = collect($this->tab('late')['rows']);

        $this->assertSame(['Joiner|2026-12-16', 'Worker|2026-12-02'], $rows->map(fn (array $r) => $r['name'].'|'.$r['date'])->sort()->values()->all());
    }

    public function test_150_staff_for_a_month_load_with_a_fixed_number_of_queries(): void
    {
        $rows = [];
        for ($i = 0; $i < 149; $i++) {
            $emp = $this->employee('Staff'.$i);
            for ($d = CarbonImmutable::parse('2026-12-01'); $d->toDateString() <= '2026-12-31'; $d = $d->addDay()) {
                if ($d->isWeekday()) {
                    $rows[] = ['tenant_id' => $this->tenant->id, 'employee_id' => $emp->id, 'date' => $d->toDateString(), 'clock_in' => '09:00:00', 'clock_out' => '18:00:00',
                        'worked_minutes' => 540, 'status' => $d->day % 5 === 0 ? 'late' : 'on_time', 'clock_in_justification' => $d->day % 5 === 0 ? 'Sesak' : null];
                }
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            AttendanceRecord::insert($chunk);
        }

        DB::enableQueryLog();
        $started = microtime(true);
        $data = $this->tab('late');
        $seconds = microtime(true) - $started;

        $this->assertGreaterThan(149 * 4, count($data['rows']));
        // Site lookups are cached per person and weekday, so queries grow with people, never with rows.
        $this->assertLessThan(150 * 6, count(DB::getQueryLog()));
        $this->assertLessThan(5.0, $seconds);
    }

    public function test_a_scoped_viewer_reads_only_the_staff_in_their_data_scope(): void
    {
        $colleague = $this->employee('Colleague');
        $this->record($colleague, '2026-12-02', ['clock_in' => '09:40:00', 'status' => 'late']);
        $this->mock(DataScope::class, fn ($mock) => $mock->shouldReceive('visibleEmployeeIds')->andReturn([$colleague->id]));

        $data = $this->tab('late');

        $this->assertSame(['Colleague'], collect($data['rows'])->pluck('name')->unique()->values()->all());
        $this->assertSame([(string) $colleague->id => 1], $data['counts']['late']);
    }

    public function test_employee_and_manager_get_403(): void
    {
        foreach (['employee', 'manager'] as $role) {
            $this->asRole($role)->getJson(route('payroll.attendance', ['period' => '2026-12', 'kind' => 'monthly', 'lens' => 'late']))->assertForbidden();
        }
    }

    public function test_bad_lens_is_refused(): void
    {
        $this->asRole('hr')->getJson(route('payroll.attendance', ['period' => '2026-12', 'kind' => 'monthly', 'lens' => 'absent']))->assertUnprocessable();
    }

    public function test_opening_the_tabs_writes_nothing_and_leaves_the_absent_list_and_the_gate_as_they_were(): void
    {
        $absentBefore = $this->asRole('hr')->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->assertOk()->json();

        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete)/i', $q->sql) && ! str_contains($q->sql, 'sessions')) {
                $writes[] = $q->sql;
            }
        });
        foreach ([null, 'late', 'short', 'miss', 'remark'] as $lens) {
            $this->tab($lens);
        }
        $this->assertSame([], $writes);

        $this->assertSame($absentBefore, $this->asRole('hr')->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->json());
        // Only the undecided absent day (3 Dec) holds the run; late, short, no clock-out and remark days do not.
        $post = ['period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31', 'pull_absent' => '1'];
        $this->asRole('hr')->post(route('payroll.runs.create'), $post)->assertSessionHasErrors('absent_days');
        PayrollAbsentDecision::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'date' => '2026-12-03', 'decision' => 'paid', 'remark' => 'MC']);
        $this->asRole('hr')->post(route('payroll.runs.create'), $post)->assertSessionHasNoErrors();
        $slip = Payslip::query()->where('employee_id', $this->worker->id)->sole();
        $this->assertNull($slip->absent_dates);
    }

    public function test_the_review_step_shows_one_list_with_the_lenses_in_the_filter_menu_in_both_languages(): void
    {
        $this->asRole('hr')->get('/app/payroll-process')->assertOk()
            ->assertSee(str_replace('/', '\\/', route('payroll.attendance')), false)
            ->assertSee(['Attendance review', 'Semakan kehadiran', 'Perlu diputuskan', 'Lewat', 'Late', 'Kurang jam', 'Short hours', 'Tiada clock-out', 'No clock-out', 'Ada catatan', 'With remark'])
            ->assertSee(['For reference', 'Untuk rujukan', 'Buka Laporan Kehadiran', 'Open Attendance Report'])
            ->assertDontSee('role="tablist"', false);
    }

    public function test_the_people_in_any_lens_come_once_in_the_same_call_within_the_data_scope(): void
    {
        $colleague = $this->employee('Colleague');
        $this->record($colleague, '2026-12-02', ['clock_in' => '09:40:00', 'status' => 'late']);
        $quiet = $this->employee('Quiet');
        $this->record($quiet, '2026-12-02');

        $people = $this->tab()['people'];
        $this->assertSame(['Colleague', 'Worker'], array_column($people, 'name'));
        $this->assertSame(['id' => $colleague->id, 'name' => 'Colleague', 'staff_id' => 'AC-Colleague', 'department' => null], $people[0]);

        $this->mock(DataScope::class, fn ($mock) => $mock->shouldReceive('visibleEmployeeIds')->andReturn([$colleague->id]));
        $this->assertSame(['Colleague'], array_column($this->tab()['people'], 'name'));
    }

    /** SPEC-20261229-decided-days 29: the calendar's marks are the old tabs' rows and the report's, person by person, day by day, with the same minutes. */
    public function test_the_calendar_marks_have_the_same_people_days_and_minutes_as_the_lens_rows_and_the_report(): void
    {
        $colleague = $this->employee('Colleague');
        $this->record($colleague, '2026-12-02', ['clock_in' => '09:40:00', 'status' => 'late', 'clock_in_justification' => 'Banjir']);
        $this->record($colleague, '2026-12-09', ['clock_out' => null, 'worked_minutes' => null]);
        $this->record($colleague, '2026-12-10', ['clock_in' => '09:35:00', 'clock_out' => '15:00:00', 'worked_minutes' => 325, 'status' => 'late', 'flags' => ['short_hours'], 'clock_out_justification' => 'Klinik']);

        $list = $this->tab();
        foreach (['late', 'short', 'miss', 'remark'] as $lens) {
            $marks = [];
            $minutes = [];
            foreach ($list['people'] as $person) {
                $calendar = $this->asRole('hr')->getJson(route('payroll.absent-days.leave', ['employee' => $person['id'], 'period' => '2026-12']))->assertOk()->json('calendar');
                foreach ($calendar as $day) {
                    if (in_array($lens, $day['k'] ?? [], true)) {
                        $marks[] = $person['id'].'|'.$day['date'];
                        $minutes[$person['id'].'|'.$day['date']] = $day['m'];
                    }
                }
            }
            sort($marks);
            $rows = collect($this->tab($lens)['rows']);
            $this->assertSame($this->reportRows($lens), $marks, $lens);
            $this->assertSame($rows->map(fn (array $r) => $r['id'].'|'.$r['date'])->sort()->values()->all(), $marks, $lens);
            $this->assertSame(array_sum($list['counts'][$lens]), count($marks), $lens);
            if ($lens === 'late') {
                $this->assertSame($rows->mapWithKeys(fn (array $r) => [$r['id'].'|'.$r['date'] => $r['late_minutes']])->sortKeys()->all(), collect($minutes)->sortKeys()->all());
            }
        }
    }
}
