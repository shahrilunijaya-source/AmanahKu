<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeProgression;
use App\Models\PayrollNotice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmploymentRecordService;
use App\Services\JoinedDateBulkUpdate;
use App\Support\Xlsx;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Tests\Unit\XlsxReadTest;

/** Bulk joined date update on Add & Import Staff: template, upload, preview, confirm. */
class JoinedDateBulkUpdateTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
    }

    private function login(string $role, string $dataScope = 'company', array $attrs = []): void
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role, 'data_scope' => $dataScope]);
        Employee::create(array_merge(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => ucfirst($role), 'staff_id' => 'AC09999', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2015-01-05'], $attrs));
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);
    }

    private function staff(string $name, string $staffId, ?string $joinedAt = '2019-04-01', array $attrs = []): Employee
    {
        $e = Employee::create(array_merge(['tenant_id' => $this->tenant->id, 'name' => $name, 'staff_id' => $staffId, 'status' => 'active', 'workload' => 'green', 'joined_at' => $joinedAt], $attrs));
        app(EmploymentRecordService::class)->hire($e);

        return $e;
    }

    /** @param  array<int, list<mixed>>  $rows */
    private function upload(array $rows): UploadedFile
    {
        return new UploadedFile(XlsxReadTest::build([['ID', 'Staff ID', 'Name', 'Current joined date', 'New joined date (dd/mm/yyyy)'], ...$rows]), 'joined.xlsx', null, null, true);
    }

    /** @return array<string, mixed> the flashed preview: token and rows */
    private function preview(UploadedFile $file): array
    {
        $response = $this->post(route('employees.joined-dates.preview'), ['file' => $file])->assertSessionHasNoErrors();
        $preview = $response->getSession()->get('joined_dates_preview');
        $this->assertIsArray($preview, (string) $response->getSession()->get('error'));

        return $preview;
    }

    private function confirm(string $token): void
    {
        $this->post(route('employees.joined-dates.apply'), ['token' => $token]);
    }

    public function test_template_lists_current_staff_of_this_company_only(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01');
        $this->staff('Old Leaver', 'AC00003', '2010-01-01', ['archived_at' => now()]);
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        Employee::create(['tenant_id' => $other->id, 'name' => 'Foreign', 'staff_id' => 'OT00001', 'status' => 'active', 'workload' => 'green']);

        $response = $this->get(route('employees.joined-dates.template'))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $rows = array_values(Xlsx::read($response->getFile()->getPathname(), 100));

        $this->assertSame(JoinedDateBulkUpdate::HEADER, $rows[0]);
        $this->assertStringContainsString('05/11/2018 is 5 November 2018', $rows[0][4]);
        $this->assertSame([(float) $ali->id, 'AC00002', 'Ali Ahmad', '01/04/2019'], $rows[1]);
        $this->assertCount(3, array_filter($rows)); // header, Ali, the HR user; no leaver, no other company
        $this->assertCount(3 + JoinedDateBulkUpdate::BLANK_ROWS, $rows); // plus the text-formatted empty rows
    }

    public function test_round_trip_previews_then_updates_exactly_the_changed_staff(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01');
        $siti = $this->staff('Siti Noor', 'AC00003', '2020-06-15');
        $kept = $this->staff('Kept Same', 'AC00004', '2021-02-01');
        $blank = $this->staff('Blank Row', 'AC00005', '2022-03-01');

        $preview = $this->preview($this->upload([
            [(string) $ali->id, 'AC00002', 'Ali Ahmad', '01/04/2019', '15/11/2018'],   // text, day first
            [(string) $siti->id, 'AC00003', 'Siti Noor', '15/06/2020', ['date' => 43831]], // real Excel date: 01/01/2020
            [(string) $kept->id, 'AC00004', 'Kept Same', '01/02/2021', '01/02/2021'],
            [(string) $blank->id, 'AC00005', 'Blank Row', '01/03/2022', null],
        ]));

        $byStaff = collect($preview['rows'])->keyBy('staff_id');
        $this->assertSame(['change', '2018-11-15'], [$byStaff['AC00002']['outcome'], $byStaff['AC00002']['new']]);
        $this->assertSame(['change', '2020-01-01'], [$byStaff['AC00003']['outcome'], $byStaff['AC00003']['new']]);
        $this->assertSame('unchanged', $byStaff['AC00004']['outcome']);
        $this->assertSame('unchanged', $byStaff['AC00005']['outcome']);
        // Preview writes nothing.
        $this->assertSame('2019-04-01', $ali->refresh()->joined_at->toDateString());

        $this->get('/app/staff-load')->assertOk()->assertSee('Will change')->assertSee('Confirm and update 2 staff');

        $noticesBefore = PayrollNotice::count();
        $this->confirm($preview['token']);

        $this->assertSame('2018-11-15', $ali->refresh()->joined_at->toDateString());
        $this->assertSame('2020-01-01', $siti->refresh()->joined_at->toDateString());
        $this->assertSame('2021-02-01', $kept->refresh()->joined_at->toDateString());
        $this->assertSame('2022-03-01', $blank->refresh()->joined_at->toDateString());

        $audits = AuditLog::where('field', 'joined_at')->orderBy('id')->get();
        $this->assertSame([[$ali->id, '2019-04-01', '2018-11-15'], [$siti->id, '2020-06-15', '2020-01-01']],
            $audits->map(fn ($a) => [$a->subject_id, json_decode($a->old_value), json_decode($a->new_value)])->all());
        $this->assertSame('2 changed', AuditLog::where('action', 'Bulk updated joined dates')->sole()->target);
        // Long-serving staff: a correction opens no overdue hire notices.
        $this->assertSame($noticesBefore, PayrollNotice::count());
    }

    public function test_bad_rows_are_reported_and_never_applied_while_good_rows_are(): void
    {
        $this->login('hr');
        $good = $this->staff('Good Row', 'AC00002', '2019-04-01');
        $dup = $this->staff('Twice Listed', 'AC00003', '2019-04-01');
        $bad = $this->staff('Bad Date', 'AC00004', '2019-04-01');

        $preview = $this->preview($this->upload([
            [(string) $good->id, 'AC00002', 'Good Row', '', '02/04/2019'],
            [(string) $dup->id, 'AC00003', 'Twice Listed', '', '01/01/2019'],
            [null, 'AC00003', 'Twice Listed', '', '02/01/2019'],                // same person by Staff ID
            [(string) $bad->id, 'AC00004', 'Bad Date', '', '05/11/18'],         // two-digit year
            [(string) $bad->id + 100, '', 'Ghost', '', '01/01/2019'],           // unknown ID
            [null, 'ZZ99999', 'Nobody', '', '01/01/2019'],                       // unknown Staff ID
            [(string) $good->id, 'AC00004', 'Mismatch', '', '01/01/2019'],      // ID and Staff ID disagree
            [null, 'AC00004', 'Bad Date', '', '31/02/2020'],                     // impossible (also a duplicate)
            [null, null, 'No Id', '', '01/01/2019'],
        ]));

        $rows = collect($preview['rows'])->keyBy('row');
        $this->assertSame('change', $rows[2]['outcome']);
        $this->assertStringContainsString('more than once (rows 3, 4)', $rows[3]['reason']);
        $this->assertStringContainsString('more than once (rows 3, 4)', $rows[4]['reason']);
        $this->assertStringContainsString('Unknown staff: ID', $rows[6]['reason']);
        $this->assertStringContainsString('Unknown staff: Staff ID ZZ99999', $rows[7]['reason']);
        $this->assertStringContainsString('does not match', $rows[8]['reason']);
        $this->assertStringContainsString('No ID or Staff ID', $rows[10]['reason']);
        $this->assertSame(['error'], $rows->except(2)->pluck('outcome')->unique()->values()->all());
        $this->assertCount(1, session('joined_dates_plan')['changes']);

        // The ambiguous and impossible dates on their own, outside the duplicate.
        $this->assertStringContainsString('Unclear date', JoinedDateBulkUpdate::parseDate('05/11/18')[1]);
        $this->assertStringContainsString('not a real date', JoinedDateBulkUpdate::parseDate('31/02/2020')[1]);
        $this->assertStringContainsString('Not a date', JoinedDateBulkUpdate::parseDate(43831.0)[1]);
        $this->assertSame(['2018-11-05', null], JoinedDateBulkUpdate::parseDate('5-11-2018'));
        $this->assertSame(['2018-11-05', null], JoinedDateBulkUpdate::parseDate('2018-11-05'));

        $this->get('/app/staff-load')->assertSee('Rows with an error and rows with no change are not touched.');

        $this->confirm($preview['token']);

        $this->assertSame('2019-04-02', $good->refresh()->joined_at->toDateString());
        $this->assertSame('2019-04-01', $dup->refresh()->joined_at->toDateString());
        $this->assertSame('2019-04-01', $bad->refresh()->joined_at->toDateString());
    }

    public function test_staff_of_another_company_are_unknown_even_by_id(): void
    {
        $this->login('hr');
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $foreign = Employee::create(['tenant_id' => $other->id, 'name' => 'Foreign', 'staff_id' => 'OT00001', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2019-04-01']);

        $preview = $this->preview($this->upload([
            [(string) $foreign->id, 'OT00001', 'Foreign', '', '01/01/2018'],
            [null, 'OT00001', 'Foreign', '', '01/01/2018'],
        ]));

        $this->assertSame(['error', 'error'], array_column($preview['rows'], 'outcome'));
        $this->assertSame([], session('joined_dates_plan')['changes']);

        // A forged plan carrying the foreign id changes nothing either.
        session()->put('joined_dates_plan', ['token' => 'forged', 'tenant_id' => $this->tenant->id, 'changes' => [['id' => $foreign->id, 'from' => '2019-04-01', 'to' => '2018-01-01']]]);
        $this->post(route('employees.joined-dates.apply'), ['token' => 'forged'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, "ID {$foreign->id} is no longer a current staff member"));

        $this->assertSame('2019-04-01', Employee::withoutGlobalScopes()->find($foreign->id)->joined_at->toDateString());
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('field', 'joined_at')->count());
    }

    public function test_a_date_changed_after_the_preview_is_not_overwritten(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01');
        $preview = $this->preview($this->upload([[(string) $ali->id, 'AC00002', '', '', '01/01/2019']]));

        $ali->forceFill(['joined_at' => '2019-03-01'])->save();
        $this->post(route('employees.joined-dates.apply'), ['token' => $preview['token']])->assertSessionHas('error');

        $this->assertSame('2019-03-01', $ali->refresh()->joined_at->toDateString());
    }

    public function test_expired_or_wrong_token_and_bad_files_change_nothing(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01');
        $preview = $this->preview($this->upload([[(string) $ali->id, 'AC00002', '', '', '01/01/2019']]));

        $this->post(route('employees.joined-dates.apply'), ['token' => 'wrong'])->assertSessionHas('error', 'That preview has expired. Upload the file again.');
        $this->post(route('employees.joined-dates.apply'), ['token' => $preview['token']])->assertSessionHas('error');
        $this->assertSame('2019-04-01', $ali->refresh()->joined_at->toDateString());

        $csv = UploadedFile::fake()->createWithContent('joined.xlsx', "not,a,workbook\n");
        $this->post(route('employees.joined-dates.preview'), ['file' => $csv])->assertSessionHas('error', fn ($m) => str_contains($m, 'not a valid Excel workbook'));

        $notTemplate = new UploadedFile(XlsxReadTest::build([['name', 'joined'], ['Ali', '01/01/2019']]), 'x.xlsx', null, null, true);
        $this->post(route('employees.joined-dates.preview'), ['file' => $notTemplate])->assertSessionHas('error', fn ($m) => str_contains($m, 'not the joined date template'));

        $this->post(route('employees.joined-dates.preview'), ['file' => UploadedFile::fake()->create('joined.csv', 1)])->assertSessionHasErrors('file');
    }

    public function test_roles_without_staff_update_cannot_use_it(): void
    {
        $this->login('manager');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01');
        session()->put('joined_dates_plan', ['token' => 't', 'tenant_id' => $this->tenant->id, 'changes' => [['id' => $ali->id, 'from' => '2019-04-01', 'to' => '2018-01-01']]]);

        $this->get(route('employees.joined-dates.template'))->assertForbidden();
        $this->post(route('employees.joined-dates.preview'), ['file' => $this->upload([])])->assertForbidden();
        $this->post(route('employees.joined-dates.apply'), ['token' => 't'])->assertForbidden();

        $this->assertSame('2019-04-01', $ali->refresh()->joined_at->toDateString());
    }

    public function test_hr_sees_the_section_on_add_and_import_staff(): void
    {
        $this->login('hr');
        $this->get('/app/staff-load')->assertOk()->assertSee('Bulk update joined and confirmation dates')->assertSee(route('employees.joined-dates.template'), false);
    }

    public function test_bulk_refuses_the_same_dates_as_the_profile_edit(): void
    {
        $this->travelTo('2026-12-28');
        $this->login('hr');
        $future = $this->staff('Future Date', 'AC00002', '2022-03-14');
        $old = $this->staff('Very Old', 'AC00003', '2022-03-14');
        $born = $this->staff('Born Later', 'AC00004', '2022-03-14', ['date_of_birth' => '1995-05-05']);
        $left = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Ravi Kumar', 'staff_id' => 'AC00005', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2022-03-14', 'resigned_at' => '2026-12-01', 'last_working_day' => '2026-12-31']);

        $preview = $this->preview($this->upload([
            [(string) $future->id, 'AC00002', '', '', '29/12/2026'],
            [(string) $old->id, 'AC00003', '', '', '01/01/0001'],
            [(string) $born->id, 'AC00004', '', '', '01/01/1990'],
            [(string) $left->id, 'AC00005', '', '', '15/12/2026'],
        ]));

        $reasons = collect($preview['rows'])->pluck('reason', 'staff_id');
        $this->assertSame('Joined date cannot be in the future.', $reasons['AC00002']);
        $this->assertSame('Joined date cannot be before 01 Jan 1950.', $reasons['AC00003']);
        $this->assertStringContainsString('before the date of birth', $reasons['AC00004']);
        $this->assertStringContainsString('after the resignation date (01 Dec 2026)', $reasons['AC00005']);
        $this->assertSame([], session('joined_dates_plan')['changes']);
    }

    public function test_a_branch_scoped_user_only_sees_and_changes_their_branch(): void
    {
        $mine = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'PJ HQ']);
        $theirs = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Penang']);
        $this->login('management', 'branch', ['branch_id' => $mine->id]);
        $inBranch = $this->staff('In Branch', 'AC00002', '2019-04-01', ['branch_id' => $mine->id]);
        $outside = $this->staff('Other Branch', 'AC00003', '2019-04-01', ['branch_id' => $theirs->id]);

        $rows = array_values(Xlsx::read($this->get(route('employees.joined-dates.template'))->assertOk()->getFile()->getPathname(), 100));
        $this->assertSame(['AC00002', 'AC09999'], collect(array_filter($rows))->skip(1)->pluck(1)->sort()->values()->all());

        $preview = $this->preview($this->upload([
            [(string) $inBranch->id, 'AC00002', '', '', '01/01/2019'],
            [(string) $outside->id, 'AC00003', '', '', '01/01/2019'],
        ]));
        $this->assertSame(['change', 'error'], array_column(collect($preview['rows'])->sortBy('row')->all(), 'outcome'));

        $this->confirm($preview['token']);
        $this->assertSame('2019-01-01', $inBranch->refresh()->joined_at->toDateString());
        $this->assertSame('2019-04-01', $outside->refresh()->joined_at->toDateString());
    }

    public function test_a_date_typed_into_the_downloaded_template_round_trips_day_first(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01');
        $template = $this->get(route('employees.joined-dates.template'))->assertOk()->getFile()->getPathname();
        $path = (string) tempnam(sys_get_temp_dir(), 'jd');
        copy($template, $path);

        // Excel keeps what is typed into a Text cell as text: 05/11/2018 stays "05/11/2018".
        $zip = new \ZipArchive;
        $zip->open($path);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<col min="5" max="5" width="', $sheet);
        $this->assertMatchesRegularExpression('/<col min="5" max="5"[^>]* style="4"/', $sheet);
        $this->assertStringContainsString('numFmtId="49"', (string) $zip->getFromName('xl/styles.xml'));
        $aliRow = array_search((float) $ali->id, array_column(array_values(Xlsx::read($path, 2000)), 0), true) + 1;
        $this->assertStringContainsString('<c r="E'.$aliRow.'" s="4"/>', $sheet);
        $this->assertStringContainsString('<c r="E'.($aliRow + 20).'" s="4"/>', $sheet); // empty rows below are text too
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<c r="E'.$aliRow.'" s="4"/>', '<c r="E'.$aliRow.'" s="4" t="inlineStr"><is><t>05/11/2018</t></is></c>', $sheet));
        $zip->close();

        $preview = $this->preview(new UploadedFile($path, 'joined.xlsx', null, null, true));

        $this->assertSame([['change', '2018-11-05']], collect($preview['rows'])->map(fn ($r) => [$r['outcome'], $r['new']])->filter(fn ($r) => $r[0] === 'change')->values()->all());
        // The preview spells the month out, in both languages, so a swap shows before confirming.
        $this->get('/app/staff-load')->assertSee('5 Nov 2018')->assertSee('1 Apr 2019')->assertSee('Day first: 05/11/2018 is 5 November 2018.');

        $this->confirm($preview['token']);
        $this->assertSame('2018-11-05', $ali->refresh()->joined_at->toDateString());
    }

    public function test_preview_months_are_in_words_in_malay_too(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-08-01');
        $this->preview($this->upload([[(string) $ali->id, 'AC00002', '', '', '05/08/2018']]));

        $this->get('/app/staff-load')->assertSee('5 Ogs 2018')->assertSee('1 Ogs 2019')->assertSee('5 Aug 2018');
    }

    /** @param  array<int, list<mixed>>  $rows  rows of the current template, with the confirmation columns */
    private function uploadWithConfirmation(array $rows): UploadedFile
    {
        return new UploadedFile(XlsxReadTest::build([JoinedDateBulkUpdate::HEADER, ...$rows]), 'joined.xlsx', null, null, true);
    }

    public function test_template_carries_the_confirmation_columns(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01', ['confirmed_at' => '2019-07-01']);

        $rows = array_values(Xlsx::read($this->get(route('employees.joined-dates.template'))->getFile()->getPathname(), 100));

        $this->assertSame(['Current confirmation date', 'New confirmation date (day first, optional)'], array_slice($rows[0], 5));
        $this->assertSame([(float) $ali->id, 'AC00002', 'Ali Ahmad', '01/04/2019', 5 => '01/07/2019'], $rows[1]);
    }

    public function test_confirmation_dates_round_trip_without_touching_status_or_salary(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01', ['salary' => 3000]);
        $siti = $this->staff('Siti Noor', 'AC00003', '2020-06-15', ['confirmed_at' => '2020-09-15', 'status' => 'on_leave']);
        $both = $this->staff('Both Dates', 'AC00004', '2021-02-01');
        $kept = $this->staff('Kept Same', 'AC00005', '2022-03-01', ['confirmed_at' => '2022-06-01']);
        $notices = PayrollNotice::count();

        $preview = $this->preview($this->uploadWithConfirmation([
            [(string) $ali->id, 'AC00002', 'Ali Ahmad', '01/04/2019', null, '', '01/07/2019'],
            [(string) $siti->id, 'AC00003', 'Siti Noor', '15/06/2020', null, '15/09/2020', ['date' => 44105]], // 01/10/2020
            [(string) $both->id, 'AC00004', 'Both Dates', '01/02/2021', '01/01/2021', '', '15/01/2021'],      // valid only with the new joined date
            [(string) $kept->id, 'AC00005', 'Kept Same', '01/03/2022', null, '01/06/2022', null],
        ]));

        $byStaff = collect($preview['rows'])->keyBy('staff_id');
        $this->assertSame(['change', '2019-07-01'], [$byStaff['AC00002']['outcome'], $byStaff['AC00002']['new_confirmed']]);
        $this->assertSame(['change', '2020-10-01'], [$byStaff['AC00003']['outcome'], $byStaff['AC00003']['new_confirmed']]);
        $this->assertSame('change', $byStaff['AC00004']['outcome'], (string) $byStaff['AC00004']['reason']);
        $this->assertSame('unchanged', $byStaff['AC00005']['outcome']);
        $this->assertNull($ali->refresh()->confirmed_at);

        $this->get('/app/staff-load')->assertSee('Confirmed: new')->assertSee('Confirm and update 3 staff');
        $this->confirm($preview['token']);

        $ali->refresh();
        $this->assertSame(['2019-07-01', 'active', 3000.0], [$ali->confirmed_at->toDateString(), $ali->status, (float) $ali->salary]);
        $this->assertSame(['2020-10-01', 'on_leave'], [$siti->refresh()->confirmed_at->toDateString(), $siti->status]);
        $this->assertSame(['2021-01-01', '2021-01-15'], [$both->refresh()->joined_at->toDateString(), $both->confirmed_at->toDateString()]);
        $this->assertSame('2022-06-01', $kept->refresh()->confirmed_at->toDateString());
        $this->assertSame(['2019-07-01'], EmployeeProgression::where('employee_id', $ali->id)->where('type', 'confirmed')->get()->map(fn ($r) => $r->effective_on->toDateString())->all());
        $this->assertSame(3, AuditLog::where('field', 'confirmed_at')->count());
        $this->assertSame($notices, PayrollNotice::count());
    }

    public function test_bad_confirmation_rows_are_refused_and_never_applied(): void
    {
        $this->login('hr');
        $probation = $this->staff('On Probation', 'AC00002', '2019-04-01', ['status' => 'probation']);
        $early = $this->staff('Too Early', 'AC00003', '2020-06-15');
        $unclear = $this->staff('Unclear', 'AC00004', '2021-02-01');
        $mixed = $this->staff('Good Joined Bad Confirmed', 'AC00005', '2022-03-01');

        $preview = $this->preview($this->uploadWithConfirmation([
            [(string) $probation->id, 'AC00002', '', '', null, '', '01/07/2019'],
            [(string) $early->id, 'AC00003', '', '', null, '', '01/06/2020'],
            [(string) $unclear->id, 'AC00004', '', '', null, '', '7/1/21'],
            [(string) $mixed->id, 'AC00005', '', '', '01/02/2022', '', '01/01/2022'],
        ]));

        $byStaff = collect($preview['rows'])->keyBy('staff_id');
        $this->assertSame(['error'], $byStaff->pluck('outcome')->unique()->values()->all());
        $this->assertStringContainsString('Progression > Confirmation', $byStaff['AC00002']['reason']);
        $this->assertStringContainsString('before the joined date', $byStaff['AC00003']['reason']);
        $this->assertStringContainsString('Unclear date', $byStaff['AC00004']['reason']);
        $this->assertStringContainsString('before the joined date (01 Feb 2022)', $byStaff['AC00005']['reason']);
        $this->assertSame([], session('joined_dates_plan')['changes']);
        $this->assertSame('2022-03-01', $mixed->refresh()->joined_at->toDateString()); // the row's good half is not applied either
    }

    public function test_a_confirmation_date_changed_after_the_preview_is_not_overwritten(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01');
        $preview = $this->preview($this->uploadWithConfirmation([[(string) $ali->id, 'AC00002', '', '', null, '', '01/07/2019']]));

        $ali->forceFill(['confirmed_at' => '2019-08-01'])->save();
        $this->confirm($preview['token']);

        $this->assertSame('2019-08-01', $ali->refresh()->confirmed_at->toDateString());
    }

    public function test_a_joined_date_after_the_confirmation_date_is_refused_in_both_templates(): void
    {
        $this->login('hr');
        $ali = $this->staff('Ali Ahmad', 'AC00002', '2019-04-01', ['confirmed_at' => '2019-07-01']);
        $both = $this->staff('Both Later', 'AC00003', '2019-04-01', ['confirmed_at' => '2019-07-01']);

        $old = collect($this->preview($this->upload([[(string) $ali->id, 'AC00002', 'Ali Ahmad', '01/04/2019', '01/09/2019']]))['rows'])->keyBy('staff_id');
        $this->assertSame(['error', 'Joined date cannot be after the confirmation date (01 Jul 2019).'], [$old['AC00002']['outcome'], $old['AC00002']['reason']]);

        $preview = $this->preview($this->uploadWithConfirmation([
            [(string) $ali->id, 'AC00002', 'Ali Ahmad', '01/04/2019', '01/09/2019', '01/07/2019', null],
            [(string) $both->id, 'AC00003', 'Both Later', '01/04/2019', '01/09/2019', '01/07/2019', '01/12/2019'],
        ]));
        $byStaff = collect($preview['rows'])->keyBy('staff_id');
        $this->assertSame('error', $byStaff['AC00002']['outcome']);
        $this->assertSame('change', $byStaff['AC00003']['outcome'], (string) $byStaff['AC00003']['reason']);

        $this->confirm($preview['token']);
        $this->assertSame('2019-04-01', $ali->refresh()->joined_at->toDateString());
        $this->assertSame(['2019-09-01', '2019-12-01'], [$both->refresh()->joined_at->toDateString(), $both->confirmed_at->toDateString()]);
    }
}
