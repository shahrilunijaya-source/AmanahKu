<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ProfileGroups;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Step 1 of the staff profile groups: the 14 old tabs became 7 groups, each person sees only
 * the groups whose old gates pass, and every old ?tab= link lands in the right place.
 */
class ProfileGroupsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
    }

    private function actor(string $role, ?Employee $reportsTo = null): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $role, 'email' => "{$role}{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        $employee = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => ucfirst($role).' Demo', 'status' => 'active', 'workload' => 'green', 'reports_to_id' => $reportsTo?->id]);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $employee;
    }

    private function subject(?int $managerId = null): Employee
    {
        return Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Subject Demo', 'status' => 'active', 'workload' => 'green', 'reports_to_id' => $managerId]);
    }

    /** @return array<int, string> the group keys drawn in the bar */
    private function groupsOn(string $url): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        preg_match_all('/<button[^>]*role="tab"[^>]*data-group="(\w+)"/', $html, $m);

        return $m[1];
    }

    public function test_hr_and_director_see_all_seven_groups(): void
    {
        foreach (['hr', 'director'] as $role) {
            $this->actor($role);
            $s = $this->subject();
            $this->assertSame(['overview', 'job', 'personal', 'leave', 'performance', 'pay', 'documents'], $this->groupsOn("/app/profile?emp={$s->id}"), $role);
        }
    }

    public function test_plain_management_sees_six_groups_without_pay(): void
    {
        $this->actor('management');
        $s = $this->subject();
        $this->assertSame(['overview', 'job', 'personal', 'leave', 'performance', 'documents'], $this->groupsOn("/app/profile?emp={$s->id}"));
    }

    public function test_staff_own_profile_has_six_groups_and_no_documents(): void
    {
        $me = $this->actor('employee');
        $this->assertSame(['overview', 'job', 'personal', 'leave', 'performance', 'pay'], $this->groupsOn("/app/profile?emp={$me->id}"));
    }

    public function test_manager_sees_three_groups_of_a_team_member(): void
    {
        $manager = $this->actor('manager');
        $s = $this->subject($manager->id);
        $this->assertSame(['overview', 'leave', 'performance'], $this->groupsOn("/app/profile?emp={$s->id}"));
    }

    public function test_other_staff_get_the_short_card_with_no_groups(): void
    {
        $this->actor('employee');
        $s = $this->subject();
        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('data-profile-groups', $html);
    }

    public function test_every_old_tab_link_opens_its_group_and_section_for_hr(): void
    {
        $this->actor('hr');
        $s = $this->subject();
        $expected = ['employment' => 'job', 'timeline' => 'job', 'workinfo' => 'job', 'personal' => 'personal', 'family' => 'personal', 'experience' => 'personal',
            'leave' => 'leave', 'work' => 'performance', 'kpi' => 'performance', 'performance' => 'performance', 'bank' => 'pay', 'money' => 'pay', 'attachment' => 'documents', 'overview' => 'overview'];
        foreach ($expected as $tab => $group) {
            $html = $this->get("/app/profile?emp={$s->id}&tab={$tab}")->assertOk()->getContent();
            $this->assertStringContainsString('data-active-group="'.$group.'"', $html, $tab);
            $this->assertStringNotContainsString('data-tab-notice', $html, $tab);
        }
        $html = $this->get("/app/profile?emp={$s->id}&tab=bank&edit=bank")->assertOk()->getContent();
        $this->assertStringContainsString('data-active-group="pay"', $html);
    }

    public function test_unknown_or_forbidden_tab_opens_overview_with_the_notice(): void
    {
        $manager = $this->actor('manager');
        $s = $this->subject($manager->id);
        foreach (['bank', 'money', 'employment', 'attachment', 'nonsense', 'job'] as $tab) {
            $html = $this->get("/app/profile?emp={$s->id}&tab={$tab}")->assertOk()->getContent();
            $this->assertStringContainsString('data-active-group="overview"', $html, $tab);
            $this->assertStringContainsString('data-tab-notice', $html, $tab);
        }
        $html = $this->get("/app/profile?emp={$s->id}&tab=leave")->assertOk()->getContent();
        $this->assertStringContainsString('data-active-group="leave"', $html);
    }

    public function test_plain_management_old_bank_link_lands_on_overview_with_the_notice(): void
    {
        $this->actor('management');
        $s = $this->subject();
        $html = $this->get("/app/profile?emp={$s->id}&tab=bank")->assertOk()->getContent();
        $this->assertStringContainsString('data-active-group="overview"', $html);
        $this->assertStringContainsString('data-tab-notice', $html);
        $this->assertStringNotContainsString('id="sec-bank"', $html);
    }

    public function test_no_tab_given_opens_overview_without_notice(): void
    {
        $this->actor('hr');
        $s = $this->subject();
        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->getContent();
        $this->assertStringContainsString('data-active-group="overview"', $html);
        $this->assertStringNotContainsString('data-tab-notice', $html);
    }

    public function test_resolve_maps_group_keys_and_old_keys(): void
    {
        $visible = ['overview' => ['overview'], 'job' => ['employment', 'timeline'], 'pay' => ['bank']];
        $this->assertSame(['group' => 'job', 'section' => 'timeline', 'notice' => false], ProfileGroups::resolve('timeline', $visible));
        $this->assertSame(['group' => 'job', 'section' => null, 'notice' => false], ProfileGroups::resolve('job', $visible));
        $this->assertSame(['group' => 'overview', 'section' => null, 'notice' => true], ProfileGroups::resolve('workinfo', $visible));
        $this->assertSame(['group' => 'overview', 'section' => null, 'notice' => true], ProfileGroups::resolve(['x'], $visible));
        $this->assertSame(['group' => 'overview', 'section' => null, 'notice' => false], ProfileGroups::resolve(null, $visible));
    }

    public function test_find_a_field_is_on_the_page_and_ships_no_field_index(): void
    {
        $this->actor('hr');
        $s = $this->subject();
        $s->forceFill(['phone' => '0198887777'])->save();
        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->getContent();
        $this->assertStringContainsString('data-find-input', $html);
        $this->assertStringContainsString('data-find-empty', $html);
        // The search reads the rendered page only: nothing is embedded for it.
        $this->assertStringNotContainsString('searchIndex', $html);
    }

    public function test_find_a_field_has_nothing_for_a_group_the_viewer_cannot_open(): void
    {
        $this->actor('management');
        $s = $this->subject();
        app(CurrentTenant::class)->set($this->tenant);
        $s->salaryStructure()->create(['tenant_id' => $this->tenant->id, 'basic_salary' => 4321, 'bank_name' => 'Maybank', 'bank_account_no' => '99887766', 'epf_no' => 'EPF-SECRET-1']);
        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->getContent();
        foreach (['99887766', 'EPF-SECRET-1', 'Maybank'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }
}
