<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Leave policy: Annual is planned leave that needs advance notice; Emergency is
 * unplanned, is not its own entitlement, and deducts from the Annual balance.
 * Plus the management/HR leave report and its access gate.
 */
class LeavePolicyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private LeaveType $annual;

    private LeaveType $emergency;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // The leave below is dated 2026 and balances open for the current year: keep the clock in 2026.
        $this->travelTo('2026-12-15 10:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->annual = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 16, 'min_notice_days' => 3,
        ]);
        $this->emergency = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Emergency', 'entitlement' => 0,
            'is_unplanned' => true, 'deducts_from_leave_type_id' => $this->annual->id,
        ]);
    }

    private function member(string $role, string $name, ?int $reportsToId = null): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id,
            'name' => $name, 'status' => 'active', 'workload' => 'green',
            'reports_to_id' => $reportsToId,
        ]);
    }

    private function actingAsEmployee(Employee $e): self
    {
        $this->actingAs($e->user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    // --- Emergency deducts Annual -------------------------------------------

    public function test_approving_emergency_leave_deducts_the_annual_balance(): void
    {
        $manager = $this->member('manager', 'Manager');
        $mgmt = $this->member('management', 'Director');
        $report = $this->member('employee', 'Reportee', $manager->id);
        LeaveBalance::create(['employee_id' => $report->id, 'leave_type_id' => $this->annual->id, 'balance' => 10]);

        $req = LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $report->id, 'leave_type_id' => $this->emergency->id,
            'date_from' => '2026-07-01', 'date_to' => '2026-07-02', 'days' => 2,
            'status' => 'verified', 'verified_by_id' => $manager->id,
        ]);

        $this->actingAsEmployee($mgmt)->post("/app/leave/{$req->id}/approve")->assertRedirect();

        // Annual dropped 10 → 8; no separate Emergency balance was created or touched.
        $this->assertEqualsWithDelta(8.0, (float) LeaveBalance::where('leave_type_id', $this->annual->id)->value('balance'), 0.001);
        $this->assertDatabaseMissing('leave_balances', ['leave_type_id' => $this->emergency->id]);
    }

    // --- Emergency overflows onto Unpaid ------------------------------------

    private function unpaidType(): LeaveType
    {
        return LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Unpaid', 'entitlement' => 0, 'is_unpaid' => true,
        ]);
    }

    /** @return array{0: Employee, 1: Employee} management approver, requester */
    private function approverAndRequester(float $annualBalance): array
    {
        $manager = $this->member('manager', 'Manager');
        $mgmt = $this->member('management', 'Director');
        $report = $this->member('employee', 'Reportee', $manager->id);
        LeaveBalance::create([
            'employee_id' => $report->id, 'leave_type_id' => $this->annual->id, 'balance' => $annualBalance,
        ]);

        return [$mgmt, $report];
    }

    public function test_emergency_beyond_the_annual_balance_splits_the_overflow_onto_unpaid_leave(): void
    {
        $unpaid = $this->unpaidType();
        [$mgmt, $report] = $this->approverAndRequester(2);

        $req = LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $report->id, 'leave_type_id' => $this->emergency->id,
            'date_from' => '2026-07-01', 'date_to' => '2026-07-05', 'days' => 5, 'status' => 'verified',
        ]);

        $this->actingAsEmployee($mgmt)->post("/app/leave/{$req->id}/approve")->assertRedirect();

        // The paid part shrinks to the 2 days Annual could cover.
        $fresh = $req->fresh();
        $this->assertSame($this->emergency->id, $fresh->leave_type_id);
        $this->assertEqualsWithDelta(2.0, (float) $fresh->days, 0.001);
        $this->assertSame('2026-07-02', $fresh->date_to->toDateString());

        // The rest becomes an already-approved Unpaid row picking up the next day.
        $over = LeaveRequest::where('leave_type_id', $unpaid->id)->firstOrFail();
        $this->assertEqualsWithDelta(3.0, (float) $over->days, 0.001);
        $this->assertSame('2026-07-03', $over->date_from->toDateString());
        $this->assertSame('2026-07-05', $over->date_to->toDateString());
        $this->assertSame('approved', $over->status);
        $this->assertSame($mgmt->id, $over->approved_by_id);
        $this->assertSame($report->id, $over->employee_id);

        // Only the covered days come off the balance — the unpaid days are not charged twice.
        $this->assertEqualsWithDelta(0.0, (float) LeaveBalance::where('leave_type_id', $this->annual->id)->value('balance'), 0.001);
    }

    public function test_emergency_with_no_annual_balance_left_is_approved_entirely_as_unpaid(): void
    {
        $unpaid = $this->unpaidType();
        [$mgmt, $report] = $this->approverAndRequester(0);

        $req = LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $report->id, 'leave_type_id' => $this->emergency->id,
            'date_from' => '2026-07-01', 'date_to' => '2026-07-03', 'days' => 3, 'status' => 'verified',
        ]);

        $this->actingAsEmployee($mgmt)->post("/app/leave/{$req->id}/approve")->assertRedirect();

        // One row, converted in place — no second request to review.
        $fresh = $req->fresh();
        $this->assertSame($unpaid->id, $fresh->leave_type_id);
        $this->assertEqualsWithDelta(3.0, (float) $fresh->days, 0.001);
        $this->assertSame('2026-07-03', $fresh->date_to->toDateString());
        $this->assertSame(1, LeaveRequest::count());
    }

    public function test_half_day_emergency_without_balance_is_converted_whole_rather_than_split(): void
    {
        $unpaid = $this->unpaidType();
        [$mgmt, $report] = $this->approverAndRequester(0);

        $req = LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $report->id, 'leave_type_id' => $this->emergency->id,
            'date_from' => '2026-07-01', 'date_to' => '2026-07-01', 'half_day_period' => 'am',
            'days' => 0.5, 'status' => 'verified',
        ]);

        $this->actingAsEmployee($mgmt)->post("/app/leave/{$req->id}/approve")->assertRedirect();

        $fresh = $req->fresh();
        $this->assertSame($unpaid->id, $fresh->leave_type_id);
        $this->assertEqualsWithDelta(0.5, (float) $fresh->days, 0.001);
        $this->assertSame(1, LeaveRequest::count());
    }

    public function test_plain_unpaid_leave_is_approved_as_is_with_no_balance_row(): void
    {
        $unpaid = $this->unpaidType();
        [$mgmt, $report] = $this->approverAndRequester(10);

        $req = LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $report->id, 'leave_type_id' => $unpaid->id,
            'date_from' => '2026-07-01', 'date_to' => '2026-07-02', 'days' => 2, 'status' => 'verified',
        ]);

        $this->actingAsEmployee($mgmt)->post("/app/leave/{$req->id}/approve")->assertRedirect();

        // Unpaid holds no quota of its own, so there is nothing to overflow, nothing to
        // convert and nothing to decrement — the request is approved exactly as filed.
        $fresh = $req->fresh();
        $this->assertSame($unpaid->id, $fresh->leave_type_id);
        $this->assertEqualsWithDelta(2.0, (float) $fresh->days, 0.001);
        $this->assertSame(1, LeaveRequest::count());
        $this->assertSame(0, LeaveBalance::where('leave_type_id', $unpaid->id)->count());
    }

    // --- No Annual entitlement at all (probation, interns) -------------------

    public function test_employee_with_no_annual_row_can_still_apply_for_emergency_leave(): void
    {
        $manager = $this->member('manager', 'Manager');
        // Probation staff and interns get no Annual balance row at all, which is how HR
        // records "annual leave does not apply to you" on Leave Setup.
        $intern = $this->member('employee', 'Intern', $manager->id);

        // The Apply form offers it, and says plainly that the days will not be paid.
        $this->actingAsEmployee($intern)->get('/app/leave')
            ->assertOk()
            ->assertSee('no paid leave balance for this', false);

        $this->actingAsEmployee($intern)->post('/app/leave', [
            'leave_type_id' => $this->emergency->id,
            'date_from' => '2026-07-01', 'date_to' => '2026-07-01',
            'reason' => 'Family emergency.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('leave_requests', [
            'employee_id' => $intern->id, 'leave_type_id' => $this->emergency->id, 'status' => 'submitted',
        ]);
    }

    public function test_emergency_from_an_employee_with_no_annual_row_is_approved_entirely_as_unpaid(): void
    {
        $unpaid = $this->unpaidType();
        $manager = $this->member('manager', 'Manager');
        $mgmt = $this->member('management', 'Director');
        $intern = $this->member('employee', 'Intern', $manager->id);

        $req = LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $intern->id, 'leave_type_id' => $this->emergency->id,
            'date_from' => '2026-07-01', 'date_to' => '2026-07-02', 'days' => 2, 'status' => 'verified',
        ]);

        // The approver is told what approving actually does before they click it.
        $this->actingAsEmployee($mgmt)->get('/app/approvals-leave')
            ->assertOk()
            ->assertSee('approving makes this unpaid leave', false);

        $this->actingAsEmployee($mgmt)->post("/app/leave/{$req->id}/approve")->assertRedirect();

        // Converted in place onto Unpaid, and no balance row is invented on the way.
        $fresh = $req->fresh();
        $this->assertSame($unpaid->id, $fresh->leave_type_id);
        $this->assertEqualsWithDelta(2.0, (float) $fresh->days, 0.001);
        $this->assertSame('approved', $fresh->status);
        $this->assertSame(1, LeaveRequest::count());
        $this->assertSame(0, LeaveBalance::where('employee_id', $intern->id)->count());
    }

    public function test_overflow_stays_on_the_request_when_no_unpaid_type_is_configured(): void
    {
        [$mgmt, $report] = $this->approverAndRequester(2);

        $req = LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $report->id, 'leave_type_id' => $this->emergency->id,
            'date_from' => '2026-07-01', 'date_to' => '2026-07-05', 'days' => 5, 'status' => 'verified',
        ]);

        $this->actingAsEmployee($mgmt)->post("/app/leave/{$req->id}/approve")->assertRedirect();

        $fresh = $req->fresh();
        $this->assertSame($this->emergency->id, $fresh->leave_type_id);
        $this->assertEqualsWithDelta(5.0, (float) $fresh->days, 0.001);
        $this->assertSame(1, LeaveRequest::count());
        $this->assertEqualsWithDelta(0.0, (float) LeaveBalance::where('leave_type_id', $this->annual->id)->value('balance'), 0.001);
    }

    // --- Decision chronology ------------------------------------------------

    public function test_verify_then_approve_records_the_full_decision_trail(): void
    {
        $manager = $this->member('manager', 'Manager');
        $mgmt = $this->member('management', 'Director');
        $report = $this->member('employee', 'Reportee', $manager->id);
        LeaveBalance::create(['employee_id' => $report->id, 'leave_type_id' => $this->annual->id, 'balance' => 10]);
        $req = LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $report->id, 'leave_type_id' => $this->annual->id,
            'date_from' => now()->addDays(5)->toDateString(), 'date_to' => now()->addDays(6)->toDateString(),
            'days' => 2, 'status' => 'submitted',
        ]);

        $this->actingAsEmployee($manager)->post("/app/leave/{$req->id}/verify")->assertRedirect();
        $this->actingAsEmployee($mgmt)->post("/app/leave/{$req->id}/approve")->assertRedirect();

        $fresh = $req->fresh();
        $this->assertSame($manager->id, $fresh->verified_by_id);
        $this->assertNotNull($fresh->verified_at);
        $this->assertSame($mgmt->id, $fresh->approved_by_id);
        $this->assertNotNull($fresh->approved_at);
    }

    public function test_rejecting_records_who_and_when(): void
    {
        $manager = $this->member('manager', 'Manager');
        $report = $this->member('employee', 'Reportee', $manager->id);
        $req = LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $report->id, 'leave_type_id' => $this->annual->id,
            'date_from' => now()->addDays(5)->toDateString(), 'date_to' => now()->addDays(6)->toDateString(),
            'days' => 2, 'status' => 'submitted',
        ]);

        $this->actingAsEmployee($manager)->post("/app/leave/{$req->id}/reject")->assertRedirect();

        $fresh = $req->fresh();
        $this->assertSame('rejected', $fresh->status);
        $this->assertSame($manager->id, $fresh->rejected_by_id);
        $this->assertNotNull($fresh->rejected_at);
    }

    // --- Advance notice on planned leave ------------------------------------

    public function test_annual_leave_requires_three_days_notice(): void
    {
        $report = $this->member('employee', 'Reportee', $this->member('manager', 'Mgr')->id);
        LeaveBalance::create(['employee_id' => $report->id, 'leave_type_id' => $this->annual->id, 'balance' => 10]);

        // Starting tomorrow is inside the 3-day window → rejected.
        $this->actingAsEmployee($report)->post('/app/leave', [
            'reason' => 'Family matters.',
            'leave_type_id' => $this->annual->id,
            'date_from' => now()->addDay()->toDateString(),
            'date_to' => now()->addDay()->toDateString(),
        ])->assertSessionHasErrors('date_from');

        $this->assertDatabaseCount('leave_requests', 0);
    }

    public function test_annual_leave_with_enough_notice_is_accepted(): void
    {
        $report = $this->member('employee', 'Reportee', $this->member('manager', 'Mgr')->id);
        LeaveBalance::create(['employee_id' => $report->id, 'leave_type_id' => $this->annual->id, 'balance' => 10]);

        $this->actingAsEmployee($report)->post('/app/leave', [
            'reason' => 'Family matters.',
            'leave_type_id' => $this->annual->id,
            'date_from' => now()->addDays(4)->toDateString(),
            'date_to' => now()->addDays(5)->toDateString(),
        ])->assertRedirect()->assertSessionHas('ok');

        $this->assertDatabaseCount('leave_requests', 1);
    }

    public function test_emergency_leave_bypasses_the_notice_rule(): void
    {
        $report = $this->member('employee', 'Reportee', $this->member('manager', 'Mgr')->id);
        LeaveBalance::create(['employee_id' => $report->id, 'leave_type_id' => $this->annual->id, 'balance' => 10]);

        // Same-day start is fine for unplanned leave — that is its purpose.
        $this->actingAsEmployee($report)->post('/app/leave', [
            'reason' => 'Family matters.',
            'leave_type_id' => $this->emergency->id,
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
        ])->assertRedirect()->assertSessionHas('ok');

        $this->assertDatabaseCount('leave_requests', 1);
    }

    // --- Reason ---------------------------------------------------------------

    public function test_an_application_without_a_reason_is_rejected(): void
    {
        $report = $this->member('employee', 'Reportee', $this->member('manager', 'Mgr')->id);
        LeaveBalance::create(['employee_id' => $report->id, 'leave_type_id' => $this->annual->id, 'balance' => 10]);

        $this->actingAsEmployee($report)->post('/app/leave', [
            'leave_type_id' => $this->annual->id,
            'date_from' => now()->addDays(4)->toDateString(),
            'date_to' => now()->addDays(5)->toDateString(),
        ])->assertSessionHasErrors('reason');

        $this->assertDatabaseCount('leave_requests', 0);
    }

    // --- Bulk verify / approve ----------------------------------------------

    private function submittedFor(Employee $e, string $status = 'submitted', ?int $verifiedById = null): LeaveRequest
    {
        return LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'leave_type_id' => $this->annual->id,
            'date_from' => now()->addDays(5)->toDateString(), 'date_to' => now()->addDays(6)->toDateString(),
            'days' => 2, 'status' => $status, 'verified_by_id' => $verifiedById,
        ]);
    }

    public function test_bulk_verify_only_touches_the_actors_own_reports(): void
    {
        $manager = $this->member('manager', 'Manager');
        $a = $this->member('employee', 'Report A', $manager->id);
        $b = $this->member('employee', 'Report B', $manager->id);
        $stranger = $this->member('employee', 'Stranger'); // reports to nobody
        $ra = $this->submittedFor($a);
        $rb = $this->submittedFor($b);
        $rs = $this->submittedFor($stranger);

        $this->actingAsEmployee($manager)->post('/app/leave/bulk-verify', ['ids' => [$ra->id, $rb->id, $rs->id]])
            ->assertRedirect()->assertSessionHas('ok');

        $this->assertSame('verified', $ra->fresh()->status);
        $this->assertSame('verified', $rb->fresh()->status);
        $this->assertSame('submitted', $rs->fresh()->status); // outside the manager's queue
    }

    public function test_bulk_approve_respects_segregation_of_duties(): void
    {
        // Mid-year, so the requests a few days out fall in the same year as the balance.
        Carbon::setTestNow('2026-06-01 09:00:00');
        $manager = $this->member('manager', 'Manager');
        $mgmt = $this->member('management', 'Director');
        $report = $this->member('employee', 'Reportee', $manager->id);
        LeaveBalance::create(['employee_id' => $report->id, 'leave_type_id' => $this->annual->id, 'balance' => 20]);

        $clean = $this->submittedFor($report, 'verified', $manager->id);          // ok to approve
        $selfVerified = $this->submittedFor($report, 'verified', $mgmt->id);       // mgmt verified it → cannot approve
        $ownRequest = $this->submittedFor($mgmt, 'verified', $manager->id);        // mgmt's own request → cannot approve

        $this->actingAsEmployee($mgmt)->post('/app/leave/bulk-approve', ['ids' => [$clean->id, $selfVerified->id, $ownRequest->id]])
            ->assertRedirect()->assertSessionHas('ok');

        $this->assertSame('approved', $clean->fresh()->status);
        $this->assertSame('verified', $selfVerified->fresh()->status);
        $this->assertSame('verified', $ownRequest->fresh()->status);
        // Only the clean request drew down the balance.
        $this->assertEqualsWithDelta(18.0, (float) LeaveBalance::where('employee_id', $report->id)->value('balance'), 0.001);
    }

    public function test_bulk_verify_requires_at_least_one_id(): void
    {
        $manager = $this->member('manager', 'Manager');
        $this->actingAsEmployee($manager)->post('/app/leave/bulk-verify', ['ids' => []])->assertStatus(422);
    }

    // --- Report + access gate -----------------------------------------------

    public function test_management_can_view_the_leave_report(): void
    {
        $mgmt = $this->member('management', 'Director');
        $report = $this->member('employee', 'Reportee');
        LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $report->id, 'leave_type_id' => $this->emergency->id,
            'date_from' => now()->startOfYear()->addDays(10)->toDateString(),
            'date_to' => now()->startOfYear()->addDays(11)->toDateString(),
            'days' => 2, 'status' => 'approved',
        ]);

        $this->actingAsEmployee($mgmt)->get('/app/leave-report')->assertOk()
            ->assertSee('By staff')
            ->assertSee('Reportee');
    }

    public function test_a_plain_employee_cannot_view_the_leave_report(): void
    {
        $loner = $this->member('employee', 'Loner'); // no direct reports

        $this->actingAsEmployee($loner)->get('/app/leave-report')->assertForbidden();
    }
}
