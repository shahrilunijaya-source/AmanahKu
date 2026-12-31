<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\SetupController;
use App\Models\AttendanceIncident;
use App\Models\Branch;
use App\Models\CompanySetupProgress;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GreetingLine;
use App\Models\LeaveType;
use App\Models\Position;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\TimesheetCategory;
use App\Models\User;
use App\Models\WorkDayRule;
use App\Services\FeatureManager;
use App\Services\Payroll\AccountingJournal;
use App\Support\SettingsHome;
use App\Support\SettingsValues;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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

    public function test_holiday_tab_reminds_from_november_while_next_year_has_no_holiday(): void
    {
        $hr = $this->member('hr');
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Christmas Day', 'date' => '2026-12-25']);

        $this->as($hr)->get('/app/leave-setup?tab=holidays')->assertOk()
            ->assertSee('data-holiday-reminder', false)
            ->assertSee('2027 has no public holidays yet.');

        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'New Year', 'date' => '2027-01-01']);
        $this->as($hr)->get('/app/leave-setup?tab=holidays')->assertOk()->assertDontSee('data-holiday-reminder', false);
    }

    public function test_no_holiday_reminder_before_november(): void
    {
        // Same start as the HR bell on feat/small-improvements-2027.
        $this->travelTo(now()->setDate(2026, 10, 31));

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
            ->assertSee('data-step', false)
            ->assertSee('Settings · Setup guide')
            // Says when it was finished and what is still open, never a bare "setup finished".
            ->assertSee('setup finished on 30 Nov 2026, ')
            ->assertSee('still open')
            ->assertSee('Back to Settings')
            // Setup is finished: no Finish button and no switch; optional steps keep Mark done.
            ->assertDontSee('data-finish x-text', false)
            ->assertSee('Mark done')
            ->assertSee('name="step" value="modules"', false)
            ->assertDontSee('<nav class="uj-sh-seg"', false);
    }

    public function test_an_optional_step_can_be_ticked_from_the_reopened_guide(): void
    {
        $this->finishSetup();
        $hr = $this->member('hr');

        $this->as($hr)->from('/app/setup?view=steps')->post('/app/setup/step', ['step' => 'modules'])
            ->assertRedirect('/app/setup?view=steps')
            ->assertSessionHas('ok', ['en' => 'Setup updated.', 'ms' => 'Persediaan dikemas kini.']);
        $this->assertSame(['modules'], CompanySetupProgress::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->value('steps'));

        // Auto steps follow the data, as before: no hand toggle.
        $this->as($hr)->from('/app/setup?view=steps')->post('/app/setup/step', ['step' => 'branches']);
        $this->assertSame(['modules'], CompanySetupProgress::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->value('steps'));
        $this->as($this->member('employee'))->post('/app/setup/step', ['step' => 'acl'])->assertForbidden();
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

    // ── Step 3: the real current value on every row ───────────────────────────

    /** @return array<string, array<string, mixed>> the values Settings shows for every row, as HR. */
    private function values(): array
    {
        $this->as(User::where('email', 'hr@example.com')->first() ?? $this->member('hr'));
        $html = $this->get('/app/setup')->assertOk();

        return $html->viewData('settingsValues');
    }

    public function test_every_row_shows_the_value_saved_today(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $hr = $this->member('hr');
        $t = $this->tenant;
        $t->update(['approval_escalation_days' => 3, 'late_grace_minutes' => 15, 'work_days' => [1, 2, 3, 4, 5],
            'wfh_work_start' => '09:00', 'wfh_work_end' => '18:00', 'wfh_min_hours' => 8,
            'epf_employer_no' => '123', 'employer_tin' => 'E1', 'journal_accounts' => ['salaries' => '5000']]);
        $features = app(FeatureManager::class);
        $features->setTenant($t, 'claims.cutoff_day', 20);
        $features->setTenant($t, 'claims.medical_cap', 750);
        $features->setTenant($t, 'claims.medical_last_date', '2027-01-31');
        $features->setTenant($t, 'claims.mileage_rate_car', 0.7);
        $features->setTenant($t, 'security.passkey', 'off');
        $features->setTenant($t, 'payroll.four_eyes', true);
        $features->setTenant($t, 'payroll.hrdf', '1');
        foreach (['KL', 'Seremban'] as $name) {
            Branch::create(['tenant_id' => $t->id, 'name' => $name]);
        }
        Department::create(['tenant_id' => $t->id, 'name' => 'Ops']);
        LeaveType::create(['tenant_id' => $t->id, 'name' => 'Annual', 'entitlement' => 14, 'max_carry_forward' => 7]);
        LeaveType::create(['tenant_id' => $t->id, 'name' => 'Medical', 'entitlement' => 14]);
        TimesheetCategory::create(['tenant_id' => $t->id, 'name' => 'Project', 'requires_project' => false]);
        // One working Saturday a month, 10:00 to 14:00.
        WorkDayRule::factory()->create(['tenant_id' => $t->id, 'start_time' => '10:00', 'end_time' => '14:00']);
        PublicHoliday::create(['tenant_id' => $t->id, 'name' => 'Christmas Day', 'date' => '2026-12-25']);
        PublicHoliday::create(['tenant_id' => $t->id, 'name' => 'New Year', 'date' => '2027-01-01']);
        PublicHoliday::create(['tenant_id' => $t->id, 'name' => 'Labour Day', 'date' => '2027-05-01']);
        GreetingLine::create(['tenant_id' => $t->id, 'text_en' => 'Hi', 'text_ms' => 'Hai', 'trigger' => 'month_start', 'bucket' => 'situation']);

        $v = $this->values();
        $en = fn (string $id) => $v[$id]['en'];

        $this->assertSame('Maju Jaya', $en('profile'));
        $this->assertSame('Incomplete: SOCSO code, HRD Corp number', $en('statutory'));
        $this->assertSame('Belum lengkap: kod PERKESO, No. HRD Corp', $v['statutory']['ms']);
        $this->assertTrue($v['statutory']['warn']);
        $this->assertSame('Payroll cannot start', $v['statutory']['en2']);
        $this->assertSame('2FA: optional · Passkey: off', $en('security'));
        $this->assertSame('2FA: tidak wajib · Passkey: tidak aktif', $v['security']['ms']);
        $this->assertSame('Monday to Friday', $en('workweek'));
        $this->assertSame('Isnin hingga Jumaat', $v['workweek']['ms']);
        $this->assertSame('12 Saturdays in 2027', $en('special'));
        $this->assertSame('2026: 1 · 2027: 2', $en('holidays'));
        $this->assertSame('3 days', $en('approval'));
        $this->assertSame('2 types', $en('ltypes'));
        $this->assertSame('15 minutes', $en('late'));
        $this->assertSame('09:00 to 18:00 · at least 8 hours', $en('wfh'));
        $this->assertSame('1 category', $en('ts'));
        $this->assertSame('Day 20', $en('cutoff'));
        $this->assertSame('Hari ke-20', $v['cutoff']['ms']);
        $this->assertSame('RM 750 a year', $en('medcap'));
        $this->assertSame('Receipts after 31 Jan 2027 go to the medical panel', $en('medrec'));
        $this->assertSame('Car RM 0.70 · Motorcycle RM 0.30', $en('mile'));
        $this->assertSame('Approval on · Levy 1%', $en('payctl'));
        $this->assertSame('1 of '.count(AccountingJournal::LINES).' filled', $en('journal'));
        $this->assertSame('2 branches', $en('branch'));
        $this->assertSame('1 department', $en('dept'));
        $this->assertSame('1 member', $en('roles'));
        $this->assertSame('1 suggestion waiting', $en('greet'));
        $this->assertSame('No active period', $en('inc'));
        $this->assertSame('No import yet', $en('load'));
        $this->assertSame('Friday, 5:00 pm', $en('meet'));
        $this->assertSame('Jumaat, 5:00 petang', $v['meet']['ms']);
        $this->assertCount(37, $v);
        foreach ($v as $id => $value) {
            $this->assertNotSame('–', $value['en'], $id.' could not be read');
        }
    }

    public function test_the_values_are_on_the_page_in_both_languages(): void
    {
        $this->finishSetup();
        $this->tenant->update(['late_grace_minutes' => 25]);

        $this->as($this->member('hr'))->get('/app/setup')->assertOk()
            ->assertSee("'25 minutes'", false)
            ->assertSee("'25 minit'", false);
    }

    public function test_a_company_with_nothing_set_reads_honestly(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $this->tenant->update(['approval_escalation_days' => null]);
        $v = $this->values();

        $this->assertSame('Incomplete: EPF number, SOCSO code and 1 more', $v['statutory']['en']);
        $this->assertSame('Off', $v['approval']['en']);
        $this->assertSame('Not set', $v['wfh']['en']);
        $this->assertSame('No working Saturdays in 2027', $v['special']['en']);
        $this->assertSame('No end date', $v['medrec']['en']);
        // From 1 November an empty next year is the amber "needs action" state.
        $this->assertSame('2026: 0 · 2027: none yet', $v['holidays']['en']);
        $this->assertSame('2026: 0 · 2027: belum ada', $v['holidays']['ms']);
        $this->assertTrue($v['holidays']['warn']);
    }

    public function test_settings_values_load_in_five_queries(): void
    {
        $this->allModulesOn();
        $this->member('hr');
        app(CurrentTenant::class)->set($this->tenant);
        $features = app(FeatureManager::class);
        $features->value($this->tenant, 'security.2fa'); // the page has the feature values already (nav, layout)

        DB::flushQueryLog();
        DB::enableQueryLog();
        $reader = app(SettingsValues::class);
        $values = $reader->for($this->tenant, array_keys(SettingsHome::ROWS));
        $valueQueries = count(DB::getQueryLog());
        $reader->yearly($this->tenant);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(37, $values);
        // One SELECT of sub-selects for every count, the work-day rules, the meeting settings.
        $this->assertSame(3, $valueQueries);
        // The yearly strip reuses those counts: + the leave types that carry forward, and the
        // Saturday rule when there are working Saturdays to describe (none here).
        $this->assertSame(4, $queries);
    }

    public function test_required_two_factor_and_an_active_incident_read_as_such(): void
    {
        app(CurrentTenant::class)->set($this->tenant);
        app(FeatureManager::class)->setTenant($this->tenant, 'security.2fa', 'required');
        AttendanceIncident::create(['tenant_id' => $this->tenant->id, 'starts_at' => '2026-12-30 08:00', 'ends_at' => '2026-12-30 18:00', 'note' => 'Clock server down']);

        $v = app(SettingsValues::class)->for($this->tenant, ['security', 'inc']);

        $this->assertSame('2FA: required · Passkey: optional', $v['security']['en']);
        $this->assertSame('2FA: wajib · Passkey: pilihan', $v['security']['ms']);
        $this->assertSame('Active until 30 Dec, 18:00', $v['inc']['en']);
        $this->assertSame('Aktif hingga 30 Dis, 18:00', $v['inc']['ms']);
    }

    // ── Step 4: the "Every year" strip ────────────────────────────────────────

    /** @return array<string, array<string, mixed>> the yearly cards on the page, by key. */
    private function yearly(): array
    {
        return collect($this->as(User::where('email', 'hr@example.com')->first() ?? $this->member('hr'))
            ->get('/app/setup')->assertOk()->viewData('settingsYearly'))->keyBy('key')->all();
    }

    public function test_every_year_strip_says_what_the_data_says(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $t = $this->tenant;
        app(FeatureManager::class)->setTenant($t, 'claims.medical_last_date', '2027-01-31');
        WorkDayRule::factory()->create(['tenant_id' => $t->id, 'start_time' => '10:00', 'end_time' => '14:00']);
        LeaveType::create(['tenant_id' => $t->id, 'name' => 'Annual', 'entitlement' => 14, 'max_carry_forward' => 7]);
        LeaveType::create(['tenant_id' => $t->id, 'name' => 'Medical', 'entitlement' => 14]);
        PublicHoliday::create(['tenant_id' => $t->id, 'name' => 'New Year', 'date' => '2027-01-01']);
        PublicHoliday::create(['tenant_id' => $t->id, 'name' => 'Labour Day', 'date' => '2027-05-01']);

        $cards = $this->yearly();

        $this->assertSame(['holidays', 'saturdays', 'leave', 'claims'], array_keys($cards));
        $this->assertFalse($cards['holidays']['act']);
        $this->assertSame(['2027 holidays are in', 'Cuti umum 2027 sudah ada'], $cards['holidays']['title']);
        $this->assertSame('2027 has 2 public holidays. Check the list before 1 January.', $cards['holidays']['text'][0]);
        $this->assertSame(['2027 has 12 working Saturdays, one a month, 10:00 to 14:00.', '2027 ada 12 Sabtu bekerja, satu sebulan, 10:00 hingga 14:00.'], $cards['saturdays']['text']);
        $this->assertSame('The leave year is the calendar year. Annual carries forward up to 7 days. The other type carries none.', $cards['leave']['text'][0]);
        $this->assertSame('Tahun cuti ialah tahun kalendar. Annual dibawa ke hadapan sehingga 7 hari. 1 jenis lain tidak dibawa.', $cards['leave']['text'][1]);
        $this->assertSame(['RM 500 for each person this year. Receipts after 31 Jan 2027 go to the medical panel.', 'RM 500 bagi setiap orang tahun ini. Resit selepas 31 Jan 2027 guna panel perubatan.'], $cards['claims']['text']);
        $this->assertSame('special', $cards['saturdays']['row']);
    }

    public function test_from_november_missing_next_year_holidays_turn_the_first_card_amber(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'Christmas Day', 'date' => '2026-12-25']);

        $html = $this->as($this->member('hr'))->get('/app/setup')->assertOk();
        $card = collect($html->viewData('settingsYearly'))->firstWhere('key', 'holidays');

        $this->assertTrue($card['act']);
        $this->assertSame(['Add 2027 holidays', 'Tambah cuti umum 2027'], $card['title']);
        $this->assertSame('2026 has 1 holiday. 2027 has none yet. Add them before 1 January.', $card['text'][0]);
        $html->assertSee('Needs action')->assertSee('uj-btn-primary uj-sh-btn', false);
    }

    public function test_before_november_the_strip_looks_at_this_year(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 15));
        $this->finishSetup();
        PublicHoliday::create(['tenant_id' => $this->tenant->id, 'name' => 'National Day', 'date' => '2026-08-31']);

        $card = $this->yearly()['holidays'];

        $this->assertFalse($card['act']);
        $this->assertSame('2026 has 1 public holiday.', $card['text'][0]);
    }

    public function test_cards_of_a_module_that_is_off_are_left_out(): void
    {
        $this->finishSetup();
        app(FeatureManager::class)->setTenant($this->tenant, 'module.claims', false);

        // Claims Settings is off with the claims module; Leave Setup has no module gate.
        $this->assertSame(['holidays', 'saturdays', 'leave'], array_keys($this->yearly()));
    }

    // ── Step 5: search, the setup switch and the finish rule ───────────────────

    /** The 6 required steps (branches, departments, positions, staff, branch pin, leave types). */
    private function doRequiredSteps(): void
    {
        $dept = Department::create(['tenant_id' => $this->tenant->id, 'name' => 'IT']);
        Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'HQ'])->forceFill(['latitude' => 3.1, 'longitude' => 101.6])->save();
        Position::create(['tenant_id' => $this->tenant->id, 'department_id' => $dept->id, 'title' => 'Developer', 'max_salary' => 5000]);
        LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual', 'entitlement' => 14]);
    }

    public function test_finish_is_refused_until_the_6_required_steps_are_done(): void
    {
        $hr = $this->member('hr');
        $this->member('employee');

        $this->as($hr)->get('/app/setup')->assertOk()
            ->assertDontSee('data-finish x-text', false)
            ->assertSee('required steps left');

        $this->as($hr)->post('/app/setup/finish')->assertSessionHas('error');
        $this->assertNull(CompanySetupProgress::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->value('completed_at'));
    }

    public function test_finish_works_once_the_6_required_steps_are_done_and_lands_on_settings(): void
    {
        $hr = $this->member('hr');
        $this->member('employee');
        $this->doRequiredSteps();

        // Optional steps are still open: finishing is allowed anyway.
        $this->as($hr)->get('/app/setup')->assertOk()
            ->assertSee('data-finish x-text', false)
            ->assertSee('6 of 6 required to launch');

        $this->as($hr)->post('/app/setup/finish')->assertRedirect('/app/setup')
            ->assertSessionHas('ok', ['en' => 'Setup complete — your workspace is ready.', 'ms' => 'Persediaan selesai — ruang kerja anda sudah sedia.']);
        $this->assertNotNull(CompanySetupProgress::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->value('completed_at'));

        $this->as($hr)->get('/app/setup')->assertOk()->assertSee('data-settings-home', false);
    }

    public function test_staff_cannot_finish_setup(): void
    {
        $this->member('hr');
        $this->member('employee');
        $this->doRequiredSteps();

        $this->as($this->member('manager'))->post('/app/setup/finish')->assertForbidden();
        $this->assertNull(CompanySetupProgress::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->value('completed_at'));
    }

    public function test_the_unfinished_page_has_the_switch_and_counts_steps_like_the_guide(): void
    {
        $hr = $this->member('hr');
        $this->as($hr)->get('/app/setup');
        $c = app(SetupController::class)->compute();

        $this->as($hr)->get('/app/setup')->assertOk()
            ->assertSee('<nav class="uj-sh-seg"', false)
            ->assertSee('Setup steps')
            ->assertSee('All settings')
            ->assertSee($c['done'].' of '.$c['total'].' steps done')
            // The old 9-chip settings card and the launch box are gone.
            ->assertDontSee('company-settings-card', false);

        $this->as($hr)->get('/app/setup?view=settings')->assertOk()
            ->assertSee('<nav class="uj-sh-seg"', false)
            ->assertSee('Setup not finished: '.$c['done'].' of '.$c['total'].' steps done')
            ->assertDontSee('data-open-guide', false);
    }

    public function test_settings_has_search_a_no_result_card_and_the_guide_button(): void
    {
        $this->finishSetup();

        $this->as($this->member('hr'))->get('/app/setup')->assertOk()
            ->assertSee('data-settings-search', false)
            ->assertSee('data-no-result', false)
            ->assertSee('data-open-guide', false)
            ->assertSee('/app/setup?view=steps', false)
            ->assertDontSee('<nav class="uj-sh-seg"', false)
            ->assertSee('Find one setting and change it.');
    }

    public function test_every_row_carries_its_search_words_in_both_languages(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $html = $this->as($this->member('hr'))->get('/app/setup')->getContent();

        // Working Saturdays is found by its Malay name and by "saturday".
        $this->assertMatchesRegularExpression('/id="set-special"[^>]*data-k="[^"]*sabtu bekerja/u', $html);
        $this->assertMatchesRegularExpression('/id="set-special"[^>]*data-k="[^"]*saturday/u', $html);
    }

    public function test_links_that_land_on_a_spot_skip_the_in_app_navigation_that_drops_it(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $hr = $this->member('hr');
        $html = $this->as($hr)->get('/app/setup')->getContent();

        // In-app navigation fetches the page and loses the #fragment, so these load fully.
        foreach (['security', 'special', 'payctl', 'journal'] as $id) {
            $this->assertMatchesRegularExpression('/id="set-'.$id.'"[^>]*data-full-nav/', $html, $id);
        }
        $this->assertDoesNotMatchRegularExpression('/id="set-late"[^>]*data-full-nav/', $html);

        $this->as($hr)->get(SettingsHome::url('holidays'))->assertOk()
            ->assertSee('href="'.SettingsHome::homeUrl('holidays').'" class="uj-set-back" data-settings-back data-full-nav', false);
    }

    // ── Medical claims: claims.medical_last_date is a one-time switch to the panel ──

    /** @return array{0: array<string, array<string, mixed>>, 1: array<string, mixed>} the values and the claims card */
    private function medical(?string $lastDate): array
    {
        $this->allModulesOn();
        $this->finishSetup();
        if ($lastDate !== null) {
            app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', $lastDate);
        }

        return [$this->values(), $this->yearly()['claims']];
    }

    public function test_no_medical_end_date_shows_only_the_yearly_limit(): void
    {
        [$v, $card] = $this->medical(null);

        $this->assertSame(['No end date', 'Tiada tarikh akhir'], [$v['medrec']['en'], $v['medrec']['ms']]);
        $this->assertSame('RM 500 a year', $v['medcap']['en']);
        $this->assertSame(['RM 500 for each person this year.', 'RM 500 bagi setiap orang tahun ini.'], $card['text']);
        $this->assertSame('medcap', $card['row']);
    }

    public function test_a_coming_medical_end_date_says_receipts_after_it_go_to_the_panel(): void
    {
        // Today (30 Dec 2026) is the last date itself: receipts up to it are still claims.
        [$v, $card] = $this->medical('2026-12-30');

        $this->assertSame(['Receipts after 30 Dec 2026 go to the medical panel', 'Resit selepas 30 Dis 2026 guna panel perubatan'], [$v['medrec']['en'], $v['medrec']['ms']]);
        $this->assertSame('RM 500 a year', $v['medcap']['en']);
        $this->assertSame(['RM 500 for each person this year. Receipts after 30 Dec 2026 go to the medical panel.', 'RM 500 bagi setiap orang tahun ini. Resit selepas 30 Dis 2026 guna panel perubatan.'], $card['text']);
        $this->assertSame(['Medical claim limit', 'Had tuntutan perubatan'], $card['title']);
    }

    public function test_a_passed_medical_end_date_still_takes_receipts_up_to_it_under_the_limit(): void
    {
        [$v, $card] = $this->medical('2026-12-29');

        $this->assertSame(['Only receipts up to 29 Dec 2026 can be claimed', 'Hanya resit hingga 29 Dis 2026 boleh dituntut'], [$v['medrec']['en'], $v['medrec']['ms']]);
        // Late claims for earlier receipts still count against the yearly limit.
        $this->assertSame(['RM 500 a year', 'RM 500 setahun'], [$v['medcap']['en'], $v['medcap']['ms']]);
        $this->assertSame(['Medical claim limit', 'Had tuntutan perubatan'], $card['title']);
        $this->assertSame(['RM 500 for each person this year. Only receipts up to 29 Dec 2026 can be claimed.', 'RM 500 bagi setiap orang tahun ini. Hanya resit hingga 29 Dis 2026 boleh dituntut.'], $card['text']);
        $this->assertSame('medcap', $card['row']);
        foreach ([...$card['text'], $v['medrec']['en'], $v['medrec']['ms']] as $text) {
            $this->assertDoesNotMatchRegularExpression('/closed|ditutup/i', $text);
        }
    }

    public function test_the_medical_row_sub_line_is_a_one_time_switch(): void
    {
        $this->assertStringNotContainsString('year', SettingsHome::ROWS['medrec']['den']);
        $this->assertStringNotContainsString('tahun', SettingsHome::ROWS['medrec']['dms']);
    }

    public function test_the_salary_hint_shows_only_for_salary_words(): void
    {
        $this->finishSetup();

        $this->as($this->member('hr'))->get('/app/setup')->assertOk()
            ->assertSee('salary() { return /(^|\s)(gaji|salary', false)
            ->assertSee('x-show="salary()" data-salary-hint', false)
            ->assertSee('x-show="! salary()" data-general-hint', false);
    }

    public function test_statutory_gaps_name_the_lhdn_e_number_in_full_and_stay_short(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $v = $this->values();

        $this->assertSame('Belum lengkap: No. KWSP, kod PERKESO dan 1 lagi', $v['statutory']['ms']);
        $this->assertStringNotContainsString('nombor E', $v['statutory']['ms']);
    }

    public function test_leave_tabs_fit_a_phone(): void
    {
        $this->as($this->member('hr'))->get('/app/leave-setup?tab=holidays')->assertOk()
            ->assertSee('.uj-lv-tabs[data-leave-tabs] .uj-lv-tab { padding: 0 10px; }', false);
    }

    // ── One bad stored value never breaks the page ─────────────────────────────

    /** Log lines written by Settings while the closure runs. */
    private function settingsLogLines(\Closure $run): array
    {
        $lines = [];
        Log::listen(function ($message) use (&$lines) {
            if (str_starts_with($message->message, 'Settings: ')) {
                $lines[] = $message->message;
            }
        });
        $run();

        return $lines;
    }

    /**
     * The values and cards read straight from SettingsValues: a dropped table breaks other
     * parts of the app shell too, so these sources are checked without the page around them.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function direct(): array
    {
        app(CurrentTenant::class)->set($this->tenant);
        $values = app(SettingsValues::class);

        return [
            $values->for($this->tenant, array_keys(SettingsHome::ROWS), CarbonImmutable::now()),
            collect($values->yearly($this->tenant, CarbonImmutable::now()))->keyBy('key')->all(),
        ];
    }

    public function test_a_malformed_medical_date_shows_a_dash_on_its_row_and_card_only(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', '31/01/2027');

        $lines = $this->settingsLogLines(function () use (&$v, &$cards) {
            $page = $this->as($this->member('hr'))->get('/app/setup')->assertOk();
            $v = $page->viewData('settingsValues');
            $cards = collect($page->viewData('settingsYearly'))->keyBy('key')->all();
        });

        $this->assertSame(['en' => '–', 'ms' => '–'], $v['medrec']);
        $this->assertSame('RM 500 a year', $v['medcap']['en']);
        $this->assertSame(['–', '–'], $cards['claims']['text']);
        $this->assertSame(['Claims', 'Tuntutan'], $cards['claims']['label']);
        $this->assertNotSame(['–', '–'], $cards['holidays']['text']);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('row medrec', $lines[0]);
        $this->assertStringContainsString('card claims', $lines[1]);
    }

    public function test_a_medical_date_that_does_not_exist_shows_a_dash_and_the_page_still_opens(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        // Parses, but rolls over to 2 March: only the round-trip check refuses it.
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', '2027-02-30');

        $lines = $this->settingsLogLines(function () use (&$v, &$cards) {
            $page = $this->as($this->member('hr'))->get('/app/setup')->assertOk();
            $v = $page->viewData('settingsValues');
            $cards = collect($page->viewData('settingsYearly'))->keyBy('key')->all();
        });

        $this->assertSame(['en' => '–', 'ms' => '–'], $v['medrec']);
        $this->assertSame(['–', '–'], $cards['claims']['text']);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('claims.medical_last_date is not a Y-m-d date', $lines[0]);
    }

    public function test_a_broken_count_shows_a_dash_only_where_it_is_used(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $this->member('hr');
        Schema::drop('work_sites');

        $lines = $this->settingsLogLines(function () use (&$v) {
            $v = $this->direct()[0];
        });

        $this->assertSame(['en' => '–', 'ms' => '–'], $v['sites']);
        $this->assertNotSame('–', $v['ts']['en']);
        $this->assertSame(['Settings: count sites could not be read: '], [substr($lines[0], 0, 41)]);
        $this->assertCount(1, $lines);
    }

    public function test_a_broken_holiday_count_shows_a_dash_on_the_row_and_the_card(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $this->member('hr');
        Schema::drop('public_holidays');

        [$v, $cards] = $this->direct();

        $this->assertSame(['en' => '–', 'ms' => '–'], $v['holidays']);
        $this->assertSame(['–', '–'], $cards['holidays']['text']);
        $this->assertNotSame(['–', '–'], $cards['leave']['text']);
    }

    public function test_broken_saturday_rules_show_a_dash_on_their_row_and_card(): void
    {
        $this->allModulesOn();
        $this->finishSetup();
        $this->member('hr');
        Schema::drop('work_day_rules');

        [$v, $cards] = $this->direct();

        $this->assertSame(['en' => '–', 'ms' => '–'], $v['special']);
        $this->assertSame(['–', '–'], $cards['saturdays']['text']);
        $this->assertNotSame('–', $v['late']['en']);
    }
}
