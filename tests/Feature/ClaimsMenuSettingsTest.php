<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\TenantFeature;
use App\Models\User;
use App\Services\FeatureManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The Claims group under Pay & Benefits (Claims Settings, Approvals, All Claims), for
 * management and HR only; staff and managers keep My Work > Claims
 * and the Claims Settings page: cut-off day, medical cap and the per-company mileage rates,
 * where a new rate prices only claims sent after it.
 */
class ClaimsMenuSettingsTest extends TestCase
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

    private function member(string $role, ?Tenant $tenant = null, ?int $reportsToId = null): Employee
    {
        $tenant ??= $this->tenant;
        $this->seq++;
        $user = User::create(['name' => "Person {$this->seq}", 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $tenant->id, 'user_id' => $user->id, 'name' => "Person {$this->seq}",
            'status' => 'active', 'workload' => 'green', 'reports_to_id' => $reportsToId, 'staff_id' => 'UJ'.$this->seq,
        ]);
    }

    private function as(Employee $e): self
    {
        $this->actingAs($e->user)->withSession(['current_tenant' => $e->tenant_id]);

        return $this;
    }

    /** @return array<string, string> */
    private function validSettings(array $overrides = []): array
    {
        return [
            'claims_cutoff_day' => '20',
            'claims_medical_cap' => '800',
            'claims_mileage_rate_car' => '0.70',
            'claims_mileage_rate_motorcycle' => '0.35',
            ...$overrides,
        ];
    }

    private function fileMileage(Employee $e, string $title, string $vehicle = 'car'): TestResponse
    {
        return $this->as($e)->post('/app/claims', [
            'type' => 'mileage', 'title' => $title, 'amount' => 999, 'date' => '2026-09-10',
            'vehicle' => $vehicle, 'distance_km' => 100, 'trip_from' => 'Office', 'trip_to' => 'Klang',
            'receipt' => UploadedFile::fake()->create('toll.pdf', 40, 'application/pdf'),
        ]);
    }

    /** @return list<string> the ids of the Claims group's children in this person's nav */
    private function claimsMenu(Employee $e): array
    {
        $nav = $this->as($e)->get('/app/claims')->assertOk()->viewData('nav');
        $group = collect($nav)->firstWhere('id', 'claims-hub');

        return $group ? array_column($group['children'], 'id') : [];
    }

    public function test_menu_children_follow_the_role(): void
    {
        $this->assertSame([], $this->claimsMenu($this->member('employee')));
        $this->assertSame([], $this->claimsMenu($this->member('manager')));
        $this->assertSame(['claims-settings', 'claims-approvals', 'claims-all'], $this->claimsMenu($this->member('management')));
        $this->assertSame(['claims-settings', 'claims-approvals', 'claims-all'], $this->claimsMenu($this->member('hr')));

        // My Work > Claims stays for everyone.
        foreach (['employee', 'manager', 'hr'] as $role) {
            $this->assertNotNull(collect($this->as($this->member($role))->get('/app/claims')->viewData('nav'))->firstWhere('id', 'claims'));
        }
    }

    public function test_my_work_claims_link_stays_and_only_one_entry_is_highlighted(): void
    {
        $hr = $this->member('hr');

        $nav = collect($this->as($hr)->get('/app/claims-all')->assertOk()->viewData('nav'));
        $this->assertNotNull($nav->firstWhere('id', 'claims'));
        $this->assertFalse($nav->firstWhere('id', 'claims')['active']);
        $active = $nav->flatMap(fn ($i) => array_merge([$i], $i['children']))->filter(fn ($i) => $i['active'])->pluck('id')->all();
        $this->assertSame(['claims-all'], $active);

        $nav = collect($this->as($hr)->get('/app/claims')->assertOk()->viewData('nav'));
        $active = $nav->flatMap(fn ($i) => array_merge([$i], $i['children']))->filter(fn ($i) => $i['active'])->pluck('id')->all();
        $this->assertSame(['claims'], $active);
    }

    public function test_children_open_the_existing_screen_on_their_tab_and_old_links_still_work(): void
    {
        $hr = $this->member('hr');

        $this->as($hr)->get('/app/claims-all')->assertOk()->assertViewIs('screens.claims')->assertSee("tab: 'all'", false);
        $this->as($hr)->get('/app/claims-approvals')->assertOk()->assertSee("tab: 'approvals'", false);
        $this->as($hr)->get('/app/claims')->assertOk();
        $this->as($hr)->get('/app/claim-approvals')->assertOk();
        $this->as($hr)->get('/app/claims?tab=all')->assertOk()->assertSee("tab: 'all'", false);
    }

    public function test_screens_are_gated_by_role(): void
    {
        $employee = $this->member('employee');
        $manager = $this->member('manager');

        $this->as($employee)->get('/app/claims')->assertOk();
        $this->as($employee)->get('/app/claims-approvals')->assertForbidden();
        $this->as($employee)->get('/app/claims-all')->assertForbidden();
        $this->as($employee)->get('/app/claims-settings')->assertForbidden();
        $this->as($employee)->post('/app/claims/settings', $this->validSettings())->assertForbidden();

        // A manager still verifies on My Work > Claims; the HR menu is not theirs.
        $this->as($manager)->get('/app/claims?tab=approvals')->assertOk()->assertSee("tab: 'approvals'", false);
        $this->as($manager)->get('/app/claims-approvals')->assertForbidden();
        $this->as($manager)->get('/app/claims-all')->assertForbidden();
        $this->as($manager)->get('/app/claims-settings')->assertForbidden();
        $this->as($manager)->post('/app/claims/settings', $this->validSettings())->assertForbidden();
    }

    public function test_module_off_hides_the_group_and_blocks_every_page(): void
    {
        $hr = $this->member('hr');
        app(FeatureManager::class)->setTenant($this->tenant, 'module.claims', false);

        $nav = $this->as($hr)->get('/app/dash')->assertOk()->viewData('nav');
        $this->assertNull(collect($nav)->firstWhere('id', 'claims-hub'));
        foreach (['claims-approvals', 'claims-all', 'claims-settings'] as $screen) {
            $this->as($hr)->get("/app/{$screen}")->assertNotFound();
        }
        $this->as($hr)->post('/app/claims/settings', $this->validSettings())->assertNotFound();
    }

    public function test_hr_saves_the_settings_and_it_is_audited(): void
    {
        $hr = $this->member('hr');

        $this->as($hr)->get('/app/claims-settings')->assertOk()->assertSee('value="25"', false)->assertSee('0.60');
        $this->as($hr)->post('/app/claims/settings', $this->validSettings())->assertRedirect('/app/claims-settings')->assertSessionHasNoErrors();

        $features = app(FeatureManager::class);
        $this->assertSame(20.0, (float) $features->value($this->tenant, 'claims.cutoff_day'));
        $this->assertSame(800.0, (float) $features->value($this->tenant, 'claims.medical_cap'));
        $this->assertSame(['car' => 0.7, 'motorcycle' => 0.35], Claim::currentMileageRates($this->tenant));
        $this->assertDatabaseHas('audit_logs', ['action' => 'Updated claims setting']);
        $this->assertSame(4, AuditLog::where('action', 'Updated claims setting')->count());
    }

    public function test_limits_are_refused(): void
    {
        $hr = $this->member('management');

        foreach ([
            ['claims_cutoff_day' => '0'], ['claims_cutoff_day' => '29'], ['claims_cutoff_day' => '2.5'],
            ['claims_medical_cap' => '-1'], ['claims_mileage_rate_car' => '0.01'], ['claims_mileage_rate_car' => '5.01'],
            ['claims_mileage_rate_motorcycle' => '0.333'], ['claims_mileage_rate_motorcycle' => ''],
        ] as $bad) {
            $this->as($hr)->post('/app/claims/settings', $this->validSettings($bad))->assertSessionHasErrors(array_key_first($bad));
        }
        $this->assertSame(0, TenantFeature::where('tenant_id', $this->tenant->id)->where('key', 'like', 'claims.%')->count());
    }

    public function test_a_locked_setting_shows_locked_and_the_server_refuses_it(): void
    {
        $hr = $this->member('hr');
        app(FeatureManager::class)->setPlatform('claims.mileage_rate_car', 0.6, true);

        $this->as($hr)->get('/app/claims-settings')->assertOk()->assertSee('Locked');
        $this->as($hr)->post('/app/claims/settings', $this->validSettings())->assertSessionHasErrors('claims_mileage_rate_car');
        $this->assertSame(0.6, Claim::currentMileageRates($this->tenant)['car']);

        // Unchanged, the locked value does not block saving the others.
        $this->as($hr)->post('/app/claims/settings', $this->validSettings(['claims_mileage_rate_car' => '0.60']))->assertSessionHasNoErrors();
        $this->assertSame(0.35, Claim::currentMileageRates($this->tenant)['motorcycle']);
    }

    public function test_one_company_never_changes_or_sees_another_companys_values(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $otherHr = $this->member('hr', $other);
        $hr = $this->member('hr');

        $this->as($otherHr)->post('/app/claims/settings', $this->validSettings(['claims_mileage_rate_car' => '1.50']))->assertSessionHasNoErrors();

        $this->assertSame(['car' => 0.6, 'motorcycle' => 0.3], Claim::currentMileageRates($this->tenant));
        $this->as($hr)->get('/app/claims-settings')->assertOk()->assertDontSee('1.50');
    }

    public function test_a_rate_change_prices_new_claims_only_and_leaves_old_claims_and_their_pdf_alone(): void
    {
        $manager = $this->member('manager');
        $employee = $this->member('employee', null, $manager->id);
        $hr = $this->member('hr');

        $this->fileMileage($employee, 'Before')->assertSessionHasNoErrors();
        // A claim from before rates were stored: no mileage_rate, priced at the old 0.60.
        $legacy = $employee->claims()->create(['tenant_id' => $this->tenant->id, 'type' => 'mileage', 'title' => 'Legacy', 'amount' => 60, 'vehicle' => 'car', 'distance_km' => 100, 'date' => '2026-09-05', 'status' => 'submitted']);
        $pdfBefore = $this->as($employee)->get("/app/claims/form/{$employee->id}?month=2026-09")->assertOk();
        $html = fn () => view('pdf.claim-form', ['employee' => $employee, 'claims' => $employee->claims()->whereIn('title', ['Before', 'Legacy'])->orderBy('date')->get(), 'month' => now()->setDate(2026, 9, 1), 'rates' => Claim::currentMileageRates($this->tenant)])->render();
        $htmlBefore = $html();

        // Only the car rate moves: the header's motorcycle rate has no trip to read from, so it shows today's rate.
        $this->as($hr)->post('/app/claims/settings', $this->validSettings(['claims_mileage_rate_car' => '0.80', 'claims_mileage_rate_motorcycle' => '0.30']))->assertSessionHasNoErrors();
        $this->fileMileage($employee, 'After')->assertSessionHasNoErrors();

        $before = Claim::where('title', 'Before')->firstOrFail();
        $this->assertSame(60.0, $before->amount);
        $this->assertSame(0.6, $before->rateUsed());
        $this->assertSame(0.6, $legacy->fresh()->rateUsed());
        $this->assertSame(60.0, $legacy->fresh()->amount);
        $this->assertSame($htmlBefore, $html());
        $this->assertStringContainsString('Kereta : RM0.60/KM', $htmlBefore);
        $this->assertStringStartsWith('%PDF', $pdfBefore->getContent());

        $after = Claim::where('title', 'After')->firstOrFail();
        $this->assertSame(80.0, $after->amount);
        $this->assertSame(0.8, $after->rateUsed());
        $afterHtml = view('pdf.claim-form', ['employee' => $employee, 'claims' => collect([$after]), 'month' => now()->setDate(2026, 9, 1), 'rates' => Claim::currentMileageRates($this->tenant)])->render();
        $this->assertStringContainsString('0.80', $afterHtml);
    }

    public function test_saving_features_keeps_the_claims_values_and_the_card_links_to_the_page(): void
    {
        $hr = $this->member('hr');
        $this->as($hr)->post('/app/claims/settings', $this->validSettings())->assertSessionHasNoErrors();

        $this->as($hr)->get('/app/settings')->assertOk()
            ->assertDontSee('features[claims.cutoff_day]', false)
            ->assertSee('/app/claims-settings', false);

        $this->as($hr)->post('/app/admin/features', [
            'features_present' => '1',
            'features' => ['module.leave' => '1', 'module.claims' => '1'],
        ])->assertRedirect();

        $features = app(FeatureManager::class);
        $this->assertSame(20.0, (float) $features->value($this->tenant, 'claims.cutoff_day'));
        $this->assertSame(800.0, (float) $features->value($this->tenant, 'claims.medical_cap'));
        $this->assertSame(['car' => 0.7, 'motorcycle' => 0.35], Claim::currentMileageRates($this->tenant));
    }

    public function test_the_super_admin_matrix_takes_a_rate_in_sen(): void
    {
        $super = User::create(['name' => 'Platform', 'email' => 'super@example.com', 'password' => Hash::make('password')]);
        $super->forceFill(['is_super_admin' => true])->save();

        $this->actingAs($super)->get('/admin/companies/acme/features')->assertOk()->assertSee('step="0.01"', false);
    }
}
