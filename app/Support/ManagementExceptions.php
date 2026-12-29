<?php

namespace App\Support;

use App\Attendance\ReportLedger;
use App\Attendance\ReportPeriod;
use App\Models\AttendanceIncident;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\ManagementMeetingSettings;
use App\Models\Scopes\ParentOnly;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * CR-17: the lateness-today and overdue-by-owner figures shown on the management
 * dashboard band and on the dedicated /app/management/exceptions page. Both callers
 * read this one service so the two views can never disagree.
 *
 * @phpstan-type PersonRow array{employee_id:int,name:string,initials:string,color:string|null,dept:string|null}
 * @phpstan-type LateRow array{employee_id:int,name:string,initials:string,color:string|null,dept:string|null,in:string,minutes:int|null,unverified:string|null}
 */
class ManagementExceptions
{
    /**
     * Today's lateness, read from the attendance report's own rows (ReportLedger) for the
     * same people the report shows this viewer, so the two always tally: the late people,
     * their count and their minutes are the report's (lens "late"). A late clock-in inside
     * an HR incident window is still counted, as the report counts it, and carries the
     * window's note so the row can say "Unverified" and why.
     *
     * counts add up to total (every active, attendance-tracked person in scope):
     * late + not_in (no punch yet) + on_time (punched, not late, full day) + short (the
     * report's half day) + off (leave, public holiday, day off, clock-exempt without a punch).
     *
     * @param  list<int>|null  $employeeIds  DataScope::visibleEmployeeIds(); null = company-wide
     * @return array{date: string, late: list<LateRow>, not_in: list<PersonRow>, counts: array{late:int,not_in:int,on_time:int,short:int,off:int,total:int}}
     */
    public function lateness(?array $employeeIds): array
    {
        $today = CarbonImmutable::now()->startOfDay();
        ['rows' => $rows, 'employees' => $employees] = app(ReportLedger::class)
            ->build(ReportPeriod::fromRequest(['gran' => 'day'], $today), $today, $employeeIds);

        $incidents = AttendanceIncident::where('starts_at', '<=', $today->toDateString().' 23:59:59')
            ->where('ends_at', '>=', $today->toDateString().' 00:00:00')
            ->get();

        $late = $rows->where('status', 'late')->sortByDesc(fn (array $r) => $r['lateMinutes'] ?? -1);
        // The ledger row trims the clock-in to HH:MM; the incident boundary needs the seconds.
        $clockIns = $incidents->isEmpty() ? collect() : AttendanceRecord::whereIn('id', $late->pluck('recordId')->all())->pluck('clock_in', 'id');

        $out = ['date' => $today->toDateString(), 'late' => [], 'not_in' => []];

        foreach ($late as $r) {
            $window = $incidents->isEmpty() ? null : $incidents->first(
                fn (AttendanceIncident $w) => Carbon::parse($r['date'].' '.$clockIns[$r['recordId']])->betweenIncluded($w->starts_at, $w->ends_at)
            );
            $out['late'][] = $this->person($r) + [
                'in' => $r['in'],
                'minutes' => $r['lateMinutes'],
                'unverified' => $window?->note,
            ];
        }

        foreach ($rows->where('status', 'pending')->sortBy('name') as $r) {
            $out['not_in'][] = $this->person($r);
        }

        // A short day (the report's "half": clocked out under five hours) is its own count, never "on time".
        $short = $rows->where('status', 'half')->count();
        $onTime = $rows->whereNotIn('status', ['late', 'half', 'pending', 'leave', 'holiday', 'absent'])->count();
        $total = $employees->count();
        $out['counts'] = [
            'late' => count($out['late']),
            'not_in' => count($out['not_in']),
            'on_time' => $onTime,
            'short' => $short,
            'off' => $total - count($out['late']) - count($out['not_in']) - $onTime - $short,
            'total' => $total,
        ];

        return $out;
    }

    /**
     * @param  array<string, mixed>  $ledgerRow
     * @return PersonRow
     */
    private function person(array $ledgerRow): array
    {
        return [
            'employee_id' => $ledgerRow['employeeId'],
            'name' => $ledgerRow['name'],
            // The column is optional; fall back to the first letters of the first two words.
            'initials' => $ledgerRow['initials'] ?: mb_strtoupper(implode('', array_map(fn (string $w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($ledgerRow['name'])) ?: [], 0, 2)))),
            'color' => $ledgerRow['color'],
            'dept' => $ledgerRow['dept'],
        ];
    }

    /**
     * Overdue T.A.A. cards (including subtasks), grouped strictly by the card's Primary
     * Owner (`employee_id`) — helpers and reviewers never pull a card into their group.
     * Excludes events (date-calendar-rules.md rule 7), cancelled and done cards.
     *
     * @param  list<int>|null  $employeeIds  null = every owner (company-wide)
     * @return list<array{owner_id:int,owner_name:string,cards:list<array{id:int,title:string,days_overdue:int,owner_reports_to_id:int|null,pm_id:int|null}>}>
     */
    public function overdue(?array $employeeIds): array
    {
        $today = Carbon::now()->startOfDay();
        $now = Carbon::now();

        // CR-34: a management_meeting card is overdue from the tenant's meeting time on its
        // own due date onward ("0 days overdue" that evening), not only from the next day
        // like every other card. Resolved once per call, never for a card outside today.
        $meetingSettings = ManagementMeetingSettings::forTenant();
        $meetingCutoff = Carbon::parse($today->toDateString().' '.($meetingSettings->meeting_time ?: ManagementMeetingSettings::DEFAULT_MEETING_TIME));
        $meetingDueToday = $now->gte($meetingCutoff);

        $items = WorkItem::withoutGlobalScope(ParentOnly::class)
            ->whereNotNull('due_at')
            ->whereNotNull('employee_id')
            ->where(function ($query) use ($today, $meetingDueToday) {
                $query->whereDate('due_at', '<', $today->toDateString());
                if ($meetingDueToday) {
                    $query->orWhere(function ($q) use ($today) {
                        $q->where('source', 'management_meeting')->whereDate('due_at', $today->toDateString());
                    });
                }
            })
            ->whereNotIn('status', ['done'])
            ->where('type', '!=', 'event')
            ->whereNull('cancelled_at')
            // CR-19: an auto-closed (or auto-archived) system card is never overdue.
            ->whereNull('auto_closed_at')
            ->whereNull('archived_at')
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))
            ->with(['employee', 'projectRef'])
            ->orderBy('due_at')
            ->get();

        $groups = [];

        foreach ($items as $item) {
            if (! $item->employee) {
                continue;
            }

            $ownerId = $item->employee_id;
            $groups[$ownerId] ??= ['owner_id' => $ownerId, 'owner_name' => $item->employee->display_name, 'cards' => []];
            $groups[$ownerId]['cards'][] = [
                'id' => $item->id,
                'title' => $item->title,
                'days_overdue' => (int) $today->diffInDays($item->due_at->copy()->startOfDay(), true),
                'owner_reports_to_id' => $item->employee->reports_to_id,
                'pm_id' => $item->projectRef?->pm_id,
            ];
        }

        return array_values($groups);
    }

    /**
     * Reassign is deliberately narrower than nudge: management tier (management,
     * director; HR is excluded even though it may nudge), the owner's direct
     * reports_to_id manager, or the card's project PM. One rule for the POST gate and
     * the button (QA F2: no Reassign button the viewer cannot use).
     */
    public function canReassign(Employee $actor, string $effectiveRole, ?int $ownerReportsToId, ?int $pmId): bool
    {
        if (in_array($effectiveRole, Permissions::MANAGEMENT_TIER, true)) {
            return true;
        }

        return ($ownerReportsToId !== null && $ownerReportsToId === $actor->id)
            || ($pmId !== null && $pmId === $actor->id);
    }

    /**
     * Stamp `can_reassign` on every card of an overdue() result for this viewer.
     *
     * @param  list<array{owner_id:int,owner_name:string,cards:list<array<string,mixed>>}>  $overdue
     * @return list<array{owner_id:int,owner_name:string,cards:list<array<string,mixed>>}>
     */
    public function withReassignFlags(array $overdue, Employee $actor, string $effectiveRole): array
    {
        foreach ($overdue as &$group) {
            foreach ($group['cards'] as &$card) {
                $card['can_reassign'] = $this->canReassign($actor, $effectiveRole, $card['owner_reports_to_id'] ?? null, $card['pm_id'] ?? null);
            }
            unset($card);
        }
        unset($group);

        return $overdue;
    }
}
