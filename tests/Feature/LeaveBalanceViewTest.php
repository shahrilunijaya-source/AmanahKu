<?php

namespace Tests\Feature;

use App\Models\Department;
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
 * Leave Setup → Balances, "By staff" and "By leave type": two views over the same cells
 * and the same form post. Opening or saving an untouched page changes no figure, and the
 * save still means exactly what the old grid's post meant.
 */
class LeaveBalanceViewTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private LeaveType $annual;

    private LeaveType $medical;

    /** @var list<Employee> */
    private array $staff = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-04 09:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);

        $this->annual = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual Leave', 'entitlement' => 15,
            'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]]]);
        $this->medical = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Medical', 'entitlement' => 14]);
        LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Study', 'entitlement' => 5]);

        $ops = Department::create(['tenant_id' => $this->tenant->id, 'name' => 'Operations']);
        $sales = Department::create(['tenant_id' => $this->tenant->id, 'name' => 'Sales']);
        foreach (['Aina', 'Badrul', 'Chong'] as $i => $name) {
            $e = Employee::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'status' => 'active', 'workload' => 'green',
                'joined_at' => '2020-01-01', 'department_id' => $i < 2 ? $ops->id : $sales->id]);
            LeaveBalance::create(['employee_id' => $e->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 10 + $i, 'carried_forward' => 2]);
            LeaveBalance::create(['employee_id' => $e->id, 'leave_type_id' => $this->medical->id, 'year' => 2027, 'balance' => 14]);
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
        return LeaveBalance::orderBy('id')->get(['employee_id', 'leave_type_id', 'year', 'balance', 'entitlement', 'carried_forward', 'opted_out'])->toArray();
    }

    public function test_an_untouched_page_posts_nothing_and_changes_no_figure(): void
    {
        $this->asHr()->get('/app/leave-setup?tab=balances')->assertOk();
        $before = $this->snapshot();

        $html = $this->asHr()->get('/app/leave-setup?tab=balances')->assertOk()->getContent();
        // No named input: the page as loaded posts only the token.
        foreach (['balances[', 'applies[', 'entitlements['] as $field) {
            $this->assertStringNotContainsString('name="'.$field, $html);
        }
        $this->asHr()->post(route('leave.setup.save'), [])->assertRedirect()->assertSessionHas('ok', 'Leave balances saved (0 updated).');

        $this->assertSame($before, $this->snapshot());
    }

    public function test_both_views_read_and_post_one_set_of_cells(): void
    {
        $html = $this->asHr()->get('/app/leave-setup?tab=balances')->assertOk()->getContent();

        // One store: a change made in either view is still there in the other and on save.
        $this->assertSame(1, substr_count($html, 'cells: JSON.parse('));
        $this->assertStringContainsString("x-show=\"view === 'staff'\"", $html);
        $this->assertStringContainsString("x-show=\"view === 'type'\"", $html);
        // Posted as one JSON field (never cut short by max_input_vars), one entry per changed field.
        $this->assertStringContainsString("if (this.changed(k, 'bal')) put('balances', e, t, c.bal ?? '');", $html);
        $this->assertStringContainsString("if (this.changed(k, 'ent')) put('entitlements', e, t, c.ent ?? '');", $html);
        $this->assertStringContainsString('<input type="hidden" name="changes" value="" />', $html);
    }

    public function test_the_bulk_action_is_worded_and_only_reaches_the_staff_shown(): void
    {
        $html = $this->asHr()->get('/app/leave-setup?tab=balances')->assertOk()->getContent();

        $this->assertStringContainsString('Tetapkan baki semua staf yang dipaparkan kepada', $html);
        $this->assertStringContainsString('Nothing is stored until you press Save.', $html);
        // The rows it fills are the rows on screen (search, department and filter applied).
        $this->assertStringContainsString('const keys = this.typeRows.map(r => r.k).filter(k => this.cells[k].on);', $html);
        $this->assertStringContainsString('const rows = this.list.map(', $html);

        // What that post looks like for two of three staff: the third is untouched.
        [$a, $b, $c] = $this->staff;
        $this->asHr()->post(route('leave.setup.save'), ['balances' => [$a->id => [$this->annual->id => 14], $b->id => [$this->annual->id => 14]]])
            ->assertRedirect();
        $this->assertEquals(14, LeaveBalance::where('employee_id', $a->id)->where('leave_type_id', $this->annual->id)->value('balance'));
        $this->assertEquals(14, LeaveBalance::where('employee_id', $b->id)->where('leave_type_id', $this->annual->id)->value('balance'));
        $this->assertEquals(12, LeaveBalance::where('employee_id', $c->id)->where('leave_type_id', $this->annual->id)->value('balance'));
    }

    public function test_the_type_default_reads_as_a_sentence_and_names_are_plain(): void
    {
        $html = $this->asHr()->get('/app/leave-setup?tab=balances')->assertOk()->getContent();

        $this->assertStringContainsString('Kelayakan biasa: 15 hari; 18 hari selepas 5 tahun', $html);
        $this->assertStringContainsString('Usual entitlement: 15 days; 18 days after 5 years', $html);
        $this->assertStringContainsString('Cuti belajar', $html);
        $this->assertSame('Cuti belajar', LeaveType::malayName('Study Leave'));
        // Departments for the filter, and Annual + Medical beside every name.
        $this->assertStringContainsString('<option value="Operations">Operations</option>', $html);
        $this->assertStringContainsString('glance: JSON.parse(', $html);
        $this->assertStringContainsString('\u0022id\u0022:'.$this->annual->id.',\u0022n\u0022:\u0022Annual Leave\u0022', $html);
    }

    public function test_before_the_rules_year_the_sentence_says_the_flat_figure_applies(): void
    {
        Carbon::setTestNow('2026-12-29 09:00:00');

        $this->asHr()->get('/app/leave-setup?tab=balances')->assertOk()
            ->assertSee('Kelayakan biasa: 15 hari. Dari 2027: 15 hari; 18 hari selepas 5 tahun');
    }

    public function test_staff_cannot_open_or_save_the_balances(): void
    {
        $worker = User::create(['name' => 'Worker', 'email' => 'w@example.com', 'password' => Hash::make('password')]);
        $worker->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $this->actingAs($worker)->withSession(['current_tenant' => $this->tenant->id])->get('/app/leave-setup?tab=balances')->assertForbidden();
        $this->actingAs($worker)->withSession(['current_tenant' => $this->tenant->id])
            ->post(route('leave.setup.save'), ['balances' => [$this->staff[0]->id => [$this->annual->id => 99]]])->assertForbidden();
        $this->assertEquals(10, LeaveBalance::where('employee_id', $this->staff[0]->id)->where('leave_type_id', $this->annual->id)->value('balance'));
    }
}
