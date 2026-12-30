<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CompanySetupProgress;
use App\Models\Employee;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Company Settings home (amanahku-notes/company-settings/DESIGN.md, approved by Adri on
 * 30 Dec 2026): /app/setup becomes Settings once setup is finished, every row opens the
 * screen that holds the setting today, and those screens show the way back.
 */
class CompanySettingsHomeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 30)->setTime(10, 0));
        $this->tenant = Tenant::create(['slug' => 'maju', 'name' => 'Maju Jaya', 'initials' => 'MJ']);
    }

    /** A member of the tenant with the given role and an employee record. */
    private function member(string $role): User
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => ucfirst($role), 'status' => 'active', 'workload' => 'green', 'initials' => 'XX', 'avatar_color' => '#000', 'joined_at' => '2026-01-01']);

        return $user;
    }

    private function as(User $user): self
    {
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    private function finishSetup(): void
    {
        CompanySetupProgress::create(['tenant_id' => $this->tenant->id, 'steps' => [], 'completed_at' => now()->subMonth()]);
    }

    // ── Step 1: the way back and the next-year holiday reminder ────────────────

    public function test_a_screen_opened_from_a_settings_row_shows_the_way_back_to_that_row(): void
    {
        $this->finishSetup();
        $hr = $this->member('hr');

        $html = $this->as($hr)->get('/app/leave-setup?tab=holidays&from_settings=holidays')->assertOk()->getContent();

        $this->assertStringContainsString('data-settings-back', $html);
        $this->assertStringContainsString('Settings · Working time and public holidays', $html);
        $this->assertStringContainsString('Tetapan · Waktu kerja \u0026 cuti umum', $html);
        $this->assertStringContainsString('href="'.url('/app/setup').'#set-holidays"', $html);
    }

    public function test_before_setup_is_finished_the_way_back_goes_to_the_all_settings_side(): void
    {
        $hr = $this->member('hr');

        $this->as($hr)->get('/app/settings?section=profile&from_settings=profile')->assertOk()
            ->assertSee('href="'.url('/app/setup?view=settings').'#set-profile"', false)
            ->assertSee('Settings · Company');
    }

    public function test_no_way_back_without_or_with_an_unknown_settings_row(): void
    {
        $hr = $this->member('hr');

        $this->as($hr)->get('/app/settings?section=profile')->assertOk()->assertDontSee('data-settings-back', false);
        $this->as($hr)->get('/app/settings?section=profile&from_settings=nope')->assertOk()->assertDontSee('data-settings-back', false);
        // The embedded frames inside the setup page never show it.
        $this->as($hr)->get('/app/settings?section=profile&from_settings=profile&embed=1')->assertOk()->assertDontSee('data-settings-back', false);
    }

    public function test_management_sees_the_way_back_and_staff_still_cannot_open_the_screen(): void
    {
        $this->as($this->member('management'))->get('/app/timesheet-setup?from_settings=ts')->assertOk()
            ->assertSee('Settings · Attendance and timesheet');
        $this->as($this->member('employee'))->get('/app/timesheet-setup?from_settings=ts')->assertForbidden();
        $this->as($this->member('manager'))->get('/app/timesheet-setup?from_settings=ts')->assertForbidden();
    }

    public function test_holiday_tab_reminds_from_october_while_next_year_has_no_holiday(): void
    {
        $hr = $this->member('hr');
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Christmas Day', 'date' => '2026-12-25']);

        $this->as($hr)->get('/app/leave-setup?tab=holidays')->assertOk()
            ->assertSee('data-holiday-reminder', false)
            ->assertSee('2027 has no public holidays yet.');

        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2027-01-01']);
        $this->as($hr)->get('/app/leave-setup?tab=holidays')->assertOk()->assertDontSee('data-holiday-reminder', false);
    }

    public function test_no_holiday_reminder_before_october(): void
    {
        $this->travelTo(now()->setDate(2026, 9, 30));

        $this->as($this->member('hr'))->get('/app/leave-setup?tab=holidays')->assertOk()->assertDontSee('data-holiday-reminder', false);
    }

    // ── Step 1b: the exact spot ────────────────────────────────────────────────

    public function test_attendance_setup_and_positions_open_the_tab_named_in_the_link(): void
    {
        $hr = $this->member('hr');

        $html = $this->as($hr)->get('/app/attendance-admin?tab=wfh')->assertOk()->getContent();
        $this->assertStringContainsString("tab: 'wfh' ?? (", $html);
        // Without a tab (or with a made-up one) the browser's remembered tab still decides.
        $this->assertStringContainsString('tab: null ?? (', $this->as($hr)->get('/app/attendance-admin')->getContent());
        $this->assertStringContainsString('tab: null ?? (', $this->as($hr)->get('/app/attendance-admin?tab=x')->getContent());

        $this->assertStringContainsString("tab: 'assign',", $this->as($hr)->get('/app/position?tab=assign')->assertOk()->getContent());
        // No band yet: the screen's own default stays.
        $this->assertStringContainsString("tab: 'bands',", $this->as($hr)->get('/app/position')->getContent());
    }

    public function test_settings_inside_a_bigger_card_have_an_anchor_to_land_on(): void
    {
        $hr = $this->member('hr');

        $this->as($hr)->get('/app/settings?section=features')->assertOk()
            ->assertSee('id="sign-in-security"', false)
            ->assertSee('id="payroll-controls"', false);
        $this->as($hr)->get('/app/settings?section=profile')->assertOk()
            ->assertSee('id="payroll-journal"', false)
            ->assertSee("location.hash === '#payroll-journal'", false);
        $this->as($hr)->get('/app/settings?section=work_week')->assertOk()->assertSee('id="special-days"', false);
    }
}
