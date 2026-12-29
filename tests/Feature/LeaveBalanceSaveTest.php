<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Leave Setup → Balances posts every change as one JSON field (`changes`), so a large
 * save is never cut short by PHP's max_input_vars: it saves completely, or it is refused
 * with a message and nothing is written. The old field shape is still accepted.
 */
class LeaveBalanceSaveTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    /** @var list<LeaveType> */
    private array $types = [];

    /** @var list<Employee> */
    private array $staff = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-04 09:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);

        foreach (range(1, 11) as $i) {
            $this->types[] = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Type '.$i, 'entitlement' => 10]);
        }
        foreach (range(1, 100) as $i) {
            $e = Employee::create(['tenant_id' => $this->tenant->id, 'name' => sprintf('Staff %03d', $i), 'status' => 'active',
                'workload' => 'green', 'joined_at' => '2020-01-01']);
            foreach ($this->types as $t) {
                LeaveBalance::create(['employee_id' => $e->id, 'leave_type_id' => $t->id, 'year' => 2027, 'balance' => 10, 'carried_forward' => 1]);
            }
            $this->staff[] = $e;
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function asHr(): self
    {
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    /** @return array<int, array<string, mixed>> */
    private function snapshot(): array
    {
        return LeaveBalance::orderBy('id')->get(['id', 'balance', 'entitlement', 'carried_forward', 'opted_out', 'last_accrued_on'])->toArray();
    }

    public function test_1100_changes_in_one_save_are_all_stored(): void
    {
        $balances = [];
        foreach ($this->staff as $e) {
            foreach ($this->types as $t) {
                $balances[$e->id][$t->id] = 7.5;
            }
        }
        $this->assertSame(1100, array_sum(array_map('count', $balances)));

        $this->asHr()->post(route('leave.setup.save'), ['changes' => json_encode(['balances' => $balances])])
            ->assertSessionHasNoErrors()->assertSessionHas('ok', 'Leave balances saved (1100 updated).');

        $this->assertSame(1100, LeaveBalance::where('balance', 7.5)->count());
        $this->assertSame(1100, LeaveBalance::where('carried_forward', 1)->count(), 'carry is never touched');
    }

    public function test_one_json_field_means_the_same_as_the_old_fields(): void
    {
        [$a, $b] = $this->staff;
        [$t1, $t2] = $this->types;

        $this->asHr()->post(route('leave.setup.save'), ['changes' => json_encode([
            'applies' => [$a->id => [$t1->id => 0]],
            'balances' => [$b->id => [$t1->id => 4]],
            'entitlements' => [$b->id => [$t2->id => 12]],
        ])])->assertSessionHasNoErrors();

        $this->assertTrue((bool) LeaveBalance::where('employee_id', $a->id)->where('leave_type_id', $t1->id)->value('opted_out'));
        $this->assertEquals(4, LeaveBalance::where('employee_id', $b->id)->where('leave_type_id', $t1->id)->value('balance'));
        $this->assertEquals(12, LeaveBalance::where('employee_id', $b->id)->where('leave_type_id', $t2->id)->value('entitlement'));
        // Untouched cells stay exactly as they were.
        $this->assertSame(1100 - 2, LeaveBalance::where('balance', 10)->where('opted_out', false)->count());
    }

    public function test_the_old_field_shape_is_still_accepted(): void
    {
        $a = $this->staff[0];
        $this->asHr()->post(route('leave.setup.save'), ['balances' => [$a->id => [$this->types[0]->id => 3]]])
            ->assertSessionHasNoErrors()->assertSessionHas('ok', 'Leave balances saved (1 updated).');
        $this->assertEquals(3, LeaveBalance::where('employee_id', $a->id)->where('leave_type_id', $this->types[0]->id)->value('balance'));
    }

    public function test_unreadable_changes_are_refused_and_nothing_is_written(): void
    {
        $before = $this->snapshot();

        foreach (['{"balances": {"1": ', 'not json', '"a string"', '[1, 2]'] as $bad) {
            $this->asHr()->post(route('leave.setup.save'), [
                'changes' => $bad,
                // Old-shape fields next to a broken `changes` must not be saved either.
                'balances' => [$this->staff[0]->id => [$this->types[0]->id => 1]],
            ])->assertSessionHasErrors('changes');
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_changes_that_are_not_a_json_string_are_a_validation_error_not_a_500(): void
    {
        $before = $this->snapshot();
        [$a, $t] = [$this->staff[0]->id, $this->types[0]->id];

        // changes[]=… and changes[balances]=… arrive as arrays; a JSON body can carry a number.
        foreach ([['x'], ['balances' => [$a => [$t => 1]]], 5] as $bad) {
            $this->asHr()->post(route('leave.setup.save'), ['changes' => $bad])->assertSessionHasErrors('changes');
            $this->asHr()->postJson(route('leave.setup.save'), ['changes' => $bad])->assertUnprocessable()->assertJsonValidationErrors('changes');
        }
        // Readable JSON with values of the wrong kind inside is refused by the field rules.
        foreach ([['applies' => 'x'], ['balances' => [$a => 'x']], ['balances' => [$a => [$t => ['x']]]], ['applies' => [$a => [$t => ['x']]]]] as $bad) {
            $this->asHr()->postJson(route('leave.setup.save'), ['changes' => json_encode($bad)])->assertUnprocessable();
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_one_bad_value_refuses_the_whole_save(): void
    {
        $before = $this->snapshot();
        $balances = [];
        foreach ($this->staff as $e) {
            $balances[$e->id][$this->types[0]->id] = 5;
        }
        $balances[$this->staff[50]->id][$this->types[0]->id] = -1;

        $this->asHr()->post(route('leave.setup.save'), ['changes' => json_encode(['balances' => $balances])])
            ->assertSessionHasErrors('balances.'.$this->staff[50]->id.'.'.$this->types[0]->id);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_ids_outside_the_workspace_are_ignored_in_the_json_too(): void
    {
        $rival = Tenant::create(['slug' => 'rival', 'name' => 'Rival', 'initials' => 'RV']);
        $theirs = Employee::create(['tenant_id' => $rival->id, 'name' => 'Outsider', 'status' => 'active', 'workload' => 'green']);
        $theirType = LeaveType::create(['tenant_id' => $rival->id, 'name' => 'Theirs', 'entitlement' => 5]);
        $row = LeaveBalance::create(['employee_id' => $theirs->id, 'leave_type_id' => $theirType->id, 'year' => 2027, 'balance' => 5]);

        $this->asHr()->post(route('leave.setup.save'), ['changes' => json_encode(['balances' => [
            $theirs->id => [$theirType->id => 99],
            $this->staff[0]->id => [$theirType->id => 99],
        ]])])->assertSessionHasNoErrors()->assertSessionHas('ok', 'Leave balances saved (0 updated).');

        $this->assertEquals(5, $row->refresh()->balance);
    }

    public function test_staff_cannot_save_through_the_json_field(): void
    {
        $user = User::create(['name' => 'W', 'email' => 'w@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id])
            ->post(route('leave.setup.save'), ['changes' => json_encode(['balances' => [$this->staff[0]->id => [$this->types[0]->id => 99]]])])
            ->assertForbidden();
    }
}
