<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * leave:year-report lists live leave the old single-balance code charged to the wrong
 * year and each person's balance under the new rules, and changes nothing.
 */
class LeaveYearReportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    public function test_it_lists_wrong_year_leave_and_balances_without_writing(): void
    {
        Carbon::setTestNow('2026-12-28 10:00:00');
        $tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($tenant);

        $annual = LeaveType::create(['name' => 'Annual', 'entitlement' => 16, 'max_carry_forward' => 5,
            'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]]]);
        $emergency = LeaveType::create(['name' => 'Emergency', 'entitlement' => 5, 'is_unplanned' => true]);
        $aina = Employee::create(['name' => 'Aina', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2021-05-01']);
        $budi = Employee::create(['name' => 'Budi', 'status' => 'active', 'workload' => 'green']);
        LeaveBalance::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'year' => 2026, 'balance' => 7]);
        LeaveBalance::create(['employee_id' => $budi->id, 'leave_type_id' => $annual->id, 'year' => 2026, 'balance' => 10]);
        LeaveBalance::create(['employee_id' => $budi->id, 'leave_type_id' => $emergency->id, 'year' => 2026, 'balance' => 3]);
        // Approved on 20 Dec under the old code, all three days in January 2027.
        LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2027-01-04',
            'date_to' => '2027-01-06', 'days' => 3, 'status' => 'approved', 'approved_at' => '2026-12-20 10:00:00']);
        LeaveRequest::create(['employee_id' => $budi->id, 'leave_type_id' => $emergency->id, 'date_from' => '2026-11-02',
            'date_to' => '2026-11-03', 'days' => 2, 'status' => 'approved', 'approved_at' => '2026-11-02 10:00:00']);
        app(CurrentTenant::class)->set(null);

        $before = [LeaveBalance::count(), LeaveRequest::count(), AuditLog::count(), LeaveBalance::sum('balance')];

        $this->artisan('leave:year-report', ['--tenant' => 'acme'])
            ->expectsOutputToContain('3d in 2027')
            // Aina: 7 left, +3 returned → 10; 2027 by rule 18 (5y+ on 31 Dec 2027), carry 5.
            ->expectsOutputToContain('+3 -> 10')
            ->expectsOutputToContain('Staff with no joined date (lowest tier until it is set): Budi')
            ->expectsOutputToContain('in place  Annual days by years of service (0y 15 · 5y 18)')
            ->expectsOutputToContain('in place  Annual max carry forward (5)')
            ->expectsOutputToContain('MISSING   Emergency deducts from Annual: is unplanned leave but does not deduct from Annual')
            ->expectsOutputToContain('MISSING   No Medical leave type found.')
            ->expectsOutputToContain('No Unpaid leave type')
            ->expectsOutputToContain('Read-only report: nothing was changed.')
            ->assertSuccessful();

        // Per person: 2026 total 16, 7 left, … 2027 by rule 18, carry 5 (of the stored 7). The 3
        // January days the old code already took from 2026 are not counted again: 0 used, 23 left.
        Artisan::call('leave:year-report', ['--tenant' => 'acme']);
        $this->assertStringContainsString(
            'Aina | Annual | 2021-05-01 | 6 | 16 | 7 | +3 -> 10 | 18 | 5 | 0 | 23',
            preg_replace('/ {2,}/', ' ', Artisan::output()),
        );

        $this->assertSame($before, [LeaveBalance::count(), LeaveRequest::count(), AuditLog::count(), LeaveBalance::sum('balance')]);
    }
}
