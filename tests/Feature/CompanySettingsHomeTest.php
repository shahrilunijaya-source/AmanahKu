<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CompanySetupProgress;
use App\Models\Employee;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureManager;
use App\Support\SettingsHome;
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
        CompanySetupProgress::withoutGlobalScopes()->updateOrCreate(['tenant_id' => $this->tenant->id], ['steps' => [], 'completed_at' => now()->subMonth()]);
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

    // ── Step 2: /app/setup becomes Settings ───────────────────────────────────

    /** Payroll, claims, leave and the profile test on, so every one of the 37 rows applies. */
    private function allModulesOn(): void
    {
        foreach (['module.payroll', 'module.claims', 'module.leave', 'module.profiletest'] as $module) {
            app(FeatureManager::class)->setTenant($this->tenant, $module, true);
        }
    }

    /** @return list<string> the row ids listed on the page, in page order. */
    private function rowsOn(string $html): array
    {
        preg_match_all('/data-row="([a-z]+)"/', $html, $m);

        return $m[1];
    }

    public function test_a_finished_company_lands_on_settings_with_every_row(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $hr = $this->member('hr');

        $html = $this->as($hr)->get('/app/setup')->assertOk()->getContent();

        $this->assertStringContainsString('data-settings-home', $html);
        $this->assertStringContainsString('<h1 x-text="t[$store.ui.lang] ?? t.en">Settings</h1>', $html);
        $this->assertCount(37, $this->rowsOn($html));
        $this->assertSame(array_keys(SettingsHome::ROWS), $this->sortedLikeCatalogue($this->rowsOn($html)));
        $this->assertStringContainsString('EPF, SOCSO, EIS and PCB rates follow the official schedules.', $html);
        // No progress counts and no Mark done on Settings.
        $this->assertStringNotContainsString('Mark done', $html);
        $this->assertStringNotContainsString('steps done', $html);
    }

    /** @param list<string> $ids */
    private function sortedLikeCatalogue(array $ids): array
    {
        $order = array_flip(array_keys(SettingsHome::ROWS));
        usort($ids, fn ($a, $b) => $order[$a] <=> $order[$b]);

        return $ids;
    }

    public function test_the_sidebar_row_is_called_settings_only_after_setup_is_finished(): void
    {
        $hr = $this->member('hr');
        $nav = fn () => collect($this->as($hr)->get('/app/dash')->viewData('nav'))->firstWhere('id', 'setup');

        $this->assertSame(['Company Setup', 'Persediaan Syarikat'], [$nav()['label'], $nav()['label_ms']]);
        $this->finishSetup();
        $this->assertSame(['Settings', 'Tetapan'], [$nav()['label'], $nav()['label_ms']]);
    }

    public function test_payroll_rows_are_for_hr_and_directors_only_and_only_with_payroll_on(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $pay = ['statutory', 'payctl', 'journal'];

        foreach (['hr' => 37, 'director' => 37, 'management' => 34] as $role => $count) {
            $html = $this->as($this->member($role))->get('/app/setup')->assertOk()->getContent();
            $rows = $this->rowsOn($html);
            $this->assertCount($count, $rows, $role);
            $this->assertSame($count === 37, array_intersect($pay, $rows) === $pay, $role);
            $this->assertSame($count === 37, str_contains($html, 'EPF, SOCSO, EIS and PCB rates'), $role);
        }

        app(FeatureManager::class)->setTenant($this->tenant, 'module.payroll', false);
        $rows = $this->rowsOn($this->as(User::where('email', 'hr@example.com')->first())->get('/app/setup')->getContent());
        $this->assertCount(34, $rows);
        $this->assertSame([], array_intersect($pay, $rows));
    }

    public function test_rows_of_a_module_that_is_off_are_not_listed(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        app(FeatureManager::class)->setTenant($this->tenant, 'module.claims', false);

        $rows = $this->rowsOn($this->as($this->member('hr'))->get('/app/setup')->getContent());

        $this->assertSame([], array_intersect(['cutoff', 'medcap', 'medrec', 'mile'], $rows));
        $this->assertCount(33, $rows);
    }

    public function test_staff_and_managers_get_a_403_with_words_and_a_way_out(): void
    {
        $this->finishSetup();

        foreach (['employee', 'manager'] as $role) {
            $this->as($this->member($role))->get('/app/setup')->assertForbidden()
                ->assertSee('data-settings-denied', false)
                ->assertSee('You do not have permission to open Settings')
                ->assertDontSee('data-settings-home', false);
        }
    }

    public function test_an_unfinished_company_keeps_the_steps_with_all_settings_one_click_away(): void
    {
        $this->allModulesOn();
        $hr = $this->member('hr');

        $this->as($hr)->get('/app/setup')->assertOk()->assertDontSee('data-settings-home', false)->assertSee('Mark done');
        $this->assertCount(37, $this->rowsOn($this->as($hr)->get('/app/setup?view=settings')->assertOk()->getContent()));
    }

    public function test_a_finished_company_can_open_the_steps_again(): void
    {
        $this->finishSetup();

        $this->as($this->member('hr'))->get('/app/setup?view=steps')->assertOk()
            ->assertDontSee('data-settings-home', false)
            ->assertSee('Mark done');
    }

    public function test_every_row_opens_its_screen_with_the_way_back(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $hr = $this->member('hr');

        foreach (array_keys(SettingsHome::ROWS) as $id) {
            $url = SettingsHome::url($id);
            $this->assertStringContainsString('from_settings='.$id, $url);
            $this->as($hr)->get($url)->assertOk()->assertSee('data-settings-back', false);
        }
    }

    public function test_rows_open_the_same_place_as_today(): void
    {
        $expected = [
            'profile' => '/app/settings?section=profile', 'statutory' => '/app/settings?section=statutory', 'features' => '/app/settings?section=features',
            'security' => '/app/settings?section=features#sign-in-security', 'workweek' => '/app/settings?section=work_week',
            'special' => '/app/settings?section=work_week#special-days', 'holidays' => '/app/leave-setup?tab=holidays',
            'approval' => '/app/settings?section=approvals', 'manday' => '/app/position?tab=rates', 'ltypes' => '/app/leave-setup',
            'lbal' => '/app/leave-setup?tab=balances', 'lrep' => '/app/leave-setup?tab=replacement', 'late' => '/app/attendance-admin',
            'wfh' => '/app/attendance-admin?tab=wfh', 'sites' => '/app/attendance-admin?tab=sites', 'arr' => '/app/attendance-admin?tab=arr',
            'inc' => '/app/attendance-admin', 'ts' => '/app/timesheet-setup', 'cutoff' => '/app/claims-settings', 'medcap' => '/app/claims-settings',
            'medrec' => '/app/claims-settings', 'mile' => '/app/claims-settings', 'payctl' => '/app/settings?section=features#payroll-controls',
            'journal' => '/app/settings?section=profile#payroll-journal', 'branch' => '/app/settings?section=branches',
            'dept' => '/app/settings?section=departments', 'level' => '/app/settings?section=staff-levels',
            'etype' => '/app/settings?section=employment-types', 'pos' => '/app/position?tab=bands', 'roles' => '/app/roles',
            'load' => '/app/staff-load', 'greet' => '/app/settings?section=greetings', 'eggs' => '/app/settings?section=eggs',
            'react' => '/app/settings?section=reactions', 'meet' => '/app/management-meeting', 'recur' => '/app/recurring',
            'ptest' => '/app/profile-test-admin',
        ];
        $this->assertSame(array_keys($expected), array_keys(SettingsHome::ROWS));

        foreach ($expected as $id => $place) {
            $url = SettingsHome::url($id);
            $withoutKey = preg_replace('/[?&]from_settings='.$id.'/', '', $url);
            $withoutKey = preg_replace('/^([^?]*)&/', '$1?', $withoutKey);
            $this->assertSame(url($place), $withoutKey, $id);
        }
    }

    public function test_saving_a_setting_opened_from_settings_brings_hr_back_to_that_row(): void
    {
        $this->finishSetup();
        $hr = $this->member('hr');
        $from = url('/app/settings?section=approvals&from_settings=approval');

        $this->as($hr)->from($from)->post(route('admin.approval-escalation.update'), ['approval_escalation_days' => 5])
            ->assertRedirect(url('/app/setup').'#set-approval');
        $this->assertSame(5, (int) $this->tenant->fresh()->approval_escalation_days);

        // Opened another way: back to the page, as before.
        $this->as($hr)->from(url('/app/settings?section=approvals'))->post(route('admin.approval-escalation.update'), ['approval_escalation_days' => 4])
            ->assertRedirect(url('/app/settings?section=approvals'));

        // A failed save stays on the page so the message is seen.
        $this->as($hr)->from($from)->post(route('admin.approval-escalation.update'), ['approval_escalation_days' => 999])
            ->assertRedirect($from);
    }

    public function test_list_screens_keep_hr_on_the_screen_with_the_way_back(): void
    {
        $this->finishSetup();
        $from = url('/app/settings?section=departments&from_settings=dept');

        $this->as($this->member('hr'))->from($from)->post(route('admin.departments.store'), ['name' => 'Finance'])
            ->assertRedirect($from);
    }
}
