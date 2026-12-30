<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeProgression;
use App\Models\IndividualTransaction;
use App\Models\ProbationReview;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmploymentRecordService;
use App\Services\JoinedDateBulkUpdate;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Unit\XlsxReadTest;

/** Progression > Confirmation > Undo confirmation, and every reader of the Confirmed row after it. */
class UndoConfirmationTest extends TestCase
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
        $me = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => 'Me '.$role, 'status' => 'active', 'workload' => 'green', 'joined_at' => '2015-01-05']);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $me;
    }

    /** On probation, hired, then confirmed through the service (optionally with a pay change). */
    private function confirmed(array $fields = [], array $attrs = []): Employee
    {
        $e = Employee::create(array_merge(['tenant_id' => $this->tenant->id, 'name' => 'Adibah Zain', 'staff_id' => 'AC00002', 'status' => 'probation', 'workload' => 'green', 'joined_at' => '2026-01-05', 'salary' => 3000], $attrs));
        $records = app(EmploymentRecordService::class);
        $records->hire($e);
        $records->confirm($e, '2026-07-05', $fields, null, null);

        return $e->refresh();
    }

    private function undo(Employee $e, array $data = []): TestResponse
    {
        return $this->post(route('progression.undo-confirmation', $e), $data);
    }

    public function test_hr_undoes_a_confirmation_back_to_probation_with_history_and_audit(): void
    {
        $me = $this->login('hr');
        $e = $this->confirmed();
        $confirmedRow = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->sole();

        $this->undo($e, ['remark' => 'Entered by mistake'])->assertSessionHasNoErrors()->assertRedirect("/app/progression?emp={$e->id}&action=confirmation")
            ->assertSessionHas('ok', 'Adibah Zain · Confirmation undone.');

        $e->refresh();
        $this->assertSame(['probation', null], [$e->status, $e->confirmed_at]);
        $row = EmployeeProgression::where('employee_id', $e->id)->where('type', 'unconfirmed')->sole();
        $this->assertSame([$me->id, 'Entered by mistake', now()->toDateString(), '2026-07-05', ['status']], [$row->recorded_by_employee_id, $row->remark, $row->effective_on->toDateString(), $row->snapshot['confirmed_on'], $row->changed_fields]);
        $this->assertNotNull($confirmedRow->fresh(), 'the Confirmed row stays');
        $this->assertSame([$confirmedRow->id], EmployeeProgression::takenBackIds($e->id));
        $audit = AuditLog::where('field', 'confirmed_at')->sole();
        $this->assertSame(['2026-07-05', null, 'Entered by mistake'], [json_decode($audit->old_value), json_decode($audit->new_value), $audit->reason]);
        $this->assertTrue(AuditLog::where('action', 'Undid confirmation')->where('target', 'Adibah Zain · 2026-07-05')->exists());

        // History on the Confirmation tab and the profile Timeline show both rows, the old one taken back.
        $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()
            ->assertSee('Confirmation Undone')->assertSee('Taken back')->assertSee('Entered by mistake')
            ->assertSee(route('progression.confirm', $e), false)->assertDontSee(route('progression.undo-confirmation', $e), false);
        $this->get("/app/profile?emp={$e->id}")->assertOk()->assertSee('Confirmation Undone')->assertSee('Taken back');
    }

    public function test_button_and_confirm_step_say_what_happens(): void
    {
        $this->login('hr');
        $e = $this->confirmed();

        $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()
            ->assertSee(route('progression.undo-confirmation', $e), false)
            ->assertSee('data-undo-card', false)->assertSee('Confirmation date on record')->assertSee('05/07/2026', false)
            ->assertSee('Confirmed by mistake? You can undo it.')->assertSee('Undo confirmation')->assertSee('Batalkan pengesahan')
            // The dialog: rows, one history line, the reason, and Go back / Kembali as the way out.
            ->assertSee('data-undo-dialog', false)->assertSee('data-undo-status', false)->assertSee('Removed')->assertSee('History is kept.')
            ->assertSee('Reason (optional)')->assertSee('name="remark"', false)->assertSee('Go back')->assertDontSee('data-undo-pay', false)
            // The lone grey line repeating the date is gone while the card shows.
            ->assertDontSee('Only staff on probation can be confirmed.');
    }

    public function test_on_leave_stays_on_leave_and_imported_staff_without_a_confirmed_row_can_be_undone(): void
    {
        $this->login('hr');
        $imported = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Imported', 'status' => 'on_leave', 'workload' => 'green', 'joined_at' => '2019-04-01', 'confirmed_at' => '2019-07-01']);
        app(EmploymentRecordService::class)->hire($imported);

        $this->get("/app/progression?emp={$imported->id}&action=confirmation")->assertOk()->assertSee(route('progression.undo-confirmation', $imported), false)
            ->assertDontSee('data-undo-status', false);
        $this->undo($imported)->assertSessionHasNoErrors();

        $imported->refresh();
        $this->assertSame(['on_leave', null], [$imported->status, $imported->confirmed_at]);
        $this->assertSame('2019-07-01', EmployeeProgression::where('employee_id', $imported->id)->where('type', 'unconfirmed')->sole()->snapshot['confirmed_on']);
        $this->assertSame([], EmployeeProgression::takenBackIds($imported->id));
    }

    public function test_refused_for_leavers_the_never_confirmed_other_companies_and_roles_that_cannot_confirm(): void
    {
        $this->login('hr');
        $leaving = $this->confirmed([], ['name' => 'Leaving', 'staff_id' => 'AC00003']);
        $leaving->forceFill(['resigned_at' => '2026-12-01', 'last_working_day' => '2027-01-31'])->save();
        $left = $this->confirmed([], ['name' => 'Left', 'staff_id' => 'AC00004']);
        $left->forceFill(['status' => 'resigned', 'resigned_at' => '2026-10-01', 'last_working_day' => '2026-10-31'])->save();
        $never = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Never', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2020-01-01']);
        $probation = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Probation', 'status' => 'probation', 'workload' => 'green', 'joined_at' => '2026-10-01']);

        foreach ([$leaving, $left, $never, $probation] as $e) {
            $this->undo($e)->assertSessionHasErrors('undo');
            $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()->assertDontSee(route('progression.undo-confirmation', $e), false);
        }
        $this->assertSame('2026-07-05', $leaving->refresh()->confirmed_at->toDateString());
        $this->assertSame(0, EmployeeProgression::where('type', 'unconfirmed')->count());

        $other = Tenant::create(['slug' => 'zed', 'name' => 'Zed', 'initials' => 'ZD']);
        $stranger = Employee::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'name' => 'S', 'status' => 'active', 'workload' => 'green', 'confirmed_at' => '2025-01-01']);
        $this->undo($stranger)->assertNotFound();
        $this->assertNotNull(Employee::withoutGlobalScopes()->find($stranger->id)->confirmed_at);

        foreach (['manager', 'employee'] as $role) {
            $this->login($role);
            $e = $this->confirmed([], ['name' => 'Staff '.$role, 'staff_id' => 'AC1'.$role]);
            $this->undo($e)->assertForbidden();
            $this->assertNotNull($e->refresh()->confirmed_at);
        }

        $this->login('director');
        $e = $this->confirmed([], ['name' => 'By director', 'staff_id' => 'AC00009']);
        $this->undo($e)->assertSessionHasNoErrors();
        $this->assertNull($e->refresh()->confirmed_at);
    }

    public function test_pay_and_other_fields_are_never_touched_and_one_line_says_so(): void
    {
        $this->login('hr');
        $e = $this->confirmed(['salary' => 3600, 'division' => 'Senior']);
        $backPay = IndividualTransaction::count();

        $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()
            ->assertSee('data-undo-pay', false)->assertSee('Not changed')->assertSee('Tidak diubah', false);
        $this->login('management'); // can confirm, may not see pay: no amount
        $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()->assertSee('data-undo-pay', false)->assertDontSee('3,600.00');

        $this->undo($e)->assertSessionHasNoErrors();
        $this->assertSame(['probation', 3600.0, 'Senior'], [$e->refresh()->status, (float) $e->salary, $e->division]);
        $this->assertSame($backPay, IndividualTransaction::count());
    }

    public function test_main_case_already_on_probation_with_a_date_left_behind(): void
    {
        $this->login('hr');
        // With a Confirmed row: confirmed, then switched back to Probation by hand (before this change).
        $e = $this->confirmed();
        $e->forceFill(['status' => 'probation'])->save();
        // Without one: imported with a date, then put on probation.
        $imported = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Imported', 'status' => 'probation', 'workload' => 'green', 'joined_at' => '2026-03-01', 'confirmed_at' => '2026-06-01']);

        foreach ([$e, $imported] as $person) {
            $this->get("/app/progression?emp={$person->id}&action=confirmation")->assertOk()
                ->assertSee(route('progression.undo-confirmation', $person), false)->assertSee('Still on probation. Remove this date if it was a mistake.')
                ->assertSee('var(--amber-tint)', false)->assertSee('Confirm this person')
                ->assertSee(route('progression.confirm', $person), false)->assertDontSee('data-undo-status', false);
            $this->undo($person)->assertSessionHasNoErrors();
            $person->refresh();
            $this->assertSame(['probation', null], [$person->status, $person->confirmed_at]);
            $this->get("/app/progression?emp={$person->id}&action=confirmation")->assertOk()->assertDontSee(route('progression.undo-confirmation', $person), false);
        }
        $this->assertSame(2, EmployeeProgression::where('type', 'unconfirmed')->count());
    }

    public function test_profile_status_active_to_probation_clears_the_date_through_undo(): void
    {
        $this->login('hr');
        $e = $this->confirmed();
        $old = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->sole();

        $this->get("/app/profile?emp={$e->id}")->assertOk()->assertSee('data-undo-note', false)->assertSee('Saving as Probation removes the confirmation date 05/07/2026', false);
        $this->post(route('employees.update', $e), ['name' => $e->name, 'status' => 'probation', 'joined_at' => '2026-01-05', 'confirmed_at' => '2026-07-05'])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame(['probation', null], [$e->status, $e->confirmed_at]);
        $this->assertSame('Status changed to Probation on the profile.', EmployeeProgression::where('employee_id', $e->id)->where('type', 'unconfirmed')->sole()->remark);
        $this->assertSame([$old->id], EmployeeProgression::takenBackIds($e->id));
        $this->assertSame(1, AuditLog::where('field', 'confirmed_at')->count());

        // Other saves leave the date alone: active stays active, no note for someone without a date.
        $kept = $this->confirmed([], ['name' => 'Kept', 'staff_id' => 'AC00005']);
        $this->post(route('employees.update', $kept), ['name' => 'Kept', 'status' => 'active', 'joined_at' => '2026-01-05', 'confirmed_at' => '2026-07-05'])->assertSessionHasNoErrors();
        $this->assertSame('2026-07-05', $kept->refresh()->confirmed_at->toDateString());
        $this->get("/app/profile?emp={$e->id}")->assertOk()->assertDontSee('data-undo-note', false);

        // A leaving person cannot be put back on probation with the date dropped.
        $leaving = $this->confirmed([], ['name' => 'Leaving', 'staff_id' => 'AC00006']);
        $leaving->forceFill(['resigned_at' => '2026-12-01', 'last_working_day' => '2027-01-31'])->save();
        $this->post(route('employees.update', $leaving), ['name' => 'Leaving', 'status' => 'probation', 'joined_at' => '2026-01-05'])->assertSessionHasErrors('status');
        $this->assertSame(['active', '2026-07-05'], [$leaving->refresh()->status, $leaving->confirmed_at->toDateString()]);

        // A refused joined date in the same save writes nothing: no undo half-done.
        $both = $this->confirmed([], ['name' => 'Both', 'staff_id' => 'AC00007']);
        $this->post(route('employees.update', $both), ['name' => 'Both', 'status' => 'probation', 'joined_at' => '2030-01-01'])->assertSessionHasErrors('joined_at');
        $this->assertSame(['active', '2026-07-05'], [$both->refresh()->status, $both->confirmed_at->toDateString()]);
        $this->assertSame(0, EmployeeProgression::where('employee_id', $both->id)->where('type', 'unconfirmed')->count());

        // A role that cannot undo a confirmation on Progression cannot do it from the profile either.
        $this->login('manager');
        $managed = $this->confirmed([], ['name' => 'Managed', 'staff_id' => 'AC00008']);
        $this->post(route('employees.update', $managed), ['name' => 'Managed', 'status' => 'probation', 'joined_at' => '2026-01-05']);
        $this->assertSame(['active', '2026-07-05'], [$managed->refresh()->status, $managed->confirmed_at->toDateString()]);
    }

    public function test_probation_screen_lets_hr_review_and_confirm_again(): void
    {
        $this->login('hr');
        $e = $this->confirmed();
        $decided = ProbationReview::create(['employee_id' => $e->id, 'start_date' => '2026-01-05', 'end_date' => '2026-04-05', 'length_days' => 90, 'status' => 'confirmed', 'decided_at' => now()]);
        $this->undo($e)->assertSessionHasNoErrors();

        // The decided review stays closed; the person is back in the list to start a new review.
        $this->get('/app/probation')->assertOk()->assertSee('Adibah Zain');
        $this->post(route('probation.store'), ['employee_id' => $e->id, 'start_date' => '2026-12-30', 'length_days' => 30])->assertSessionHasNoErrors();
        $review = ProbationReview::where('employee_id', $e->id)->where('status', 'active')->sole();
        $this->post(route('probation.decide', $review), ['decision' => 'confirm'])->assertSessionHasNoErrors();
        $this->assertSame(['active', 'confirmed'], [$e->refresh()->status, $decided->fresh()->status]);
    }

    public function test_confirming_again_shows_the_new_date_and_old_rows_never_write_back(): void
    {
        $this->login('hr');
        $e = $this->confirmed();
        $old = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->sole();
        $this->undo($e)->assertSessionHasNoErrors();

        // Editing the taken-back row before a new confirmation must not bring the date back.
        $this->post(route('progression.record.update', $old), ['effective_on' => '2026-07-10'])->assertSessionHasNoErrors();
        $this->assertSame(['probation', null], [$e->refresh()->status, $e->confirmed_at]);

        $this->post(route('progression.confirm', $e), ['confirmed_on' => '2026-12-01'])->assertSessionHasNoErrors();
        $this->assertSame(['active', '2026-12-01'], [$e->refresh()->status, $e->confirmed_at->toDateString()]);
        $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()->assertSee('01/12/2026');

        // Editing the old row after the new confirmation leaves the new date alone.
        $this->post(route('progression.record.update', $old), ['effective_on' => '2026-07-12'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-01', $e->refresh()->confirmed_at->toDateString());

        // Correcting the date on the profile moves the new row, never the taken-back one.
        $new = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->orderByDesc('id')->first();
        app(EmploymentRecordService::class)->correctConfirmationDate($e, '2026-12-02');
        $this->assertSame(['2026-07-12', '2026-12-02'], [$old->fresh()->effective_on->toDateString(), $new->fresh()->effective_on->toDateString()]);
        $this->assertSame([$old->id], EmployeeProgression::takenBackIds($e->id));

        // And it can be undone a second time.
        $this->undo($e)->assertSessionHasNoErrors();
        $this->assertSame([$old->id, $new->id], EmployeeProgression::takenBackIds($e->id));
    }

    public function test_profile_date_on_an_on_leave_person_after_undo_adds_a_row_instead_of_moving_the_old_one(): void
    {
        $this->login('hr');
        $e = $this->confirmed();
        $e->forceFill(['status' => 'on_leave'])->save();
        $old = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->sole();
        $this->undo($e)->assertSessionHasNoErrors();

        app(EmploymentRecordService::class)->correctConfirmationDate($e->refresh(), '2026-11-01');

        $this->assertSame('2026-07-05', $old->fresh()->effective_on->toDateString());
        $this->assertSame(2, EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->count());
        $this->assertSame('2026-11-01', $e->refresh()->confirmed_at->toDateString());
    }

    public function test_joined_date_is_not_held_back_by_the_taken_back_row(): void
    {
        $this->login('hr');
        $e = $this->confirmed();
        $records = app(EmploymentRecordService::class);
        $this->assertNotNull($records->joinedDateProblem($e, '2026-08-01'));

        $this->undo($e)->assertSessionHasNoErrors();

        $this->assertNull($records->joinedDateProblem($e->refresh(), '2026-08-01'));
        $records->correctJoinedDate($e, '2026-08-01');
        $this->assertSame('2026-08-01', $e->refresh()->joined_at->toDateString());
    }

    public function test_bulk_sheet_shows_no_confirmation_and_refuses_one_while_on_probation(): void
    {
        $this->login('hr');
        $e = $this->confirmed();
        $this->undo($e)->assertSessionHasNoErrors();

        $file = new UploadedFile(XlsxReadTest::build([JoinedDateBulkUpdate::HEADER, [(string) $e->id, 'AC00002', 'Adibah Zain', '05/01/2026', '01/08/2026', '', '05/07/2026']]), 'joined.xlsx', null, null, true);
        $preview = $this->post(route('employees.joined-dates.preview'), ['file' => $file])->getSession()->get('joined_dates_preview');
        $row = collect($preview['rows'])->firstWhere('staff_id', 'AC00002');
        $this->assertNull($row['current_confirmed']);
        $this->assertStringContainsString('still on probation', $row['reason']);

        // Joined date alone is accepted: the taken-back row does not block it.
        $file = new UploadedFile(XlsxReadTest::build([JoinedDateBulkUpdate::HEADER, [(string) $e->id, 'AC00002', 'Adibah Zain', '05/01/2026', '01/08/2026', '', '']]), 'joined.xlsx', null, null, true);
        $preview = $this->post(route('employees.joined-dates.preview'), ['file' => $file])->getSession()->get('joined_dates_preview');
        $this->assertSame('change', collect($preview['rows'])->firstWhere('staff_id', 'AC00002')['outcome']);
    }

    public function test_clearing_the_date_on_the_profile_points_to_undo_confirmation(): void
    {
        $this->login('hr');
        $e = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Adibah', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2019-04-01', 'confirmed_at' => '2019-07-01']);

        $this->post(route('employees.update', $e), ['name' => $e->name, 'status' => 'active', 'joined_at' => '2019-04-01', 'confirmed_at' => null])
            ->assertSessionHasErrors(['confirmed_at' => 'The confirmation date cannot be cleared here. If this person is not confirmed yet, use Undo confirmation under Progression > Confirmation.']);
        $this->assertSame('2019-07-01', $e->refresh()->confirmed_at->toDateString());
    }

    /** The date was cleared outside the app: probation, no confirmed_at, a Confirmed row still standing. */
    private function oldRecordOnly(): Employee
    {
        $e = $this->confirmed();
        $e->forceFill(['confirmed_at' => null, 'status' => 'probation'])->saveQuietly();

        return $e->refresh();
    }

    public function test_old_confirmation_record_without_a_date_shows_the_card_and_is_taken_back(): void
    {
        $this->login('hr');
        $e = $this->oldRecordOnly();
        $old = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->sole();

        $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()
            ->assertSee('data-undo-card', false)->assertSee('Old confirmation record')->assertSee('Rekod pengesahan lama')
            ->assertSee('05/07/2026', false)->assertSee('Taken back')->assertDontSee('data-undo-status', false)
            ->assertSee(route('progression.undo-confirmation', $e), false)->assertSee('data-undo-submit', false);

        $this->undo($e, ['remark' => 'Script cleared the date'])->assertSessionHasNoErrors()->assertSessionHas('ok', 'Adibah Zain · Confirmation undone.');
        $e->refresh();
        $this->assertSame(['probation', null, 3000.0], [$e->status, $e->confirmed_at, (float) $e->salary]);
        $row = EmployeeProgression::where('employee_id', $e->id)->where('type', 'unconfirmed')->sole();
        $this->assertSame(['2026-07-05', []], [$row->snapshot['confirmed_on'], $row->changed_fields]);
        $this->assertSame([$old->id], EmployeeProgression::takenBackIds($e->id));
        $this->assertSame(0, AuditLog::where('field', 'confirmed_at')->count(), 'no date to clear');
        $this->assertSame(1, AuditLog::where('action', 'Undid confirmation')->count());

        // Card gone, the Confirm form stays; a second undo is refused.
        $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()->assertDontSee('data-undo-card', false)->assertSee(route('progression.confirm', $e), false);
        $this->undo($e)->assertSessionHasErrors('undo');
    }

    public function test_editing_a_confirmed_record_date_never_gives_a_person_on_probation_a_date(): void
    {
        $this->login('hr');
        $e = $this->oldRecordOnly();
        $old = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->sole();

        // Not taken back yet.
        $this->post(route('progression.record.update', $old), ['effective_on' => '2026-07-08'])->assertSessionHasNoErrors();
        $this->assertSame(['probation', null, '2026-07-08'], [$e->refresh()->status, $e->confirmed_at, $old->fresh()->effective_on->toDateString()]);

        // Taken back.
        $this->undo($e)->assertSessionHasNoErrors();
        $this->post(route('progression.record.update', $old), ['effective_on' => '2026-07-09'])->assertSessionHasNoErrors();
        $this->assertSame(['probation', null], [$e->refresh()->status, $e->confirmed_at]);
    }

    public function test_a_new_real_confirmation_after_an_old_record_was_taken_back(): void
    {
        $this->login('hr');
        $e = $this->oldRecordOnly();
        $old = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->sole();
        $this->undo($e)->assertSessionHasNoErrors();

        $this->post(route('progression.confirm', $e), ['confirmed_on' => '2026-12-01'])->assertSessionHasNoErrors();
        $this->assertSame(['active', '2026-12-01'], [$e->refresh()->status, $e->confirmed_at->toDateString()]);
        $new = EmployeeProgression::where('employee_id', $e->id)->where('type', 'confirmed')->orderByDesc('id')->first();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame([$old->id], EmployeeProgression::takenBackIds($e->id));
        $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()->assertSee('Confirmation date on record')->assertSee('01/12/2026')->assertDontSee('Old confirmation record');
    }

    public function test_undo_dialog_locks_against_double_submit_and_returns_focus(): void
    {
        $this->login('hr');
        $e = $this->confirmed();

        $this->get("/app/progression?emp={$e->id}&action=confirmation")->assertOk()
            ->assertSee('sending ? $event.preventDefault() : (sending = true)', false)->assertSee(':disabled="sending"', false)
            ->assertSee('x-ref="opener"', false)->assertSee('$refs.opener.focus()', false);
    }
}
