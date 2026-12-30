<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\FixedTransaction;
use App\Models\IndividualTransaction;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * SPEC-20261230 part B: Final Pay for several leavers in one press. One draft final pay run per
 * person, built exactly as one at a time; everyone checked first, every problem named, all or nothing.
 */
class PayrollFinalBatchTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        PayrollItem::seedFor($this->tenant);
        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function employee(string $name, float $salary = 3000, array $attributes = [], ?Tenant $tenant = null, bool $structure = true): Employee
    {
        $tenantId = ($tenant ?? $this->tenant)->id;
        $emp = Employee::create(array_merge([
            'tenant_id' => $tenantId, 'name' => $name, 'staff_id' => 'AC-'.$name, 'status' => 'active', 'workload' => 'green',
            'nric' => '880101-14-5500', 'date_of_birth' => '1988-01-01', 'joined_at' => '2020-01-01', 'salary' => $salary, 'marital_status' => 'single',
        ], $attributes));
        if ($structure) {
            SalaryStructure::forceCreate(['tenant_id' => $tenantId, 'employee_id' => $emp->id, 'basic_salary' => $salary, 'nationality' => 'citizen',
                'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'epf_no' => '1', 'socso_no' => '1', 'tax_no' => 'SG'.$emp->id]);
        }

        return $emp;
    }

    private function leaver(string $name, string $lastDay = '2026-06-15', float $salary = 3000): Employee
    {
        return $this->employee($name, $salary, ['last_working_day' => $lastDay]);
    }

    /**
     * @param  list<Employee|int>  $people
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(array $people, array $extra = []): array
    {
        return array_merge([
            'period' => '2026-06',
            'leavers' => array_map(fn (Employee|int $p) => ['employee_id' => $p instanceof Employee ? $p->id : $p], $people),
        ], $extra);
    }

    private function queueOneOff(Employee $employee, float $amount, string $period = '2026-06'): void
    {
        (new IndividualTransaction)->forceFill([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'payroll_item_id' => PayrollItem::where('tenant_id', $this->tenant->id)->where('code', 'other-addition')->value('id'),
            'period' => $period,
            'amount' => $amount,
        ])->save();
    }

    public function test_one_leaver_works_as_before(): void
    {
        $aida = $this->leaver('Aida');

        $response = $this->post(route('payroll.runs.final'), $this->payload([$aida]))->assertSessionHasNoErrors();

        $run = PayrollRun::where('kind', 'final')->sole();
        $response->assertRedirect(route('app.screen', ['screen' => 'payroll-process', 'tab' => 'monthly', 'step' => 'results', 'run' => $run->id]));
        $this->assertSame($aida->id, $run->employee_id);
        $this->assertSame('2026-06', $run->period);
        $this->assertSame('June 2026 final pay', $run->label);
        $slip = $run->payslips()->sole();
        // 30-day June, 15 days served: RM3,000 / 30 × 15 (EA s.18A); paid on the last working day (EA s.20).
        $this->assertSame(1500.0, (float) $slip->basic);
        $this->assertSame('2026-06-15', $run->payment_date?->toDateString());
    }

    public function test_three_leavers_get_one_draft_each_and_a_list_linked_to_each_review(): void
    {
        $people = [$this->leaver('Aida'), $this->leaver('Bakar', '2026-06-20'), $this->leaver('Chong', '2026-06-30')];

        $response = $this->post(route('payroll.runs.final'), $this->payload($people))->assertSessionHasNoErrors();

        $runs = PayrollRun::where('kind', 'final')->orderBy('id')->get();
        $this->assertCount(3, $runs);
        $this->assertSame(collect($people)->pluck('id')->sort()->values()->all(), $runs->pluck('employee_id')->sort()->values()->all());
        foreach ($runs as $run) {
            $this->assertSame('draft', $run->status);
            $this->assertSame([$run->employee_id], $run->payslips()->pluck('employee_id')->all());
        }
        $response->assertRedirect(route('app.screen', ['screen' => 'payroll-process', 'tab' => 'monthly', 'step' => 'results', 'runs' => $runs->pluck('id')->implode(',')]));
        $this->assertSame(1, AuditLog::where('action', 'Created final pay runs together')->count());
        $this->assertSame(3, AuditLog::where('action', 'Created payroll run')->count());

        $page = $this->get($response->headers->get('Location'))->assertOk();
        foreach ($runs as $run) {
            $page->assertSee(route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $run->id]));
        }
        $page->assertSee('Aida')->assertSee('Bakar')->assertSee('Chong')->assertSee('data-final-results', false);
    }

    public function test_eight_leavers_in_one_press(): void
    {
        $people = array_map(fn (int $i) => $this->leaver('Leaver '.$i, '2026-06-'.str_pad((string) (10 + $i), 2, '0', STR_PAD_LEFT)), range(1, 8));

        $this->post(route('payroll.runs.final'), $this->payload($people))->assertSessionHasNoErrors();

        $this->assertSame(8, PayrollRun::where('kind', 'final')->count());
        $this->assertSame(8, Payslip::count());
    }

    public function test_an_earlier_month_needs_the_double_pay_confirmation_and_each_run_is_its_own_month(): void
    {
        $june = $this->leaver('Aida', '2026-06-15');
        $may = $this->leaver('Mei', '2026-05-20');

        $this->post(route('payroll.runs.final'), $this->payload([$june, $may]))
            ->assertSessionHasErrors('leavers')
            ->assertSessionHas('final_problems', fn (array $p) => array_keys($p['people']) === [$may->id]
                && str_contains($p['people'][$may->id][0][0], 'May 2026') && str_contains($p['people'][$may->id][0][1], 'Mei 2026'));
        $this->assertSame(0, PayrollRun::count());

        $this->post(route('payroll.runs.final'), $this->payload([$june, $may], ['confirm_earlier' => '1']))->assertSessionHasNoErrors();

        $this->assertSame(['2026-05' => $may->id, '2026-06' => $june->id], PayrollRun::where('kind', 'final')->pluck('employee_id', 'period')->sortKeys()->all());
    }

    public function test_every_problem_is_named_and_nothing_is_created(): void
    {
        $ok = $this->leaver('Aida');
        $inMonthly = $this->leaver('Bakar');
        $noBank = $this->leaver('Chong');
        $noBank->salaryStructure->update(['bank_account_no' => null]);
        $noStructure = $this->employee('Dina', 3000, ['last_working_day' => '2026-06-15'], null, false);
        $hasDraft = $this->leaver('Ehsan');
        $paidOut = $this->leaver('Farid');
        // Bakar is in the June monthly run; Ehsan has a draft final run; Farid was paid out already.
        $monthly = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-06', 'kind' => 'monthly', 'label' => 'June 2026', 'status' => 'draft']);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $monthly->id, 'employee_id' => $inMonthly->id, 'basic' => 3000, 'gross' => 3000, 'net_pay' => 3000]);
        $this->post(route('payroll.runs.final'), $this->payload([$hasDraft]))->assertSessionHasNoErrors();
        $paidOut->forceFill(['final_pay_run_id' => PayrollRun::where('kind', 'final')->value('id')])->save();
        $runsBefore = PayrollRun::count();

        $response = $this->post(route('payroll.runs.final'), $this->payload([$ok, $inMonthly, $noBank, $noStructure, $hasDraft, $paidOut]));

        $response->assertSessionHasErrors('leavers');
        $problems = session('final_problems')['people'];
        $this->assertSame([$inMonthly->id, $noBank->id, $noStructure->id, $hasDraft->id, $paidOut->id], array_keys($problems));
        $this->assertStringContainsString('Bakar already has a payslip in the 2026-06 monthly run', $problems[$inMonthly->id][0][0]);
        $this->assertStringContainsString('Chong: missing Bank', $problems[$noBank->id][0][0]);
        $this->assertStringContainsString('Dina: no salary structure', $problems[$noStructure->id][0][0]);
        $this->assertStringContainsString('Ehsan already has a draft final pay run', $problems[$hasDraft->id][0][0]);
        $this->assertStringContainsString('sudah ada draf gaji akhir', $problems[$hasDraft->id][0][1]);
        $this->assertStringContainsString('Farid has already been paid out', $problems[$paidOut->id][0][0]);
        // All or nothing: Aida was ready but nothing was made for her either.
        $this->assertSame($runsBefore, PayrollRun::count());
        $this->assertFalse(Payslip::where('employee_id', $ok->id)->exists());
    }

    public function test_another_companys_employee_is_refused(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $theirs = $this->employee('Zara', 3000, ['last_working_day' => '2026-06-15'], $other);
        $mine = $this->leaver('Aida');

        $this->post(route('payroll.runs.final'), $this->payload([$mine, $theirs]))
            ->assertSessionHasErrors('leavers')
            ->assertSessionHas('final_problems', fn (array $p) => $p['people'][$theirs->id][0][0] === 'Employee #'.$theirs->id.' is not in this company.');

        $this->assertSame(0, PayrollRun::withoutGlobalScopes()->count());
    }

    public function test_a_forbidden_role_is_refused(): void
    {
        $aida = $this->leaver('Aida');
        foreach (['employee', 'manager', 'management'] as $role) {
            $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.com', 'password' => Hash::make('password')]);
            $user->tenants()->attach($this->tenant->id, ['role' => $role]);

            $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id])
                ->post(route('payroll.runs.final'), $this->payload([$aida]))->assertForbidden();
        }

        $this->assertSame(0, PayrollRun::count());
    }

    public function test_a_wrong_pull_choice_is_refused(): void
    {
        $aida = $this->leaver('Aida');
        $bakar = $this->leaver('Bakar');
        $notTicked = $this->leaver('Chong');

        // A note for someone not ticked, and a note on something that is not a pull.
        $this->post(route('payroll.runs.final'), $this->payload([$aida, $bakar], ['pull_remarks' => ['claims' => [$notTicked->id => 'not here']]]))
            ->assertSessionHasErrors('leavers');
        $this->post(route('payroll.runs.final'), $this->payload([$aida, $bakar], ['pull_remarks' => ['bonus' => [$aida->id => 'no such pull']]]))
            ->assertSessionHasErrors('leavers');
        $this->post(route('payroll.runs.final'), $this->payload([$aida, $bakar], ['pull_absent' => '1', 'absent_days' => [$notTicked->id => ['2026-06-02']]]))
            ->assertSessionHasErrors('leavers');

        $this->assertSame(0, PayrollRun::count());
    }

    public function test_preview_notes_and_pay_dates_stay_with_the_right_person(): void
    {
        $aida = $this->leaver('Aida');
        $bakar = $this->leaver('Bakar', '2026-06-20');

        $this->post(route('payroll.runs.final'), [
            'period' => '2026-06',
            'leavers' => [['employee_id' => $aida->id, 'payment_date' => '2026-06-30'], ['employee_id' => $bakar->id, 'payment_date' => '']],
            'pull_remarks' => ['claims' => [$aida->id => 'Aida taxi claim', $bakar->id => 'Bakar phone'], 'fixed' => [$bakar->id => 'Bakar allowance']],
        ])->assertSessionHasNoErrors();

        $runA = PayrollRun::where('employee_id', $aida->id)->sole();
        $runB = PayrollRun::where('employee_id', $bakar->id)->sole();
        $this->assertSame(['claims' => [$aida->id => 'Aida taxi claim']], $runA->pull_remarks);
        $this->assertSame(['claims' => [$bakar->id => 'Bakar phone'], 'fixed' => [$bakar->id => 'Bakar allowance']], $runB->pull_remarks);
        $this->assertSame('2026-06-30', $runA->payment_date?->toDateString());
        // No date typed: their own last working day (EA s.20).
        $this->assertSame('2026-06-20', $runB->payment_date?->toDateString());
    }

    public function test_the_amounts_are_the_same_as_making_them_one_by_one(): void
    {
        $aida = $this->leaver('Aida', '2026-06-15', 4200);
        $bakar = $this->leaver('Bakar', '2026-05-11', 7300);
        $this->queueOneOff($aida, 650);
        $this->queueOneOff($bakar, 1200, '2026-05');
        $fields = ['basic', 'gross', 'net_pay', 'epf_employee', 'epf_employer', 'socso_employee', 'socso_employer', 'eis_employee', 'eis_employer', 'pcb', 'days_employed'];
        $figures = fn () => Payslip::orderBy('employee_id')->get()->map(fn (Payslip $p) => [$p->employee_id, ...array_map(fn (string $f) => (string) $p->{$f}, $fields)])->all();

        DB::beginTransaction();
        $this->post(route('payroll.runs.final'), $this->payload([$aida, $bakar], ['confirm_earlier' => '1']))->assertSessionHasNoErrors();
        $together = $figures();
        DB::rollBack();
        $this->assertSame(0, Payslip::count());

        $this->post(route('payroll.runs.create'), ['period' => '2026-06', 'kind' => 'final', 'employee_id' => $aida->id])->assertSessionHasNoErrors();
        $this->post(route('payroll.runs.create'), ['period' => '2026-05', 'kind' => 'final', 'employee_id' => $bakar->id])->assertSessionHasNoErrors();

        $this->assertCount(2, $together);
        $this->assertSame($figures(), $together);
    }

    public function test_a_second_press_never_makes_a_second_final_pay(): void
    {
        $people = [$this->leaver('Aida'), $this->leaver('Bakar')];

        $this->post(route('payroll.runs.final'), $this->payload($people))->assertSessionHasNoErrors();
        // A double click, or a second HR user sending the same list.
        $this->post(route('payroll.runs.final'), $this->payload($people))->assertSessionHasErrors('leavers');

        $this->assertSame(2, PayrollRun::where('kind', 'final')->count());
        $this->assertSame(1, Payslip::where('employee_id', $people[0]->id)->count());
        $this->assertSame(1, Payslip::where('employee_id', $people[1]->id)->count());
    }

    public function test_the_pull_preview_reads_each_leaver_in_their_own_month(): void
    {
        $june = $this->leaver('Aida', '2026-06-15');
        $may = $this->leaver('Mei', '2026-05-20');
        $item = PayrollItem::where('tenant_id', $this->tenant->id)->where('type', 'earning')->firstOrFail();
        // Mei's allowance runs only in May: it shows only if she is read in her own month, not the chosen June.
        FixedTransaction::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $may->id, 'payroll_item_id' => $item->id,
            'amount' => 200, 'start_period' => '2026-05', 'end_period' => '2026-05', 'prorate' => false]);
        FixedTransaction::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $june->id, 'payroll_item_id' => $item->id,
            'amount' => 100, 'start_period' => '2026-06', 'prorate' => false]);

        $sources = $this->getJson(route('payroll.pull-preview', ['period' => '2026-06', 'kind' => 'final', 'employee_ids' => [$june->id, $may->id]]))
            ->assertOk()->json('sources');

        $this->assertSame(PayrollRun::PULL_SOURCES, array_keys($sources));
        $fixed = collect($sources['fixed'])->keyBy('id');
        $this->assertSame(['2026-05', 200.0], [$fixed[$may->id]['period'], (float) $fixed[$may->id]['items'][0]['qty']]);
        $this->assertSame(['2026-06', 100.0], [$fixed[$june->id]['period'], (float) $fixed[$june->id]['items'][0]['qty']]);
    }

    public function test_the_tick_list_shows_the_month_and_why_someone_cannot_be_picked(): void
    {
        $ready = $this->leaver('Aida');
        $hasDraft = $this->leaver('Ehsan');
        $noStructure = $this->employee('Dina', 3000, ['last_working_day' => now()->toDateString()], null, false);
        $this->post(route('payroll.runs.final'), $this->payload([$hasDraft]))->assertSessionHasNoErrors();

        $this->get('/app/payroll-process')->assertOk()->assertViewHas('payrollWizard', function (array $w) use ($ready, $hasDraft, $noStructure) {
            $leavers = collect($w['leavers'])->keyBy('id');
            $this->assertSame('2026-06', $leavers[$ready->id]['month']);
            $this->assertNull($leavers[$ready->id]['reason']);
            $this->assertStringContainsString('draft final pay run', $leavers[$hasDraft->id]['reason'][0]);
            $this->assertStringContainsString('draf gaji akhir', $leavers[$hasDraft->id]['reason'][1]);
            $this->assertSame(['No salary structure. Set up their pay first.', 'Tiada struktur gaji. Tetapkan gaji mereka dahulu.'], $leavers[$noStructure->id]['reason']);

            return true;
        })->assertSee('data-leaver-list', false)->assertSee(str_replace('/', '\\/', route('payroll.runs.final')), false);
    }
}
