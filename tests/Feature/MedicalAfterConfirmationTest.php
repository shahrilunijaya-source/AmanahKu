<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\Employee;
use App\Models\ProbationReview;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Medical claims wait for confirmation (Employee::medicalClaimRefusal): none on probation,
 * receipts from confirmed_at once confirmed, allowed as before when there is no date.
 * Checked for the person the claim is for; waiting claims get a note, never a block.
 */
class MedicalAfterConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
    }

    /** @param array<string, mixed> $attrs */
    private function member(string $role, array $attrs = [], ?Tenant $tenant = null): Employee
    {
        $tenant ??= $this->tenant;
        $this->seq++;
        $user = User::create(['name' => "Person {$this->seq}", 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => $role]);

        return Employee::create($attrs + [
            'tenant_id' => $tenant->id, 'user_id' => $user->id,
            'name' => "Person {$this->seq}", 'status' => 'active', 'workload' => 'green',
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function file(Employee $actor, string $type, string $date, array $extra = [], ?Tenant $tenant = null): TestResponse
    {
        return $this->actingAs($actor->user)->withSession(['current_tenant' => ($tenant ?? $this->tenant)->id])
            ->post('/app/claims', [
                'type' => $type, 'title' => 'Clinic '.$date, 'amount' => 40, 'date' => $date,
                'receipt' => UploadedFile::fake()->create('r.pdf', 20, 'application/pdf'),
            ] + $extra);
    }

    public function test_probation_refuses_any_medical_claim_in_english_and_malay(): void
    {
        $staff = $this->member('employee', ['status' => 'probation']);

        $this->file($staff, 'medical', '2026-12-01')->assertSessionHasErrors(['type' => 'Medical claims open after your confirmation.']);
        $this->withUnencryptedCookie('amanahku-lang', 'ms');
        $this->file($staff, 'medical', '2026-12-01')->assertSessionHasErrors(['type' => 'Tuntutan perubatan dibuka selepas anda disahkan dalam jawatan.']);

        $this->assertSame(0, Claim::count());
    }

    public function test_other_claim_types_on_probation_are_unchanged(): void
    {
        $staff = $this->member('employee', ['status' => 'probation']);

        foreach (['expense', 'travel', 'other'] as $type) {
            $this->file($staff, $type, '2026-12-01')->assertSessionHasNoErrors();
        }
        $this->assertSame(3, Claim::count());
    }

    public function test_confirmed_staff_claim_receipts_on_or_after_the_confirmation_date_only(): void
    {
        $staff = $this->member('employee', ['status' => 'active', 'confirmed_at' => '2026-11-15']);

        $this->file($staff, 'medical', '2026-11-14')->assertSessionHasErrors('date');
        $this->assertStringContainsString('15/11/2026', session('errors')->first('date'));
        $this->file($staff, 'medical', '2026-11-15')->assertSessionHasNoErrors();
        $this->file($staff, 'medical', '2026-11-16')->assertSessionHasNoErrors();

        $this->assertSame(['2026-11-15', '2026-11-16'], Claim::orderBy('date')->get()->map(fn (Claim $c) => $c->date->toDateString())->all());
    }

    public function test_active_staff_with_no_confirmation_date_claim_as_before(): void
    {
        $staff = $this->member('employee', ['status' => 'active', 'confirmed_at' => null]);

        $this->file($staff, 'medical', '2020-01-02')->assertSessionHasNoErrors();
        $this->assertSame(1, Claim::where('type', 'medical')->count());
    }

    public function test_staff_on_leave_follow_their_confirmation_date(): void
    {
        $confirmed = $this->member('employee', ['status' => 'on_leave', 'confirmed_at' => '2026-10-01']);
        $undated = $this->member('employee', ['status' => 'on_leave']);

        $this->file($confirmed, 'medical', '2026-09-30')->assertSessionHasErrors('date');
        $this->file($confirmed, 'medical', '2026-10-01')->assertSessionHasNoErrors();
        $this->file($undated, 'medical', '2026-09-30')->assertSessionHasNoErrors();
    }

    public function test_hr_filing_on_behalf_is_held_to_the_claimants_status_not_their_own(): void
    {
        $hr = $this->member('hr', ['status' => 'active']);
        $probationer = $this->member('employee', ['status' => 'probation']);
        $confirmed = $this->member('employee', ['status' => 'active', 'confirmed_at' => '2026-11-01']);

        $this->file($hr, 'medical', '2026-12-01', ['employee_id' => $probationer->id])->assertSessionHasErrors('type');
        $this->file($hr, 'medical', '2026-10-31', ['employee_id' => $confirmed->id])->assertSessionHasErrors('date');
        $this->file($hr, 'medical', '2026-11-01', ['employee_id' => $confirmed->id])->assertSessionHasNoErrors();

        $this->assertSame([$confirmed->id], Claim::pluck('employee_id')->all());
        $this->assertSame($hr->id, Claim::first()->filed_by_id);
    }

    public function test_a_probationer_on_hr_cannot_forge_a_post_and_a_non_hr_employee_id_is_ignored(): void
    {
        // A probationer posting a medical claim with a confirmed colleague's id still files for themselves.
        $probationer = $this->member('employee', ['status' => 'probation']);
        $colleague = $this->member('employee', ['status' => 'active', 'confirmed_at' => '2026-01-01']);

        $this->file($probationer, 'medical', '2026-12-01', ['employee_id' => $colleague->id])->assertSessionHasErrors('type');
        // A probation HR officer is refused for themselves, though they may file for a confirmed colleague.
        $hr = $this->member('hr', ['status' => 'probation']);
        $this->file($hr, 'medical', '2026-12-01')->assertSessionHasErrors('type');
        $this->file($hr, 'medical', '2026-12-01', ['employee_id' => $colleague->id])->assertSessionHasNoErrors();

        $this->assertSame([$colleague->id], Claim::pluck('employee_id')->all());
    }

    public function test_the_last_receipt_date_and_yearly_cap_still_apply_after_confirmation(): void
    {
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_last_date', '2026-12-31');
        app(FeatureManager::class)->setTenant($this->tenant, 'claims.medical_cap', 50);
        $staff = $this->member('employee', ['status' => 'active', 'confirmed_at' => '2026-11-01']);

        $this->file($staff, 'medical', '2027-01-01')->assertSessionHasErrors('date');
        $this->assertStringContainsString('medical panel', session('errors')->first('date'));
        $this->file($staff, 'medical', '2026-12-31')->assertSessionHasNoErrors();
        $this->file($staff, 'medical', '2026-12-30')->assertSessionHasErrors('amount');
    }

    public function test_hr_cannot_file_for_someone_in_another_company(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $outsider = $this->member('employee', ['status' => 'active', 'confirmed_at' => '2026-01-01'], $other);
        $hr = $this->member('hr');
        // A probationer elsewhere does not touch this company's confirmed staff either.
        $this->member('employee', ['status' => 'probation'], $other);
        $here = $this->member('employee', ['status' => 'active', 'confirmed_at' => '2026-01-01']);

        $this->file($hr, 'medical', '2026-12-01', ['employee_id' => $outsider->id])->assertStatus(422);
        $this->file($here, 'medical', '2026-12-01')->assertSessionHasNoErrors();
        $this->assertSame([$here->id], Claim::pluck('employee_id')->all());
    }

    public function test_the_form_says_why_before_the_claim_is_filled_in(): void
    {
        $probationer = $this->member('employee', ['status' => 'probation']);
        $confirmed = $this->member('employee', ['status' => 'active', 'confirmed_at' => '2026-11-15']);
        $undated = $this->member('employee');

        $this->actingAs($probationer->user)->withSession(['current_tenant' => $this->tenant->id])->get('/app/claims')->assertOk()
            ->assertSee('data-medical-shut', false)
            ->assertSee('Medical claims open after your confirmation.')
            ->assertSee('Tuntutan perubatan dibuka selepas anda disahkan dalam jawatan.');

        $this->actingAs($confirmed->user)->get('/app/claims')->assertOk()
            ->assertDontSee('data-medical-shut', false)
            ->assertSee('data-medical-from', false)
            ->assertSee('15/11/2026')
            ->assertSee("medFrom: '2026-11-15'", false);

        $this->actingAs($undated->user)->get('/app/claims')->assertOk()
            ->assertDontSee('data-medical-shut', false)
            ->assertDontSee('data-medical-from', false);
    }

    public function test_hr_picking_a_probationer_sees_the_form_shut_for_them(): void
    {
        $hr = $this->member('hr', ['status' => 'active']);
        $probationer = $this->member('employee', ['status' => 'probation']);

        $this->actingAs($hr->user)->withSession(['current_tenant' => $this->tenant->id])->get('/app/claims')->assertOk()
            ->assertDontSee('data-medical-shut', false);
        $this->actingAs($hr->user)->get('/app/claims?for='.$probationer->id)->assertOk()
            ->assertSee('data-medical-shut', false);
    }

    public function test_waiting_medical_claims_that_break_the_rule_carry_a_note_and_can_still_be_approved(): void
    {
        $manager = $this->member('manager');
        $director = $this->member('director');
        $probationer = $this->member('employee', ['status' => 'probation', 'reports_to_id' => $manager->id]);
        $confirmed = $this->member('employee', ['status' => 'active', 'confirmed_at' => '2026-11-15', 'reports_to_id' => $manager->id]);
        $make = fn (Employee $e, string $type, string $date, string $status = 'submitted') => Claim::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'type' => $type, 'title' => "{$type} {$date}",
            'amount' => 30, 'date' => $date, 'status' => $status,
        ]);
        $early = $make($probationer, 'medical', '2026-12-01');
        $before = $make($confirmed, 'medical', '2026-11-10');
        $make($confirmed, 'medical', '2026-11-20');
        $make($probationer, 'expense', '2026-12-02');

        $page = $this->actingAs($manager->user)->withSession(['current_tenant' => $this->tenant->id])->get('/app/claim-approvals')->assertOk();
        $page->assertSee('On probation')->assertSee('Dalam tempoh percubaan')
            ->assertSee('Receipt dated before confirmation on 15/11/2026');
        $this->assertSame(2, substr_count($page->getContent(), 'data-medical-note x-text'));

        // Not blocked: verify then approve still go through, and the claim itself is untouched.
        $this->post("/app/claims/{$early->id}/verify")->assertRedirect();
        $this->actingAs($director->user)->post("/app/claims/{$early->id}/approve")->assertRedirect();
        $this->assertSame('approved', $early->fresh()->status);
        $this->assertSame('submitted', $before->fresh()->status);
    }

    public function test_settled_claims_get_no_note(): void
    {
        $director = $this->member('director');
        $probationer = $this->member('employee', ['status' => 'probation']);
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $probationer->id, 'type' => 'medical', 'title' => 'Old', 'amount' => 30, 'date' => '2026-06-01', 'status' => 'approved']);

        $page = $this->actingAs($director->user)->withSession(['current_tenant' => $this->tenant->id])->get('/app/claim-approvals')->assertOk();
        $this->assertStringNotContainsString('data-medical-note x-text', $page->getContent());
    }

    public function test_confirming_on_the_probation_screen_counts_from_the_decision_date(): void
    {
        Carbon::setTestNow('2026-12-10 09:00:00');
        $hr = $this->member('hr');
        $staff = $this->member('employee', ['status' => 'probation']);
        $review = ProbationReview::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $staff->id, 'start_date' => '2026-09-01',
            'end_date' => '2026-11-30', 'length_days' => 90, 'status' => 'active',
        ]);

        // The Probation screen now records the decision date as confirmed_at.
        $this->actingAs($hr->user)->withSession(['current_tenant' => $this->tenant->id])
            ->post("/app/probation/{$review->id}/decide", ['decision' => 'confirm'])->assertRedirect();
        $this->assertSame('2026-12-10', $staff->fresh()->confirmed_at->toDateString());
        // Older Probation-screen confirmations left it empty: the decision date still stands in.
        $staff->forceFill(['confirmed_at' => null])->saveQuietly();

        $this->file($staff, 'medical', '2026-12-09')->assertSessionHasErrors('date');
        $this->assertStringContainsString('10/12/2026', session('errors')->first('date'));
        $this->file($staff, 'medical', '2026-12-10')->assertSessionHasNoErrors();
        $this->actingAs($staff->user)->get('/app/claims')->assertSee("medFrom: '2026-12-10'", false);
    }
}
