<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\HandbookSection;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WritePathsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tenant $tenant;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        // The leave below is dated 2026 and balances open for the current year: keep the clock in 2026.
        $this->travelTo('2026-12-15 10:00:00');

        $this->user = User::create(['name' => 'Demo', 'email' => 'demo@example.com', 'password' => Hash::make('password')]);
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->user->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        $this->employee = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->user->id,
            'name' => 'Demo', 'status' => 'active', 'workload' => 'green',
        ]);
    }

    private function actingInTenant(): self
    {
        $this->actingAs($this->user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    public function test_leave_application_persists_a_request(): void
    {
        $type = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 18]);
        // The balance row is what makes the type apply to this person (Leave Setup tick).
        LeaveBalance::create(['employee_id' => $this->employee->id, 'leave_type_id' => $type->id, 'balance' => 18]);

        $this->actingInTenant()->post('/app/leave', [
            'leave_type_id' => $type->id,
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-03',
            'reason' => 'Trip',
        ])->assertRedirect();

        $this->assertDatabaseHas('leave_requests', [
            'employee_id' => $this->employee->id,
            'tenant_id' => $this->tenant->id,
            'days' => 3,
            'status' => 'submitted',
        ]);
    }

    public function test_invalid_leave_dates_are_rejected(): void
    {
        $type = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 18]);

        $this->actingInTenant()->post('/app/leave', [
            'reason' => 'Family matters.',
            'leave_type_id' => $type->id,
            'date_from' => '2026-07-05',
            'date_to' => '2026-07-01', // before start
        ])->assertSessionHasErrors('date_to');

        $this->assertDatabaseCount('leave_requests', 0);
    }

    public function test_clock_in_creates_a_record_for_today(): void
    {
        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'in',
            'latitude' => '3.1039000',
            'longitude' => '101.6021000',
            'photo' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertRedirect();

        $record = $this->employee->attendanceRecords()->whereDate('date', now())->first();
        $this->assertNotNull($record);
        $this->assertSame($this->tenant->id, $record->tenant_id);
        $this->assertNotNull($record->clock_in);
    }

    /**
     * A punch with no coordinates is allowed so a device that cannot locate itself never
     * strands its owner, but it is charged a reason and a selfie and carries a no_location
     * flag for the manager. Blocking it outright only moved the day to a hand-keyed record
     * carrying no evidence at all.
     */
    public function test_clock_in_without_coordinates_needs_a_reason_and_a_selfie_then_is_flagged(): void
    {
        Storage::fake('local');

        $this->actingInTenant()->post('/app/attendance/clock', ['action' => 'in'])
            ->assertSessionHasErrors('justification');
        $this->assertDatabaseCount('attendance_records', 0);

        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'in',
            'justification' => 'Desktop cannot find its location.',
        ])->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('attendance_records', 0);

        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'in',
            'justification' => 'Desktop cannot find its location.',
            'photo' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertSessionHasNoErrors();

        $record = $this->employee->attendanceRecords()->whereDate('date', now())->first();
        $this->assertNull($record->latitude);
        $this->assertContains('no_location', $record->flags);
        $this->assertNotNull($record->photo_path);
    }

    /** Coordinates that are present but unparseable are still rejected outright. */
    public function test_clock_in_with_out_of_range_coordinates_is_rejected(): void
    {
        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'in',
            'latitude' => '999',
            'longitude' => '101.6021000',
        ])->assertSessionHasErrors('latitude');

        $this->assertDatabaseCount('attendance_records', 0);
    }

    /**
     * The browser posts the GPS fix in hidden latitude/longitude inputs. Nothing covered the
     * request → controller → record hop before, so a silently dropped coordinate looked
     * identical to a staff member who denied location permission.
     */
    public function test_clock_in_persists_the_posted_coordinates(): void
    {
        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'in',
            'latitude' => '3.1039000',
            'longitude' => '101.6021000',
            'photo' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertRedirect();

        $record = $this->employee->attendanceRecords()->whereDate('date', now())->first();
        $this->assertSame(3.1039, (float) $record->latitude);
        $this->assertSame(101.6021, (float) $record->longitude);
    }

    /**
     * Off-site punches must carry a selfie. A reason alone is unverifiable, so the server
     * rejects the punch and the screen asks for a fresh capture (a file input cannot be
     * refilled from old input).
     */
    public function test_off_site_clock_in_is_rejected_without_a_selfie_and_accepted_with_one(): void
    {
        Storage::fake('local');
        $branch = Branch::create([
            'tenant_id' => $this->tenant->id, 'name' => 'HQ',
            'latitude' => 3.1039, 'longitude' => 101.6021, 'radius_m' => 200,
        ]);
        $this->employee->update(['branch_id' => $branch->id]);

        // ~11km off the pin, reason given, no photo.
        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'in',
            'latitude' => '3.2039000',
            'longitude' => '101.6021000',
            'justification' => 'Client meeting first.',
        ])->assertSessionHasErrors('photo');

        $this->assertDatabaseCount('attendance_records', 0);

        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'in',
            'latitude' => '3.2039000',
            'longitude' => '101.6021000',
            'justification' => 'Client meeting first.',
            'photo' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertSessionHasNoErrors();

        $record = $this->employee->attendanceRecords()->whereDate('date', now())->first();
        $this->assertNotNull($record->photo_path);
        $this->assertFalse((bool) $record->in_radius);
    }

    /** A remark rides along with an ordinary punch — no flag, nothing demanded by the server. */
    public function test_clock_in_stores_an_optional_remark(): void
    {
        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'in',
            'latitude' => '3.1039000',
            'longitude' => '101.6021000',
            'justification' => 'Starting at the client office this morning.',
            'photo' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $record = $this->employee->attendanceRecords()->whereDate('date', now())->first();
        $this->assertSame('Starting at the client office this morning.', $record->clock_in_justification);
        $this->assertSame([], $record->flags ?? []);
    }

    /** The clock-out box writes to its own column, so an in-remark is never overwritten. */
    public function test_clock_out_stores_its_own_remark_alongside_the_clock_in_remark(): void
    {
        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'in',
            'latitude' => '3.1039000',
            'longitude' => '101.6021000',
            'justification' => 'Morning note.',
            'photo' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertRedirect();

        $this->actingInTenant()->post('/app/attendance/clock', [
            'action' => 'out',
            'latitude' => '3.1039000',
            'longitude' => '101.6021000',
            'justification' => 'Evening note.',
            'photo' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertRedirect();

        $record = $this->employee->attendanceRecords()->whereDate('date', now())->first();
        $this->assertSame('Morning note.', $record->clock_in_justification);
        $this->assertSame('Evening note.', $record->clock_out_justification);
    }

    private function makeApprover(string $role = 'hr'): User
    {
        $hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $hr->tenants()->attach($this->tenant->id, ['role' => $role]);

        return $hr;
    }

    private function pendingRequest(LeaveType $type): LeaveRequest
    {
        return LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $this->employee->id,
            'leave_type_id' => $type->id, 'date_from' => '2026-07-01', 'date_to' => '2026-07-02',
            'days' => 2, 'status' => 'submitted',
        ]);
    }

    public function test_management_approves_a_verified_request_and_balance_decrements(): void
    {
        // Two-step gate: the request is already verified by a superior; management approves.
        $type = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 18]);
        LeaveBalance::create(['employee_id' => $this->employee->id, 'leave_type_id' => $type->id, 'balance' => 10]);
        $req = $this->pendingRequest($type);
        $req->update(['status' => 'verified']);

        $this->actingAs($this->makeApprover('management'))
            ->withSession(['current_tenant' => $this->tenant->id])
            ->post("/app/leave/{$req->id}/approve")
            ->assertRedirect();

        $this->assertSame('approved', $req->fresh()->status);
        $this->assertEqualsWithDelta(8.0, (float) LeaveBalance::first()->balance, 0.001);
    }

    public function test_employee_cannot_approve_leave(): void
    {
        $type = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 18]);
        $req = $this->pendingRequest($type);
        $req->update(['status' => 'verified']);

        // The employee (default setUp user) is not management.
        $this->actingInTenant()->post("/app/leave/{$req->id}/approve")->assertForbidden();
        $this->assertSame('verified', $req->fresh()->status);
    }

    public function test_claim_is_submitted(): void
    {
        Storage::fake('local');

        $this->actingInTenant()->post('/app/claims', [
            'type' => 'mileage', 'title' => 'Client visit', 'amount' => 120.50,
            'date' => '2026-06-20', 'reason' => 'Klang',
            // 200 km by car at RM 0.60 is RM 120.00, plus RM 0.50 parking.
            'vehicle' => 'car', 'distance_km' => 200, 'trip_from' => 'Office', 'trip_to' => 'Klang', 'parking' => 0.50,
            'receipt' => UploadedFile::fake()->create('r.pdf', 20, 'application/pdf'),
        ])->assertRedirect();

        $this->assertDatabaseHas('claims', [
            'employee_id' => $this->employee->id,
            'tenant_id' => $this->tenant->id,
            'status' => 'submitted',
            'amount' => 120.50,
        ]);
    }

    public function test_employee_cannot_approve_claim_but_management_can_approve_verified(): void
    {
        $claim = Claim::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $this->employee->id,
            'type' => 'expense', 'title' => 'X', 'amount' => 50, 'date' => '2026-06-20', 'status' => 'verified',
        ]);

        // The employee is not management.
        $this->actingInTenant()->post("/app/claims/{$claim->id}/approve")->assertForbidden();
        $this->assertSame('verified', $claim->fresh()->status);

        // Management gives final approval on a verified claim.
        $this->actingAs($this->makeApprover('management'))->withSession(['current_tenant' => $this->tenant->id])
            ->post("/app/claims/{$claim->id}/approve")->assertRedirect();
        $this->assertSame('approved', $claim->fresh()->status);
    }

    public function test_employee_acknowledges_a_policy(): void
    {
        $section = HandbookSection::create([
            'tenant_id' => $this->tenant->id, 'category' => 'Conduct', 'title' => 'Code of Conduct',
            'version' => '2.1', 'requires_ack' => true, 'body' => '...', 'sort' => 0,
        ]);

        $this->actingInTenant()->post("/app/handbook/{$section->id}/acknowledge")->assertRedirect();

        $this->assertDatabaseHas('policy_acknowledgements', [
            'employee_id' => $this->employee->id,
            'handbook_section_id' => $section->id,
            'version' => '2.1',
        ]);
    }

    public function test_admin_screens_are_role_gated(): void
    {
        // Employee cannot view admin.
        $this->actingInTenant()->get('/app/settings')->assertForbidden();

        // HR can.
        $this->actingAs($this->makeApprover('hr'))->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/settings')->assertOk();
    }

    public function test_admin_can_change_member_role(): void
    {
        $member = $this->makeApprover('employee'); // a second user, role employee
        $hr = $this->makeApproverNamed('chief@example.com', 'hr');

        $this->actingAs($hr)->withSession(['current_tenant' => $this->tenant->id])
            ->post("/app/admin/roles/{$member->id}", ['role' => 'manager'])->assertRedirect();

        $this->assertSame('manager', $member->fresh()->roleIn($this->tenant));
    }

    /**
     * Roles screen edits post over AJAX (no reload → the embedded screen keeps its scroll).
     * An XHR/JSON request must get a JSON body back, not a redirect. Guards the UX fix.
     */
    public function test_role_and_scope_updates_return_json_for_xhr(): void
    {
        $member = $this->makeApprover('employee');
        $hr = $this->makeApproverNamed('chief2@example.com', 'hr');

        $this->actingAs($hr)->withSession(['current_tenant' => $this->tenant->id])
            ->postJson("/app/admin/roles/{$member->id}", ['role' => 'manager'])
            ->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('manager', $member->fresh()->roleIn($this->tenant));

        $this->actingAs($hr)->withSession(['current_tenant' => $this->tenant->id])
            ->postJson("/app/admin/scope/{$member->id}", ['data_scope' => 'department'])
            ->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('department', $member->fresh()->tenants()->first()->pivot->data_scope);
    }

    private function makeApproverNamed(string $email, string $role): User
    {
        $u = User::create(['name' => 'Chief', 'email' => $email, 'password' => bcrypt('password')]);
        $u->tenants()->attach($this->tenant->id, ['role' => $role]);

        return $u;
    }
}
