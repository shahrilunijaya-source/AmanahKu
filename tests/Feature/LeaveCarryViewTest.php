<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LeaveLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
            ->assertSee('Baki 2027', false)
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
            ->assertSee("(en() ? ' · carried ' : ' · dibawa ') + fmt(cells[k].cf)", false)
            ->getContent();

        // "19 days left · entitled 15 · carried 7": the year's own total with the carry beside it;
        // the bar and "used" count 15 + 7 (tot).
        $this->assertStringContainsString('\u0022'.$staff->id.'_'.$this->annual->id.'\u0022:{\u0022on\u0022:true,\u0022bal\u0022:19,\u0022ent\u0022:null,\u0022def\u0022:15', $html);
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

    // ── Unpaid leave used (MR !170, Adri): a bare count under the balances ──

    private function unpaidType(?Tenant $tenant = null): LeaveType
    {
        return LeaveType::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id, 'name' => 'Unpaid', 'entitlement' => 0, 'is_unpaid' => true,
        ]);
    }

    /** A staff member with an Annual balance for $year, so the balance card shows. */
    private function staffWithBalance(int $year = 2026): Employee
    {
        $staff = $this->member('employee', 'Staff');
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => $year, 'balance' => 10]);

        return $staff;
    }

    private function leave(Employee $e, LeaveType $type, string $from, string $to, float $days, string $status = 'approved', array $extra = []): LeaveRequest
    {
        return LeaveRequest::create([
            'tenant_id' => $e->tenant_id, 'employee_id' => $e->id, 'leave_type_id' => $type->id,
            'date_from' => $from, 'date_to' => $to, 'days' => $days, 'status' => $status,
        ] + $extra);
    }

    private function unpaidRow(string $html): string
    {
        $this->assertSame(1, preg_match('/<div class="uj-lv-led" data-k="unpaid".*?<\/div>/s', $html, $m), 'The Unpaid row is on the card.');

        return $m[0];
    }

    public function test_unpaid_used_shows_zero_when_none_was_taken(): void
    {
        $this->unpaidType();
        $staff = $this->staffWithBalance();

        $row = $this->unpaidRow($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());

        $this->assertStringContainsString('Cuti tanpa gaji 2026', $row);
        $this->assertStringContainsString('Unpaid leave 2026', $row);
        $this->assertStringContainsString('<b>0</b>', $row);
        $this->assertStringContainsString('hari dah digunakan', $row);
        $this->assertStringContainsString('days used', $row);
        // A count, not a balance: no "of N", no bar, no "days left".
        $this->assertStringNotContainsString('uj-lv-led-bar', $row);
        $this->assertStringNotContainsString('days left', $row);
        $this->assertStringNotContainsString(' of ', $row);
    }

    public function test_unpaid_used_counts_the_part_split_off_at_approval_and_half_days(): void
    {
        $unpaid = $this->unpaidType();
        $staff = $this->staffWithBalance();
        // Annual ran short at approval: 2 days stayed Annual, 3 were split off as Unpaid.
        $parent = $this->leave($staff, $this->annual, '2026-12-07', '2026-12-08', 2);
        $this->leave($staff, $unpaid, '2026-12-09', '2026-12-11', 3, 'approved', ['part_of_id' => $parent->id]);
        $this->leave($staff, $unpaid, '2026-12-14', '2026-12-14', 0.5, 'approved', ['half_day_period' => 'am']);

        $row = $this->unpaidRow($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());

        $this->assertStringContainsString('<b>3.5</b>', $row);
    }

    public function test_unpaid_used_across_the_year_end_counts_each_day_in_its_own_year(): void
    {
        $unpaid = $this->unpaidType();
        $staff = $this->staffWithBalance(2027);
        // Wed 30 Dec 2026 to Tue 5 Jan 2027: two work days in 2026, three in 2027.
        $request = $this->leave($staff, $unpaid, '2026-12-30', '2027-01-05', 5);
        $byYear = LeaveLedger::daysByYear($request);
        $this->assertSame(5.0, array_sum($byYear));

        $this->assertSame([$staff->id => $byYear[2026]], LeaveLedger::unpaidDaysUsed([$staff->id], 2026));
        $this->assertSame([$staff->id => $byYear[2027]], LeaveLedger::unpaidDaysUsed([$staff->id], 2027));
        $this->assertSame(2.0, $byYear[2026]);

        Carbon::setTestNow('2027-01-06 09:00:00');
        $row = $this->unpaidRow($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());
        $this->assertStringContainsString('Cuti tanpa gaji 2027', $row);
        $this->assertStringContainsString('<b>3</b>', $row);
    }

    public function test_pending_rejected_and_cancelled_unpaid_leave_is_not_counted(): void
    {
        $unpaid = $this->unpaidType();
        $staff = $this->staffWithBalance();
        foreach (['submitted', 'verified', 'rejected', 'cancelled'] as $i => $status) {
            $day = sprintf('2026-12-%02d', 1 + $i);
            $this->leave($staff, $unpaid, $day, $day, 1, $status);
        }
        $this->leave($staff, $unpaid, '2026-12-10', '2026-12-10', 1);
        // Approved Annual is not Unpaid.
        $this->leave($staff, $this->annual, '2026-12-11', '2026-12-11', 1);

        $row = $this->unpaidRow($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());

        $this->assertStringContainsString('<b>1</b>', $row);
    }

    /**
     * The Unpaid days used per person, as the balances screen receives them.
     *
     * @return array<int, float>
     */
    private function unpaidUsedOnSetup(string $html): array
    {
        $this->assertSame(1, preg_match("/unpaid: JSON\\.parse\\('([^']*)'\\)/", $html, $m));

        return array_map('floatval', json_decode(str_replace('\\u0022', '"', $m[1]), true) ?? []);
    }

    public function test_another_companys_unpaid_leave_is_not_counted(): void
    {
        $unpaid = $this->unpaidType();
        $staff = $this->staffWithBalance();
        $hr = $this->member('hr', 'HR');

        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $outsider = Employee::create([
            'tenant_id' => $other->id, 'name' => 'Outsider', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2024-03-01',
        ]);
        $this->leave($outsider, $this->unpaidType($other), '2026-12-01', '2026-12-04', 4);
        $this->leave($staff, $unpaid, '2026-12-07', '2026-12-07', 1);

        $row = $this->unpaidRow($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());
        $this->assertStringContainsString('<b>1</b>', $row);

        $html = $this->as($hr)->get('/app/leave-setup')->assertOk()->assertDontSee('Outsider')->getContent();
        $used = $this->unpaidUsedOnSetup($html);
        $this->assertEquals(1, $used[$staff->id] ?? null);
        $this->assertNotContains(4, array_values($used));
    }

    public function test_hr_leave_setup_shows_unpaid_used_read_only_with_one_query(): void
    {
        $unpaid = $this->unpaidType();
        $a = $this->staffWithBalance();
        $b = $this->staffWithBalance();
        $hr = $this->member('hr', 'HR');
        $this->leave($a, $unpaid, '2026-12-07', '2026-12-08', 2);
        $this->leave($b, $unpaid, '2026-12-09', '2026-12-09', 0.5, 'approved', ['half_day_period' => 'pm']);

        $html = $this->as($hr)->get('/app/leave-setup')->assertOk()
            ->assertSee('Tiada kuota: hari diambil tanpa gaji pada 2026', false)
            ->getContent();

        $used = $this->unpaidUsedOnSetup($html);
        $this->assertEquals(2, $used[$a->id]);
        $this->assertEquals(0.5, $used[$b->id]);
        $this->assertArrayNotHasKey($hr->id, array_filter($used));
        // Read-only: no input posts a value for the Unpaid type.
        $this->assertStringNotContainsString("[{$unpaid->id}]\"", $html);

        // One query for everyone, however many people.
        DB::enableQueryLog();
        LeaveLedger::unpaidDaysUsed([$a->id, $b->id, $hr->id], 2026);
        $unpaidQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'leave_requests'));
        $this->assertCount(1, $unpaidQueries);
    }

    public function test_hr_save_writes_nothing_for_unpaid(): void
    {
        $unpaid = $this->unpaidType();
        $staff = $this->staffWithBalance();
        $hr = $this->member('hr', 'HR');
        $this->leave($staff, $unpaid, '2026-12-07', '2026-12-08', 2);
        $before = LeaveRequest::orderBy('id')->get()->toArray();

        $this->as($hr)->post('/app/leave-setup', [
            'balances' => [$staff->id => [$this->annual->id => 10, $unpaid->id => 9]],
        ])->assertRedirect();

        $this->assertDatabaseMissing('leave_balances', ['leave_type_id' => $unpaid->id]);
        $this->assertSame($before, LeaveRequest::orderBy('id')->get()->toArray());
        $row = $this->unpaidRow($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());
        $this->assertStringContainsString('<b>2</b>', $row);
    }

    // ── Pending days split by year (checker, MR !170) ──

    private function annualLine(string $html): string
    {
        preg_match_all('/<div class="uj-lv-led" style=.*?<\/div>/s', $html, $m);
        $lines = array_values(array_filter($m[0], fn ($l) => str_contains($l, 'Annual')));
        $this->assertCount(1, $lines, 'One Annual line on the card.');

        return $lines[0];
    }

    public function test_a_january_request_seen_in_december_is_not_pending_on_this_years_line(): void
    {
        $staff = $this->staffWithBalance(2026);
        $this->leave($staff, $this->annual, '2027-01-05', '2027-01-06', 2, 'submitted');
        $this->leave($staff, $this->emergency, '2027-01-11', '2027-01-11', 1, 'verified');
        $this->leave($staff, $this->annual, '2026-12-30', '2026-12-30', 1, 'submitted');

        $line = $this->annualLine($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());

        $this->assertStringContainsString('1 pending', $line);
        $this->assertStringNotContainsString('4 pending', $line);
        $this->assertStringNotContainsString('3 pending', $line);
    }

    public function test_an_old_2026_pending_request_is_not_pending_on_the_2027_line(): void
    {
        $staff = $this->rolledOver(10);
        $this->leave($staff, $this->annual, '2026-07-01', '2026-07-03', 3, 'submitted');
        $this->leave($staff, $this->annual, '2027-01-18', '2027-01-19', 2, 'submitted');
        // Emergency spends Annual, so it shows on the Annual 2027 line.
        $this->leave($staff, $this->emergency, '2027-01-25', '2027-01-25', 1, 'submitted');

        $line = $this->annualLine($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());

        $this->assertStringContainsString('3 pending', $line);
        $this->assertStringContainsString('<b>22</b>', $line);
        // Days left on the bar: 22 - 3 pending, not 22 - 6.
        $this->assertSame(3.0, LeaveLedger::pendingDays($staff, $this->annual, 2027));
    }

    public function test_a_pending_request_across_31_december_counts_each_day_in_its_own_year(): void
    {
        $staff = $this->staffWithBalance(2026);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 15]);
        $request = $this->leave($staff, $this->annual, '2026-12-30', '2027-01-05', 5, 'submitted');
        $byYear = LeaveLedger::daysByYear($request);
        $this->assertSame(2.0, $byYear[2026]);

        $line = $this->annualLine($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());
        $this->assertStringContainsString('2 pending', $line);

        Carbon::setTestNow('2027-01-06 09:00:00');
        $line = $this->annualLine($this->as($staff)->get('/app/leave?tab=mine')->assertOk()->getContent());
        $this->assertStringContainsString(rtrim(rtrim(number_format($byYear[2027], 1), '0'), '.').' pending', $line);
        $this->assertStringNotContainsString('5 pending', $line);
    }
}
