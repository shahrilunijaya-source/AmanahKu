<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\TimesheetReminder;
use App\Models\AppNotification;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\Timesheet;
use App\Models\TimesheetCategory;
use App\Models\TimesheetDay;
use App\Models\User;
use App\Notifications\AppNotificationMail;
use App\Tenancy\CurrentTenant;
use App\Timesheet\DayReminder;
use App\Timesheet\WeekWriter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The gentle daily timesheet reminder: the bell row (timesheet:remind-day), the quiet line
 * on the clock-out and clock-in cards, and the rules they share. Reference week: Thursday
 * 2026-07-23, Friday the 24th, Monday the 27th. Office hours 09:00-18:00 unless a test says so.
 */
class TimesheetDayReminderTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
        $this->branch = $this->branch('18:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    private function branch(string $end, ?Tenant $tenant = null): Branch
    {
        return Branch::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'name' => 'HQ '.++$this->seq,
            'latitude' => 3.1073,
            'longitude' => 101.6067,
            'radius_m' => 5000,
            'work_start' => '09:00:00',
            'work_end' => $end,
            'min_hours' => 8,
        ]);
    }

    /** @param array<string, mixed> $attrs */
    private function staff(array $attrs = [], ?Tenant $tenant = null, ?Branch $branch = null): Employee
    {
        $tenant ??= $this->tenant;
        $n = ++$this->seq;
        $user = User::create(['name' => "Staff $n", 'email' => "staff$n@example.test", 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);

        return Employee::create($attrs + [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'name' => "Staff $n",
            'email' => "staff$n@example.test",
            'status' => 'active',
            'workload' => 'green',
            'branch_id' => ($branch ?? $this->branch)->id,
            'work_arrangement' => 'office',
        ]);
    }

    private function setDay(string $iso, string $time): void
    {
        Carbon::setTestNow("$iso $time");
    }

    private function runBell(): void
    {
        Artisan::call('timesheet:remind-day');
    }

    private function rows(Employee $e): Collection
    {
        return AppNotification::withoutGlobalScopes()->where('user_id', $e->user_id)->where('dedupe_key', 'like', DayReminder::KEY_PREFIX.'%')->get();
    }

    private function dayRow(Employee $e, string $iso, string $status): TimesheetDay
    {
        $sheet = Timesheet::firstOrCreate(
            ['employee_id' => $e->id, 'week_start' => Carbon::parse($iso)->startOfWeek()->toDateString()],
            ['tenant_id' => $e->tenant_id, 'status' => 'draft', 'total_hours' => 0],
        );

        return TimesheetDay::create(['tenant_id' => $e->tenant_id, 'timesheet_id' => $sheet->id, 'entry_date' => $iso, 'status' => $status]);
    }

    private function leave(Employee $e, string $iso, bool $half = false): void
    {
        $type = LeaveType::firstOrCreate(['tenant_id' => $e->tenant_id, 'name' => 'Annual']);
        LeaveRequest::create([
            'tenant_id' => $e->tenant_id, 'employee_id' => $e->id, 'leave_type_id' => $type->id,
            'date_from' => $iso, 'date_to' => $iso, 'days' => $half ? 0.5 : 1, 'status' => 'approved',
            'half_day_period' => $half ? 'am' : null,
        ]);
    }

    // ---- 1. the bell: when, one row, the words ----------------------------

    public function test_bell_goes_15_minutes_before_an_18_00_shift_ends_and_not_earlier(): void
    {
        $e = $this->staff();

        $this->setDay('2026-07-23', '17:44:00');
        $this->runBell();
        $this->assertCount(0, $this->rows($e));

        $this->setDay('2026-07-23', '17:45:00');
        $this->runBell();
        $row = $this->rows($e)->sole();
        $this->assertSame('Timesheet for 23 Jul not submitted', $row->title);
        $this->assertSame('Open timesheet', $row->body);
        $this->assertNull($row->read_at);
    }

    public function test_bell_follows_an_earlier_shift_end_and_caps_a_later_one_at_18_00(): void
    {
        $early = $this->staff([], null, $this->branch('17:00:00'));
        $late = $this->staff([], null, $this->branch('20:00:00'));

        $this->setDay('2026-07-23', '16:45:00');
        $this->runBell();
        $this->assertCount(1, $this->rows($early));
        $this->assertCount(0, $this->rows($late));

        $this->setDay('2026-07-23', '17:59:00');
        $this->runBell();
        $this->assertCount(0, $this->rows($late));

        $this->setDay('2026-07-23', '18:00:00');
        $this->runBell();
        $this->assertCount(1, $this->rows($late));
    }

    public function test_a_shift_with_no_end_time_gets_the_18_00_bell(): void
    {
        $e = $this->staff([], null, Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Open', 'radius_m' => 100]));

        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();
        $this->assertCount(0, $this->rows($e));

        $this->setDay('2026-07-23', '18:00:00');
        $this->runBell();
        $this->assertCount(1, $this->rows($e));
    }

    public function test_the_job_can_run_twice_and_every_five_minutes_without_a_second_row_or_any_mail(): void
    {
        $e = $this->staff();

        $this->setDay('2026-07-23', '17:45:00');
        $this->runBell();
        $this->runBell();
        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();

        $this->assertCount(1, $this->rows($e));
        Notification::assertNothingSent();
    }

    public function test_each_working_day_gets_its_own_row(): void
    {
        $e = $this->staff();

        foreach (['2026-07-23', '2026-07-24'] as $iso) {
            $this->setDay($iso, '17:50:00');
            $this->runBell();
        }

        $this->assertSame(['Timesheet for 23 Jul not submitted', 'Timesheet for 24 Jul not submitted'], $this->rows($e)->pluck('title')->all());
    }

    public function test_the_row_opens_the_timesheet_on_that_day(): void
    {
        $e = $this->staff();
        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();

        $url = $this->rows($e)->sole()->url;
        $this->assertStringContainsString('/app/timesheets', $url);
        $this->assertStringContainsString('week=2026-07-20', $url);
        $this->assertStringContainsString('day=2026-07-23', $url);
    }

    // ---- 6. who gets nothing ---------------------------------------------

    public function test_nothing_for_a_submitted_or_approved_day_but_a_returned_or_draft_day_counts_as_not_submitted(): void
    {
        $submitted = $this->staff();
        $approved = $this->staff();
        $returned = $this->staff();
        $draft = $this->staff();
        $this->dayRow($submitted, '2026-07-23', TimesheetDay::STATUS_SUBMITTED);
        $this->dayRow($approved, '2026-07-23', TimesheetDay::STATUS_APPROVED);
        $this->dayRow($returned, '2026-07-23', TimesheetDay::STATUS_RETURNED);
        $this->dayRow($draft, '2026-07-23', TimesheetDay::STATUS_DRAFT);

        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();

        $this->assertCount(0, $this->rows($submitted));
        $this->assertCount(0, $this->rows($approved));
        $this->assertCount(1, $this->rows($returned));
        $this->assertCount(1, $this->rows($draft));
    }

    public function test_another_day_submitted_in_the_same_week_does_not_excuse_today(): void
    {
        $e = $this->staff();
        $this->dayRow($e, '2026-07-22', TimesheetDay::STATUS_SUBMITTED);

        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();

        $this->assertCount(1, $this->rows($e));
    }

    public function test_nothing_on_full_day_leave_a_public_holiday_or_a_weekend_but_a_half_day_leave_still_owes_the_day(): void
    {
        $onLeave = $this->staff();
        $halfDay = $this->staff();
        $this->leave($onLeave, '2026-07-23');
        $this->leave($halfDay, '2026-07-23', half: true);

        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();
        $this->assertCount(0, $this->rows($onLeave));
        $this->assertCount(1, $this->rows($halfDay));

        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Cuti', 'date' => '2026-07-24']);
        $this->setDay('2026-07-24', '17:50:00');
        $this->runBell();
        $this->setDay('2026-07-25', '17:50:00'); // Saturday
        $this->runBell();

        $this->assertSame(['Timesheet for 23 Jul not submitted'], $this->rows($halfDay)->pluck('title')->all());
    }

    public function test_nothing_for_people_outside_the_timesheet_or_who_have_left(): void
    {
        $payrollOnly = $this->staff(['payroll_only' => true]);
        $resigned = $this->staff(['status' => 'resigned']);
        $archived = $this->staff(['archived_at' => '2026-07-01 00:00:00']);
        $notYetJoined = $this->staff(['joined_at' => '2026-07-24']);
        $leftYesterday = $this->staff(['last_working_day' => '2026-07-22']);
        $noLogin = $this->staff(['user_id' => null]);
        $joinedToday = $this->staff(['joined_at' => '2026-07-23']);

        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();

        foreach ([$payrollOnly, $resigned, $archived, $notYetJoined, $leftYesterday] as $nobody) {
            $this->assertCount(0, $this->rows($nobody));
        }
        $this->assertSame(0, AppNotification::withoutGlobalScopes()->whereNull('user_id')->count());
        $this->assertCount(1, $this->rows($joinedToday));
        $this->assertNull($noLogin->user_id);
    }

    public function test_each_company_follows_its_own_holidays_work_week_and_shift(): void
    {
        $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'initials' => 'BE', 'work_days' => [1, 2, 3]]);
        $acme = $this->staff();
        $beta = $this->staff([], $other, $this->branch('17:30:00', $other));
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Acme only', 'date' => '2026-07-24']);

        // Thursday: Acme works, Beta does not (Mon-Wed only).
        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();
        $this->assertCount(1, $this->rows($acme));
        $this->assertCount(0, $this->rows($beta));

        // Wednesday: Beta works, its shift ended 17:30 so its bell was 17:15.
        $this->setDay('2026-07-22', '17:20:00');
        $this->runBell();
        $this->assertCount(1, $this->rows($beta));
        $this->assertSame($other->id, $this->rows($beta)->sole()->tenant_id);

        // Friday: Acme's holiday does not stop a company that has none, and vice versa.
        $this->setDay('2026-07-24', '17:50:00');
        $this->runBell();
        $this->assertCount(1, $this->rows($acme));
    }

    // ---- 1. cleared once submitted; no phone alert -------------------------

    public function test_submitting_the_day_marks_the_row_read_and_the_badge_drops(): void
    {
        $e = $this->staff();
        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();
        $user = User::find($e->user_id);
        $session = ['current_tenant' => $this->tenant->id];

        $before = $this->actingAs($user)->withSession($session)->getJson('/app/notifications/summary')->json();
        $this->assertSame(1, $before['unread']);

        $cat = TimesheetCategory::create(['tenant_id' => $this->tenant->id, 'name' => 'Work', 'requires_project' => false]);
        app(WeekWriter::class)->save($e, '2026-07-20', [
            ['entry_date' => '2026-07-23', 'category_id' => $cat->id, 'percentage' => 100],
        ], null, false, null, '2026-07-23');

        $after = $this->actingAs($user)->withSession($session)->getJson('/app/notifications/summary')->json();
        $this->assertSame(0, $after['unread']);
        $this->assertTrue($after['notifications'][0]['read_at']);
    }

    public function test_the_row_is_never_offered_as_a_phone_alert_but_other_bells_still_are(): void
    {
        $e = $this->staff();
        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();
        app(CurrentTenant::class)->set($this->tenant);
        AppNotification::send($e->user_id, 'Clock-out reminder', null, null, 'attendance-out-2026-07-23');

        $res = $this->actingAs(User::find($e->user_id))->withSession(['current_tenant' => $this->tenant->id])
            ->getJson('/app/notifications/unseen?since=0')->assertOk()->json();

        $this->assertSame(['Clock-out reminder'], collect($res['notifications'])->pluck('title')->all());
    }

    public function test_the_bell_carries_the_malay_words(): void
    {
        $e = $this->staff();
        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();

        $row = $this->actingAs(User::find($e->user_id))->withSession(['current_tenant' => $this->tenant->id])
            ->getJson('/app/notifications/summary')->json('notifications.0');

        $this->assertSame('Lembaran Masa 23 Jul belum dihantar', $row['title_ms']);
        $this->assertSame('Buka lembaran masa', $row['body_ms']);
        $this->assertSame('Lembaran Masa 31 Dis belum dihantar', DayReminder::bellMalay('timesheet-day-2026-12-31')['title_ms']);
        $this->assertNull(DayReminder::bellMalay('attendance-out-2026-07-23'));
    }

    // ---- 2, 3, 4, 8. the clock card ----------------------------------------

    /** @return TestResponse<Response> */
    private function punch(Employee $e, string $action)
    {
        return $this->actingAs(User::find($e->user_id))
            ->withSession(['current_tenant' => $this->tenant->id])
            ->post('/app/attendance/clock', ['action' => $action, 'latitude' => 3.1073, 'longitude' => 101.6067, 'photo' => UploadedFile::fake()->image('s.jpg')]);
    }

    private function clockedIn(Employee $e, string $iso): void
    {
        $this->setDay($iso, '09:00:00');
        $this->punch($e, 'in')->assertSessionHas('clock_ok');
    }

    public function test_clock_out_with_today_not_submitted_carries_the_line_in_both_languages(): void
    {
        $e = $this->staff();
        $this->clockedIn($e, '2026-07-23');
        $this->setDay('2026-07-23', '18:02:00');

        $res = $this->punch($e, 'out');

        $res->assertSessionHas('clock_ok', 'Clocked out at 18:02.');
        $line = session('clock_reminder');
        $this->assertSame("Today's timesheet has not been submitted yet", $line['en']);
        $this->assertSame('Lembaran Masa hari ini belum dihantar', $line['ms']);
        $this->assertSame('Fill in now', $line['link_en']);
        $this->assertSame('Isi sekarang', $line['link_ms']);
        $this->assertStringContainsString('day=2026-07-23', $line['url']);
    }

    public function test_clock_out_shows_no_line_when_today_is_submitted_on_leave_or_a_holiday(): void
    {
        $submitted = $this->staff();
        $half = $this->staff();
        $this->dayRow($submitted, '2026-07-23', TimesheetDay::STATUS_SUBMITTED);
        $this->leave($half, '2026-07-23', half: true);

        foreach ([$submitted] as $e) {
            $this->clockedIn($e, '2026-07-23');
            $this->setDay('2026-07-23', '18:02:00');
            $this->punch($e, 'out')->assertSessionHas('clock_ok')->assertSessionMissing('clock_reminder');
        }

        // A half-day leave still owes the other half.
        $this->clockedIn($half, '2026-07-23');
        $this->setDay('2026-07-23', '18:02:00');
        $this->punch($half, 'out')->assertSessionHas('clock_reminder');
    }

    public function test_clock_out_shows_no_line_on_a_public_holiday(): void
    {
        $e = $this->staff();
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Cuti', 'date' => '2026-07-23']);
        $this->clockedIn($e, '2026-07-23');
        $this->setDay('2026-07-23', '18:02:00');

        $this->punch($e, 'out')->assertSessionHas('clock_ok')->assertSessionMissing('clock_reminder');
    }

    public function test_clock_in_names_the_previous_working_day_with_weekday_and_date(): void
    {
        $e = $this->staff();

        $this->setDay('2026-07-27', '09:00:00'); // Monday
        $this->punch($e, 'in')->assertSessionHas('clock_ok');

        $line = session('clock_reminder');
        $this->assertSame('Timesheet for Friday, 24 Jul has not been submitted yet', $line['en']);
        $this->assertSame('Lembaran Masa Jumaat, 24 Jul belum dihantar', $line['ms']);
        $this->assertStringContainsString('day=2026-07-24', $line['url']);
    }

    public function test_clock_in_skips_weekends_holidays_and_days_fully_on_leave(): void
    {
        $e = $this->staff();
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Cuti', 'date' => '2026-07-24']);
        $this->setDay('2026-07-27', '09:00:00');
        $this->punch($e, 'in');
        $this->assertSame('Timesheet for Thursday, 23 Jul has not been submitted yet', session('clock_reminder')['en']);

        $f = $this->staff();
        $this->leave($f, '2026-07-24');
        $this->leave($f, '2026-07-23');
        $this->setDay('2026-07-27', '09:00:00');
        $this->punch($f, 'in');
        $this->assertSame('Timesheet for Wednesday, 22 Jul has not been submitted yet', session('clock_reminder')['en']);
    }

    public function test_clock_in_shows_nothing_for_a_submitted_day_or_a_day_before_joining(): void
    {
        $submitted = $this->staff();
        $this->dayRow($submitted, '2026-07-24', TimesheetDay::STATUS_APPROVED);
        $new = $this->staff(['joined_at' => '2026-07-27']);

        $this->setDay('2026-07-27', '09:00:00');
        $this->punch($submitted, 'in')->assertSessionHas('clock_ok')->assertSessionMissing('clock_reminder');
        $this->punch($new, 'in')->assertSessionHas('clock_ok')->assertSessionMissing('clock_reminder');
    }

    public function test_a_day_sent_back_by_the_manager_still_gets_the_line(): void
    {
        $e = $this->staff();
        $this->dayRow($e, '2026-07-24', TimesheetDay::STATUS_RETURNED);

        $this->setDay('2026-07-27', '09:00:00');
        $this->punch($e, 'in')->assertSessionHas('clock_reminder');
    }

    public function test_the_card_with_the_line_has_no_timeout_and_a_card_without_it_is_as_before(): void
    {
        $e = $this->staff();
        $this->setDay('2026-07-27', '09:00:00');
        $with = $this->from('/app/attendance')->followingRedirects()->punch($e, 'in');
        $with->assertSee("Alpine.store('notice').show({ title: ", false)->assertSee('line: ', false)->assertSee('Isi sekarang', false);

        $done = $this->staff();
        $this->dayRow($done, '2026-07-24', TimesheetDay::STATUS_SUBMITTED);
        $without = $this->from('/app/attendance')->followingRedirects()->punch($done, 'in');
        $without->assertSee("Alpine.store('notice').show({ title: ", false)->assertDontSee('Isi sekarang', false);
        $this->assertStringNotContainsString('line: {', $without->getContent());
    }

    public function test_a_failing_reminder_check_never_stops_clock_in_or_out(): void
    {
        $e = $this->staff();
        $this->app->bind(DayReminder::class, fn () => throw new \RuntimeException('boom'));
        $this->setDay('2026-07-27', '09:00:00');

        $this->punch($e, 'in')->assertSessionHas('clock_ok', 'Clocked in at 09:00.')->assertSessionMissing('clock_reminder');
        $this->setDay('2026-07-27', '18:05:00');
        $this->punch($e, 'out')->assertSessionHas('clock_ok', 'Clocked out at 18:05.')->assertSessionMissing('clock_reminder');
        $this->assertNotNull($e->attendanceRecords()->first()->clock_out);
    }

    public function test_the_timesheet_page_opens_on_the_day_in_the_link(): void
    {
        $e = $this->staff();
        $this->setDay('2026-07-27', '09:00:00');

        $this->actingAs(User::find($e->user_id))->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/timesheets?week=2026-07-20&day=2026-07-23')
            ->assertOk()
            ->assertSee("focusDay: '2026-07-23'", false);
    }

    public function test_the_turn_of_the_year_31_december_to_4_january(): void
    {
        $e = $this->staff();
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Tahun Baharu', 'date' => '2027-01-01']);

        // Thursday 31 Dec: bell at 17:45, title names the day, Malay uses "Dis".
        $this->setDay('2026-12-31', '17:45:00');
        $this->runBell();
        $row = $this->rows($e)->sole();
        $this->assertSame('Timesheet for 31 Dec not submitted', $row->title);
        $this->assertStringContainsString('week=2026-12-28', $row->url);
        $this->assertSame('Lembaran Masa 31 Dis belum dihantar', DayReminder::bellMalay($row->dedupe_key)['title_ms']);

        // Friday 1 Jan (holiday) and the weekend: nothing more.
        foreach (['2027-01-01', '2027-01-02', '2027-01-03'] as $iso) {
            $this->setDay($iso, '17:50:00');
            $this->runBell();
        }
        $this->assertCount(1, $this->rows($e));

        // Monday 4 Jan clock in: the line is about Thursday 31 Dec, across the new year.
        $this->setDay('2027-01-04', '09:00:00');
        $this->punch($e, 'in')->assertSessionHas('clock_ok');
        $line = session('clock_reminder');
        $this->assertSame('Timesheet for Thursday, 31 Dec has not been submitted yet', $line['en']);
        $this->assertSame('Lembaran Masa Khamis, 31 Dis belum dihantar', $line['ms']);
        $this->assertStringContainsString('day=2026-12-31', $line['url']);
    }

    public function test_leave_approved_after_the_bell_clears_the_row_on_the_next_run(): void
    {
        $e = $this->staff();
        $other = $this->staff();
        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();
        $this->assertCount(1, $this->rows($e));

        $this->leave($e, '2026-07-23');
        $this->setDay('2026-07-23', '17:55:00');
        $this->runBell();

        $this->assertNotNull($this->rows($e)->sole()->read_at);
        $this->assertNull($this->rows($other)->sole()->read_at);
    }

    public function test_a_shift_that_crosses_midnight_gets_no_bell(): void
    {
        $night = $this->staff([], null, Branch::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Night', 'radius_m' => 100, 'work_start' => '22:00:00', 'work_end' => '06:00:00',
        ]));

        foreach (['17:50:00', '18:30:00', '21:55:00'] as $time) {
            $this->setDay('2026-07-23', $time);
            $this->runBell();
        }

        $this->assertCount(0, $this->rows($night));
    }

    public function test_clear_does_nothing_without_a_company_and_never_touches_another_company(): void
    {
        $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'initials' => 'BE']);
        $e = $this->staff();
        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();

        app(CurrentTenant::class)->set(null);
        app(DayReminder::class)->clear($e, Carbon::parse('2026-07-23'));
        $this->assertNull($this->rows($e)->sole()->read_at);

        app(CurrentTenant::class)->set($other);
        app(DayReminder::class)->clear($e, Carbon::parse('2026-07-23'));
        $this->assertNull($this->rows($e)->sole()->read_at);

        app(CurrentTenant::class)->set($this->tenant);
        app(DayReminder::class)->clear($e, Carbon::parse('2026-07-23'));
        $this->assertNotNull($this->rows($e)->sole()->read_at);
    }

    public function test_a_duplicate_row_for_one_person_does_not_stop_the_rest_of_the_company(): void
    {
        $first = $this->staff();
        $second = $this->staff();
        AppNotification::creating(function (AppNotification $n) use ($first): void {
            if ($n->user_id === $first->user_id) {
                throw new UniqueConstraintViolationException('sqlite', 'insert into app_notifications', [], new \Exception('UNIQUE constraint failed'));
            }
        });
        Log::spy();

        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();

        $this->assertCount(1, $this->rows($second));
        Log::shouldNotHaveReceived('error');
    }

    public function test_someone_who_got_the_friday_reminder_today_gets_no_daily_bell(): void
    {
        $reminded = $this->staff();
        $other = $this->staff();
        $this->setDay('2026-07-24', '17:00:00'); // Friday
        AppNotification::send($reminded->user_id, TimesheetReminder::TITLE, 'x', null);

        $this->setDay('2026-07-24', '17:50:00');
        $this->runBell();

        $this->assertCount(0, $this->rows($reminded));
        $this->assertCount(1, $this->rows($other));

        // Not carried to another day: Friday's reminder does not silence Thursday-style bells next week.
        $this->setDay('2026-07-31', '17:50:00');
        $this->runBell();
        $this->assertCount(1, $this->rows($reminded));
    }

    public function test_mail_class_is_never_used(): void
    {
        $this->staff();
        $this->setDay('2026-07-23', '17:50:00');
        $this->runBell();

        Notification::assertNotSentTo(User::all(), AppNotificationMail::class);
    }
}
