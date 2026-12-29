<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** 'resigned' is set only by Resign and left only through Rehire: a profile save or staff import never flips it. */
class ResignedStatusKeptTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
        $user = User::create(['name' => 'Hr', 'email' => 'hr@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => 'Hr', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2015-01-05']);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);
    }

    private function staff(string $name, array $attrs = []): Employee
    {
        return Employee::create(array_merge([
            'tenant_id' => $this->tenant->id, 'name' => $name, 'status' => 'active', 'workload' => 'green', 'joined_at' => '2019-04-01',
        ], $attrs));
    }

    /** @return array<string, mixed> */
    private function form(Employee $e, string $status, array $extra = []): array
    {
        return $extra + ['name' => $e->name, 'status' => $status, 'staff_id' => $e->staff_id, 'joined_at' => $e->joined_at?->toDateString()];
    }

    public function test_a_resigned_person_keeps_the_status_on_a_profile_save_and_other_fields_still_save(): void
    {
        $e = $this->staff('Daniel Lee', ['status' => 'resigned', 'resigned_at' => '2026-10-31', 'last_working_day' => '2026-11-30']);

        $this->get("/app/profile?emp={$e->id}")->assertOk()
            ->assertSee('name="status" value="resigned"', false)->assertDontSee('<select name="status"', false)
            ->assertSee('Kemajuan Kerjaya > Ambil Semula', false)->assertSee('action=rehire', false);

        $this->post(route('employees.update', $e), $this->form($e, 'active', ['nickname' => 'Dan']))->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame(['resigned', 'Dan'], [$e->status, $e->nickname]);
    }

    public function test_a_person_serving_notice_keeps_their_status_and_cannot_be_made_resigned_from_the_profile(): void
    {
        $e = $this->staff('Serving Notice', ['resigned_at' => '2026-12-01', 'last_working_day' => '2027-02-28']);

        $this->get("/app/profile?emp={$e->id}")->assertOk()->assertSee('<select name="status"', false);
        $this->post(route('employees.update', $e), $this->form($e, 'active', ['nickname' => 'SN']))->assertSessionHasNoErrors();
        $this->assertSame('active', $e->refresh()->status);
        $this->post(route('employees.update', $e), $this->form($e, 'resigned'))->assertSessionHasNoErrors();
        $this->assertSame('active', $e->refresh()->status);
        $this->post(route('employees.update', $e), $this->form($e, 'on_leave'))->assertSessionHasNoErrors();
        $this->assertSame('on_leave', $e->refresh()->status);
    }

    public function test_the_staff_import_never_flips_resigned_either_way(): void
    {
        $gone = $this->staff('Daniel Lee', ['status' => 'resigned', 'resigned_at' => '2026-10-31', 'last_working_day' => '2026-11-30']);
        $here = $this->staff('Tan Wei Ming');
        $prob = $this->staff('Farah Aziz', ['status' => 'probation']);

        $csv = "name,status\nDaniel Lee,active\nTan Wei Ming,resigned\nFarah Aziz,active\n";
        $this->post('/app/employees/import', ['file' => UploadedFile::fake()->createWithContent('staff.csv', $csv)])->assertRedirect();

        $this->assertSame(['resigned', 'active', 'active'], [$gone->refresh()->status, $here->refresh()->status, $prob->refresh()->status]);
        $notes = collect(session('import_report'))->keyBy('name')->map(fn (array $r) => $r['notes']);
        $this->assertContains('Status not changed: a resigned person returns only through Progression > Rehire.', $notes['Daniel Lee']);
        $this->assertContains('Status not changed to resigned: record the resignation on their profile.', $notes['Tan Wei Ming']);
    }
}
