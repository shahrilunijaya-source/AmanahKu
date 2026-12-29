<?php

namespace Tests\Feature;

use App\Attendance\ClockService;
use App\Models\AttendanceIncident;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentType;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\Shift;
use App\Support\ManagementExceptions;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Acceptance\AlwaysChecks;
use Tests\TestCase;

/**
 * The dashboard's "Lateness today" panel against the attendance report for today
 * (gran=day, lens=late) on the same data: the same people, the same minutes. The one
 * deliberate difference is the HR incident window, which the report does not know.
 */
class DashboardLatenessMatchesReportTest extends TestCase
{
    use AlwaysChecks;
    use RefreshDatabase;

    private const TODAY = '2026-09-08';

    private Employee $director;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY.' 14:00:00');
        $this->tenant()->update(['late_grace_minutes' => 15]);
        app(CurrentTenant::class)->set($this->tenant());
        $this->branch = Branch::create(['tenant_id' => $this->tenant()->id, 'name' => 'HQ', 'work_start' => '09:00:00', 'work_end' => '18:00:00']);
        $this->director = $this->person('Shahril', 'director', ['branch_id' => $this->branch->id]);
    }

    public function test_the_panel_lists_exactly_the_reports_late_people_with_the_same_minutes(): void
    {
        $inGrace = $this->staff('Inside Grace');
        $pastGrace = $this->staff('Past Grace');
        $wfh = $this->staff('Wfh Late', ['work_arrangement' => 'wfh']);
        $client = $this->staff('Client Late');
        $onLeave = $this->staff('On Leave');
        $notIn = $this->staff('Not In');
        $incident = $this->staff('In Incident');
        $shift = $this->staff('Confirmed Shift');
        $short = $this->staff('Short Day');
        $exempt = $this->staff('Freelancer', ['employment_type_id' => EmploymentType::create(['name' => 'Freelance', 'clock_exempt' => true])->id]);

        // Real punches: the stored status carries the company grace (15 min).
        $this->punch($inGrace, '09:10:00');
        $this->punch($pastGrace, '09:40:00');
        $this->punch($wfh, '10:05:00');
        $this->assertSame('on_time', $this->record($inGrace)->status);
        $this->assertSame('late', $this->record($pastGrace)->status);

        $this->stored($client, '09:50:00', ['type' => 'client']);
        $this->stored($incident, '09:30:00');
        AttendanceIncident::create(['tenant_id' => $this->tenant()->id, 'starts_at' => self::TODAY.' 09:25:00', 'ends_at' => self::TODAY.' 09:35:00', 'note' => 'Clock server down']);
        $this->stored($shift, '13:20:00');
        Shift::create(['tenant_id' => $this->tenant()->id, 'employee_id' => $shift->id, 'date' => self::TODAY, 'start_time' => '13:00:00', 'end_time' => '22:00:00', 'location' => 'HQ', 'status' => 'confirmed']);
        // Late in, then out after two hours: the report calls it a half day, not late.
        $this->stored($short, '10:00:00', ['clock_out' => '12:00:00', 'worked_minutes' => 120]);
        $type = LeaveType::create(['tenant_id' => $this->tenant()->id, 'name' => 'Annual', 'entitlement' => 18]);
        LeaveRequest::create(['tenant_id' => $this->tenant()->id, 'employee_id' => $onLeave->id, 'leave_type_id' => $type->id, 'date_from' => self::TODAY, 'date_to' => self::TODAY, 'days' => 1, 'status' => 'approved', 'reason' => 'Family']);

        $report = $this->reportMinutes($this->director);
        $page = $this->actingInTenantAs($this->director)->get('/app/management/exceptions')->assertOk();
        $lateness = $page->viewData('mgmt')['lateness'];

        // The report: past grace, WFH, client, the shift (stored late) and the incident punch.
        $this->assertEqualsCanonicalizing([$pastGrace->id, $wfh->id, $client->id, $incident->id, $shift->id], array_keys($report));
        // The panel: the same people and minutes, the incident punch included and marked.
        $this->assertEquals($report, $this->panelMinutes($lateness));
        $marked = collect($lateness['late'])->whereNotNull('unverified')->all();
        $this->assertSame([$incident->id], array_column($marked, 'employee_id'));
        $this->assertSame(['Clock server down'], array_column($marked, 'unverified'));

        // Most minutes first: shift 260, wfh 65, client 50, past grace 40, incident 30.
        $this->assertSame([$shift->id, $wfh->id, $client->id, $pastGrace->id, $incident->id], array_column($lateness['late'], 'employee_id'));
        $this->assertSame('13:20', $lateness['late'][0]['in']);

        // Not clocked in: only the people with no punch; leave and the freelancer are not expected.
        $this->assertEqualsCanonicalizing([$notIn->id, $this->director->id], array_column($lateness['not_in'], 'employee_id'));

        // The tally: 5 late + 2 not in + 1 on time (inside grace) + 1 short day + 2 off (leave, freelancer) = 11.
        $this->assertSame(['late' => 5, 'not_in' => 2, 'on_time' => 1, 'short' => 1, 'off' => 2, 'total' => 11], $lateness['counts']);

        $page->assertSee('data-count-late="5"', false)->assertSee('data-count-total="11"', false)
            ->assertSee('data-count-short="1"', false)->assertSee('Short day')->assertSee('Kurang jam', false)
            ->assertSee('4 h 20 min')->assertSee('4 j 20 min', false)
            ->assertSee('more than 15 min after the start time')
            ->assertSee('lebih 15 minit selepas waktu mula')
            ->assertSee('Unverified')->assertSee('Clock server down')
            ->assertSee('/app/attendance-report?gran=day&amp;lens=late', false);
    }

    public function test_counts_add_up_and_equal_the_report_for_company_branch_department_and_team_scopes(): void
    {
        $north = Branch::create(['tenant_id' => $this->tenant()->id, 'name' => 'North', 'work_start' => '08:30:00', 'work_end' => '17:30:00']);
        $ops = Department::create(['tenant_id' => $this->tenant()->id, 'name' => 'Operations']);
        $fin = Department::create(['tenant_id' => $this->tenant()->id, 'name' => 'Finance']);
        $this->director->update(['department_id' => $ops->id]);

        $people = [
            // name, branch, department, reports to director, clock-in (null = none)
            ['A1', $this->branch, $ops, true, '09:40:00'],
            ['A2', $this->branch, $fin, false, '10:30:00'],
            ['A3', $this->branch, $ops, false, '08:55:00'],
            ['A4', $this->branch, $fin, true, null],
            ['B1', $north, $ops, false, '09:10:00'],
            ['B2', $north, $fin, true, '08:20:00'],
            ['B3', $north, $ops, false, null],
            ['B4', $north, $fin, false, '11:00:00'],
        ];
        foreach ($people as [$name, $branch, $dept, $mine, $in]) {
            $e = $this->staff($name, ['branch_id' => $branch->id, 'department_id' => $dept->id, 'reports_to_id' => $mine ? $this->director->id : null]);
            if ($in !== null) {
                $start = $branch->work_start;
                $this->stored($e, $in, $in > $start ? [] : ['status' => 'on_time', 'flags' => []]);
            }
        }

        foreach (['company', 'branch', 'department', 'team'] as $scope) {
            $this->director->user->tenants()->updateExistingPivot($this->tenant()->id, ['data_scope' => $scope]);
            // A fresh user: the cached tenants relation would keep the previous scope.
            $this->director->setRelation('user', $this->director->user->fresh());

            $report = $this->reportMinutes($this->director);
            $reportTotals = $this->actingInTenantAs($this->director)->get('/app/attendance-report?gran=day')->viewData('totals');
            $band = $this->actingInTenantAs($this->director)->get('/app/dash')->assertOk()->viewData('bands')['management']['lateness'];
            $page = $this->actingInTenantAs($this->director)->get('/app/management/exceptions')->assertOk()->viewData('mgmt')['lateness'];

            foreach (['band' => $band, 'page' => $page] as $where => $lateness) {
                $c = $lateness['counts'];
                $this->assertSame($c['total'], $c['late'] + $c['not_in'] + $c['on_time'] + $c['short'] + $c['off'], "{$scope} {$where}: counts do not add up");
                $this->assertEquals($report, $this->panelMinutes($lateness), "{$scope} {$where}: late people or minutes differ from the report");
                $this->assertSame($reportTotals['late'], $c['late'], "{$scope} {$where}: late count differs from the report");
            }
        }

        // Spot checks that the scopes really narrow: company 4 late, branch HQ 2, Operations 2, team 1.
        $expected = ['company' => 4, 'branch' => 2, 'department' => 2, 'team' => 1];
        foreach ($expected as $scope => $late) {
            $this->director->user->tenants()->updateExistingPivot($this->tenant()->id, ['data_scope' => $scope]);
            // A fresh user: the cached tenants relation would keep the previous scope.
            $this->director->setRelation('user', $this->director->user->fresh());
            $this->assertSame($late, $this->actingInTenantAs($this->director)->get('/app/dash')->viewData('bands')['management']['lateness']['counts']['late'], $scope);
        }
    }

    public function test_the_lateness_panel_costs_no_extra_query_per_person(): void
    {
        $queries = function (int $people): int {
            foreach (range(1, $people) as $i) {
                $this->stored($this->staff("Person {$people}-{$i}"), '09:50:00');
            }
            AttendanceIncident::create(['tenant_id' => $this->tenant()->id, 'starts_at' => self::TODAY.' 06:00:00', 'ends_at' => self::TODAY.' 06:30:00', 'note' => 'Early outage']);
            app(CurrentTenant::class)->set($this->tenant());
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(ManagementExceptions::class)->lateness(null);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->assertSame($queries(3), $queries(12));
    }

    public function test_on_a_public_holiday_or_a_day_off_nobody_is_listed_as_not_clocked_in(): void
    {
        $idle = $this->staff('Idle');
        $worker = $this->staff('Holiday Worker');
        PublicHoliday::create(['tenant_id' => $this->tenant()->id, 'date' => self::TODAY, 'name' => 'Merdeka (observed)']);
        $this->stored($worker, '09:40:00');

        $lateness = $this->actingInTenantAs($this->director)->get('/app/management/exceptions')->assertOk()->viewData('mgmt')['lateness'];
        $report = collect($this->actingInTenantAs($this->director)->get('/app/attendance-report?gran=day&lens=late')->viewData('rows'))->pluck('employeeId')->all();

        $this->assertSame([], $lateness['not_in']);
        $this->assertSame($report, array_column($lateness['late'], 'employee_id'));
        $this->assertSame($lateness['counts']['total'], array_sum(array_diff_key($lateness['counts'], ['total' => 0])));

        // Sunday: a day off.
        Carbon::setTestNow('2026-09-13 14:00:00');
        $lateness = $this->actingInTenantAs($this->director)->get('/app/management/exceptions')->assertOk()->viewData('mgmt')['lateness'];
        $this->assertSame([], $lateness['not_in']);
        $this->assertNotContains($idle->id, array_column($lateness['late'], 'employee_id'));
    }

    public function test_the_sentence_follows_a_zero_grace_setting(): void
    {
        $this->tenant()->update(['late_grace_minutes' => 0]);

        $this->actingInTenantAs($this->director)->get('/app/dash')->assertOk()
            ->assertSee('Late means clocking in after the start time')
            ->assertDontSee('more than 0 min');
    }

    public function test_the_digest_counts_late_people_only(): void
    {
        $this->staff('Not In');
        $this->stored($this->staff('Late One'), '09:40:00');
        $this->stored($this->staff('On Time'), '08:55:00', ['status' => 'on_time', 'flags' => []]);

        $this->artisan('management:digest')->run();

        // The band carries no overdue panel, and someone is late so no calm empty line.
        $this->actingInTenantAs($this->director)->get('/app/dash')->assertOk()
            ->assertDontSee('data-panel="overdue"', false)->assertDontSee('data-nobody-late', false);

        $payload = json_decode(DB::table('port_outbox')->where('tenant_id', $this->tenant()->id)->where('port', 'mail')->value('payload'), true);
        $this->assertStringStartsWith('1 people are late today.', $payload['body_en']);
    }

    public function test_a_day_with_nobody_late_shows_the_calm_empty_line(): void
    {
        $this->stored($this->staff('Early Bird'), '08:50:00', ['status' => 'on_time', 'flags' => []]);

        $this->actingInTenantAs($this->director)->get('/app/dash')->assertOk()
            ->assertSee('data-nobody-late', false)->assertSee('Nobody is late today.')
            ->assertSee('data-count-late="0"', false)
            // No short day today, so no short-day count in the strip.
            ->assertDontSee('data-count-short', false);
    }

    private function staff(string $name, array $attrs = []): Employee
    {
        return $this->person($name, 'employee', $attrs + ['branch_id' => $this->branch->id, 'work_arrangement' => 'office']);
    }

    private function punch(Employee $employee, string $at): void
    {
        app(CurrentTenant::class)->set($this->tenant());
        $result = app(ClockService::class)->clockIn($employee->fresh(), null, null, 'Traffic', 'selfies/x.jpg', Carbon::parse(self::TODAY.' '.$at));
        $this->assertSame('ok', $result['status'], json_encode($result));
    }

    /** A record as ClockService stores a late punch, for cases a live punch cannot set up. */
    private function stored(Employee $employee, string $clockIn, array $attrs = []): void
    {
        AttendanceRecord::create(array_merge([
            'tenant_id' => $this->tenant()->id, 'employee_id' => $employee->id, 'date' => self::TODAY,
            'clock_in' => $clockIn, 'expected_start' => '09:00:00', 'expected_end' => '18:00:00',
            'status' => 'late', 'type' => 'standard', 'flags' => ['late'],
        ], $attrs));
    }

    /** @return array<int, int|null> employee id => late minutes, as the report lists them for today */
    private function reportMinutes(Employee $viewer): array
    {
        return collect($this->actingInTenantAs($viewer)->get('/app/attendance-report?gran=day&lens=late')->assertOk()->viewData('rows'))
            ->mapWithKeys(fn (array $r) => [$r['employeeId'] => $r['lateMinutes']])->all();
    }

    /** @return array<int, int|null> */
    private function panelMinutes(array $lateness): array
    {
        return collect($lateness['late'])->mapWithKeys(fn (array $r) => [$r['employee_id'] => $r['minutes']])->all();
    }

    private function record(Employee $employee): AttendanceRecord
    {
        return AttendanceRecord::where('employee_id', $employee->id)->firstOrFail();
    }
}
