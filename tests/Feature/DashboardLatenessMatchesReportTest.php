<?php

namespace Tests\Feature;

use App\Attendance\ClockService;
use App\Models\AttendanceIncident;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmploymentType;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\Shift;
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

        $report = collect($this->actingInTenantAs($this->director)->get('/app/attendance-report?gran=day&lens=late')->assertOk()->viewData('rows'))
            ->mapWithKeys(fn (array $r) => [$r['employeeId'] => $r['lateMinutes']])->all();
        $page = $this->actingInTenantAs($this->director)->get('/app/management/exceptions')->assertOk();
        $lateness = $page->viewData('mgmt')['lateness'];
        $panel = collect($lateness['late'])->mapWithKeys(fn (array $r) => [$r['employee_id'] => $r['minutes']])->all();

        // The report: past grace, WFH, client, the shift (stored late) and the incident punch.
        $this->assertEqualsCanonicalizing([$pastGrace->id, $wfh->id, $client->id, $incident->id, $shift->id], array_keys($report));

        // The panel: the same people and minutes, less the incident punch, shown Unverified instead.
        $expected = array_diff_key($report, [$incident->id => true]);
        $sortedPanel = $panel;
        ksort($expected);
        ksort($sortedPanel);
        $this->assertSame($expected, $sortedPanel);
        $this->assertEquals([$pastGrace->id => 40, $wfh->id => 65, $client->id => 50, $shift->id => 260], $panel);
        $this->assertSame([$incident->id], array_column($lateness['unverified'], 'employee_id'));
        $this->assertSame(['Unverified'], array_column($lateness['unverified'], 'status_en'));

        // Most minutes first: shift 260, wfh 65, client 50, past grace 40.
        $this->assertSame([$shift->id, $wfh->id, $client->id, $pastGrace->id], array_keys($panel));
        $this->assertSame('Late 4h20m', $lateness['late'][0]['status_en']);
        $this->assertSame('Lewat 4j20m', $lateness['late'][0]['status_ms']);

        // Not clocked in: only the person with no punch; leave, freelancer and director's own row aside.
        $this->assertContains($notIn->id, array_column($lateness['not_in'], 'employee_id'));
        foreach ([$onLeave, $exempt, $inGrace, $short] as $person) {
            $this->assertNotContains($person->id, array_column($lateness['not_in'], 'employee_id'), "{$person->name} listed as not clocked in");
            $this->assertArrayNotHasKey($person->id, $panel, "{$person->name} listed as late");
        }

        // The title counts late people only, and the text names the setting's grace.
        $page->assertSee('data-late-count', false)
            ->assertSeeInOrder(['data-late-count', '>4<'], false)
            ->assertSee('more than 15 minutes after the start time')
            ->assertSee('lebih 15 minit selepas waktu mula')
            ->assertDontSee('No grace applied')
            ->assertSee('/app/attendance-report?gran=day&amp;lens=late', false);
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
            ->assertDontSee('more than 0 minutes');
    }

    public function test_the_digest_counts_late_people_only(): void
    {
        $this->staff('Not In');
        $this->stored($this->staff('Late One'), '09:40:00');
        $this->stored($this->staff('On Time'), '08:55:00', ['status' => 'on_time', 'flags' => []]);

        $this->artisan('management:digest')->run();

        $payload = json_decode(DB::table('port_outbox')->where('tenant_id', $this->tenant()->id)->where('port', 'mail')->value('payload'), true);
        $this->assertStringStartsWith('1 people are late today.', $payload['body_en']);
    }

    private function staff(string $name, array $attrs = []): Employee
    {
        return $this->person($name, 'employee', ['branch_id' => $this->branch->id, 'work_arrangement' => 'office'] + $attrs);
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

    private function record(Employee $employee): AttendanceRecord
    {
        return AttendanceRecord::where('employee_id', $employee->id)->firstOrFail();
    }
}
