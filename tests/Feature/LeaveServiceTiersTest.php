<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LeaveLedger;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Entitlement by length of service (SPEC-20261228 AC1) and who may set the rule (AC4).
 * Annual: under 5 years 15, 5 years or more 18. Medical: under 2 years 14, 2 to under 5
 * years 18, 5 years or more 22. Exactly 2 and exactly 5 years are the higher tier.
 */
class LeaveServiceTiersTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private LeaveType $annual;

    private LeaveType $medical;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-01 09:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
        $this->annual = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 15,
            'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]],
        ]);
        $this->medical = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Medical', 'entitlement' => 14,
            'service_tiers' => [['years' => 5, 'days' => 22], ['years' => 0, 'days' => 14], ['years' => 2, 'days' => 18]],
        ]);
        app(CurrentTenant::class)->set(null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    private function member(string $role, ?string $joined = '2020-01-01'): Employee
    {
        $this->seq++;
        $user = User::create(['name' => "P{$this->seq}", 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => "P{$this->seq}",
            'status' => 'active', 'workload' => 'green', 'joined_at' => $joined,
        ]);
    }

    /** Service is measured on 31 Dec 2027, so each joined date gives the named length. */
    public static function services(): array
    {
        return [
            '1y364d' => ['2026-01-01', 1, 15.0, 14.0],
            '2y' => ['2025-12-31', 2, 15.0, 18.0],
            '4y364d' => ['2023-01-01', 4, 15.0, 18.0],
            '5y' => ['2022-12-31', 5, 18.0, 22.0],
            'new joiner' => ['2027-02-15', 0, 15.0, 14.0],
            'no joined date' => [null, 0, 15.0, 14.0],
        ];
    }

    #[DataProvider('services')]
    public function test_service_length_gives_the_right_annual_and_medical_leave(?string $joined, int $years, float $annual, float $medical): void
    {
        $employee = $this->member('employee', $joined);

        $this->assertSame($years, LeaveLedger::serviceYears($employee->joined_at, 2027));
        $this->assertSame($annual, LeaveLedger::ruleEntitlement($employee, $this->annual, 2027));
        $this->assertSame($medical, LeaveLedger::ruleEntitlement($employee, $this->medical, 2027));
    }

    public function test_a_tier_reached_during_the_year_counts_for_the_whole_year(): void
    {
        // 5 years on 1 Dec 2028: 18 for all of 2028, 15 for 2027.
        $employee = $this->member('employee', '2023-12-01');

        $this->assertSame(15.0, LeaveLedger::ruleEntitlement($employee, $this->annual, 2027));
        $this->assertSame(18.0, LeaveLedger::ruleEntitlement($employee, $this->annual, 2028));
    }

    public function test_2026_keeps_the_flat_entitlement_it_was_set_against(): void
    {
        $this->assertSame(14.0, LeaveLedger::ruleEntitlement($this->member('employee', '2010-01-01'), $this->medical, 2026));
    }

    public function test_correcting_a_joined_date_moves_this_years_balance_with_the_tier(): void
    {
        // Recorded as joining in 2025 (15 days), really joined in 2020 (18 days).
        $staff = $this->member('employee', '2025-03-01');
        $annual = LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 10]);
        $medical = LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->medical->id, 'year' => 2027, 'balance' => 14]);
        $own = LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2028, 'balance' => 9, 'entitlement' => 9]);

        $staff->update(['joined_at' => '2020-03-01']);

        $this->assertSame(13.0, (float) $annual->fresh()->balance);   // 5 taken, still taken: 18 − 5
        $this->assertSame(18.0, (float) $medical->fresh()->balance);  // 18 → 22 total, 4 taken
        $this->assertSame(18.0, $annual->fresh()->effectiveEntitlement());
        $this->assertSame(9.0, (float) $own->fresh()->balance, 'A total HR typed by hand does not move.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'Leave entitlement followed joined date', 'target' => 'P1 · Annual 2027 · 15 → 18 days']);
    }

    public function test_a_new_year_opens_with_the_tier_and_a_hand_set_total_still_wins(): void
    {
        $employee = $this->member('employee', '2021-06-01');
        LeaveBalance::create(['employee_id' => $employee->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 0]);

        $row = LeaveLedger::rowFor($employee, $this->annual, 2027);
        $this->assertSame(18.0, (float) $row->balance);
        $this->assertSame(18.0, $row->effectiveEntitlement());

        $row->update(['entitlement' => 20]);
        $this->assertSame(20.0, $row->fresh()->effectiveEntitlement());
    }

    public function test_a_july_2026_joiner_with_a_typed_8_gets_15_for_2027_plus_the_days_carried(): void
    {
        $this->annual->update(['max_carry_forward' => 7]);
        $staff = $this->member('employee', '2026-07-01');
        Carbon::setTestNow('2026-12-10 09:00:00');
        $row2026 = LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 5, 'entitlement' => 8]);

        Carbon::setTestNow('2027-01-01 01:00:00');
        $this->artisan('leave:carry-forward')->assertSuccessful();

        // The typed 8 stays on 2026 only; 2027 follows the rule.
        $row2027 = LeaveBalance::where('employee_id', $staff->id)->where('year', 2027)->firstOrFail();
        $this->assertNull($row2027->entitlement);
        $this->assertSame(20.0, (float) $row2027->balance);            // 15 + 5 carried
        $this->assertSame(20.0, $row2027->effectiveEntitlement());
        $this->assertSame(5.0, (float) $row2027->carried_forward);
        $this->assertSame(8.0, $row2026->fresh()->effectiveEntitlement());
        $this->assertSame(5.0, (float) $row2026->fresh()->balance);

        // HR can still type a 2027 total on purpose, and it then wins.
        $row2027->update(['entitlement' => 12]);
        $this->assertSame(17.0, $row2027->fresh()->effectiveEntitlement()); // 12 + 5 carried
    }

    public function test_a_type_without_tiers_keeps_its_flat_entitlement(): void
    {
        app(CurrentTenant::class)->set($this->tenant);
        $marriage = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Marriage', 'entitlement' => 3]);
        app(CurrentTenant::class)->set(null);

        $this->assertSame(3.0, LeaveLedger::ruleEntitlement($this->member('employee', '2010-01-01'), $marriage, 2027));
    }

    // --- AC4: who sets the rule ------------------------------------------------

    private function rulePost(Employee $actor, array $tiers)
    {
        return $this->actingAs($actor->user)->withSession(['current_tenant' => $this->tenant->id])
            ->post(route('leave.types.update', $this->annual), [
                'name' => 'Annual', 'entitlement' => 15, 'min_notice_days' => 3, 'service_tiers' => $tiers,
            ]);
    }

    public function test_hr_changes_the_rule_and_it_is_audited_and_reaches_open_years(): void
    {
        $hr = $this->member('hr');
        $staff = $this->member('employee', '2025-01-10');
        $row = LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 12]);

        $this->rulePost($hr, [['years' => 0, 'days' => 16], ['years' => 5, 'days' => 20], ['years' => '', 'days' => '']])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([['years' => 0, 'days' => 16.0], ['years' => 5, 'days' => 20.0]], $this->annual->fresh()->serviceTiers());
        // 3 days already taken stay taken: 15 → 16 total moves 12 → 13 left.
        $this->assertSame(13.0, (float) $row->fresh()->balance);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'Changed leave entitlement rule',
            'target' => 'Annual · 0y 15 · 5y 18 → 0y 16 · 5y 20 · 1 balance(s) moved',
        ]);
    }

    public function test_others_cannot_change_the_rule(): void
    {
        foreach (['employee', 'manager'] as $role) {
            $this->rulePost($this->member($role), [['years' => 0, 'days' => 30]])->assertForbidden();
        }

        $this->assertSame(15.0, $this->annual->fresh()->serviceTiers()[0]['days']);
        $this->assertSame(0, AuditLog::where('action', 'Changed leave entitlement rule')->count());
    }

    public function test_the_first_tier_must_start_at_zero_years(): void
    {
        $this->rulePost($this->member('hr'), [['years' => 2, 'days' => 18]])->assertSessionHasErrors('service_tiers');

        $this->assertSame(15.0, $this->annual->fresh()->serviceTiers()[0]['days']);
    }

    public function test_hr_sees_the_rule_on_leave_setup(): void
    {
        $this->actingAs($this->member('hr')->user)->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/leave-setup')->assertOk()
            ->assertSee('15 days, 18 after 5 years.')
            ->assertSee("'service_tiers[' + i + '][years]'", false)
            ->assertSee('Someone who joins mid-year gets the full number, not a share of it.')
            ->assertSee('They lapse on 1 January');
    }
}
