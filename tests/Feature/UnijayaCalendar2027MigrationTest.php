<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\Timesheet;
use App\Models\TimesheetCategory;
use App\Models\TimesheetEntry;
use App\Models\User;
use App\Models\WorkDayRule;
use App\Support\WorkWeek;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SPEC-20261229-calendar-2027: Unijaya's 15 public holidays and working Saturdays for
 * 2027, set by a data migration before 1 January.
 */
class UnijayaCalendar2027MigrationTest extends TestCase
{
    use RefreshDatabase;

    /** AC1: the only working Saturdays of 2027 once the holidays are in. */
    private const WORKING_SATURDAYS = ['2027-01-09', '2027-02-13', '2027-03-20', '2027-04-03', '2027-05-08', '2027-06-05',
        '2027-07-03', '2027-08-07', '2027-09-04', '2027-10-02', '2027-11-06', '2027-12-04'];

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_29_073000_set_unijaya_calendar_2027.php');
    }

    /** Unijaya as production has it: Mon-Fri, the 2026 every-month Saturday rule 09:00-13:00. */
    private function unijaya(): Tenant
    {
        $tenant = Tenant::create(['slug' => 'unijaya-resources-sdn-bhd', 'name' => 'Unijaya', 'initials' => 'UR', 'work_days' => [1, 2, 3, 4, 5]]);
        WorkDayRule::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'weekday' => 6, 'month' => null, 'weeks' => [1],
            'start_time' => '09:00:00', 'end_time' => '13:00:00', 'counts' => 'half']);

        return $tenant;
    }

    private function employee(Tenant $tenant): Employee
    {
        $this->seq++;
        $user = User::create(['name' => 'Staff '.$this->seq, 'email' => "staff{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);

        return Employee::create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'name' => 'Staff '.$this->seq, 'status' => 'active', 'workload' => 'green']);
    }

    private function workWeek(Tenant $tenant): WorkWeek
    {
        app(CurrentTenant::class)->set($tenant->fresh());

        return WorkWeek::for();
    }

    /** @return list<string> */
    private function workingSaturdays(Tenant $tenant): array
    {
        $week = $this->workWeek($tenant);
        $holidays = PublicHoliday::withoutGlobalScopes()->where('tenant_id', $tenant->id)->pluck('date')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();
        $out = [];
        for ($d = Carbon::parse('2027-01-02'); $d->year === 2027; $d->addWeek()) {
            if ($week->isWorkingDay($d) && ! in_array($d->toDateString(), $holidays, true)) {
                $out[] = $d->toDateString();
            }
        }

        return $out;
    }

    public function test_ac1_the_only_working_saturdays_of_2027_are_the_twelve_from_the_memo(): void
    {
        $tenant = $this->unijaya();
        $this->migration()->up();

        $week = $this->workWeek($tenant);
        $lines = [];
        $saturdays = 0;
        for ($d = Carbon::parse('2027-01-02'); $d->year === 2027; $d->addWeek()) {
            $saturdays++;
            $rule = $week->specialRule($d);
            $lines[] = $d->toDateString().' '.($rule ? 'work '.$rule->startHhmm().'-'.$rule->endHhmm().' x'.$week->dayFraction($d) : 'off');
        }
        fwrite(STDERR, "\n52 Saturdays of 2027 (Unijaya):\n".implode("\n", $lines)."\n");

        $this->assertSame(52, $saturdays);
        $this->assertSame(self::WORKING_SATURDAYS, $this->workingSaturdays($tenant));
        foreach (self::WORKING_SATURDAYS as $date) {
            $rule = $week->specialRule(Carbon::parse($date));
            $this->assertSame(['10:00', '14:00', 0.5], [$rule->startHhmm(), $rule->endHhmm(), $week->dayFraction(Carbon::parse($date))], $date);
        }
    }

    public function test_ac2_every_holiday_costs_no_leave_and_new_year_splits_one_and_one(): void
    {
        $tenant = $this->unijaya();
        $this->migration()->up();
        $this->workWeek($tenant);

        $holidays = PublicHoliday::where('tenant_id', $tenant->id)->get();
        $this->assertCount(15, $holidays);
        $this->assertNull($holidays->firstWhere('state', '!=', null));
        foreach ($holidays as $holiday) {
            $this->assertSame(0.0, LeaveRequest::countDays($holiday->date, $holiday->date), $holiday->name);
        }

        // Thu 31 Dec 2026 is a work day; 1 Jan is New Year's Day, 2 Jan no longer a working
        // Saturday (January's moves to the 9th), 3 Jan a Sunday, Mon 4 Jan a work day.
        $fractions = LeaveRequest::dayFractions(Carbon::parse('2026-12-31'), Carbon::parse('2027-01-04'));
        $this->assertSame(['2026-12-31' => 1.0, '2027-01-04' => 1.0], $fractions);
    }

    public function test_ac3_twice_adds_nothing_and_what_hr_entered_and_other_workspaces_stay(): void
    {
        $tenant = $this->unijaya();
        $other = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $otherRule = WorkDayRule::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'weekday' => 6, 'month' => null, 'weeks' => [1],
            'start_time' => '09:00:00', 'end_time' => '13:00:00', 'counts' => 'half']);
        // HR already entered New Year's Day under its own name, and a March Saturday of their own.
        PublicHoliday::create(['tenant_id' => $tenant->id, 'name' => 'Tahun Baru', 'date' => '2027-01-01', 'state' => 'Selangor']);
        $march = WorkDayRule::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'weekday' => 6, 'month' => '2027-03', 'weeks' => [2],
            'start_time' => '09:00:00', 'end_time' => '12:00:00', 'counts' => 'half']);

        $this->migration()->up();
        $snapshot = fn () => [
            PublicHoliday::withoutGlobalScopes()->orderBy('id')->get(['tenant_id', 'name', 'date', 'state'])->toArray(),
            WorkDayRule::withoutGlobalScopes()->orderBy('id')->get(['tenant_id', 'weekday', 'month', 'weeks', 'start_time', 'end_time', 'counts'])->toArray(),
            AuditLog::withoutGlobalScopes()->count(),
        ];
        $first = $snapshot();
        $this->migration()->up();
        $this->assertSame($first, $snapshot(), 'Running it twice adds nothing.');

        $this->assertSame(15, PublicHoliday::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(['Tahun Baru', 'Selangor'], [PublicHoliday::withoutGlobalScopes()->whereDate('date', '2027-01-01')->value('name'), PublicHoliday::withoutGlobalScopes()->whereDate('date', '2027-01-01')->value('state')]);
        $this->assertSame([[2], '09:00:00', '12:00:00'], [$march->fresh()->weeks, $march->fresh()->start_time, $march->fresh()->end_time]);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'Kept working Saturday set by HR (release 2026-12-29)')->count());

        $this->assertSame(0, PublicHoliday::withoutGlobalScopes()->where('tenant_id', $other->id)->count());
        $this->assertSame('09:00:00', $otherRule->fresh()->start_time);
        $this->assertSame(1, WorkDayRule::withoutGlobalScopes()->where('tenant_id', $other->id)->count());
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('tenant_id', $other->id)->count());

        // The every-month rule's old values are in its audit row.
        $set = AuditLog::withoutGlobalScopes()->where('action', 'Set working Saturday (release 2026-12-29)')->where('subject_id', WorkDayRule::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNull('month')->value('id'))->first();
        $this->assertSame(['weeks' => [1], 'start_time' => '09:00:00', 'end_time' => '13:00:00', 'counts' => 'half'], json_decode($set->old_value, true));
        $this->assertStringContainsString('week 1, 09:00-13:00, half → week 1, 10:00-14:00, half', $set->target);
    }

    /**
     * Live may not be in the expected state. Each start: the every-month rule (weeks, counts)
     * or none, the TOT flag, Saturday in work_days, and the path the migration must take.
     *
     * @return array<string, array{0: ?array{0: list<int>, 1: string}, 1: bool, 2: bool, 3: string}>
     */
    public static function startingStates(): array
    {
        return [
            'expected: rule week 1 half' => [[[1], 'half'], false, false, 'rule'],
            'TOT flag, no rule' => [null, true, false, 'tot'],
            'no rule, no flag' => [null, false, false, 'per-month'],
            'HR rule weeks 1 and 3, full' => [[[1, 3], 'full'], false, false, 'per-month'],
            'HR rule week 2, half' => [[[2], 'half'], false, false, 'per-month'],
            'TOT flag next to a rule' => [[[1], 'half'], true, false, 'rule'],
            'Saturday in work_days' => [[[1], 'half'], false, true, 'rule'],
        ];
    }

    /**
     * Every Saturday of $year that is a working day, with its share of a day.
     *
     * @return array<string, float>
     */
    private function saturdays(Tenant $tenant, int $year): array
    {
        $week = $this->workWeek($tenant);
        $out = [];
        for ($d = Carbon::parse("first saturday of january {$year}"); $d->year === $year; $d->addWeek()) {
            if ($week->isWorkingDay($d)) {
                $out[$d->toDateString()] = $week->dayFraction($d);
            }
        }

        return $out;
    }

    /** @param  ?array{0: list<int>, 1: string}  $rule */
    #[DataProvider('startingStates')]
    public function test_past_saturdays_stay_and_2027_is_right_whatever_live_looks_like(?array $rule, bool $tot, bool $saturdayListed, string $path): void
    {
        $tenant = Tenant::create(['slug' => 'unijaya-resources-sdn-bhd', 'name' => 'Unijaya', 'initials' => 'UR',
            'work_days' => $saturdayListed ? [1, 2, 3, 4, 5, 6] : [1, 2, 3, 4, 5], 'tot_saturday' => $tot]);
        if ($rule !== null) {
            WorkDayRule::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'weekday' => 6, 'month' => null, 'weeks' => $rule[0],
                'start_time' => '09:00:00', 'end_time' => '13:00:00', 'counts' => $rule[1]]);
        }
        // HR's own April rule stays as HR set it, in every path.
        WorkDayRule::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'weekday' => 6, 'month' => '2027-04', 'weeks' => [1],
            'start_time' => '10:00:00', 'end_time' => '14:00:00', 'counts' => 'half']);
        $past = $this->saturdays($tenant, 2026);

        $migration = $this->migration();
        $migration->up();

        $this->assertSame($past, $this->saturdays($tenant, 2026), 'The 2026 Saturdays are the same working days, the same share.');
        $this->assertStringStartsWith($path, $migration->summary['path']);
        $this->assertStringContainsString('calendar-2027 (Unijaya): Saturday path '.$path, $migration->summary['line']);
        $this->assertStringContainsString('Saturday in work_days: '.($saturdayListed ? 'yes (HR to decide)' : 'no'), $migration->summary['line']);
        $this->assertSame($saturdayListed ? [1, 2, 3, 4, 5, 6] : [1, 2, 3, 4, 5], $tenant->fresh()->work_days, 'work_days is never changed.');

        $flagStays = $tot && $rule !== null;
        $this->assertSame($flagStays, (bool) $tenant->fresh()->tot_saturday, 'The flag is cleared only when it becomes the rule.');
        if ($saturdayListed || $flagStays) {
            // Either would move past Saturdays if cleared, so HR decides; 2027 is not right until then.
            $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'Working Saturdays: HR to decide (release 2026-12-29)')->where('field', $saturdayListed ? 'work_days' : 'tot_saturday')->count());
            $this->assertStringContainsString('HR to decide', $migration->summary['line']);
        } else {
            $this->assertSame(self::WORKING_SATURDAYS, $this->workingSaturdays($tenant));
            foreach (self::WORKING_SATURDAYS as $date) {
                $this->assertSame(0.5, $this->workWeek($tenant)->dayFraction(Carbon::parse($date)), $date);
            }
        }
        if ($path === 'per-month' && $rule !== null) {
            $every = WorkDayRule::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNull('month')->first();
            $this->assertSame([$rule[0], '09:00:00', $rule[1]], [$every->weeks, $every->start_time, $every->counts], 'HR\'s every-month rule is left alone.');
        }

        // Twice adds nothing; down() puts the start back.
        $count = AuditLog::withoutGlobalScopes()->count();
        $this->migration()->up();
        $this->assertSame($count, AuditLog::withoutGlobalScopes()->count());
        $this->migration()->down();
        $this->assertSame($past, $this->saturdays($tenant, 2026));
        $this->assertSame($tot, (bool) $tenant->fresh()->tot_saturday);
        $this->assertSame(['2027-04'], WorkDayRule::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNotNull('month')->pluck('month')->all());
    }

    public function test_ac4_a_saved_week_holding_new_years_day_gets_its_public_holiday_row_and_another_workspace_none(): void
    {
        $tenant = $this->unijaya();
        $other = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $mine = [];
        foreach ([$tenant, $other] as $t) {
            app(CurrentTenant::class)->set($t);
            $employee = $this->employee($t);
            $others = TimesheetCategory::create(['tenant_id' => $t->id, 'name' => 'Others', 'requires_project' => false]);
            TimesheetCategory::create(['tenant_id' => $t->id, 'name' => 'Public Holiday', 'requires_project' => false]);
            $sheet = Timesheet::create(['tenant_id' => $t->id, 'employee_id' => $employee->id, 'week_start' => '2026-12-28', 'status' => 'draft', 'total_hours' => 0]);
            TimesheetEntry::create(['timesheet_id' => $sheet->id, 'entry_date' => '2026-12-28', 'category_id' => $others->id, 'percentage' => 100, 'hours' => 8, 'description' => 'Year-end close']);
            $mine[$t->id] = $sheet;
        }
        app(CurrentTenant::class)->set(null);

        $this->migration()->up();

        $holidayRow = fn (Tenant $t) => TimesheetEntry::where('timesheet_id', $mine[$t->id]->id)->whereDate('entry_date', '2027-01-01')->first();
        $this->assertSame('holiday', $holidayRow($tenant)?->source, 'As adding the holiday on Leave Setup does.');
        $this->assertEqualsWithDelta(100.0, (float) $holidayRow($tenant)->percentage, 0.001);
        $this->assertSame('Year-end close', TimesheetEntry::where('timesheet_id', $mine[$tenant->id]->id)->whereNull('source')->value('description'), 'The typed row stays.');
        $this->assertNull($holidayRow($other), 'Another workspace has no such holiday.');
        $this->assertNull(app(CurrentTenant::class)->get(), 'The migration leaves no tenant bound.');
        $this->assertStringContainsString("New Year's Day 2027-01-01 · 1 timesheet weeks reconciled",
            (string) AuditLog::withoutGlobalScopes()->where('action', 'Added public holiday (release 2026-12-29)')->whereLike('target', 'New Year%')->value('target'));

        // down() takes the holiday and its row out of the week again.
        $this->migration()->down();
        $this->assertNull($holidayRow($tenant));
    }

    public function test_ac5_down_removes_only_what_up_wrote_and_nobody_changed_since(): void
    {
        $tenant = $this->unijaya();
        PublicHoliday::create(['tenant_id' => $tenant->id, 'name' => 'Tahun Baru', 'date' => '2027-01-01']);
        $this->migration()->up();

        // HR renamed one holiday and moved January's Saturday after the release.
        PublicHoliday::withoutGlobalScopes()->whereDate('date', '2027-12-25')->update(['name' => 'Krismas']);
        WorkDayRule::withoutGlobalScopes()->where('month', '2027-01')->update(['weeks' => json_encode([3])]);

        $this->migration()->down();

        $this->assertSame(['2027-01-01', '2027-12-25'], PublicHoliday::withoutGlobalScopes()->orderBy('date')->pluck('date')->map(fn ($d) => Carbon::parse($d)->toDateString())->all());
        $this->assertSame(['2027-01'], WorkDayRule::withoutGlobalScopes()->whereNotNull('month')->pluck('month')->all());
        $every = WorkDayRule::withoutGlobalScopes()->whereNull('month')->first();
        $this->assertSame(['09:00:00', '13:00:00', [1]], [$every->start_time, $every->end_time, $every->weeks], 'The every-month rule is back as it was.');
        // 13 holidays (Tahun Baru was HR's, Christmas renamed) and 4 rules (January moved).
        $this->assertSame(13 + 4, AuditLog::withoutGlobalScopes()->where('action', 'like', '%rollback of 2026-12-29 release%')->count());
        // A second down() finds nothing more of its own.
        $this->migration()->down();
        $this->assertSame(17, AuditLog::withoutGlobalScopes()->where('action', 'like', '%rollback of 2026-12-29 release%')->count());
    }

    public function test_past_saturdays_keep_the_judgement_stored_on_their_records(): void
    {
        $tenant = $this->unijaya();
        $employee = $this->employee($tenant);
        // Sat 5 Dec 2026, judged at the punch under the 09:00-13:00 rule.
        $record = DB::table('attendance_records')->insertGetId(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'date' => '2026-12-05',
            'clock_in' => '09:20:00', 'clock_out' => '13:05:00', 'status' => 'late', 'flags' => json_encode(['late']),
            'expected_start' => '09:00:00', 'expected_min_hours' => 4.0, 'worked_minutes' => 225, 'created_at' => now(), 'updated_at' => now()]);
        $before = (array) DB::table('attendance_records')->find($record);

        $this->migration()->up();

        $this->assertSame($before, (array) DB::table('attendance_records')->find($record), 'Nothing on a past record changes.');
        // Its day is still a half working Saturday: week 1 stays the every-month week.
        $this->assertSame(0.5, $this->workWeek($tenant)->dayFraction(Carbon::parse('2026-12-05')));
    }
}
