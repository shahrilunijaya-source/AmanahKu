<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPermission;
use App\Support\Permissions;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Only someone who may see pay (HR, director, super admin) may give or take a pay role, or
 * take over an account that holds one: role, data scope, permission overrides, password
 * reset, resend invite and the login email. Management keeps all of that for everybody else.
 */
class PayRoleAdminTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
    }

    /** A member with a login and a staff record; returns the record (user via ->user_id). */
    private function member(string $role, string $key, bool $activated = true): Employee
    {
        $user = User::create(['name' => ucfirst($key), 'email' => $key.'@example.com', 'password' => Hash::make('password')]);
        $user->forceFill(['password_change_required' => ! $activated])->save();
        $user->tenants()->attach($this->tenant->id, ['role' => $role, 'data_scope' => Permissions::defaultScopeForRole($role)]);

        return Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => ucfirst($key), 'email' => $key.'@example.com',
            'status' => 'active', 'workload' => 'green', 'joined_at' => '2025-01-06',
        ]);
    }

    private function actAs(Employee $actor): void
    {
        $this->actingAs(User::find($actor->user_id))->withSession(['current_tenant' => $this->tenant->id]);
    }

    private function pivot(Employee $employee): object
    {
        return DB::table('tenant_user')->where('tenant_id', $this->tenant->id)->where('user_id', $employee->user_id)->first();
    }

    /** @return array<string, array{0: string}> */
    public static function payRoles(): array
    {
        return ['hr' => ['hr'], 'director' => ['director']];
    }

    /** @return array<string, array{0: string}> */
    public static function payActors(): array
    {
        return ['hr' => ['hr'], 'director' => ['director']];
    }

    // --- Role --------------------------------------------------------------

    #[DataProvider('payRoles')]
    public function test_management_cannot_give_a_pay_role(string $payRole): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('employee', 'staff');

        $this->postJson(route('admin.roles.update', $target->user_id), ['role' => $payRole])
            ->assertForbidden()->assertJson(['ok' => false, 'message' => Permissions::PAY_ROLE_REFUSED]);

        $this->assertSame('employee', $this->pivot($target)->role);
    }

    #[DataProvider('payRoles')]
    public function test_management_cannot_take_a_pay_role_away(string $payRole): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member($payRole, 'paid');

        $this->post(route('admin.roles.update', $target->user_id), ['role' => 'employee'])
            ->assertRedirect()->assertSessionHas('error', Permissions::PAY_ROLE_REFUSED);

        $this->assertSame($payRole, $this->pivot($target)->role);
    }

    public function test_management_still_changes_the_role_of_everyone_else(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('employee', 'staff');

        $this->postJson(route('admin.roles.update', $target->user_id), ['role' => 'manager'])->assertOk();
        $this->assertSame('manager', $this->pivot($target)->role);

        $this->postJson(route('admin.roles.update', $target->user_id), ['role' => 'management'])->assertOk();
        $this->assertSame('management', $this->pivot($target)->role);
    }

    #[DataProvider('payActors')]
    public function test_hr_and_director_give_and_take_pay_roles(string $actor): void
    {
        $this->actAs($this->member($actor, 'payer'));
        $target = $this->member('employee', 'staff');

        $this->postJson(route('admin.roles.update', $target->user_id), ['role' => 'hr'])->assertOk();
        $this->assertSame('hr', $this->pivot($target)->role);

        $this->postJson(route('admin.roles.update', $target->user_id), ['role' => 'employee'])->assertOk();
        $this->assertSame('employee', $this->pivot($target)->role);
    }

    /** Lockout escape: a company with no HR and no director gets one through the super admin. */
    public function test_super_admin_can_give_hr_in_a_company_without_hr_or_director(): void
    {
        $super = User::create(['name' => 'Platform', 'email' => 'super@example.com', 'password' => Hash::make('password')]);
        $super->forceFill(['is_super_admin' => true])->save();
        $target = $this->member('management', 'boss');

        $this->actingAs($super)->withSession(['current_tenant' => $this->tenant->id])
            ->postJson(route('admin.roles.update', $target->user_id), ['role' => 'hr'])->assertOk();

        $this->assertSame('hr', $this->pivot($target)->role);
    }

    public function test_super_admin_can_add_an_hr_member_from_the_company_page(): void
    {
        $super = User::create(['name' => 'Platform', 'email' => 'super@example.com', 'password' => Hash::make('password')]);
        $super->forceFill(['is_super_admin' => true])->save();
        $newcomer = User::create(['name' => 'New HR', 'email' => 'newhr@example.com', 'password' => Hash::make('password')]);

        $this->actingAs($super)->post(route('superadmin.companies.members.assign', $this->tenant), ['email' => $newcomer->email, 'role' => 'hr'])
            ->assertRedirect();

        $this->assertSame('hr', DB::table('tenant_user')->where('tenant_id', $this->tenant->id)->where('user_id', $newcomer->id)->value('role'));
    }

    // --- Scope and permission overrides -------------------------------------

    #[DataProvider('payRoles')]
    public function test_management_cannot_change_the_scope_of_a_pay_role(string $payRole): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member($payRole, 'paid');
        $before = $this->pivot($target)->data_scope;

        $this->postJson(route('admin.scope.update', $target->user_id), ['data_scope' => 'own'])->assertForbidden();

        $this->assertSame($before, $this->pivot($target)->data_scope);
    }

    public function test_management_still_changes_the_scope_of_everyone_else(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('manager', 'lead');

        $this->postJson(route('admin.scope.update', $target->user_id), ['data_scope' => 'department'])->assertOk();
        $this->assertSame('department', $this->pivot($target)->data_scope);
    }

    #[DataProvider('payActors')]
    public function test_hr_and_director_change_the_scope_of_a_pay_role(string $actor): void
    {
        $this->actAs($this->member($actor, 'payer'));
        $target = $this->member('hr', 'otherhr');

        $this->postJson(route('admin.scope.update', $target->user_id), ['data_scope' => 'branch'])->assertOk();
        $this->assertSame('branch', $this->pivot($target)->data_scope);
    }

    #[DataProvider('payRoles')]
    public function test_management_cannot_set_permission_overrides_on_a_pay_role(string $payRole): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member($payRole, 'paid');
        $perm = Permissions::overridable()[0];

        $this->postJson(route('admin.permissions.update', $target->user_id), ['perm' => [$perm => 'deny']])->assertForbidden();

        $this->assertSame(0, UserPermission::where('user_id', $target->user_id)->count());
    }

    #[DataProvider('payActors')]
    public function test_hr_and_director_set_permission_overrides_on_a_pay_role(string $actor): void
    {
        $this->actAs($this->member($actor, 'payer'));
        $target = $this->member('hr', 'otherhr');
        $granted = Permissions::forRole('hr');
        $perm = collect(Permissions::overridable())->first(fn ($p) => in_array($p, $granted, true));

        $this->postJson(route('admin.permissions.update', $target->user_id), ['perm' => [$perm => 'deny']])->assertOk();

        $this->assertSame(1, UserPermission::where('user_id', $target->user_id)->count());
    }

    // --- Password reset and resend invite -----------------------------------

    #[DataProvider('payRoles')]
    public function test_management_cannot_reset_the_password_of_a_pay_role(string $payRole): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member($payRole, 'paid');
        $hash = User::find($target->user_id)->password;

        $this->post(route('members.reset-password', $target))
            ->assertRedirect()->assertSessionHas('error', Permissions::PAY_ROLE_REFUSED);

        $this->assertSame($hash, User::find($target->user_id)->password);
    }

    public function test_management_still_resets_the_password_of_everyone_else(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('manager', 'lead');
        $hash = User::find($target->user_id)->password;

        $this->post(route('members.reset-password', $target))->assertRedirect()->assertSessionMissing('error');

        $this->assertNotSame($hash, User::find($target->user_id)->password);
    }

    #[DataProvider('payActors')]
    public function test_hr_and_director_reset_the_password_of_a_pay_role(string $actor): void
    {
        $this->actAs($this->member($actor, 'payer'));
        $target = $this->member('director', 'dir');
        $hash = User::find($target->user_id)->password;

        $this->post(route('members.reset-password', $target))->assertRedirect()->assertSessionMissing('error');

        $this->assertNotSame($hash, User::find($target->user_id)->password);
    }

    #[DataProvider('payRoles')]
    public function test_management_cannot_resend_the_invite_of_a_pay_role(string $payRole): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member($payRole, 'paid', activated: false);
        $hash = User::find($target->user_id)->password;

        $this->post(route('members.resend-invite', $target))
            ->assertRedirect()->assertSessionHas('error', Permissions::PAY_ROLE_REFUSED);

        $this->assertSame($hash, User::find($target->user_id)->password);
        Notification::assertNothingSent();
    }

    #[DataProvider('payActors')]
    public function test_hr_and_director_resend_the_invite_of_a_pay_role(string $actor): void
    {
        $this->actAs($this->member($actor, 'payer'));
        $target = $this->member('hr', 'newhr', activated: false);

        $this->post(route('members.resend-invite', $target))->assertRedirect()->assertSessionMissing('error');
    }

    public function test_management_still_resends_the_invite_of_everyone_else(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('employee', 'staff', activated: false);

        $this->post(route('members.resend-invite', $target))->assertRedirect()->assertSessionMissing('error');
    }

    // --- Login email --------------------------------------------------------

    /** @return array<string, mixed> */
    private function editPayload(Employee $e, string $email): array
    {
        return ['name' => $e->name, 'email' => $email, 'status' => 'active'];
    }

    #[DataProvider('payRoles')]
    public function test_management_cannot_change_the_login_email_of_a_pay_role(string $payRole): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member($payRole, 'paid');

        $this->post(route('employees.update', $target), $this->editPayload($target, 'attacker@example.com'))
            ->assertRedirect()->assertSessionHasErrors(['email' => Permissions::PAY_ROLE_REFUSED]);

        $this->assertSame('paid@example.com', $target->fresh()->email);
        $this->assertSame('paid@example.com', User::find($target->user_id)->email);
    }

    public function test_management_still_edits_a_pay_role_record_without_touching_the_email(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('hr', 'paid');

        $this->post(route('employees.update', $target), ['name' => 'Renamed Person', 'email' => 'paid@example.com', 'status' => 'active'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Renamed Person', $target->fresh()->name);
    }

    public function test_management_still_changes_the_login_email_of_everyone_else(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('employee', 'staff');

        $this->post(route('employees.update', $target), $this->editPayload($target, 'staff2@example.com'))->assertSessionHasNoErrors();

        $this->assertSame('staff2@example.com', $target->fresh()->email);
    }

    #[DataProvider('payActors')]
    public function test_hr_and_director_change_the_login_email_of_a_pay_role(string $actor): void
    {
        $this->actAs($this->member($actor, 'payer'));
        $target = $this->member('director', 'dir');

        $this->post(route('employees.update', $target), $this->editPayload($target, 'dir2@example.com'))->assertSessionHasNoErrors();

        $this->assertSame('dir2@example.com', $target->fresh()->email);
    }

    /** A staff email that drifted from the login (import) must not let the login move. */
    public function test_management_cannot_move_a_pay_role_login_when_the_staff_email_drifted(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('hr', 'paid');
        $target->forceFill(['email' => 'attacker@example.com'])->save();

        $this->post(route('employees.update', $target), $this->editPayload($target, 'attacker@example.com'))
            ->assertSessionHasErrors(['email' => Permissions::PAY_ROLE_REFUSED]);

        $this->assertSame('paid@example.com', User::find($target->user_id)->email);
    }

    public function test_import_does_not_change_the_email_of_a_pay_role_login_for_management(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('director', 'dir');
        $csv = "name,email\nDir,attacker@example.com\n";

        $this->post(route('employees.import'), ['file' => UploadedFile::fake()->createWithContent('staff.csv', $csv)])->assertRedirect();

        $this->assertSame('dir@example.com', $target->fresh()->email);
    }

    public function test_hr_import_still_changes_the_email_of_a_pay_role_record(): void
    {
        $this->actAs($this->member('hr', 'payer'));
        $target = $this->member('director', 'dir');
        $csv = "name,email\nDir,dir2@example.com\n";

        $this->post(route('employees.import'), ['file' => UploadedFile::fake()->createWithContent('staff.csv', $csv)])->assertRedirect();

        $this->assertSame('dir2@example.com', $target->fresh()->email);
    }

    /** A super admin with a staff record here: only a super admin may touch that login. */
    public function test_hr_cannot_take_over_a_super_admin_login(): void
    {
        $this->actAs($this->member('hr', 'payer'));
        $target = $this->member('employee', 'platform');
        User::find($target->user_id)->forceFill(['is_super_admin' => true])->save();

        $this->post(route('employees.update', $target), $this->editPayload($target, 'attacker@example.com'))
            ->assertSessionHasErrors(['email' => Permissions::PAY_ROLE_REFUSED]);

        $this->assertSame('platform@example.com', User::find($target->user_id)->email);
    }

    /** The login is global: an HR elsewhere is not handed over by a manager role here. */
    public function test_management_cannot_reset_a_login_that_is_hr_in_another_company(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('employee', 'twohats');
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        User::find($target->user_id)->tenants()->attach($other->id, ['role' => 'hr']);
        $hash = User::find($target->user_id)->password;

        $this->post(route('members.reset-password', $target))->assertSessionHas('error', Permissions::PAY_ROLE_REFUSED);

        $this->assertSame($hash, User::find($target->user_id)->password);
    }

    public function test_hr_here_cannot_reset_a_login_that_is_hr_in_a_company_they_do_not_run(): void
    {
        $this->actAs($this->member('hr', 'payer'));
        $target = $this->member('employee', 'twohats');
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        User::find($target->user_id)->tenants()->attach($other->id, ['role' => 'director']);
        $hash = User::find($target->user_id)->password;

        $this->post(route('members.reset-password', $target))->assertSessionHas('error', Permissions::PAY_ROLE_REFUSED);

        $this->assertSame($hash, User::find($target->user_id)->password);
    }

    // --- Screens: refused choices are shown disabled with a reason ----------

    public function test_roles_screen_locks_pay_role_rows_for_management(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $this->member('hr', 'paid');

        $this->get(route('app.screen', 'roles'))->assertOk()
            ->assertSee('data-pay-role-locked', false)
            ->assertSee('Hanya HR atau pengarah boleh mengubah ahli ini', false);
    }

    public function test_roles_screen_is_open_for_hr(): void
    {
        $this->actAs($this->member('hr', 'payer'));
        $this->member('director', 'dir');

        $this->get(route('app.screen', 'roles'))->assertOk()->assertDontSee('data-pay-role-locked', false);
    }

    public function test_profile_hides_password_reset_of_a_pay_role_for_management(): void
    {
        $this->actAs($this->member('management', 'boss'));
        $target = $this->member('director', 'dir');

        $this->get(route('app.screen', 'profile').'?emp='.$target->id)->assertOk()
            ->assertSee('data-pay-role-locked', false)
            ->assertDontSee(route('members.reset-password', $target), false);
    }

    public function test_profile_shows_password_reset_of_a_pay_role_for_hr(): void
    {
        $this->actAs($this->member('hr', 'payer'));
        $target = $this->member('director', 'dir');

        $this->get(route('app.screen', 'profile').'?emp='.$target->id)->assertOk()
            ->assertDontSee('data-pay-role-locked', false)
            ->assertSee(route('members.reset-password', $target), false);
    }
}
