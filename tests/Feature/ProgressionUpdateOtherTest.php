<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeProgression;
use App\Models\Position;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Progression > Update: the "Others (please specify)" / "Lain-lain (nyatakan)" update type. */
class ProgressionUpdateOtherTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
    }

    private function login(string $role): Employee
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);
        $employee = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id,
            'name' => ucfirst($role), 'status' => 'active', 'workload' => 'green', 'joined_at' => '2025-01-06',
        ]);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $employee;
    }

    private function emp(string $name, array $attrs = []): Employee
    {
        return Employee::create(array_merge([
            'tenant_id' => $this->tenant->id, 'name' => $name, 'status' => 'active', 'workload' => 'green',
            'joined_at' => '2026-01-05', 'salary' => 3000, 'section' => 'Ops',
        ], $attrs));
    }

    public function test_a_note_alone_saves_a_timeline_row_and_an_audit_entry_and_changes_nothing_else(): void
    {
        $this->login('hr');
        $e = $this->emp('Adibah');
        $before = $e->fresh()->only(['section', 'salary', 'status', 'position_id', 'department_id']);

        $this->post("/app/progression/{$e->id}/update", ['effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => 'Tukar nombor telefon pejabat'])
            ->assertRedirect("/app/progression?emp={$e->id}&action=update")->assertSessionHasNoErrors();

        $row = EmployeeProgression::where('employee_id', $e->id)->where('type', 'updated')->sole();
        $this->assertSame('other', $row->snapshot['update_type']);
        $this->assertSame('Tukar nombor telefon pejabat', $row->snapshot['update_type_other']);
        $this->assertSame([], $row->changed_fields);
        $this->assertSame($before, $e->fresh()->only(['section', 'salary', 'status', 'position_id', 'department_id']));
        $this->assertDatabaseHas('audit_logs', ['action' => 'Updated employment record', 'target' => 'Adibah · Others: Tukar nombor telefon pejabat']);
        $this->assertDatabaseCount('individual_transactions', 0);
    }

    public function test_a_note_with_a_position_change_saves_both(): void
    {
        $this->login('hr');
        $e = $this->emp('Adibah');
        $p = Position::create(['tenant_id' => $this->tenant->id, 'title' => 'Lead', 'status' => 'active']);

        $this->post("/app/progression/{$e->id}/update", ['effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => 'Pelantikan ketua', 'position_id' => $p->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($p->id, $e->fresh()->position_id);
        $row = $e->progressions()->first();
        $this->assertContains('position', $row->changed_fields);
        $this->assertNotContains('update_type_other', $row->changed_fields);
        $this->assertSame('Pelantikan ketua', $row->snapshot['update_type_other']);
    }

    public function test_management_as_a_pay_role_may_set_salary_here(): void
    {
        $this->login('management');
        $e = $this->emp('Adibah');

        $this->post("/app/progression/{$e->id}/update", ['effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => 'Nota', 'salary' => 9000])
            ->assertSessionHasNoErrors();

        $this->assertSame(9000.0, (float) $e->fresh()->salary);
        $this->assertSame(1, $e->progressions()->count());
    }

    public function test_a_missing_or_too_long_note_is_refused_in_both_languages_and_kept(): void
    {
        $this->login('hr');
        $e = $this->emp('Adibah');

        $this->from("/app/progression?emp={$e->id}&action=update")
            ->post("/app/progression/{$e->id}/update", ['effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => ''])
            ->assertSessionHasErrors(['update_type_other' => 'Please specify the update type for Others.']);
        $this->withUnencryptedCookie('amanahku-lang', 'ms')
            ->post("/app/progression/{$e->id}/update", ['effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => str_repeat('a', 151)])
            ->assertSessionHasErrors(['update_type_other' => 'Jenis kemas kini Lain-lain tidak boleh melebihi 150 aksara.'])
            ->assertSessionHasInput('update_type_other', str_repeat('a', 151));
        $this->assertSame(0, $e->progressions()->count());
    }

    public function test_the_other_four_types_still_save_nothing_when_no_field_changed(): void
    {
        $this->login('hr');
        $e = $this->emp('Adibah');

        foreach (['increment', 'promotion', 'role_transfer', 'salary_adjustment'] as $type) {
            $this->post("/app/progression/{$e->id}/update", ['effective_on' => '2026-03-01', 'update_type' => $type, 'update_type_other' => 'ignored'])->assertSessionHasNoErrors();
        }

        $this->assertSame(0, $e->progressions()->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'Updated employment record']);
    }

    public function test_the_note_is_escaped_on_the_timeline_and_the_history(): void
    {
        $this->login('hr');
        $e = $this->emp('Adibah');
        $this->post("/app/progression/{$e->id}/update", ['effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => '<b>x</b> & "y"'])->assertSessionHasNoErrors();

        foreach (["/app/profile?emp={$e->id}&tab=timeline", "/app/progression?emp={$e->id}&action=update"] as $url) {
            $this->get($url)->assertOk()->assertDontSee('<b>x</b>', false)->assertSee('Others: &lt;b&gt;x&lt;/b&gt;', false);
        }
        // A long note without spaces wraps inside the card instead of running out of it.
        $this->get("/app/profile?emp={$e->id}&tab=timeline")->assertSee('min-width:0;overflow-wrap:anywhere;', false);
    }

    public function test_the_dropdown_offers_others_with_both_labels_and_the_specify_box(): void
    {
        $this->login('hr');
        $e = $this->emp('Adibah');

        $this->get("/app/progression?emp={$e->id}&action=update")->assertOk()
            ->assertSee('value="other"', false)->assertSee('Lain-lain (nyatakan)')->assertSee('Kenaikan Pangkat')->assertSee('name="update_type_other"', false);
        $this->get('/app/progression?batch=update')->assertOk()
            ->assertSee('value="other"', false)->assertSee('name="update_type_other"', false);
    }

    public function test_batch_saves_the_note_for_everyone_selected_even_with_no_field_ticked(): void
    {
        $this->login('hr');
        $a = $this->emp('A');
        $b = $this->emp('B');

        $this->post('/app/progression/batch/update', ['employee_ids' => [$a->id, $b->id], 'effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => 'Kemas kini alamat'])
            ->assertRedirect('/app/progression?batch=update')->assertSessionHasNoErrors()
            ->assertSessionHas('ok', fn (string $msg) => str_contains($msg, 'saved for 2 staff'));

        $rows = EmployeeProgression::where('type', 'updated')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['Kemas kini alamat', 'Kemas kini alamat'], $rows->pluck('snapshot.update_type_other')->all());
        $this->assertSame(2, AuditLog::where('action', 'Updated employment record')->count());
    }

    public function test_batch_still_needs_a_field_for_the_other_types_and_a_note_for_others(): void
    {
        $this->login('hr');
        $a = $this->emp('A');

        $this->post('/app/progression/batch/update', ['employee_ids' => [$a->id], 'effective_on' => '2026-03-01', 'update_type' => 'promotion'])->assertSessionHasErrors('fields');
        $this->post('/app/progression/batch/update', ['employee_ids' => [$a->id], 'effective_on' => '2026-03-01', 'update_type' => 'other'])->assertSessionHasErrors('update_type_other');
        $this->assertSame(0, EmployeeProgression::where('type', 'updated')->count());
    }

    public function test_manager_and_employee_are_refused_as_today(): void
    {
        $e = $this->emp('Adibah');
        foreach (['manager', 'employee'] as $role) {
            $this->login($role);
            $this->post("/app/progression/{$e->id}/update", ['effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => 'Nota'])->assertForbidden();
            $this->post('/app/progression/batch/update', ['employee_ids' => [$e->id], 'effective_on' => '2026-03-01', 'update_type' => 'other', 'update_type_other' => 'Nota'])->assertForbidden();
        }
        $this->assertSame(0, EmployeeProgression::count());
    }
}
