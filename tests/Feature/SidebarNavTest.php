<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Amanahku;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The desktop sidebar: a column of SECTIONS that open in place, by click only, and a rail
 * (Ctrl+B) whose icons open a flyout by click. Every screen stays reachable from both, the
 * section of the current page is open and lit on load, and closed sections are `inert`.
 * Below 900px the sidebar does not render and the bottom dock takes over, see MobileDockTest.
 */
class SidebarNavTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role = 'hr'): User
    {
        $tenant = Tenant::first() ?? Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $user = User::create(['name' => 'Ana', 'email' => $role.'@acme.test', 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => $role]);

        $this->actingAs($user)->withSession(['current_tenant' => $tenant->id]);

        return $user;
    }

    /** The sidebar's nav column. */
    private function desktopNav(): string
    {
        $html = $this->get('/app/dash')->assertOk()->getContent();

        $start = strpos($html, 'class="uj-sb-nav"');
        $this->assertNotFalse($start, 'The sidebar nav column (.uj-sb-nav) is gone.');

        $end = strpos($html, '</nav>', $start);

        return substr($html, $start, $end - $start);
    }

    public function test_tree_and_rail_flyout_both_carry_every_screen(): void
    {
        $this->signIn();

        $nav = $this->desktopNav();
        $tree = substr($nav, strpos($nav, 'class="uj-nav-tree"'), strpos($nav, 'class="uj-nav-sections"') - strpos($nav, 'class="uj-nav-tree"'));
        $rail = substr($nav, strpos($nav, 'class="uj-nav-sections"'));

        $this->assertStringContainsString('uj-fly-grid', $rail, 'The rail flyout is gone: collapsed, the nav has no links left.');

        foreach (['attendance', 'timesheets', 'leave', 'claims', 'approvals-leave', 'approvals-claims', 'approvals-timesheet', 'attendance-report', 'resignation'] as $screen) {
            $href = route('app.screen', ['screen' => $screen]);
            $this->assertStringContainsString($href, $tree, sprintf('%s is not linked in the tree.', $screen));
            $this->assertStringContainsString($href, $rail, sprintf('%s is not linked in the rail flyout.', $screen));
        }
    }

    public function test_sections_open_by_click_only_and_the_current_one_is_open_and_lit(): void
    {
        $this->signIn();

        $html = $this->get('/app/attendance')->assertOk()->getContent();
        $nav = substr($html, strpos($html, 'class="uj-sb-nav"'), strpos($html, '</nav>', strpos($html, 'class="uj-sb-nav"')) - strpos($html, 'class="uj-sb-nav"'));

        // Nothing in the menu opens on hover.
        foreach (['@mouseenter', '@mouseover', '@pointerenter', 'x-on:mouseenter', 'x-on:mouseover'] as $hover) {
            $this->assertStringNotContainsString($hover, $nav, "The menu must not open on hover ($hover).");
        }
        $this->assertStringContainsString('@click="toggle(', $nav);
        $this->assertStringContainsString('aria-controls="uj-k-my-work"', $nav);

        // The current page's section is open and lit; the others are inert while closed.
        $this->assertMatchesRegularExpression('/data-sec="my-work"[^>]*data-here/', $nav);
        $this->assertMatchesRegularExpression('/class="uj-tree-kids is-open" id="uj-k-my-work"/', $nav);
        $this->assertMatchesRegularExpression('/class="uj-tree-kids " id="uj-k-approvals"[^>]*\binert\b/s', $nav);
        $this->assertMatchesRegularExpression('/aria-expanded="true"[^>]*data-here|data-sec="my-work"[^>]*aria-expanded="true"/s', $nav);
    }

    public function test_the_layout_swap_is_gone_and_the_clock_box_has_no_date_or_timesheet_bar(): void
    {
        $this->signIn();

        $html = $this->get('/app/dash')->assertOk()->getContent();

        $this->assertStringNotContainsString('toggleSbStyle', $html);
        $this->assertStringNotContainsString('amanahku-sb-style', $html);
        $this->assertStringNotContainsString('uj-sb-tree', $html);
        $this->assertStringNotContainsString('uj-tsbar', substr($html, strpos($html, '<aside'), strpos($html, '</aside>') - strpos($html, '<aside')));
    }

    /**
     * The box never shows a dash and never lets the time now pass for a clock-in time:
     * not clocked in = the time now + "Clock in"; clocked in = a labelled In time +
     * "Clock out"; clocked out = a labelled Out time + Attendance.
     */
    public function test_the_clock_box_says_which_time_it_shows_in_each_state(): void
    {
        $user = $this->signIn('employee');
        $employee = Employee::create([
            'tenant_id' => Tenant::first()->id, 'user_id' => $user->id, 'name' => 'Ana',
            'status' => 'active', 'workload' => 'green',
        ]);

        $box = function (): string {
            $html = $this->get('/app/dash')->assertOk()->getContent();
            $start = strpos($html, 'uj-sb-today-row');

            return substr($html, $start, strpos($html, 'uj-rail-only', $start) - $start);
        };

        $idle = $box();
        $this->assertStringNotContainsString('--:--', $idle);
        $this->assertStringContainsString('ujNowClock', $idle);
        $this->assertStringContainsString('Clock in', $idle);
        $this->assertStringNotContainsString('Daftar masuk', $idle);

        $record = $employee->attendanceRecords()->create(['date' => now()->toDateString(), 'clock_in' => '09:02:00']);
        $in = $box();
        $this->assertStringNotContainsString('ujNowClock', $in);
        $this->assertStringContainsString('>Masuk</small>', str_replace(["'Masuk'", '"Masuk"'], '>Masuk</small>', $in));
        $this->assertStringContainsString('09:02', $in);
        $this->assertStringContainsString('Clock out', $in);

        $record->update(['clock_out' => '17:31:00']);
        $out = $box();
        $this->assertStringContainsString('17:31', $out);
        $this->assertStringContainsString('Keluar', $out);
        $this->assertStringNotContainsString('ujNowClock', $out);
    }

    public function test_the_logo_ends_in_red_and_the_menu_keeps_the_new_names(): void
    {
        $this->signIn();

        $html = $this->get('/app/dash')->assertOk()->getContent();

        $this->assertStringContainsString('Amanah<span style="color:var(--red);">ku</span>', $html);
        $names = collect(Amanahku::nav())->pluck('section')->unique()->values()->all();
        foreach (['My Work', 'Approvals', 'Company', 'Projects', 'Helpdesk', 'Payroll & Claims', 'Reports'] as $name) {
            $this->assertContains($name, $names);
        }
        foreach (['My Team', 'Insights'] as $gone) {
            $this->assertNotContains($gone, $names);
        }
    }

    /**
     * The org chart and the time-off calendar are everyone's, read-only: knowing who
     * reports to whom and who is away this month is not a manager's privilege. The
     * rest of My Team still is.
     */
    public function test_a_plain_employee_keeps_the_org_chart_and_the_time_off_calendar(): void
    {
        $this->signIn('employee');

        $nav = $this->desktopNav();

        foreach (['orgchart', 'calendar'] as $screen) {
            $this->assertStringContainsString(route('app.screen', ['screen' => $screen]), $nav,
                sprintf('%s is missing from a plain employee\'s nav.', $screen));
        }

        // The manager-only half of the section stays gone.
        foreach (['directory', 'probation', 'workload'] as $screen) {
            $this->assertStringNotContainsString(route('app.screen', ['screen' => $screen]), $nav,
                sprintf('%s is a manager screen and should not be in a plain employee\'s nav.', $screen));
        }
    }

    /**
     * CR-16: "Learning" is "The Playground" now (same in BM: it is a name), and Events
     * moved under it from Workplace, sitting after Knowledge Bank and TOT Sessions.
     */
    public function test_the_playground_holds_knowledge_bank_tot_then_events(): void
    {
        $nav = collect(Amanahku::nav());

        $this->assertFalse($nav->contains('section', 'Learning'));
        $this->assertSame('The Playground', $nav->firstWhere('id', 'events')['section']);
        $this->assertSame('The Playground', $nav->firstWhere('id', 'events')['section_ms']);
        $this->assertFalse($nav->where('section', 'Workplace')->contains('id', 'events'));

        $ids = $nav->where('section', 'The Playground')->pluck('id')->values()->all();
        $this->assertSame(['knowledge-bank', 'tot', 'events'], array_slice($ids, 0, 3));
    }
}
