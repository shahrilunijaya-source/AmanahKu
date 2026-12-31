<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Step 2: header facts per viewer, the banner for the viewed person, Status in Job, Account actions
 * and the "not yourself" archive guard.
 */
class ProfileHeaderTest extends TestCase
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

    private function subject(array $extra = []): Employee
    {
        return Employee::create($extra + ['tenant_id' => $this->tenant->id, 'name' => 'Subject Demo', 'status' => 'active', 'workload' => 'green']);
    }

    public function test_hr_cannot_archive_their_own_record_and_the_button_is_hidden(): void
    {
        $me = $this->actor('hr');
        $this->post(route('employees.destroy', $me))->assertRedirect()->assertSessionHas('warn');
        $this->assertNull($me->fresh()->archived_at);

        $this->get("/app/profile?emp={$me->id}")->assertOk()->assertSee('data-account-actions', false)->assertDontSee('data-archive-form', false);
    }

    public function test_hr_sees_archive_on_another_profile_and_can_archive_them(): void
    {
        $this->actor('hr');
        $s = $this->subject();
        $this->get("/app/profile?emp={$s->id}")->assertOk()->assertSee('data-archive-form', false);
        $this->post(route('employees.destroy', $s))->assertRedirect('/app/directory');
        $this->assertNotNull($s->fresh()->archived_at);
    }

    public function test_director_cannot_archive_themselves_either(): void
    {
        $me = $this->actor('director');
        $this->post(route('employees.destroy', $me))->assertSessionHas('warn');
        $this->assertNull($me->fresh()->archived_at);
    }

    public function test_hr_sees_completion_of_the_person_they_opened_not_their_own(): void
    {
        $this->actor('hr');
        $s = $this->subject(['phone' => '0123', 'address' => 'x', 'emergency_contact_name' => 'a', 'emergency_contact_phone' => 'b']);
        // Contact is the one finished group of four (identity, contact, bank, certificates): 25%. The viewer's own is 0%.
        $pct = 25;
        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-fact="completion".*?'.$pct.'%/s', $html);
        // The viewer's own incomplete-profile banner must not appear on someone else's profile.
        $this->assertStringNotContainsString('Finish your profile', $html);
    }

    public function test_the_banner_still_shows_on_ones_own_profile(): void
    {
        $me = $this->actor('hr');
        $this->get("/app/profile?emp={$me->id}")->assertOk()->assertSee('Finish your profile', false);
    }

    public function test_manager_and_plain_management_get_the_status_fact_not_completion(): void
    {
        $manager = $this->actor('manager');
        $s = $this->subject(['reports_to_id' => $manager->id, 'status' => 'probation']);
        $this->get("/app/profile?emp={$s->id}")->assertOk()->assertSee('data-fact="status"', false)->assertDontSee('data-fact="completion"', false);
        $this->actor('management');
        $this->get("/app/profile?emp={$s->id}")->assertOk()->assertSee('data-fact="status"', false)->assertDontSee('data-fact="completion"', false);
    }

    public function test_status_row_is_in_the_job_record_and_saving_status_keeps_the_job_fields(): void
    {
        $this->actor('hr');
        $dept = Department::create(['tenant_id' => $this->tenant->id, 'name' => 'Ops']);
        $branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'KL']);
        $boss = $this->subject(['name' => 'Boss Demo']);
        $s = $this->subject(['department_id' => $dept->id, 'branch_id' => $branch->id, 'reports_to_id' => $boss->id, 'salary' => 3000, 'status' => 'active']);
        $this->get("/app/profile?emp={$s->id}")->assertOk()->assertSee('data-status-row', false);

        $this->post(route('employees.update', $s), ['name' => $s->name, 'status' => 'probation'])->assertSessionHasNoErrors();
        $s->refresh();
        $this->assertSame('probation', $s->status);
        $this->assertSame([$dept->id, $branch->id, $boss->id, '3000.00'], [$s->department_id, $s->branch_id, $s->reports_to_id, (string) $s->salary]);
    }

    public function test_workload_moved_into_the_tasks_section(): void
    {
        $this->actor('hr');
        $s = $this->subject();
        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->getContent();
        $this->assertStringContainsString('data-workload-row', $html);
    }

    public function test_the_page_title_is_staff_profile_with_a_way_back_and_the_name_only_in_the_header(): void
    {
        $this->actor('hr');
        $s = $this->subject();

        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->assertSee('data-profile-back', false)->assertSee('Direktori')->assertSee('Profil staf')->getContent();
        $this->assertDoesNotMatchRegularExpression('/<h1[^>]*>\s*Subject Demo/', $html);
    }

    public function test_the_completion_fact_says_how_the_percentage_is_counted(): void
    {
        $this->actor('hr');
        $s = $this->subject();

        $this->get("/app/profile?emp={$s->id}")->assertOk()->assertSee('data-completion-basis', false)->assertSee('bahagian lengkap');
    }

    public function test_overview_has_the_open_documents_link_for_a_full_profile_viewer(): void
    {
        $this->actor('hr');
        $s = $this->subject();

        $this->get("/app/profile?emp={$s->id}")->assertOk()->assertSee('data-open-documents', false);
    }
}
