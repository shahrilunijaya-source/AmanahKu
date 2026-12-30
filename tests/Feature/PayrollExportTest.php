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
        $this->assertSame('300.00', $row['Other earnings']);
        $this->assertSame('5300.00', $row['Gross pay']);
        $this->assertSame('200.00', $row['Loans & other']);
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
            ->assertSeeInOrder(['Worker', '5,000.00', '550.00', '4,295.00', 'zakat via employer', 'Zed', '1,000.00', '−100.00', '900.00'])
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
        $path = (string) tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($path, file_get_contents($response->baseResponse->getFile()->getPathname()));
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
        $run = $this->listingRun();

        $response = $this->actingHr()->get(route('payroll.export.listing', $run))
            ->assertOk()->assertDownload('salary-listing-2026-06-monthly-'.$run->id.'.xlsx');
        [$rows, $sheet, $workbook, $styles] = $this->readListing($response);

        $this->assertSame(['Salary listing · Acme'], $rows[1]);
        $this->assertSame(['June 2026 · Pay month: June 2026'], $rows[2]);
        $this->assertArrayNotHasKey(3, array_filter($rows, fn ($r) => $r !== []));
        // Group row: each label at the first column of its span, merged across it.
        $this->assertSame([3 => 'Earnings', 10 => 'Deductions', 19 => 'Take home', 21 => 'Employer'], $rows[4]);
        $this->assertStringContainsString('<mergeCell ref="D4:J4"/><mergeCell ref="K4:S4"/><mergeCell ref="T4:U4"/><mergeCell ref="V4:X4"/>', $sheet);
        $columns = SalaryListing::columns();
        $this->assertSame(['#', 'Staff name', 'Staff ID', ...array_column($columns, 1), 'Remarks'], array_values($rows[5]));

        // Same order as the screen (by name: '=1+1 Zed…' sorts before 'Worker'); numbers are numbers, zero is blank.
        $this->assertSame([0 => 1.0, 1 => '=1+1 Zed Binti Abdullah Rahman Sulaiman Al-Hafiz', 2 => 'AC-0008', 3 => 1000.0, 8 => -100.0, 9 => 900.0, 20 => 900.0, 24 => 'Unpaid 3 days'], $rows[6]);
        $this->assertSame(2.0, $rows[7][0]);
        $this->assertSame('Worker', $rows[7][1]);
        $this->assertSame(5000.0, $rows[7][3]);
        $this->assertSame(550.0, $rows[7][10]);
        $this->assertSame(4295.0, $rows[7][20]);
        $this->assertSame('=HYPERLINK("http://x","click")', $rows[7][24]);
        $this->assertArrayNotHasKey(4, $rows[7]); // bonus 0 → blank
        // Totals: whole run, blank for zero.
        $this->assertSame('Total', $rows[8][1]);
        $this->assertSame(6000.0, $rows[8][3]);
        $this->assertSame(-100.0, $rows[8][8]);
        $this->assertSame(5195.0, $rows[8][20]);
        $this->assertArrayNotHasKey(4, $rows[8]);

        // Text is never a formula; minus figures stay numeric.
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('<c r="I6" s="2"><v>-100</v></c>', $sheet);
        // Gross (J) and net (U) bold, totals ruled (style 9: thin above, double below).
        $this->assertStringContainsString('<c r="J6" s="3">', $sheet);
        $this->assertStringContainsString('<c r="U7" s="3">', $sheet);
        $this->assertStringContainsString('<c r="D7" s="2">', $sheet);
        $this->assertStringContainsString('<c r="U8" s="9">', $sheet);
        $this->assertStringContainsString('<c r="Y8" s="8"/>', $sheet);
        $this->assertStringContainsString('<top style="thin"><color auto="1"/></top><bottom style="double">', $styles);
        // Labels over figures sit right, even over a column blank all the way down (bonus, E); text labels left.
        $this->assertStringContainsString('<c r="E5" t="inlineStr" s="7">', $sheet);
        $this->assertStringContainsString('<c r="B5" t="inlineStr" s="6">', $sheet);
        $this->assertStringContainsString('<c r="Y5" t="inlineStr" s="6">', $sheet);
        // Name column and header rows frozen; landscape, one page wide, header rows on every page.
        $this->assertStringContainsString('<pane xSplit="3" ySplit="5" topLeftCell="D6" activePane="bottomRight" state="frozen"/>', $sheet);
        $this->assertStringContainsString('<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>', $sheet);
        $this->assertStringContainsString('<pageSetUpPr fitToPage="1"/>', $sheet);
        $this->assertStringContainsString('<definedName name="_xlnm.Print_Titles" localSheetId="0">\'Salary listing\'!$4:$5</definedName>', $workbook);
        // Widths: long name capped, a money column wide enough for its figure.
        $this->assertStringContainsString('<col min="2" max="2" width="45" customWidth="1"/>', $sheet);

        $this->assertDatabaseHas('audit_logs', ['action' => 'Exported payroll register', 'tenant_id' => $this->tenant->id]);
        $this->assertStringContainsString('2 employees · Excel', (string) AuditLog::where('action', 'Exported payroll register')->latest('id')->value('target'));
    }

    public function test_salary_listing_excel_follows_bm_and_marks_a_draft(): void
    {
        $draft = $this->listingRun('draft');

        $response = $this->actingHr()->get(route('payroll.export.listing', [$draft, 'lang' => 'ms']))
            ->assertOk()->assertDownload('salary-listing-2026-06-monthly-'.$draft->id.'-draf-belum-dimuktamadkan.xlsx');
        [$rows, , $workbook] = $this->readListing($response);

        $this->assertSame(['Senarai gaji · Acme · DRAF, belum dimuktamadkan'], $rows[1]);
        $this->assertSame(['June 2026 · Bulan gaji: Jun 2026'], $rows[2]);
        $this->assertSame([3 => 'Pendapatan', 10 => 'Potongan', 19 => 'Dibawa pulang', 21 => 'Majikan'], $rows[4]);
        $this->assertSame(['#', 'Nama staf', 'ID staf', ...array_column(SalaryListing::columns(), 2), 'Catatan'], array_values($rows[5]));
        $this->assertSame('Jumlah', $rows[8][1]);
        $this->assertStringContainsString('\'Senarai gaji\'!$4:$5', $workbook);

        $en = $this->actingHr()->get(route('payroll.export.listing', $draft))
            ->assertOk()->assertDownload('salary-listing-2026-06-monthly-'.$draft->id.'-draft-not-finalised.xlsx');
        $this->assertSame(['Salary listing · Acme · DRAFT, not finalised'], $this->readListing($en)[0][1]);
        $this->assertStringContainsString('· draft', (string) AuditLog::where('action', 'Exported payroll register')->latest('id')->value('target'));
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
        $this->actingAs($director)->withSession(['current_tenant' => $this->tenant->id])
            ->get(route('payroll.export.listing', $run))->assertOk();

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

    public function test_register_csv_is_unchanged_by_the_excel_listing(): void
    {
        $run = $this->listingRun();
        $csv = $this->actingHr()->get("/app/payroll/runs/{$run->id}/register")->assertOk()->streamedContent();

        $this->assertSame([
            '"Staff ID",Employee,Department,Basic,"Fixed allowances",Overtime,Bonus,"Other earnings","Unpaid leave","Gross pay",EPF,SOCSO,EIS,SKBBK,PCB,Zakat,CP38,"Mid-month advance","Loans & other","Total deductions","Claims reimbursed","Net pay","EPF (Employer)","SOCSO (Employer)","EIS (Employer)","HRDF levy","Total employer cost"',
            "AC-0008,\"'=1+1 Zed Binti Abdullah Rahman Sulaiman Al-Hafiz\",,1000.00,0.00,0.00,0.00,0.00,-100.00,900.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,900.00,0.00,0.00,0.00,0.00,900.00",
        ], array_slice(explode("\n", trim($csv)), 0, 2));
        $this->actingHr()->get("/app/payroll/runs/{$run->id}/register")->assertDownload('payroll-register-2026-06-monthly-'.$run->id.'.csv');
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
