<?php

namespace Tests\Feature;

use App\Console\Commands\CorrectLeaveYearCharges;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * leave:correct-year-charges lists approved 2027 leave the old code took from 2026 and
 * changes nothing; with --apply and chosen ids it moves those days to 2027, records the
 * charge, audits it, and refuses a second run.
 */
class CorrectLeaveYearChargesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private LeaveType $annual;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->annual = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 15, 'max_carry_forward' => 7,
            'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    private function staff(float $left2026): Employee
    {
        $user = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        $staff = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => 'Staff', 'status' => 'active',
            'workload' => 'green', 'joined_at' => '2024-03-01',
        ]);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => $left2026]);

        return $staff;
    }

    /** Approved by the old code: no recorded charge, all of it came off the 2026 row. */
    private function legacyLeave(Employee $staff, string $from = '2027-01-04', string $to = '2027-01-05', float $days = 2): LeaveRequest
    {
        return LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $staff->id, 'leave_type_id' => $this->annual->id,
            'date_from' => $from, 'date_to' => $to, 'days' => $days, 'status' => 'approved', 'approved_at' => now(),
        ]);
    }

    private function balance(Employee $staff, int $year): ?float
    {
        $value = LeaveBalance::where('employee_id', $staff->id)->where('year', $year)->value('balance');

        return $value === null ? null : (float) $value;
    }

    private function corrections(): int
    {
        return AuditLog::withoutGlobalScopes()->where('action', CorrectLeaveYearCharges::ACTION)->count();
    }

    public function test_by_default_it_lists_before_and_after_and_changes_nothing(): void
    {
        $staff = $this->staff(10);
        $leave = $this->legacyLeave($staff);
        $this->legacyLeave($staff, '2026-12-14', '2026-12-15');

        $this->assertSame(0, Artisan::call('leave:correct-year-charges'));
        $out = preg_replace('/ {2,}/', ' ', Artisan::output());

        $this->assertStringContainsString("| {$leave->id} | Staff | Annual | 2027-01-04 to 2027-01-05 | 2 | 10 -> 12 | (opens) 15 -> 13 | |", $out);
        $this->assertStringNotContainsString('2026-12-14', $out, 'Leave inside 2026 is already right.');
        $this->assertStringContainsString('Nothing was changed.', $out);
        $this->assertSame(10.0, $this->balance($staff, 2026));
        $this->assertNull($this->balance($staff, 2027), 'Listing does not even open 2027.');
        $this->assertNull($leave->fresh()->charged);
        $this->assertSame(0, $this->corrections());
    }

    public function test_apply_before_1_january_moves_the_days_audits_and_refuses_a_second_run(): void
    {
        $staff = $this->staff(10);
        $leave = $this->legacyLeave($staff);

        $this->artisan('leave:correct-year-charges', ['--apply' => true, '--request' => [$leave->id]])
            ->expectsOutputToContain("#{$leave->id} Staff: 2 days moved from 2026 to 2027.")
            ->assertSuccessful();

        $this->assertSame(12.0, $this->balance($staff, 2026));
        $this->assertSame(13.0, $this->balance($staff, 2027));
        $this->assertSame([[$this->annual->id, 2027, 2]], $leave->fresh()->charged);
        $log = AuditLog::withoutGlobalScopes()->where('action', CorrectLeaveYearCharges::ACTION)->sole();
        $this->assertSame($this->tenant->id, $log->tenant_id);
        $this->assertSame("Staff · Annual #{$leave->id} 4 Jan 2027 – 5 Jan 2027 · 2 days moved to 2027 · 2026 10 → 12 · 2027 15 → 13", $log->target);

        $this->artisan('leave:correct-year-charges', ['--apply' => true, '--request' => [$leave->id]])
            ->expectsOutputToContain("#{$leave->id}: not approved 2027 leave charged to 2026")
            ->assertFailed();
        $this->assertSame(12.0, $this->balance($staff, 2026));
        $this->assertSame(13.0, $this->balance($staff, 2027));
        $this->assertSame(1, $this->corrections());

        // 1 January: the carry is worked out from the corrected 2026 balance (12 → capped at 7).
        Carbon::setTestNow('2027-01-01 01:00:00');
        $this->artisan('leave:carry-forward')->assertSuccessful();
        $this->assertSame(20.0, $this->balance($staff, 2027));
    }

    public function test_after_1_january_the_carry_rises_with_the_days_given_back(): void
    {
        $staff = $this->staff(3);
        Carbon::setTestNow('2027-01-02 09:00:00');
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 18, 'carried_forward' => 3]);
        $leave = $this->legacyLeave($staff, '2027-01-04', '2027-01-05');

        Artisan::call('leave:correct-year-charges');
        $this->assertStringContainsString('| 3 -> 5 | 18 -> 18 | carry +2 |', preg_replace('/ {2,}/', ' ', Artisan::output()));

        $this->artisan('leave:correct-year-charges', ['--apply' => true, '--request' => [$leave->id]])->assertSuccessful();

        $this->assertSame(5.0, $this->balance($staff, 2026));
        $row = LeaveBalance::where('employee_id', $staff->id)->where('year', 2027)->first();
        $this->assertSame(5.0, (float) $row->carried_forward);
        $this->assertSame(18.0, (float) $row->balance, '18 + 2 more carried − 2 charged.');
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'Carry-forward reworked')->count());
    }

    public function test_a_2027_balance_that_cannot_cover_it_is_refused_and_nothing_changes(): void
    {
        $staff = $this->staff(10);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 1]);
        $leave = $this->legacyLeave($staff);

        Artisan::call('leave:correct-year-charges');
        $this->assertStringContainsString('short by 1: refused', Artisan::output());

        $this->artisan('leave:correct-year-charges', ['--apply' => true, '--request' => [$leave->id]])
            ->expectsOutputToContain("Staff's 2027 balance cannot cover 2 days (short by 1). HR to decide. Nothing changed.")
            ->assertFailed();

        $this->assertSame(10.0, $this->balance($staff, 2026));
        $this->assertSame(1.0, $this->balance($staff, 2027));
        $this->assertNull($leave->fresh()->charged);
        $this->assertSame(0, $this->corrections());
    }

    public function test_only_a_request_crossing_the_year_moves_just_its_new_year_days(): void
    {
        $staff = $this->staff(10);
        // Wed 30 Dec – Tue 5 Jan: 30, 31 Dec, 1, 4, 5 Jan; 2 days stay in 2026.
        $leave = $this->legacyLeave($staff, '2026-12-30', '2027-01-05', 5);

        $this->artisan('leave:correct-year-charges', ['--apply' => true, '--request' => [$leave->id]])->assertSuccessful();

        $this->assertSame([[$this->annual->id, 2026, 2], [$this->annual->id, 2027, 3]], $leave->fresh()->charged);
        $this->assertSame(13.0, $this->balance($staff, 2026));
        $this->assertSame(12.0, $this->balance($staff, 2027));
    }

    public function test_a_corrected_request_cancelled_later_returns_each_day_to_its_own_year(): void
    {
        $staff = $this->staff(10);
        $leave = $this->legacyLeave($staff);
        $this->artisan('leave:correct-year-charges', ['--apply' => true, '--request' => [$leave->id]])->assertSuccessful();

        $this->actingAs($staff->user)->withSession(['current_tenant' => $this->tenant->id])
            ->post("/app/leave/{$leave->id}/cancel")->assertRedirect();

        $this->assertSame(12.0, $this->balance($staff, 2026));
        $this->assertSame(15.0, $this->balance($staff, 2027));
    }

    public function test_it_needs_chosen_ids_to_apply_and_ids_only_with_apply(): void
    {
        $staff = $this->staff(10);
        $leave = $this->legacyLeave($staff);

        $this->artisan('leave:correct-year-charges', ['--apply' => true])->assertFailed();
        $this->artisan('leave:correct-year-charges', ['--request' => [$leave->id]])->assertFailed();

        $this->assertSame(10.0, $this->balance($staff, 2026));
        $this->assertNull($leave->fresh()->charged);
    }
}
