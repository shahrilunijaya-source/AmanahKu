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
 * @phpstan-type LatenessRow array{employee_id:int,name:string,minutes:int|null,status_en:string,status_ms:string}
 */
class ManagementExceptions
{
    /**
     * Today's lateness, read from the attendance report's own rows (ReportLedger, lens
     * "late") for the same people, so the panel and the report never disagree: the
     * stored late status carries the company grace, WFH and client-site staff count when
     * late, and the minutes are the report's lateMinutes. One rule the report does not
     * have: a late clock-in inside an HR incident window shows "Unverified", uncounted.
     *
     * - late: counted, most minutes first;
     * - unverified: late per the report but inside an incident window, not counted;
     * - not_in: no punch yet today (report status "pending"; leave, public holidays,
     *   days off and clock-exempt staff are already left out by the ledger).
     *
     * @param  list<int>|null  $employeeIds  null = every active employee (company-wide)
     * @return array{late: list<LatenessRow>, unverified: list<LatenessRow>, not_in: list<LatenessRow>}
     */
    public function lateness(?array $employeeIds): array
    {
        $today = CarbonImmutable::now()->startOfDay();
        $rows = app(ReportLedger::class)
            ->build(ReportPeriod::fromRequest(['gran' => 'day'], $today), $today, $employeeIds)['rows'];

        $incidents = AttendanceIncident::where('starts_at', '<=', $today->toDateString().' 23:59:59')
            ->where('ends_at', '>=', $today->toDateString().' 00:00:00')
            ->get();

        $late = $rows->where('status', 'late')->sortByDesc(fn (array $r) => $r['lateMinutes'] ?? -1);
        // The ledger row trims the clock-in to HH:MM; the incident boundary needs the seconds.
        $clockIns = AttendanceRecord::whereIn('id', $late->pluck('recordId')->all())->pluck('clock_in', 'id');
        $out = ['late' => [], 'unverified' => [], 'not_in' => []];

        foreach ($late as $r) {
            $clockInAt = Carbon::parse($r['date'].' '.$clockIns[$r['recordId']]);
            if ($incidents->contains(fn (AttendanceIncident $w) => $clockInAt->betweenIncluded($w->starts_at, $w->ends_at))) {
                $out['unverified'][] = $this->row($r, null, 'Unverified', 'Tidak disahkan');

                continue;
            }

            $minutes = $r['lateMinutes'];
            [$en, $ms] = $minutes === null
                ? ['Late', 'Lewat']
                : [sprintf('Late %dh%02dm', intdiv($minutes, 60), $minutes % 60), sprintf('Lewat %dj%02dm', intdiv($minutes, 60), $minutes % 60)];
            $out['late'][] = $this->row($r, $minutes, $en, $ms);
        }

        foreach ($rows->where('status', 'pending')->sortBy('name') as $r) {
            $out['not_in'][] = $this->row($r, null, 'Not clocked in', 'Belum clock-in');
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $ledgerRow
     * @return LatenessRow
     */
    private function row(array $ledgerRow, ?int $minutes, string $en, string $ms): array
    {
        return ['employee_id' => $ledgerRow['employeeId'], 'name' => $ledgerRow['name'], 'minutes' => $minutes, 'status_en' => $en, 'status_ms' => $ms];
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
