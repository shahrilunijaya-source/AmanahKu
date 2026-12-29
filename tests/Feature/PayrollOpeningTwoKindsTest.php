<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollOpeningFigure;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\Cp8dData;
use App\Services\Payroll\EaFormData;
use App\Services\Payroll\FormEData;
use App\Services\Payroll\PayslipYearToDate;
use App\Services\Payroll\PcbCalculator;
use App\Services\Payroll\PcbInputs;
use App\Services\Payroll\PcbMissingPay;
use App\Services\Payroll\PcbYearToDate;
use App\Services\Payroll\StaffFormData;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * One person, one year, two opening rows (29 Dec): a previous employer's TP3 and this
 * company's own take-on, side by side. PCB adds them; EA, Form E and C.P.8D count only
 * the take-on as this company's pay.
 */
class PayrollOpeningTwoKindsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 10:00');
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC',
            'employer_tin' => '1234567890', 'epf_employer_no' => '12345678', 'socso_employer_code' => 'A123']);
        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        app(CurrentTenant::class)->set($this->tenant);
    }

    private function staff(string $name, string $joined, int $salary, string $nric): Employee
    {
        $e = Employee::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'status' => 'active', 'workload' => 'green',
            'nric' => $nric, 'date_of_birth' => '1990-01-01', 'joined_at' => $joined]);
        SalaryStructure::forceCreate(['tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'basic_salary' => $salary,
            'epf_no' => '1', 'socso_no' => '1', 'bank_name' => 'Maybank', 'bank_code' => 'MBBEMYKL', 'bank_account_no' => '1', 'tax_no' => 'SG1']);
        Employee::whereKey($e->id)->update(['salary' => $salary]);

        return $e->fresh();
    }

    /** Runs made the real way (PCB computed from the opening rows), each finalized before the next. */
    private function runMonths(array $months): void
    {
        foreach ($months as $m) {
            $period = sprintf('2026-%02d', $m);
            $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id])
                ->post('/app/payroll/runs', ['period' => $period, 'payment_date' => Carbon::parse($period.'-01')->endOfMonth()->toDateString()])
                ->assertRedirect();
            PayrollRun::where('period', $period)->firstOrFail()->forceFill(['status' => 'finalized'])->save();
        }
    }

    private function tp3(Employee $e, array $figures = []): PayrollOpeningFigure
    {
        return PayrollOpeningFigure::forceCreate($figures + ['tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'year' => 2026,
            'gross' => 20000, 'epf' => 2200, 'pcb_paid' => 600, 'zakat_paid' => 50, 'additional_gross' => 1000, 'additional_epf' => 110,
            'socso' => 100, 'eis' => 20, 'optional_deductions' => 500, 'exempt_allowances' => 300,
            'previous_employer' => 'Old Co Sdn Bhd', 'previous_employer_tin' => 'C2584563200']);
    }

    private function takeOn(Employee $e, array $figures = []): PayrollOpeningFigure
    {
        return PayrollOpeningFigure::forceCreate($figures + ['tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'year' => 2026,
            'gross' => 30000, 'epf' => 3300, 'pcb_paid' => 900, 'socso' => 120, 'eis' => 24, 'medical_claimed' => 250,
            'ea_lines' => ['b1c' => 1200, 'b1c_details' => 'Phone', 'd4' => 100, 'd5b' => 40, 'employer_epf' => 3900,
                'employer_socso' => 500, 'employer_eis' => 60, 'skbbk' => 10]]);
    }

    /**
     * Every tax figure the opening rows feed, for one-row people. The expected values in
     * tests/Fixtures/opening-one-row-before.json were produced by this same scenario on
     * 6b21cd4a, before TP3 and take-on became two rows.
     *
     * @return array<string, mixed>
     */
    private function oneRowFigures(): array
    {
        $tp3Only = $this->staff('Aina Tp3', '2026-05-01', 6000, '900101-14-5501');
        $takeOnOnly = $this->staff('Badrul Takeon', '2020-01-01', 7000, '900101-14-5502');
        $neither = $this->staff('Chong Neither', '2020-01-01', 4000, '900101-14-5503');
        $this->tp3($tp3Only);
        $this->takeOn($takeOnOnly);
        $this->runMonths([5, 6, 7, 8]);

        $people = ['tp3' => $tp3Only, 'takeon' => $takeOnOnly, 'neither' => $neither];
        $out = [];
        foreach ($people as $key => $e) {
            $slips = Payslip::where('employee_id', $e->id)->with('payrollRun')->get()->sortBy('payrollRun.period');
            $out[$key] = [
                'payslip_pcb' => $slips->map(fn (Payslip $p) => [$p->payrollRun->period, (float) $p->pcb, (float) $p->pcb_additional])->values()->all(),
                'pcb_ytd_2026_09' => app(PcbYearToDate::class)->forPeriod($e, '2026-09'),
                'payslip_ytd_aug' => app(PayslipYearToDate::class)->forPayslip($slips->last()),
                'ea' => app(EaFormData::class)->forEmployee($this->tenant, $e, 2026),
                'cp8d' => app(Cp8dData::class)->forEmployee($this->tenant, $e, 2026),
                'cp22_e1' => collect(app(StaffFormData::class)->build($this->tenant, $e, 'cp22', 2026)['sections'])
                    ->flatMap(fn ($s) => $s['fields'])->firstWhere('key', 'e1')['value'] ?? null,
                'medical_claimed' => $e->medicalClaimedIn(2026),
            ];
        }
        $out['paid_in'] = EaFormData::paidIn($this->tenant->id, 2026)->pluck('name')->all();
        $out['form_e'] = app(FormEData::class)->build($this->tenant, 2026);
        $out['pcb_missing'] = array_map(fn ($rows) => array_column($rows, 'name'), app(PcbMissingPay::class)->forYear(2026));

        return json_decode(json_encode($out, JSON_PRESERVE_ZERO_FRACTION), true);
    }

    public function test_people_with_one_row_get_every_figure_exactly_as_before(): void
    {
        $before = json_decode((string) file_get_contents(base_path('tests/Fixtures/opening-one-row-before.json')), true);

        $this->assertSame($before, $this->oneRowFigures());
    }

    /**
     * Both rows, PCB for September 2026 (n = 3), category 1, worked by hand from LHDN's
     * computerised method (PcbCalculator):
     *
     *   ∑Y = TP3 gross 20,000 + take-on gross 15,000 + take-on B1(c) 1,000 = 36,000
     *   ∑K = 2,200 + 1,650 = 3,850 (under the 4,000 cap)       X = 600 + 450 = 1,050
     *   ∑LP = TP3 optional deductions 1,000                     Z = 0
     *   Y1 = 8,000, K1 = 880 → K1* = min(880, 4,000 − 3,850) = 150, K2 = (4,000 − 4,000) / 3 = 0
     *   P  = (36,000 − 3,850) + (8,000 − 150) + (8,000 − 0) × 3 − (9,000 + 1,000) = 54,000
     *   band 50,001–70,000: M 50,000, R 11%, B 1,500
     *   PCB = [(54,000 − 50,000) × 11% + 1,500 − (0 + 1,050)] / (3 + 1) = 890 / 4 = RM222.50
     *
     * With the TP3 row alone (what one row per year allowed) the same month was RM45.00.
     */
    public function test_both_rows_add_up_for_pcb_worked_by_hand(): void
    {
        $e = $this->staff('Dina Both', '2026-05-01', 8000, '900101-14-5504');
        $this->tp3($e, ['gross' => 20000, 'epf' => 2200, 'pcb_paid' => 600, 'zakat_paid' => 0, 'additional_gross' => 0,
            'additional_epf' => 0, 'optional_deductions' => 1000, 'exempt_allowances' => 0]);
        $this->takeOn($e, ['gross' => 15000, 'epf' => 1650, 'pcb_paid' => 450, 'ea_lines' => ['b1c' => 1000]]);

        $ytd = app(PcbYearToDate::class)->forPeriod($e, '2026-09');
        $this->assertSame(36000.0, $ytd['grossY']);
        $this->assertSame(3850.0, $ytd['epfK']);
        $this->assertSame(1050.0, $ytd['mtdPaidX']);
        $this->assertSame(0.0, $ytd['zakatZ']);
        $this->assertSame(1000.0, $ytd['optionalDeductions']);

        $pcb = fn (array $y) => (new PcbCalculator)->calculate(new PcbInputs(category: 1, ytdGrossY: $y['grossY'], ytdEpfK: $y['epfK'],
            currentGrossY1: 8000.0, currentEpfK1: 880.0, monthsRemainingAfterCurrent: 3, ytdZakatZ: $y['zakatZ'],
            ytdMtdPaidX: $y['mtdPaidX'], ytdOptionalDeductions: $y['optionalDeductions']));
        $this->assertSame(222.5, $pcb($ytd)->totalPayable);
        $this->assertSame(54000.0, $pcb($ytd)->chargeableIncomeP);
        $this->assertSame(45.0, $pcb(['grossY' => 20000.0, 'epfK' => 2200.0, 'zakatZ' => 0.0, 'mtdPaidX' => 600.0, 'optionalDeductions' => 1000.0])->totalPayable);
    }

    /** Payslip YTD adds both rows (TP3 was in it before, as is our own); EA, C.P.8D and Form E count only the take-on. */
    public function test_both_rows_on_payslip_ytd_ea_form_e_cp8d_and_medical_cap(): void
    {
        $e = $this->staff('Dina Both', '2026-05-01', 8000, '900101-14-5504');
        $this->tp3($e);
        $this->takeOn($e);
        $this->runMonths([5]);
        $slip = Payslip::where('employee_id', $e->id)->firstOrFail();

        $ytd = app(PayslipYearToDate::class)->forPayslip($slip);
        $this->assertSame(round(2200 + 110 + 3300 + (float) $slip->epf_employee, 2), $ytd['epf']['employee']['ytd']);
        $this->assertSame(round(600 + 900 + (float) $slip->pcb + (float) $slip->pcb_additional, 2), $ytd['pcb']['employee']['ytd']);
        $this->assertSame(round(100 + 120 + (float) $slip->socso_employee, 2), $ytd['socso']['employee']['ytd']);
        $this->assertSame(round(3900 + (float) $slip->epf_employer, 2), $ytd['epf']['employer']['ytd']);

        $ea = app(EaFormData::class)->forEmployee($this->tenant, $e, 2026);
        $this->assertSame('Old Co Sdn Bhd', $ea['previous_employment']['previous_employer']);
        $this->assertSame(20000.0, $ea['previous_employment']['gross']);
        $this->assertSame(600.0, $ea['previous_employment']['pcb_paid']);
        $this->assertSame(100.0, $ea['take_on']['d4']);
        $this->assertSame(round(900 + (float) $slip->pcb + (float) $slip->pcb_additional, 2), $ea['deductions']['pcb_total']);

        // The same person with the take-on row alone has the same EA figures: the TP3 never enters them.
        $cp8d = app(Cp8dData::class)->forEmployee($this->tenant, $e, 2026);
        PayrollOpeningFigure::where('employee_id', $e->id)->where('kind', PayrollOpeningFigure::TP3)->delete();
        $eaTakeOnOnly = app(EaFormData::class)->forEmployee($this->tenant, $e, 2026);
        $this->assertSame($eaTakeOnOnly['employment_income'], $ea['employment_income']);
        $this->assertSame($eaTakeOnOnly['deductions'], $ea['deductions']);
        $this->assertSame(app(Cp8dData::class)->forEmployee($this->tenant, $e, 2026), $cp8d);
        $this->tp3($e);

        $this->assertSame(['Dina Both'], EaFormData::paidIn($this->tenant->id, 2026)->pluck('name')->all());
        $this->assertSame(1, app(FormEData::class)->build($this->tenant, 2026)['part_a']['a2']);
        $this->assertSame(250.0, $e->medicalClaimedIn(2026));
        $e->update(['joined_at' => '2026-05-01']);
        $e1 = collect(app(StaffFormData::class)->build($this->tenant, $e->fresh(), 'cp22', 2026)['sections'])->flatMap(fn ($s) => $s['fields'])->firstWhere('key', 'e1');
        $this->assertSame('Old Co Sdn Bhd', $e1['value']);
    }

    /** The profile lists the TP3 row only; the Take On tab carries the take-on row only. */
    public function test_each_screen_shows_its_own_row(): void
    {
        $e = $this->staff('Dina Both', '2026-05-01', 8000, '900101-14-5504');
        $this->tp3($e, ['gross' => 12345]);
        $this->takeOn($e, ['gross' => 54321]);
        $as = $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        $profile = $as->get("/app/profile?emp={$e->id}&tab=experience")->assertOk()->assertSee('name="kind" value="tp3"', false)->getContent();
        // The TP3 card list holds the TP3 only; the take-on shows up only as the notice inside the form.
        $cards = substr($profile, 0, strpos($profile, 'data-opening-other="takeon"'));
        $this->assertStringContainsString('12,345.00', $cards);
        $this->assertStringNotContainsString('54,321.00', $cards);
        $as->get('/app/payroll-transaction?tab=takeon&emp='.$e->id)->assertOk()->assertSee('54321.00', false)->assertDontSee('12345.00', false)
            ->assertSee('name="kind" value="takeon"', false);
    }

    /** The migration sets kind by the old rule, changes no amount, and will not go down over two rows. */
    public function test_migration_fills_kind_by_the_old_rule_and_refuses_to_roll_back_over_two_rows(): void
    {
        $migration = require base_path('database/migrations/2026_12_29_180000_add_kind_to_payroll_opening_figures_table.php');
        $a = $this->staff('A', '2026-01-01', 3000, '900101-14-5511');
        $b = $this->staff('B', '2026-01-01', 3000, '900101-14-5512');
        $c = $this->staff('C', '2026-01-01', 3000, '900101-14-5513');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('payroll_opening_figures', 'kind'));
        $now = now();
        DB::table('payroll_opening_figures')->insert([
            ['tenant_id' => $this->tenant->id, 'employee_id' => $a->id, 'year' => 2026, 'gross' => 100.5, 'previous_employer' => 'Old Co', 'created_at' => $now, 'updated_at' => $now],
            ['tenant_id' => $this->tenant->id, 'employee_id' => $b->id, 'year' => 2026, 'gross' => 200.25, 'previous_employer' => '', 'created_at' => $now, 'updated_at' => $now],
            ['tenant_id' => $this->tenant->id, 'employee_id' => $c->id, 'year' => 2026, 'gross' => 300, 'previous_employer' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $migration->up();

        $this->assertSame([$a->id => 'tp3', $b->id => 'takeon', $c->id => 'takeon'], DB::table('payroll_opening_figures')->orderBy('employee_id')->pluck('kind', 'employee_id')->all());
        $this->assertEquals([100.5, 200.25, 300], DB::table('payroll_opening_figures')->orderBy('employee_id')->pluck('gross')->map(fn ($g) => (float) $g)->all());

        $this->takeOn($a, ['gross' => 50]);
        try {
            $migration->down();
            $this->fail('down() should refuse while a person has both rows.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("employee {$a->id} 2026", $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('payroll_opening_figures', 'kind'));
        $this->assertSame(4, DB::table('payroll_opening_figures')->count());
    }

    /** The read-only report lists TP3 rows holding Take On figures from the shared-row days, hides amounts, and writes nothing. */
    public function test_mixed_rows_report_lists_tp3_rows_with_take_on_figures_and_changes_nothing(): void
    {
        $mixed = $this->staff('Mixed Row', '2026-05-01', 3000, '900101-14-5521');
        $clean = $this->staff('Clean Row', '2026-05-01', 3000, '900101-14-5522');
        $this->tp3($mixed, ['medical_claimed' => 75, 'ea_lines' => ['employer_epf' => 880]]);
        $this->tp3($clean);
        $this->takeOn($clean);
        $before = PayrollOpeningFigure::orderBy('id')->get()->toArray();

        $this->artisan('payroll:report-mixed-opening-rows')
            ->expectsOutputToContain('Mixed Row')
            ->doesntExpectOutputToContain('Clean Row')
            ->doesntExpectOutputToContain('880')
            ->expectsOutputToContain('1 row(s).')
            ->assertSuccessful();
        $this->artisan('payroll:report-mixed-opening-rows --show-amounts')->expectsOutputToContain('employer_epf=880')->assertSuccessful();
        $this->artisan('payroll:report-mixed-opening-rows --tenant=nope')->assertFailed();

        $this->assertSame($before, PayrollOpeningFigure::orderBy('id')->get()->toArray());
    }

    /** Re-keying figures already in the other row would make PCB count them twice, so the save is refused. */
    public function test_same_gross_epf_and_pcb_as_the_other_row_are_refused_on_both_forms(): void
    {
        $e = $this->staff('Dina Both', '2026-05-01', 8000, '900101-14-5504');
        $this->takeOn($e, ['gross' => 15000, 'epf' => 1650, 'pcb_paid' => 450]);
        $as = fn () => $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        $as()->post('/app/payroll/opening', ['employee_id' => $e->id, 'year' => 2026, 'kind' => 'tp3', 'previous_employer' => 'Old Co',
            'gross' => 15000, 'epf' => 1650, 'pcb_paid' => 450])
            ->assertSessionHasErrors(['gross' => 'These figures are already in 2026 Payroll Figures Take On (Transaction > Take On). Do not enter the same figures twice. / Angka ini sudah ada dalam Angka Pembukaan Gaji 2026 (Transaksi > Angka Pembukaan Gaji). Jangan masukkan angka yang sama dua kali.']);
        $this->assertSame(1, PayrollOpeningFigure::where('employee_id', $e->id)->count());

        // Different figures, or nothing in gross, go through.
        $as()->post('/app/payroll/opening', ['employee_id' => $e->id, 'year' => 2026, 'kind' => 'tp3', 'gross' => 15000, 'epf' => 1650, 'pcb_paid' => 400])->assertSessionHasNoErrors();
        $this->assertSame(2, PayrollOpeningFigure::where('employee_id', $e->id)->count());

        // The Take On form, keyed to match the TP3 now, is refused and the take-on row stays as it was.
        $as()->post('/app/payroll/opening', ['employee_id' => $e->id, 'year' => 2026, 'kind' => 'takeon', 'pcb_paid' => 400])
            ->assertSessionHasErrors(['gross' => 'These figures are already in the 2026 TP3 (profile > Experience). Do not enter the same figures twice. / Angka ini sudah ada dalam TP3 2026 (profil > Pengalaman). Jangan masukkan angka yang sama dua kali.']);
        $this->assertSame(450.0, PayrollOpeningFigure::where('employee_id', $e->id)->where('kind', 'takeon')->value('pcb_paid'));

        // Zero gross is not a figure that can be counted twice.
        $f = $this->staff('Zero Both', '2026-05-01', 8000, '900101-14-5505');
        $this->takeOn($f, ['gross' => 0, 'epf' => 0, 'pcb_paid' => 0, 'ea_lines' => null]);
        $as()->post('/app/payroll/opening', ['employee_id' => $f->id, 'year' => 2026, 'kind' => 'tp3', 'gross' => 0, 'epf' => 0, 'pcb_paid' => 0])->assertSessionHasNoErrors();
    }

    /** The import refuses a line whose gross, EPF and PCB equal the person's TP3, and saves nothing. */
    public function test_import_refuses_a_line_that_repeats_the_tp3(): void
    {
        $e = $this->staff('Aina Binti Ahmad', '2026-05-01', 8000, '900101-14-5506');
        $this->tp3($e, ['gross' => 1000, 'epf' => 110, 'pcb_paid' => 30, 'additional_gross' => 0]);
        $as = $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);
        $header = 'STAFF TETAP,BASIC,BONUS,ALLOWANCE,MEDICAL,MILEAGE,OTHERS,GROSS,EPF,TAX,SOCSO,EIS,ZAKAT,UNPAID LEAVE,ADVANCE,DEDUCTION,CP38,NET SALARY,EMPLOYER EPF,EMPLOYER SOCSO,EMPLOYER EIS,#REF!';
        $csv = fn (string $line) => UploadedFile::fake()->createWithContent('summary.csv', $header."\r\n".$line."\r\n");

        $rows = $as->post('/app/payroll/opening/preview', ['year' => 2026, 'file' => $csv('Aina Binti Ahmad,"1,000.00",0.00,0.00,0.00,0.00,0.00,"1,000.00",110.00,30.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,')], ['Accept' => 'application/json'])->assertOk()->json('rows');
        $as->postJson('/app/payroll/opening/import', ['year' => 2026, 'rows' => $rows])->assertStatus(422)
            ->assertJsonPath('problems.2.employee_id', fn (string $m) => str_contains($m, 'already in the 2026 TP3') && str_contains($m, 'Jangan masukkan angka yang sama dua kali'));
        $this->assertSame(1, PayrollOpeningFigure::where('employee_id', $e->id)->count());

        $rows = $as->post('/app/payroll/opening/preview', ['year' => 2026, 'file' => $csv('Aina Binti Ahmad,"2,000.00",0.00,0.00,0.00,0.00,0.00,"2,000.00",220.00,60.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,')], ['Accept' => 'application/json'])->json('rows');
        $as->postJson('/app/payroll/opening/import', ['year' => 2026, 'rows' => $rows])->assertOk();
        $this->assertSame(2, PayrollOpeningFigure::where('employee_id', $e->id)->count());
    }

    /** Each form shows the other row above its fields, in both languages. */
    public function test_each_form_shows_the_other_row_above_its_fields(): void
    {
        $e = $this->staff('Dina Both', '2026-05-01', 8000, '900101-14-5504');
        $this->tp3($e, ['gross' => 12345, 'epf' => 1358, 'pcb_paid' => 77]);
        $this->takeOn($e, ['gross' => 54321, 'epf' => 5975, 'pcb_paid' => 880]);
        $as = $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        $as->get("/app/profile?emp={$e->id}&tab=experience")->assertOk()->assertSee('data-opening-other="takeon"', false)
            ->assertSeeInOrder(['Payroll Figures Take On 2026', 'RM 54,321.00', 'RM 5,975.00', 'PCB RM 880.00', 'Do not enter the same figures twice', 'name="gross"'], false)
            ->assertSee('Jangan masukkan angka yang sama dua kali', false);
        // The edit form of the 2026 TP3 (year read-only) carries it too, not only the add form.
        $profile = $as->get("/app/profile?emp={$e->id}&tab=experience")->getContent();
        $edit = substr($profile, strpos($profile, 'Kasar RM 12,345.00') ?: strpos($profile, 'Gross</span> RM 12,345.00'));
        $edit = substr($edit, 0, strpos($edit, 'readonly'));
        $this->assertStringContainsString('data-opening-other="takeon"', $edit);
        $as->get('/app/payroll-transaction?tab=takeon&emp='.$e->id)->assertOk()->assertSee('data-opening-other="tp3"', false)
            ->assertSee('12,345.00', false)->assertSee('1,358.00', false)->assertSee('Old Co Sdn Bhd', false)
            ->assertSee('Jangan masukkan angka yang sama dua kali', false);
    }
}
