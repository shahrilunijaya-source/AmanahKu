<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\LeaveCalendarTool;
use App\Models\ApiClient;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkDayRule;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * leave_calendar end to end through the real route and middleware: the leave:read
 * scope, role narrowing (own calendar unless management/HR), tenant isolation, and
 * the day rules it shares with LockedDays.
 *
 * The week used is Mon 30 Nov to Sun 6 Dec 2026; Sat 5 Dec is the first Saturday of
 * December, the TOT half day on a tenant with tot_saturday.
 */
class LeaveCalendarToolTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Tenant $otherTenant;

    private User $hr;

    private User $staff;

    private Employee $staffEmp;

    private Employee $otherEmp;

    private Employee $otherTenantEmp;

    private LeaveType $annual;

    private LeaveType $medical;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'initials' => 'AL', 'tot_saturday' => true]);
        $this->otherTenant = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'initials' => 'BE']);

        app(CurrentTenant::class)->set($this->tenant);

        $this->hr = $this->userWithRole('hr', 'Ann Hassan');
        $this->staff = $this->userWithRole('employee', 'Staff Sam');
        $this->staffEmp = Employee::where('user_id', $this->staff->id)->sole();
        $this->otherEmp = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Other Omar', 'status' => 'active', 'workload' => 'green']);

        $this->annual = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual Leave']);
        $this->medical = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Medical Leave']);

        app(CurrentTenant::class)->set($this->otherTenant);
        $this->otherTenantEmp = Employee::create(['tenant_id' => $this->otherTenant->id, 'name' => 'Beta Ben', 'status' => 'active', 'workload' => 'green']);

        app(CurrentTenant::class)->set(null);
    }

    protected function tearDown(): void
    {
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    private function userWithRole(string $role, string $name, bool $withEmployee = true): User
    {
        $user = User::create(['name' => $name, 'email' => str_replace(' ', '.', strtolower($name)).'@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        if ($withEmployee) {
            Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => $name, 'status' => 'active', 'workload' => 'green']);
        }

        return $user;
    }

    /** @param list<string> $abilities */
    private function callTool(User $user, array $arguments, array $abilities = ['*']): TestResponse
    {
        return $this->callWithToken($user->mintApiToken($this->tenant, 'test', $abilities)->plainTextToken, $arguments);
    }

    private function callWithToken(string $plainTextToken, array $arguments): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/mcp/amanahku', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => app(LeaveCalendarTool::class)->name(), 'arguments' => $arguments],
        ], ['Authorization' => 'Bearer '.$plainTextToken]);
    }

    private function week(): array
    {
        return ['from' => '2026-11-30', 'to' => '2026-12-06'];
    }

    /** @return array<string, array<string, mixed>> the response's days keyed by date */
    private function days(TestResponse $response): array
    {
        $this->assertFalse((bool) $response->json('result.isError'), (string) $response->getContent());

        $data = json_decode($response->json('result.content.0.text'), true);

        return collect($data['days'])->keyBy('date')->all();
    }

    private function errorText(TestResponse $response): string
    {
        $this->assertTrue((bool) $response->json('result.isError'), (string) $response->getContent());

        return (string) $response->json('result.content.0.text');
    }

    private function leave(Employee $employee, LeaveType $type, string $from, string $to, string $status, ?string $half = null): LeaveRequest
    {
        return LeaveRequest::create([
            'tenant_id' => $employee->tenant_id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id,
            'date_from' => $from, 'date_to' => $to, 'half_day_period' => $half, 'days' => $half ? 0.5 : 1,
            'status' => $status, 'reason' => 'Family matter in Ipoh',
        ]);
    }

    public function test_refuses_a_token_without_leave_read(): void
    {
        $response = $this->callTool($this->staff, $this->week(), ['timesheets:read', 'board:read', 'tot:read']);

        $this->assertStringContainsString('leave:read', $this->errorText($response));
    }

    public function test_marks_working_days_the_first_saturday_days_off_and_holidays(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Cuti Peristiwa', 'date' => '2026-12-03']);

        $days = $this->days($this->callTool($this->staff, $this->week()));

        $this->assertSame(['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06'], array_keys($days));
        $this->assertSame(
            ['date' => '2026-11-30', 'weekday' => 'Mon', 'working_day' => true, 'capacity' => 100, 'work_percent' => 100, 'holiday' => null, 'leave' => []],
            $days['2026-11-30'],
        );
        $this->assertSame([false, 0, 0, 'Cuti Peristiwa'], [$days['2026-12-03']['working_day'], $days['2026-12-03']['capacity'], $days['2026-12-03']['work_percent'], $days['2026-12-03']['holiday']]);
        $this->assertSame([true, 50, 50], [$days['2026-12-05']['working_day'], $days['2026-12-05']['capacity'], $days['2026-12-05']['work_percent']]);
        $this->assertSame([false, 0, 'Sun'], [$days['2026-12-06']['working_day'], $days['2026-12-06']['capacity'], $days['2026-12-06']['weekday']]);
    }

    public function test_shows_approved_leave_with_type_and_portion_and_never_the_reason(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Cuti Peristiwa', 'date' => '2026-12-03']);
        $this->leave($this->staffEmp, $this->annual, '2026-12-02', '2026-12-03', 'approved');
        $this->leave($this->staffEmp, $this->medical, '2026-12-04', '2026-12-04', 'approved', 'pm');
        $this->leave($this->staffEmp, $this->annual, '2026-11-30', '2026-11-30', 'submitted');
        $this->leave($this->staffEmp, $this->annual, '2026-12-01', '2026-12-01', 'rejected');
        $this->leave($this->otherEmp, $this->annual, '2026-12-01', '2026-12-01', 'approved');

        $response = $this->callTool($this->staff, $this->week());
        $days = $this->days($response);

        $this->assertSame([['type' => 'Annual Leave', 'portion' => 'full', 'status' => 'approved']], $days['2026-12-02']['leave']);
        $this->assertSame([100, 0], [$days['2026-12-02']['capacity'], $days['2026-12-02']['work_percent']]);

        // A holiday outranks leave, as on the timesheet screen: nobody spends leave on one.
        $this->assertSame([[], 'Cuti Peristiwa', 0], [$days['2026-12-03']['leave'], $days['2026-12-03']['holiday'], $days['2026-12-03']['work_percent']]);

        $this->assertSame([['type' => 'Medical Leave', 'portion' => 'pm', 'status' => 'approved']], $days['2026-12-04']['leave']);
        $this->assertSame(50, $days['2026-12-04']['work_percent']);

        // Pending, rejected, and somebody else's leave stay out by default.
        $this->assertSame([[], 100], [$days['2026-11-30']['leave'], $days['2026-11-30']['work_percent']]);
        $this->assertSame([[], 100], [$days['2026-12-01']['leave'], $days['2026-12-01']['work_percent']]);

        $this->assertSame('Staff Sam', json_decode($response->json('result.content.0.text'), true)['employee']);
        $this->assertStringNotContainsString('Ipoh', (string) $response->getContent());
    }

    public function test_half_day_leave_on_the_first_saturday_takes_the_whole_half_day(): void
    {
        $this->leave($this->staffEmp, $this->annual, '2026-12-05', '2026-12-05', 'approved', 'am');

        $days = $this->days($this->callTool($this->staff, $this->week()));

        $this->assertSame([50, 0], [$days['2026-12-05']['capacity'], $days['2026-12-05']['work_percent']]);
    }

    public function test_pending_leave_is_listed_only_when_asked_and_never_lowers_work_percent(): void
    {
        $this->leave($this->staffEmp, $this->annual, '2026-11-30', '2026-11-30', 'submitted');
        $this->leave($this->staffEmp, $this->annual, '2026-12-01', '2026-12-01', 'verified', 'am');
        $this->leave($this->staffEmp, $this->annual, '2026-12-02', '2026-12-02', 'rejected');
        $this->leave($this->staffEmp, $this->annual, '2026-12-02', '2026-12-02', 'cancelled');

        $days = $this->days($this->callTool($this->staff, $this->week() + ['include_pending' => true]));

        $this->assertSame([['type' => 'Annual Leave', 'portion' => 'full', 'status' => 'submitted']], $days['2026-11-30']['leave']);
        $this->assertSame([['type' => 'Annual Leave', 'portion' => 'am', 'status' => 'verified']], $days['2026-12-01']['leave']);
        $this->assertSame([100, 100], [$days['2026-11-30']['work_percent'], $days['2026-12-01']['work_percent']]);
        $this->assertSame([], $days['2026-12-02']['leave']);
    }

    public function test_staff_and_line_managers_cannot_name_anyone(): void
    {
        $manager = $this->userWithRole('manager', 'Manager Mira');

        foreach ([$this->staff, $manager] as $caller) {
            foreach ([['employee' => 'Other Omar'], ['employee_id' => $this->otherEmp->id]] as $named) {
                $text = $this->errorText($this->callTool($caller, $this->week() + $named));

                $this->assertStringContainsString('Only management or HR', $text);
                $this->assertStringNotContainsString('Omar', $text);
            }
        }
    }

    public function test_hr_reads_someone_by_name_or_id_and_their_own_by_default(): void
    {
        $this->leave($this->staffEmp, $this->annual, '2026-12-01', '2026-12-01', 'approved');
        $this->leave($this->otherEmp, $this->medical, '2026-12-02', '2026-12-02', 'approved');

        $byName = $this->callTool($this->hr, $this->week() + ['employee' => 'Staff Sam']);
        $this->assertSame('Staff Sam', json_decode($byName->json('result.content.0.text'), true)['employee']);
        $this->assertSame('Annual Leave', $this->days($byName)['2026-12-01']['leave'][0]['type']);

        $byId = $this->days($this->callTool($this->hr, $this->week() + ['employee_id' => $this->otherEmp->id]));
        $this->assertSame('Medical Leave', $byId['2026-12-02']['leave'][0]['type']);
        $this->assertSame([], $byId['2026-12-01']['leave']);

        $own = $this->callTool($this->hr, $this->week());
        $this->assertSame('Ann Hassan', json_decode($own->json('result.content.0.text'), true)['employee']);
        $this->assertSame([], $this->days($own)['2026-12-01']['leave']);
    }

    public function test_hr_naming_nobody_or_somebody_in_another_tenant_is_refused(): void
    {
        $this->assertStringContainsString('No active staff member', $this->errorText($this->callTool($this->hr, $this->week() + ['employee' => 'Nobody Here'])));
        $this->assertStringContainsString('not found', $this->errorText($this->callTool($this->hr, $this->week() + ['employee_id' => $this->otherTenantEmp->id])));
        $this->assertStringContainsString('No active staff member', $this->errorText($this->callTool($this->hr, $this->week() + ['employee' => 'Beta Ben'])));
    }

    public function test_another_tenants_holidays_and_leave_never_show(): void
    {
        $type = LeaveType::create(['tenant_id' => $this->otherTenant->id, 'name' => 'Beta Leave']);
        PublicHoliday::create(['tenant_id' => $this->otherTenant->id, 'name' => 'Beta Day', 'date' => '2026-12-01']);
        $this->leave($this->otherTenantEmp, $type, '2026-12-02', '2026-12-02', 'approved');

        $days = $this->days($this->callTool($this->hr, $this->week()));

        $this->assertSame([null, 100], [$days['2026-12-01']['holiday'], $days['2026-12-01']['work_percent']]);
        $this->assertSame([], $days['2026-12-02']['leave']);
    }

    public function test_a_caller_without_an_employee_profile_is_told_so(): void
    {
        $nobody = $this->userWithRole('employee', 'No Profile', withEmployee: false);
        $hrWithoutProfile = $this->userWithRole('hr', 'Profileless Hr', withEmployee: false);

        $this->assertStringContainsString('No employee profile', $this->errorText($this->callTool($nobody, $this->week())));
        $this->assertStringContainsString('employee', $this->errorText($this->callTool($hrWithoutProfile, $this->week())));
        $this->assertSame('Staff Sam', json_decode($this->callTool($hrWithoutProfile, $this->week() + ['employee' => 'Staff Sam'])->json('result.content.0.text'), true)['employee']);
    }

    public function test_dates_with_a_time_or_offset_are_refused(): void
    {
        $this->leave($this->staffEmp, $this->annual, '2026-12-02', '2026-12-02', 'approved');

        foreach (['2026-11-30T00:00:00Z', '2026-11-30 00:00', 'next monday'] as $from) {
            $this->errorText($this->callTool($this->staff, ['from' => $from, 'to' => '2026-12-06']));
        }
    }

    public function test_two_approved_half_days_on_one_date_leave_nothing_to_log(): void
    {
        $this->leave($this->staffEmp, $this->annual, '2026-12-02', '2026-12-02', 'approved', 'am');
        $this->leave($this->staffEmp, $this->medical, '2026-12-02', '2026-12-02', 'approved', 'pm');

        $day = $this->days($this->callTool($this->staff, $this->week()))['2026-12-02'];

        $this->assertSame(['am', 'pm'], array_column($day['leave'], 'portion'));
        $this->assertSame(0, $day['work_percent']);
    }

    public function test_a_special_work_day_rule_sets_the_capacity(): void
    {
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id, 'weekday' => 6, 'weeks' => [1], 'counts' => WorkDayRule::FULL]);
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id, 'weekday' => 7, 'weeks' => [1], 'counts' => WorkDayRule::HALF]);

        $days = $this->days($this->callTool($this->staff, $this->week()));

        $this->assertSame([true, 100], [$days['2026-12-05']['working_day'], $days['2026-12-05']['capacity']]);
        $this->assertSame([true, 50], [$days['2026-12-06']['working_day'], $days['2026-12-06']['capacity']]);
    }

    public function test_an_app_key_must_name_someone_and_may_name_anyone(): void
    {
        $this->leave($this->staffEmp, $this->annual, '2026-12-01', '2026-12-01', 'approved');
        $plain = ApiClient::create(['tenant_id' => $this->tenant->id, 'name' => 'Track'])->mintKey(['leave:read'])->plainTextToken;

        $this->assertStringContainsString('Name whose calendar', $this->errorText($this->callWithToken($plain, $this->week())));
        $this->assertSame('Annual Leave', $this->days($this->callWithToken($plain, $this->week() + ['employee' => 'Staff Sam']))['2026-12-01']['leave'][0]['type']);
    }

    public function test_narrowed_exactly_like_timesheet_week_management_names_anyone_a_director_does_not(): void
    {
        $management = $this->userWithRole('management', 'Mona Manan');
        $director = $this->userWithRole('director', 'Dina Daud');

        $this->assertSame('Staff Sam', json_decode($this->callTool($management, $this->week() + ['employee' => 'Staff Sam'])->json('result.content.0.text'), true)['employee']);
        $this->assertStringContainsString('Only management or HR', $this->errorText($this->callTool($director, $this->week() + ['employee' => 'Staff Sam'])));
        $this->assertSame('Dina Daud', json_decode($this->callTool($director, $this->week())->json('result.content.0.text'), true)['employee']);
    }

    public function test_the_range_is_capped_at_62_days_and_must_run_forwards(): void
    {
        $this->assertCount(62, $this->days($this->callTool($this->staff, ['from' => '2026-11-01', 'to' => '2027-01-01'])));
        $this->assertStringContainsString('62', $this->errorText($this->callTool($this->staff, ['from' => '2026-11-01', 'to' => '2027-01-02'])));
        $this->assertTrue((bool) $this->callTool($this->staff, ['from' => '2026-12-06', 'to' => '2026-11-30'])->json('result.isError'));
    }
}
