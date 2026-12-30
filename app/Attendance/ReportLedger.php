<?php

declare(strict_types=1);

namespace App\Attendance;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PublicHoliday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The attendance report's ledger rows for a period and a set of visible people: the one
 * source the report screen and the dashboard's "Lateness today" panel both read, so the
 * two can never disagree on who was late.
 */
final class ReportLedger
{
    public function __construct(private readonly LedgerBuilder $builder) {}

    /**
     * @param  list<int>|null  $visibleIds  null = no limit (company scope)
     * @return array{rows: Collection<int, array<string, mixed>>, workingDays: list<string>, employees: Collection<int, Employee>}
     */
    public function build(ReportPeriod $period, CarbonImmutable $today, ?array $visibleIds, ?string $dept = null, string $q = ''): array
    {
        // active() only clears the archive, so leavers still need excluding by hand: a leaver
        // shows for any period that includes their last working day or earlier, never after.
        $employees = Employee::active()->attendanceTracked()
            ->when($visibleIds !== null, fn ($b) => $b->whereIn('id', $visibleIds))
            ->when($dept, fn ($b) => $b->whereHas('department', fn ($d) => $d->where('name', $dept)))
            ->when($q !== '', fn ($b) => $b->where('name', 'like', '%'.$q.'%'))
            ->where(fn ($b) => $b->whereDate('last_working_day', '>=', $period->from->toDateString())
                ->orWhere(fn ($b) => $b->whereNull('last_working_day')->where('status', '!=', 'resigned')))
            // branch, workSite and tenant feed ScheduleResolver per person (late minutes); loaded once here.
            ->with(['department:id,name', 'employmentType', 'branch', 'workSite', 'tenant'])
            ->get();

        $employeeIds = $employees->pluck('id')->all();
        $from = $period->from->toDateString();

        // Half-open upper bound, never `<= $to`: sqlite stores a date cast with a
        // 00:00:00 time part, so '2026-07-14 00:00:00' sorts AFTER '2026-07-14' and a
        // plain BETWEEN silently drops every record on the window's last day. Same
        // reasoning as AttendanceRecord::scopeOnDate().
        $dayAfter = $period->to->addDay()->toDateString();

        // Tenant scope is automatic (BelongsToTenant).
        $records = AttendanceRecord::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('date', '>=', $from)
            ->where('date', '<', $dayAfter)
            ->orderBy('date')
            ->get();

        $leaveRequests = LeaveRequest::query()
            ->where('status', 'approved')
            ->whereIn('employee_id', $employeeIds)
            ->where('date_from', '<', $dayAfter)
            ->where('date_to', '>=', $from)
            ->with('leaveType:id,name')
            ->get();

        $workingDays = $period->workingDays(
            $records->map(fn ($r) => $r->date->toDateString())->unique()->values()->all()
        );

        return [
            'rows' => $this->builder->build($employees, $records, $leaveRequests, $workingDays, $today, self::holidays($from, $dayAfter)),
            'workingDays' => $workingDays,
            'employees' => $employees,
        ];
    }

    /** @return list<string> Y-m-d public holidays in [$from, $dayAfter) */
    public static function holidays(string $from, string $dayAfter): array
    {
        return PublicHoliday::query()
            ->where('date', '>=', $from)
            ->where('date', '<', $dayAfter)
            ->pluck('date')
            ->map(fn ($d) => $d->toDateString())
            ->values()
            ->all();
    }
}
