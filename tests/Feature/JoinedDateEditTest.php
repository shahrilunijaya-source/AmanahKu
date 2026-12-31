<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeProgression;
use App\Models\EmploymentType;
use App\Models\PayrollNotice;
use App\Models\Position;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmploymentRecordService;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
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
            ->assertSee('15 Nov 2018');   // Employment tab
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
        $this->post(route('employees.update', $e), $this->form($e, '2019-12-01'))->assertSessionHasErrors('joined_at');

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

    /** A fully set-up staff member: department (via band), branch, band, type, manager, salary. */
    private function setUpStaff(): Employee
    {
        $dept = Department::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => 'Finance']);
        $band = Position::firstOrCreate(['tenant_id' => $this->tenant->id, 'department_id' => $dept->id, 'title' => 'Executive', 'max_salary' => 9000]);
        $branch = Branch::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => 'PJ HQ']);
        $type = EmploymentType::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => 'Permanent']);
        $boss = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Boss Person', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2015-01-01']);

        return $this->staff('2019-04-01', [
            'position_id' => $band->id, 'department_id' => $dept->id, 'position' => 'Executive', 'branch_id' => $branch->id,
            'employment_type_id' => $type->id, 'reports_to_id' => $boss->id, 'salary' => 4500, 'nickname' => 'Dib',
            'email' => 'adibah'.Employee::count().'@example.com', 'date_of_birth' => '1990-02-03',
        ]);
    }

    /** Exactly what the profile Edit modal posts. */
    private function modalPayload(Employee $e, array $changes = []): array
    {
        return array_merge([
            'name' => $e->name, 'nickname' => $e->nickname, 'email' => $e->email, 'staff_id' => $e->staff_id,
            'joined_at' => $e->joined_at?->toDateString(), 'date_of_birth' => $e->date_of_birth?->toDateString(),
            'work_arrangement' => $e->work_arrangement ?? 'office', 'status' => $e->status,
        ], $changes);
    }

    /** @return array<string, mixed> */
    private function employmentState(Employee $e): array
    {
        $e->refresh();

        return [
            'department_id' => $e->department_id, 'position_id' => $e->position_id, 'branch_id' => $e->branch_id,
            'employment_type_id' => $e->employment_type_id, 'reports_to_id' => $e->reports_to_id, 'salary' => (float) $e->salary,
            'nickname' => $e->nickname, 'email' => $e->email, 'date_of_birth' => $e->date_of_birth?->toDateString(),
            'rows' => EmployeeProgression::where('employee_id', $e->id)->count(),
        ];
    }

    public function test_saving_the_modal_unchanged_keeps_every_employment_field_for_each_editing_role(): void
    {
        foreach (['hr', 'management', 'director'] as $role) {
            $this->login($role);
            $e = $this->setUpStaff();
            $before = $this->employmentState($e);

            $this->post(route('employees.update', $e), $this->modalPayload($e))->assertSessionHasNoErrors();

            $this->assertSame($before, $this->employmentState($e), $role);
            $this->assertSame(0, AuditLog::where('action', 'Updated employment record')->count(), $role);
        }
    }

    public function test_saving_only_a_new_joined_date_changes_nothing_else(): void
    {
        $this->login('hr');
        $e = $this->setUpStaff();
        $before = $this->employmentState($e);

        $this->post(route('employees.update', $e), $this->modalPayload($e, ['joined_at' => '2018-11-15']))->assertSessionHasNoErrors();

        $this->assertSame('2018-11-15', $e->refresh()->joined_at->toDateString());
        $this->assertSame($before, $this->employmentState($e));
    }

    public function test_a_field_sent_empty_on_purpose_still_clears(): void
    {
        $this->login('hr');
        $e = $this->setUpStaff();

        $this->post(route('employees.update', $e), $this->modalPayload($e, ['nickname' => '', 'branch_id' => '', 'salary' => '']))->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertNull($e->nickname);
        $this->assertNull($e->branch_id);
        $this->assertNull($e->salary);
        $this->assertNotNull($e->position_id);
        $this->assertNotNull($e->reports_to_id);
    }

    public function test_management_cannot_clear_salary_by_sending_it_empty(): void
    {
        $this->login('management');
        $e = $this->setUpStaff();

        $this->post(route('employees.update', $e), $this->modalPayload($e, ['salary' => '']))->assertSessionHasNoErrors();

        $this->assertSame(4500.0, (float) $e->refresh()->salary);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function refusedDates(): array
    {
        return [
            'after resignation, no Hired row' => [['resigned_at' => '2026-12-01', 'last_working_day' => '2026-12-31'], '2026-12-15', 'after the resignation date'],
            'before date of birth' => [['date_of_birth' => '1995-05-05'], '1990-01-01', 'before the date of birth'],
            'year 0001' => [[], '0001-01-01', 'cannot be before 01 Jan 1950'],
            'before 1950' => [[], '1949-12-31', 'cannot be before 01 Jan 1950'],
        ];
    }

    #[DataProvider('refusedDates')]
    public function test_impossible_joined_dates_are_refused_on_the_joined_date_field(array $attrs, string $date, string $message): void
    {
        $this->travelTo('2026-12-28');
        $this->login('hr');
        $e = Employee::create(array_merge(['tenant_id' => $this->tenant->id, 'name' => 'Ravi Kumar', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2022-03-14'], $attrs));

        $this->post(route('employees.update', $e), $this->form($e, $date))
            ->assertSessionHasErrors('joined_at');
        $this->assertStringContainsString($message, session('errors')->first('joined_at'));

        $this->assertSame('2022-03-14', $e->refresh()->joined_at->toDateString());
        $this->assertSame(0, AuditLog::where('field', 'joined_at')->count());
    }

    public function test_the_timeline_conflict_shows_on_the_joined_date_field(): void
    {
        $this->login('hr');
        $e = $this->staff('2019-04-01', ['status' => 'probation']);
        app(EmploymentRecordService::class)->confirm($e, '2019-10-01', [], null, null);

        $this->post(route('employees.update', $e), $this->form($e->refresh(), '2019-12-01'))
            ->assertSessionHasErrors('joined_at');
        $this->assertStringContainsString('after a later Timeline record (01 Oct 2019)', session('errors')->first('joined_at'));
    }

    public function test_a_hire_notice_due_exactly_today_is_still_opened(): void
    {
        $this->login('hr');
        $e = $this->staff(null);

        $this->post(route('employees.update', $e), $this->form($e, now()->subDays(30)->toDateString()))->assertSessionHasNoErrors();

        $this->assertSame(3, PayrollNotice::where('employee_id', $e->id)->whereDate('due_on', now()->toDateString())->count());
    }
}
