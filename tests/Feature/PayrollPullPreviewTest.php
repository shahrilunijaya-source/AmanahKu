<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\FixedTransaction;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Process Payroll step 1 "Lihat": the preview of each pull (PayrollController::pullPreview)
 * reads through the same helpers as buildMonthlyPayslips, and HR's notes per person per
 * source are kept on the run (payroll_runs.pull_remarks), never on the payslip.
 */
class PayrollPullPreviewTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private Employee $worker;

    private Employee $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00'));
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        PayrollItem::seedFor($this->tenant);
        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->worker = $this->employee('Worker');
        $this->other = $this->employee('Other');
    }

    private function employee(string $name, ?Tenant $tenant = null): Employee
    {
        $tid = ($tenant ?? $this->tenant)->id;
        $emp = Employee::create(['tenant_id' => $tid, 'name' => $name, 'staff_id' => 'AC-'.$name, 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => '2020-01-01', 'salary' => 3100, 'marital_status' => 'single']);
        SalaryStructure::forceCreate(['tenant_id' => $tid, 'employee_id' => $emp->id, 'basic_salary' => 3100, 'nationality' => 'citizen',
            'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG'.$emp->id]);

        return $emp;
    }

    private function actingHr(): self
    {
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    /** One of everything a December run can pull for the worker, and clock ins for the other. */
    private function seedPulls(): void
    {
        $item = PayrollItem::where('tenant_id', $this->tenant->id)->where('type', 'earning')->firstOrFail();
        FixedTransaction::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'payroll_item_id' => $item->id,
            'amount' => 250, 'start_period' => '2026-01', 'prorate' => false]);
        OvertimeRequest::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'ot_date' => '2026-12-12',
            'hours' => 4, 'rate_multiplier' => '1.50', 'reason' => 'Stock take', 'status' => 'approved']);
        // Outside the period: never pulled, never previewed.
        OvertimeRequest::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'ot_date' => '2026-11-12',
            'hours' => 2, 'rate_multiplier' => '1.50', 'reason' => 'Old', 'status' => 'approved']);
        // Submitted before December's claims cut-off, so December pays it.
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'type' => 'travel', 'title' => 'Site visit',
            'amount' => 84.5, 'date' => '2026-12-02', 'status' => 'approved'])->forceFill(['created_at' => '2026-12-03 10:00:00'])->save();
        // Submitted after the cut-off: waits for January in the run, so not in the preview either.
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'type' => 'travel', 'title' => 'Late',
            'amount' => 12, 'date' => '2026-12-30', 'status' => 'approved']);
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'type' => 'travel', 'title' => 'Not approved',
            'amount' => 10, 'date' => '2026-12-02', 'status' => 'submitted']);
        $type = LeaveType::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => 'Cuti Tanpa Gaji'], ['entitlement' => 0, 'is_unpaid' => true]);
        LeaveRequest::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $this->worker->id, 'leave_type_id' => $type->id,
            'date_from' => '2026-12-21', 'date_to' => '2026-12-22', 'days' => 2, 'status' => 'approved']);
        for ($d = CarbonImmutable::parse('2026-12-01'); $d->month === 12; $d = $d->addDay()) {
            if ($d->isWeekday()) {
                foreach ([$this->worker, $this->other] as $e) {
                    if ($e->is($this->worker) && in_array($d->toDateString(), ['2026-12-03', '2026-12-17', '2026-12-21', '2026-12-22'], true)) {
                        continue;
                    }
                    AttendanceRecord::create(['tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'date' => $d->toDateString(),
                        'clock_in' => '09:00:00', 'clock_out' => '18:00:00', 'worked_minutes' => 540, 'status' => 'on_time']);
                }
            }
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function preview(string $kind = 'monthly', ?int $employeeId = null): array
    {
        return $this->actingHr()->getJson(route('payroll.pull-preview', ['period' => '2026-12', 'kind' => $kind, 'employee_id' => $employeeId]))
            ->assertOk()->json('sources');
    }

    /** @return list<int> */
    private function previewIds(array $sources, string $source, Employee $employee): array
    {
        return collect(collect($sources[$source])->firstWhere('id', $employee->id)['items'] ?? [])->pluck('id')->sort()->values()->all();
    }

    public function test_the_preview_is_exactly_what_the_run_then_pulls_for_every_source(): void
    {
        $this->seedPulls();
        $sources = $this->preview();
        $absent = collect($this->actingHr()->getJson(route('payroll.absent-days', ['period' => '2026-12', 'kind' => 'monthly']))->json('people'))->firstWhere('id', $this->worker->id);
        $absentDays = collect($absent['days'])->pluck('date')->all();

        // Only the worker has anything; the other person is not listed under any source.
        foreach (PayrollRun::PULL_SOURCES as $source) {
            $this->assertSame([$this->worker->id], collect($sources[$source])->pluck('id')->all(), $source);
        }
        $this->assertSame(84.5, $sources['claims'][0]['items'][0]['qty']);
        $this->assertSame('Site visit', $sources['claims'][0]['items'][0]['label']);
        $this->assertSame(['2026-12-12'], array_column($sources['overtime'][0]['items'], 'date'));
        $this->assertSame(['2026-12-03', '2026-12-17'], $absentDays);
        // Every listed day needs HR's decision before a run (SPEC-20261229-absent-remark): both Unpaid here.
        $this->actingHr()->postJson(route('payroll.absent-days.decide'), ['period' => '2026-12', 'decision' => 'unpaid',
            'days' => array_map(fn (string $d) => ['employee_id' => $this->worker->id, 'date' => $d], $absentDays)])->assertOk();

        $this->actingHr()->post(route('payroll.runs.create'), [
            'period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31',
            'pull_fixed' => '1', 'pull_claims' => '1', 'pull_overtime' => '1', 'pull_unpaid' => '1', 'pull_absent' => '1',
            'absent_days' => [$this->worker->id => $absentDays],
        ])->assertSessionHasNoErrors();
        $slip = Payslip::where('employee_id', $this->worker->id)->firstOrFail();

        $this->assertSame($this->previewIds($sources, 'claims', $this->worker), collect($slip->claim_ids)->sort()->values()->all());
        $this->assertSame($this->previewIds($sources, 'overtime', $this->worker), collect($slip->overtime_request_ids)->sort()->values()->all());
        $this->assertSame($this->previewIds($sources, 'unpaid', $this->worker), collect($slip->unpaid_leave_request_ids)->sort()->values()->all());
        $this->assertEqualsWithDelta(array_sum(array_column($sources['overtime'][0]['items'], 'qty')), $slip->pulled_overtime_hours, 0.001);
        $this->assertSame($absentDays, $slip->absent_dates);
        $fixedLines = $slip->lines()->where('source', 'fixed-transaction')->get();
        $this->assertSame(array_column($sources['fixed'][0]['items'], 'label'), $fixedLines->pluck('name')->all());
        $this->assertEqualsWithDelta(array_sum(array_column($sources['fixed'][0]['items'], 'qty')), (float) $fixedLines->sum('amount'), 0.001);

        // Once pulled, nothing is left to preview: the run reserved it.
        $after = $this->preview();
        foreach (['claims', 'overtime', 'unpaid'] as $source) {
            $this->assertSame([], $after[$source], $source);
        }
    }

    public function test_a_final_pay_preview_is_that_one_leaver(): void
    {
        $this->seedPulls();
        $this->worker->update(['last_working_day' => '2026-12-23']);

        $sources = $this->preview('final', $this->worker->id);
        $this->assertSame([$this->worker->id], collect($sources['claims'])->pluck('id')->all());
        // Nobody chosen, or someone with no last working day: nothing, not the whole company.
        $this->assertSame([], $this->preview('final', $this->other->id)['claims']);
    }

    public function test_the_preview_reads_only_and_is_tenant_scoped(): void
    {
        $this->seedPulls();
        $elsewhere = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'initials' => 'BE']);
        $stranger = $this->employee('Stranger', $elsewhere);
        Claim::create(['tenant_id' => $elsewhere->id, 'employee_id' => $stranger->id, 'type' => 'travel', 'title' => 'Theirs', 'amount' => 9, 'date' => '2026-12-02', 'status' => 'approved']);
        $before = [PayrollRun::count(), Payslip::count(), AuditLog::count()];

        $sources = $this->preview();
        $this->assertNotContains($stranger->id, collect($sources)->flatten(1)->pluck('id')->all());
        $this->assertSame([], $this->preview('final', $stranger->id)['claims']);
        $this->assertSame($before, [PayrollRun::count(), Payslip::count(), AuditLog::count()]);
    }

    public function test_only_hr_and_management_may_preview(): void
    {
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $staff->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $this->actingAs($staff)->withSession(['current_tenant' => $this->tenant->id])
            ->getJson(route('payroll.pull-preview', ['period' => '2026-12', 'kind' => 'monthly']))->assertForbidden();
        $this->actingHr()->getJson(route('payroll.pull-preview', ['period' => '2026-12', 'kind' => 'bonus']))->assertUnprocessable();
    }

    public function test_notes_are_saved_with_the_run_and_shown_to_hr_only(): void
    {
        $this->actingHr()->post(route('payroll.runs.create'), [
            'period' => '2026-12', 'kind' => 'monthly', 'payment_date' => '2026-12-31',
            'pull_remarks' => ['claims' => [$this->worker->id => '  Receipt checked with finance  ', $this->other->id => ''], 'unpaid' => [$this->other->id => 'Was on site']],
        ])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();

        $this->assertSame(['claims' => [$this->worker->id => 'Receipt checked with finance'], 'unpaid' => [$this->other->id => 'Was on site']], $run->pull_remarks);
        $this->assertTrue(AuditLog::where('action', 'Created payroll run')->where('target', 'like', '%pull notes: 2%')->exists());

        $this->actingHr()->get('/app/payroll-process?tab=monthly&step=results&run='.$run->id)->assertOk()
            ->assertSee('Notes from the pull preview (HR only)')->assertSee('Receipt checked with finance')->assertSee('Was on site');
        $slip = Payslip::where('employee_id', $this->worker->id)->firstOrFail();
        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $run->id, 'payslip' => $slip->id]))->assertOk()
            ->assertSee('Receipt checked with finance');
        // Never on the payslip itself.
        $this->assertStringNotContainsString('Receipt checked', json_encode($slip->fresh()->toArray()));
    }

    public function test_a_note_for_someone_outside_the_run_or_too_long_creates_nothing_and_keeps_the_input(): void
    {
        $elsewhere = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'initials' => 'BE']);
        $stranger = $this->employee('Stranger', $elsewhere);

        foreach ([
            ['claims' => [$stranger->id => 'Not ours']],
            ['claims' => [$this->other->id => 'Left out of the run']],
            ['bogus' => [$this->worker->id => 'Unknown source']],
            // Absent days have their own per-day notes elsewhere, not here.
            ['absent' => [$this->worker->id => 'Per person absent note']],
            ['claims' => [$this->worker->id => str_repeat('x', 201)]],
        ] as $remarks) {
            $this->actingHr()->from('/app/payroll-process')->post(route('payroll.runs.create'), [
                'period' => '2026-12', 'kind' => 'monthly', 'include_employee_ids' => [$this->worker->id], 'pull_remarks' => $remarks,
            ])->assertSessionHasErrors()->assertSessionHasInput('pull_remarks', $remarks);
        }
        $this->assertSame(0, PayrollRun::count());
    }
}
