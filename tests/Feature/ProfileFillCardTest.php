<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Step 3: "To fill in or update" for the person on the page, a button only where the viewer may fill it in,
 * numbers on the group bar, and nothing for a manager or about groups the viewer cannot open.
 */
class ProfileFillCardTest extends TestCase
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

    private function actor(string $role, ?Employee $reportsTo = null, array $extra = []): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $role, 'email' => "{$role}{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        $employee = Employee::create($extra + ['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => ucfirst($role).' Demo', 'status' => 'active', 'workload' => 'green', 'reports_to_id' => $reportsTo?->id]);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $employee;
    }

    private function subject(array $extra = []): Employee
    {
        return Employee::create($extra + ['tenant_id' => $this->tenant->id, 'name' => 'Subject Demo', 'status' => 'active', 'workload' => 'green']);
    }

    public function test_hr_sees_this_persons_missing_items_with_buttons_and_group_numbers(): void
    {
        $this->actor('hr');
        $s = $this->subject();
        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->getContent();
        $this->assertStringContainsString('data-fill-card', $html);
        foreach (['nric', 'phone', 'emergency_contact_phone', 'bank_account_no', 'epf_no', 'socso_no'] as $key) {
            $this->assertStringContainsString('data-fill-item="'.$key.'"', $html, $key);
        }
        $this->assertStringContainsString('data-group-count="personal"', $html);
        $this->assertStringContainsString('data-group-count="pay"', $html);
        $this->assertStringContainsString('&amp;edit=bank', $html);
        $this->assertStringContainsString('data-group-strip="pay"', $html);
        // The profile test is the person's own to take: HR sees who fills it, with no button.
        $this->assertMatchesRegularExpression('/data-fill-item="personality".*?data-fill-waiting/s', $html);
    }

    public function test_staff_get_buttons_only_for_what_they_may_edit_and_counts_skip_hr_items(): void
    {
        $me = $this->actor('employee');
        $html = $this->get("/app/profile?emp={$me->id}")->assertOk()->getContent();
        $this->assertStringContainsString('data-fill-item="emergency_contact_phone"', $html);
        // Their own phone and the profile test are theirs; NRIC, bank and statutory numbers are HR's.
        foreach (['nric', 'bank_account_no', 'epf_no', 'socso_no'] as $key) {
            $this->assertMatchesRegularExpression('/data-fill-item="'.$key.'"(?:(?!<\/div>).)*data-fill-waiting/s', $html, $key);
            $this->assertDoesNotMatchRegularExpression('/data-fill-item="'.$key.'"(?:(?!<\/div>).)*data-fill-button/s', $html, $key);
        }
        $this->assertMatchesRegularExpression('/data-fill-item="emergency_contact_phone"(?:(?!<\/div>).)*data-fill-button/s', $html);
        // The pay group holds only HR's items for staff, so no number there.
        $this->assertStringNotContainsString('data-group-count="pay"', $html);
        $this->assertStringContainsString('data-group-count="personal"', $html);
    }

    public function test_a_filled_in_person_has_no_card(): void
    {
        $this->actor('hr');
        $s = $this->subject(['nric' => '900101105555', 'date_of_birth' => '1990-01-01', 'gender' => 'female', 'marital_status' => 'single', 'phone' => '1', 'address' => 'a', 'emergency_contact_name' => 'b', 'emergency_contact_phone' => 'c']);
        $s->salaryStructure()->create(['tenant_id' => $this->tenant->id, 'basic_salary' => 1, 'bank_name' => 'Maybank', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1']);
        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('data-fill-item="phone"', $html);
        $this->assertStringNotContainsString('data-fill-item="bank_account_no"', $html);
    }

    public function test_a_manager_gets_no_card_and_plain_management_gets_none_of_the_pay_items(): void
    {
        $manager = $this->actor('manager');
        $s = $this->subject(['reports_to_id' => $manager->id]);
        $this->get("/app/profile?emp={$s->id}")->assertOk()->assertDontSee('data-fill-card', false)->assertDontSee('data-group-count', false);

        $this->actor('management');
        $html = $this->get("/app/profile?emp={$s->id}")->assertOk()->getContent();
        $this->assertStringContainsString('data-fill-card', $html);
        $this->assertStringContainsString('data-fill-item="phone"', $html);
        foreach (['bank_account_no', 'epf_no', 'socso_no', 'bank_name'] as $key) {
            $this->assertStringNotContainsString('data-fill-item="'.$key.'"', $html, $key);
        }
    }
}
