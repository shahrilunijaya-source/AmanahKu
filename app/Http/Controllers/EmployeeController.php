<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksReportingCycles;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmploymentType;
use App\Models\Position;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\DataScope;
use App\Services\EmploymentRecordService;
use App\Services\EmploymentTransitionException;
use App\Services\JoinedDateBulkUpdate;
use App\Services\Payroll\BackPay;
use App\Services\StaffArchiver;
use App\Support\CsvImport;
use App\Support\Permissions;
use App\Support\StaffImportText;
use App\Support\StatutoryOptions;
use App\Support\Xlsx;
use App\Tenancy\CurrentTenant;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use UnexpectedValueException;

class EmployeeController extends Controller
{
    use ChecksReportingCycles;

    public function store(Request $request): RedirectResponse
    {
        $this->authorizePermission('staff.create');
        $tenantId = app(CurrentTenant::class)->id();
        $this->nullifyEmptyFks($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'nickname' => ['nullable', 'string', 'max:60'],
            // Active-only, tenant-scoped uniqueness (AK-DB-03): two live employees must not
            // share an email/staff id, or login provisioning later marks one email_taken and
            // strands a directory record. Archived rows are excluded so an email frees up on
            // archive. MySQL has no partial unique index, so this is enforced in the app layer.
            'email' => ['nullable', 'email', 'max:160', $this->activeUnique('email', $tenantId)],
            'staff_id' => ['nullable', 'string', 'max:50', $this->activeUnique('staff_id', $tenantId)],
            'joined_at' => ['nullable', 'date', 'before_or_equal:today'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'position_id' => ['nullable', 'integer', $this->inTenant('positions', $tenantId)],
            'salary' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'branch_id' => ['nullable', 'integer', $this->inTenant('branches', $tenantId)],
            'employment_type_id' => ['nullable', 'integer', $this->inTenant('employment_types', $tenantId)],
            'status' => ['required', 'in:active,probation,on_leave,resigned'],
        ]);

        // Salary is for the pay roles only (Permissions::PAY_ROLES). Anyone else sees no salary
        // field and cannot set one via a forged POST — the person starts with no salary and
        // HR fills it in later. Mirrors the read gate in BuildsPeopleData::peopleData().
        $canSetSalary = $this->canSeePay($request);

        $employee = Employee::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'nickname' => $data['nickname'] ?? null,
            'email' => $data['email'] ?? null,
            'staff_id' => $data['staff_id'] ?? null,
            'joined_at' => $data['joined_at'] ?? now()->toDateString(),
            'date_of_birth' => $data['date_of_birth'] ?? null,
            'salary' => $canSetSalary ? ($data['salary'] ?? null) : null,
            'branch_id' => $data['branch_id'] ?? null,
            'employment_type_id' => $data['employment_type_id'] ?? null,
            'status' => $data['status'],
            'workload' => 'green',
            'workload_label' => 'Healthy',
            'initials' => $this->initials($data['name']),
            'avatar_color' => config('amanahku.avatar_color'),
        ] + $this->bandFields(isset($data['position_id']) ? (int) $data['position_id'] : null));

        // First timeline row: the Timeline tab starts at "Hired" for everyone.
        app(EmploymentRecordService::class)->hire($employee, $request->attributes->get('employee'));

        AuditLog::record('Added employee', $data['name']);

        return back()->with('ok', $data['name'].' added to the directory.');
    }

    public function update(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizePermission('staff.update');
        $tenantId = app(CurrentTenant::class)->id();
        abort_unless($employee->tenant_id === $tenantId, 403);
        $this->nullifyEmptyFks($request);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'nickname' => ['nullable', 'string', 'max:60'],
            // Active-only, tenant-scoped uniqueness (AK-DB-03), ignoring this row itself.
            // Once the row has a login the address is also the username, so it must clear
            // the GLOBAL users.email unique index too — tenant-scoped uniqueness alone
            // would let a legal edit here collide with a login in another company and
            // surface as a raw constraint error mid-save.
            'email' => ['nullable', 'email', 'max:160', $this->activeUnique('email', $tenantId, $employee->id),
                ...($employee->user_id ? [Rule::unique('users', 'email')->ignore($employee->user_id)] : [])],
            'staff_id' => ['nullable', 'string', 'max:50', $this->activeUnique('staff_id', $tenantId, $employee->id)],
            'joined_at' => ['nullable', 'date', 'before_or_equal:today'],
            'confirmed_at' => ['nullable', 'date'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'position_id' => ['nullable', 'integer', $this->inTenant('positions', $tenantId)],
            'salary' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'branch_id' => ['nullable', 'integer', $this->inTenant('branches', $tenantId)],
            'employment_type_id' => ['nullable', 'integer', $this->inTenant('employment_types', $tenantId)],
            'work_arrangement' => ['nullable', 'in:office,client,wfh,hybrid'],
            // Reporting line that builds the org chart. Must be another current staff
            // member in this tenant — never the person themselves, and never a manager
            // whose own chain leads back here (that would loop the tree builder).
            'reports_to_id' => [
                'nullable', 'integer',
                Rule::notIn([$employee->id]),
                // Must be an ACTIVE manager — never an archived one. Upholds the invariant
                // "no active employee reports to an archived person" even against a crafted
                // POST (the UI picker is already active-only). whereNull('archived_at') so
                // this stays a plain exists rule, not the generic tenant-only inTenant().
                Rule::exists('employees', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)->whereNull('archived_at')),
                function (string $attr, mixed $value, \Closure $fail) use ($employee): void {
                    if ($value && $this->wouldCycle($employee->id, (int) $value)) {
                        $fail('That reporting line creates a loop — pick a different manager.');
                    }
                },
            ],
            'status' => ['sometimes', 'required', 'in:active,probation,on_leave,resigned'],
        ]);
        // A form that edits something else (the login e-mail, the status dialog) does not carry name or status: what is stored stays.
        $data['name'] ??= $employee->name;
        $data['status'] ??= $employee->status;

        // The login email is the username and where resets go: moving it is taking over the
        // account. Compared with the LOGIN's address, the one syncLoginEmail would overwrite,
        // so a staff email that drifted (import) cannot slip a change through.
        if ($employee->user_id && ! empty($data['email'])) {
            $login = User::find($employee->user_id);
            if ($login && $login->email !== $data['email'] && ! $this->mayAdministerLogin($request, $login)) {
                return back()->withInput()->withErrors(['email' => Permissions::PAY_ROLE_REFUSED]);
            }
        }

        // Salary is for the pay roles only (Permissions::PAY_ROLES). Anyone else editing this
        // person (e.g. a manager, who never sees the field) keeps the existing salary untouched
        // — the absent field must NOT be read as "clear it", and a forged POST is ignored.
        $canSetSalary = $this->canSeePay($request);

        // A field missing from the request keeps its stored value; one sent empty clears it
        // where it is clearable. The profile modal sends no employment fields (they moved to
        // the Employment tab), and reading their absence as "clear it" wiped the department,
        // branch, band, type, manager and salary on every save.
        $sent = fn (array $values): array => array_filter($values, fn (string $key) => $request->has($key), ARRAY_FILTER_USE_KEY);

        $error = DB::transaction(function () use ($request, $employee, $data, $canSetSalary, $sent) {
            // Hire date never silently clears: blank keeps the existing value, falling back to
            // today, matching store() / import(). A changed date also moves the Hired timeline
            // row; it runs first because it can refuse the date before anything is written.
            $joinedOn = $data['joined_at'] ?? $employee->joined_at?->toDateString() ?? now()->toDateString();
            // Confirmation date: checked against the new joined date before anything is written.
            // Clearing one is refused: a wrong date is corrected here, a mistaken confirmation is
            // taken back by Progression > Confirmation > Undo confirmation (status and Timeline too). Absent (probation staff see it disabled) = unchanged.
            // Status set back to Probation while a confirmation date stands: the date goes through
            // Undo confirmation (Timeline row, audit), so it cannot outlive the status again.
            // Refusals are checked here and the undo itself runs after every other check, so a
            // refused save writes nothing. Same roles as Progression > Undo confirmation.
            $undo = $employee->status !== 'probation' && $employee->confirmed_at !== null
                && EmploymentRecordService::editableStatus($employee->status, $data['status']) === 'probation';
            if ($undo && ! $this->hasTenantRole($request, ['management', 'hr'])) {
                return ['status', app()->isLocale('ms') ? 'Hanya HR atau pengurusan boleh mengembalikan staf yang disahkan kepada Percubaan.' : 'Only HR or management can put a confirmed person back on probation.'];
            }
            if ($undo && $employee->resigned_at !== null) {
                return ['status', app()->isLocale('ms') ? 'Orang ini akan berhenti. Tarik balik perletakan jawatan dahulu.' : 'This person is leaving. Withdraw the resignation first.'];
            }
            $confirmedOn = ! $undo && isset($data['confirmed_at']) ? Carbon::parse($data['confirmed_at'])->toDateString() : null;
            if (! $undo && $request->has('confirmed_at') && $confirmedOn === null && $employee->confirmed_at !== null) {
                return ['confirmed_at', app()->isLocale('ms') ? 'Tarikh pengesahan tidak boleh dikosongkan di sini. Jika orang ini belum disahkan, guna Batalkan pengesahan di Kemajuan Kerjaya > Pengesahan.' : 'The confirmation date cannot be cleared here. If this person is not confirmed yet, use Undo confirmation under Progression > Confirmation.'];
            }
            $confirmedOn = $confirmedOn === $employee->confirmed_at?->toDateString() ? null : $confirmedOn;
            $records = app(EmploymentRecordService::class);
            $joinedOn = Carbon::parse($joinedOn)->toDateString();
            $joinedChanges = $joinedOn !== $employee->joined_at?->toDateString();
            // Both dates are checked against each other's new value before anything is written.
            // An unchanged joined date is never re-checked, so staff whose dates already disagree
            // can still save their other fields.
            if ($confirmedOn !== null && ($problem = $records->confirmationDateProblem($employee, $confirmedOn, $joinedOn)) !== null) {
                return ['confirmed_at', $problem];
            }
            if ($joinedChanges && ($problem = $records->joinedDateProblem($employee, $joinedOn, $confirmedOn)) !== null) {
                return ['joined_at', $problem];
            }
            if ($undo) {
                app(EmploymentRecordService::class)->undoConfirmation($employee, app()->isLocale('ms') ? 'Status ditukar kepada Percubaan pada profil.' : 'Status changed to Probation on the profile.', $request->attributes->get('employee'), 'probation');
            }
            // Confirmation first: the joined date's own check then sees the moved date and row.
            if ($confirmedOn !== null) {
                $records->correctConfirmationDate($employee, $confirmedOn, $request->attributes->get('employee'), $joinedOn);
            }
            if ($joinedChanges) {
                try {
                    $records->correctJoinedDate($employee, $joinedOn);
                } catch (EmploymentTransitionException $ex) {
                    return ['joined_at', $ex->getMessage()];
                }
            }

            $employee->update([
                'name' => $data['name'],
                // Blank keeps the current number: every employee has one (Employee::nextStaffId).
                'staff_id' => $data['staff_id'] ?? $employee->staff_id,
                'status' => EmploymentRecordService::editableStatus($employee->status, $data['status']),
                'initials' => $this->initials($data['name']),
            ] + $sent([
                'nickname' => $data['nickname'] ?? null,
                'email' => $data['email'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
            ]) + $this->arrangementFields($employee, $data['work_arrangement'] ?? $employee->work_arrangement ?? 'office'));

            // Employment fields (band, salary, branch, type, manager) go through the one
            // service that writes the Timeline row, so an edit here and an edit on the
            // Employment tab leave the same history. The profile modal no longer shows these
            // inputs; the fields stay accepted so older callers (and the import) keep working.
            $fields = $sent([
                'branch_id' => $data['branch_id'] ?? null,
                'employment_type_id' => $data['employment_type_id'] ?? null,
                'reports_to_id' => $data['reports_to_id'] ?? null,
            ]);
            if ($request->has('position_id')) {
                $fields += $this->bandFields(isset($data['position_id']) ? (int) $data['position_id'] : null);
            }
            if ($canSetSalary && $request->has('salary')) {
                $fields['salary'] = $data['salary'] ?? null;
            }
            try {
                if ($fields !== []) {
                    app(EmploymentRecordService::class)->update($employee, now()->toDateString(), $fields, null, $request->attributes->get('employee'));
                }
            } catch (EmploymentTransitionException $ex) {
                return ['status', $ex->getMessage()];
            }

            $this->syncLoginEmail($employee, $data['email'] ?? null);

            return null;
        });

        if ($error !== null) {
            return back()->withInput()->withErrors([$error[0] => $error[1]]);
        }

        AuditLog::record('Updated employee', $employee->name);

        return back()->with('ok', $employee->name.' updated.'.BackPay::noteSuffix());
    }

    /**
     * Carry a corrected email through to the linked login, which uses it as the username.
     *
     * The two columns are separate, and until this existed only employees.email moved: HR
     * fixed a mistyped address, saw "updated", and the account kept mailing invites and
     * resets to the wrong inbox with nothing said. That is how seven staff were stranded
     * on prod (2026-08-02) — the addresses had been corrected days before anyone realised
     * the logins still held the typos.
     *
     * Runs inside the caller's transaction, so a rejected user write takes the directory
     * edit down with it rather than leaving the two columns disagreeing again.
     */
    private function syncLoginEmail(Employee $employee, ?string $email): void
    {
        // Clearing the directory email must not blank a username and lock the person out;
        // an unlinked row has nothing to carry the change to.
        if (! $email || ! $employee->user_id) {
            return;
        }

        $user = User::find($employee->user_id);
        if (! $user || $user->email === $email) {
            return;
        }

        $user->forceFill(['email' => $email])->save();

        AuditLog::record('Changed login email', $employee->name);

        // An account that has never been activated is still holding its one-time password:
        // the invite it has yet to receive IS the proof of address, so asking for a separate
        // verification would send a second mail nobody can act on. Only a live account —
        // one whose owner has signed in and set their own password — needs to re-verify.
        if (! $user->password_change_required) {
            $user->forceFill(['email_verified_at' => null])->save();
            $user->sendEmailVerificationNotification();
        }
    }

    /**
     * Archive a staff member. Sets archived_at, which drops them from the directory and
     * every active picker (Employee::active()), while their payroll / attendance /
     * timesheet / approval history still resolves their name everywhere it is
     * referenced. Restorable by clearing archived_at.
     *
     * Archive also DETACHES their live ties (detachArchivedResponsibilities): the login can
     * no longer act (EnsureNotArchived middleware), their reports move up-chain, reporting
     * pivots drop, open tasks pass to their manager, and pending requests close — so an
     * archived person carries no live responsibility. Historical records are untouched.
     */
    public function destroy(Request $request, Employee $employee, StaffArchiver $archiver): RedirectResponse
    {
        $this->authorizePermission('staff.delete');
        abort_unless($employee->tenant_id === app(CurrentTenant::class)->id(), 403);

        // Nobody archives themselves: the button is hidden on one's own profile, and this is the server-side guard.
        if ($request->attributes->get('employee')?->id === $employee->id) {
            return back()->with('warn', app()->isLocale('ms') ? 'Anda tidak boleh mengarkibkan diri sendiri. Minta HR atau pengarah lain melakukannya.' : 'You cannot archive yourself. Ask another HR or director to do it.');
        }

        // Archive + detach in one place — the same path the scheduled departed-staff job uses.
        $archiver->archive($employee);

        return redirect('/app/directory')->with('ok', $employee->name.' archived.');
    }

    /**
     * Restore an archived staff member by clearing archived_at — the inverse of
     * destroy(). Returns them to the directory and every active picker. No-op if the
     * person is not archived. Gated by the same staff.delete permission as archiving.
     */
    public function restore(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizePermission('staff.delete');
        abort_unless($employee->tenant_id === app(CurrentTenant::class)->id(), 403);

        if ($employee->isArchived()) {
            $employee->update(['archived_at' => null]);
            AuditLog::record('Restored employee', $employee->name);
        }

        return redirect('/app/directory?view=archived')->with('ok', $employee->name.' restored.');
    }

    /**
     * Turn "payroll only" on or off: the person stays in every payroll run but drops out
     * of attendance, timesheets, reports and (for non-HR viewers) the directory.
     *
     * HR or director only, never the management role that can post to update(). A
     * super-admin observer seat is refused too, because AuditLog skips observers and
     * this change must always leave an audit row. Turning it on needs a reason.
     */
    public function payrollOnly(Request $request, Employee $employee): RedirectResponse
    {
        $tenant = app(CurrentTenant::class)->get();
        abort_unless($employee->tenant_id === $tenant?->id, 403);
        abort_unless($this->hasTenantRole($request, ['director', 'hr']), 403);
        abort_if((bool) $request->user()?->isObserverIn($tenant), 403);

        $data = $request->validate([
            'payroll_only' => ['required', 'boolean'],
            'reason' => ['required_if_accepted:payroll_only', 'nullable', 'string', 'max:255'],
        ]);

        $on = (bool) $data['payroll_only'];
        if ($employee->payroll_only !== $on) {
            DB::transaction(function () use ($employee, $on, $data) {
                $employee->update(['payroll_only' => $on]);
                AuditLog::change($employee, 'payroll_only', ! $on, $on, $data['reason'] ?? null);
            });
        }

        return back()->with('ok', $on
            ? $employee->name.' is now payroll only.'
            : $employee->name.' is back in attendance and reports.');
    }

    /**
     * Permanently delete an ARCHIVED staff member (HR/management, staff.delete).
     *
     * Guarded hard delete — the terminal step after archive, never a shortcut past it.
     * Cascades the person's operational history (attendance, leave, claims, tasks,
     * goals, documents) and null-outs any subordinate's reports_to_id (nullOnDelete),
     * then revokes their login. REFUSES when the person has payroll records (salary
     * structure / payslips): those carry a retention duty (AK-DB-01, restrictOnDelete),
     * so such a person can only stay archived. Unlike destroy() — which archives — this
     * is irreversible.
     */
    public function forceDelete(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizePermission('staff.delete');
        abort_unless($employee->tenant_id === app(CurrentTenant::class)->id(), 403);

        // Delete only follows archive — the UI exposes it on archived rows only, and the
        // server holds the same line so a crafted request can't skip the archive step.
        if (! $employee->isArchived()) {
            return redirect('/app/directory?view=archived')
                ->with('error', $employee->name.' must be archived before it can be permanently deleted.');
        }

        // Retention guard (AK-DB-01): payroll data must outlive the directory record. The
        // DB would reject the delete anyway (restrictOnDelete); we pre-check for a clear
        // message instead of surfacing a raw constraint error.
        $hasPayroll = DB::table('salary_structures')->where('employee_id', $employee->id)->exists()
            || DB::table('payslips')->where('employee_id', $employee->id)->exists();

        if ($hasPayroll) {
            return redirect('/app/directory?view=archived')
                ->with('error', $employee->name.' cannot be permanently deleted — they have payroll records (payslips or a salary structure) the company must retain by law. Typing the name only confirms intent; it cannot override retention. Archived is as far as this record goes.');
        }

        $name = $employee->name;
        $tenantId = $employee->tenant_id;
        $user = $employee->user;

        DB::transaction(function () use ($employee, $user, $tenantId) {
            // Cascades child records; sets subordinates' reports_to_id to null.
            $employee->delete();

            // Revoke login. Drop this tenant's membership, then delete the account only if
            // it no longer belongs to any tenant — a shared multi-tenant login survives.
            if ($user) {
                $user->tenants()->detach($tenantId);
                if ($user->tenants()->count() === 0) {
                    $user->delete();
                }
            }
        });

        AuditLog::record('Deleted employee', $name);

        return redirect('/app/directory?view=archived')->with('ok', $name.' permanently deleted.');
    }

    /** Staff import columns that set up the salary structure (same names as the profile's Bank & Statutory form). */
    private const IMPORT_PAY_COLUMNS = ['bank_name', 'bank_account_no', 'epf_no', 'socso_no', 'tax_no'];

    /** Downloadable CSV template for the bulk staff import. */
    public function importTemplate(Request $request): Response
    {
        $this->authorizePermission('staff.import');

        // reports_to holds the manager's full name (matched against other staff, including
        // other rows in this same file). Leave blank for top-level people. The two sample
        // rows show a manager and a report that points back to her by name.
        // nric and last_working_day are optional. A resigned row with a last working day
        // adds someone who already left (paid this year, so owed an EA form and a C.P.8D line).
        // The pay columns (bank_name onwards) set up the salary structure payroll needs;
        // bank_name is a name on the profile's Bank list or a short code like MBB.
        $headers = ['name', 'email', 'staff_id', 'joined', 'date_of_birth', 'position_band', 'salary', 'branch', 'employment_type', 'status', 'reports_to', 'nric', 'last_working_day', ...self::IMPORT_PAY_COLUMNS];
        $manager = ['Aisyah Rahman', 'aisyah@example.com', 'UR-0001', '2020-01-06', '1985-02-20', 'Manager', '9000', 'Head Office', 'Full-time', 'active', '', '', '', 'Maybank', '162272608045', '17191228', '850315105837', 'SG10234567080'];
        $report = ['Ali bin Ahmad', 'ali@example.com', 'UR-0002', '2022-03-14', '1990-05-12', 'Executive', '4500', 'Head Office', 'Full-time', 'active', 'Aisyah Rahman', '', '', 'CIMB Bank', '7060123456', '20639108', '900512145531', ''];
        $csv = implode(',', $headers)."\n".implode(',', $manager)."\n".implode(',', $report)."\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="amanahku-staff-import-template.csv"',
        ]);
    }

    /** Excel template for the bulk joined and confirmation date update: every current staff member and their dates today. */
    public function joinedDatesTemplate(JoinedDateBulkUpdate $bulk): BinaryFileResponse
    {
        $this->authorizePermission('staff.update');
        $path = Xlsx::write('Joined dates', JoinedDateBulkUpdate::HEADER, $bulk->templateRows(app(CurrentTenant::class)->id(), $this->joinedDateStaffIds(request())),
            textColumns: [JoinedDateBulkUpdate::NEW_DATE_COLUMN, JoinedDateBulkUpdate::NEW_CONFIRMATION_COLUMN], blankRows: JoinedDateBulkUpdate::BLANK_ROWS);

        return response()->download($path, 'amanahku-joined-dates.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /** Read an uploaded joined date template and show what it would change. Writes nothing. */
    public function joinedDatesPreview(Request $request, JoinedDateBulkUpdate $bulk): RedirectResponse
    {
        $this->authorizePermission('staff.update');
        $tenantId = app(CurrentTenant::class)->id();
        $request->validate(['file' => ['required', 'file', 'extensions:xlsx', 'max:2048']], ['file.extensions' => app()->isLocale('ms') ? 'Muat naik templat Excel (.xlsx).' : 'Upload the Excel template (.xlsx).']);

        try {
            // +1 for the header row.
            $preview = $bulk->preview(Xlsx::read((string) $request->file('file')->getRealPath(), CsvImport::ROW_CAP + 1), $tenantId, $this->joinedDateStaffIds($request));
        } catch (UnexpectedValueException $ex) {
            return back()->with('error', $ex->getMessage());
        }

        $token = Str::random(40);
        $request->session()->put('joined_dates_plan', ['token' => $token, 'tenant_id' => $tenantId, 'changes' => $preview['changes']]);

        return back()->with('joined_dates_preview', ['token' => $token, 'rows' => $preview['rows']]);
    }

    /** Apply the previewed joined date changes (the plan is kept server-side, keyed by a one-time token). */
    public function joinedDatesApply(Request $request, JoinedDateBulkUpdate $bulk): RedirectResponse
    {
        $this->authorizePermission('staff.update');
        $tenantId = app(CurrentTenant::class)->id();
        $plan = $request->session()->pull('joined_dates_plan');
        if (! is_array($plan) || $plan['tenant_id'] !== $tenantId || ! hash_equals((string) $plan['token'], (string) $request->input('token'))) {
            return back()->with('error', app()->isLocale('ms') ? 'Pratonton itu sudah tamat tempoh. Muat naik fail sekali lagi.' : 'That preview has expired. Upload the file again.');
        }

        [$applied, $skipped] = $bulk->apply($plan['changes'], $tenantId, $this->joinedDateStaffIds($request));
        $ms = app()->isLocale('ms');
        $msg = $ms ? 'Tarikh '.$applied.' staf dikemas kini.' : 'Dates updated for '.$applied.' staff.';

        return $skipped === []
            ? back()->with('ok', $msg)
            : back()->with('error', $msg.($ms ? ' Tidak digunakan: ' : ' Not applied: ').implode(' ', $skipped));
    }

    /**
     * Who the bulk joined date update may list and change: the same people the directory
     * shows this user (data scope, and payroll-only staff for director/hr only).
     *
     * @return list<int>
     */
    private function joinedDateStaffIds(Request $request): array
    {
        $listed = Employee::active()->listedFor($this->hasTenantRole($request, ['director', 'hr']));

        return app(DataScope::class)->applyToEmployees($listed, $request->attributes->get('tenantScope', 'company'), $request->attributes->get('employee'))->pluck('id')->all();
    }

    /**
     * Bulk-create staff directory records from an uploaded CSV. Mirrors the New
     * employee form: the position band drives department, job title and staff level
     * (matched by band title), while branch / employment-type are matched by name —
     * all within the current tenant. Unknown names are left blank rather than failing
     * the row. Invalid rows are skipped and reported. Creates directory records only —
     * login accounts are provisioned separately (per-member invite).
     */
    public function import(Request $request): RedirectResponse
    {
        $this->authorizePermission('staff.import');
        $tenantId = app(CurrentTenant::class)->id();

        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        [$handle, $col, $error] = CsvImport::open($request->file('file'));
        if ($error !== null) {
            return back()->with('error', app()->isLocale('ms') ? StaffImportText::ms($error) : $error);
        }

        // Tenant-scoped FK lookups (match by name/title, case-insensitively). Position
        // bands match on title so the band derives department / staff level / job title,
        // exactly like the form.
        $key = CsvImport::key(...);
        $positions = Position::get(['id', 'title'])->mapWithKeys(fn ($p) => [$key($p->title) => $p->id]);
        $branches = Branch::get(['id', 'name'])->mapWithKeys(fn ($b) => [$key($b->name) => $b->id]);
        $employmentTypes = EmploymentType::get(['id', 'name'])->mapWithKeys(fn ($e) => [$key($e->name) => $e->id]);

        // Re-uploading is an UPSERT, not insert-only: a row that matches an existing active
        // person (by staff ID, else email, else name) UPDATES that record with the row's
        // non-empty fields — so a second file that just fills in emails enriches the
        // directory instead of being skipped as a duplicate. Existing staff are indexed by
        // all three natural keys; rows created this run are added so a later row updates them.
        // Not archived, rather than active(): a resigned-but-unarchived leaver must still match,
        // or re-uploading the full staff list would add them a second time.
        $existing = Employee::query()->whereNull('archived_at')->get();
        $byStaffId = $existing->filter(fn ($e) => $e->staff_id)->keyBy(fn ($e) => $key($e->staff_id));
        $byEmail = $existing->filter(fn ($e) => $e->email)->keyBy(fn ($e) => $key($e->email));
        $byName = $existing->keyBy(fn ($e) => $key($e->name));
        // Leavers already in the archive, so uploading the same leaver file twice updates
        // them instead of adding them again.
        $archived = Employee::archived()->get();
        $archivedByStaffId = $archived->filter(fn (Employee $e) => filled($e->staff_id))->keyBy(fn ($e) => $key($e->staff_id));
        $archivedByName = $archived->keyBy(fn ($e) => $key($e->name));

        $errors = [];
        // One entry per row for the results table on the import screen.
        $report = [];
        // Import access can be granted per user, but salary and pay details stay with the pay
        // roles (Permissions::PAY_ROLES), the same people who set them on a profile.
        $canSetPay = $this->canSeePay($request);
        $row = 1;
        // Reporting lines are resolved in a second pass: a manager named in one row may
        // be created by a later row, so we can only link names to ids once every row exists.
        $pendingLinks = [];

        // One transaction around the whole import: a mid-file crash leaves nothing
        // behind instead of an unreported partial directory.
        [$created, $updated, $errors, $linked, $report] = DB::transaction(function () use ($request, $handle, $col, $positions, $branches, $employmentTypes, $key, $tenantId, $errors, $report, $canSetPay, $row, $pendingLinks, $byStaffId, $byEmail, $byName, $archivedByStaffId, $archivedByName) {
            $created = 0;
            $updated = 0;

            while (($data = fgetcsv($handle)) !== false) {
                $row++;
                if ($created + $updated >= CsvImport::ROW_CAP) {
                    $errors[] = 'Stopped at '.CsvImport::ROW_CAP.' rows.';
                    break;
                }

                $get = fn (string $k) => CsvImport::cell($data, $col, $k);

                $name = $get('name');
                if ($name === '') {
                    if (trim(implode('', $data)) === '') {
                        continue; // blank line
                    }
                    $errors[] = "Row $row: name is required.";
                    $report[] = ['row' => $row, 'name' => '', 'outcome' => 'skipped', 'notes' => ['Name is required.']];

                    continue;
                }

                $skip = function (string $why) use ($row, $name, &$errors, &$report): void {
                    $errors[] = "Row $row: $why";
                    $report[] = ['row' => $row, 'name' => $name, 'outcome' => 'skipped', 'notes' => [ucfirst($why)]];
                };
                $pay = array_combine(self::IMPORT_PAY_COLUMNS, array_map($get, self::IMPORT_PAY_COLUMNS));

                $email = $get('email');
                if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $skip('invalid email.');

                    continue;
                }

                $staffId = $get('staff_id');

                // Validate the row's provided attributes once — used by both create + update.
                $statusRaw = strtolower(str_replace(' ', '_', $get('status')));
                $statusGiven = $get('status') !== '' && in_array($statusRaw, ['active', 'probation', 'on_leave', 'resigned'], true);

                $dob = $get('date_of_birth');
                $dobValue = null;
                if ($dob !== '') {
                    $dobValue = $this->parseIsoDate($dob);
                    if ($dobValue === null) {
                        $skip('invalid date of birth (use YYYY-MM-DD).');

                        continue;
                    }
                }

                $joined = $get('joined');
                $joinedValue = null;
                if ($joined !== '') {
                    $joinedValue = $this->parseIsoDate($joined);
                    if ($joinedValue === null) {
                        $skip('invalid joined date (use YYYY-MM-DD).');

                        continue;
                    }
                }

                // Someone who already left, entered after the fact: resigned, with the day they
                // left. Saved straight to the archive, since they no longer work here.
                $lastDay = $get('last_working_day');
                $lastDayValue = null;
                if ($lastDay !== '') {
                    $lastDayValue = $this->parseIsoDate($lastDay);
                    if ($lastDayValue === null || $statusRaw !== 'resigned') {
                        $skip('last_working_day needs status resigned and a date as YYYY-MM-DD.');

                        continue;
                    }
                }
                $nric = $get('nric');

                // Tolerate spreadsheet formatting: thousands separators (7,250.00),
                // stray spaces and a leading currency symbol (RM 7250) all normalise to a
                // plain number. A cell that still isn't numeric is left as null.
                $salaryRaw = trim(str_replace([',', ' ', 'RM', 'rm'], '', $get('salary')));
                // Without a pay role the salary column is ignored, so it neither sets nor clears pay.
                $salary = ($canSetPay && $salaryRaw !== '' && is_numeric($salaryRaw)) ? (float) $salaryRaw : null;

                $positionId = $positions[$key($get('position_band'))] ?? null;
                $branchId = $get('branch') !== '' ? ($branches[$key($get('branch'))] ?? null) : null;
                $etId = $get('employment_type') !== '' ? ($employmentTypes[$key($get('employment_type'))] ?? null) : null;

                // Find an existing record to update: staff ID, then email, then name.
                $match = ($staffId !== '' ? $byStaffId->get($key($staffId)) : null)
                    ?? ($email !== '' ? $byEmail->get($key($email)) : null)
                    ?? $byName->get($key($name));

                if ($lastDayValue !== null) {
                    // Archiving a current person here would skip everything their resignation
                    // does (handing over reports, tasks and requests), so that stays on their profile.
                    if ($match) {
                        $skip("$name still works here. Record their resignation on their profile instead.");

                        continue;
                    }
                    $match = ($staffId !== '' ? $archivedByStaffId->get($key($staffId)) : null) ?? $archivedByName->get($key($name));
                }

                // The row's email must not already belong to a DIFFERENT active person.
                if ($email !== '') {
                    $emailOwner = $byEmail->get($key($email));
                    if ($emailOwner && (! $match || $emailOwner->id !== $match->id)) {
                        $skip('email already used by another staff member.');

                        continue;
                    }
                }

                if ($match) {
                    // UPSERT — overwrite only the fields the row actually provides, so a
                    // blank cell never wipes existing data.
                    $fields = [];
                    // The staff email is carried onto the login at the next profile save, so
                    // a new address for an HR, director or super admin login is the same
                    // takeover as editing it directly (see update()).
                    if ($email !== '' && $match->user_id && $key($email) !== $key((string) $match->email)
                        && ! $this->mayAdministerLogin($request, User::find($match->user_id))) {
                        $skip(Permissions::PAY_ROLE_REFUSED);

                        continue;
                    }
                    if ($email !== '') {
                        $fields['email'] = $email;
                    }
                    if ($staffId !== '') {
                        $fields['staff_id'] = $staffId;
                    }
                    if ($joinedValue !== null) {
                        $fields['joined_at'] = $joinedValue;
                    }
                    if ($dobValue !== null) {
                        $fields['date_of_birth'] = $dobValue;
                    }
                    if ($salary !== null) {
                        $fields['salary'] = $salary;
                    }
                    if ($branchId !== null) {
                        $fields['branch_id'] = $branchId;
                    }
                    if ($etId !== null) {
                        $fields['employment_type_id'] = $etId;
                    }
                    $statusNote = null;
                    if ($statusGiven) {
                        $kept = EmploymentRecordService::editableStatus($match->status, $statusRaw);
                        if ($kept !== $match->status) {
                            $fields['status'] = $kept;
                        } elseif ($statusRaw !== $match->status) {
                            $statusNote = $match->status === 'resigned'
                                ? 'Status not changed: a resigned person returns only through Progression > Rehire.'
                                : 'Status not changed to resigned: record the resignation on their profile.';
                        }
                    }
                    if ($positionId) {
                        $fields += $this->bandFields($positionId);
                    }
                    if ($nric !== '') {
                        $fields['nric'] = $nric;
                    }
                    if ($lastDayValue !== null) {
                        $fields['last_working_day'] = $lastDayValue;
                    }

                    [$paySaved, $payNotes] = $this->importPayDetails($match, $pay, $canSetPay);
                    $report[] = ['row' => $row, 'name' => $match->name, 'outcome' => $fields !== [] || $paySaved ? 'updated' : 'unchanged', 'notes' => $statusNote === null ? $payNotes : [$statusNote, ...$payNotes]];
                    if ($fields === [] && $paySaved) {
                        $updated++;
                    }
                    if ($fields !== []) {
                        $match->update($fields);
                        $updated++;
                        if ($email !== '') {
                            $byEmail->put($key($email), $match);
                        }
                        if ($staffId !== '') {
                            $byStaffId->put($key($staffId), $match);
                        }
                    }

                    $managerName = $get('reports_to');
                    if ($managerName !== '') {
                        $pendingLinks[] = ['emp' => $match, 'manager' => $managerName];
                    }

                    continue;
                }

                // CREATE — a new person.
                $employee = Employee::create([
                    'tenant_id' => $tenantId,
                    'name' => $name,
                    'email' => $email ?: null,
                    'staff_id' => $staffId ?: null,
                    'joined_at' => $joinedValue ?? now()->toDateString(),
                    'date_of_birth' => $dobValue,
                    'salary' => $salary,
                    'branch_id' => $branchId,
                    'employment_type_id' => $etId,
                    'status' => $statusGiven ? $statusRaw : 'active',
                    'nric' => $nric ?: null,
                    'last_working_day' => $lastDayValue,
                    'archived_at' => $lastDayValue,
                    'workload' => 'green',
                    'workload_label' => 'Healthy',
                    'initials' => $this->initials($name),
                    'avatar_color' => config('amanahku.avatar_color'),
                ] + $this->bandFields($positionId));
                app(EmploymentRecordService::class)->hire($employee);
                $created++;
                [, $payNotes] = $this->importPayDetails($employee, $pay, $canSetPay);
                $report[] = ['row' => $row, 'name' => $name, 'outcome' => 'created', 'notes' => $lastDayValue !== null ? ['Added to the archive as a leaver.', ...$payNotes] : $payNotes];

                // Register so a later row in THIS file updates it instead of duplicating.
                if ($lastDayValue !== null) {
                    $archivedByName->put($key($name), $employee);

                    continue;
                }
                $byName->put($key($name), $employee);
                if ($email !== '') {
                    $byEmail->put($key($email), $employee);
                }
                if ($staffId !== '') {
                    $byStaffId->put($key($staffId), $employee);
                }

                $managerName = $get('reports_to');
                if ($managerName !== '') {
                    $pendingLinks[] = ['emp' => $employee, 'manager' => $managerName];
                }
            }

            $linked = $this->applyImportedReportingLines($pendingLinks, $key);

            return [$created, $updated, $errors, $linked, $report];
        });
        fclose($handle);

        AuditLog::record('Imported staff', $created.' created, '.$updated.' updated');

        $bits = [];
        if ($updated > 0) {
            $bits[] = "$updated updated.";
        }
        if ($linked > 0) {
            $bits[] = "$linked reporting line(s) set.";
        }
        $msg = app()->isLocale('ms')
            ? StaffImportText::summary($created, $updated, $linked, $errors)
            : CsvImport::summary($created, 'staff imported', $errors, implode(' ', $bits));

        return back()->with($errors !== [] ? 'error' : 'ok', $msg)->with('import_report', $report);
    }

    /**
     * Write a staff import row's pay columns onto the employee's salary structure. Only
     * filled cells are written, so a blank cell never wipes what is already there, and a
     * row with no pay cells creates no structure at all (an empty one would move the person
     * from "not paid" into the payroll run with red gaps, blocking it).
     *
     * @param  array<string, string>  $pay  IMPORT_PAY_COLUMNS => cell
     * @return array{0: bool, 1: list<string>} [saved, notes for the import report]
     */
    private function importPayDetails(Employee $employee, array $pay, bool $allowed): array
    {
        $pay = array_filter($pay, fn (string $cell) => $cell !== '');
        if ($pay === []) {
            return [false, []];
        }
        if (! $allowed) {
            return [false, ['Pay details not saved: only HR or a director can set pay.']];
        }

        $notes = [];
        if (isset($pay['bank_name'])) {
            $bank = StatutoryOptions::bankFor($pay['bank_name']);
            if ($bank === null) {
                $notes[] = 'Bank "'.$pay['bank_name'].'" not recognised, so payroll still needs it picked on their profile.';
            }
            $pay['bank_code'] = $bank !== null ? StatutoryOptions::BANK_CODES[$bank] : null;
            $pay['bank_name'] = $bank ?? $pay['bank_name'];
        }

        $structure = SalaryStructure::firstOrNew(['employee_id' => $employee->id]);
        if (! $structure->exists) {
            // Same starting values as a first save of the profile form.
            $structure->fill(['effective_from' => now()->toDateString(), 'nationality' => 'citizen', 'tax_resident' => true]);
        }
        $structure->fill($pay)->save();
        // Same per-person trail as a save on the profile form, so a bank change by upload names who it touched.
        AuditLog::record('Updated salary structure', $employee->name.' (staff import)');

        return [true, [$structure->wasRecentlyCreated ? 'Pay details set up.' : 'Pay details updated.', ...$notes]];
    }

    /**
     * Second-pass resolver for CSV reporting lines. Each pending link names a manager
     * by full name; we match it against the full active staff set (so a manager created
     * in the same file resolves too) and set reports_to_id. Unmatched names, self-links
     * and links that would loop the org tree are silently skipped — the directory record
     * is still created, just without a reporting line. Returns how many links were set.
     *
     * @param  array<int, array{emp: Employee, manager: string}>  $pendingLinks
     * @param  callable(string):string  $key  Name normaliser (lower + trim), shared with import().
     */
    private function applyImportedReportingLines(array $pendingLinks, callable $key): int
    {
        if ($pendingLinks === []) {
            return 0;
        }

        $byName = Employee::active()->get(['id', 'name'])->keyBy(fn ($e) => $key($e->name));

        $linked = 0;
        foreach ($pendingLinks as $link) {
            $managerId = $byName[$key($link['manager'])]->id ?? null;
            if (! $managerId || $managerId === $link['emp']->id || $this->wouldCycle($link['emp']->id, $managerId)) {
                continue;
            }

            $link['emp']->update(['reports_to_id' => $managerId]);
            $linked++;
        }

        return $linked;
    }

    /**
     * Gate a staff action by the acting user's effective permission (role + per-user
     * overrides) in the active tenant. By default management/hr hold staff.* and
     * employee/manager do not — matching the previous role gate — but an override can
     * now grant or deny a specific member.
     */
    private function authorizePermission(string $permission): void
    {
        $tenant = app(CurrentTenant::class)->get();
        $user = request()->user();

        abort_unless($tenant && $user && $user->canInTenant($tenant, $permission), 403);
    }

    /** Tenant-scoped existence rule for a foreign-key option. */
    private function inTenant(string $table, int $tenantId): Exists
    {
        return Rule::exists($table, 'id')->where('tenant_id', $tenantId);
    }

    /**
     * Uniqueness of a column among the tenant's ACTIVE (non-archived) employees (AK-DB-03).
     * Pass $ignoreId on update() so a row does not clash with itself.
     */
    private function activeUnique(string $column, int $tenantId, ?int $ignoreId = null): Unique
    {
        $rule = Rule::unique('employees', $column)
            ->where(fn ($q) => $q->where('tenant_id', $tenantId)->whereNull('archived_at'));

        return $ignoreId ? $rule->ignore($ignoreId) : $rule;
    }

    /** Empty <select> values arrive as '' — treat them as null so nullable+exists pass. */
    private function nullifyEmptyFks(Request $request): void
    {
        // Only keys that were sent: adding absent ones would make update() read them as a clear.
        foreach (['position_id', 'branch_id', 'employment_type_id', 'reports_to_id'] as $key) {
            if ($request->has($key)) {
                $request->merge([$key => $request->input($key) ?: null]);
            }
        }
    }

    /**
     * Parse a CSV date strictly as ISO YYYY-MM-DD (the format the import template
     * ships). Anything else — including ambiguous DD/MM/YYYY that Carbon::parse would
     * silently mis-read as MM/DD — returns null so the row is reported as invalid
     * rather than stored with a wrong date.
     */
    private function parseIsoDate(string $value): ?string
    {
        try {
            $date = Carbon::createFromFormat('!Y-m-d', trim($value));
        } catch (\Throwable) {
            return null;
        }

        $parseErrors = Carbon::getLastErrors();
        if ($date === false || ($parseErrors && ($parseErrors['error_count'] > 0 || $parseErrors['warning_count'] > 0))) {
            return null;
        }

        return $date->toDateString();
    }

    /**
     * Fields derived from the chosen Position band: department, staff level and the
     * job title all follow the band so they stay consistent with the rate card. The
     * legacy free-text grade (level) is cleared. Passing null clears the band.
     *
     * @return array<string,mixed>
     */
    private function bandFields(?int $positionId): array
    {
        $band = $positionId ? Position::find($positionId) : null;

        return [
            'position_id' => $band?->id,
            'department_id' => $band?->department_id,
            'staff_level_id' => $band?->staff_level_id,
            'position' => $band?->title,
            'level' => null,
        ];
    }

    /**
     * Work-arrangement fields for the profile edit form. Sets work_arrangement and, only
     * when the arrangement actually changes, clears the detail fields that no longer apply
     * (client site link off client; office-day split off hybrid). Leaving them untouched on
     * an unchanged arrangement preserves the client site / hybrid days configured on the
     * Attendance Setup screen — this form has no inputs for those, so a blind clear would
     * wipe them. The fuller per-employee editor (site picker, weekday split, home reset)
     * still lives on Attendance Setup (AttendanceAdminController::updateEmployee).
     *
     * @return array<string,mixed>
     */
    private function arrangementFields(Employee $employee, string $arrangement): array
    {
        $fields = ['work_arrangement' => $arrangement];

        if ($arrangement !== $employee->work_arrangement) {
            if ($arrangement !== 'client') {
                $fields['work_site_id'] = null;
            }
            if ($arrangement !== 'hybrid') {
                $fields['hybrid_office_days'] = null;
            }
        }

        return $fields;
    }

    public static function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = mb_substr($parts[0] ?? '', 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

        return mb_strtoupper($first.$last) ?: 'NA';
    }
}
