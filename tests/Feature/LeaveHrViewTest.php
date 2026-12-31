<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Support\LeaveFacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * SPEC-20261230-leave-hr-view: HR sees on every leave row which year's balance paid for
 * it, when it was applied, when and by whom it was decided, and who a pending one waits
 * for, by name. Display only: nothing here changes how leave is counted or charged.
 */
class LeaveHrViewTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private LeaveType $annual;

    private LeaveType $emergency;

    private LeaveType $replacement;

    private LeaveType $unpaid;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 09:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->annual = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 14]);
        $this->emergency = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Emergency', 'entitlement' => 0,
            'is_unplanned' => true, 'deducts_from_leave_type_id' => $this->annual->id,
        ]);
        $this->replacement = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Replacement', 'entitlement' => 0, 'is_hr_granted_only' => true]);
        $this->unpaid = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Unpaid', 'entitlement' => 0, 'is_unpaid' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $role, string $name, ?int $reportsTo = null): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'reports_to_id' => $reportsTo,
            'name' => $name, 'status' => 'active', 'workload' => 'green', 'joined_at' => '2024-03-01',
        ]);
    }

    private function screenAs(Employee $viewer, string $query = ''): TestResponse
    {
        return $this->actingAs($viewer->user)->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/leave?tab=approvals'.$query);
    }

    private function leave(Employee $who, array $attrs): LeaveRequest
    {
        return LeaveRequest::create($attrs + [
            'tenant_id' => $this->tenant->id, 'employee_id' => $who->id, 'leave_type_id' => $this->annual->id,
            'date_from' => '2026-12-14', 'date_to' => '2026-12-14', 'days' => 1, 'status' => 'approved',
            'reason' => 'Family', 'created_at' => '2026-12-01 10:00:00',
        ]);
    }

    /** @return array{hr: Employee, director: Employee, manager: Employee, staff: Employee} */
    private function office(): array
    {
        $director = $this->member('director', 'Dina Director');
        $manager = $this->member('manager', 'Maya Manager', $director->id);

        return [
            'hr' => $this->member('hr', 'Hana HR', $director->id),
            'director' => $director,
            'manager' => $manager,
            'staff' => $this->member('employee', 'Sam Staff', $manager->id),
        ];
    }

    private function approved(Employee $who, Employee $by, array $attrs = []): LeaveRequest
    {
        return $this->leave($who, $attrs + ['approved_by_id' => $by->id, 'approved_at' => '2026-12-02 15:30:00', 'verified_at' => '2026-12-02 09:00:00']);
    }

    public function test_approved_rows_say_which_year_paid_and_who_approved_when(): void
    {
        ['hr' => $hr, 'director' => $director, 'staff' => $staff] = $this->office();
        // Approved before charges were recorded: came off 2026.
        $this->approved($staff, $director, ['reason' => 'Old approval']);
        // New code, across 31 December: each year paid its own days.
        $this->approved($staff, $director, ['reason' => 'Across new year', 'date_from' => '2026-12-28', 'date_to' => '2027-01-05', 'days' => 5,
            'charged' => [[$this->annual->id, 2026, 2.0], [$this->annual->id, 2027, 3.0]]]);
        $this->approved($staff, $director, ['reason' => 'Half day', 'date_from' => '2026-12-21', 'date_to' => '2026-12-21', 'days' => 0.5,
            'half_day_period' => 'am', 'charged' => [[$this->annual->id, 2026, 0.5]]]);

        $this->screenAs($hr)->assertOk()
            ->assertSee('From balance:')
            ->assertSee('Daripada baki:')
            ->assertSee('>Annual 2026</b>', false)
            ->assertSee('Annual · 2026: 2 days, 2027: 3 days')
            ->assertSee('Cuti tahunan · 2026: 2 hari, 2027: 3 hari')
            ->assertSee('Applied</span> 01/12/2026', false)
            ->assertSee('Approved</span> 02/12/2026', false)
            ->assertSee('by</span> Dina Director', false)
            // Time stays in the fold, on the timeline.
            ->assertSee('2 Dec 2026, 3:30pm')
            ->assertDontSee('2027 leave, paid from 2026</small>', false);
    }

    public function test_emergency_replacement_and_a_split_with_unpaid_days_name_their_balance(): void
    {
        ['hr' => $hr, 'director' => $director, 'staff' => $staff] = $this->office();
        $this->approved($staff, $director, ['leave_type_id' => $this->emergency->id, 'charged' => [[$this->annual->id, 2026, 1.0]]]);
        $this->approved($staff, $director, ['leave_type_id' => $this->replacement->id, 'date_from' => '2026-12-15', 'date_to' => '2026-12-15', 'charged' => [[$this->replacement->id, null, 1.0]]]);
        $split = $this->approved($staff, $director, ['date_from' => '2026-12-16', 'date_to' => '2026-12-16', 'charged' => [[$this->annual->id, 2026, 1.0]]]);
        $this->approved($staff, $director, ['part_of_id' => $split->id, 'leave_type_id' => $this->unpaid->id, 'date_from' => '2026-12-17', 'date_to' => '2026-12-18', 'days' => 2, 'charged' => []]);

        $facts = new LeaveFacts;
        $rows = LeaveRequest::with(['leaveType', 'parts.leaveType'])->whereNull('part_of_id')->orderBy('id')->get();
        $this->assertSame('Annual 2026', $facts->fromBalance($rows[0])['en'], 'Emergency is paid from Annual.');
        $this->assertSame('Replacement', $facts->fromBalance($rows[1])['en'], 'Replacement has no year.');
        $this->assertSame('Annual · 2026: 1 day, Unpaid: 2 days', $facts->fromBalance($rows[2])['en']);
        $this->assertSame('Cuti tahunan · 2026: 1 hari, Tanpa gaji: 2 hari', $facts->fromBalance($rows[2])['ms']);

        $this->screenAs($hr)->assertOk()
            ->assertSee('Annual · 2026: 1 day, Unpaid: 2 days')
            ->assertSee('>Replacement</b>', false);
    }

    public function test_uncharged_leave_that_ended_before_2026_names_no_balance_year(): void
    {
        ['hr' => $hr, 'director' => $director, 'staff' => $staff] = $this->office();
        $this->approved($staff, $director, ['reason' => 'Year 2025', 'date_from' => '2025-06-02', 'date_to' => '2025-06-03', 'days' => 2]);
        $this->approved($staff, $director, ['reason' => 'Into 2026', 'date_from' => '2025-12-31', 'date_to' => '2026-01-02', 'days' => 2]);
        $this->approved($staff, $director, ['reason' => 'Year 2026']);
        $this->approved($staff, $director, ['reason' => 'Year 2027', 'date_from' => '2027-01-04', 'date_to' => '2027-01-04']);

        $facts = new LeaveFacts;
        $rows = LeaveRequest::with(['leaveType', 'parts.leaveType'])->orderBy('id')->get();
        $this->assertNull($facts->fromBalance($rows[0]), '2025 leave with no charge: which balance paid is not known.');
        $this->assertSame('Annual 2026', $facts->fromBalance($rows[1])['en'], '2025 into 2026 stays 2026.');
        $this->assertSame('Annual 2026', $facts->fromBalance($rows[2])['en']);
        $this->assertSame('Annual 2026', $facts->fromBalance($rows[3])['en']);
        $this->assertTrue($facts->fromBalance($rows[3])['early']);

        // On the Approved list the 2025 row has its type and dates and no From balance line.
        $this->screenAs($hr, '&st=approved')->assertOk()
            ->assertSeeInOrder(['02/06/2025 – 03/06/2025', 'Annual', '>Approved</span>'], false);
        $this->assertSame(3, substr_count($this->screenAs($hr, '&st=approved')->getContent(), 'From balance:</span>'));

        // Profile history: the same, three From balance lines for four approved requests.
        $profile = $this->actingAs($hr->user)->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/profile?emp='.$staff->id)->assertOk()->getContent();
        $this->assertSame(3, substr_count($profile, 'From balance:</span>'));
    }

    public function test_2027_leave_paid_from_2026_is_marked_in_words(): void
    {
        ['hr' => $hr, 'director' => $director, 'staff' => $staff] = $this->office();
        $this->approved($staff, $director, ['reason' => 'January trip', 'date_from' => '2027-01-04', 'date_to' => '2027-01-05', 'days' => 2]);

        $this->screenAs($hr)->assertOk()
            ->assertSee('>Annual 2026</b>', false)
            ->assertSee('2027 leave, paid from 2026</small>', false)
            ->assertSee('Cuti 2027, dibayar daripada baki 2026');
    }

    public function test_hr_and_directors_can_list_2027_leave_paid_from_2026_others_cannot(): void
    {
        ['hr' => $hr, 'director' => $director, 'manager' => $manager, 'staff' => $staff] = $this->office();
        $management = $this->member('management', 'Mo Management');
        $this->approved($staff, $director, ['reason' => 'January trip', 'date_from' => '2027-01-04', 'date_to' => '2027-01-05', 'days' => 2]);
        $this->approved($staff, $director, ['reason' => 'December rest']);
        // Charged by the new code: not a candidate.
        $this->approved($staff, $director, ['reason' => 'Charged right', 'date_from' => '2027-01-07', 'date_to' => '2027-01-07', 'charged' => [[$this->annual->id, 2027, 1.0]]]);

        foreach ([$hr, $director] as $viewer) {
            $this->screenAs($viewer)->assertOk()
                ->assertSee('2027 leave paid from 2026')
                ->assertSeeInOrder(['2027 leave paid from 2026', '<b>1</b>'], false)
                ->assertSee('December rest');

            $this->screenAs($viewer, '&st=approved&early=1')->assertOk()
                ->assertSee('January trip')
                ->assertDontSee('December rest')
                ->assertDontSee('Charged right')
                ->assertSee('Show all approved');
        }

        // Same rule as leave:correct-year-charges: it lists the same one request.
        $this->artisan('leave:correct-year-charges')->expectsOutputToContain('Sam Staff')->assertSuccessful();

        foreach ([$management, $manager] as $viewer) {
            $this->screenAs($viewer, '&st=approved&early=1')->assertOk()
                ->assertDontSee('2027 leave paid from 2026')
                ->assertSee('December rest');
        }
    }

    public function test_declined_and_cancelled_rows_say_when_and_by_whom(): void
    {
        ['hr' => $hr, 'manager' => $manager, 'staff' => $staff] = $this->office();
        $this->leave($staff, ['status' => 'rejected', 'rejected_by_id' => $manager->id, 'rejected_at' => '2026-12-03 11:00:00', 'reason' => 'Busy week']);
        $cancelled = $this->leave($staff, ['status' => 'cancelled', 'reason' => 'Plans changed', 'date_from' => '2026-12-22', 'date_to' => '2026-12-22']);
        $cancelled->forceFill(['updated_at' => '2026-12-04 08:00:00'])->saveQuietly();

        $this->screenAs($hr)->assertOk()
            ->assertSee('Declined</span> 03/12/2026', false)
            ->assertSee('by</span> Maya Manager', false)
            ->assertSee('Cancelled</span> 04/12/2026', false)
            ->assertSee('by</span> Sam Staff', false);
    }

    public function test_pending_rows_name_who_they_wait_for(): void
    {
        ['hr' => $hr, 'director' => $director, 'manager' => $manager, 'staff' => $staff] = $this->office();
        $second = $this->member('manager', 'Sid Second', $director->id);
        $staff->additionalManagers()->attach($second->id);
        $this->leave($staff, ['status' => 'submitted', 'reason' => 'Two superiors', 'created_at' => '2026-12-28 09:00:00']);

        $orphan = $this->member('employee', 'Olly Orphan');
        $this->leave($orphan, ['status' => 'submitted', 'reason' => 'Nobody above', 'created_at' => now()]);

        $leaver = $this->member('manager', 'Lee Leaver', $director->id);
        $leftBehind = $this->member('employee', 'Lou Left', $leaver->id);
        $leaver->update(['archived_at' => now()]);
        $this->leave($leftBehind, ['status' => 'submitted', 'reason' => 'Superior gone']);

        $verified = $this->member('employee', 'Vic Verified', $manager->id);
        $this->leave($verified, ['status' => 'verified', 'verified_by_id' => $manager->id, 'verified_at' => now(), 'reason' => 'Verified one']);

        $this->screenAs($hr)->assertOk()
            ->assertSee('Waiting for Maya Manager, Sid Second')
            ->assertSee('Menunggu Maya Manager, Sid Second')
            ->assertSee('No superior recorded.')
            ->assertSee('HR: set Reports to on their profile.')
            ->assertSee('Superior Lee Leaver has left.')
            ->assertSee('HR: set a new Reports to on their profile.')
            ->assertSee('HR: tetapkan Melapor kepada di profil mereka.')
            ->assertSee('Waiting for management')
            ->assertSee('Applied</span> 28/12/2026', false)
            ->assertSee('to verify · 2 days', false)
            ->assertSee('untuk disahkan · 2 hari', false)
            ->assertSee('to verify · today', false)
            ->assertSee('untuk disahkan · hari ini', false)
            // The timeline in the fold names them too, instead of "not yet".
            ->assertSeeInOrder(['Verified by superior', 'pending', 'Maya Manager, Sid Second'], false);

        // The superior reads their own name as "you".
        $this->screenAs($director)->assertOk()->assertSee('Waiting for Maya Manager, Sid Second');
    }

    public function test_decision_buttons_sit_by_the_balance_with_a_labelled_tick_and_a_busy_lock(): void
    {
        ['director' => $director, 'manager' => $manager, 'staff' => $staff] = $this->office();
        $verified = $this->leave($staff, ['status' => 'verified', 'verified_by_id' => $manager->id, 'verified_at' => now(), 'reason' => 'Ready to approve', 'date_from' => '2027-01-11', 'date_to' => '2027-01-11']);
        $other = $this->member('employee', 'Tia Team', $manager->id);
        $submitted = $this->leave($other, ['status' => 'submitted', 'reason' => 'To verify', 'created_at' => now(), 'date_from' => '2027-01-12', 'date_to' => '2027-01-12']);

        // Director approves: green Approve with a tick, outlined Decline with a cross, both lock on the first press.
        $this->screenAs($director)->assertOk()
            ->assertSeeInOrder(['uj-ap-pick', 'aria-label="Select Sam Staff"', 'uj-ap-decide', 'uj-ap-btns', 'uj-ap-yes', 'Approve', 'uj-ap-no', 'Decline'], false)
            ->assertSee('Pilih Sam Staff')
            ->assertSee(':disabled="busy"', false)
            ->assertSee(route('leave.approve', $verified), false)
            ->assertSee(route('leave.reject', $verified), false)
            // The bulk bar uses the same green button.
            ->assertSeeInOrder([route('leave.bulk-approve'), 'uj-ap-yes'], false);

        // The manager verifies their own team's request with the same buttons.
        $this->screenAs($manager)->assertOk()
            ->assertSeeInOrder(['aria-label="Select Tia Team"', 'uj-ap-yes', 'Verify', 'uj-ap-no'], false)
            ->assertSee(route('leave.verify', $submitted), false);

        // Plain staff: no decision buttons at all.
        $this->screenAs($staff)->assertOk()
            ->assertDontSee('uj-ap-yes', false)
            ->assertDontSee(route('leave.approve', $verified), false);
    }

    public function test_group_header_names_the_number_and_shows_both_years_balance(): void
    {
        ['hr' => $hr, 'director' => $director, 'staff' => $staff] = $this->office();
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 3]);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 14]);
        $this->approved($staff, $director, ['days' => 10, 'date_to' => '2026-12-25']);
        $this->approved($staff, $director, ['days' => 4.5, 'date_from' => '2026-12-28', 'date_to' => '2026-12-31']);

        $this->screenAs($hr)->assertOk()
            ->assertSee('Approved leave:')
            ->assertSee('Cuti diluluskan:')
            ->assertSee('14.5')
            ->assertSee('Annual balance 2026: 3 · 2027: 14')
            ->assertSee('Baki cuti tahunan 2026: 3 · 2027: 14')
            ->assertDontSee('>Total</span>', false);
    }

    public function test_opted_out_next_year_says_not_entitled(): void
    {
        ['hr' => $hr, 'director' => $director, 'staff' => $staff] = $this->office();
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 2]);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 0, 'opted_out' => true]);
        $this->approved($staff, $director);
        $this->approved($staff, $director, ['date_from' => '2026-12-15', 'date_to' => '2026-12-15']);

        $this->screenAs($hr)->assertOk()->assertSee('Annual balance 2026: 2 · 2027: not entitled');
    }

    public function test_on_4_january_the_old_approval_still_reads_2026_and_hr_direct_to_directors_is_explained(): void
    {
        ['hr' => $hr, 'director' => $director, 'staff' => $staff] = $this->office();
        $this->approved($staff, $director, ['reason' => 'January trip', 'date_from' => '2027-01-04', 'date_to' => '2027-01-05', 'days' => 2]);
        // HR reports to the directors: opened already verified, nobody recorded as verifier.
        $this->leave($hr, ['status' => 'verified', 'verified_at' => '2026-12-29 10:00:00', 'reason' => 'HR own leave']);
        // Approved without verification in time.
        $this->approved($staff, $director, ['reason' => 'Shortcut', 'verified_at' => null, 'date_from' => '2026-12-10', 'date_to' => '2026-12-10']);
        Carbon::setTestNow('2027-01-04 09:00:00');

        $this->screenAs($director)->assertOk()
            ->assertSee('2027 leave, paid from 2026</small>', false)
            ->assertSee('Waiting for management')
            ->assertSee('Not verified in time');
    }

    public function test_a_manager_sees_only_their_team_and_plain_staff_get_no_approvals(): void
    {
        ['director' => $director, 'manager' => $manager, 'staff' => $staff] = $this->office();
        $outsider = $this->member('employee', 'Otto Outside', $director->id);
        $this->approved($staff, $director, ['reason' => 'Team leave']);
        $this->approved($outsider, $director, ['reason' => 'Not your team']);

        $this->screenAs($manager)->assertOk()
            ->assertSee('Team leave')
            ->assertDontSee('Not your team')
            ->assertSee('by</span> Dina Director', false);

        $this->screenAs($staff)->assertOk()
            ->assertDontSee('Not your team')
            ->assertDontSee('From balance:');
    }

    public function test_profile_shows_both_years_and_history_with_balance_and_approver(): void
    {
        ['hr' => $hr, 'director' => $director, 'staff' => $staff] = $this->office();
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 3]);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 14]);
        $this->approved($staff, $director, ['date_from' => '2027-01-04', 'date_to' => '2027-01-05', 'days' => 2]);

        $res = $this->actingAs($hr->user)->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/profile?emp='.$staff->id)->assertOk();
        $res->assertSee('2026 &amp; 2027', false)
            ->assertSeeInOrder(['>2026</span> 3', '>2027</span> 14'], false)
            ->assertSee('Annual 2026')
            ->assertSee('2027 leave, paid from 2026')
            ->assertSee('Applied</span> 01/12/2026', false)
            ->assertSee('Approved</span> 02/12/2026', false)
            ->assertSee('Dina Director');

        // In January, with nothing booked in 2028, only this year's balance.
        Carbon::setTestNow('2027-01-04 09:00:00');
        $this->actingAs($hr->user)->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/profile?emp='.$staff->id)->assertOk()
            ->assertDontSee('2027 &amp; 2028', false);
    }

    public function test_queries_do_not_grow_with_rows(): void
    {
        ['hr' => $hr, 'director' => $director, 'manager' => $manager] = $this->office();
        // Same people both times (opening each person's year is per person, not per row):
        // only the number of rows grows.
        $people = collect(range(1, 8))->map(function (int $i) use ($manager) {
            $person = $this->member('employee', "Person {$i}", $manager->id);
            LeaveBalance::create(['employee_id' => $person->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 5]);

            return $person;
        });
        $add = function ($group) use ($director, $manager): void {
            foreach ($group as $person) {
                $this->approved($person, $director, ['leave_type_id' => $this->emergency->id, 'charged' => [[$this->annual->id, 2026, 1.0]]]);
                $this->approved($person, $director, ['date_from' => '2027-01-04', 'date_to' => '2027-01-04']);
                $this->leave($person, ['status' => 'rejected', 'rejected_by_id' => $manager->id, 'rejected_at' => now()]);
                // Sent today, so still with the manager: HR reads it, with the superior's name.
                // (A row HR can act on runs the approve preview, LeaveLedger::plan(), per row;
                // that predates this view and is left as it is.)
                $this->leave($person, ['status' => 'submitted', 'date_from' => '2027-01-11', 'date_to' => '2027-01-11', 'created_at' => now()]);
            }
        };
        $count = function () use ($hr): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->screenAs($hr)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $add($people->take(2));
        // The first visit opens this year's balance rows; count from the second.
        $count();
        $few = $count();
        $add($people->skip(2));
        $many = $count();

        $this->assertSame($few, $many, "Queries grew with rows: {$few} for 2 people, {$many} for 8.");
    }
}
