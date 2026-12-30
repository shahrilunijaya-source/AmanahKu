<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Support\SalaryListing;
use App\Support\Xlsx;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PayrollExportTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private User $empUser;

    private Employee $emp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        $this->empUser = User::create(['name' => 'Worker', 'email' => 'worker@example.com', 'password' => Hash::make('password')]);
        $this->empUser->tenants()->attach($this->tenant->id, ['role' => 'employee']);

        $this->emp = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->empUser->id,
            'name' => 'Worker', 'staff_id' => 'AC-0007', 'status' => 'active', 'workload' => 'green',
            // NRIC lives on the employee record (see the reconcile migration 2026_08_25_200300).
            'nric' => '880101-14-5500',
        ]);
        SalaryStructure::forceCreate([
            'tenant_id' => $this->tenant->id, 'employee_id' => $this->emp->id, 'basic_salary' => 5000,
            'bank_name' => 'Maybank', 'bank_account_no' => '514999001122',
            'epf_no' => 'EPF12345678', 'socso_no' => 'SOC99001122',
        ]);
        Employee::whereKey($this->emp->id)->update(['salary' => 5000]);
    }

    private function finalizedRun(string $status = 'finalized'): PayrollRun
    {
        $run = PayrollRun::forceCreate([
            'tenant_id' => $this->tenant->id, 'period' => '2026-06', 'label' => 'June 2026', 'status' => $status,
            'finalized_at' => $status === 'finalized' ? now() : null,
        ]);
        Payslip::forceCreate([
            'tenant_id' => $this->tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $this->emp->id,
            'basic' => 5000, 'gross' => 5000,
            'epf_employee' => 550, 'epf_employer' => 650,
            'socso_employee' => 25, 'socso_employer' => 87.5,
            'eis_employee' => 10, 'eis_employer' => 10, 'pcb' => 120,
            'total_deductions' => 705, 'net_pay' => 4295, 'employer_cost' => 5747.5,
        ]);

        return $run;
    }

    private function actingHr(): self
    {
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    private function actingEmployee(): self
    {
        $this->actingAs($this->empUser)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    // ── Bank file ─────────────────────────────────────────────────

    public function test_privileged_user_downloads_bank_file(): void
    {
        $run = $this->finalizedRun();

        $response = $this->actingHr()->get("/app/payroll/runs/{$run->id}/bank-file");
        $response->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Worker', $csv);
        $this->assertStringContainsString('Maybank', $csv);
        $this->assertStringContainsString('514999001122', $csv);
        $this->assertStringContainsString('4295.00', $csv);   // net pay
        $this->assertStringContainsString('TOTAL', $csv);
    }

    public function test_employee_cannot_download_bank_file(): void
    {
        $run = $this->finalizedRun();
        $this->actingEmployee()->get("/app/payroll/runs/{$run->id}/bank-file")->assertForbidden();
    }

    // ── Payroll register ──────────────────────────────────────────

    public function test_register_lists_every_line_and_derives_other_columns(): void
    {
        $run = $this->finalizedRun();
        // An addition of 300 and a loan of 200 have no column of their own.
        Payslip::where('payroll_run_id', $run->id)->update([
            'additions' => json_encode([['name' => 'Award', 'amount' => 300]]),
            'gross' => 5300, 'total_deductions' => 905, 'net_pay' => 4395, 'employer_cost' => 6047.5,
        ]);
        $second = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Zed', 'staff_id' => '=SUM(1)', 'status' => 'active', 'workload' => 'green']);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $second->id,
            'basic' => 1000, 'unpaid_deduction' => 100, 'gross' => 900, 'net_pay' => 900, 'employer_cost' => 900]);

        $response = $this->actingHr()->get("/app/payroll/runs/{$run->id}/register");
        $response->assertOk();
        $lines = array_map('str_getcsv', array_filter(explode("\n", $response->streamedContent())));

        $this->assertSame('Staff ID', $lines[0][0]);
        $row = array_combine($lines[0], $lines[1]);
        $this->assertSame('AC-0007', $row['Staff ID']);
        $this->assertSame('300.00', $row['Others']);
        $this->assertSame('5300.00', $row['Gross salary (includes claims)']);
        $this->assertSame('200.00', $row['Deduction']);
        $this->assertSame('4395.00', $row['Net pay']);
        $this->assertSame('0.00', $row['Unpaid leave']);
        // A name that looks like a formula is neutralised; a negative figure stays a number.
        $zed = array_combine($lines[0], $lines[2]);
        $this->assertSame("'=SUM(1)", $zed['Staff ID']);
        $this->assertSame('-100.00', $zed['Unpaid leave']);
        $total = array_combine($lines[0], $lines[3]);
        $this->assertSame('TOTAL', $total['Staff ID']);
        $this->assertSame('6947.50', $total['Total employer cost']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Exported payroll register']);
    }

    public function test_register_refuses_employees_and_draft_runs(): void
    {
        $this->actingEmployee()->get('/app/payroll/runs/'.$this->finalizedRun()->id.'/register')->assertForbidden();

        $draft = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-07', 'label' => 'July 2026', 'status' => 'draft']);
        $this->actingHr()->get("/app/payroll/runs/{$draft->id}/register")->assertStatus(422);
    }

    // ── Salary listing tab ────────────────────────────────────────

    public function test_salary_listing_shows_each_person_and_the_totals_like_the_sheet(): void
    {
        $run = $this->finalizedRun();
        Payslip::where('payroll_run_id', $run->id)->update(['notes' => 'zakat via employer']);
        $second = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Zed', 'staff_id' => 'AC-0008', 'status' => 'active', 'workload' => 'green']);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $second->id,
            'basic' => 1000, 'unpaid_deduction' => 100, 'gross' => 900, 'net_pay' => 900, 'employer_cost' => 900]);

        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'listing', 'run' => $run->id]))
            ->assertOk()
            ->assertSee('data-testid="salary-listing"', false)
            // Sorted by name, Worker's EPF and net, Zed's unpaid leave with its minus sign.
            ->assertSeeInOrder(['Basic salary', 'Claims', 'Gross salary', 'includes claims', 'Total deductions', 'Net pay'])
            ->assertSeeInOrder(['Worker', '5,000.00', '5,000.00', '550.00', '705.00', '4,295.00', 'zakat via employer', 'Zed', '1,000.00', '−100.00', '900.00'])
            // Totals: basic 6,000 and net 5,195.
            ->assertSeeInOrder(['Total', '6,000.00', '5,195.00'])
            ->assertSee(route('payroll.export.register', $run), false);
    }

    public function test_salary_listing_shows_a_draft_run_without_the_csv_link(): void
    {
        $draft = $this->finalizedRun('draft');

        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'listing', 'run' => $draft->id]))
            ->assertOk()
            ->assertSee('data-testid="salary-listing"', false)
            ->assertSee('4,295.00')
            ->assertSee('can still change')
            ->assertDontSee(route('payroll.export.register', $draft), false);
    }

    public function test_salary_listing_is_hidden_from_employees(): void
    {
        $run = $this->finalizedRun();

        $response = $this->actingEmployee()->get(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'listing', 'run' => $run->id]));
        $this->assertNotSame(500, $response->status());
        $response->assertDontSee('data-testid="salary-listing"', false)->assertDontSee('4,295.00');
    }

    // ── Salary listing as Excel ───────────────────────────────────

    /** A finalized run of two: Worker (from setUp) and a long-named second person with unpaid leave and formula-looking text. */
    private function listingRun(string $status = 'finalized'): PayrollRun
    {
        $run = $this->finalizedRun($status);
        Payslip::where('payroll_run_id', $run->id)->update(['notes' => '=HYPERLINK("http://x","click")', 'bonus' => 0]);
        $second = Employee::create(['tenant_id' => $this->tenant->id, 'name' => '=1+1 Zed Binti Abdullah Rahman Sulaiman Al-Hafiz', 'staff_id' => 'AC-0008', 'status' => 'active', 'workload' => 'green']);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $second->id,
            'basic' => 1000, 'unpaid_deduction' => 100, 'gross' => 900, 'net_pay' => 900, 'employer_cost' => 900, 'notes' => 'Unpaid 3 days']);

        return $run;
    }

    /** @return array{0: array<int, array<int, string|float|\DateTimeImmutable>>, 1: string, 2: string, 3: string} rows, sheet XML, workbook XML, styles XML */
    private function readListing(TestResponse $response): array
    {
        // A test response is never sent, so deleteFileAfterSend() never runs: read the file, then remove it.
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive;
        $zip->open($path);
        $parts = [(string) $zip->getFromName('xl/worksheets/sheet1.xml'), (string) $zip->getFromName('xl/workbook.xml'), (string) $zip->getFromName('xl/styles.xml')];
        $zip->close();
        $rows = Xlsx::read($path, 100);
        unlink($path);

        return [$rows, ...$parts];
    }

    public function test_salary_listing_excel_has_the_screen_layout_with_real_numbers(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-30 20:55'));
        $run = $this->listingRun();

        $response = $this->actingHr()->get(route('payroll.export.listing', $run))
            ->assertOk()->assertDownload('salary-listing-2026-06-monthly-'.$run->id.'.xlsx');
        [$rows, $sheet, $workbook, $styles] = $this->readListing($response);
        $this->assertFileDoesNotExist($response->baseResponse->getFile()->getPathname());

        // Title band: company, title with the month once, then run kind, pay month and generated time on one line.
        $this->assertSame(['Acme'], $rows[1]);
        $this->assertSame(['Salary listing · June 2026'], $rows[2]);
        $this->assertSame(['Monthly  ·  Pay month: June 2026  ·  Generated: 30 December 2026, 8:55 PM'], $rows[3]);
        // Group row: each label at the first column of its span, merged across it.
        $this->assertSame([3 => 'Earnings', 11 => 'Deductions', 22 => 'Net', 23 => 'Employer'], $rows[5]);
        $this->assertStringContainsString('<mergeCell ref="D5:K5"/><mergeCell ref="L5:V5"/><mergeCell ref="X5:Z5"/>', $sheet);
        $headings = array_map(fn (array $c) => $c[1].($c[0] === 'gross_salary' ? "\n(includes claims)" : ''), SalaryListing::columns());
        $this->assertSame(['#', 'Staff name', 'Staff ID', ...$headings, 'Remarks'], array_values($rows[6]));
        $this->assertSame(['Basic salary', 'Bonus', 'Allowance', 'Overtime', 'Others', 'Unpaid leave', 'Claims', "Gross salary\n(includes claims)"], array_slice($rows[6], 3, 8));
        $this->assertSame(['Total deductions', 'Net pay', 'EPF'], array_slice($rows[6], 21, 3));

        // Same order as the screen ('=1+1 Zed…' sorts before 'Worker'); every figure a number, zero kept as 0.
        $zed = $rows[7];
        $this->assertSame([1.0, '=1+1 Zed Binti Abdullah Rahman Sulaiman Al-Hafiz', 'AC-0008', 1000.0], array_slice($zed, 0, 4));
        $this->assertSame([-100.0, 0.0, 900.0], [$zed[8], $zed[9], $zed[10]]);
        $this->assertSame([0.0, 900.0, 'Unpaid 3 days'], [$zed[21], $zed[22], $zed[26]]);
        $worker = $rows[8];
        $this->assertSame([2.0, 'Worker', 5000.0, 0.0], [$worker[0], $worker[1], $worker[3], $worker[4]]);
        $this->assertSame([5000.0, 550.0, 705.0, 4295.0], [$worker[10], $worker[11], $worker[21], $worker[22]]);
        $this->assertSame('=HYPERLINK("http://x","click")', $worker[26]);
        $this->assertSame(['Total', 6000.0, -100.0, 5900.0, 705.0, 5195.0], [$rows[9][1], $rows[9][3], $rows[9][8], $rows[9][10], $rows[9][21], $rows[9][22]]);

        // Text is never a formula; minus figures stay numeric; a zero shows as "–" through the format.
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('<v>-100</v>', $sheet);
        $this->assertStringContainsString('formatCode="#,##0.00;-#,##0.00;&quot;–&quot;"', $styles);
        $this->assertStringContainsString('<name val="Calibri"/>', $styles);
        // Basic salary (D), Gross salary (K), Total deductions (V) and Net pay (W) bold on a tint; other figures plain.
        foreach (['D7', 'K7', 'V8', 'W8'] as $cell) {
            $this->assertStringContainsString('fontId="1"', $this->xfOf($styles, $this->styleOf($sheet, $cell)), $cell);
        }
        $this->assertStringContainsString('fontId="0"', $this->xfOf($styles, $this->styleOf($sheet, 'E8')));
        $this->assertStringContainsString('borderId="3"', $this->xfOf($styles, $this->styleOf($sheet, 'W9')));
        // Labels over figures sit right; text labels (name, remarks) left.
        $this->assertStringContainsString('horizontal="right"', $this->xfOf($styles, $this->styleOf($sheet, 'E6')));
        $this->assertStringContainsString('horizontal="left"', $this->xfOf($styles, $this->styleOf($sheet, 'B6')));
        $this->assertStringContainsString('horizontal="left"', $this->xfOf($styles, $this->styleOf($sheet, 'AA6')));
        // A gap on both sides of the text columns: # centred, name and remarks indented.
        $this->assertStringContainsString('horizontal="center"', $this->xfOf($styles, $this->styleOf($sheet, 'A7')));
        $this->assertStringContainsString('horizontal="center"', $this->xfOf($styles, $this->styleOf($sheet, 'A6')));
        foreach (['B6', 'B7', 'AA6', 'AA8', 'B9'] as $cell) {
            $this->assertStringContainsString('indent="1"', $this->xfOf($styles, $this->styleOf($sheet, $cell)), $cell);
        }
        $this->assertStringNotContainsString('indent', $this->xfOf($styles, $this->styleOf($sheet, 'D7')));
        $this->assertStringContainsString('<top style="thin"><color rgb="FF1F1E1A"/></top><bottom style="double">', $styles);
        // Filter on the header row; name column and header rows frozen; A4 landscape, one page wide, header rows and page numbers on every page.
        $this->assertStringContainsString('<autoFilter ref="A6:AA8"/>', $sheet);
        $this->assertStringContainsString('<definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\'Salary listing\'!$A$6:$AA$8</definedName>', $workbook);
        $this->assertStringContainsString('<pane xSplit="3" ySplit="6" topLeftCell="D7" activePane="bottomRight" state="frozen"/>', $sheet);
        $this->assertStringContainsString('<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>', $sheet);
        $this->assertStringContainsString('<pageSetUpPr fitToPage="1"/>', $sheet);
        $this->assertStringContainsString('<oddFooter>&amp;CPage &amp;P of &amp;N</oddFooter>', $sheet);
        $this->assertStringContainsString('<definedName name="_xlnm.Print_Titles" localSheetId="0">\'Salary listing\'!$5:$6</definedName>', $workbook);
        // Widths: long name capped.
        $this->assertStringContainsString('<col min="2" max="2" width="45" customWidth="1"/>', $sheet);

        $this->assertDatabaseHas('audit_logs', ['action' => 'Exported payroll register', 'tenant_id' => $this->tenant->id]);
        $this->assertStringContainsString('2 employees · Excel', (string) AuditLog::where('action', 'Exported payroll register')->latest('id')->value('target'));
    }

    private function styleOf(string $sheet, string $cell): int
    {
        preg_match('/<c r="'.$cell.'"[^>]* s="(\d+)"/', $sheet, $m);

        return (int) ($m[1] ?? 0);
    }

    private function xfOf(string $styles, int $index): string
    {
        preg_match('/<cellXfs[^>]*>(.*)<\/cellXfs>/s', $styles, $m);
        preg_match_all('/<xf [^>]*?(?:\/>|>.*?<\/xf>)/s', $m[1], $xfs);

        return $xfs[0][$index];
    }

    public function test_salary_listing_excel_follows_bm_and_marks_a_run_not_yet_finalised(): void
    {
        $draft = $this->listingRun('approved');
        Payslip::where('payroll_run_id', $draft->id)->update(['notes' => null]);

        $response = $this->actingHr()->get(route('payroll.export.listing', [$draft, 'lang' => 'ms']))
            ->assertOk()->assertDownload('salary-listing-2026-06-monthly-'.$draft->id.'-belum-muktamad.xlsx');
        [$rows, $sheet, $workbook, $styles] = $this->readListing($response);

        $this->assertSame(['Senarai gaji · Jun 2026 · BELUM DIMUKTAMADKAN, angka masih boleh berubah'], $rows[2]);
        $this->assertStringStartsWith('Bulanan  ·  Bulan gaji: Jun 2026  ·  Dijana: ', $rows[3][0]);
        $this->assertStringNotContainsString('June', $rows[3][0]);
        $this->assertSame([3 => 'Pendapatan', 11 => 'Potongan', 22 => 'Bersih', 23 => 'Majikan'], $rows[5]);
        $this->assertSame(['Gaji pokok', "Gaji kasar\n(termasuk tuntutan)", 'Jumlah potongan', 'Gaji bersih'], [$rows[6][3], $rows[6][10], $rows[6][21], $rows[6][22]]);
        $this->assertSame('Jumlah', $rows[9][1]);
        $this->assertStringContainsString('\'Senarai gaji\'!$5:$6', $workbook);
        $this->assertStringContainsString('Halaman &amp;P daripada &amp;N', $sheet);
        // Remarks empty for everyone: its label still sits left, as text.
        $this->assertStringContainsString('horizontal="left"', $this->xfOf($styles, $this->styleOf($sheet, 'AA6')));

        $en = $this->actingHr()->get(route('payroll.export.listing', $draft))
            ->assertOk()->assertDownload('salary-listing-2026-06-monthly-'.$draft->id.'-not-finalised.xlsx');
        $this->assertSame(['Salary listing · June 2026 · NOT FINALISED, figures can still change'], $this->readListing($en)[0][2]);
        $this->assertStringContainsString('· draft', (string) AuditLog::where('action', 'Exported payroll register')->latest('id')->value('target'));
    }

    public function test_salary_listing_gross_includes_claims_and_every_row_adds_up_to_the_payslip_net(): void
    {
        $run = $this->finalizedRun();
        // Worker: claims 250 paid on top (payslip gross stays 5,000 for EPF/PCB), PCB override, an advance.
        Payslip::where('payroll_run_id', $run->id)->update([
            'claims_reimbursement' => 250, 'pcb_override' => 75, 'mid_month_advance' => 1000,
            'total_deductions' => 1660, 'net_pay' => 3590,
        ]);
        // Zed: deductions above pay, shortfall of 300 carried to next month (total deductions lowered, net 0).
        $zed = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Zed', 'staff_id' => 'AC-0008', 'status' => 'active', 'workload' => 'green']);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $zed->id,
            'basic' => 1000, 'gross' => 1000, 'claims_reimbursement' => 40.55, 'mid_month_advance' => 1340.55,
            'total_deductions' => 1040.55, 'carried_forward_amount' => 300, 'net_pay' => 0, 'employer_cost' => 1000]);

        [, $lines] = SalaryListing::lines($run->fresh());
        $deductions = array_diff(SalaryListing::DEDUCTION_COLUMNS, ['total_deductions']);
        foreach ($lines as $line) {
            $earnings = $line['basic'] + $line['bonus'] + $line['allowances'] + $line['overtime'] + $line['other_earnings'] + $line['unpaid'] + $line['claims'];
            $this->assertEqualsWithDelta($line['gross_salary'], $earnings, 0.001);
            $this->assertEqualsWithDelta($line['total_deductions'], array_sum(array_map(fn ($k) => $line[$k], $deductions)), 0.001);
            $this->assertEqualsWithDelta($line['net'], $line['gross_salary'] - $line['total_deductions'], 0.001);
        }
        $worker = $lines[0];
        $this->assertSame([5250.0, 75.0, 1000.0, 0.0, 3590.0], [$worker['gross_salary'], $worker['pcb'], $worker['advance'], $worker['other_deductions'], $worker['net']]);
        $this->assertSame([1040.55, -300.0, 0.0, 1040.55, 0.0], [$lines[1]['gross_salary'], $lines[1]['carried_forward'], $lines[1]['other_deductions'], $lines[1]['total_deductions'], $lines[1]['net']]);

        // The payslip's own gross is untouched.
        $this->assertSame(5000.0, (float) Payslip::where('employee_id', $this->emp->id)->value('gross'));
    }

    public function test_salary_listing_excel_is_refused_to_other_roles_and_another_company(): void
    {
        $run = $this->listingRun();
        foreach (['employee', 'manager', 'management'] as $role) {
            $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.com', 'password' => Hash::make('password')]);
            $user->tenants()->attach($this->tenant->id, ['role' => $role]);
            $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id])
                ->get(route('payroll.export.listing', $run))->assertForbidden();
        }

        $director = User::create(['name' => 'Dir', 'email' => 'dir@example.com', 'password' => Hash::make('password')]);
        $director->tenants()->attach($this->tenant->id, ['role' => 'director']);
        $response = $this->actingAs($director)->withSession(['current_tenant' => $this->tenant->id])
            ->get(route('payroll.export.listing', $run))->assertOk();
        unlink($response->baseResponse->getFile()->getPathname());

        $other = Tenant::create(['slug' => 'rival', 'name' => 'Rival', 'initials' => 'RV']);
        $foreign = PayrollRun::forceCreate(['tenant_id' => $other->id, 'period' => '2026-06', 'status' => 'finalized', 'finalized_at' => now()]);
        $this->assertContains($this->actingHr()->get(route('payroll.export.listing', $foreign))->status(), [403, 404]);
        $this->assertSame(1, AuditLog::where('action', 'Exported payroll register')->count());
    }

    public function test_salary_listing_offers_excel_for_finalized_and_draft_runs_and_keeps_the_csv(): void
    {
        $run = $this->finalizedRun();
        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'listing', 'run' => $run->id]))
            ->assertOk()
            ->assertSee('data-testid="salary-listing-xlsx"', false)
            ->assertSee(route('payroll.export.listing', $run), false)
            ->assertSee(route('payroll.export.register', $run), false)
            ->assertSee('Download Excel');

        $draft = $this->finalizedRun('draft');
        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'listing', 'run' => $draft->id]))
            ->assertOk()
            ->assertSee(route('payroll.export.listing', $draft), false)
            ->assertDontSee(route('payroll.export.register', $draft), false);
    }

    public function test_register_csv_has_the_listing_columns_in_the_listing_order(): void
    {
        $run = $this->listingRun();
        $csv = $this->actingHr()->get("/app/payroll/runs/{$run->id}/register")->assertOk()->streamedContent();

        $this->assertSame([
            '"Staff ID",Employee,Department,"Basic salary",Bonus,Allowance,Overtime,Others,"Unpaid leave",Claims,"Gross salary (includes claims)",EPF,"Tax (PCB)",SOCSO,EIS,SKBBK,Zakat,Advance,Deduction,CP38,"Carried to next month","Total deductions","Net pay","EPF (Employer)","SOCSO (Employer)","EIS (Employer)","HRDF levy","Total employer cost",Remarks',
            "AC-0008,\"'=1+1 Zed Binti Abdullah Rahman Sulaiman Al-Hafiz\",,1000.00,0.00,0.00,0.00,0.00,-100.00,0.00,900.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,900.00,0.00,0.00,0.00,0.00,900.00,\"Unpaid 3 days\"",
        ], array_slice(explode("\n", trim($csv)), 0, 2));
        $header = str_getcsv(explode("\n", $csv)[0], ',', '"', '');
        $this->assertSame([], array_values(array_diff_assoc($header, array_unique($header))), 'CSV header names must be unique');
        $this->actingHr()->get("/app/payroll/runs/{$run->id}/register")->assertDownload('payroll-register-2026-06-monthly-'.$run->id.'.csv');
    }

    public function test_register_csv_keeps_a_remark_with_a_backslash_quote_in_one_text_cell(): void
    {
        $run = $this->finalizedRun();
        Payslip::where('payroll_run_id', $run->id)->update(['notes' => 'paid \\",=1+1']);

        $csv = $this->actingHr()->get("/app/payroll/runs/{$run->id}/register")->assertOk()->streamedContent();
        $lines = array_map(fn (string $l) => str_getcsv($l, ',', '"', ''), explode("\n", trim($csv)));

        $this->assertCount(count($lines[0]), $lines[1]);
        $this->assertSame('paid \\",=1+1', $lines[1][array_search('Remarks', $lines[0], true)]);
        foreach ($lines[1] as $cell) {
            $this->assertDoesNotMatchRegularExpression('/^=/', $cell);
        }
    }

    // ── Payroll summary ───────────────────────────────────────────

    public function test_summary_adds_months_without_counting_the_mid_month_advance_twice(): void
    {
        $this->finalizedRun();   // June: gross 5000, net 4295
        $mid = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-07', 'kind' => 'mid_month', 'label' => 'July 2026 mid-month', 'status' => 'finalized', 'finalized_at' => now()]);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $mid->id, 'employee_id' => $this->emp->id,
            'basic' => 2000, 'gross' => 2000, 'net_pay' => 2000, 'employer_cost' => 2000]);
        $july = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-07', 'label' => 'July 2026', 'status' => 'finalized', 'finalized_at' => now()]);
        Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $july->id, 'employee_id' => $this->emp->id,
            'basic' => 5000, 'gross' => 5000, 'epf_employee' => 550, 'epf_employer' => 650, 'pcb' => 120,
            'mid_month_advance' => 2000, 'total_deductions' => 2670, 'net_pay' => 2330, 'employer_cost' => 5650]);
        // A draft run and a run from 2025 stay out.
        PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-08', 'label' => 'Aug 2026', 'status' => 'draft']);
        PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2025-12', 'label' => 'Dec 2025', 'status' => 'finalized', 'finalized_at' => now()]);

        $response = $this->actingHr()->get('/app/payroll/summary/2026');
        $response->assertOk();
        $lines = array_map('str_getcsv', array_filter(explode("\n", $response->streamedContent())));

        $this->assertCount(4, $lines);   // header, June, July, TOTAL
        $july = array_combine($lines[0], $lines[2]);
        $this->assertSame('2026-07', $july['Month']);
        $this->assertSame('1', $july['Staff paid']);
        $this->assertSame('5000.00', $july['Gross pay']);
        $this->assertSame('4330.00', $july['Net paid']);   // 2000 advance + 2330 month end
        $this->assertSame('5650.00', $july['Total employer cost']);
        $total = array_combine($lines[0], $lines[3]);
        $this->assertSame('10000.00', $total['Gross pay']);
        $this->assertSame('8625.00', $total['Net paid']);
    }

    public function test_submission_tab_links_the_register_and_the_summary(): void
    {
        $run = $this->finalizedRun();

        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'submission', 'run' => $run->id]))
            ->assertOk()
            ->assertSee(route('payroll.export.register', $run), false)
            ->assertSee(route('payroll.export.summary', 2026), false)
            ->assertSee('<option value="2026">', false);
    }

    public function test_employee_cannot_download_summary(): void
    {
        $this->actingEmployee()->get('/app/payroll/summary/2026')->assertForbidden();
    }

    // ── Statutory report ──────────────────────────────────────────

    public function test_privileged_user_downloads_statutory_report(): void
    {
        $run = $this->finalizedRun();

        $response = $this->actingHr()->get("/app/payroll/runs/{$run->id}/statutory-report");
        $response->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString('EPF12345678', $csv);
        $this->assertStringContainsString('880101-14-5500', $csv);
        $this->assertStringContainsString('550.00', $csv);   // EPF employee
        $this->assertStringContainsString('650.00', $csv);   // EPF employer
        $this->assertStringContainsString('120.00', $csv);   // PCB
    }

    public function test_employee_cannot_download_statutory_report(): void
    {
        $run = $this->finalizedRun();
        $this->actingEmployee()->get("/app/payroll/runs/{$run->id}/statutory-report")->assertForbidden();
    }

    // ── Finalized-only + tenant isolation ─────────────────────────

    public function test_cannot_export_a_draft_run(): void
    {
        $draft = $this->finalizedRun('draft');
        $this->actingHr()->get("/app/payroll/runs/{$draft->id}/bank-file")->assertStatus(422);
        $this->actingHr()->get("/app/payroll/runs/{$draft->id}/statutory-report")->assertStatus(422);
    }

    public function test_cannot_export_a_run_from_another_tenant(): void
    {
        $other = Tenant::create(['slug' => 'rival', 'name' => 'Rival', 'initials' => 'RV']);
        $foreign = PayrollRun::forceCreate(['tenant_id' => $other->id, 'period' => '2026-06', 'status' => 'finalized', 'finalized_at' => now()]);

        $response = $this->actingHr()->get("/app/payroll/runs/{$foreign->id}/bank-file");
        $this->assertContains($response->status(), [403, 404]);
    }
    // ── Agency upload files (spec F6/F7) ──────────────────────────

    public function test_cp39_downloads_for_a_finalized_run_and_is_audited(): void
    {
        $this->tenant->update(['employer_tin' => '9123456708']);
        $run = $this->finalizedRun();
        $res = $this->actingHr()->get(route('payroll.export.statutory-file', [$run, 'cp39']));
        $res->assertOk();
        $this->assertStringContainsString('912345670806_2026.txt', (string) $res->headers->get('content-disposition'));
        $this->assertStringStartsWith('H9123456708', $res->streamedContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'Exported statutory file']);
    }

    public function test_statutory_file_is_refused_while_its_employer_number_is_blank(): void
    {
        $run = $this->finalizedRun();
        foreach (['kwsp-form-a' => 'KWSP employer number', 'perkeso-8a' => 'PERKESO employer code', 'cp39' => 'LHDN E number'] as $key => $name) {
            $res = $this->actingHr()->get(route('payroll.export.statutory-file', [$run, $key]));
            $res->assertStatus(422);
            $this->assertStringContainsString("Set your {$name} in Company Settings.", $res->getContent());
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'Exported statutory file']);

        // Payment → Submission sends HR to the card that fixes it instead of a download.
        $this->actingHr()->get(route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'submission', 'run' => $run->id]))
            ->assertOk()->assertSee('data-testid="missing-perkeso-8a"', false)
            ->assertDontSee(route('payroll.export.statutory-file', [$run, 'perkeso-8a']), false);

        $this->tenant->update(['socso_employer_code' => 'B3200012345Z']);
        $this->actingHr()->get(route('payroll.export.statutory-file', [$run, 'perkeso-8a']))->assertOk();
    }

    public function test_statutory_file_refuses_a_draft_run_an_unknown_key_an_employee_and_another_tenant(): void
    {
        $draft = $this->finalizedRun('draft');
        $this->actingHr()->get(route('payroll.export.statutory-file', [$draft, 'cp39']))->assertStatus(422);

        $draft->forceFill(['status' => 'finalized', 'finalized_at' => now()])->save();
        $this->actingHr()->get(route('payroll.export.statutory-file', [$draft, 'nope']))->assertNotFound();
        $this->actingEmployee()->get(route('payroll.export.statutory-file', [$draft, 'cp39']))->assertForbidden();

        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $foreign = PayrollRun::forceCreate(['tenant_id' => $other->id, 'period' => '2026-06', 'label' => 'June 2026', 'status' => 'finalized', 'finalized_at' => now()]);
        // Same as the bank-file case above: the tenant scope hides another tenant's run
        // from route-model binding, so this is a 404 rather than a 403.
        $this->assertContains($this->actingHr()->get(route('payroll.export.statutory-file', [$foreign, 'cp39']))->status(), [403, 404]);
    }

    public function test_hrd_corp_file_is_refused_when_the_levy_is_off(): void
    {
        $run = $this->finalizedRun();
        $this->actingHr()->get(route('payroll.export.statutory-file', [$run, 'hrdcorp']))->assertStatus(422);
    }

    // ── Accounting journal (spec F16) ─────────────────────────────

    public function test_journal_csv_balances_and_uses_tenant_account_codes(): void
    {
        $run = $this->finalizedRun();
        $run->forceFill(['payment_date' => '2026-06-30'])->save();
        $this->tenant->update(['journal_accounts' => ['salaries' => '900-100', 'net_pay' => '400-100']]);

        $res = $this->actingHr()->get(route('payroll.export.journal', $run))->assertOk();
        $lines = array_map('str_getcsv', array_filter(explode("\n", $res->streamedContent())));

        $this->assertSame(['Date', 'Account Code', 'Account Name', 'Description', 'Debit', 'Credit'], $lines[0]);
        $this->assertContains(['2026-06-30', '900-100', 'Salaries and wages', 'Payroll June 2026', '5000.00', ''], $lines);
        $this->assertContains(['2026-06-30', '400-100', 'Net pay payable', 'Payroll June 2026', '', '4295.00'], $lines);
        $this->assertContains(['2026-06-30', '', 'EPF payable', 'Payroll June 2026', '', '1200.00'], $lines);
        $this->assertEqualsWithDelta(array_sum(array_map('floatval', array_column(array_slice($lines, 1), 4))), array_sum(array_map('floatval', array_column(array_slice($lines, 1), 5))), 0.001);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Exported accounting journal']);
    }

    public function test_journal_is_refused_when_it_does_not_balance(): void
    {
        $run = $this->finalizedRun();
        $run->payslips()->update(['net_pay' => 4000]);

        $this->actingHr()->get(route('payroll.export.journal', $run))->assertStatus(422);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'Exported accounting journal']);
    }

    public function test_journal_is_closed_to_employees_other_tenants_and_draft_runs(): void
    {
        $this->actingEmployee()->get(route('payroll.export.journal', $this->finalizedRun()))->assertForbidden();

        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $foreign = PayrollRun::forceCreate(['tenant_id' => $other->id, 'period' => '2026-06', 'label' => 'June 2026', 'status' => 'finalized', 'finalized_at' => now()]);
        $this->actingHr()->get(route('payroll.export.journal', $foreign))->assertNotFound();

        $draft = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-07', 'label' => 'July 2026', 'status' => 'draft']);
        $this->actingHr()->get(route('payroll.export.journal', $draft))->assertStatus(422);
    }

    public function test_hr_saves_journal_account_codes_and_unknown_lines_are_rejected(): void
    {
        $this->actingHr()->post(route('admin.settings.update'), ['name' => 'Acme', 'journal_accounts' => ['salaries' => '900-100', 'allowances' => '']])
            ->assertSessionHasNoErrors();
        $this->assertSame(['salaries' => '900-100'], $this->tenant->fresh()->journal_accounts);

        $this->actingHr()->post(route('admin.settings.update'), ['name' => 'Acme', 'journal_accounts' => ['bogus' => '1']])
            ->assertSessionHasErrors('journal_accounts');
    }
}
