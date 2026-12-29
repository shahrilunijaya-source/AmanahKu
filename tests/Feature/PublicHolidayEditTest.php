<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\Timesheet;
use App\Models\TimesheetCategory;
use App\Models\TimesheetEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Leave Setup → Public holidays: a holiday can be corrected in place (a lunar date moved
 * by the gazette), with the same checks and roles as adding one, and the list says the
 * day each holiday falls on, grouped by year.
 */
class PublicHolidayEditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private TimesheetCategory $work;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 10:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->hr = $this->user('hr', 'boss@example.com');
        // LockedDays files its generated rows under this fixed category name.
        TimesheetCategory::create(['tenant_id' => $this->tenant->id, 'name' => 'Public Holiday', 'requires_project' => false]);
        $this->work = TimesheetCategory::create(['tenant_id' => $this->tenant->id, 'name' => 'Others', 'requires_project' => false]);
    }

    private function staff(): Employee
    {
        return Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->user('employee', 'staff@example.com')->id,
            'name' => 'Staffer', 'status' => 'active', 'workload' => 'green']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role, string $email, ?Tenant $tenant = null): User
    {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => Hash::make('password')]);
        $user->tenants()->attach(($tenant ?? $this->tenant)->id, ['role' => $role]);

        return $user;
    }

    private function as(User $user, ?Tenant $tenant = null): self
    {
        $this->actingAs($user)->withSession(['current_tenant' => ($tenant ?? $this->tenant)->id]);

        return $this;
    }

    private function holiday(string $name, string $date, array $extra = []): PublicHoliday
    {
        return PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'date' => $date] + $extra);
    }

    /** A stored draft week for one person with a typed 60% row on $day (40% free for a holiday). */
    private function storedWeek(Employee $person, string $weekStart, string $day): Timesheet
    {
        $sheet = Timesheet::create(['tenant_id' => $this->tenant->id, 'employee_id' => $person->id, 'week_start' => $weekStart, 'status' => 'draft']);
        $sheet->entries()->create(['tenant_id' => $this->tenant->id, 'entry_date' => $day, 'category_id' => $this->work->id, 'percentage' => 60]);

        return $sheet;
    }

    private function holidayShare(Timesheet $sheet, string $day): ?float
    {
        $row = TimesheetEntry::where('timesheet_id', $sheet->id)->whereDate('entry_date', $day)->where('source', 'holiday')->first();

        return $row === null ? null : (float) $row->percentage;
    }

    public function test_hr_renames_a_holiday_and_the_date_greeting_and_timesheets_stay(): void
    {
        $h = $this->holiday('Hari Raya Puasa', '2027-03-10', ['greeting_en' => 'Selamat Hari Raya', 'state' => 'Selangor']);
        $this->as($this->hr)->post(route('holiday.update', $h), ['name' => 'Hari Raya Aidilfitri', 'date' => '2027-03-10', 'state' => 'Selangor'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $h->refresh();
        $this->assertSame('Hari Raya Aidilfitri', $h->name);
        $this->assertSame('2027-03-10', $h->date->toDateString());
        $this->assertSame('Selamat Hari Raya', $h->greeting_en);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Updated public holiday',
            'target' => 'Hari Raya Puasa 2027-03-10 (Selangor) → Hari Raya Aidilfitri 2027-03-10 (Selangor) · 0 timesheet weeks reconciled']);
    }

    public function test_moving_the_date_reconciles_the_old_and_the_new_week(): void
    {
        $person = $this->staff();
        $old = $this->storedWeek($person, '2027-03-08', '2027-03-10');
        $new = $this->storedWeek($person, '2027-03-15', '2027-03-17');
        $this->as($this->hr)->post(route('holiday.store'), ['name' => 'Hari Raya Aidilfitri', 'date' => '2027-03-10', 'greeting_ms' => 'Selamat Hari Raya'])
            ->assertSessionHasNoErrors();
        $h = PublicHoliday::firstWhere('name', 'Hari Raya Aidilfitri');
        $this->assertEqualsWithDelta(40.0, $this->holidayShare($old, '2027-03-10'), 0.001, 'the old week holds the holiday before the move');

        $this->as($this->hr)->post(route('holiday.update', $h), ['name' => 'Hari Raya Aidilfitri', 'date' => '2027-03-17'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNull($this->holidayShare($old, '2027-03-10'), 'the old week no longer holds it');
        $this->assertEqualsWithDelta(40.0, $this->holidayShare($new, '2027-03-17'), 0.001, 'the new week holds it');
        $this->assertSame('Selamat Hari Raya', $h->refresh()->greeting_ms, 'the greeting stays');
        $this->assertDatabaseHas('audit_logs', ['action' => 'Updated public holiday',
            'target' => 'Hari Raya Aidilfitri 2027-03-10 → Hari Raya Aidilfitri 2027-03-17 · 2 timesheet weeks reconciled']);
    }

    public function test_a_move_inside_the_same_week_rebuilds_that_week_once(): void
    {
        $person = $this->staff();
        $sheet = $this->storedWeek($person, '2027-03-08', '2027-03-10');
        $sheet->entries()->create(['tenant_id' => $this->tenant->id, 'entry_date' => '2027-03-11', 'category_id' => $this->work->id, 'percentage' => 60]);
        $h = $this->holiday('Cuti Peristiwa', '2027-03-10');

        $this->as($this->hr)->post(route('holiday.update', $h), ['name' => 'Cuti Peristiwa', 'date' => '2027-03-11'])->assertSessionHasNoErrors();

        $this->assertNull($this->holidayShare($sheet, '2027-03-10'));
        $this->assertEqualsWithDelta(40.0, $this->holidayShare($sheet, '2027-03-11'), 0.001);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Updated public holiday', 'target' => 'Cuti Peristiwa 2027-03-10 → Cuti Peristiwa 2027-03-11 · 1 timesheet weeks reconciled']);
    }

    public function test_a_duplicate_is_refused_on_edit_and_on_add(): void
    {
        $this->holiday('National Day', '2027-08-31');
        $other = $this->holiday('Malaysia Day', '2027-09-16');

        $this->as($this->hr)->post(route('holiday.update', $other), ['name' => 'national day', 'date' => '2027-08-31'])
            ->assertSessionHasErrors('date');
        $this->assertSame('Malaysia Day', $other->refresh()->name);

        $this->as($this->hr)->post(route('holiday.store'), ['name' => 'National Day', 'date' => '2027-08-31'])
            ->assertSessionHasErrors('date');
        $this->assertSame(1, PublicHoliday::where('name', 'National Day')->count());

        // Saving a holiday as it already is, is not a duplicate of itself.
        $this->as($this->hr)->post(route('holiday.update', $other), ['name' => 'Malaysia Day', 'date' => '2027-09-16'])
            ->assertSessionHasNoErrors();
    }

    public function test_the_same_checks_as_adding_apply(): void
    {
        $h = $this->holiday('Labour Day', '2027-05-01');

        $this->as($this->hr)->post(route('holiday.update', $h), ['name' => '', 'date' => 'not a date'])
            ->assertSessionHasErrors(['name', 'date']);
        $this->assertSame('Labour Day', $h->refresh()->name);
    }

    public function test_staff_cannot_edit_a_holiday(): void
    {
        $h = $this->holiday('Labour Day', '2027-05-01');

        $this->as($this->user('employee', 'worker@example.com'))
            ->post(route('holiday.update', $h), ['name' => 'Free Day', 'date' => '2027-05-02'])
            ->assertForbidden();
        $this->assertSame('Labour Day', $h->refresh()->name);
    }

    public function test_another_workspace_holiday_is_not_found(): void
    {
        $h = $this->holiday('Labour Day', '2027-05-01');
        $rival = Tenant::create(['slug' => 'rival', 'name' => 'Rival', 'initials' => 'RV']);

        $this->as($this->user('hr', 'rival@example.com', $rival), $rival)
            ->post(route('holiday.update', $h), ['name' => 'Hijacked', 'date' => '2027-05-02'])
            ->assertNotFound();
        $this->assertSame('Labour Day', $h->refresh()->name);
    }

    public function test_the_list_shows_the_day_in_both_languages_grouped_by_year(): void
    {
        $this->holiday("New Year's Day", '2027-01-01');
        $this->holiday('Labour Day', '2027-05-01');
        $this->holiday('Christmas Day', '2026-12-25');
        $this->holiday('National Day', '2025-08-31');

        $page = $this->as($this->hr)->get('/app/leave-setup?tab=holidays')->assertOk();

        $page->assertSee('Friday, 1 Jan 2027')->assertSee('Jumaat, 1 Jan 2027')
            ->assertSee('Saturday, 1 May 2027')->assertSee('Sabtu, 1 Mei 2027')
            // 1 May 2027 is a Saturday: marked; 1 Jan 2027 (Friday) is not.
            ->assertSee('Hujung minggu')
            ->assertSee('2 holidays · 2 still to come')->assertSee('2 cuti umum · 2 akan datang')
            ->assertSee('1 cuti umum', false);

        // This year first, then next year, then the past (closed).
        $html = $page->getContent();
        $this->assertTrue(strpos($html, '>2026</h3>') < strpos($html, '>2027</h3>'));
        $this->assertTrue(strpos($html, '>2027</h3>') < strpos($html, '>2025</h3>'));
        // Saturday 1 May 2027 and Sunday 31 Aug 2025 only.
        $this->assertSame(2, substr_count($html, 'Weekend</span>'));
    }
}
