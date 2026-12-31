<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The Approvals section of the menu: who sees and opens it (the same server tests the pages
 * use, not a role list), that every old address still opens the right place, and that the red
 * numbers come from the same sources as the pages, per person and per company.
 */
class ApprovalsMenuTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private LeaveType $type;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-08-28 10:00:00');
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->type = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 18]);
    }

    private function member(string $role, string $name, ?int $reportsToId = null, ?Tenant $tenant = null): Employee
    {
        $tenant ??= $this->tenant;
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => $role]);
        $e = Employee::create([
            'tenant_id' => $tenant->id, 'user_id' => $user->id, 'name' => $name,
            'status' => 'active', 'workload' => 'green', 'reports_to_id' => $reportsToId,
        ]);
        foreach (LeaveType::where('tenant_id', $tenant->id)->get() as $t) {
            LeaveBalance::firstOrCreate(['employee_id' => $e->id, 'leave_type_id' => $t->id], ['balance' => 30]);
        }

        return $e;
    }

    private function as(Employee $e, ?Tenant $tenant = null): self
    {
        $this->actingAs($e->user)->withSession(['current_tenant' => ($tenant ?? $this->tenant)->id]);

        return $this;
    }

    private function leave(Employee $who, string $status = 'submitted'): LeaveRequest
    {
        return LeaveRequest::create([
            'tenant_id' => $who->tenant_id, 'employee_id' => $who->id, 'leave_type_id' => $this->type->id,
            'date_from' => '2026-09-01', 'date_to' => '2026-09-02', 'days' => 2, 'status' => $status,
        ]);
    }

    // --- Point 2: access by the server tests, not a role list -----------------

    public function test_staff_with_nobody_reporting_to_them_get_no_queues_and_are_refused_by_address(): void
    {
        $staff = $this->member('employee', 'Plain Staff');

        foreach (['approvals-leave', 'approvals-claims', 'approvals-timesheet'] as $screen) {
            $this->as($staff)->get("/app/$screen")->assertForbidden();
        }

        $this->as($staff)->get('/app/dash')->assertOk()
            ->assertDontSee('uj-k-approvals', false)
            ->assertDontSee('/app/approvals-leave', false);
    }

    public function test_staff_with_a_direct_report_keep_the_leave_and_timesheet_queues_but_not_claims(): void
    {
        $lead = $this->member('employee', 'Team Lead');
        $this->member('employee', 'Report', $lead->id);

        $this->as($lead)->get('/app/approvals-leave')->assertOk()->assertViewHas('screen', 'approvals-leave');
        $this->as($lead)->get('/app/approvals-timesheet')->assertOk()->assertViewHas('screen', 'approvals-timesheet');
        $this->as($lead)->get('/app/approvals-claims')->assertForbidden();

        $menu = $this->as($lead)->get('/app/dash')->assertOk();
        $menu->assertSee('/app/approvals-leave', false)->assertSee('/app/approvals-timesheet', false)
            ->assertDontSee('/app/approvals-claims', false);
    }

    public function test_manager_hr_and_management_open_all_three_queues(): void
    {
        foreach (['manager', 'hr', 'management', 'director'] as $role) {
            $person = $this->member($role, ucfirst($role));
            // The leave queue is for approver roles or anyone with a direct report (canReviewAnything).
            $this->member('employee', "{$role} report", $person->id);
            foreach (['approvals-leave', 'approvals-claims', 'approvals-timesheet'] as $screen) {
                $this->as($person)->get("/app/$screen")->assertOk();
            }
        }
    }

    // --- Point 3: every old address still opens the right place ---------------

    public function test_old_queue_addresses_open_the_new_approvals_pages_for_people_who_may_use_them(): void
    {
        $manager = $this->member('manager', 'Manager');
        $this->member('employee', 'Report', $manager->id);

        $this->as($manager)->get('/app/leave?tab=approvals')->assertOk()->assertViewHas('screen', 'approvals-leave');
        $this->as($manager)->get('/app/claims?tab=approvals')->assertOk()->assertViewHas('screen', 'approvals-claims');
        // The HR-menu address stays closed to a plain manager, as today.
        $this->as($manager)->get('/app/claims-approvals')->assertForbidden();
        $this->as($manager)->get('/app/claim-approvals')->assertOk()->assertViewHas('screen', 'approvals-claims');
        $this->as($manager)->get('/app/timesheet-reports?tab=approve')->assertOk()->assertViewHas('screen', 'approvals-timesheet');
    }

    public function test_old_all_claims_address_opens_all_claims_for_hr(): void
    {
        $hr = $this->member('hr', 'HR');

        $this->as($hr)->get('/app/claims?tab=all')->assertOk()->assertViewHas('screen', 'claims-all');
        $this->as($hr)->get('/app/claims-approvals')->assertOk()->assertViewHas('screen', 'approvals-claims');
    }

    public function test_old_queue_addresses_for_people_without_access_open_their_own_page_not_the_queue(): void
    {
        $staff = $this->member('employee', 'Plain Staff');

        $this->as($staff)->get('/app/leave?tab=approvals')->assertOk()->assertViewHas('screen', 'leave');
        $this->as($staff)->get('/app/claims?tab=approvals')->assertOk()->assertViewHas('screen', 'claims');
    }

    public function test_approver_notifications_point_at_the_approvals_page(): void
    {
        $manager = $this->member('manager', 'Manager');
        $report = $this->member('employee', 'Reportee', $manager->id);

        $this->as($report)->post('/app/leave', [
            'reason' => 'Family matters.', 'leave_type_id' => $this->type->id,
            'date_from' => '2026-09-10', 'date_to' => '2026-09-11',
        ])->assertRedirect();

        $this->assertDatabaseHas('app_notifications', [
            'user_id' => $manager->user_id, 'url' => route('app.screen', 'approvals-leave'),
        ]);
    }

    // --- Point 5: the red numbers, per person and per company ------------------

    public function test_the_leave_number_counts_only_what_waits_for_this_person(): void
    {
        $manager = $this->member('manager', 'Manager');
        $report = $this->member('employee', 'Reportee', $manager->id);
        $stranger = $this->member('employee', 'Stranger');
        $this->leave($report);
        $this->leave($report);
        $this->leave($stranger);

        $this->as($manager)->get('/app/dash')->assertOk()
            ->assertSee('uj-nav-wait', false)
            ->assertSeeInOrder(['data-nav-badge="approvals-leave"', 'uj-nav-wait', '>2<'], false);
        // The report has nothing to act on.
        $this->as($report)->get('/app/dash')->assertOk()->assertDontSee('data-nav-badge="approvals-leave"', false);
    }

    public function test_the_number_is_per_company(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $manager = $this->member('manager', 'Manager');
        $report = $this->member('employee', 'Reportee', $manager->id);
        $this->leave($report);

        // The same person is a manager in the other company with nothing waiting there.
        $manager->user->tenants()->attach($other->id, ['role' => 'manager']);
        Employee::create(['tenant_id' => $other->id, 'user_id' => $manager->user_id, 'name' => 'Manager', 'status' => 'active', 'workload' => 'green']);

        $this->as($manager, $other)->get('/app/dash')->assertOk()
            ->assertDontSeeText('2 leave requests waiting')
            ->assertDontSee('data-nav-badge="approvals-leave"><span class="uj-nav-wait"', false);
    }

    public function test_the_menu_adds_a_fixed_number_of_queries_however_many_rows_wait(): void
    {
        $manager = $this->member('manager', 'Manager');
        $report = $this->member('employee', 'Reportee', $manager->id);
        $this->leave($report);
        $this->as($manager)->get('/app/dash')->assertOk(); // warm caches

        $count = function () use ($manager): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->as($manager)->get('/app/dash')->assertOk();

            return count(DB::getQueryLog());
        };
        $few = $count();
        foreach (range(1, 25) as $i) {
            $this->leave($report);
        }
        $many = $count();

        $this->assertSame($few, $many, 'The menu numbers must not cost a query per waiting row.');
    }
}
