<?php

namespace Tests\Feature;

use App\Http\Controllers\SetupController;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LeaveLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * HR "Leave Setup" — the carry-forward opening-balance grid. Proves HR can seed the
 * per-type leave_balances rows, that non-privileged users are gated out, and that a
 * forged foreign id in the payload can never write a balance across tenants.
 */
class LeaveSetupTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $employee;

    private User $hr;

    private Employee $staff;

    private LeaveType $annual;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);

        $this->employee = User::create(['name' => 'Worker', 'email' => 'worker@example.com', 'password' => Hash::make('password')]);
        $this->employee->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);

        $this->staff = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->employee->id,
            'name' => 'Worker', 'status' => 'active', 'workload' => 'green',
        ]);

        $this->annual = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 18]);
    }

    private function asHr(): self
    {
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    public function test_a_type_that_deducts_from_another_gets_no_opening_balance(): void
    {
        $emergency = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Emergency', 'entitlement' => 0,
            'is_unplanned' => true, 'deducts_from_leave_type_id' => $this->annual->id,
        ]);

        $this->asHr()->post('/app/leave-setup', [
            'balances' => [$this->staff->id => [$this->annual->id => 12, $emergency->id => 5]],
        ])->assertRedirect();

        // Annual is the only balance that exists — Emergency spends it, so a row of its
        // own would be a number nothing ever reads.
        $this->assertEqualsWithDelta(12.0, (float) LeaveBalance::where('leave_type_id', $this->annual->id)->value('balance'), 0.001);
        $this->assertDatabaseMissing('leave_balances', ['leave_type_id' => $emergency->id]);

        // The balances screen shows it read-only, as spending the Annual balance.
        $this->asHr()->get('/app/leave-setup')->assertOk()
            ->assertSee('\u0022kind\u0022:\u0022deducts\u0022,\u0022src\u0022:'.$this->annual->id.',\u0022srcN\u0022:\u0022Annual\u0022', false)
            ->assertSee("'Uses the ' + t.srcN + ' balance, nothing of its own'", false);
    }

    public function test_unpaid_leave_carries_no_quota_and_gets_no_opening_balance(): void
    {
        $unpaid = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Unpaid', 'entitlement' => 0, 'is_unpaid' => true,
        ]);

        $this->asHr()->post('/app/leave-setup', [
            'balances' => [$this->staff->id => [$this->annual->id => 12, $unpaid->id => 5]],
        ])->assertRedirect();

        // Unpaid is not an entitlement — it is salary not paid for a day not worked, so
        // there is no running total to open and everyone can take it.
        $this->assertDatabaseMissing('leave_balances', ['leave_type_id' => $unpaid->id]);
        $this->asHr()->get('/app/leave-setup')->assertOk()->assertSee('No quota: days taken without pay in');

        // Nor can an entitlement be typed back onto the type itself.
        $this->asHr()->post("/app/leave-setup/types/{$unpaid->id}", [
            'name' => 'Unpaid', 'entitlement' => 5,
        ])->assertRedirect();

        $this->assertEqualsWithDelta(0.0, (float) $unpaid->fresh()->entitlement, 0.001);
    }

    public function test_the_two_setup_steps_open_on_their_own_tab(): void
    {
        // Both company-setup steps embed the same screen, so the holiday one is only
        // useful if it carries the tab that actually holds the holiday calendar.
        $steps = app(SetupController::class)->stepDefs();

        $this->assertSame('leave-setup', $steps['leave_types']['screen']);
        $this->assertSame('leave-setup', $steps['holidays']['screen']);
        $this->assertSame(['tab' => 'holidays'], $steps['holidays']['query']);

        // And the screen has to honour it, not just be handed it.
        $this->asHr()->get('/app/leave-setup?tab=holidays')->assertOk()->assertSee("tab: 'holidays'", false);
    }

    public function test_the_balances_grid_renders_a_tick_box_per_person_and_type(): void
    {
        // The controller side of the tick is covered below, but the tick is useless if the
        // grid never draws it — this is the assertion that catches the markup going missing.
        $response = $this->asHr()->get('/app/leave-setup');

        $response->assertOk();
        // Every person × type cell is on the page (not offered yet: on false) ...
        $response->assertSee('\u0022'.$this->staff->id.'_'.$this->annual->id.'\u0022:{\u0022on\u0022:false', false);
        // ... and Save posts applies[person][type] as 0 or 1 once the tick changed.
        $response->assertSee("if (this.changed(k, 'on')) add('applies[' + e + '][' + t + ']', c.on ? 1 : 0);", false);
    }

    public function test_unticking_a_type_stops_it_for_the_person(): void
    {
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 12]);

        // An intern gets no annual leave: HR clears the tick. This year's row is kept,
        // marked opted out, so it is never opened again from the rules (see LeaveLedger).
        $this->asHr()->post('/app/leave-setup', [
            'applies' => [$this->staff->id => [$this->annual->id => 0]],
            'balances' => [$this->staff->id => [$this->annual->id => 12]],
        ])->assertRedirect();

        $this->assertDatabaseHas('leave_balances', [
            'employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'opted_out' => true,
        ]);
        $this->assertFalse(LeaveLedger::isEligible($this->staff, $this->annual));
        $this->assertCount(0, $this->staff->fresh()->leaveBalances);
    }

    public function test_ticking_a_type_with_no_days_opens_it_at_the_rule_amount(): void
    {
        // The tick is the eligibility: without a row the type is never offered. Left
        // blank, the row opens at what the rules give the person, as the 1 January job
        // would open it, never at zero.
        $this->asHr()->post('/app/leave-setup', [
            'applies' => [$this->staff->id => [$this->annual->id => 1]],
            'balances' => [$this->staff->id => [$this->annual->id => '']],
        ])->assertRedirect();

        $this->assertEqualsWithDelta(18.0, (float) LeaveBalance::where('employee_id', $this->staff->id)
            ->where('leave_type_id', $this->annual->id)->value('balance'), 0.001);
    }

    public function test_a_type_the_person_is_not_eligible_for_cannot_be_applied_for(): void
    {
        $this->actingAs($this->employee)->withSession(['current_tenant' => $this->tenant->id])
            ->post('/app/leave', [
                'leave_type_id' => $this->annual->id,
                'date_from' => now()->addDays(10)->toDateString(),
                'date_to' => now()->addDays(10)->toDateString(),
                'reason' => 'Family matters.',
            ])->assertSessionHasErrors('leave_type_id');

        $this->assertDatabaseCount('leave_requests', 0);
    }

    public function test_hr_sees_the_leave_setup_screen(): void
    {
        $this->asHr()->get('/app/leave-setup')->assertOk();
    }

    /**
     * A granted type's quota is handed out one grant at a time on the Replacement tab,
     * each with the remark saying what earned it, so the grid offers no cell to type an
     * opening balance into and a forged figure in the payload writes nothing.
     */
    public function test_a_granted_type_gets_no_opening_balance(): void
    {
        $replacement = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Replacement', 'entitlement' => 0,
            'is_hr_granted_only' => true,
        ]);

        $this->asHr()->post('/app/leave-setup', [
            'balances' => [$this->staff->id => [$this->annual->id => 12, $replacement->id => 4]],
        ])->assertRedirect();

        $this->assertEqualsWithDelta(12.0, (float) LeaveBalance::where('leave_type_id', $this->annual->id)->value('balance'), 0.001);
        $this->assertDatabaseMissing('leave_balances', ['leave_type_id' => $replacement->id]);

        $html = $this->asHr()->get('/app/leave-setup')->assertOk()->getContent();
        $this->assertStringContainsString('Given on the Replacement tab, one grant at a time', $html);
        $this->assertStringNotContainsString('balances['.$this->staff->id.']['.$replacement->id.']', $html);
    }

    /**
     * The grant card is the only place a replacement quota is handed out. It appears only
     * once an HR-granted type exists — a tenant without one has nothing to grant.
     */
    public function test_the_grant_card_appears_only_for_hr_granted_types(): void
    {
        $this->asHr()->get('/app/leave-setup')->assertOk()->assertDontSee(route('leave.grant'), false);

        LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Replacement', 'entitlement' => 0,
            'is_hr_granted_only' => true,
        ]);

        $this->asHr()->get('/app/leave-setup')->assertOk()
            ->assertSee('Grant replacement quota')
            ->assertSee(route('leave.grant'), false);
    }

    public function test_the_balance_grid_is_searchable_by_nickname(): void
    {
        $this->staff->update(['nickname' => 'wory']);

        $html = $this->asHr()->get('/app/leave-setup')->assertOk()->getContent();

        // The search haystack Alpine filters on: display name, legal name and position,
        // lower-cased, one entry per row.
        $this->assertStringContainsString('wory worker', $html);
        // The row shows the name people actually say, with the legal name alongside it.
        $this->assertStringContainsString('\u0022n\u0022:\u0022Wory\u0022,\u0022sub\u0022:\u0022Worker\u0022', $html);
    }

    public function test_employee_cannot_see_the_leave_setup_screen(): void
    {
        $this->actingAs($this->employee)->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/leave-setup')->assertForbidden();
    }

    public function test_hr_sets_an_opening_balance(): void
    {
        $this->asHr()->post('/app/leave-setup', [
            'balances' => [$this->staff->id => [$this->annual->id => 14]],
        ])->assertRedirect();

        $this->assertDatabaseHas('leave_balances', [
            'employee_id' => $this->staff->id,
            'leave_type_id' => $this->annual->id,
            'balance' => 14.0,
        ]);
    }

    public function test_saving_overwrites_an_existing_balance_and_blanks_are_left_untouched(): void
    {
        $sick = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Sick', 'entitlement' => 14]);
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 5]);
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $sick->id, 'balance' => 8]);

        // Overwrite annual to 12; leave the sick cell blank — it must keep its 8.
        $this->asHr()->post('/app/leave-setup', [
            'balances' => [$this->staff->id => [$this->annual->id => 12, $sick->id => '']],
        ])->assertRedirect();

        $this->assertEqualsWithDelta(12.0, (float) LeaveBalance::where('leave_type_id', $this->annual->id)->value('balance'), 0.001);
        $this->assertEqualsWithDelta(8.0, (float) LeaveBalance::where('leave_type_id', $sick->id)->value('balance'), 0.001);
    }

    public function test_employee_cannot_save_balances(): void
    {
        $this->actingAs($this->employee)->withSession(['current_tenant' => $this->tenant->id])
            ->post('/app/leave-setup', [
                'balances' => [$this->staff->id => [$this->annual->id => 99]],
            ])->assertForbidden();

        $this->assertDatabaseCount('leave_balances', 0);
    }

    public function test_a_foreign_tenant_leave_type_id_is_ignored(): void
    {
        // A leave type that belongs to a DIFFERENT tenant.
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $foreignType = LeaveType::create(['tenant_id' => $other->id, 'name' => 'Annual', 'entitlement' => 18]);

        $this->asHr()->post('/app/leave-setup', [
            'balances' => [$this->staff->id => [$foreignType->id => 50]],
        ])->assertRedirect();

        // The forged id was whitelisted out — no balance written for the foreign type.
        $this->assertDatabaseMissing('leave_balances', [
            'employee_id' => $this->staff->id,
            'leave_type_id' => $foreignType->id,
        ]);
    }

    public function test_hr_can_give_one_person_their_own_yearly_total(): void
    {
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 9]);

        $this->asHr()->post('/app/leave-setup', [
            'entitlements' => [$this->staff->id => [$this->annual->id => 14]],
        ])->assertRedirect();

        $row = LeaveBalance::where('leave_type_id', $this->annual->id)->first();
        $this->assertEqualsWithDelta(14.0, $row->entitlement, 0.001);
        $this->assertEqualsWithDelta(14.0, $row->effectiveEntitlement(), 0.001);
        $this->assertTrue($row->hasCustomEntitlement());
        // Only the total was posted, so the balance is left exactly as it was.
        $this->assertEqualsWithDelta(9.0, $row->balance, 0.001);
    }

    public function test_a_total_equal_to_the_default_or_blank_follows_the_type_again(): void
    {
        $row = LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 9, 'entitlement' => 14]);

        // Same as the type's default (18): stored as "follow the default".
        $this->asHr()->post('/app/leave-setup', ['entitlements' => [$this->staff->id => [$this->annual->id => 18]]]);
        $this->assertNull($row->fresh()->entitlement);

        $row->update(['entitlement' => 14]);
        $this->asHr()->post('/app/leave-setup', ['entitlements' => [$this->staff->id => [$this->annual->id => '']]]);
        $this->assertNull($row->fresh()->entitlement);

        // And with no override the person tracks the type, even after HR changes it.
        $this->annual->update(['entitlement' => 20]);
        $this->assertEqualsWithDelta(20.0, $row->fresh()->effectiveEntitlement(), 0.001);
    }

    public function test_a_total_is_never_set_on_a_type_the_person_is_not_offered(): void
    {
        // No balance row = not offered. A total on its own must not open one.
        $this->asHr()->post('/app/leave-setup', ['entitlements' => [$this->staff->id => [$this->annual->id => 14]]]);
        $this->assertDatabaseMissing('leave_balances', ['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id]);

        // Unticked in the same post: the row is marked opted out and takes no total.
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 9]);
        $this->asHr()->post('/app/leave-setup', [
            'applies' => [$this->staff->id => [$this->annual->id => 0]],
            'entitlements' => [$this->staff->id => [$this->annual->id => 14]],
        ]);
        $this->assertDatabaseHas('leave_balances', ['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'opted_out' => true, 'entitlement' => null]);
    }

    public function test_a_negative_total_is_rejected(): void
    {
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 9]);

        $this->asHr()->post('/app/leave-setup', ['entitlements' => [$this->staff->id => [$this->annual->id => -1]]])
            ->assertSessionHasErrors('entitlements.'.$this->staff->id.'.'.$this->annual->id);
    }

    public function test_the_grid_and_profile_show_days_left_out_of_the_persons_own_total(): void
    {
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 9, 'entitlement' => 14]);

        $html = $this->asHr()->get('/app/leave-setup')->assertOk()->getContent();
        // No named input is rendered: an untouched page posts nothing but the token.
        $this->assertStringNotContainsString('name="entitlements[', $html);
        $this->assertStringContainsString('\u0022ent\u0022:14', $html);

        $this->asHr()->get('/app/profile?emp='.$this->staff->id)->assertOk()
            ->assertSeeInOrder(['Annual leave', '9', '/ 14']);
    }

    public function test_the_annual_card_finds_a_type_named_annual_leave(): void
    {
        // The headline card used to match the exact name "Annual", so a company whose
        // type is "Annual Leave" always saw 0 on everyone's profile.
        $this->annual->update(['name' => 'Annual Leave']);
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 7.5]);

        $this->assertEqualsWithDelta(7.5, $this->staff->fresh()->annualLeaveBalance(), 0.001);
    }

    public function test_the_annual_card_prefers_the_type_emergency_draws_from(): void
    {
        $this->annual->update(['name' => 'Cuti Tahunan']);
        LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Emergency', 'entitlement' => 0,
            'deducts_from_leave_type_id' => $this->annual->id,
        ]);
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 11]);

        $this->assertEqualsWithDelta(11.0, $this->staff->fresh()->annualLeaveBalance(), 0.001);
    }

    public function test_the_leave_screen_and_dashboard_count_against_the_persons_own_total(): void
    {
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'balance' => 9, 'entitlement' => 12]);
        $session = ['current_tenant' => $this->tenant->id];

        // Apply form: "9 of 12 left", not the type's default 18.
        $leave = $this->actingAs($this->employee)->withSession($session)->get('/app/leave')->assertOk()->getContent();
        // This year's cell; next year's column may show the type's own 18.
        $this->assertMatchesRegularExpression('/<b>9<\/b>\s*<small x-text="[^"]*of 12 days/', $leave);

        // Dashboard leave card: balance over the person's own total.
        $this->actingAs($this->employee)->withSession($session)->get('/app/dash')->assertOk()
            ->assertSee('<small>/12</small>', false);
    }
}
