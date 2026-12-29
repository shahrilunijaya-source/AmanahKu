<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LeaveLedger;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The leave days as a picture (P1 from Adri, on SPEC-20261228): a tile per calendar day
 * saying what pays for it, each year's balance before and after, the unpaid days. The
 * browser builds it on the apply form, LeaveLedger::dayModel() for a request already sent;
 * both read the existing split, never a second calculation.
 *
 * Mon–Fri work week. Tue 29 Dec 2026 – Tue 5 Jan 2027 with Tahun Baru on Fri 1 Jan:
 * work days 29, 30, 31 Dec and 4, 5 Jan.
 */
class LeaveDayTilesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private LeaveType $annual;

    private LeaveType $emergency;

    private LeaveType $unpaid;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
        $this->annual = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 18, 'min_notice_days' => 0,
        ]);
        $this->emergency = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Emergency', 'entitlement' => 0,
            'is_unplanned' => true, 'deducts_from_leave_type_id' => $this->annual->id,
        ]);
        $this->unpaid = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Unpaid', 'entitlement' => 0, 'is_unpaid' => true,
        ]);
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'date' => '2027-01-01', 'name' => 'Tahun Baru']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $role, string $name, ?int $reportsToId = null): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id,
            'name' => $name, 'status' => 'active', 'workload' => 'green',
            'reports_to_id' => $reportsToId, 'joined_at' => '2024-03-01',
        ]);
    }

    /** @return array{0: Employee, 1: Employee, 2: Employee} manager, director, staff with Annual 2026 = 1 and 2027 = 18 */
    private function people(): array
    {
        $manager = $this->member('manager', 'Manager');
        $director = $this->member('management', 'Director');
        $staff = $this->member('employee', 'Staff', $manager->id);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 1]);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 18, 'carried_forward' => 0]);

        return [$manager, $director, $staff];
    }

    /** @param  array<string, mixed>  $extra */
    private function leave(Employee $staff, LeaveType $type, string $from, string $to, float $days, string $status = 'verified', array $extra = []): LeaveRequest
    {
        return LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $staff->id, 'leave_type_id' => $type->id,
            'date_from' => $from, 'date_to' => $to, 'days' => $days, 'status' => $status,
        ] + $extra);
    }

    private function as(Employee $e): self
    {
        $this->actingAs($e->user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    /** @param  array<string, mixed>  $model */
    private function kinds(array $model): string
    {
        return collect($model['tiles'])->map(fn (array $t) => substr($t['d'], 5).' '.$t['k'].($t['h'] ? ' '.$t['h'] : ''))->implode(', ');
    }

    public function test_adris_example_reads_day_by_day_with_each_years_balance_and_the_unpaid_days(): void
    {
        [$manager, , $staff] = $this->people();
        $leave = $this->leave($staff, $this->emergency, '2026-12-29', '2027-01-05', 5, 'verified', ['verified_by_id' => $manager->id]);

        $model = LeaveLedger::dayModel($leave);

        // Every calendar day, the holiday and the weekend shown and not counted.
        $this->assertSame('12-29 a, 12-30 u, 12-31 u, 01-01 off Tahun Baru, 01-02 off, 01-03 off, 01-04 b, 01-05 b', $this->kinds($model));
        $this->assertSame([['y' => '2026', 'before' => 1.0, 'after' => 0.0], ['y' => '2027', 'before' => 18.0, 'after' => 16.0]], $model['bal']);
        $this->assertSame(2.0, $model['unpaid']);
        $this->assertSame(['en' => 'Annual', 'ms' => 'Tahunan', 'enFull' => 'Annual leave', 'msFull' => 'Cuti tahunan'], $model['name']);
        $this->assertSame('29 Dec: Annual 2026. 30–31 Dec: Unpaid. 4–5 Jan: Annual 2027.', $model['sr']['en']);
        $this->assertSame('29 Dis: Cuti tahunan 2026. 30–31 Dis: Tanpa gaji. 4–5 Jan: Cuti tahunan 2027.', $model['sr']['ms']);
        $this->assertSame('2 days unpaid: no pay for those days.', $model['unpaidText']['en']);
        $this->assertSame('2 hari tanpa gaji: gaji tidak dibayar untuk hari itu.', $model['unpaidText']['ms']);
    }

    public function test_the_approver_sees_the_tiles_above_approve_with_the_words_in_the_page(): void
    {
        [$manager, $director, $staff] = $this->people();
        $this->leave($staff, $this->emergency, '2026-12-29', '2027-01-05', 5, 'verified', ['verified_by_id' => $manager->id]);

        $this->as($director)->get('/app/leave?tab=approvals')->assertOk()
            ->assertSee('class="ujd-tiles"', false)
            ->assertSee('window.UjDays', false)
            ->assertSee('29 Dec: Annual 2026. 30–31 Dec: Unpaid. 4–5 Jan: Annual 2027.', false)
            ->assertSee('29 Dis: Cuti tahunan 2026. 30–31 Dis: Tanpa gaji. 4–5 Jan: Cuti tahunan 2027.', false)
            ->assertSee('2 days unpaid: no pay for those days.', false)
            ->assertSee('Tahun Baru', false)
            // The old sentence box and its after-approval line are gone: each fact once.
            ->assertDontSee('Balance after approval', false);
    }

    public function test_an_approved_split_request_reads_from_what_its_rows_were_charged(): void
    {
        [$manager, $director, $staff] = $this->people();
        $leave = $this->leave($staff, $this->emergency, '2026-12-29', '2027-01-05', 5, 'verified', ['verified_by_id' => $manager->id]);
        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();
        $leave = $leave->fresh(['parts.leaveType', 'leaveType']);
        $this->assertTrue($leave->parts->isNotEmpty(), 'Approval split it into rows.');

        $model = LeaveLedger::dayModel($leave);

        $this->assertSame('12-29 a, 12-30 u, 12-31 u, 01-01 off Tahun Baru, 01-02 off, 01-03 off, 01-04 b, 01-05 b', $this->kinds($model));
        $this->assertSame([], $model['bal'], 'Settled: no before and after.');
        $this->assertSame(2.0, $model['unpaid']);

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('class="ujd-tiles"', false)
            ->assertSee('2 days unpaid: no pay for those days.', false);
    }

    public function test_my_leave_shows_the_tiles_for_a_request_still_waiting(): void
    {
        [, , $staff] = $this->people();
        $this->leave($staff, $this->annual, '2027-01-04', '2027-01-05', 2, 'submitted');

        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('class="ujd-tiles"', false)
            ->assertSee('4–5 Jan: Annual 2027.', false);
    }

    public function test_a_simple_request_has_one_year_and_no_unpaid_line(): void
    {
        [, , $staff] = $this->people();
        $model = LeaveLedger::dayModel($this->leave($staff, $this->annual, '2027-01-04', '2027-01-08', 5, 'submitted'));

        $this->assertSame('01-04 b, 01-05 b, 01-06 b, 01-07 b, 01-08 b', $this->kinds($model));
        $this->assertCount(1, $model['bal']);
        $this->assertSame(0.0, $model['unpaid']);
        $this->assertSame('', $model['unpaidText']['en']);
    }

    public function test_a_half_day_is_one_tile_of_half_a_day(): void
    {
        [, , $staff] = $this->people();
        $model = LeaveLedger::dayModel($this->leave($staff, $this->annual, '2026-12-29', '2026-12-29', 0.5, 'submitted', ['half_day_period' => 'am']));

        $this->assertSame([['d' => '2026-12-29', 'k' => 'a', 'y' => '2026', 'f' => 0.5, 'h' => null]], $model['tiles']);
        $this->assertSame([['y' => '2026', 'before' => 1.0, 'after' => 0.5]], $model['bal']);
    }

    public function test_medical_with_its_own_balance_and_unpaid_leave_read_their_own_way(): void
    {
        [, , $staff] = $this->people();
        $medical = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Medical', 'entitlement' => 14]);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $medical->id, 'year' => 2026, 'balance' => 14]);

        $sick = LeaveLedger::dayModel($this->leave($staff, $medical, '2026-12-14', '2026-12-15', 2, 'submitted'));
        $this->assertSame('12-14 a, 12-15 a', $this->kinds($sick));
        $this->assertSame('Medical', $sick['name']['en']);
        $this->assertSame([['y' => '2026', 'before' => 14.0, 'after' => 12.0]], $sick['bal']);

        $unpaid = LeaveLedger::dayModel($this->leave($staff, $this->unpaid, '2026-12-14', '2026-12-15', 2, 'submitted'));
        $this->assertSame('12-14 u, 12-15 u', $this->kinds($unpaid));
        $this->assertSame([], $unpaid['bal']);
        $this->assertSame(2.0, $unpaid['unpaid']);
    }

    public function test_a_granted_quota_reads_without_a_year_against_its_one_balance(): void
    {
        [, , $staff] = $this->people();
        $replacement = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Replacement', 'entitlement' => 0, 'is_hr_granted_only' => true]);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $replacement->id, 'year' => null, 'balance' => 3]);

        $model = LeaveLedger::dayModel($this->leave($staff, $replacement, '2026-12-14', '2026-12-15', 2, 'submitted'));

        $this->assertSame('12-14 p, 12-15 p', $this->kinds($model));
        $this->assertSame([['y' => '', 'before' => 3.0, 'after' => 1.0]], $model['bal']);
        $this->assertSame('14–15 Dec: Replacement.', $model['sr']['en']);
    }

    public function test_a_long_request_keeps_every_calendar_day_for_the_blocks(): void
    {
        [, , $staff] = $this->people();
        // Mon 4 – Fri 22 Jan: 19 calendar days, 15 work days, two weekends.
        $model = LeaveLedger::dayModel($this->leave($staff, $this->annual, '2027-01-04', '2027-01-22', 15, 'submitted'));

        $this->assertCount(19, $model['tiles'], 'Over 14 days the partial draws stretches from these.');
        $this->assertSame(4, collect($model['tiles'])->where('k', 'off')->count());
        $this->assertSame([['y' => '2027', 'before' => 18.0, 'after' => 3.0]], $model['bal']);
    }

    public function test_the_apply_form_carries_the_holiday_names_and_the_tiles_once(): void
    {
        [, , $staff] = $this->people();
        $html = $this->as($staff)->get('/app/leave')->assertOk()->getContent();

        $this->assertStringContainsString('Tahun Baru', $html);
        $this->assertSame(1, substr_count($html, 'window.UjDays = {'), 'Styles and helpers once per page.');
        // The long amber overflow note is gone: the tiles and the unpaid line say it.
        $this->assertStringNotContainsString('dayList(', $html);
    }
}
