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
 * Leave form step 1: the days left per year in their own column, the figure big with
 * "of N days" under it, and a short text where a type has no quota of its own.
 */
class LeaveFormYearColumnsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private LeaveType $annual;

    private Employee $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 09:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->annual = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual Leave', 'entitlement' => 8]);
        LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Emergency', 'entitlement' => 0,
            'is_unplanned' => true, 'deducts_from_leave_type_id' => $this->annual->id,
        ]);
        LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Unpaid', 'entitlement' => 0, 'is_unpaid' => true]);

        $user = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        $this->staff = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id,
            'name' => 'Staff', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2024-03-01',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function form(float $annualLeft): string
    {
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => $annualLeft]);

        return $this->actingAs($this->staff->user)->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/leave?tab=apply')->assertOk()->getContent();
    }

    /** The Annual cell of the given year. */
    private function cell(string $html, int $year): string
    {
        $this->assertMatchesRegularExpression('/<span class="uj-lv-yr-cell"[^>]*>\s*<i[^>]*>'.$year.' balance<\/i>(.*?)<\/span>\s*(<span class="uj-lv-yr-cell"|<\/span>)/s', $html);
        preg_match('/<span class="uj-lv-yr-cell"[^>]*>\s*<i[^>]*>'.$year.' balance<\/i>(.*?)<\/span>\s*(<span class="uj-lv-yr-cell"|<\/span>)/s', $html, $m);

        return $m[0];
    }

    public function test_december_shows_this_year_and_next_in_two_headed_columns(): void
    {
        $html = $this->form(5);

        $this->assertStringContainsString('--cols:2;', $html);
        $this->assertStringContainsString("'Baki 2026'", $html);
        $this->assertStringContainsString("'Baki 2027'", $html);
        $this->assertStringContainsString('<b>5</b>', $this->cell($html, 2026));
        $this->assertStringContainsString("'of 8 days' : 'daripada 8 hari'", $this->cell($html, 2026));
        $next = $this->cell($html, 2027);
        $this->assertStringContainsString('data-next', $next);
        $this->assertStringContainsString('<b>8</b>', $next);
    }

    public function test_outside_december_one_column(): void
    {
        Carbon::setTestNow('2026-06-10 09:00:00');
        $html = $this->form(5);

        $this->assertStringContainsString('--cols:1;', $html);
        $this->assertStringNotContainsString('2027 balance', $html);
        $this->assertStringContainsString('<b>5</b>', $this->cell($html, 2026));
    }

    public function test_zero_and_below_are_amber_and_say_none_left(): void
    {
        $cell = $this->cell($this->form(0), 2026);
        $this->assertStringContainsString('data-zero', $cell);
        $this->assertStringContainsString("'None left' : 'Tiada baki'", $cell);

        LeaveBalance::query()->delete();
        $cell = $this->cell($this->form(-1.5), 2026);
        $this->assertStringContainsString('<b>-1.5</b>', $cell);
        $this->assertStringContainsString('None left', $cell);
    }

    public function test_half_days_are_kept_exact(): void
    {
        $cell = $this->cell($this->form(2.5), 2026);

        $this->assertStringContainsString('<b>2.5</b>', $cell);
        $this->assertStringContainsString('data-low', $cell);
        $this->assertStringNotContainsString('None left', $cell);
    }

    public function test_types_without_a_quota_say_so_in_words(): void
    {
        $replacement = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Replacement', 'entitlement' => 0, 'is_hr_granted_only' => true]);
        LeaveBalance::create(['employee_id' => $this->staff->id, 'leave_type_id' => $replacement->id, 'year' => null, 'balance' => 1.5]);
        $html = $this->form(5);

        $this->assertStringContainsString("'Uses Annual Leave' : 'Ikut cuti tahunan'", $html);
        $this->assertStringContainsString("'No quota' : 'Tiada kuota'", $html);
        $this->assertStringContainsString("'1.5 days granted' : '1.5 hari diberi'", $html);
    }
}
