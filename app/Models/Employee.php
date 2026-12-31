<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\PersonName;
use App\Support\Tone;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * `date_of_birth` and `joined_at` have a `date` cast, and `archived_at` a `datetime`
 * cast, so they read back as Carbon instances. Without this, static analysis takes the
 * raw column type and reports ->format() or ->gt() as a call on a string.
 *
 * `position`, `workload`, `workload_label` and `display_name` are accessors, not columns.
 *
 * `cover_path` holds one of two shapes: a file path on the `public` disk
 * (`covers/{id}/…`), or the literal `preset:<key>` naming a gradient in
 * `config('amanahku.wallpaper_presets')`. Use `coverBackground()` /
 * `coverIsFile()` / `coverIsDark()` rather than reading the column directly.
 * `cover_luminance` (0..1) is sampled from an uploaded file at upload time.
 *
 * @property Carbon|null $date_of_birth
 * @property Carbon|null $joined_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $resigned_at
 * @property Carbon|null $last_working_day
 * @property Carbon|null $archived_at
 * @property string $name
 * @property-read string $display_name
 * @property-read User|null $user
 * @property-read string|null $position
 * @property-read string $workload
 * @property-read string $workload_label
 */
class Employee extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    // The assigned Position band is the single source of truth for a person's job
    // title — always loaded so the `position` accessor below never lazy-loads.
    protected $with = ['positionBand'];

    /** Anyone added without a staff number gets the company's next one (see nextStaffId). */
    protected static function booted(): void
    {
        static::creating(function (Employee $employee) {
            if (blank($employee->staff_id)) {
                $employee->staff_id = self::nextStaffId((int) $employee->tenant_id);
            }
        });

        // The login account carries its own copy of the name; keep it in step.
        static::updated(function (Employee $employee) {
            if ($employee->wasChanged('name') && $employee->user_id) {
                User::whereKey($employee->user_id)->update(['name' => $employee->name]);
            }
        });
    }

    /** Stored with every word capitalised (see PersonName), however it was typed. */
    protected function name(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : PersonName::format($value));
    }

    /**
     * The next staff number in Worksy's format: letters then five digits (UR00023).
     * The letters come from the company's existing numbers, or its initials when it has
     * none yet. The digits are the LOWEST number nobody uses, so a number HR typed in by
     * hand further up the range is stepped over, never followed. Archived staff keep their
     * numbers, so a leaver's number is never handed out again.
     */
    public static function nextStaffId(int $tenantId): string
    {
        $existing = self::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNotNull('staff_id')->pluck('staff_id')
            ->map(fn (string $id) => preg_match('/^([A-Z]+)(\d+)$/', $id, $m) ? ['prefix' => $m[1], 'number' => (int) $m[2]] : null)->filter();
        $prefix = $existing->countBy('prefix')->sortDesc()->keys()->first()
            ?? strtoupper((string) Tenant::whereKey($tenantId)->value('initials'));
        $used = $existing->where('prefix', $prefix)->pluck('number')->flip();

        // ponytail: two people adding staff in the same instant can both get the same number
        // (uniqueness is only checked on the form, before this runs). Lock the tenant row if it bites.
        $next = 1;
        while ($used->has($next)) {
            $next++;
        }

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Job title — always derived from the assigned Position band, never the legacy
     * free-text column. Null when no band is assigned, so stale seed data never shows.
     */
    protected function position(): Attribute
    {
        return Attribute::make(get: fn () => $this->positionBand?->title);
    }

    /**
     * The one name format the whole app shows: the nickname people actually say ("Hakime"),
     * falling back to the full legal name when nobody has recorded one. The legal name stays
     * in `name` for documents and payroll. A nickname typed in lower case ("hakime") is
     * capitalised here so lists never show it mid-sentence style.
     */
    protected function displayName(): Attribute
    {
        return Attribute::make(
            get: fn () => blank($this->nickname) ? $this->name : Str::ucfirst($this->nickname),
        );
    }

    /**
     * Live workload tiers, driven by a person's OPEN (not-done) work-item count — never a stored
     * column. The `workload` / `workloadLabel` accessors below are the single source of truth;
     * the same-named DB columns are legacy seed data and are no longer read anywhere.
     */
    public const WORKLOAD_BUSY_FROM = 4;

    public const WORKLOAD_OVERLOADED_FROM = 7;

    /**
     * [colour, label] for a given open work-item count. On-leave staff read as grey regardless of
     * load — they carry no active work today. Shared by the accessors and by WorkforceInsights so
     * the dashboard, directory tiles, workload screen and recs can never disagree.
     *
     * @return array{0: string, 1: string}
     */
    public static function workloadFor(int $openItems, bool $onLeave): array
    {
        return match (true) {
            $onLeave => ['grey', 'On leave'],
            $openItems >= self::WORKLOAD_OVERLOADED_FROM => ['red', 'Overloaded'],
            $openItems >= self::WORKLOAD_BUSY_FROM => ['amber', 'Near capacity'],
            default => ['green', 'Healthy'],
        };
    }

    /**
     * This person's open (status != done) work-item count. Prefers an eager `open_items_count`
     * (add `withCount(['workItems as open_items_count' => fn ($q) => $q->where('status', '!=',
     * 'done')])` when listing many staff) to avoid an N+1, then a loaded relation, and only falls
     * back to a COUNT query as a last resort.
     */
    public function openWorkItemCount(): int
    {
        if (array_key_exists('open_items_count', $this->attributes)) {
            return (int) $this->attributes['open_items_count'];
        }

        if ($this->relationLoaded('workItems')) {
            return $this->workItems->where('status', '!=', 'done')->count();
        }

        return $this->workItems()->where('status', '!=', 'done')->count();
    }

    /** Live workload colour (green/amber/red/grey). Overrides the legacy `workload` column. */
    protected function workload(): Attribute
    {
        return Attribute::make(
            get: fn () => self::workloadFor($this->openWorkItemCount(), $this->status === 'on_leave')[0],
        );
    }

    /** Live workload label. Overrides the legacy `workload_label` column. */
    protected function workloadLabel(): Attribute
    {
        return Attribute::make(
            get: fn () => self::workloadFor($this->openWorkItemCount(), $this->status === 'on_leave')[1],
        );
    }

    protected function casts(): array
    {
        return [
            'joined_at' => 'date',
            'confirmed_at' => 'date',
            'resigned_at' => 'date',
            'last_working_day' => 'date',
            'date_of_birth' => 'date',
            'passport_expiry' => 'date',
            'benefit_start_at' => 'date',
            'permit_expiry' => 'date',
            // Personal identity captured by the first-login wizard; encrypted at rest
            // like salary_structures.nric (migration 2026_06_24_000022).
            'nric' => 'encrypted',
            'skills' => 'array',
            'interests' => 'array',
            'personality' => 'array',
            'leave_balance' => 'float',
            'salary' => 'decimal:2',
            'hybrid_office_days' => 'array',
            'archived_at' => 'datetime',
            'birthday_private' => 'boolean',
            'payroll_only' => 'boolean',
        ];
    }

    /**
     * Active (not archived) staff only. Apply to directory listings, headcount
     * counts, payroll payee generation and assignment/recipient pickers — anywhere
     * the user is choosing or counting CURRENT staff. Historical references (a
     * payslip's, claim's or attendance record's owner) deliberately do NOT use this,
     * so archived people still resolve their name everywhere they are referenced.
     *
     * Status 'resigned' counts as gone too: it is only set once the last working day has
     * passed, but a leaver without an offboarding case (bulk import, a backdated resignation)
     * is never archived, and used to linger in the org chart, directory and pickers.
     * Staff still serving notice keep their old status, so they stay listed.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at')->where('status', '!=', 'resigned');
    }

    /**
     * Departed staff only, the exact inverse of scopeActive(): archived, or resigned but not
     * yet archived. Backs the directory's HR/management "Archived" view, where archived
     * people can be restored and resigned-but-unarchived ones can be archived.
     */
    public function scopeArchived(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNotNull('archived_at')->orWhere('status', 'resigned'));
    }

    /**
     * Staff who show up in attendance, timesheets and reports: everyone except those HR
     * marked "payroll only". Payroll deliberately does NOT use this, so they are still paid.
     * Chain it after active() on attendance/timesheet/report rosters, never on payroll.
     */
    public function scopeAttendanceTracked(Builder $query): Builder
    {
        return $query->where('payroll_only', false);
    }

    /**
     * The directory roster for a viewer: HR (and director) see everyone, anyone else
     * does not see payroll-only staff.
     */
    public function scopeListedFor(Builder $query, bool $seesPayrollOnly): Builder
    {
        return $seesPayrollOnly ? $query : $this->scopeAttendanceTracked($query);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Has this person left the company? Archived, marked resigned, or resigned and past their
     * last working day. A last working day alone does not count: the staff import can store one
     * on someone still active (as staff:archive-departed also requires resigned_at). Someone
     * still serving notice (last day today or later) has not left, and a withdrawal or rehire
     * clears the dates and status, so they have not either. This is the one rule
     * the leaver payslip-only access (EnsureNotArchived, ApiTenant, the payslip email) reads.
     */
    public function hasLeft(): bool
    {
        return $this->isArchived()
            || $this->status === 'resigned'
            || ($this->resigned_at !== null && $this->last_working_day !== null && $this->last_working_day->lt(today()));
    }

    /**
     * Staff expected to clock in: everyone except those on a clock-exempt employment
     * type (Freelance) and payroll-only staff. Staff with no employment type set still
     * have to clock.
     */
    public function scopeClockRequired(Builder $query): Builder
    {
        return $this->scopeAttendanceTracked($query)->whereDoesntHave('employmentType', fn (Builder $type) => $type->where('clock_exempt', true));
    }

    /** The per-row twin of scopeClockRequired(). */
    public function mustClock(): bool
    {
        return ! $this->payroll_only && ! $this->employmentType?->clock_exempt;
    }

    /**
     * PERKESO contribution category as of $asOf: 2 if the employee is 60 or older
     * (SOCSO Employment-Injury only, no EIS), otherwise 1. Defaults to 1 when DOB is
     * unknown — the payroll run flags missing DOBs separately so this is never silent.
     */
    public function statutoryCategory(?CarbonInterface $asOf = null): int
    {
        if ($this->date_of_birth === null) {
            return 1;
        }

        $asOf ??= now();

        return $this->date_of_birth->diffInYears($asOf) >= 60 ? 2 : 1;
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function staffLevel(): BelongsTo
    {
        return $this->belongsTo(StaffLevel::class);
    }

    public function employmentType(): BelongsTo
    {
        return $this->belongsTo(EmploymentType::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Client site for resident engineers (work_arrangement = client). */
    /** Client sites this person may clock in at (geofence allow-list). Empty = any configured site. */
    public function allowedWorkSites(): BelongsToMany
    {
        return $this->belongsToMany(WorkSite::class, 'employee_work_site')->withPivot('tenant_id')->withTimestamps();
    }

    public function workSite(): BelongsTo
    {
        return $this->belongsTo(WorkSite::class);
    }

    public function reportsTo(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reports_to_id');
    }

    /**
     * Additional (dotted-line) managers on top of the primary reports_to link. Any of
     * them may verify this person's leave/claim/overtime requests ("either manager
     * verifies"). Display-only in the tree, which still nests under reports_to_id.
     */
    public function additionalManagers(): BelongsToMany
    {
        // Archived managers are excluded everywhere this relation is read (verifierIds,
        // verifiers, org-chart display, DataScope) so a detached person is never a live
        // verifier or a rendered "also reports to". The pivot row survives for restore.
        return $this->belongsToMany(Employee::class, 'employee_manager', 'employee_id', 'manager_id')
            ->whereNull('employees.archived_at');
    }

    /**
     * Every id that may verify this person's requests: the primary superior plus any
     * additional managers, de-duplicated and null-free. The single source of truth for
     * "who is a manager of this requester", used by both the guard and the queue.
     *
     * @return list<int>
     */
    public function verifierIds(): array
    {
        $ids = collect([$this->reports_to_id])
            ->merge($this->additionalManagers->modelKeys())
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        // Drop any archived manager — an archived primary superior (reports_to_id still set
        // but the person offboarded) must never be a live verify target. additionalManagers
        // is already active-scoped; this also filters the primary link.
        return Employee::active()->whereKey($ids->all())->pluck('id')->all();
    }

    /**
     * The manager Employee records (primary + additional) to notify when a request needs
     * verification. Deduplicated by id so a person listed twice is pinged once.
     *
     * @return Collection<int, Employee>
     */
    public function verifiers(): Collection
    {
        return collect([$this->reportsTo])
            ->merge($this->additionalManagers)
            ->filter(fn ($m) => $m && ! $m->isArchived())
            ->unique('id')
            ->values();
    }

    /** Login account, when this directory record has been provisioned one. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Position (rank band) that drives this employee's timesheet costing rate.
     * Named positionBand(), not position(), so it never shadows the free-text
     * `position` job-title attribute on magic property access.
     */
    /** @return BelongsTo<Position, $this> */
    public function positionBand(): BelongsTo
    {
        // Explicit FK: the relation is named positionBand (to avoid shadowing the
        // `position` job-title attribute), so Eloquent would otherwise infer
        // `position_band_id` instead of the real `position_id` column.
        return $this->belongsTo(Position::class, 'position_id');
    }

    /** @return HasMany<WorkItem, $this> */
    public function workItems(): HasMany
    {
        return $this->hasMany(WorkItem::class);
    }

    /** @return HasMany<AttendanceRecord, $this> */
    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    /**
     * This year's balances, plus HR-granted quota (Replacement), which has no year. Earlier
     * and later years live in their own rows (see App\Services\LeaveLedger). A type that
     * spends another type's balance (Emergency off Annual) holds none of its own, so a
     * stray row of one is never shown or counted.
     *
     * @return HasMany<LeaveBalance, $this>
     */
    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class)
            ->where(fn ($q) => $q->where('leave_balances.year', now()->year)->orWhereNull('leave_balances.year'))
            ->where('leave_balances.opted_out', false)
            ->whereHas('leaveType', fn ($t) => $t->whereNull('deducts_from_leave_type_id'));
    }

    /**
     * Every balance row of every year and type, for the ledger's own bookkeeping.
     *
     * @return HasMany<LeaveBalance, $this>
     */
    public function allLeaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class);
    }

    /**
     * Headline "leave balance" = the Annual leave balance only. The profile and dashboard
     * cards used to sum every type (Annual + Medical + Hospitalization…), which conflates
     * paid annual leave with medical/statutory entitlements into one misleading number.
     */
    public function annualLeaveBalance(): float
    {
        return (float) ($this->annualLeaveRow()?->balance ?? 0);
    }

    /**
     * The person's Annual leave row. Found the way the leave report finds it: the type
     * other types draw down (Emergency spends it), then any type whose name starts with
     * "Annual". An exact-name match missed tenants whose type is called "Annual Leave",
     * so their profile card always read 0.
     */
    /** @param  Collection<int, LeaveBalance>|null  $rows  another year's rows (a payslip's); this year's by default */
    public function annualLeaveRow(?Collection $rows = null): ?LeaveBalance
    {
        $rows ??= $this->leaveBalances;
        $drawnDown = LeaveType::whereNotNull('deducts_from_leave_type_id')
            ->pluck('deducts_from_leave_type_id');

        return $rows->first(fn (LeaveBalance $b) => $drawnDown->contains($b->leave_type_id))
            ?? $rows->first(fn (LeaveBalance $b) => $b->leaveType
                && str_starts_with(mb_strtolower($b->leaveType->name), 'annual'));
    }

    /**
     * The balances as kept for $year (and the yearless granted quota), the same rows
     * leaveBalances() gives for this year. A payslip reads the year of its own period.
     *
     * @return Collection<int, LeaveBalance>
     */
    public function leaveBalancesFor(int $year): Collection
    {
        return $this->hasMany(LeaveBalance::class)->with('leaveType')
            ->where(fn ($q) => $q->where('leave_balances.year', $year)->orWhereNull('leave_balances.year'))
            ->where('leave_balances.opted_out', false)
            ->whereHas('leaveType', fn ($t) => $t->whereNull('deducts_from_leave_type_id'))
            ->get();
    }

    /** @return HasMany<LeaveRequest, $this> */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /** @return HasMany<LeaveGrant, $this> */
    public function leaveGrants(): HasMany
    {
        return $this->hasMany(LeaveGrant::class);
    }

    public function kpiItems(): HasMany
    {
        return $this->hasMany(KpiItem::class);
    }

    /** Employment columns that the Timeline snapshots and the Progression forms edit. */
    public const EMPLOYMENT_FIELDS = [
        'department_id', 'branch_id', 'position_id', 'staff_level_id', 'position', 'level', 'reports_to_id', 'employment_type_id',
        'division', 'section', 'job_grade', 'category', 'line',
        'probation_months', 'probation_days', 'resign_notice_months', 'resign_notice_days',
        'short_notice_months', 'short_notice_days',
        'salary', 'pay_mode', 'payment_term', 'payment_method', 'employment_remark',
    ];

    /** Work tab columns written by WorkRecordController. */
    public const WORK_FIELDS = ['attendance_id', 'work_phone', 'benefit_start_at', 'work_site_id'];

    /** Personal tab fields the person may edit on their own record. */
    public const PERSONAL_FIELDS = [
        'first_name', 'last_name', 'full_name_ic', 'nickname', 'religion', 'date_of_birth', 'gender', 'marital_status', 'race', 'nationality', 'blood_type',
        'phone', 'personal_email', 'address', 'address_2', 'city', 'state', 'postcode', 'country',
        'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship',
    ];

    /** HR/management only: identity documents. */
    public const IDENTITY_FIELDS = ['nric', 'passport_no', 'passport_expiry', 'permit_no', 'permit_expiry'];

    /** Family tab rows (parents, spouse, children, dependents). */
    public function familyMembers(): HasMany
    {
        return $this->hasMany(EmployeeFamilyMember::class)->orderBy('relation')->orderBy('date_of_birth');
    }

    /** Experience tab rows. */
    public function workHistories(): HasMany
    {
        return $this->hasMany(EmployeeWorkHistory::class)->orderByDesc('joined_on');
    }

    public function educations(): HasMany
    {
        return $this->hasMany(EmployeeEducation::class)->orderByDesc('to_year');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(EmployeeCertificate::class)->orderByDesc('awarded_on');
    }

    public function awards(): HasMany
    {
        return $this->hasMany(EmployeeAward::class)->orderByDesc('year');
    }

    public function languages(): HasMany
    {
        return $this->hasMany(EmployeeLanguage::class)->orderBy('language');
    }

    /** Employment history, newest first (append-only, see EmployeeProgression). */
    public function progressions(): HasMany
    {
        return $this->hasMany(EmployeeProgression::class)->orderByDesc('effective_on')->orderByDesc('id');
    }

    public function profileTestResult(): HasOne
    {
        return $this->hasOne(ProfileTestResult::class);
    }

    /** Uploaded documents (contracts, certificates, IDs) owned by this employee. */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    /** @return HasMany<Claim, $this> */
    public function claims(): HasMany
    {
        return $this->hasMany(Claim::class);
    }

    /**
     * Why a medical claim for this person is refused, as [en, ms], or null when it may go ahead.
     * Probation: none. Confirmed: only receipts dated on or after confirmed_at. Not on probation
     * with no confirmed_at and no confirmed probation review (older or imported records): allowed. The yearly cap and
     * Claim::medicalLastDate() are checked apart. A null $receiptDate asks about medical as a
     * whole; $short gives the note a verifier or approver sees.
     *
     * @return array{en: string, ms: string}|null
     */
    public function medicalClaimRefusal(?string $receiptDate = null, bool $short = false): ?array
    {
        if ($this->status === 'probation') {
            return $short
                ? ['en' => 'On probation', 'ms' => 'Dalam tempoh percubaan']
                : ['en' => 'Medical claims open after your confirmation.', 'ms' => 'Tuntutan perubatan dibuka selepas anda disahkan dalam jawatan.'];
        }

        $confirmedOn = $this->medicalConfirmedOn();
        if ($receiptDate === null || $confirmedOn === null || Carbon::parse($receiptDate)->toDateString() >= $confirmedOn) {
            return null;
        }

        $on = Carbon::parse($confirmedOn)->format('d/m/Y');

        return $short
            ? ['en' => 'Receipt dated before confirmation on '.$on, 'ms' => 'Resit bertarikh sebelum pengesahan pada '.$on]
            : ['en' => 'Medical claims are only for receipts dated from your confirmation on '.$on.'.', 'ms' => 'Tuntutan perubatan hanya untuk resit bertarikh mulai pengesahan anda pada '.$on.'.'];
    }

    /**
     * The confirmation date (Y-m-d) medical receipts count from, or null when none is known.
     * Probation-screen confirmations made before 30 Dec 2026 left confirmed_at empty, so their decision date stands in.
     */
    public function medicalConfirmedOn(): ?string
    {
        $decided = $this->confirmed_at === null
            ? ProbationReview::where('tenant_id', $this->tenant_id)->where('employee_id', $this->id)->where('status', 'confirmed')->latest('decided_at')->value('decided_at')
            : null;

        return ($this->confirmed_at ?? ($decided ? Carbon::parse($decided) : null))?->toDateString();
    }

    /**
     * Medical claims used up in a calendar year against the yearly cap: every medical
     * claim here that was not rejected or cancelled, plus what the old payroll system
     * already paid before this app took over (the take-on row's medical_claimed).
     */
    public function medicalClaimedIn(int $year): float
    {
        $here = (float) $this->claims()
            ->where('type', 'medical')
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereYear('date', $year)
            ->sum('amount');
        // Summed over the year's opening rows: only the take-on screen fills it in, but a row
        // shared with a TP3 before the two were split may still carry it.
        $takeOn = (float) PayrollOpeningFigure::where('tenant_id', $this->tenant_id)
            ->where('employee_id', $this->id)->where('year', $year)->sum('medical_claimed');

        return round($here + $takeOn, 2);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    public function trainingRecords(): HasMany
    {
        return $this->hasMany(TrainingRecord::class);
    }

    public function performanceReviews(): HasMany
    {
        return $this->hasMany(PerformanceReview::class);
    }

    public function achievements(): HasMany
    {
        return $this->hasMany(Achievement::class);
    }

    /** @return HasOne<SalaryStructure, $this> */
    public function salaryStructure(): HasOne
    {
        return $this->hasOne(SalaryStructure::class);
    }

    /** @return HasMany<Payslip, $this> */
    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class);
    }

    /** CSS background-image for the profile cover, or null when there is none. */
    public function coverBackground(): ?string
    {
        if (! $this->cover_path) {
            return null;
        }
        if (str_starts_with($this->cover_path, 'preset:')) {
            return config('amanahku.wallpaper_presets.'.substr($this->cover_path, 7));
        }

        return "url('".Storage::disk('public')->url($this->cover_path)."')";
    }

    /** True when cover_path names a preset, not a stored file. */
    public function coverIsFile(): bool
    {
        return (bool) $this->cover_path && ! str_starts_with($this->cover_path, 'preset:');
    }

    /** True when the cover reads as dark, so the title over it goes white. */
    public function coverIsDark(): bool
    {
        if (! $this->cover_path) {
            return false;
        }
        $lum = $this->coverIsFile()
            ? ($this->cover_luminance === null ? null : (float) $this->cover_luminance)
            : Tone::ofCss((string) $this->coverBackground());

        return Tone::isDark($lum);
    }
}
