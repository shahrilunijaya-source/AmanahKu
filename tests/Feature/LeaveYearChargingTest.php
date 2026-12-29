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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Leave by calendar year (SPEC-20261228 AC2, AC3, AC5): every day is charged to the
 * year it falls in, Emergency leave spends Annual and then becomes Unpaid, and balances
 * hold when requests pile up.
 *
 * Default work week (Mon–Fri), no public holidays: Wed 30 and Thu 31 Dec 2026 and
 * Fri 1 Jan 2027 are work days, 2–3 Jan the weekend.
 */
class LeaveYearChargingTest extends TestCase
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
        $this->annual = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 15, 'min_notice_days' => 3,
            'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]],
        ]);
        $this->emergency = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Emergency', 'entitlement' => 0,
            'is_unplanned' => true, 'deducts_from_leave_type_id' => $this->annual->id,
        ]);
        $this->unpaid = LeaveType::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Unpaid', 'entitlement' => 0, 'is_unpaid' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $role, string $name, ?int $reportsToId = null, string $joined = '2024-03-01'): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id,
            'name' => $name, 'status' => 'active', 'workload' => 'green',
            'reports_to_id' => $reportsToId, 'joined_at' => $joined,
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

    private function verified(Employee $staff, Employee $manager, LeaveType $type, string $from, string $to, float $days): LeaveRequest
    {
        return LeaveRequest::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $staff->id, 'leave_type_id' => $type->id,
            'date_from' => $from, 'date_to' => $to, 'days' => $days,
            'status' => 'verified', 'verified_by_id' => $manager->id,
        ]);
    }

    private function as(Employee $e): self
    {
        $this->actingAs($e->user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    private function balance(Employee $e, int $year, ?LeaveType $type = null): ?float
    {
        $value = LeaveBalance::where('employee_id', $e->id)->where('leave_type_id', ($type ?? $this->annual)->id)
            ->where('year', $year)->value('balance');

        return $value === null ? null : (float) $value;
    }

    // --- AC2: the year a day falls in ------------------------------------------

    public function test_january_leave_approved_in_december_reduces_next_year_only(): void
    {
        [$manager, $director, $staff] = $this->people();
        $leave = $this->verified($staff, $manager, $this->annual, '2027-01-04', '2027-01-06', 3);

        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();

        $this->assertSame(15.0, $this->balance($staff, 2026), 'January 2027 leave must not come off the 2026 balance.');
        // 2027 opens from the rule (2y9m of service on 31 Dec 2027 → 15 days), less the 3.
        $this->assertSame(12.0, $this->balance($staff, 2027));
    }

    public function test_leave_over_new_year_is_split_by_day_and_cancelling_returns_each_day_to_its_year(): void
    {
        [$manager, $director, $staff] = $this->people(10);
        $leave = $this->verified($staff, $manager, $this->annual, '2026-12-30', '2027-01-03', 3);

        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();

        $this->assertSame(8.0, $this->balance($staff, 2026));   // 30, 31 Dec
        $this->assertSame(14.0, $this->balance($staff, 2027));  // 1 Jan
        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame(1, LeaveRequest::count(), 'A fully paid request is not split into rows.');

        $this->as($staff)->post("/app/leave/{$leave->id}/cancel")->assertRedirect();

        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->assertSame(10.0, $this->balance($staff, 2026));
        $this->assertSame(15.0, $this->balance($staff, 2027));
    }

    public function test_rejecting_a_pending_request_leaves_every_year_untouched(): void
    {
        [$manager, $director, $staff] = $this->people(10);
        $leave = $this->verified($staff, $manager, $this->annual, '2026-12-30', '2027-01-03', 3);

        $this->as($director)->post("/app/leave/{$leave->id}/reject")->assertRedirect();

        $this->assertSame('rejected', $leave->fresh()->status);
        $this->assertSame(10.0, $this->balance($staff, 2026));
        $this->assertNull($this->balance($staff, 2027), 'Nothing was charged, so no 2027 row is needed yet.');
    }

    public function test_applying_checks_each_year_and_counts_pending_requests(): void
    {
        [, , $staff] = $this->people(2);
        $post = fn (string $from, string $to) => $this->as($staff)->post('/app/leave', [
            'leave_type_id' => $this->annual->id, 'date_from' => $from, 'date_to' => $to, 'reason' => 'Family trip',
        ]);

        // 2026 has 2 days: 30–31 Dec fits, and 1 Jan comes off 2027.
        $post('2026-12-30', '2027-01-01')->assertSessionHasNoErrors();
        // The pending request already holds both 2026 days, so another December day is over.
        $post('2026-12-28', '2026-12-28')->assertSessionHasErrors('date_from');
        // 2027 is a fresh year of 15: 14 days still free after the pending 1 Jan.
        $post('2027-01-04', '2027-01-21')->assertSessionHasNoErrors();
        $post('2027-02-01', '2027-02-01')->assertSessionHasErrors('date_from');

        $this->assertSame(2, LeaveRequest::count());
        $this->assertSame(2.0, $this->balance($staff, 2026), 'Applying spends nothing; approval does.');
    }

    public function test_year_rollover_opens_the_new_year_from_the_rules_and_carries_up_to_the_cap(): void
    {
        $this->annual->update(['max_carry_forward' => 5]);
        [, , $staff] = $this->people(8);
        // An early application already opened 2027 in December.
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 12]);

        Carbon::setTestNow('2027-01-01 01:00:00');
        $this->artisan('leave:carry-forward')->assertSuccessful();
        $this->artisan('leave:carry-forward')->assertSuccessful();

        // 5 of the 8 carried once (the second run is a no-op); 2026 is kept as it was.
        $this->assertSame(17.0, $this->balance($staff, 2027));
        $this->assertSame(8.0, $this->balance($staff, 2026));
        $this->assertSame(5.0, (float) LeaveBalance::where('year', 2027)->value('carried_forward'));
    }

    /** Adri, 28 Dec 2026: at most 7 unused Annual days carry into the new year. */
    public static function carries(): array
    {
        return ['10 left carries 7' => [10, 7], '5 left carries 5' => [5, 5], 'below zero carries nothing' => [-2, 0]];
    }

    #[DataProvider('carries')]
    public function test_annual_carries_at_most_seven_days(float $left, float $carried): void
    {
        $this->annual->update(['max_carry_forward' => 7]);
        [, , $staff] = $this->people($left);

        Carbon::setTestNow('2027-01-01 01:00:00');
        $this->artisan('leave:carry-forward')->assertSuccessful();

        $this->assertSame(15.0 + $carried, $this->balance($staff, 2027));
    }

    public function test_hr_changing_the_cap_before_the_rollover_takes_effect_and_2027_days_taken_early_are_kept(): void
    {
        $this->annual->update(['max_carry_forward' => 7]);
        [$manager, $director, $staff] = $this->people(10);
        // Approved in December for January: 2027 opens at 15 and pays the 3 days.
        $leave = $this->verified($staff, $manager, $this->annual, '2027-01-04', '2027-01-06', 3);
        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();
        $this->assertSame(12.0, $this->balance($staff, 2027));

        $this->annual->update(['max_carry_forward' => 4]);
        Carbon::setTestNow('2027-01-01 01:00:00');
        $this->artisan('leave:carry-forward')->assertSuccessful();

        $this->assertSame(16.0, $this->balance($staff, 2027));  // 15 − 3 taken + 4 carried
        $this->assertSame(10.0, $this->balance($staff, 2026));
    }

    // --- AC3: Emergency spends Annual, then Unpaid --------------------------------

    public function test_nobody_holds_an_emergency_balance(): void
    {
        [, , $staff] = $this->people();
        // A stray row from the old "5 days for everyone" setup.
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->emergency->id, 'year' => 2026, 'balance' => 5]);

        $this->assertSame([$this->annual->id], $staff->leaveBalances()->pluck('leave_type_id')->all());
        $this->as($staff)->get('/app/leave')->assertOk()->assertDontSee('of 5 days');
    }

    public function test_an_old_five_day_emergency_quota_shows_nowhere(): void
    {
        // Live had Emergency at 5 days a year with a row for everyone; it now spends Annual.
        $this->emergency->update(['entitlement' => 5]);
        [, , $staff] = $this->people();
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->emergency->id, 'year' => 2026, 'balance' => 5]);

        $this->as($staff)->get('/app/dash')->assertOk()
            ->assertSee('<span class="t">Annual</span>', false)
            ->assertDontSee('<span class="t">Emergency</span>', false);
        $this->as($staff)->get('/app/leave')->assertOk()->assertDontSee('of 5 days');
    }

    public function test_the_apply_form_script_reaches_the_split_code_whole(): void
    {
        // A stray double quote inside the x-data script ends the attribute early and
        // breaks the whole form in the browser while the page still returns 200.
        [, , $staff] = $this->people();
        $html = $this->as($staff)->get('/app/leave')->assertOk()->getContent();

        preg_match_all('/x-data="([^"]*)"/', $html, $attributes);
        $script = collect($attributes[1])->first(fn (string $js) => str_contains($js, 'dayModel('));

        $this->assertNotNull($script, 'The apply form script was cut before the split code.');
        $this->assertStringContainsString('blocker()', $script);
        $this->assertStringContainsString('ownClashText(', $script);
        $this->assertStringContainsString('shortText(', $script);
        // A request split into paid and unpaid rows names the person once in the clash line.
        $this->assertStringContainsString('[...new Set(this.team', $script);
    }

    public function test_a_type_already_named_annual_leave_is_not_labelled_annual_leave_leave(): void
    {
        $this->annual->update(['name' => 'Annual Leave']);
        [, , $staff] = $this->people();

        $this->as($staff)->get('/app/leave')->assertOk()
            ->assertSee('>Annual leave</span>', false)
            ->assertSee('Cuti tahunan', false)
            ->assertDontSee('Annual Leave leave', false)
            ->assertDontSee('Annual Leave cuti', false);
    }

    public function test_emergency_takes_annual_first_then_unpaid_across_the_new_year(): void
    {
        [$manager, $director, $staff] = $this->people(1);
        // 2027 is down to 1 day too.
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 1, 'carried_forward' => 0]);
        // Tue 29 Dec – Tue 5 Jan: 29, 30, 31 Dec, 1, 4, 5 Jan = 6 days.
        $leave = $this->verified($staff, $manager, $this->emergency, '2026-12-29', '2027-01-05', 6);

        // The approver sees the split before deciding.
        $this->as($director)->get('/app/leave?tab=approvals')->assertOk()
            ->assertSee('29 Dec: Annual 2026. 30–31 Dec: Unpaid. 1 Jan: Annual 2027. 4–5 Jan: Unpaid.', false)
            ->assertSee('29 Dis: Cuti tahunan 2026. 30–31 Dis: Tanpa gaji. 1 Jan: Cuti tahunan 2027. 4–5 Jan: Tanpa gaji.', false)
            ->assertSee('ujd-tiles', false);
        $this->assertSame(
            [['y' => '2026', 'before' => 1.0, 'after' => 0.0], ['y' => '2027', 'before' => 1.0, 'after' => 0.0]],
            LeaveLedger::dayModel($leave)['bal'],
            'Each year the approval spends, its balance before and after.',
        );

        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();

        $rows = LeaveRequest::orderBy('date_from')->get();
        $this->assertSame(
            [
                ['2026-12-29', '2026-12-29', 'Emergency', 1.0],
                ['2026-12-30', '2026-12-31', 'Unpaid', 2.0],
                ['2027-01-01', '2027-01-01', 'Emergency', 1.0],
                ['2027-01-02', '2027-01-05', 'Unpaid', 2.0],
            ],
            $rows->map(fn ($r) => [$r->date_from->toDateString(), $r->date_to->toDateString(), $r->leaveType->name, (float) $r->days])->all(),
        );
        $this->assertTrue($rows->every(fn ($r) => $r->status === 'approved'));
        $this->assertSame(0.0, $this->balance($staff, 2026));
        $this->assertSame(0.0, $this->balance($staff, 2027));
        $this->assertDatabaseMissing('leave_balances', ['leave_type_id' => $this->unpaid->id]);
    }

    public function test_emergency_within_the_annual_balance_stays_paid(): void
    {
        [$manager, $director, $staff] = $this->people(5);
        $leave = $this->verified($staff, $manager, $this->emergency, '2026-12-14', '2026-12-15', 2);

        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();

        $this->assertSame(3.0, $this->balance($staff, 2026));
        $this->assertSame($this->emergency->id, $leave->fresh()->leave_type_id);
        $this->assertSame(1, LeaveRequest::count());
    }

    public function test_emergency_is_never_refused_and_the_applicant_is_told_what_will_be_unpaid(): void
    {
        [, , $staff] = $this->people(1);

        $this->as($staff)->post('/app/leave', [
            'leave_type_id' => $this->emergency->id, 'date_from' => '2026-12-14', 'date_to' => '2026-12-16', 'reason' => 'Flood at home',
        ])->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $m) => str_contains($m, '2 of them unpaid'));

        // The form is handed each year's free Annual days to show the same split before sending.
        $this->as($staff)->get('/app/leave')->assertOk()->assertViewHas('applyYears', fn (array $y) => $y[$this->annual->id][2026]['free'] === 0.0);
    }

    // --- AC5: balances hold firm --------------------------------------------------

    public function test_two_requests_approved_against_one_balance_cannot_overspend_it(): void
    {
        [$manager, $director, $staff] = $this->people(3);
        $first = $this->verified($staff, $manager, $this->annual, '2026-12-14', '2026-12-15', 2);
        $second = $this->verified($staff, $manager, $this->annual, '2026-12-16', '2026-12-17', 2);

        $this->as($director)->post('/app/leave/bulk-approve', ['ids' => [$first->id, $second->id]])->assertRedirect();

        // 3 days pay for 3 dates; the 4th is unpaid, and the balance never goes below zero.
        $this->assertSame(0.0, $this->balance($staff, 2026));
        $this->assertSame(1.0, (float) LeaveRequest::where('leave_type_id', $this->unpaid->id)->sum('days'));
        $this->assertSame(4.0, (float) LeaveRequest::where('status', 'approved')->sum('days'));
    }

    public function test_approving_the_same_request_twice_charges_it_once(): void
    {
        [$manager, $director, $staff] = $this->people(10);
        $leave = $this->verified($staff, $manager, $this->annual, '2026-12-14', '2026-12-15', 2);

        $this->as($director)->post("/app/leave/{$leave->id}/approve");
        $this->as($director)->post("/app/leave/{$leave->id}/approve");

        $this->assertSame(8.0, $this->balance($staff, 2026));
    }

    // --- Screens: the year is named, one request is one entry, Malay reads naturally -------

    public function test_in_december_my_leave_and_the_type_picker_show_this_year_and_next_side_by_side(): void
    {
        [, , $staff] = $this->people(12);

        $html = $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('Your balances, 2026', false)
            ->assertSee('Annual 2026', false)
            ->assertSee('Cuti tahunan 2026', false)
            // 2027 by the rules; the carry is added once 2026 is over.
            ->assertSee('2027: 15 of 15', false)
            // The type picker: one column per year, headed once.
            ->assertSee('2026 balance', false)
            ->assertSee('2027 balance', false)
            ->assertSee('of 15 days', false)
            ->getContent();

        Carbon::setTestNow('2026-11-10 09:00:00');
        $this->as($staff)->get('/app/leave?tab=mine')->assertOk()
            ->assertSee('Annual 2026', false)
            ->assertDontSee('2027: ', false);
    }

    public function test_a_split_request_is_one_entry_for_the_person_and_one_approval(): void
    {
        [$manager, $director, $staff] = $this->people(1);
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 1, 'carried_forward' => 0]);
        $leave = $this->verified($staff, $manager, $this->emergency, '2026-12-29', '2027-01-05', 6);
        $this->as($director)->post("/app/leave/{$leave->id}/approve")->assertRedirect();
        $this->assertGreaterThan(1, LeaveRequest::count(), 'Payroll still reads one row per part.');

        $mine = $this->as($staff)->get('/app/leave?tab=mine')->assertOk();
        $this->assertCount(1, $mine->viewData('myRequests'));
        $mine->assertSee('29 Dec – 5 Jan', false)
            ->assertSee('6 days', false)
            ->assertSee('29 Dec: Annual 2026. 30–31 Dec: Unpaid. 1 Jan: Annual 2027. 4–5 Jan: Unpaid', false)
            ->assertSee('29 Dis: Cuti tahunan 2026. 30–31 Dis: Cuti tanpa gaji. 1 Jan: Cuti tahunan 2027. 4–5 Jan: Cuti tanpa gaji', false);

        $review = $this->as($director)->get('/app/leave?tab=approvals')->assertOk();
        $this->assertCount(1, $review->viewData('leaveApproved'));
        $review->assertSee('29/12/2026 – 05/01/2027', false);
    }

    public function test_malay_names_the_type_in_natural_order(): void
    {
        [, , $staff] = $this->people();

        $this->as($staff)->get('/app/leave')->assertOk()
            ->assertSee('Cuti kecemasan', false)
            ->assertDontSee('Emergency cuti', false)
            ->assertDontSee('Ditolak sebagai', false);
    }

    public function test_the_own_leave_and_the_team_list_are_kept_apart_on_the_form(): void
    {
        [, , $staff] = $this->people();
        LeaveRequest::create(['tenant_id' => $this->tenant->id, 'employee_id' => $staff->id, 'leave_type_id' => $this->annual->id,
            'date_from' => '2027-01-04', 'date_to' => '2027-01-05', 'days' => 2, 'status' => 'approved']);

        $response = $this->as($staff)->get('/app/leave')->assertOk();

        $this->assertSame([['from' => '2027-01-04', 'to' => '2027-01-05', 'half' => null]], $response->viewData('applyOwnLeave'));
        $response->assertDontSee('Staff is already away', false);
    }

    public function test_leave_setup_says_which_years_each_figure_decides(): void
    {
        $hr = $this->member('hr', 'HR');

        $this->as($hr)->get('/app/leave-setup')->assertOk()
            // The flat figure sits under Advanced, marked for 2026 only; the service rows
            // say they start in the rules year.
            ->assertSee('Days a year for 2026 only:', false)
            ->assertSee("t('By completed years of service, from ' + rulesFrom + '.'", false)
            ->assertSee("t('The rows above start in ' + rulesFrom + '.'", false);
    }

    public function test_the_audit_log_reads_service_tiers_as_a_rule(): void
    {
        $log = new AuditLog(['field' => 'service_tiers', 'new_value' => json_encode([['years' => 0, 'days' => 14], ['years' => 2, 'days' => 18], ['years' => 5, 'days' => 22]])]);

        $this->assertSame('under 2 yrs 14 days · 2–4 yrs 18 · 5+ yrs 22', $log->displayValue('new_value'));
        $this->assertSame('under 5 yrs 15 days · 5+ yrs 18', LeaveType::tiersText([['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]]));
    }
}
