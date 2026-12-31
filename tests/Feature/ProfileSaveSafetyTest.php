<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmploymentRecordService;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Step 5: saving one section never clears another field, and payment term and method are hidden from
 * plain management (screen, Job history and the server) while staying with the person, HR and directors.
 */
class ProfileSaveSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
    }

    private function actor(string $role): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $role, 'email' => "{$role}{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        $employee = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => ucfirst($role).' Demo', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2025-01-06']);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $employee;
    }

    private function subject(array $extra = []): Employee
    {
        $dept = Department::create(['tenant_id' => $this->tenant->id, 'name' => 'Ops']);
        $branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'KL']);
        $boss = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Boss Demo', 'status' => 'active', 'workload' => 'green']);
        $e = Employee::create($extra + ['tenant_id' => $this->tenant->id, 'name' => 'Subject Demo', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2025-01-06',
            'department_id' => $dept->id, 'branch_id' => $branch->id, 'reports_to_id' => $boss->id, 'salary' => 3000, 'payment_term' => 'weekly', 'payment_method' => 'cash']);
        app(EmploymentRecordService::class)->hire($e);

        return $e;
    }

    public function test_plain_management_saving_the_job_record_keeps_pay_fields_even_when_forged(): void
    {
        $this->actor('management');
        $e = $this->subject();
        $before = $e->only(['department_id', 'branch_id', 'reports_to_id', 'payment_term', 'payment_method']);

        $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-01', 'division' => 'North'])->assertSessionHasNoErrors();
        $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-02', 'division' => 'South', 'payment_term' => 'daily', 'payment_method' => 'cheque', 'salary' => 1])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('South', $e->division);
        $this->assertSame($before, $e->only(array_keys($before)));
        $this->assertSame('3000.00', (string) $e->salary);
    }

    public function test_pay_mode_is_ignored_from_plain_management_and_taken_from_hr_and_directors(): void
    {
        $this->actor('management');
        $e = $this->subject(['pay_mode' => 'monthly']);
        $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-01', 'division' => 'North', 'pay_mode' => 'hourly'])->assertSessionHasNoErrors();
        $this->assertSame(['North', 'monthly'], [$e->fresh()->division, $e->fresh()->pay_mode]);

        foreach (['hr', 'director'] as $i => $role) {
            $this->actor($role);
            $mode = ['daily', 'hourly'][$i];
            $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-04-0'.($i + 1), 'pay_mode' => $mode])->assertSessionHasNoErrors();
            $this->assertSame($mode, $e->fresh()->pay_mode);
        }
    }

    public function test_the_job_record_saves_staff_id_joined_date_and_work_arrangement_with_the_job_fields(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-01', 'division' => 'North', 'staff_id' => 'ZZ-9', 'work_arrangement' => 'hybrid', 'joined_at' => '2025-01-02'])->assertSessionHasNoErrors();
        $e->refresh();
        $this->assertSame(['North', 'ZZ-9', 'hybrid', '2025-01-02'], [$e->division, $e->staff_id, $e->work_arrangement, $e->joined_at->toDateString()]);
        $this->assertSame('Subject Demo', $e->name);
    }

    public function test_a_refused_fact_saves_nothing_from_the_job_record(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $other = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Other Demo', 'status' => 'active', 'workload' => 'green', 'staff_id' => 'TAKEN-1']);
        $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-01', 'division' => 'North', 'staff_id' => $other->staff_id])->assertSessionHasErrors('staff_id');
        $this->assertNotSame('North', $e->fresh()->division);
    }

    public function test_the_display_name_is_edited_in_personal_by_hr_and_ignored_from_the_person(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $this->post("/app/employees/{$e->id}/personal", ['name' => 'Renamed Person', 'nickname' => 'Ren'])->assertSessionHasNoErrors();
        $e->refresh();
        $this->assertSame(['Renamed Person', 'RP', 'Ren'], [$e->name, $e->initials, $e->nickname]);

        $me = $this->actor('employee');
        $this->post("/app/employees/{$me->id}/personal", ['name' => 'Hacked Name', 'nickname' => 'Me'])->assertSessionHasNoErrors();
        $this->assertSame(['Employee Demo', 'Me'], [$me->fresh()->name, $me->fresh()->nickname]);
    }

    public function test_hr_can_still_change_payment_term_and_method(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-01', 'payment_term' => 'monthly', 'payment_method' => 'bank'])->assertSessionHasNoErrors();
        $this->assertSame(['monthly', 'bank'], [$e->fresh()->payment_term, $e->fresh()->payment_method]);
    }

    public function test_payment_term_and_method_show_for_hr_director_and_the_person_but_not_plain_management(): void
    {
        $e = $this->subject();
        $e->forceFill(['payment_term' => 'biweekly', 'payment_method' => 'cheque'])->save();
        app(EmploymentRecordService::class)->update($e, '2026-02-01', ['payment_term' => 'weekly'], null, null);
        foreach (['hr', 'director'] as $role) {
            $this->actor($role);
            $html = $this->get("/app/profile?emp={$e->id}")->assertOk()->getContent();
            $this->assertStringContainsString('name="payment_term"', $html, $role);
            $this->assertStringContainsString('Every two weeks', $html, $role);
        }
        $this->actor('management');
        $html = $this->get("/app/profile?emp={$e->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('name="payment_term"', $html);
        $this->assertStringNotContainsString('name="payment_method"', $html);
        $this->assertStringNotContainsString('Payment Term', $html);
        $this->assertStringNotContainsString('Payment Method', $html);
        $this->assertStringContainsString('Job Grade', $html);
    }

    public function test_the_person_sees_their_own_payment_term_but_has_no_edit_form(): void
    {
        $me = $this->actor('employee');
        $me->forceFill(['payment_term' => 'weekly', 'payment_method' => 'cash'])->save();
        $html = $this->get("/app/profile?emp={$me->id}")->assertOk()->getContent();
        $this->assertStringContainsString('Payment Term', $html);
        $this->assertStringNotContainsString('name="payment_term"', $html);
    }

    public function test_job_history_lines_hide_payment_term_and_method_from_plain_management(): void
    {
        $e = $this->subject();
        $this->actor('hr');
        $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-01', 'payment_term' => 'monthly', 'payment_method' => 'bank'])->assertSessionHasNoErrors();
        $hr = $this->get("/app/profile?emp={$e->id}&tab=timeline")->assertOk()->getContent();
        $this->assertStringContainsString('Payment Term', $hr);
        $this->actor('management');
        $mgmt = $this->get("/app/profile?emp={$e->id}&tab=timeline")->assertOk()->getContent();
        $this->assertStringNotContainsString('Payment Term', $mgmt);
        $this->assertStringNotContainsString('Payment Method', $mgmt);
    }

    public function test_plain_management_batch_update_cannot_target_payment_fields(): void
    {
        $this->actor('management');
        $e = $this->subject();
        $this->post('/app/progression/batch/update', ['employee_ids' => [$e->id], 'effective_on' => '2026-03-01', 'update_type' => 'role_transfer', 'fields' => ['payment_term'], 'payment_term' => 'daily'])
            ->assertSessionHasErrors('fields.0');
        $this->assertSame('weekly', $e->fresh()->payment_term);
    }

    public function test_saving_the_job_record_without_a_manager_field_keeps_the_manager(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $boss = $e->reports_to_id;
        $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-01', 'division' => 'North'])->assertSessionHasNoErrors();
        $this->assertSame([$boss, 'North'], [$e->fresh()->reports_to_id, $e->fresh()->division]);
    }

    public function test_an_archived_manager_shows_a_warning_and_is_kept(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $e->reportsTo->forceFill(['archived_at' => now()])->save();
        $this->get("/app/profile?emp={$e->id}")->assertOk()->assertSee('data-archived-manager', false);
        $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-01', 'division' => 'North'])->assertSessionHasNoErrors();
        $this->assertNotNull($e->fresh()->reports_to_id);
    }

    public function test_the_header_form_saving_status_keeps_job_and_pay_fields(): void
    {
        $this->actor('management');
        $e = $this->subject();
        $before = $e->only(['department_id', 'branch_id', 'reports_to_id', 'payment_term', 'payment_method']);
        $this->post(route('employees.update', $e), ['name' => $e->name, 'status' => 'on_leave'])->assertSessionHasNoErrors();
        $e->refresh();
        $this->assertSame('on_leave', $e->status);
        $this->assertSame($before, $e->only(array_keys($before)));
        $this->assertSame('3000.00', (string) $e->salary);
    }

    public function test_a_bank_form_that_leaves_out_the_payroll_status_does_not_reset_it(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $e->salaryStructure()->create(['tenant_id' => $this->tenant->id, 'basic_salary' => 3000, 'nationality' => 'foreign', 'bank_name' => 'Maybank', 'bank_account_no' => '111', 'epf_no' => 'E1', 'spouse_working' => true, 'zakat_monthly' => 25]);

        $this->post('/app/payroll/salary', ['employee_id' => $e->id, 'bank_account_no' => '222'])->assertSessionHasNoErrors();

        $s = $e->salaryStructure()->first();
        $this->assertSame('foreign', $s->nationality);
        $this->assertSame(['Maybank', '222', 'E1', true], [$s->bank_name, $s->bank_account_no, $s->epf_no, (bool) $s->spouse_working]);
        $this->assertEqualsWithDelta(25.0, (float) $s->zakat_monthly, 0.001);

        $this->post('/app/payroll/salary', ['employee_id' => $e->id, 'nationality' => 'pr', 'spouse_working' => '0'])->assertSessionHasNoErrors();
        $s->refresh();
        $this->assertSame(['pr', false, '222'], [$s->nationality, (bool) $s->spouse_working, $s->bank_account_no]);
    }

    public function test_pay_and_bank_shows_the_payroll_status_to_hr_and_not_to_the_person(): void
    {
        $e = $this->subject();
        $e->salaryStructure()->create(['tenant_id' => $this->tenant->id, 'basic_salary' => 3000, 'nationality' => 'foreign']);
        $e->forceFill(['nationality' => 'Malaysia'])->save();
        $this->actor('hr');
        $html = $this->get("/app/profile?emp={$e->id}&tab=bank")->assertOk()->getContent();
        $this->assertStringContainsString('Citizenship status for payroll', $html);
        // Exactly one control with that name inside the tax, EPF and SOCSO form (the Personal form has its own, for the country).
        $bankForm = substr($html, $start = strpos($html, 'data-card="statutory"'), strpos($html, '</section>', $start) - $start);
        $this->assertSame(1, substr_count($bankForm, 'name="nationality"'));
        $this->assertStringContainsString('data-citizen-mismatch', $html);

        $me = $this->actor('employee');
        $me->salaryStructure()->create(['tenant_id' => $this->tenant->id, 'basic_salary' => 3000, 'nationality' => 'pr']);
        $own = $this->get("/app/profile?emp={$me->id}&tab=bank")->assertOk()->getContent();
        $this->assertStringNotContainsString('Citizenship status for payroll', $own);
    }

    public function test_the_edit_forms_send_only_changed_fields(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $html = $this->get("/app/profile?emp={$e->id}")->assertOk()->getContent();
        $this->assertGreaterThanOrEqual(4, substr_count($html, 'x-data="changedOnly()"'));
    }

    public function test_a_failed_save_says_nothing_was_saved_and_keeps_the_page(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $url = "/app/profile?emp={$e->id}&tab=employment";
        $this->followingRedirects()->from($url)->post("/app/employees/{$e->id}/employment", ['division' => 'North'])
            ->assertOk()->assertSee('data-save-failed', false);
        $this->assertNotSame('North', $e->fresh()->division);
    }

    public function test_the_profile_has_a_loading_state_that_alpine_removes(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $this->get("/app/profile?emp={$e->id}")->assertOk()->assertSee('data-profile-loading', false);
    }

    public function test_a_staff_id_already_in_use_is_refused_in_plain_words_in_both_languages(): void
    {
        $this->actor('hr');
        $e = $this->subject();
        $other = $this->subject(['name' => 'Other Demo', 'staff_id' => 'UR-1']);

        foreach (['ms' => 'ID staf ini telah digunakan.', 'en' => 'This staff ID is already in use.'] as $locale => $message) {
            app()->setLocale($locale);
            $this->post("/app/employees/{$e->id}/employment", ['effective_on' => '2026-03-01', 'staff_id' => $other->staff_id])->assertSessionHasErrors(['staff_id' => $message]);
        }
    }

    public function test_saving_only_the_login_email_keeps_the_name_and_status_stored_meanwhile(): void
    {
        $this->actor('hr');
        $e = $this->subject(['status' => 'active', 'confirmed_at' => '2025-07-06']);
        $e->forceFill(['name' => 'Renamed Meanwhile'])->save();

        $this->post("/app/employees/{$e->id}", ['email' => 'new.address@example.com'])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame(['Renamed Meanwhile', 'active', 'new.address@example.com'], [$e->name, $e->status, $e->email]);
        $this->assertSame('2025-07-06', $e->confirmed_at?->toDateString());
    }

    public function test_the_profile_opens_when_a_stored_label_is_not_one_the_page_knows(): void
    {
        $this->actor('hr');
        $e = $this->subject(['gender' => 'Female', 'marital_status' => 'Complicated', 'workload' => 'purple']);

        $this->get("/app/profile?emp={$e->id}&tab=personal")->assertOk()->assertSee('Female')->assertSee('Complicated');
    }
}
