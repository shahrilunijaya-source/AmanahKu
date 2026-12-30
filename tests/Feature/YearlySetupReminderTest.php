<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkDayRule;
use App\Services\FeatureManager;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** From 1 November HR is told once about next year's missing holidays, special days and a medical claim last date that does not cover next year. */
class YearlySetupReminderTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'initials' => 'AL']);
        app(CurrentTenant::class)->set($this->tenant);

        $this->hr = User::create(['name' => 'HR', 'email' => 'hr@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $this->staff->tenants()->attach($this->tenant->id, ['role' => 'employee']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    /** @return list<string> */
    private function bells(User $user): array
    {
        return AppNotification::withoutGlobalScopes()->where('user_id', $user->id)->orderBy('id')->pluck('dedupe_key')->all();
    }

    private function remind(string $date): void
    {
        Carbon::setTestNow($date.' 08:00');
        $this->artisan('hr:yearly-setup-reminder')->assertSuccessful();
    }

    public function test_nothing_is_sent_before_november(): void
    {
        $this->remind('2027-10-31');

        $this->assertSame([], $this->bells($this->hr));
    }

    public function test_missing_holidays_bell_hr_once_and_never_staff(): void
    {
        $this->remind('2027-11-01');
        $this->remind('2027-11-02');

        $this->assertSame(["yearly-setup-holidays-{$this->tenant->id}-2028"], $this->bells($this->hr));
        $this->assertSame([], $this->bells($this->staff));

        $bell = AppNotification::withoutGlobalScopes()->where('user_id', $this->hr->id)->sole();
        $this->assertStringContainsString('2028', $bell->title);
        $this->assertStringContainsString('Cuti umum', $bell->title);
        $this->assertStringContainsString('tab=holidays', $bell->url);
    }

    public function test_no_bell_once_next_year_is_set_up(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2028-01-01']);

        $this->remind('2027-12-01');

        $this->assertSame([], $this->bells($this->hr));
    }

    public function test_special_days_only_when_this_year_had_monthly_ones(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2028-01-01']);
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id, 'month' => '2027-03']);

        $this->remind('2027-11-01');
        $this->assertSame(["yearly-setup-special-days-{$this->tenant->id}-2028"], $this->bells($this->hr));

        // A rule for next year clears the gap; an every-month rule never raises it.
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id, 'month' => '2028-03']);
        AppNotification::withoutGlobalScopes()->delete();
        $this->remind('2027-11-02');
        $this->assertSame([], $this->bells($this->hr));
    }

    public function test_every_month_rule_needs_no_reminder(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2028-01-01']);
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id]);
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id, 'month' => '2027-03']);

        $this->remind('2027-11-01');

        $this->assertSame([], $this->bells($this->hr));
    }

    public function test_passed_medical_last_date_bells_once(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2028-01-01']);
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', '2027-10-31');

        $this->remind('2027-11-01');
        $this->remind('2027-11-15');

        $this->assertSame(["yearly-setup-medical-date-{$this->tenant->id}-2028"], $this->bells($this->hr));
        $this->assertStringContainsString('31/10/2027', AppNotification::withoutGlobalScopes()->sole()->body);
        $this->assertStringContainsString('do not cover 2028', AppNotification::withoutGlobalScopes()->sole()->title);
    }

    public function test_medical_last_date_covering_next_year_is_fine(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2028-01-01']);
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', '2028-12-31');

        $this->remind('2027-11-01');

        $this->assertSame([], $this->bells($this->hr));
    }

    public function test_medical_ending_31_december_this_year_is_reminded_once(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2028-01-01']);
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', '2027-12-31');

        $this->remind('2027-11-01');
        $this->remind('2027-12-15');

        $this->assertSame(["yearly-setup-medical-date-{$this->tenant->id}-2028"], $this->bells($this->hr));
    }

    public function test_every_month_rule_on_another_weekday_does_not_hide_missing_saturdays(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2028-01-01']);
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id, 'weekday' => 1]);
        WorkDayRule::factory()->create(['tenant_id' => $this->tenant->id, 'weekday' => 6, 'month' => '2027-03']);

        $this->remind('2027-11-01');

        $this->assertSame(["yearly-setup-special-days-{$this->tenant->id}-2028"], $this->bells($this->hr));
    }

    public function test_medical_ended_earlier_is_reminded_once_each_year(): void
    {
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2028-01-01']);
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2029-01-01']);
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', '2026-12-31');

        $this->remind('2027-11-01');
        $this->remind('2027-11-20');
        $this->remind('2028-11-01');

        $this->assertSame([
            "yearly-setup-medical-date-{$this->tenant->id}-2028",
            "yearly-setup-medical-date-{$this->tenant->id}-2029",
        ], $this->bells($this->hr));
    }
}
