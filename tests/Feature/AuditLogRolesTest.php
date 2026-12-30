<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Audit Logs list the latest rows of the whole tenant, and those rows carry pay figures of
 * named people (salary changes, allowances, back pay). So the screen and its CSV export have
 * the audience of pay: HR and director (Permissions::PAY_ROLES). Staff, a staff member with
 * a direct report, managers and management are refused on the route, and see no menu entry
 * or oversight card.
 */
class AuditLogRolesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->tenant = Tenant::where('slug', 'unijaya')->firstOrFail();
    }

    private function member(string $role, bool $withReport = false): User
    {
        $user = User::create([
            'name' => 'Audit '.$role,
            'email' => $role.($withReport ? '-lead' : '').'@audit-roles.test',
            'password' => Hash::make('password'),
        ]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        $employee = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id,
            'name' => 'Audit '.$role, 'status' => 'active', 'workload' => 'green',
        ]);
        if ($withReport) {
            Employee::create([
                'tenant_id' => $this->tenant->id, 'name' => 'Report of '.$role,
                'status' => 'active', 'workload' => 'green', 'reports_to_id' => $employee->id,
            ]);
        }

        return $user;
    }

    private function actAs(User $user): void
    {
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);
    }

    private function seedPayRow(): void
    {
        AuditLog::create([
            'tenant_id' => $this->tenant->id,
            'actor_name' => 'HR',
            'action' => 'Added fixed transaction',
            'target' => 'Demo Staff · Elaun · RM 450.00',
        ]);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function refused(): array
    {
        return [
            'employee' => ['employee', false],
            'employee with a direct report' => ['employee', true],
            'manager' => ['manager', false],
            'management' => ['management', false],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function allowed(): array
    {
        return [
            'hr' => ['hr'],
            'director' => ['director'],
        ];
    }

    #[DataProvider('refused')]
    public function test_refused_roles_cannot_open_audit_logs_or_see_its_links(string $role, bool $withReport): void
    {
        $this->seedPayRow();
        $this->actAs($this->member($role, $withReport));

        $this->get('/app/audit')->assertForbidden();
        $this->get('/app/audit/export')->assertForbidden();
        $this->get('/app/dash')->assertOk()->assertDontSee(route('app.screen', 'audit'), false);

        // The oversight hub stays open to whoever had it (manager, management, or a staff
        // member with a report) but no longer offers the Audit Logs card.
        $oversight = $this->get('/app/oversight');
        if ($oversight->status() === 200) {
            $oversight->assertDontSee(route('app.screen', 'audit'), false);
        }
    }

    #[DataProvider('allowed')]
    public function test_hr_and_director_open_audit_logs(string $role): void
    {
        $this->seedPayRow();
        $this->actAs($this->member($role));

        $this->get('/app/audit')->assertOk()->assertSee('RM 450.00');
        $this->get('/app/audit/export')->assertOk();
        $this->get('/app/dash')->assertOk()->assertSee(route('app.screen', 'audit'), false);
        $this->get('/app/oversight')->assertOk()->assertSee(route('app.screen', 'audit'), false);
    }

    public function test_a_manager_and_a_lead_keep_the_other_oversight_screens(): void
    {
        foreach ([[$this->member('manager'), 'manager'], [$this->member('employee', true), 'lead']] as [$user]) {
            $this->actAs($user);
            foreach (['oversight', 'attendance-report', 'reports'] as $screen) {
                $this->get("/app/{$screen}")->assertOk();
            }
        }
    }
}
