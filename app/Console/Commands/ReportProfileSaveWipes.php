<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeProgression;
use App\Models\Tenant;
use App\Services\EmploymentRecordService;
use Illuminate\Console\Command;

/**
 * Read-only: lists staff whose department, branch, position band, employment type, manager
 * or salary was probably cleared by the profile Edit modal save (from 9a79249e, 15 Sep 2026,
 * until the fix). That save sent none of those fields and EmployeeController::update read
 * the absence as "clear it", leaving an "updated" Timeline row whose snapshot has the field
 * empty, next to an "Updated employee" audit row. Writes nothing.
 *
 * Evidence: the Timeline row (what was cleared, when, by whom) and the Timeline row before
 * it (last known value). The audit row only tells a profile save apart from an intentional
 * clear on the Employment tab, which writes no "Updated employee" row.
 */
class ReportProfileSaveWipes extends Command
{
    protected $signature = 'staff:report-profile-save-wipes {--tenant= : Company slug (default: every company)}
        {--show-salary : Print salary amounts (hidden by default, the output may be passed on)}';

    protected $description = 'Read-only: list staff whose employment fields were probably cleared by a profile save, with the last known value.';

    /** Snapshot keys the profile save could clear. */
    private const FIELDS = ['department', 'branch', 'position', 'employment_type', 'reports_to', 'basic_salary'];

    /** Seconds between the Timeline row and the "Updated employee" audit row of the same save. */
    private const SAME_SAVE_SECONDS = 10;

    public function handle(EmploymentRecordService $records): int
    {
        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get()->keyBy('id');
        if ($tenants->isEmpty()) {
            $this->error('Unknown --tenant slug.');

            return self::FAILURE;
        }

        $found = [];
        $rows = EmployeeProgression::withoutGlobalScopes()->whereIn('tenant_id', $tenants->keys())
            ->where('type', 'updated')->orderBy('tenant_id')->orderBy('employee_id')->orderBy('id')->get();
        foreach ($rows as $row) {
            $cleared = array_values(array_filter(self::FIELDS, fn (string $f) => in_array($f, $row->changed_fields ?? [], true) && ($row->snapshot[$f] ?? null) === null));
            // A profile save never set an update type (the Progression screen always does).
            if ($cleared === [] || isset($row->snapshot['update_type'])) {
                continue;
            }
            $employee = Employee::withoutGlobalScopes()->find($row->employee_id);
            $before = EmployeeProgression::withoutGlobalScopes()->where('employee_id', $row->employee_id)->where('id', '<', $row->id)->orderByDesc('id')->first();
            $profileSave = AuditLog::withoutGlobalScopes()->where('tenant_id', $row->tenant_id)->where('action', 'Updated employee')
                ->where('target', $employee?->name)
                ->whereBetween('created_at', [$row->created_at->copy()->subSeconds(self::SAME_SAVE_SECONDS), $row->created_at->copy()->addSeconds(self::SAME_SAVE_SECONDS)])
                ->exists();
            $now = $employee ? $records->snapshot($employee) : [];
            $by = $row->recorded_by_employee_id ? Employee::withoutGlobalScopes()->whereKey($row->recorded_by_employee_id)->value('name') : null;

            foreach ($cleared as $field) {
                $hide = $field === 'basic_salary' && ! $this->option('show-salary');
                $show = fn (mixed $value) => $hide && $value !== null ? '(amount hidden)' : self::show($value);
                $found[] = [
                    $tenants[$row->tenant_id]->slug,
                    $row->employee_id,
                    $employee === null ? '—' : (string) $employee->staff_id,
                    $employee === null ? '(deleted)' : $employee->name,
                    $field,
                    $before === null ? '(no earlier Timeline row)' : $show($before->snapshot[$field] ?? null),
                    $row->created_at->toDateTimeString(),
                    $by ?? '—',
                    $profileSave ? 'yes' : 'no',
                    $employee === null ? '—' : (($now[$field] ?? null) === null ? 'still empty' : 'set again: '.$show($now[$field])),
                ];
            }
        }

        if ($found === []) {
            $this->info('No cleared employment fields found.');

            return self::SUCCESS;
        }
        $this->table(['Company', 'Employee ID', 'Staff ID', 'Name', 'Field', 'Last known value', 'Cleared at', 'By', 'Profile save', 'Now'], $found);
        $this->line(count($found).' cleared field(s). Nothing was changed.');
        $this->newLine();
        $this->line('Before restoring anything, check each value with the staff member or their records:');
        $this->line('- "Last known value" is the previous Timeline row. Changes made outside the Timeline (CSV import, payroll salary edits) are not in it, so it can be out of date.');
        $this->line('- Names are as recorded then. A department, branch or band renamed or deleted since shows its old name.');
        $this->line('- "Profile save = no" may be an intentional clear on the Employment tab. A name changed in the same save, or an edit from a super-admin seat, also shows "no".');
        $this->line('- Only department, branch, position band, employment type, manager and basic salary are checked.'.($this->option('show-salary') ? '' : ' Salary amounts are hidden; add --show-salary to print them.'));

        return self::SUCCESS;
    }

    private static function show(mixed $value): string
    {
        return match (true) {
            $value === null => '(empty)',
            is_array($value) => (string) ($value['name'] ?? json_encode($value)),
            default => (string) $value,
        };
    }
}
