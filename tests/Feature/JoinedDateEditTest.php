<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeProgression;
use App\Models\PayrollNotice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmploymentRecordService;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Editing a staff member's joined date from the profile Edit modal (employees.update). */
class JoinedDateEditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
    }

    private function login(string $role): Employee
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        $employee = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => ucfirst($role),
            'status' => 'active', 'workload' => 'green', 'joined_at' => '2020-01-06',
        ]);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $employee;
    }

    private function staff(?string $joinedAt = '2019-04-01', array $attrs = []): Employee
    {
        $e = Employee::create(array_merge([
            'tenant_id' => $this->tenant->id, 'name' => 'Adibah Zain', 'status' => 'active',
            'workload' => 'green', 'joined_at' => $joinedAt,
        ], $attrs));
        app(EmploymentRecordService::class)->hire($e);

        return $e;
    }

    /** @return array<string, mixed> */
    private function form(Employee $e, ?string $joinedAt): array
    {
        return ['name' => $e->name, 'status' => $e->status, 'staff_id' => $e->staff_id, 'joined_at' => $joinedAt];
    }

    public function test_hr_edits_the_joined_date_and_it_shows_on_the_profile(): void
    {
        $this->login('hr');
        $e = $this->staff('2019-04-01');

        $this->get("/app/profile?emp={$e->id}")->assertOk()->assertSee('name="joined_at"', false);

        $this->post(route('employees.update', $e), $this->form($e, '2018-11-15'))->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('2018-11-15', $e->joined_at->toDateString());
        // The Hired timeline row moves with it, so the Timeline and the header agree.
        $this->assertSame('2018-11-15', EmployeeProgression::where('employee_id', $e->id)->where('type', 'hired')->value('effective_on')->toDateString());

        $audit = AuditLog::where('subject_id', $e->id)->where('field', 'joined_at')->sole();
        $this->assertSame('employee.joined_at', $audit->action);
        $this->assertSame('2019-04-01', json_decode($audit->old_value));
        $this->assertSame('2018-11-15', json_decode($audit->new_value));
        $this->assertSame('Hr', $audit->actor_name);

        $this->get("/app/profile?emp={$e->id}&tab=employment")->assertOk()
            ->assertSee('15 Nov 2018')   // header
            ->assertSee('15/11/2018');   // Employment tab
    }

    public function test_management_may_edit_the_joined_date(): void
    {
        $this->login('management');
        $e = $this->staff('2019-04-01');

        $this->post(route('employees.update', $e), $this->form($e, '2019-03-01'))->assertSessionHasNoErrors();

        $this->assertSame('2019-03-01', $e->refresh()->joined_at->toDateString());
    }

    public function test_blank_keeps_the_joined_date_and_writes_no_audit_row(): void
    {
        $this->login('hr');
        $e = $this->staff('2019-04-01');

        $this->post(route('employees.update', $e), $this->form($e, ''))->assertSessionHasNoErrors();

        $this->assertSame('2019-04-01', $e->refresh()->joined_at->toDateString());
        $this->assertSame(0, AuditLog::where('field', 'joined_at')->count());
    }

    public function test_manager_and_employee_cannot_edit_by_screen_or_request(): void
    {
        foreach (['manager', 'employee'] as $role) {
            $this->login($role);
            $e = $this->staff('2019-04-01', ['name' => 'Staff '.$role]);

            $this->get("/app/profile?emp={$e->id}")->assertDontSee('name="joined_at"', false);
            $this->post(route('employees.update', $e), $this->form($e, '2018-01-01'))->assertForbidden();

            $this->assertSame('2019-04-01', $e->refresh()->joined_at->toDateString());
        }
        $this->assertSame(0, AuditLog::where('field', 'joined_at')->count());
    }

    public function test_staff_of_another_workspace_cannot_be_edited_by_id(): void
    {
        $this->login('hr');
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $foreign = Employee::create(['tenant_id' => $other->id, 'name' => 'Foreign', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2019-04-01']);

        // 404 when the tenant scope hides the row at binding, 403 from the explicit ownership check otherwise.
        $status = $this->post(route('employees.update', $foreign), $this->form($foreign, '2018-01-01'))->status();
        $this->assertContains($status, [403, 404]);

        $this->assertSame('2019-04-01', Employee::withoutGlobalScopes()->find($foreign->id)->joined_at->toDateString());
    }

    public function test_future_dates_and_dates_after_a_later_timeline_record_are_refused(): void
    {
        $this->login('hr');
        $e = $this->staff('2019-04-01', ['status' => 'probation']);
        app(EmploymentRecordService::class)->confirm($e, '2019-10-01', [], null, null);

        $this->post(route('employees.update', $e), $this->form($e->refresh(), now()->addDay()->toDateString()))->assertSessionHasErrors('joined_at');
        $this->post(route('employees.update', $e), $this->form($e, '2019-12-01'))->assertSessionHasErrors('status');

        $this->assertSame('2019-04-01', $e->refresh()->joined_at->toDateString());
        $this->assertSame(0, AuditLog::where('field', 'joined_at')->count());
    }

    public function test_correcting_long_serving_staff_opens_no_hire_notices(): void
    {
        $this->login('hr');
        $e = $this->staff('2019-04-01');
        PayrollNotice::query()->delete();

        $this->post(route('employees.update', $e), $this->form($e, '2018-04-01'))->assertSessionHasNoErrors();

        $this->assertSame(0, PayrollNotice::where('employee_id', $e->id)->count());
    }

    public function test_recent_joiner_with_notices_open_keeps_them_untouched(): void
    {
        $this->login('hr');
        $e = $this->staff(now()->subDays(5)->toDateString());
        $before = PayrollNotice::where('employee_id', $e->id)->orderBy('id')->get(['id', 'type', 'due_on'])->toArray();
        $this->assertCount(3, $before);

        $this->post(route('employees.update', $e), $this->form($e, now()->subDays(3)->toDateString()))->assertSessionHasNoErrors();

        $this->assertSame($before, PayrollNotice::where('employee_id', $e->id)->orderBy('id')->get(['id', 'type', 'due_on'])->toArray());
    }

    public function test_recent_joiner_with_a_blank_date_gets_the_hire_notices(): void
    {
        $this->login('hr');
        $e = $this->staff(null);
        $this->assertSame(0, PayrollNotice::where('employee_id', $e->id)->count());

        $this->post(route('employees.update', $e), $this->form($e, now()->subDays(10)->toDateString()))->assertSessionHasNoErrors();

        $due = now()->addDays(20)->toDateString();
        $this->assertEqualsCanonicalizing(['cp22', 'socso_form2', 'kwsp_registration'], PayrollNotice::where('employee_id', $e->id)->pluck('type')->all());
        $this->assertSame([$due], PayrollNotice::where('employee_id', $e->id)->get()->map(fn ($n) => $n->due_on->toDateString())->unique()->values()->all());
    }
}
