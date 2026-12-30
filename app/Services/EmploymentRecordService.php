<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeProgression;
use App\Services\Payroll\BackPay;
use App\Services\Payroll\LifecycleNotices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The one place employment state changes. Both the profile's Employment edit modal and the
 * Progression screen call these, so every path leaves the same append-only timeline row.
 */
final class EmploymentRecordService
{
    /**
     * Keys in the snapshot. Lookup names are stored as strings so a later rename of a
     * department or position never rewrites history.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Employee $e): array
    {
        $e->loadMissing(['department', 'branch', 'positionBand', 'reportsTo', 'employmentType']);

        return [
            'status' => $e->status,
            'department' => $e->department?->name,
            'division' => $e->division,
            'section' => $e->section,
            'position' => $e->positionBand?->title,
            'job_grade' => $e->job_grade,
            'category' => $e->category,
            'line' => $e->line,
            'branch' => $e->branch?->name,
            'reports_to' => $e->reportsTo ? ['id' => $e->reportsTo->id, 'name' => $e->reportsTo->name] : null,
            'employment_type' => $e->employmentType?->name,
            'probation_months' => $e->probation_months,
            'probation_days' => $e->probation_days,
            'basic_salary' => $e->salary === null ? null : (float) $e->salary,
            'pay_mode' => $e->pay_mode,
            'payment_term' => $e->payment_term,
            'payment_method' => $e->payment_method,
        ];
    }

    /** First row for a new (or backfilled) staff member; no diff, no status change. */
    public function hire(Employee $e, ?Employee $by = null): EmployeeProgression
    {
        return $this->record($e, 'hired', $e->joined_at?->toDateString() ?? now()->toDateString(), null, $by, null);
    }

    /** @param array<string, mixed> $fields */
    public function confirm(Employee $e, string $confirmedOn, array $fields, ?string $remark, ?Employee $by): EmployeeProgression
    {
        $this->assertStatus($e, ['probation'], 'Only staff on probation can be confirmed.');
        $this->assertOnOrAfterHire($e, $confirmedOn);

        return DB::transaction(function () use ($e, $confirmedOn, $fields, $remark, $by) {
            $previous = $this->snapshot($e);
            $e->fill($this->only($fields))->forceFill(['confirmed_at' => $confirmedOn, 'status' => 'active'])->save();
            $row = $this->record($e, 'confirmed', $confirmedOn, $remark, $by, $previous);
            BackPay::queue($e, (float) $previous['basic_salary'], (float) $e->salary, $confirmedOn);
            AuditLog::record('Confirmed employee', $e->name);

            return $row;
        });
    }

    /**
     * Null when nothing in the snapshot changed: no row, no audit entry. The exception is the
     * 'other' type, whose typed note ($updateTypeOther) is the update itself: it always saves.
     *
     * @param  array<string, mixed>  $fields
     */
    public function update(Employee $e, string $effectiveOn, array $fields, ?string $remark, ?Employee $by, ?string $updateType = null, ?string $updateTypeOther = null): ?EmployeeProgression
    {
        $this->assertStatus($e, ['active', 'probation', 'on_leave'], 'Resigned staff must be rehired before their record can change.');
        $this->assertOnOrAfterHire($e, $effectiveOn);

        return DB::transaction(function () use ($e, $effectiveOn, $fields, $remark, $by, $updateType, $updateTypeOther) {
            $previous = $this->snapshot($e);
            $e->fill($this->only($fields))->save();
            $e->unsetRelations();
            $isOther = $updateType === 'other';
            if (! $isOther && $this->diff($previous, $this->snapshot($e)) === []) {
                return null;
            }
            $extra = $updateType ? ['update_type' => $updateType] : [];
            if ($isOther) {
                $extra['update_type_other'] = (string) $updateTypeOther;
            }
            $row = $this->record($e, 'updated', $effectiveOn, $remark, $by, $previous, $extra);
            BackPay::queue($e, (float) $previous['basic_salary'], (float) $e->salary, $effectiveOn);
            AuditLog::record('Updated employment record', $isOther ? $e->name.' · Others: '.$updateTypeOther : $e->name);

            return $row;
        });
    }

    /**
     * Status stays as it is while the person serves notice; it only turns 'resigned' here when
     * the last working day is already behind us. Otherwise staff:archive-departed flips it the
     * day after the last working day.
     */
    public function resign(Employee $e, string $resignedOn, string $lastWorkingDay, string $reason, ?string $remark, ?Employee $by): EmployeeProgression
    {
        $this->assertStatus($e, ['active', 'probation', 'on_leave'], 'This person has already left.');
        if ($e->resigned_at !== null) {
            throw new EmploymentTransitionException('A resignation is already recorded for this person.');
        }
        $this->assertOnOrAfterHire($e, $resignedOn);
        if (CarbonImmutable::parse($lastWorkingDay)->lt(CarbonImmutable::parse($resignedOn))) {
            throw new EmploymentTransitionException('Last working day cannot be before the resignation date.');
        }

        return DB::transaction(function () use ($e, $resignedOn, $lastWorkingDay, $reason, $remark, $by) {
            $previous = $this->snapshot($e);
            $hasLeft = CarbonImmutable::parse($lastWorkingDay)->lt(CarbonImmutable::today());
            $e->forceFill(['resigned_at' => $resignedOn, 'last_working_day' => $lastWorkingDay, 'status' => $hasLeft ? 'resigned' : $e->status])->save();
            $row = $this->record($e, 'resigned', $resignedOn, $remark, $by, $previous, ['reason' => $reason, 'last_working_day' => $lastWorkingDay]);
            AuditLog::record('Recorded resignation', $e->name);

            return $row;
        });
    }

    /**
     * Undoes a resignation while the person is still serving notice. Their status never
     * changed, so only the leaving dates are cleared; the resigned row stays in the timeline
     * and a 'withdrawn' row follows it.
     */
    public function withdrawResignation(Employee $e, ?string $remark, ?Employee $by): EmployeeProgression
    {
        if ($e->resigned_at === null || $e->status === 'resigned' || $e->last_working_day?->lt(CarbonImmutable::today())) {
            throw new EmploymentTransitionException('Only a resignation still in its notice period can be withdrawn.');
        }

        return DB::transaction(function () use ($e, $remark, $by) {
            $previous = $this->snapshot($e);
            $e->forceFill(['resigned_at' => null, 'last_working_day' => null])->save();
            $row = $this->record($e, 'withdrawn', now()->toDateString(), $remark, $by, $previous);
            AuditLog::record('Withdrew resignation', $e->name);

            return $row;
        });
    }

    /**
     * Takes back a confirmation entered by mistake: confirmed_at cleared and an active person
     * back on probation (on_leave stays on_leave, probation stays probation: the date often
     * outlived a status switched back by hand). The Confirmed row stays in the Timeline, marked
     * taken back by the 'unconfirmed' row that follows it. Salary, back pay, payslips and the
     * other fields are never touched. A person on probation with no date but a standing
     * Confirmed row (the date was cleared outside the app) only gets that row marked taken back.
     */
    public function undoConfirmation(Employee $e, ?string $remark, ?Employee $by, ?string $nextStatus = null): EmployeeProgression
    {
        $this->assertStatus($e, ['active', 'probation', 'on_leave'], 'This person has already left.');
        if ($e->resigned_at !== null) {
            throw new EmploymentTransitionException('This person is leaving. Withdraw the resignation first.');
        }
        $oldRecord = $e->confirmed_at === null ? $this->oldConfirmationRecord($e) : null;
        if ($e->confirmed_at === null && $oldRecord === null) {
            throw new EmploymentTransitionException('This person has no confirmation to undo.');
        }

        return DB::transaction(function () use ($e, $remark, $by, $nextStatus, $oldRecord) {
            $was = $oldRecord ? CarbonImmutable::parse($oldRecord->effective_on)->toDateString() : $e->confirmed_at->toDateString();
            $previous = $this->snapshot($e);
            if (! $oldRecord) {
                $e->forceFill(['confirmed_at' => null, 'status' => $nextStatus ?? ($e->status === 'active' ? 'probation' : $e->status)])->save();
                AuditLog::change($e, 'confirmed_at', $was, null, $remark ?: null);
            }
            $row = $this->record($e, 'unconfirmed', now()->toDateString(), $remark, $by, $previous, ['confirmed_on' => $was]);
            AuditLog::record('Undid confirmation', $e->name.' · '.$was);

            return $row;
        });
    }

    /** True when the Confirmed row that still stands changed the basic salary (pay is never undone). */
    public function confirmationChangedPay(Employee $e): bool
    {
        return in_array('basic_salary', $this->standingConfirmation($e)->changed_fields ?? [], true);
    }

    /** The Confirmed row of the current employment that still stands, or null (imported staff, or taken back). */
    public function standingConfirmation(Employee $e): ?EmployeeProgression
    {
        $hire = $this->hireRow($e);
        $row = EmployeeProgression::where('employee_id', $e->id)->whereIn('type', ['confirmed', 'unconfirmed'])
            ->when($hire, fn ($q) => $q->where('id', '>', $hire->id))->orderByDesc('id')->first();

        return $row?->type === 'confirmed' ? $row : null;
    }

    /** A Confirmed row still standing for someone on probation with no confirmation date, or null. */
    public function oldConfirmationRecord(Employee $e): ?EmployeeProgression
    {
        return $e->status === 'probation' && $e->confirmed_at === null ? $this->standingConfirmation($e) : null;
    }

    /** @param array<string, mixed> $fields */
    public function rehire(Employee $e, string $hiredOn, array $fields, ?string $remark, ?Employee $by): EmployeeProgression
    {
        $this->assertStatus($e, ['resigned'], 'Only resigned staff can be rehired.');

        return DB::transaction(function () use ($e, $hiredOn, $fields, $remark, $by) {
            $previous = $this->snapshot($e);
            $e->fill($this->only($fields))->forceFill([
                'joined_at' => $hiredOn, 'resigned_at' => null, 'last_working_day' => null, 'confirmed_at' => null, 'status' => 'probation',
            ])->save();
            $row = $this->record($e, 'rehired', $hiredOn, $remark, $by, $previous);
            AuditLog::record('Rehired employee', $e->name);

            return $row;
        });
    }

    /**
     * Correct the joined date. Moves joined_at and the Hired/Rehired timeline row that set
     * it, so the Timeline and everything reading joined_at agree. The date may not fall
     * after a later Timeline record or the last working day. Throws before writing anything.
     *
     * Saved quietly so EmployeeLifecycleObserver does not reopen the hire notices: a
     * correction opens them only under LifecycleNotices::onJoinedDateCorrected's rule.
     */
    public function correctJoinedDate(Employee $e, string $joinedOn): void
    {
        $problem = $this->joinedDateProblem($e, $joinedOn);
        if ($problem !== null) {
            throw new EmploymentTransitionException($problem);
        }
        $hire = $this->hireRow($e);

        $was = $e->joined_at?->toDateString();
        $e->forceFill(['joined_at' => $joinedOn])->saveQuietly();
        $hire?->forceFill(['effective_on' => $joinedOn])->save();
        AuditLog::change($e, 'joined_at', $was, $joinedOn);
        app(LifecycleNotices::class)->onJoinedDateCorrected($e);
    }

    /**
     * The status a profile save or a staff import update may set. 'resigned' is set only by
     * Resign (or the leaver import) and is left only through Rehire: a resigned person keeps
     * it whatever is posted, and a current person cannot be made resigned without one.
     */
    public static function editableStatus(string $current, string $posted): string
    {
        if ($current === 'resigned') {
            return 'resigned';
        }

        return $posted === 'resigned' ? $current : $posted;
    }

    /** Earliest joined date accepted anywhere; older is a typo (year 0001, 1019 for 2019). */
    public const EARLIEST_JOINED_ON = '1950-01-01';

    /**
     * Why $joinedOn (Y-m-d) cannot be this person's joined date, or null when it can. The
     * one rule for the profile edit and the bulk Excel update. $confirmedOn is the new
     * confirmation date when that changes in the same save; its Confirmed row moves with it,
     * so that row is not counted as a later Timeline record.
     */
    public function joinedDateProblem(Employee $e, string $joinedOn, ?string $confirmedOn = null): ?string
    {
        $show = fn (string $date) => CarbonImmutable::parse($date)->format('d M Y');
        $hire = $this->hireRow($e);
        $nextRecord = $hire ? EmployeeProgression::where('employee_id', $e->id)->where('id', '>', $hire->id)
            ->when($confirmedOn !== null, fn ($q) => $q->where('type', '!=', 'confirmed'))
            // A taken-back confirmation and its undo row do not hold the joined date back.
            ->whereNotIn('id', EmployeeProgression::takenBackIds($e->id))->where('type', '!=', 'unconfirmed')
            ->min('effective_on') : null;
        $confirmedOn ??= $e->confirmed_at?->toDateString();
        $nextRecord = $nextRecord === null ? null : CarbonImmutable::parse($nextRecord)->toDateString();

        $ms = app()->isLocale('ms');

        return match (true) {
            $joinedOn > now()->toDateString() => $ms ? 'Tarikh mula kerja tidak boleh pada masa hadapan.' : 'Joined date cannot be in the future.',
            $joinedOn < self::EARLIEST_JOINED_ON => ($ms ? 'Tarikh mula kerja tidak boleh sebelum ' : 'Joined date cannot be before ').$show(self::EARLIEST_JOINED_ON).'.',
            $e->date_of_birth && $joinedOn < $e->date_of_birth->toDateString() => ($ms ? 'Tarikh mula kerja tidak boleh sebelum tarikh lahir (' : 'Joined date cannot be before the date of birth (').$show($e->date_of_birth->toDateString()).').',
            // Checked without a Hired row too: seeded, older and imported staff often have none.
            $e->resigned_at && $joinedOn > $e->resigned_at->toDateString() => ($ms ? 'Tarikh mula kerja tidak boleh selepas tarikh letak jawatan (' : 'Joined date cannot be after the resignation date (').$show($e->resigned_at->toDateString()).').',
            $e->last_working_day && $joinedOn > $e->last_working_day->toDateString() => ($ms ? 'Tarikh mula kerja tidak boleh selepas hari terakhir bekerja (' : 'Joined date cannot be after the last working day (').$show($e->last_working_day->toDateString()).').',
            $nextRecord !== null && $joinedOn > $nextRecord => ($ms ? 'Tarikh mula kerja tidak boleh selepas rekod Garis Masa yang kemudian (' : 'Joined date cannot be after a later Timeline record (').$show($nextRecord).').',
            // Checked without a Confirmed row too: a confirmation entered before the Timeline existed has none.
            $confirmedOn !== null && $joinedOn > $confirmedOn => ($ms ? 'Tarikh mula kerja tidak boleh selepas tarikh pengesahan (' : 'Joined date cannot be after the confirmation date (').$show($confirmedOn).').',
            default => null,
        };
    }

    /**
     * Enter or correct the confirmation date of staff who are no longer on probation (often
     * imported as active, with no Confirmed row). Only confirmed_at and the Timeline move:
     * status, salary and every other field stay as they are. The latest Confirmed row of the
     * current employment moves with it; without one, a Confirmed row is added. Throws before
     * writing anything. $joinedOn is the joined date it is checked against when that changes
     * in the same save: the caller writes the confirmation first, then the joined date.
     */
    public function correctConfirmationDate(Employee $e, string $confirmedOn, ?Employee $by = null, ?string $joinedOn = null): void
    {
        $problem = $this->confirmationDateProblem($e, $confirmedOn, $joinedOn);
        if ($problem !== null) {
            throw new EmploymentTransitionException($problem);
        }

        DB::transaction(function () use ($e, $confirmedOn, $by) {
            $was = $e->confirmed_at?->toDateString();
            // Only a row after the current hire that was not taken back: a rehire's earlier employment and an undone confirmation keep their own date.
            $row = $this->standingConfirmation($e);
            $e->forceFill(['confirmed_at' => $confirmedOn])->save();
            $row
                ? $row->forceFill(['effective_on' => $confirmedOn])->save()
                : $this->record($e, 'confirmed', $confirmedOn, app()->isLocale('ms') ? 'Tarikh pengesahan direkodkan pada profil.' : 'Confirmation date recorded on the profile.', $by, null);
            AuditLog::change($e, 'confirmed_at', $was, $confirmedOn);
        });
    }

    /**
     * Why $confirmedOn (Y-m-d) cannot be this person's confirmation date, or null when it can.
     * The one rule for the profile edit and the bulk Excel update. A future date is allowed,
     * as Progression > Confirmation allows it. $joinedOn is the joined date it is checked
     * against when that changes in the same save.
     */
    public function confirmationDateProblem(Employee $e, string $confirmedOn, ?string $joinedOn = null): ?string
    {
        $show = fn (string $date) => CarbonImmutable::parse($date)->format('d M Y');
        $joinedOn ??= $e->joined_at?->toDateString();
        $leftOn = ($e->last_working_day ?? $e->resigned_at)?->toDateString();
        $ms = app()->isLocale('ms');

        return match (true) {
            $e->status === 'probation' => $ms ? 'Staf ini masih dalam percubaan. Sahkan mereka melalui Kemajuan Kerjaya > Pengesahan.' : 'This person is still on probation. Confirm them through Progression > Confirmation.',
            $confirmedOn < self::EARLIEST_JOINED_ON => ($ms ? 'Tarikh pengesahan tidak boleh sebelum ' : 'Confirmation date cannot be before ').$show(self::EARLIEST_JOINED_ON).'.',
            $joinedOn !== null && $confirmedOn < $joinedOn => ($ms ? 'Tarikh pengesahan tidak boleh sebelum tarikh mula kerja (' : 'Confirmation date cannot be before the joined date (').$show($joinedOn).').',
            $leftOn !== null && $confirmedOn > $leftOn => ($ms ? 'Tarikh pengesahan tidak boleh selepas tarikh berhenti (' : 'Confirmation date cannot be after the leaving date (').$show($leftOn).').',
            default => null,
        };
    }

    /** The Hired or Rehired row that set the current joined date. */
    private function hireRow(Employee $e): ?EmployeeProgression
    {
        return EmployeeProgression::where('employee_id', $e->id)->whereIn('type', ['hired', 'rehired'])->orderByDesc('id')->first();
    }

    /**
     * Snapshot keys whose value differs. Loose comparison on purpose: 5000 and 5000.0 are
     * the same salary.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    public function diff(array $before, array $after): array
    {
        return array_keys(array_filter($after, fn ($v, $k) => ($before[$k] ?? null) != $v, ARRAY_FILTER_USE_BOTH));
    }

    /** Snapshot extras that are bookkeeping, never a changed field. */
    private const UNSHOWN_KEYS = ['update_type', 'update_type_other', 'confirmed_on'];

    /** Worksy's Update Type list on a progression update. */
    public const UPDATE_TYPES = ['increment' => ['Increment', 'Kenaikan'], 'promotion' => ['Promotion', 'Kenaikan Pangkat'], 'role_transfer' => ['Role Transfer', 'Pertukaran Peranan'], 'salary_adjustment' => ['Salary Adjustment', 'Pelarasan Gaji'], 'other' => ['Others (please specify)', 'Lain-lain (nyatakan)']];

    /** Longest note for the 'other' update type. */
    public const UPDATE_TYPE_OTHER_MAX = 150;

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $extra
     */
    private function record(Employee $e, string $type, string $on, ?string $remark, ?Employee $by, ?array $previous, array $extra = []): EmployeeProgression
    {
        $e->unsetRelations();
        $snapshot = $this->snapshot($e) + $extra;

        return EmployeeProgression::create([
            'tenant_id' => $e->tenant_id,
            'employee_id' => $e->id,
            'type' => $type,
            'effective_on' => $on,
            'snapshot' => $snapshot,
            'changed_fields' => $previous === null ? [] : array_values(array_diff($this->diff($previous, $snapshot), self::UNSHOWN_KEYS)),
            'remark' => $remark ?: null,
            'recorded_by_employee_id' => $by?->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function only(array $fields): array
    {
        return array_intersect_key($fields, array_flip(Employee::EMPLOYMENT_FIELDS));
    }

    /** @param list<string> $allowed */
    private function assertStatus(Employee $e, array $allowed, string $message): void
    {
        if (! in_array($e->status, $allowed, true)) {
            throw new EmploymentTransitionException($message);
        }
    }

    private function assertOnOrAfterHire(Employee $e, string $date): void
    {
        if ($e->joined_at && CarbonImmutable::parse($date)->lt($e->joined_at)) {
            throw new EmploymentTransitionException('Date cannot be before the hire date ('.$e->joined_at->format('d M Y').').');
        }
    }
}
