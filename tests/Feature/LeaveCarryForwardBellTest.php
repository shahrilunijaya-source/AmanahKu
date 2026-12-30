<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** HR gets the 1 January carry-forward result as a bell, once, and the balances themselves do not change because of it. */
class LeaveCarryForwardBellTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'initials' => 'AL']);
        app(CurrentTenant::class)->set($this->tenant);

        $this->hr = User::create(['name' => 'HR', 'email' => 'hr@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $this->staff->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $employee = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->staff->id, 'name' => 'Ali', 'status' => 'active', 'workload' => 'green']);
        $type = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 18, 'max_carry_forward' => 6]);
        LeaveBalance::create(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => 2026, 'balance' => 14]);

        app(CurrentTenant::class)->set(null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    public function test_hr_gets_one_bell_with_the_result_and_a_rerun_sends_nothing(): void
    {
        Carbon::setTestNow('2027-01-01 01:00');

        $this->artisan('leave:carry-forward')->assertSuccessful();
        $this->artisan('leave:carry-forward')->assertSuccessful();

        $bells = AppNotification::withoutGlobalScopes()->get();
        $this->assertCount(1, $bells);
        $bell = $bells->sole();
        $this->assertSame($this->hr->id, $bell->user_id);
        $this->assertSame('Leave carried into 2027 · Cuti dibawa ke 2027', $bell->title);
        $this->assertStringContainsString('1 balances opened, 8 days expired.', $bell->body);
        $this->assertStringContainsString('tab=balances', $bell->url);
    }
}
