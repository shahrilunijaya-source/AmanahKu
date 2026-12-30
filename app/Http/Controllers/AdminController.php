<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CompanySetupProgress;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentType;
use App\Models\PettyCashFloat;
use App\Models\StaffLevel;
use App\Models\User;
use App\Models\UserPermission;
use App\Models\WorkDayRule;
use App\Services\FeatureManager;
use App\Services\Payroll\AccountingJournal;
use App\Support\Features;
use App\Support\Permissions;
use App\Support\StatutoryOptions;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    private const ADMIN_ROLES = ['management', 'hr'];

    // 'director' is management + final-approval authority (Permissions::MANAGEMENT_TIER);
    // assignable from the roles screen like any other role.
    private const ASSIGNABLE_ROLES = ['employee', 'manager', 'management', 'director', 'hr'];

    /**
     * Company-admin company profile editing. Scope is deliberately limited to
     * branding + contact details. Category, subscription plan, slug, status and
     * subscription dates are super-admin-only — they are not in the form and are
     * never accepted here, so a company admin cannot escalate their own entitlement.
     */
    public function updateSettings(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'industry' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:240'],
            'contact_number' => ['nullable', 'string', 'max:40'],
            // Spec F16: account codes only. The journal's amounts are never editable.
            'journal_accounts' => ['nullable', 'array:'.implode(',', array_keys(AccountingJournal::LINES))],
            'journal_accounts.*' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'website' => ['nullable', 'url', 'max:160'],
            'welcome_message' => ['nullable', 'string', 'max:240'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'secondary_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'logo' => ['nullable', 'image', 'max:2048'],
        ]);

        $tenant = app(CurrentTenant::class)->get();

        $update = [
            'name' => $data['name'],
            'industry' => $data['industry'] ?? null,
            'address' => $data['address'] ?? null,
            'contact_number' => $data['contact_number'] ?? null,
            'journal_accounts' => array_filter($data['journal_accounts'] ?? [], fn ($code) => filled($code)) ?: null,
            'email' => $data['email'] ?? null,
            'website' => $data['website'] ?? null,
            'welcome_message' => $data['welcome_message'] ?? null,
            // Colours fall back to the current value so a blank field never wipes branding.
            'color' => $data['color'] ?? $tenant->color,
            'secondary_color' => $data['secondary_color'] ?? $tenant->secondary_color,
        ];

        if ($request->hasFile('logo')) {
            $update['logo_path'] = $request->file('logo')->store('logos', 'public');
        }

        $tenant->update($update);
        AuditLog::record('Updated company settings', $data['name']);

        return back()->with('ok', 'Company settings saved.');
    }

    /** Labels for the statutory audit line, keyed by tenants column. */
    private const STATUTORY_FIELDS = [
        'employer_tin' => 'LHDN E number',
        'employer_category' => 'Employer category',
        'employer_status' => 'Employer status',
        'epf_employer_no' => 'KWSP employer number',
        'socso_employer_code' => 'PERKESO employer code',
        'hrdf_registration_no' => 'HRD Corp number',
        'zakat_employer_no' => 'Zakat employer number',
        'statutory_signatory_employee_id' => 'Form signatory',
        'paying_bank_code' => 'Paying bank',
        'paying_bank_account_no' => 'Paying account',
        'payroll_contact_name' => 'Payroll contact name',
        'payroll_contact_phone' => 'Payroll contact phone',
    ];

    /**
     * Company Settings → Statutory & tax. Saved apart from the workspace profile so
     * neither form can blank the other's fields. Every agency file is keyed on these
     * numbers, so the audit line names each one that changed.
     */
    public function updateStatutory(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $tenant = app(CurrentTenant::class)->get();

        // Registration numbers: no spaces, upper case. The E number is stored without
        // its "E" prefix (see EaFormPdfData); the form shows the prefix fixed.
        $request->merge(collect(['employer_tin', 'epf_employer_no', 'socso_employer_code', 'hrdf_registration_no', 'zakat_employer_no', 'paying_bank_account_no'])
            ->mapWithKeys(fn (string $k) => [$k => strtoupper(preg_replace('/\s+/', '', (string) $request->input($k)) ?? '') ?: null])->all());
        $request->merge(['employer_tin' => preg_replace('/^E(?=\d)/', '', (string) $request->input('employer_tin')) ?: null]);

        $data = $request->validateWithBag('statutory', [
            // Loose format on purpose (spec F1): agencies change formats, a hard regex
            // would block real numbers. The screen warns on an unusual shape instead.
            'employer_tin' => ['nullable', 'regex:/^[A-Z0-9\-]+$/', 'max:20'],
            'epf_employer_no' => ['nullable', 'regex:/^[0-9\-]+$/', 'max:40'],
            'socso_employer_code' => ['nullable', 'regex:/^[A-Z0-9\-]+$/', 'max:40'],
            'hrdf_registration_no' => ['nullable', 'regex:/^[A-Z0-9\-]+$/', 'max:40'],
            'zakat_employer_no' => ['nullable', 'regex:/^[A-Z0-9\-\/]+$/', 'max:40'],
            'employer_category' => ['nullable', Rule::in(array_keys(StatutoryOptions::EMPLOYER_CATEGORIES))],
            'employer_status' => ['nullable', Rule::in(array_keys(StatutoryOptions::EMPLOYER_STATUSES))],
            'statutory_signatory_employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $tenant->id)],
            'paying_bank_code' => ['nullable', Rule::in(array_values(StatutoryOptions::BANK_CODES))],
            'paying_bank_account_no' => ['nullable', 'regex:/^[0-9\-]+$/', 'max:40'],
            'payroll_contact_name' => ['nullable', 'string', 'max:120'],
            'payroll_contact_phone' => ['nullable', 'string', 'max:40'],
        ]);

        $update = array_merge(array_fill_keys(array_keys(self::STATUTORY_FIELDS), null), $data);
        $changed = array_keys(array_filter($update, fn ($v, $k) => (string) $v !== (string) $tenant->{$k}, ARRAY_FILTER_USE_BOTH));

        $tenant->update($update);
        if ($changed !== []) {
            AuditLog::record('Updated statutory details', implode(', ', array_map(fn (string $k) => self::STATUTORY_FIELDS[$k], $changed)));
        }

        return back()->with('ok', 'Statutory details saved.');
    }

    /** Short day names in ISO order, for the audit line. */
    private const DAY_NAMES = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    /**
     * Which ISO weekdays are working days for this company. Forward-only: stored leave
     * day counts, submitted weeks and past attendance reports are not recalculated.
     * Weekdays that only work some weeks (a first-Saturday half day) are not set here; they
     * are special-day rules (work_day_rules), see storeWorkDayRule().
     */
    public function updateWorkWeek(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'work_days' => ['required', 'array', 'min:1'],
            'work_days.*' => ['integer', 'between:1,7', 'distinct'],
        ]);

        $days = array_map('intval', $data['work_days']);
        sort($days);

        app(CurrentTenant::class)->get()->update(['work_days' => $days]);

        AuditLog::record('Updated work week', implode(', ', array_map(fn (int $d) => self::DAY_NAMES[$d], $days)));
        CompanySetupProgress::tick('work_week');

        return back()->with('ok', count($days).' working day'.(count($days) === 1 ? '' : 's').' saved.');
    }

    /** Ordinal words for the audit line; -1 is "last". */
    private const WEEK_WORDS = [1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', -1 => 'last'];

    /**
     * Rules for a special work day (one weekday that works only on some weeks, own hours).
     * One every-month rule per weekday per company, and one per weekday per month on top.
     *
     * @return array<string, mixed>
     */
    private function workDayRuleRules(?string $month, ?WorkDayRule $ignore = null): array
    {
        $sameMonth = fn ($query) => $month === null ? $query->whereNull('month') : $query->where('month', $month);

        return [
            'weekday' => ['required', 'integer', 'between:1,7', Rule::unique('work_day_rules', 'weekday')
                ->where('tenant_id', app(CurrentTenant::class)->id())->where($sameMonth)->ignore($ignore?->id)],
            'month' => ['nullable', 'date_format:Y-m'],
            'weeks' => ['required', 'array', 'min:1'],
            'weeks.*' => ['integer', 'in:1,2,3,4,-1', 'distinct'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'counts' => ['required', 'in:half,full'],
        ];
    }

    /** Save a special work day from the validated form data and log it. */
    private function saveWorkDayRule(Request $request, ?WorkDayRule $rule): RedirectResponse
    {
        $data = $request->validate($this->workDayRuleRules($request->input('month'), $rule));
        $data['month'] ??= null;
        $weeks = array_map('intval', $data['weeks']);
        usort($weeks, fn (int $a, int $b) => ($a < 0 ? 9 : $a) <=> ($b < 0 ? 9 : $b));
        $data['weeks'] = $weeks;

        $rule ? $rule->update($data) : $rule = WorkDayRule::create($data + ['tenant_id' => app(CurrentTenant::class)->id()]);

        AuditLog::record(
            $rule->wasRecentlyCreated ? 'Added special work day' : 'Updated special work day',
            self::DAY_NAMES[$rule->weekday].' '.implode(', ', array_map(fn (int $w) => self::WEEK_WORDS[$w], $weeks)).' '.$rule->startHhmm().'-'.$rule->endHhmm().' ('.$rule->counts.')'
                .($rule->month ? ', '.Carbon::createFromFormat('!Y-m', $rule->month)->format('M Y').' only' : ''),
        );

        return back()->with('ok', 'Special day saved.');
    }

    /** Add a special work day. */
    public function storeWorkDayRule(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        return $this->saveWorkDayRule($request, null);
    }

    /** Change a special work day. */
    public function updateWorkDayRule(Request $request, WorkDayRule $workDayRule): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($workDayRule->tenant_id);

        return $this->saveWorkDayRule($request, $workDayRule);
    }

    /** Remove a special work day. Past records are not recalculated. */
    public function destroyWorkDayRule(Request $request, WorkDayRule $workDayRule): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($workDayRule->tenant_id);

        $workDayRule->delete();
        AuditLog::record('Removed special work day', self::DAY_NAMES[$workDayRule->weekday].' '.implode(', ', array_map(fn (int $w) => self::WEEK_WORDS[$w], $workDayRule->weeks))
            .($workDayRule->month ? ', '.Carbon::createFromFormat('!Y-m', $workDayRule->month)->format('M Y').' only' : ''));

        return back()->with('ok', 'Special day removed.');
    }

    /**
     * Days a leave or claim request may wait for the manager's verification before HR or a
     * director may approve it directly. Blank turns the shortcut off.
     */
    public function updateApprovalEscalation(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $days = $request->validate([
            'approval_escalation_days' => ['nullable', 'integer', 'between:1,60'],
        ])['approval_escalation_days'] ?? null;

        app(CurrentTenant::class)->get()->update(['approval_escalation_days' => $days]);

        AuditLog::record('Updated approval shortcut', $days ? 'After '.$days.' day'.($days === 1 ? '' : 's') : 'Off');

        return back()->with('ok', $days
            ? 'Final approvers can now approve a request the manager has not verified after '.$days.' day'.($days === 1 ? '' : 's').'.'
            : 'Approval shortcut turned off. Every request needs the manager to verify first.');
    }

    /**
     * Persist this company's feature overrides. Only tenant-scope keys are
     * accepted; platform-scope keys (e.g. platform.registration) are never
     * exposed here. A LOCKED key is rejected — the override would be a no-op
     * anyway since locked keys resolve to the platform value.
     */
    public function updateFeatures(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $tenant = app(CurrentTenant::class)->get();
        $features = app(FeatureManager::class);
        $submitted = (array) $request->input('features', []);

        $applied = 0;
        $rejected = [];

        foreach ($this->tenantFeatureKeys() as $key) {
            if (! array_key_exists($key, $submitted)) {
                // Unchecked bool modules/settings don't appear in the payload; fall
                // back to a falsy value so a toggle-off persists. Enum keys always
                // submit, so a missing enum simply means "not on this form".
                if ($this->isBoolKey($key) && $request->has('features_present')) {
                    $value = false;
                } else {
                    continue;
                }
            } else {
                $value = $submitted[$key];
            }

            // Never let a tenant override a locked feature.
            if ($features->platformLocked($key)) {
                $rejected[] = $key;

                continue;
            }

            $casted = $this->validateFeatureValue($key, $value);
            if ($casted === null && ! $this->isBoolKey($key)) {
                $rejected[] = $key;

                continue;
            }

            $features->setTenant($tenant, $key, $casted);
            $applied++;
        }

        AuditLog::record('Updated feature settings', $applied.' feature(s)');
        // Only the Features card (it sends features_present) is the "Enable modules" step.
        if ($request->has('features_present')) {
            CompanySetupProgress::tick('modules');
        }

        $msg = $applied.' feature setting'.($applied === 1 ? '' : 's').' saved.';
        if ($rejected !== []) {
            $msg .= ' Locked or invalid keys were ignored.';
        }

        return back()->with('ok', $msg);
    }

    /** Tenant-scope feature keys: every module + non-platform setting. */
    private function tenantFeatureKeys(): array
    {
        $keys = array_keys(Features::MODULES);
        foreach (Features::SETTINGS as $key => $meta) {
            // Claims settings are saved on Claims Settings only (ClaimController::updateSettings).
            if ($meta['scope'] === 'tenant' && ! str_starts_with($key, 'claims.')) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    private function isBoolKey(string $key): bool
    {
        if (isset(Features::MODULES[$key])) {
            return true;
        }

        return (Features::meta($key)['type'] ?? null) === 'bool';
    }

    /**
     * Validate + cast a submitted value against the registry. Returns the casted
     * value, or null when an enum value is not in its allowed options.
     */
    private function validateFeatureValue(string $key, mixed $value): mixed
    {
        $meta = Features::meta($key);

        if ($meta && ($meta['type'] ?? null) === 'enum') {
            return array_key_exists((string) $value, $meta['options']) ? (string) $value : null;
        }

        if ($meta && ($meta['type'] ?? null) === 'number') {
            if (! is_numeric($value)) {
                return null;
            }

            return max($meta['min'] ?? 0, min($meta['max'] ?? PHP_FLOAT_MAX, (float) $value));
        }

        // Modules + bool settings.
        return Features::asBool($value);
    }

    public function updateRole(Request $request, User $user): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $tenant = app(CurrentTenant::class)->get();
        abort_unless($user->tenants->contains('id', $tenant->id), 404);

        $role = $request->validate(['role' => ['required', 'in:'.implode(',', self::ASSIGNABLE_ROLES)]])['role'];
        if (! $this->mayAdministerPayRole($request, $user->roleIn($tenant), $role)) {
            return $this->refusePayRole($request);
        }

        // Promoting an employee to manager must also narrow their reach, or the role change
        // silently hands them company-wide sight of everyone's records. Only move the scope
        // when it is still the old role's default — an admin who deliberately picked a scope
        // keeps it, and their choice is not undone by an unrelated role edit.
        $pivot = $user->tenants->firstWhere('id', $tenant->id)->pivot;
        $updates = ['role' => $role];
        if (($pivot->data_scope ?? 'company') === Permissions::defaultScopeForRole($pivot->role)) {
            $updates['data_scope'] = Permissions::defaultScopeForRole($role);
        }

        $user->tenants()->updateExistingPivot($tenant->id, $updates);
        AuditLog::record('Changed role', $user->name.' → '.$role);

        $message = $user->name.' is now '.ucfirst($role).'.';

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'message' => $message])
            : back()->with('ok', $message);
    }

    /**
     * Set a member's data access scope (own/team/department/branch/company). Layered on
     * the role: the role decides WHAT a member can do, the scope decides WHICH records
     * they see. 'company' keeps full visibility (the default).
     */
    public function updateScope(Request $request, User $user): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $tenant = app(CurrentTenant::class)->get();
        abort_unless($user->tenants->contains('id', $tenant->id), 404);

        $scope = $request->validate(['data_scope' => ['required', Rule::in(Permissions::SCOPES)]])['data_scope'];
        // Narrowing an HR or director's scope would stop them running payroll (full scope).
        if (! $this->mayAdministerPayRole($request, $user->roleIn($tenant))) {
            return $this->refusePayRole($request);
        }

        $user->tenants()->updateExistingPivot($tenant->id, ['data_scope' => $scope]);
        AuditLog::record('Changed data scope', $user->name.' → '.$scope);

        $message = $user->name.' scope set to '.Permissions::SCOPE_LABELS[$scope].'.';

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'message' => $message])
            : back()->with('ok', $message);
    }

    /**
     * Set per-user permission overrides (inherit / grant / deny) for a member. An
     * override is only persisted when it differs from what the member's role already
     * grants — a redundant override is dropped so the record stays minimal.
     */
    public function updatePermissions(Request $request, User $user): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $tenant = app(CurrentTenant::class)->get();
        abort_unless($user->tenants->contains('id', $tenant->id), 404);

        if (! $this->mayAdministerPayRole($request, $user->roleIn($tenant))) {
            return $this->refusePayRole($request);
        }

        $submitted = (array) $request->input('perm', []);
        $rolePerms = Permissions::forRole($user->roleIn($tenant));

        // Only persist overrides for permissions that are actually enforced (AK-AUTHZ-04) —
        // a crafted POST for an unenforced key is ignored, never stored as a dead override.
        foreach (Permissions::overridable() as $perm) {
            $choice = $submitted[$perm] ?? 'inherit';
            $roleGrants = in_array($perm, $rolePerms, true);

            $base = UserPermission::where('tenant_id', $tenant->id)->where('user_id', $user->id)->where('permission', $perm);

            // Inherit, or an override that just restates the role, means "no override".
            if ($choice === 'inherit'
                || ($choice === 'grant' && $roleGrants)
                || ($choice === 'deny' && ! $roleGrants)) {
                $base->delete();

                continue;
            }

            UserPermission::updateOrCreate(
                ['tenant_id' => $tenant->id, 'user_id' => $user->id, 'permission' => $perm],
                ['granted' => $choice === 'grant'],
            );
        }

        AuditLog::record('Updated permission overrides', $user->name);

        $message = 'Permission overrides saved for '.$user->name.'.';

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'message' => $message])
            : back()->with('ok', $message);
    }

    // --- Branches -----------------------------------------------------------
    // Name + state only. Geofence/working-hours stay on the Attendance Setup
    // screen (AttendanceAdminController::updateBranch). tenant_id is auto-filled
    // and route-model binding is tenant-scoped via BelongsToTenant.

    private const LOCATION_TYPES = ['Headquarters', 'Branch', 'Office', 'Outlet', 'Project Site', 'Operational', 'Other'];

    public function storeBranch(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $this->validateBranch($request);
        $branch = Branch::create($data);
        AuditLog::record('Added branch', $branch->name);

        return back()->with('ok', $branch->name.' added.');
    }

    public function updateBranch(Request $request, Branch $branch): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($branch->tenant_id);

        $branch->update($this->validateBranch($request, $branch->id));
        AuditLog::record('Updated branch', $branch->name);

        return back()->with('ok', $branch->name.' updated.');
    }

    public function deleteBranch(Request $request, Branch $branch): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($branch->tenant_id);

        // Block deletion only while ACTIVE staff are assigned: employees.branch_id is
        // nullOnDelete so they'd null out safely, but silently unassigning live staff
        // is bad UX — make HR reassign first. Archived staff are intentionally NOT
        // counted: they're hidden from the directory (unreachable for reassignment) and
        // their branch_id nulls harmlessly on delete, so counting them would wedge the
        // branch permanently. petty_cash_floats.branch_id is cascadeOnDelete, so a
        // branch in use would silently wipe financial records — block that outright.
        if (Employee::active()->where('branch_id', $branch->id)->exists()) {
            return back()->with('error', $branch->name.' has active employees assigned. Reassign them first.');
        }
        if (PettyCashFloat::where('branch_id', $branch->id)->exists()) {
            return back()->with('error', $branch->name.' has petty cash records and cannot be deleted.');
        }

        $name = $branch->name;
        $branch->delete();
        AuditLog::record('Deleted branch', $name);

        return back()->with('ok', $name.' deleted.');
    }

    /** @return array<string,mixed> */
    private function validateBranch(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40', Rule::unique('branches', 'code')->where('tenant_id', app(CurrentTenant::class)->id())->ignore($ignoreId)],
            'type' => ['nullable', Rule::in(self::LOCATION_TYPES)],
            'address' => ['nullable', 'string', 'max:240'],
            'contact_number' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'status' => ['nullable', 'in:active,inactive'],
            'effective_date' => ['nullable', 'date'],
            // Geofence + working hours: a branch is defined in full here, map pin included.
            // The attendance clock reads these columns (see ScheduleResolver::officeSite).
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_m' => ['nullable', 'integer', 'between:20,5000'],
            'work_start' => ['nullable', 'date_format:H:i'],
            'work_end' => ['nullable', 'date_format:H:i'],
            'min_hours' => ['nullable', 'numeric', 'between:0,24'],
        ]);
    }

    /** Location types exposed to the branch form. */
    public function locationTypes(): array
    {
        return self::LOCATION_TYPES;
    }

    // --- Departments --------------------------------------------------------

    public function storeDepartment(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $department = Department::create($data);
        AuditLog::record('Added department', $department->name);

        return back()->with('ok', $department->name.' added.');
    }

    public function updateDepartment(Request $request, Department $department): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($department->tenant_id);

        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $department->update($data);
        // Position bands reference departments by FK, so the rename is reflected live.
        AuditLog::record('Updated department', $department->name);

        return back()->with('ok', $department->name.' updated.');
    }

    public function deleteDepartment(Request $request, Department $department): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($department->tenant_id);

        // employees.department_id is nullOnDelete, but silently unassigning active
        // staff is bad UX — block while the department is still in use. Archived staff
        // aren't counted: they're hidden from the directory (unreachable for
        // reassignment) and their department_id nulls harmlessly on delete, so counting
        // them would wedge the department permanently.
        if ($department->employees()->active()->exists()) {
            return back()->with('error', $department->name.' has active employees assigned. Reassign them first.');
        }

        $name = $department->name;
        $department->delete();
        AuditLog::record('Deleted department', $name);

        return back()->with('ok', $name.' deleted.');
    }

    // --- Staff levels (grades) -------------------------------------------------

    public function storeStaffLevel(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $level = StaffLevel::create($this->validateStaffLevel($request));
        AuditLog::record('Added staff level', $level->name);

        return back()->with('ok', $level->name.' added.');
    }

    public function updateStaffLevel(Request $request, StaffLevel $staffLevel): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($staffLevel->tenant_id);

        $staffLevel->update($this->validateStaffLevel($request, $staffLevel->id));
        // Position bands reference staff levels by FK, so the rename is reflected live.
        AuditLog::record('Updated staff level', $staffLevel->name);

        return back()->with('ok', $staffLevel->name.' updated.');
    }

    public function deleteStaffLevel(Request $request, StaffLevel $staffLevel): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($staffLevel->tenant_id);

        if ($staffLevel->employees()->exists()) {
            return back()->with('error', $staffLevel->name.' is assigned to staff. Reassign them first.');
        }

        $name = $staffLevel->name;
        $staffLevel->delete();
        AuditLog::record('Deleted staff level', $name);

        return back()->with('ok', $name.' deleted.');
    }

    /** @return array{name:string,code:?string,rank:?int} */
    private function validateStaffLevel(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('staff_levels', 'name')->where('tenant_id', app(CurrentTenant::class)->id())->ignore($ignoreId)],
            'code' => ['nullable', 'string', 'max:20'],
            'rank' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);
    }

    // --- Employment types ------------------------------------------------------

    public function storeEmploymentType(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $type = EmploymentType::create($this->validateEmploymentType($request));
        AuditLog::record('Added employment type', $type->name);

        return back()->with('ok', $type->name.' added.');
    }

    public function updateEmploymentType(Request $request, EmploymentType $employmentType): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($employmentType->tenant_id);

        $employmentType->update($this->validateEmploymentType($request, $employmentType->id));
        AuditLog::record('Updated employment type', $employmentType->name);

        return back()->with('ok', $employmentType->name.' updated.');
    }

    public function deleteEmploymentType(Request $request, EmploymentType $employmentType): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($employmentType->tenant_id);

        if ($employmentType->employees()->exists()) {
            return back()->with('error', $employmentType->name.' is assigned to staff. Reassign them first.');
        }

        $name = $employmentType->name;
        $employmentType->delete();
        AuditLog::record('Deleted employment type', $name);

        return back()->with('ok', $name.' deleted.');
    }

    /** @return array{name:string,code:?string,clock_exempt:bool} */
    private function validateEmploymentType(Request $request, ?int $ignoreId = null): array
    {
        return [
            ...$request->validate([
                'name' => ['required', 'string', 'max:80', Rule::unique('employment_types', 'name')->where('tenant_id', app(CurrentTenant::class)->id())->ignore($ignoreId)],
                'code' => ['nullable', 'string', 'max:20'],
                'clock_exempt' => ['nullable', 'boolean'],
            ]),
            // An unticked checkbox posts nothing, which has to mean "off", not "leave it".
            'clock_exempt' => $request->boolean('clock_exempt'),
        ];
    }

    /** The refusal for a pay-role change from outside PAY_ROLES: a message, not a dead end. */
    private function refusePayRole(Request $request): RedirectResponse|JsonResponse
    {
        return $request->expectsJson()
            ? response()->json(['ok' => false, 'message' => Permissions::PAY_ROLE_REFUSED], 403)
            : back()->with('error', Permissions::PAY_ROLE_REFUSED);
    }

    private function authorizeAdmin(Request $request): void
    {
        $this->authorizeTenantRole($request, self::ADMIN_ROLES);
    }

    /** Block any write against a row owned by a different tenant. */
    private function assertTenant(int $tenantId): void
    {
        abort_unless($tenantId === app(CurrentTenant::class)->id(), 403);
    }
}
