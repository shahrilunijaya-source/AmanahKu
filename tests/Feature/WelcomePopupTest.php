<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The welcome pop-up speaks to staff as staff and to HR as HR, and every way of closing it is remembered. */
class WelcomePopupTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF_LINE = 'Clock in, apply for leave and make claims here. Each screen tells you what to do.';

    private const HR_LINE = 'New to HR? No problem — this system guides you at every step.';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'initials' => 'AL']);
        app(CurrentTenant::class)->set($this->tenant);
    }

    protected function tearDown(): void
    {
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    private function dashAs(string $role): TestResponse
    {
        $user = User::create(['name' => ucfirst($role), 'email' => "{$role}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => ucfirst($role), 'status' => 'active', 'workload' => 'green']);

        return $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id])->get('/app/dash')->assertOk();
    }

    public function test_staff_get_the_staff_wording(): void
    {
        $this->dashAs('employee')
            ->assertSee(self::STAFF_LINE, false)
            ->assertSee('Kehadiran, Cuti dan Tuntutan ada dalam menu.', false)
            ->assertDontSee(self::HR_LINE, false);
    }

    public function test_hr_gets_the_hr_wording(): void
    {
        $this->dashAs('hr')
            ->assertSee(self::HR_LINE, false)
            ->assertDontSee(self::STAFF_LINE, false);
    }

    public function test_escape_and_outside_tap_close_and_remember(): void
    {
        $this->dashAs('employee')
            ->assertSee('@keydown.escape.window="show && close()"', false)
            ->assertSee('@click.outside="show && close()"', false)
            ->assertSee("localStorage.setItem('amanahku-welcomed', '1')", false);
    }
}
