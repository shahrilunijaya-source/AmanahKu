<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ResolvesEmployeeNames;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PublicHoliday;
use App\Support\ApiCaller;
use App\Support\WorkWeek;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Day by day, which dates are working days and which a public holiday or leave takes,
 * so a client drafting a timesheet never logs work on them. Scoped like
 * GET /api/v1/leave-requests: requires leave:read, then a privileged caller
 * (management|hr) may name anyone in the tenant and everyone else reads only their own.
 *
 * The day rules are LockedDays' (where the timesheet screen's Public Holiday and On Leave
 * rows come from): leave only lands on a working day, a holiday outranks leave, and a
 * half-day leave takes half the day unless the day is itself a half day. One difference:
 * when two approved requests cover the same date (a morning and an afternoon), both count
 * here, where LockedDays takes only the first. Leave reasons, attachments and approver
 * notes are never selected, so they cannot leak.
 */
#[Name('leave_calendar')]
#[IsReadOnly]
#[Description('Day-by-day calendar for a date range of up to 62 days: whether each day is a working day, its capacity (100, 50 on a half day such as the first Saturday of the month, 0 on a day off or public holiday), the public holiday\'s name, and the leave covering it (type, portion full/am/pm, status). work_percent is the share of the day still open for work once holidays and approved leave are taken out: call this before drafting timesheet days and never log more than work_percent on a day (0 means log nothing). Approved leave only by default; include_pending also lists leave still awaiting a decision (status submitted or verified), which never lowers work_percent. Reads your own calendar; management and HR may name someone else with employee. Leave reasons, attachments and approver notes are never returned. Requires leave:read.')]
class LeaveCalendarTool extends Tool
{
    use ResolvesEmployeeNames;

    private const MAX_DAYS = 62;

    public function handle(Request $request): Response
    {
        $httpRequest = request();

        if (! ApiCaller::can($httpRequest, 'leave:read')) {
            return Response::error('This token lacks the leave:read scope. A personal AI key made before leave_calendar existed lacks it; generate the key again in Settings → AI access to add it.');
        }

        $data = $request->validate([
            // Plain dates only: a time or offset ("…T00:00:00Z") would put $day in another
            // timezone than the leave dates and silently match no leave at all.
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee' => ['nullable', 'string', 'max:80'],
            'employee_id' => ['nullable', 'integer'],
            'include_pending' => ['sometimes', 'boolean'],
        ]);

        $from = CarbonImmutable::parse($data['from'])->startOfDay();
        $to = CarbonImmutable::parse($data['to'])->startOfDay();
        $span = (int) $from->diffInDays($to) + 1;

        if ($span > self::MAX_DAYS) {
            return Response::error("That range is {$span} days; ask for at most ".self::MAX_DAYS.' at a time.');
        }

        $employee = $this->whose($httpRequest, $data);

        if (is_string($employee)) {
            return Response::error($employee);
        }

        $holidays = PublicHoliday::whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->get(['date', 'name'])
            ->keyBy(fn (PublicHoliday $h) => $h->date->toDateString());

        $leave = LeaveRequest::with('leaveType:id,name')
            ->where('employee_id', $employee->id)
            ->whereIn('status', ($data['include_pending'] ?? false) ? ['approved', 'submitted', 'verified'] : ['approved'])
            ->whereDate('date_from', '<=', $to->toDateString())
            ->whereDate('date_to', '>=', $from->toDateString())
            ->orderBy('date_from')
            ->get(['id', 'leave_type_id', 'date_from', 'date_to', 'half_day_period', 'status']);

        $workWeek = WorkWeek::for();
        $days = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $holiday = $holidays->get($day->toDateString());
            $capacity = $holiday ? 0 : $workWeek->capacity($day);
            $covering = $capacity > 0
                ? $leave->filter(fn (LeaveRequest $r) => $day->betweenIncluded($r->date_from, $r->date_to))
                : collect();
            $taken = $covering->where('status', 'approved')
                ->sum(fn (LeaveRequest $r) => ($r->isHalfDay() && $capacity === 100) ? 50 : $capacity);

            $days[] = [
                'date' => $day->toDateString(),
                'weekday' => $day->format('D'),
                'working_day' => $capacity > 0,
                'capacity' => $capacity,
                'work_percent' => max(0, $capacity - $taken),
                'holiday' => $holiday?->name,
                'leave' => $covering->map(fn (LeaveRequest $r) => [
                    'type' => $r->leaveType?->name ?: 'Leave',
                    'portion' => $r->half_day_period ?? 'full',
                    'status' => $r->status,
                ])->values()->all(),
            ];
        }

        return Response::json([
            'employee' => $employee->name,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $days,
        ]);
    }

    /**
     * Whose calendar: the caller's own, unless a privileged caller names someone. Anyone
     * else naming anybody is refused before any lookup, so the reply never says who works here.
     *
     * @param  array<string, mixed>  $data
     */
    private function whose(HttpRequest $httpRequest, array $data): Employee|string
    {
        if (blank($data['employee'] ?? null) && blank($data['employee_id'] ?? null)) {
            return ApiCaller::employee($httpRequest) ?? (ApiCaller::isPrivileged($httpRequest)
                ? 'No employee profile in this workspace. Name whose calendar you want with employee.'
                : 'No employee profile in this workspace.');
        }

        if (! ApiCaller::isPrivileged($httpRequest)) {
            return 'Only management or HR can read someone else\'s leave calendar. Leave employee out to read your own.';
        }

        $tenantId = (int) app(CurrentTenant::class)->id();

        if (filled($data['employee_id'] ?? null)) {
            return Employee::query()->whereKey($data['employee_id'])->where('tenant_id', $tenantId)->first()
                ?? 'That employee was not found in this tenant.';
        }

        return $this->resolveByName($data['employee'], $tenantId);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('First day, YYYY-MM-DD.')->required(),
            'to' => $schema->string()->description('Last day, YYYY-MM-DD, on or after from. At most 62 days in all.')->required(),
            'employee' => $schema->string()->description('Management or HR only: whose calendar, by the nickname people actually say ("Nabil") or full name. Leave out to read your own.'),
            'employee_id' => $schema->integer()->description('Management or HR only: whose calendar, by id. Only needed when `employee` came back ambiguous.'),
            'include_pending' => $schema->boolean()->description('Also list leave still awaiting a decision (status submitted or verified). Defaults to false: approved leave only. Pending leave never lowers work_percent.'),
        ];
    }
}
