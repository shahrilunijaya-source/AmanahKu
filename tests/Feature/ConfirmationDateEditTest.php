<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeProgression;
use App\Models\IndividualTransaction;
use App\Models\PayrollNotice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmploymentRecordService;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Entering or correcting a staff member's confirmation date from the profile Edit modal (employees.update). */
class ConfirmationDateEditTest extends TestCase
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
            'status' => 'active', 'workload' => 'green', 'joined_at' => '2015-01-05',
        ]);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $employee;
    }

    /** Imported as active: a Hired row, no confirmation. */
    private function staff(array $attrs = []): Employee
    {
        $e = Employee::create(array_merge([
            'tenant_id' => $this->tenant->id, 'name' => 'Adibah Zain', 'status' => 'active',
            'workload' => 'green', 'joined_at' => '2019-04-01', 'salary' => 4200,
        ], $attrs));
        app(EmploymentRecordService::class)->hire($e);

        return $e;
    }

    /** @return array<string, mixed> */
    private function form(Employee $e, ?string $confirmedAt, array $extra = []): array
    {
        return $extra + ['name' => $e->name, 'status' => $e->status, 'staff_id' => $e->staff_id, 'joined_at' => $e->joined_at?->toDateString(), 'confirmed_at' => $confirmedAt];
    }

    /** @return list<string> */
    private function confirmedRows(Employee $e): array
    {
        return EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->orderBy('id')->get()
            ->map(fn (EmployeeProgression $r) => $r->effective_on->toDateString())->all();
    }

    public function test_hr_enters_a_date_for_active_staff_and_nothing_else_changes(): void
    {
        $this->login('hr');
        $e = $this->staff();
        $notices = PayrollNotice::count();
        $balances = DB::table('leave_balances')->count();

        $this->get("/app/profile?emp={$e->id}")->assertOk()->assertSee('name="confirmed_at"', false);
        $this->post(route('employees.update', $e), $this->form($e, '2019-07-01'))->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('2019-07-01', $e->confirmed_at->toDateString());
        $this->assertSame(['active', 4200.0], [$e->status, (float) $e->salary]);
        $this->assertSame(['2019-07-01'], $this->confirmedRows($e));
        $row = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->sole();
        $this->assertSame([], $row->changed_fields);
        $this->assertSame('active', $row->snapshot['status']);

        $audit = AuditLog::where('field', 'confirmed_at')->sole();
        $this->assertSame([$e->id, null, '2019-07-01'], [$audit->subject_id, json_decode($audit->old_value), json_decode($audit->new_value)]);
        $this->assertSame($notices, PayrollNotice::count());
        $this->assertSame($balances, DB::table('leave_balances')->count());
        $this->assertSame(0, IndividualTransaction::count());

        // Shows on the profile's Employment rows.
        $this->get("/app/profile?emp={$e->id}&tab=employment")->assertOk()->assertSee('01/07/2019');
    }

    public function test_correcting_moves_the_confirmed_row_instead_of_adding_one(): void
    {
        $hr = $this->login('hr');
        $e = $this->staff(['status' => 'probation']);
        app(EmploymentRecordService::class)->confirm($e, '2019-07-01', [], null, $hr);

        $this->post(route('employees.update', $e->refresh()), $this->form($e, '2019-08-15'))->assertSessionHasNoErrors();

        $this->assertSame('2019-08-15', $e->refresh()->confirmed_at->toDateString());
        $this->assertSame(['2019-08-15'], $this->confirmedRows($e));
        $audit = AuditLog::where('field', 'confirmed_at')->sole();
        $this->assertSame(['2019-07-01', '2019-08-15'], [json_decode($audit->old_value), json_decode($audit->new_value)]);
    }

    public function test_a_rehire_keeps_the_earlier_employments_confirmed_row(): void
    {
        $hr = $this->login('hr');
        $service = app(EmploymentRecordService::class);
        $e = $this->staff(['status' => 'probation', 'joined_at' => '2012-01-02']);
        $service->confirm($e, '2012-04-02', [], null, $hr);
        $service->resign($e->refresh(), '2015-01-01', '2015-01-31', 'resigned', null, $hr);
        $service->rehire($e->refresh(), '2019-04-01', [], null, $hr);
        $e->refresh()->forceFill(['status' => 'active'])->save(); // set active by hand, never confirmed

        $this->post(route('employees.update', $e), $this->form($e, '2019-07-01'))->assertSessionHasNoErrors();

        $this->assertSame(['2012-04-02', '2019-07-01'], $this->confirmedRows($e));
    }

    public function test_the_joined_date_and_leaving_date_limits_apply_and_a_future_date_is_allowed(): void
    {
        $this->login('hr');
        $e = $this->staff(['resigned_at' => now()->addDays(10)->toDateString(), 'last_working_day' => now()->addDays(40)->toDateString()]);

        $this->post(route('employees.update', $e), $this->form($e, '2019-03-31'))->assertSessionHasErrors(['confirmed_at' => 'Confirmation date cannot be before the joined date (01 Apr 2019).']);
        $this->post(route('employees.update', $e), $this->form($e, now()->addDays(41)->toDateString()))->assertSessionHasErrors('confirmed_at');
        $this->assertNull($e->refresh()->confirmed_at);

        // Progression > Confirmation accepts a future date, so this does too, up to the last working day.
        $this->post(route('employees.update', $e), $this->form($e, now()->addDays(40)->toDateString()))->assertSessionHasNoErrors();
        $this->assertSame(now()->addDays(40)->toDateString(), $e->refresh()->confirmed_at->toDateString());
    }

    public function test_it_is_checked_against_a_joined_date_changed_in_the_same_save(): void
    {
        $this->login('hr');
        $e = $this->staff();

        $this->post(route('employees.update', $e), $this->form($e, '2018-12-01', ['joined_at' => '2018-11-15']))->assertSessionHasNoErrors();
        $this->assertSame(['2018-11-15', '2018-12-01'], [$e->refresh()->joined_at->toDateString(), $e->confirmed_at->toDateString()]);

        // Refused before anything is written: the joined date stays too.
        $this->post(route('employees.update', $e), $this->form($e, '2019-01-01', ['joined_at' => '2019-02-01']))->assertSessionHasErrors('confirmed_at');
        $this->assertSame(['2018-11-15', '2018-12-01'], [$e->refresh()->joined_at->toDateString(), $e->confirmed_at->toDateString()]);
    }

    public function test_staff_on_probation_are_pointed_to_progression_and_never_confirmed(): void
    {
        $this->login('hr');
        $e = $this->staff(['status' => 'probation']);

        $this->get("/app/profile?emp={$e->id}")->assertOk()->assertDontSee('name="confirmed_at"', false)
            ->assertSee('Progression &gt; Confirmation', false)->assertSee('action=confirmation', false);

        $this->post(route('employees.update', $e), $this->form($e, '2019-07-01'))
            ->assertSessionHasErrors(['confirmed_at' => 'This person is still on probation. Confirm them through Progression > Confirmation.']);
        $this->assertSame(['probation', null], [$e->refresh()->status, $e->confirmed_at]);
        $this->assertSame([], $this->confirmedRows($e));
    }

    public function test_clearing_is_refused_and_an_absent_or_same_date_writes_nothing(): void
    {
        $this->login('hr');
        $e = $this->staff(['confirmed_at' => '2019-07-01']);

        $this->post(route('employees.update', $e), $this->form($e, null))->assertSessionHasErrors('confirmed_at');
        $this->post(route('employees.update', $e), array_diff_key($this->form($e, null), ['confirmed_at' => 1]))->assertSessionHasNoErrors();
        $this->post(route('employees.update', $e), $this->form($e, '2019-07-01'))->assertSessionHasNoErrors();

        $this->assertSame('2019-07-01', $e->refresh()->confirmed_at->toDateString());
        $this->assertSame(0, AuditLog::where('field', 'confirmed_at')->count());
        $this->assertSame([], $this->confirmedRows($e));
    }

    public function test_management_and_director_may_edit_it(): void
    {
        foreach (['management', 'director'] as $role) {
            $this->login($role);
            $e = $this->staff(['name' => 'Staff '.$role]);

            $this->post(route('employees.update', $e), $this->form($e, '2019-07-01'))->assertSessionHasNoErrors();
            $this->assertSame('2019-07-01', $e->refresh()->confirmed_at->toDateString());
        }
    }

    public function test_manager_and_employee_cannot_edit_by_screen_or_request(): void
    {
        foreach (['manager', 'employee'] as $role) {
            $this->login($role);
            $e = $this->staff(['name' => 'Staff '.$role]);

            $this->get("/app/profile?emp={$e->id}")->assertDontSee('name="confirmed_at"', false);
            $this->post(route('employees.update', $e), $this->form($e, '2019-07-01'))->assertForbidden();
            $this->assertNull($e->refresh()->confirmed_at);
        }
        $this->assertSame(0, AuditLog::where('field', 'confirmed_at')->count());
    }

    public function test_staff_of_another_workspace_cannot_be_edited_by_id(): void
    {
        $this->login('hr');
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $foreign = Employee::create(['tenant_id' => $other->id, 'name' => 'Foreign', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2019-04-01']);

        // 404 when the tenant scope hides the row at binding, 403 from the explicit ownership check otherwise.
        $this->assertContains($this->post(route('employees.update', $foreign), $this->form($foreign, '2019-07-01'))->status(), [403, 404]);
        $this->assertNull(Employee::withoutGlobalScopes()->find($foreign->id)->confirmed_at);
    }

    public function test_a_joined_date_after_the_confirmation_date_is_refused(): void
    {
        $this->login('hr');
        // Confirmed before the Timeline existed: no Confirmed row, only the column.
        $e = $this->staff(['confirmed_at' => '2019-07-01']);

        $this->post(route('employees.update', $e), $this->form($e, '2019-07-01', ['joined_at' => '2019-09-01']))
            ->assertSessionHasErrors(['joined_at' => 'Joined date cannot be after the confirmation date (01 Jul 2019).']);
        $this->withUnencryptedCookie('amanahku-lang', 'ms')
            ->post(route('employees.update', $e), $this->form($e, '2019-07-01', ['joined_at' => '2019-09-01']))
            ->assertSessionHasErrors(['joined_at' => 'Tarikh mula kerja tidak boleh selepas tarikh pengesahan (01 Jul 2019).']);
        $this->assertSame('2019-04-01', $e->refresh()->joined_at->toDateString());

        // Both moved later in one save: each is checked against the other's new value.
        $this->post(route('employees.update', $e), $this->form($e, '2019-12-01', ['joined_at' => '2019-09-01']))->assertSessionHasNoErrors();
        $this->assertSame(['2019-09-01', '2019-12-01'], [$e->refresh()->joined_at->toDateString(), $e->confirmed_at->toDateString()]);
    }

    public function test_joined_and_confirmed_rows_move_later_together(): void
    {
        $this->login('hr');
        $e = $this->staff();
        $this->post(route('employees.update', $e), $this->form($e, '2019-07-01'))->assertSessionHasNoErrors();

        $this->post(route('employees.update', $e), $this->form($e->refresh(), '2019-07-01', ['joined_at' => '2019-08-01']))->assertSessionHasErrors('joined_at');
        $this->post(route('employees.update', $e), $this->form($e, '2019-12-01', ['joined_at' => '2019-08-01']))->assertSessionHasNoErrors();

        $this->assertSame(['2019-08-01', '2019-12-01'], [$e->refresh()->joined_at->toDateString(), $e->confirmed_at->toDateString()]);
        $this->assertSame(['2019-12-01'], $this->confirmedRows($e));
        $this->assertSame('2019-08-01', EmployeeProgression::where('employee_id', $e->id)->where('type', 'hired')->sole()->effective_on->toDateString());
    }

    public function test_staff_whose_dates_already_disagree_can_still_save_other_fields(): void
    {
        $this->login('hr');
        $e = $this->staff(['joined_at' => '2020-01-01', 'confirmed_at' => '2019-07-01']);

        $this->post(route('employees.update', $e), $this->form($e, '2019-07-01', ['nickname' => 'Dibah']))->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame(['Dibah', '2020-01-01', '2019-07-01'], [$e->nickname, $e->joined_at->toDateString(), $e->confirmed_at->toDateString()]);
    }
}
