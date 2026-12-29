<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * SPEC-20261229 leave carry view: the days carried in from last year are shown apart from
 * the year's own days, on the staff balance card, the apply form and HR's Leave Setup grid.
 * Display only, and never worded as if carried or new days are spent first.
 */
class LeaveCarryViewTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private LeaveType $annual;

    private LeaveType $emergency;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 09:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->annual = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 15, 'max_carry_forward' => 7,
            'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]],
        ]);
        $this->emergency = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Emergency', 'entitlement' => 0,
            'is_unplanned' => true, 'deducts_from_leave_type_id' => $this->annual->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $role, string $name): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id,
            'name' => $name, 'status' => 'active', 'workload' => 'green', 'joined_at' => '2024-03-01',
        ]);
    }

    /** A staff member with $left Annual days at the end of 2026, rolled into 2027 by the 1 January job. */
    private function rolledOver(float $left, array $row2026 = []): Employee
    {
        $staff = $this->member('employee', 'Staff');
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => $left] + $row2026);

        Carbon::setTestNow('2027-01-01 09:00:00');
        $this->artisan('leave:carry-forward')->assertSuccessful();

        return $staff;
    }

    private function as(Employee $e): self
    {
        $this->actingAs($e->user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    private function row(Employee $e, int $year): LeaveBalance
    {
        return LeaveBalance::where('employee_id', $e->id)->where('leave_type_id', $this->annual->id)->where('year', $year)->firstOrFail();
    }

    public function test_on_1_january_the_carried_days_are_shown_apart_from_the_new_year(): void
    {
        $staff = $this->rolledOver(10);
        $this->assertSame(22.0, (float) $this->row($staff, 2027)->balance, 'Display only: the carry itself is unchanged.');

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('Your balances, 2027', false)
            ->assertSee('<b>22</b>', false)
            ->assertSee('15 days for 2027', false)
            ->assertSee('15 hari untuk 2027', false)
            ->assertSee('+ 7 days carried from 2026', false)
            ->assertSee('+ 7 hari dibawa dari 2026', false)
            ->assertSee('data-k="carry"', false)
            // One pool: said once, and nothing claims an order.
            ->assertSee('join this year\\\'s days in one balance', false)
            ->assertDontSee('used first', false)
            ->assertDontSee('22 of 22', false)
            // The apply form's balance line carries the same split.
            ->assertSee('15 for 2027 + 7 carried from 2026', false)
            ->assertSee('15 untuk 2027 + 7 dibawa dari 2026', false);
    }

    public function test_days_taken_after_the_carry_come_off_the_one_balance(): void
    {
        $staff = $this->rolledOver(10);
        $this->row($staff, 2027)->update(['balance' => 19]);

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('<b>19</b>', false)
            ->assertSee('15 days for 2027', false)
            ->assertSee('+ 7 days carried from 2026', false)
            ->assertSee('3 days taken', false)
            ->assertSee('3 hari dah diambil', false)
            // One bar: taken, then the year's days, then the carried 7 still whole at the right end.
            ->assertSeeInOrder(['data-k="used" style="width:13.636', 'data-k="own" style="width:54.545', 'data-k="carry" style="width:31.818'], false);
    }

    public function test_a_full_balance_fills_the_bar_and_the_carried_part_shrinks_last(): void
    {
        $staff = $this->rolledOver(10);

        // Untouched: 15 own + 7 carried fill the whole bar.
        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSeeInOrder(['data-k="own" style="width:68.181', 'data-k="carry" style="width:31.818'], false)
            ->assertDontSee('data-k="used" style', false);

        // 5 left of 22 with 7 carried: the hatched part shows only the 5, no own days.
        $this->row($staff, 2027)->update(['balance' => 5]);
        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('data-k="carry" style="width:22.727', false)
            ->assertDontSee('data-k="own" style', false)
            ->assertSee('+ 7 days carried from 2026', false);
    }

    public function test_in_december_nothing_is_carried_or_promised(): void
    {
        $staff = $this->member('employee', 'Staff');
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 12]);

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('15 days for 2026', false)
            ->assertSee('3 days taken', false)
            // Next year shows only its own entitlement, with no carry in it yet.
            ->assertSee('2027: 15 of 15', false)
            ->assertSee('15 of 15 · 2027', false)
            ->assertDontSee('carried from', false)
            ->assertDontSee('dibawa dari', false)
            ->assertDontSee('in one balance', false);
    }

    public function test_no_carry_shows_no_carried_line(): void
    {
        $staff = $this->rolledOver(0);

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('15 days for 2027', false)
            ->assertDontSee('carried from', false)
            ->assertDontSee('data-k="carry"', false);
    }

    public function test_half_days_and_a_custom_entitlement_are_kept_exact(): void
    {
        $staff = $this->rolledOver(2.5);
        $this->row($staff, 2027)->update(['entitlement' => 20, 'balance' => 22.5]);

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('<b>22.5</b>', false)
            ->assertSee('20 days for 2027', false)
            ->assertSee('+ 2.5 days carried from 2026', false)
            ->assertSee('20 for 2027 + 2.5 carried from 2026', false);
    }

    public function test_a_balance_below_zero_says_by_how_much(): void
    {
        $staff = $this->rolledOver(7);
        $this->row($staff, 2027)->update(['balance' => -1.5]);

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('<b>-1.5</b>', false)
            ->assertSee('1.5 over the balance', false)
            ->assertSee('Terlebih 1.5 hari', false)
            ->assertSee('23.5 days taken', false);
    }

    public function test_an_opted_out_type_is_not_shown(): void
    {
        $staff = $this->rolledOver(10);
        $this->row($staff, 2027)->update(['opted_out' => true]);

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertDontSee('days for 2027', false)
            ->assertDontSee('carried from 2026', false);
    }

    public function test_pending_emergency_leave_shows_on_the_annual_line(): void
    {
        $staff = $this->rolledOver(10);
        LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $staff->id, 'leave_type_id' => $this->emergency->id,
            'date_from' => '2027-01-05', 'date_to' => '2027-01-06', 'days' => 2, 'status' => 'submitted',
        ]);

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('2 pending', false)
            ->assertSee('2 menunggu', false);
    }

    public function test_hr_leave_setup_counts_the_carry_in_the_total_and_names_it(): void
    {
        $staff = $this->rolledOver(10);
        $hr = $this->member('hr', 'HR');
        $this->row($staff, 2027)->update(['balance' => 19]);

        $html = $this->as($hr)->get('/app/leave-setup')->assertOk()
            ->assertSee('+7', false)
            ->assertSee(' carried from 2026', false)
            ->getContent();

        // "19 / 15 +7": the year's own total with the carry beside it, matching the heading;
        // the bar and "Used so far" count 15 + 7 (tot), which the cell used to leave out.
        $this->assertStringContainsString("fmt(own('{$staff->id}_{$this->annual->id}'))\">15</span>", $html);
        $this->assertStringContainsString('tot(k) { return this.own(k) + (this.cells[k].cf || 0); }', $html);
        // @js() hex-encodes the quotes of the cells the panel reads.
        $this->assertStringContainsString('\\u0022cf\\u0022:7', $html);
    }

    public function test_the_model_splits_the_total_into_its_two_parts(): void
    {
        $staff = $this->rolledOver(10);
        $row = $this->row($staff, 2027);

        $this->assertSame(7.0, $row->carriedDays());
        $this->assertSame(15.0, $row->yearEntitlement());
        $this->assertSame(22.0, $row->effectiveEntitlement());
        $this->assertSame(0.0, $this->row($staff, 2026)->carriedDays(), 'Nothing carried into 2026.');
    }
}
