<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LeaveLedger;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Corrections found after the first build of the per-year ledger: a cancel hands back
 * exactly what was taken, a late change to a closed year reworks the carry, a year that is
 * over is never opened from the rules, a person's own leave cannot be charged twice, and
 * the new year opens without the 1 January job.
 *
 * Default work week (Mon–Fri), no public holidays.
 */
class LeaveLedgerCorrectionsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private LeaveType $annual;

    private LeaveType $emergency;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->annual = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 15, 'max_carry_forward' => 7,
            'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]],
        ]);
        $this->emergency = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Emergency', 'entitlement' => 0,
            'is_unplanned' => true, 'deducts_from_leave_type_id' => $this->annual->id,
        ]);
        LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Unpaid', 'entitlement' => 0, 'is_unpaid' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    private function member(string $role, string $name, ?int $reportsToId = null): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => $name, 'status' => 'active',
            'workload' => 'green', 'reports_to_id' => $reportsToId, 'joined_at' => '2024-03-01',
        ]);
    }

    /** @return array{0: Employee, 1: Employee, 2: Employee} manager, director, staff with a 2026 Annual row */
    private function people(float $annual2026 = 15): array
    {
        $manager = $this->member('manager', 'Manager');
        $director = $this->member('management', 'Director');
        $staff = $this->member('employee', 'Staff', $manager->id);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => $annual2026]);

        return [$manager, $director, $staff];
    }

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

    private function balance(Employee $e, int $year): ?float
    {
        $value = LeaveBalance::where('employee_id', $e->id)->where('leave_type_id', $this->annual->id)->where('year', $year)->value('balance');

        return $value === null ? null : (float) $value;
    }

    private function apply(Employee $staff, LeaveType $type, string $from, string $to, ?string $half = null): TestResponse
    {
        return $this->as($staff)->from('/app/leave')->post('/app/leave', array_filter([
            'leave_type_id' => $type->id, 'date_from' => $from, 'date_to' => $to, 'half_day_period' => $half, 'reason' => 'Family matter',
        ]));
    }

    // --- (a) A cancel hands back what was really taken --------------------------------

    public function test_january_leave_the_old_code_took_from_2026_goes_back_to_2026(): void
    {
        [, , $staff] = $this->people(12);
        // Approved before this release: no charge recorded, the 3 days came off the one row.
        $leave = $this->leave($staff, $this->annual, '2027-01-04', '2027-01-06', 3, 'approved', ['approved_at' => '2026-12-01 10:00:00']);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 15]);

        $this->as($staff)->post("/app/leave/{$leave->id}/cancel")->assertRedirect();

        $this->assertSame(15.0, $this->balance($staff, 2026), 'The 3 days go back where the old code took them from.');
        $this->assertSame(15.0, $this->balance($staff, 2027), '2027 never paid for them, so it gains nothing.');
    }

    public function test_an_approval_records_its_charge_and_a_cancel_returns_exactly_that_for_every_part(): void
    {
        [$manager, $director, $staff] = $this->people(1);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 1, 'carried_forward' => 0]);
        // Tue 29 Dec – Tue 5 Jan, 6 days: 1 Annual 2026, 2 unpaid, 1 Annual 2027, 2 unpaid.
        $leave = $this->leave($staff, $this->emergency, '2026-12-29', '2027-01-05', 6, 'verified', ['verified_by_id' => $manager->id]);

        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();

        $leave->refresh();
        $this->assertSame([[$this->annual->id, 2026, 1]], $leave->charged);
        $parts = $leave->parts()->get();
        $this->assertCount(3, $parts, 'Every later stretch is linked to the request it came from.');
        $this->assertSame([[], [[$this->annual->id, 2027, 1]], []], $parts->pluck('charged')->all());

        $this->as($staff)->post("/app/leave/{$leave->id}/cancel")->assertRedirect();

        $this->assertSame(['cancelled'], LeaveRequest::pluck('status')->unique()->values()->all(), 'One request: its parts go with it.');
        $this->assertSame(1.0, $this->balance($staff, 2026));
        $this->assertSame(1.0, $this->balance($staff, 2027));
    }

    public function test_cancelling_a_part_cancels_the_whole_request(): void
    {
        [$manager, $director, $staff] = $this->people(1);
        $leave = $this->leave($staff, $this->emergency, '2026-12-30', '2026-12-31', 2, 'verified', ['verified_by_id' => $manager->id]);
        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();
        $part = $leave->parts()->firstOrFail();

        $this->as($staff)->post("/app/leave/{$part->id}/cancel")->assertRedirect();

        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->assertSame('cancelled', $part->fresh()->status);
        $this->assertSame(1.0, $this->balance($staff, 2026));
    }

    // --- (b) A late change to 2026 reworks the carry -----------------------------------

    public function test_2026_leave_approved_after_the_carry_reworks_it_from_the_real_balance(): void
    {
        [$manager, $director, $staff] = $this->people(10);
        $pending = $this->leave($staff, $this->annual, '2026-12-28', '2026-12-31', 4, 'verified', ['verified_by_id' => $manager->id]);

        Carbon::setTestNow('2027-01-04 09:00:00');
        LeaveLedger::openYear($staff, 2027);
        $this->assertSame(22.0, $this->balance($staff, 2027), '15 for 2027 plus 7 carried from the 10 left.');

        $this->as($director)->post("/app/leave/{$pending->id}/approve")->assertRedirect();

        $this->assertSame(6.0, $this->balance($staff, 2026));
        $row = LeaveBalance::where('employee_id', $staff->id)->where('year', 2027)->first();
        $this->assertSame(6.0, (float) $row->carried_forward, 'Carry worked out again: 6 left, cap 7.');
        $this->assertSame(21.0, (float) $row->balance);
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'Carry-forward reworked')
            ->where('target', 'Staff · Annual 2027 · carried 7 → 6 days · 21 left')->exists());
    }

    public function test_carried_days_already_used_go_below_zero_and_the_report_shows_hr(): void
    {
        [$manager, $director, $staff] = $this->people(8);
        $pending = $this->leave($staff, $this->annual, '2026-12-28', '2026-12-31', 4, 'verified', ['verified_by_id' => $manager->id]);

        Carbon::setTestNow('2027-01-04 09:00:00');
        LeaveLedger::openYear($staff, 2027);
        // 15 + 7 carried = 22, and 21.5 of it already taken in 2027.
        LeaveBalance::where('employee_id', $staff->id)->where('year', 2027)->update(['balance' => 0.5]);

        $this->as($director)->post("/app/leave/{$pending->id}/approve")->assertRedirect();

        // 2026 is down to 4, so only 4 carry: the 3 days already used from the carry show.
        $this->assertSame(-2.5, $this->balance($staff, 2027));

        app(CurrentTenant::class)->set(null);
        Artisan::call('leave:year-report', ['--tenant' => 'acme']);
        $this->assertStringContainsString('Staff | Annual | 2027 | -2.5 | 4', preg_replace('/ {2,}/', ' ', Artisan::output()));
    }

    public function test_a_change_before_the_carry_needs_no_rework(): void
    {
        [$manager, $director, $staff] = $this->people(10);
        $pending = $this->leave($staff, $this->annual, '2026-12-28', '2026-12-29', 2, 'verified', ['verified_by_id' => $manager->id]);
        // A 2027 row opened in December carries nothing yet.
        LeaveLedger::openYear($staff, 2027);

        $this->as($director)->post("/app/leave/{$pending->id}/approve")->assertRedirect();

        $this->assertNull(LeaveBalance::where('employee_id', $staff->id)->where('year', 2027)->value('carried_forward'));
        $this->assertFalse(AuditLog::withoutGlobalScopes()->where('action', 'Carry-forward reworked')->exists());
    }

    // --- (c) A year that is over is not opened from the rules --------------------------

    public function test_leave_in_a_past_year_with_no_balance_is_refused(): void
    {
        [, , $staff] = $this->people();
        Carbon::setTestNow('2027-01-10 09:00:00');

        $this->apply($staff, $this->emergency, '2025-12-30', '2025-12-31')
            ->assertSessionHasErrors(['date_from' => 'There is no Annual balance for 2025, so leave in 2025 cannot be applied for here. Ask HR if a 2025 absence needs recording.']);

        $this->assertSame(0, LeaveRequest::count());
        $this->assertNull(LeaveLedger::rowFor($staff, $this->annual, 2025));
        $this->assertSame(0, LeaveBalance::where('year', 2025)->count());
    }

    public function test_late_december_leave_applied_in_january_still_uses_2026(): void
    {
        [, , $staff] = $this->people(5);
        Carbon::setTestNow('2027-01-04 09:00:00');

        $this->apply($staff, $this->emergency, '2026-12-31', '2026-12-31')->assertSessionHasNoErrors();

        $this->assertSame(1, LeaveRequest::count());
    }

    // --- Own leave is never charged twice --------------------------------------------

    public function test_a_request_over_the_persons_own_leave_is_refused_with_the_shared_days(): void
    {
        [, , $staff] = $this->people();
        $this->leave($staff, $this->annual, '2027-01-04', '2027-01-06', 3, 'approved');

        $this->apply($staff, $this->emergency, '2027-01-01', '2027-01-05')
            ->assertSessionHasErrors(['date_from' => 'You already have leave on 4–5 Jan. Change the dates, or cancel that leave first.']);
        $this->assertSame(1, LeaveRequest::count());
    }

    public function test_pending_leave_counts_as_overlap_but_cancelled_and_rejected_do_not(): void
    {
        [, , $staff] = $this->people();
        $this->leave($staff, $this->emergency, '2026-12-14', '2026-12-14', 1, 'submitted');
        $this->leave($staff, $this->emergency, '2026-12-15', '2026-12-15', 1, 'cancelled');
        $this->leave($staff, $this->emergency, '2026-12-16', '2026-12-16', 1, 'rejected');

        $this->apply($staff, $this->emergency, '2026-12-14', '2026-12-14')
            ->assertSessionHasErrors(['date_from' => 'You already have leave on 14 Dec. Change the dates, or cancel that leave first.']);
        $this->apply($staff, $this->emergency, '2026-12-15', '2026-12-16')->assertSessionHasNoErrors();
    }

    public function test_a_morning_and_an_afternoon_half_day_on_the_same_date_are_both_allowed(): void
    {
        [, , $staff] = $this->people();
        $this->leave($staff, $this->emergency, '2026-12-14', '2026-12-14', 0.5, 'approved', ['half_day_period' => 'am']);

        $this->apply($staff, $this->emergency, '2026-12-14', '2026-12-14', 'pm')->assertSessionHasNoErrors();
        $this->apply($staff, $this->emergency, '2026-12-14', '2026-12-14', 'am')
            ->assertSessionHasErrors(['date_from' => 'You already have leave on 14 Dec. Change the dates, or cancel that leave first.']);
        $this->apply($staff, $this->emergency, '2026-12-14', '2026-12-15')->assertSessionHasErrors('date_from');
        $this->assertSame(2, LeaveRequest::count());
    }

    // --- The new year opens without the 1 January job --------------------------------

    public function test_leave_setup_opens_the_new_year_for_all_staff_with_their_carry(): void
    {
        [, , $staff] = $this->people(10);
        $hr = $this->member('hr', 'HR');
        Carbon::setTestNow('2027-01-02 09:00:00');

        $this->as($hr)->get('/app/leave-setup')->assertOk();

        $row = LeaveBalance::where('employee_id', $staff->id)->where('year', 2027)->first();
        $this->assertNotNull($row);
        $this->assertSame(7.0, (float) $row->carried_forward);
        $this->assertSame(22.0, (float) $row->balance);
    }

    public function test_the_dashboard_card_opens_the_new_year_for_the_viewer(): void
    {
        [, , $staff] = $this->people(3);
        Carbon::setTestNow('2027-01-02 09:00:00');

        $this->as($staff)->get('/app/dash')->assertOk();

        $this->assertSame(18.0, $this->balance($staff, 2027), '15 for 2027 plus the 3 left.');
    }

    // --- Leave Setup: unticking touches this year only ------------------------------

    private function setupPost(Employee $hr, Employee $staff, bool $on, mixed $balance = null): TestResponse
    {
        return $this->as($hr)->from('/app/leave-setup')->post('/app/leave-setup', [
            'applies' => [$staff->id => [$this->annual->id => $on ? '1' : '0']],
            'balances' => [$staff->id => [$this->annual->id => $balance]],
        ]);
    }

    public function test_unticking_keeps_history_marks_this_year_and_is_named_in_the_audit(): void
    {
        [, , $staff] = $this->people(9);
        $hr = $this->member('hr', 'HR');
        Carbon::setTestNow('2027-01-04 09:00:00');
        LeaveLedger::openYear($staff, 2027);

        $this->setupPost($hr, $staff, false)->assertSessionHasNoErrors();

        $this->assertSame(9.0, $this->balance($staff, 2026), '2026 is history and stays.');
        $this->assertTrue((bool) LeaveBalance::where('employee_id', $staff->id)->where('year', 2027)->value('opted_out'));
        $this->assertFalse(LeaveLedger::isEligible($staff, $this->annual));
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'Marked leave type not applicable')->where('target', 'Staff · Annual 2027')->exists());

        // Not opened again from the 2026 row by any screen.
        $this->as($staff)->get('/app/dash')->assertOk()->assertDontSee('<span class="t">Annual</span>', false);
        $this->assertSame(0, LeaveLedger::openYearForStaff(2027));
    }

    public function test_a_year_with_leave_booked_against_it_is_not_unticked(): void
    {
        [, , $staff] = $this->people(9);
        $hr = $this->member('hr', 'HR');
        $this->leave($staff, $this->annual, '2027-01-11', '2027-01-13', 3, 'approved', ['charged' => [[$this->annual->id, 2027, 3]]]);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 12]);

        $this->setupPost($hr, $staff, false)->assertSessionHasErrors('applies');

        // December: 2026 had nothing booked and is unticked; 2027 holds the January leave and stays.
        $this->assertTrue((bool) LeaveBalance::where('employee_id', $staff->id)->where('year', 2026)->value('opted_out'));
        $this->assertSame(12.0, $this->balance($staff, 2027));
    }

    public function test_ticking_again_opens_the_year_from_the_rules_not_at_zero(): void
    {
        [, , $staff] = $this->people(9);
        $hr = $this->member('hr', 'HR');
        Carbon::setTestNow('2027-01-04 09:00:00');
        LeaveLedger::openYear($staff, 2027);
        $this->setupPost($hr, $staff, false);

        $this->setupPost($hr, $staff, true)->assertSessionHasNoErrors();

        $row = LeaveBalance::where('employee_id', $staff->id)->where('year', 2027)->first();
        $this->assertFalse($row->opted_out);
        $this->assertSame(22.0, (float) $row->balance, '15 by rule plus 7 carried from the 9 left.');
    }

    public function test_ticking_a_new_person_opens_the_rule_amount(): void
    {
        $hr = $this->member('hr', 'HR');
        $staff = $this->member('employee', 'New Joiner');
        Carbon::setTestNow('2027-01-04 09:00:00');

        $this->setupPost($hr, $staff, true)->assertSessionHasNoErrors();

        $this->assertSame(15.0, $this->balance($staff, 2027));
    }

    // --- Overspends are kept, not hidden ---------------------------------------------

    public function test_a_joined_date_correction_keeps_an_overspend_visible(): void
    {
        $staff = $this->member('employee', 'Staff');
        $staff->update(['joined_at' => '2021-01-01']);
        Carbon::setTestNow('2027-03-01 09:00:00');
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 1, 'carried_forward' => 0]);
        app(CurrentTenant::class)->set($this->tenant);

        // 18 a year from five years' service, 17 taken; corrected to 2024 → 15 a year.
        $staff->update(['joined_at' => '2024-01-01']);

        $this->assertSame(-2.0, $this->balance($staff, 2027));
    }

    // --- The 1 January job ----------------------------------------------------------

    public function test_one_person_failing_does_not_stop_the_job_for_the_rest(): void
    {
        [, , $first] = $this->people(5);
        $second = $this->member('employee', 'Second');
        LeaveBalance::create(['employee_id' => $second->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 5]);
        Carbon::setTestNow('2027-01-01 01:00:00');

        LeaveBalance::creating(function (LeaveBalance $row) use ($first): void {
            if ($row->employee_id === $first->id) {
                throw new \RuntimeException('Deadlock found when trying to get lock');
            }
        });

        $this->artisan('leave:carry-forward')->assertFailed();

        $this->assertNull($this->balance($first, 2027));
        $this->assertSame(20.0, $this->balance($second, 2027), 'The next person still gets 15 + 5.');
    }

    public function test_a_second_run_of_the_job_opens_nothing_more(): void
    {
        $this->people(5);
        Carbon::setTestNow('2027-01-01 01:00:00');

        $this->artisan('leave:carry-forward')->expectsOutputToContain('1 balance(s) opened for 2027')->assertSuccessful();
        $this->artisan('leave:carry-forward')->expectsOutputToContain('0 balance(s) opened for 2027, 0 day(s) expired.')->assertSuccessful();
    }

    public function test_in_january_the_approval_row_counts_the_carry_of_a_row_opened_in_december(): void
    {
        [$manager, $director, $staff] = $this->people(9);
        // Opened early by a December approval of January leave: 15 − 3, no carry yet.
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 12]);
        Carbon::setTestNow('2027-01-05 09:00:00');
        $this->leave($staff, $this->annual, '2027-02-01', '2027-02-01', 1, 'verified', ['verified_by_id' => $manager->id]);

        // 12 + 7 carried = 19, so approving the 1 day leaves 18.
        $this->as($director)->get('/app/leave?tab=approvals')->assertOk()->assertSee('Leaves them</span> <b>18</b> <span>(2027)</span>', false);
        $this->assertSame(19.0, $this->balance($staff, 2027));
    }

    public function test_emergency_for_someone_with_annual_unticked_is_unpaid_and_never_spends_the_kept_row(): void
    {
        [$manager, $director, $staff] = $this->people(9);
        $hr = $this->member('hr', 'HR');
        $this->setupPost($hr, $staff, false);
        $leave = $this->leave($staff, $this->emergency, '2026-12-14', '2026-12-15', 2, 'verified', ['verified_by_id' => $manager->id]);

        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();

        $this->assertSame('Unpaid', $leave->fresh()->leaveType->name);
        $this->assertSame(9.0, $this->balance($staff, 2026), 'The unticked row keeps its figure and pays for nothing.');
    }

    public function test_an_untick_is_not_undone_by_an_older_row(): void
    {
        [, , $staff] = $this->people(9);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2025, 'balance' => 3]);
        $hr = $this->member('hr', 'HR');
        $this->setupPost($hr, $staff, false);
        Carbon::setTestNow('2027-01-04 09:00:00');

        $this->assertFalse(LeaveLedger::isEligible($staff, $this->annual));
        LeaveLedger::openYear($staff, 2027);
        $this->assertNull($this->balance($staff, 2027));
        $this->artisan('leave:carry-forward')->assertSuccessful();
        $this->assertNull($this->balance($staff, 2027));
    }

    public function test_a_request_with_a_part_already_in_a_payslip_cannot_be_cancelled(): void
    {
        [$manager, $director, $staff] = $this->people(1);
        $leave = $this->leave($staff, $this->emergency, '2026-12-30', '2026-12-31', 2, 'verified', ['verified_by_id' => $manager->id]);
        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();
        $leave->parts()->update(['paid_at' => now()]);

        $this->as($staff)->post("/app/leave/{$leave->id}/cancel")->assertRedirect('/app/leave?tab=mine');
        $this->as($staff)->post("/app/leave/{$leave->parts()->first()->id}/cancel")->assertRedirect('/app/leave?tab=mine');
        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('Part of this leave is already in the December 2026 payslip, so it cannot be cancelled here. Ask HR.', false)
            ->assertSee('Sebahagian cuti ini sudah masuk slip gaji Disember 2026, jadi ia tidak boleh dibatalkan di sini. Sila hubungi HR.', false);

        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame(0.0, $this->balance($staff, 2026));
    }

    public function test_an_unticked_type_with_no_yearly_figure_is_neither_applied_for_nor_approved_free(): void
    {
        [$manager, $director, $staff] = $this->people();
        // Accrues monthly, no yearly entitlement or tiers: only the row says it applies.
        $study = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Study', 'entitlement' => 0, 'monthly_accrual_days' => 1]);
        $row = LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $study->id, 'year' => 2026, 'balance' => 5]);
        $filedBefore = $this->leave($staff, $study, '2026-12-14', '2026-12-15', 2, 'verified', ['verified_by_id' => $manager->id]);
        $row->update(['opted_out' => true]);

        $this->apply($staff, $study, '2026-12-21', '2026-12-22')->assertSessionHasErrors(['leave_type_id' => 'Study leave does not apply to you. Ask HR if you think it should.']);

        $this->as($director)->post("/app/leave/{$filedBefore->id}/approve")->assertRedirect();
        $this->assertSame('Unpaid', $filedBefore->fresh()->leaveType->name, 'An unticked row pays for nothing.');
        $this->assertSame(5.0, (float) $row->fresh()->balance);
    }

    public function test_the_approver_sees_the_unpaid_days_when_there_is_no_balance_row_or_it_is_unticked(): void
    {
        [$manager, $director, $staff] = $this->people(9);
        $hr = $this->member('hr', 'HR');
        // Saved for 2027 before HR unticked Annual, and Emergency sent after it.
        $annual = $this->leave($staff, $this->annual, '2027-01-04', '2027-01-05', 2, 'verified', ['verified_by_id' => $manager->id]);
        $this->setupPost($hr, $staff, false);
        $this->leave($staff, $this->emergency, '2026-12-14', '2026-12-15', 2, 'verified', ['verified_by_id' => $manager->id]);

        $this->as($director)->get('/app/leave?tab=approvals')->assertOk()
            ->assertSee('14–15 Dec: Unpaid.', false)
            ->assertSee('4–5 Jan: Unpaid.', false)
            ->assertSee('2 days unpaid: no pay for those days.', false)
            ->assertSee('14–15 Dis: Tanpa gaji.', false)
            ->assertSee('2 hari tanpa gaji: gaji tidak dibayar untuk hari itu.', false);

        $this->as($director)->post("/app/leave/{$annual->id}/approve")->assertRedirect();
        $this->assertSame('Unpaid', $annual->fresh()->leaveType->name, 'What the approver was shown is what approving did.');
    }

    public function test_on_the_malay_screen_the_server_refusals_are_in_malay(): void
    {
        [, , $staff] = $this->people();
        $this->leave($staff, $this->annual, '2027-01-04', '2027-01-06', 3, 'approved');
        // The toggle's cookie as the browser sends it: plain, not encrypted.
        $post = fn (string $from, string $to) => $this->as($staff)->from('/app/leave')->call('POST', '/app/leave', [
            'leave_type_id' => $this->emergency->id, 'date_from' => $from, 'date_to' => $to, 'reason' => 'Urusan keluarga',
        ], ['amanahku-lang' => 'ms']);

        $post('2027-01-01', '2027-01-05')
            ->assertSessionHasErrors(['date_from' => 'Anda sudah ada cuti pada 4–5 Jan. Tukar tarikh, atau batalkan cuti itu dahulu.']);
        $post('2025-12-15', '2025-12-16')
            ->assertSessionHasErrors(['date_from' => 'Tiada baki cuti tahunan untuk 2025, jadi cuti pada 2025 tidak boleh dimohon di sini. Sila hubungi HR jika ketiadaan pada 2025 perlu direkodkan.']);
    }
}
