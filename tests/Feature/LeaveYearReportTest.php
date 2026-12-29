<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * leave:year-report lists live leave the old single-balance code charged to the wrong
 * year and each person's balance under the new rules, and changes nothing.
 */
class LeaveYearReportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    public function test_it_lists_wrong_year_leave_and_balances_without_writing(): void
    {
        Carbon::setTestNow('2026-12-28 10:00:00');
        $tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($tenant);

        $annual = LeaveType::create(['name' => 'Annual', 'entitlement' => 16, 'max_carry_forward' => 5,
            'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]]]);
        $emergency = LeaveType::create(['name' => 'Emergency', 'entitlement' => 5, 'is_unplanned' => true]);
        $aina = Employee::create(['name' => 'Aina', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2021-05-01']);
        $budi = Employee::create(['name' => 'Budi', 'status' => 'active', 'workload' => 'green']);
        LeaveBalance::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'year' => 2026, 'balance' => 7]);
        LeaveBalance::create(['employee_id' => $budi->id, 'leave_type_id' => $annual->id, 'year' => 2026, 'balance' => 10]);
        LeaveBalance::create(['employee_id' => $budi->id, 'leave_type_id' => $emergency->id, 'year' => 2026, 'balance' => 3]);
        // Approved on 20 Dec under the old code, all three days in January 2027.
        LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2027-01-04',
            'date_to' => '2027-01-06', 'days' => 3, 'status' => 'approved', 'approved_at' => '2026-12-20 10:00:00']);
        LeaveRequest::create(['employee_id' => $budi->id, 'leave_type_id' => $emergency->id, 'date_from' => '2026-11-02',
            'date_to' => '2026-11-03', 'days' => 2, 'status' => 'approved', 'approved_at' => '2026-11-02 10:00:00']);
        app(CurrentTenant::class)->set(null);

        $before = [LeaveBalance::count(), LeaveRequest::count(), AuditLog::count(), LeaveBalance::sum('balance')];

        $this->artisan('leave:year-report', ['--tenant' => 'acme'])
            ->expectsOutputToContain('3d in 2027')
            // Aina: 7 left, +3 returned → 10; 2027 by rule 18 (5y+ on 31 Dec 2027), carry 5.
            ->expectsOutputToContain('+3 -> 10')
            ->expectsOutputToContain('Staff with no joined date (lowest tier until it is set): Budi')
            ->expectsOutputToContain('in place  Annual days by years of service (0y 15 · 5y 18)')
            ->expectsOutputToContain('in place  Annual max carry forward (5)')
            ->expectsOutputToContain('MISSING   Emergency deducts from Annual: is unplanned leave but does not deduct from Annual')
            ->expectsOutputToContain('MISSING   No Medical leave type found.')
            ->expectsOutputToContain('No Unpaid leave type')
            ->expectsOutputToContain('Read-only report: nothing was changed.')
            ->assertSuccessful();

        // Per person: 2026 total 16, 7 left, … 2027 by rule 18, carry 5 (of the stored 7). The 3
        // January days the old code already took from 2026 are not counted again: 0 used, 23 left.
        Artisan::call('leave:year-report', ['--tenant' => 'acme']);
        $this->assertStringContainsString(
            'Aina | Annual | 2021-05-01 | 6 | 16 | 7 | +3 -> 10 | 18 | 5 | 0 | 23',
            preg_replace('/ {2,}/', ' ', Artisan::output()),
        );

        $this->assertSame($before, [LeaveBalance::count(), LeaveRequest::count(), AuditLog::count(), LeaveBalance::sum('balance')]);
    }

    public function test_it_lists_leave_whose_stored_days_differ_from_the_new_calendar_without_writing(): void
    {
        Carbon::setTestNow('2026-12-29 10:00:00');
        $tenant = Tenant::create(['slug' => 'unijaya-resources-sdn-bhd', 'name' => 'Unijaya', 'initials' => 'UR']);
        $other = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($other);
        $otherType = LeaveType::create(['name' => 'Annual', 'entitlement' => 15]);
        $otherPerson = Employee::create(['name' => 'Other', 'status' => 'active', 'workload' => 'green']);
        LeaveRequest::create(['employee_id' => $otherPerson->id, 'leave_type_id' => $otherType->id, 'date_from' => '2027-01-01',
            'date_to' => '2027-01-01', 'days' => 1, 'status' => 'approved']);

        app(CurrentTenant::class)->set($tenant);
        $annual = LeaveType::create(['name' => 'Annual', 'entitlement' => 15]);
        $aina = Employee::create(['name' => 'Aina', 'status' => 'active', 'workload' => 'green']);
        // Sent before the 2027 calendar: Thu 31 Dec to Mon 4 Jan counted 3 (1 Jan a work day).
        $before = LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2026-12-31',
            'date_to' => '2027-01-04', 'days' => 3, 'status' => 'submitted']);
        // A half day on 1 Jan, approved before it became a holiday.
        $half = LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2027-01-01',
            'date_to' => '2027-01-01', 'days' => 0.5, 'half_day_period' => 'am', 'status' => 'approved']);
        // Already right, cancelled, or not in 2027: not listed.
        LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2027-01-05',
            'date_to' => '2027-01-06', 'days' => 2, 'status' => 'approved']);
        LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2027-01-01',
            'date_to' => '2027-01-01', 'days' => 1, 'status' => 'cancelled']);
        LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2026-12-21',
            'date_to' => '2026-12-21', 'days' => 3, 'status' => 'approved']);
        // An approval split 1-8 Jan into three parts. The first and last now fall on holidays, and
        // each listed part names the others so HR sees the whole application.
        $paid = LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2027-01-01',
            'date_to' => '2027-01-01', 'days' => 1, 'status' => 'approved']);
        LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2027-01-04',
            'date_to' => '2027-01-04', 'days' => 1, 'status' => 'approved', 'part_of_id' => $paid->id]);
        $last = LeaveRequest::create(['employee_id' => $aina->id, 'leave_type_id' => $annual->id, 'date_from' => '2027-01-08',
            'date_to' => '2027-01-08', 'days' => 1, 'status' => 'approved', 'part_of_id' => $paid->id]);
        PublicHoliday::create(['name' => "New Year's Day", 'date' => '2027-01-01']);
        PublicHoliday::create(['name' => 'Company day', 'date' => '2027-01-08']);
        app(CurrentTenant::class)->set(null);

        $snapshot = fn () => [LeaveRequest::orderBy('id')->get(['id', 'days', 'status'])->toArray(), AuditLog::count()];
        $was = $snapshot();

        Artisan::call('leave:year-report', ['--tenant' => 'unijaya-resources-sdn-bhd', '--calendar-year' => 2027]);
        $out = preg_replace('/ {2,}/', ' ', Artisan::output());

        $this->assertStringContainsString("Leave touching 2027 whose stored days differ from today's calendar (not recounted):", $out);
        $this->assertStringContainsString('| Request | Person | Status | Dates | Stored days | Days now | Split with |', $out);
        $this->assertStringContainsString("| {$before->id} | Aina | submitted | 2026-12-31 – 2027-01-04 | 3 | 2 | |", $out);
        $this->assertStringContainsString("| {$half->id} | Aina | approved | 2027-01-01 (am) | 0.5 | 0 | |", $out);
        $this->assertStringContainsString("| {$paid->id} | Aina | approved | 2027-01-01 | 1 | 0 | ".($paid->id + 1).", {$last->id} |", $out);
        // A later part names the first part and the other part.
        $this->assertStringContainsString("| {$last->id} | Aina | approved | 2027-01-08 | 1 | 0 | {$paid->id}, ".($paid->id + 1).' |', $out);
        $this->assertSame(4, substr_count($out, '| Aina |'), 'Only the four that differ.');
        $this->assertStringNotContainsString('Annual', substr($out, strpos($out, 'Leave touching 2027')), 'No leave type in the list.');
        $this->assertStringNotContainsString('Other', $out);
        $this->assertSame($was, $snapshot(), 'Nothing is changed.');

        // Without the option the section is not printed.
        Artisan::call('leave:year-report', ['--tenant' => 'unijaya-resources-sdn-bhd']);
        $this->assertStringNotContainsString('Leave touching 2027', Artisan::output());

        // The calendar list loads each person and split part with the rows, not one query per row.
        DB::enableQueryLog();
        Artisan::call('leave:year-report', ['--tenant' => 'unijaya-resources-sdn-bhd', '--calendar-year' => 2027]);
        $partQueries = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], '"part_of_id" =') || str_contains($q['query'], '"part_of_id" in'))->count();
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(2, $partQueries, 'Split parts are eager-loaded, not fetched per request.');
    }

    public function test_an_invalid_calendar_year_stops_with_an_error(): void
    {
        Tenant::create(['slug' => 'unijaya-resources-sdn-bhd', 'name' => 'Unijaya', 'initials' => 'UR']);

        foreach (['abc', '0', '0000', '0999', '27', '20277'] as $year) {
            $this->assertSame(1, Artisan::call('leave:year-report', ['--calendar-year' => $year]), $year);
            $this->assertStringContainsString('--calendar-year must be a four-digit year, e.g. 2027.', Artisan::output());
            $this->assertStringNotContainsString('Read-only report', Artisan::output());
        }
    }
}
