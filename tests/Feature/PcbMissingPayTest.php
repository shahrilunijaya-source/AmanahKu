<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PayrollOpeningFigure;
use App\Models\PayrollPcbClear;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\PcbMissingPay;
use App\Services\Payroll\PcbYearToDate;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * PCB reminder (Adri, 29 Dec): staff whose earlier pay this year is not in AmanahKu, so PCB
 * sees too little income. A read-only list plus HR's "no other pay this year" mark.
 */
class PcbMissingPayTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->hr = $this->user('hr@example.com', 'hr');
        app(CurrentTenant::class)->set($this->tenant);
    }

    private function user(string $email, string $role, ?Tenant $tenant = null): User
    {
        $u = User::create(['name' => $email, 'email' => $email, 'password' => Hash::make('password')]);
        $u->tenants()->attach(($tenant ?? $this->tenant)->id, ['role' => $role]);

        return $u;
    }

    private function staff(string $name, ?string $joined, string $status = 'active', ?Tenant $tenant = null): Employee
    {
        $tenant ??= $this->tenant;
        $e = Employee::create(['tenant_id' => $tenant->id, 'name' => $name, 'status' => $status, 'workload' => 'green', 'joined_at' => $joined]);
        $e->salaryStructure()->create(['tenant_id' => $tenant->id, 'basic_salary' => 5000]);

        return $e;
    }

    /** One run per month, each with a payslip for these people. */
    private function pay(array $employees, array $months, string $status = 'finalized', ?Tenant $tenant = null): void
    {
        $tenant ??= $this->tenant;
        foreach ($months as $m) {
            $run = PayrollRun::create(['tenant_id' => $tenant->id, 'period' => sprintf('2026-%02d', $m)]);
            $run->forceFill(['status' => $status])->save();
            foreach ($employees as $e) {
                (new Payslip(['employee_id' => $e->id]))->forceFill(['tenant_id' => $tenant->id, 'payroll_run_id' => $run->id, 'gross' => 5000, 'pcb' => 100])->save();
            }
        }
    }

    /** @return list<string> */
    private function listed(string $period = '2026-12'): array
    {
        return array_column(app(PcbMissingPay::class)->forPeriod($period), 'name');
    }

    private function asHr(?User $as = null): self
    {
        return $this->actingAs($as ?? $this->hr)->withSession(['current_tenant' => $this->tenant->id]);
    }

    public function test_july_joiner_without_tp3_is_listed_with_the_joined_reason(): void
    {
        $e = $this->staff('Joiner', '2026-07-01');
        $this->pay([$e], range(7, 11));

        $row = app(PcbMissingPay::class)->forPeriod('2026-12')[0];
        $this->assertSame('Joiner', $row['name']);
        $this->assertTrue($row['joined']);
        $this->assertSame('Masuk 1 Jul 2026. Kalau ada gaji dari syarikat lain tahun ni, isi TP3.', $row['ms']);
        $this->assertStringContainsString('tab=experience', $row['profile_url']);
    }

    public function test_joiner_with_own_missing_months_is_told_those_too(): void
    {
        $e = $this->staff('Joiner', '2026-07-01');
        $this->pay([$e], [7, 8]);

        $this->assertStringEndsWith('Tiada gaji Sep–Nov 2026 dalam sistem juga.', app(PcbMissingPay::class)->forPeriod('2026-12')[0]['ms']);
    }

    public function test_joiner_with_tp3_is_not_listed(): void
    {
        $e = $this->staff('Joiner', '2026-07-01');
        PayrollOpeningFigure::create(['employee_id' => $e->id, 'year' => 2026, 'gross' => 30000, 'previous_employer' => 'Old Co']);

        $this->assertSame([], $this->listed());
    }

    public function test_staff_here_since_january_paid_jan_to_nov_is_not_listed(): void
    {
        $e = $this->staff('Veteran', '2020-03-01');
        $this->pay([$e], range(1, 11));

        $this->assertSame([], $this->listed());
    }

    public function test_staff_here_since_january_with_missing_months_is_listed(): void
    {
        $e = $this->staff('Veteran', '2020-03-01');
        $this->pay([$e], [5]);

        $row = app(PcbMissingPay::class)->forPeriod('2026-12')[0];
        $this->assertFalse($row['joined']);
        $this->assertSame('Tiada gaji Jan–Apr, Jun–Nov 2026 dalam sistem. Isi Angka Pembukaan Gaji.', $row['ms']);
        $this->assertStringContainsString('tab=takeon', $row['takeon_url']);
    }

    public function test_no_joined_date_goes_under_take_on_and_says_so(): void
    {
        $this->staff('Undated', null);

        $this->assertStringStartsWith('Tarikh masuk tiada. Tiada gaji Jan–Nov 2026', app(PcbMissingPay::class)->forPeriod('2026-12')[0]['ms']);
    }

    public function test_january_run_lists_nobody(): void
    {
        $this->staff('Veteran', '2020-03-01');
        $this->staff('Undated', null);

        $this->assertSame([], $this->listed('2026-01'));
    }

    public function test_draft_payslips_do_not_count_as_paid(): void
    {
        $e = $this->staff('Veteran', '2020-03-01');
        $this->pay([$e], range(1, 11), 'draft');

        $this->assertSame(['Veteran'], $this->listed());
    }

    public function test_resigned_staff_are_not_listed(): void
    {
        $this->staff('Leaver', '2020-03-01', 'resigned');

        $this->assertSame([], $this->listed());
    }

    public function test_other_tenants_staff_are_never_listed(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $this->staff('Outsider', '2020-03-01', 'active', $other);

        $this->assertSame([], $this->listed());
    }

    public function test_hr_clears_a_person_and_undo_brings_them_back_with_audit_lines(): void
    {
        $e = $this->staff('First Job', '2026-07-01');

        $this->asHr()->post('/app/payroll/pcb-clear', ['employee_id' => $e->id, 'year' => 2026])->assertRedirect();
        $this->assertSame([], $this->listed());
        $this->assertTrue(AuditLog::where('action', 'Marked no other pay this year (PCB reminder)')->exists());

        $this->asHr()->post('/app/payroll/pcb-clear/undo', ['employee_id' => $e->id, 'year' => 2026])->assertRedirect();
        $this->assertSame(['First Job'], $this->listed());
        $this->assertTrue(AuditLog::where('action', 'Undid no other pay this year (PCB reminder)')->exists());
    }

    public function test_staff_and_manager_roles_get_403_on_the_button(): void
    {
        $e = $this->staff('First Job', '2026-07-01');
        foreach (['employee', 'manager'] as $role) {
            $this->asHr($this->user($role.'@example.com', $role))->post('/app/payroll/pcb-clear', ['employee_id' => $e->id, 'year' => 2026])->assertForbidden();
            $this->asHr($this->user($role.'2@example.com', $role))->post('/app/payroll/pcb-clear/undo', ['employee_id' => $e->id, 'year' => 2026])->assertForbidden();
        }
        $this->assertSame(0, PayrollPcbClear::count());
    }

    public function test_another_tenants_employee_cannot_be_cleared(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $outsider = $this->staff('Outsider', '2020-03-01', 'active', $other);

        $this->asHr()->post('/app/payroll/pcb-clear', ['employee_id' => $outsider->id, 'year' => 2026])->assertSessionHasErrors('employee_id');
        $this->assertSame(0, PayrollPcbClear::withoutGlobalScopes()->count());
    }

    public function test_clearing_changes_no_pcb_figure_or_opening_row(): void
    {
        $e = $this->staff('Joiner', '2026-07-01');
        $this->pay([$e], range(7, 11));
        $before = app(PcbYearToDate::class)->forPeriod($e, '2026-12');

        $this->asHr()->post('/app/payroll/pcb-clear', ['employee_id' => $e->id, 'year' => 2026]);

        app(CurrentTenant::class)->set($this->tenant);
        $this->assertSame($before, app(PcbYearToDate::class)->forPeriod($e, '2026-12'));
        $this->assertSame(0, PayrollOpeningFigure::count());
        $this->assertSame(500.0, (float) Payslip::sum('pcb'));
    }

    public function test_query_count_does_not_grow_per_person(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(PcbMissingPay::class)->forYear(2026);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $a = $this->staff('A', '2020-03-01');
        $this->pay([$a], [5]);
        $few = $count();
        foreach (range(1, 8) as $i) {
            $this->staff('More '.$i, $i % 2 ? '2026-06-01' : null);
        }
        $this->assertSame($few, $count());
    }

    public function test_take_on_tab_shows_the_box_count_and_mark_and_wizard_shows_the_warning(): void
    {
        $this->travelTo('2026-12-29 10:00');
        foreach (range(1, 8) as $i) {
            $this->staff('Person '.$i, '2020-03-01');
        }

        $this->asHr()->get('/app/payroll-transaction?tab=takeon')->assertOk()
            ->assertSee('PCB 8 staf mungkin terlalu rendah', false)
            ->assertSee('Tiada gaji lain tahun ini')
            ->assertSee('lagi 2')
            ->assertSee('PCB rendah');
        $this->asHr()->get('/app/payroll-process')->assertOk()
            ->assertSee('mungkin terlalu rendah.', false)
            ->assertSee('Tiada gaji Jan–Nov 2026 dalam sistem.', false);
    }
}
