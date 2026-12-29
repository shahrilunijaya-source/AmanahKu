<?php

declare(strict_types=1);

namespace App\Attendance;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Support\Geo;
use App\Support\WorkWeek;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns the employee list and the records into one row per person per working day.
 *
 * Built from the EMPLOYEE list, never from the records. A report assembled out of
 * attendance rows cannot show non-attendance: someone who never clocked, or who
 * stopped three weeks ago, produces no record and so would silently vanish. That
 * failure is what retired the pre-roster version of this screen; the rule stands.
 */
final class LedgerBuilder
{
    public function __construct(private readonly ScheduleResolver $schedule) {}

    /**
     * Assigned site per employee-and-weekday, so an off-site punch can say what it was
     * off-site FROM. Memoised because resolve() queries the branch or client site, and
     * a hybrid employee's answer changes with the weekday but nothing else.
     *
     * @var array<string, SiteSpec>
     */
    private array $siteCache = [];

    /** A worked span under this reads as a half day rather than a short full day. */
    private const HALF_DAY_MINUTES = 300;

    /** Record flag → the short name this screen renders. */
    private const FLAG_MAP = [
        'out_of_radius_in' => 'off',
        'out_of_radius_out' => 'off',
        'short_hours' => 'short',
        'early_out' => 'early',
        'no_location' => 'noloc',
        // An HR-typed clock-out is not a punch. It has to be visible on the row, or
        // the ledger shows a time nobody actually recorded and says nothing about it.
        'amended' => 'amended',
        // Neither is a nightly sweep's close. Same reasoning, different author.
        'auto_out' => 'auto',
    ];

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<int, AttendanceRecord>  $records
     * @param  Collection<int, LeaveRequest>  $leaveRequests
     * @param  list<string>  $workingDays
     * @param  list<string>  $holidays  Y-m-d public holidays inside the window
     * @return Collection<int, array<string, mixed>>
     */
    public function build(
        Collection $employees,
        Collection $records,
        Collection $leaveRequests,
        array $workingDays,
        CarbonImmutable $today,
        array $holidays = [],
    ): Collection {
        $byEmployeeDate = [];
        foreach ($records as $r) {
            $byEmployeeDate[$r->employee_id][$r->date->toDateString()] = $r;
        }

        $leave = [];
        foreach ($leaveRequests as $l) {
            $leave[$l->employee_id][] = [
                'from' => $l->date_from->toDateString(),
                'to' => $l->date_to->toDateString(),
                'type' => $l->leaveType?->name,
            ];
        }

        $todayStr = $today->toDateString();
        $rows = [];

        // $workingDays also holds days off on which somebody punched (ReportPeriod keeps them so
        // that shift shows). Only those who punched get a row there, not a "no punch" for everyone.
        $workWeek = WorkWeek::for();
        $daysOff = array_flip(array_filter($workingDays, fn (string $d) => ! $workWeek->isWorkingDay(CarbonImmutable::parse($d))));

        foreach ($employees as $emp) {
            $lastDay = $emp->last_working_day?->toDateString();
            foreach ($workingDays as $date) {
                // A leaver has no attendance days after their last working day, not even 'absent' ones.
                if ($lastDay !== null && $date > $lastDay) {
                    continue;
                }
                // Clock-exempt staff (Freelance), and everyone on a day off, only show on days
                // they chose to punch: a day without one is not an absence for them.
                if ((! $emp->mustClock() || isset($daysOff[$date])) && ! isset($byEmployeeDate[$emp->id][$date])) {
                    continue;
                }
                $rows[] = $this->row(
                    $emp,
                    $byEmployeeDate[$emp->id][$date] ?? null,
                    $leave[$emp->id] ?? [],
                    $date,
                    $todayStr,
                    $holidays,
                );
            }
        }

        return collect($rows);
    }

    /**
     * @param  list<array{from: string, to: string, type: string|null}>  $leave
     * @param  list<string>  $holidays
     * @return array<string, mixed>
     */
    private function row(Employee $emp, ?AttendanceRecord $r, array $leave, string $date, string $todayStr, array $holidays = []): array
    {
        $base = [
            'employeeId' => $emp->id,
            'name' => $emp->display_name,
            'initials' => $emp->initials,
            'color' => $emp->avatar_color,
            'dept' => $emp->department?->name,
            'date' => $date,
            'dow' => CarbonImmutable::parse($date)->dayOfWeek,
            'in' => null,
            'out' => null,
            'hours' => null,
            'flags' => [],
            'noteIn' => null,
            'noteOut' => null,
            'leaveType' => null,
            'recordId' => $r?->id,
            'points' => [],
            'hasPoint' => false,
            'site' => null,
        ];

        if ($r === null || $r->clock_in === null) {
            $covering = $this->leaveOn($leave, $date);

            return array_merge($base, [
                'status' => match (true) {
                    // Leave first: whether a holiday refunds an approved leave day is a
                    // policy question this screen does not get to answer silently.
                    $covering !== false => 'leave',
                    in_array($date, $holidays, true) => 'holiday',
                    $date === $todayStr => 'pending',
                    default => 'absent',
                },
                'leaveType' => $covering === false ? null : ($covering ?: null),
            ]);
        }

        $minutes = (int) ($r->worked_minutes ?? 0);
        // An open punch dated today is still mid-shift; only a past one is broken.
        $missing = $r->clock_out === null && $date !== $todayStr;

        $status = match (true) {
            $missing => 'miss',
            $emp->mustClock() && $r->clock_out !== null && $minutes > 0 && $minutes < self::HALF_DAY_MINUTES => 'half',
            $r->status === 'late' => 'late',
            default => 'ontime',
        };

        $points = $this->points($r, $emp, $date);

        return array_merge($base, [
            'in' => $this->hhmm($r->clock_in),
            'out' => $r->clock_out !== null ? $this->hhmm($r->clock_out) : null,
            'hours' => $r->clock_out !== null && $minutes > 0 ? round($minutes / 60, 2) : null,
            'status' => $status,
            'lateMinutes' => $status === 'late' ? $this->lateMinutes($emp, $date, $r->clock_in) : null,
            'flags' => $this->flags($r),
            // The reason the employee typed when the punch needed one (late, off-site, no
            // location, site visit). Blank is stored as null so "has a remark" stays one check.
            'noteIn' => trim((string) $r->clock_in_justification) ?: null,
            'noteOut' => trim((string) $r->clock_out_justification) ?: null,
            'points' => $points,
            'hasPoint' => $points !== [],
            // Only resolved when there is a point to measure — an off-site punch is rare,
            // and resolving a site for all 700-odd rows to answer nine of them is waste.
            'site' => $points === [] ? null : $this->site($emp, $date),
        ]);
    }

    /** @return list<string> */
    private function flags(AttendanceRecord $r): array
    {
        $out = [];
        foreach ($r->flags ?? [] as $flag) {
            // 'late' is a status, not a flag — rendering it twice reads as two problems.
            if ($flag === 'late') {
                continue;
            }
            $mapped = self::FLAG_MAP[$flag] ?? null;
            if ($mapped !== null && ! in_array($mapped, $out, true)) {
                $out[] = $mapped;
            }
        }

        if ($r->work_mode === 'site_visit' || $r->clock_out_work_mode === 'site_visit') {
            array_unshift($out, 'visit');
        }

        return $out;
    }

    /**
     * The map points for one record, in the shape partials/map-view.blade.php consumes.
     *
     * Only punches that were actually off-site or a declared site visit. within()
     * returns null (never false) when coordinates or the site geofence are missing, so
     * an out_of_radius_* flag already implies a usable point; the null-checks guard
     * hand-edited rows, not the normal path.
     *
     * @return list<array{lat: float, lng: float, labelEn: string, labelMs: string, awayM: int|null}>
     */
    private function points(AttendanceRecord $r, Employee $emp, string $date): array
    {
        $points = [];

        if (($this->flagged($r, 'out_of_radius_in') || $r->work_mode === 'site_visit')
            && $r->latitude !== null && $r->longitude !== null) {
            $at = $this->hhmm((string) $r->clock_in);
            $points[] = [
                'lat' => (float) $r->latitude,
                'lng' => (float) $r->longitude,
                'labelEn' => 'Clocked in '.$at,
                'labelMs' => 'Clock in '.$at,
                'awayM' => $this->awayFrom($emp, $date, (float) $r->latitude, (float) $r->longitude),
            ];
        }

        if (($this->flagged($r, 'out_of_radius_out') || $r->clock_out_work_mode === 'site_visit')
            && $r->clock_out_latitude !== null && $r->clock_out_longitude !== null) {
            $at = $r->clock_out !== null ? $this->hhmm($r->clock_out) : '';
            $points[] = [
                'lat' => (float) $r->clock_out_latitude,
                'lng' => (float) $r->clock_out_longitude,
                'labelEn' => 'Clocked out '.$at,
                'labelMs' => 'Clock out '.$at,
                'awayM' => $this->awayFrom($emp, $date, (float) $r->clock_out_latitude, (float) $r->clock_out_longitude),
            ];
        }

        return $points;
    }

    /**
     * The site this person was expected to clock from, as name and geofence radius —
     * what an off-site distance is measured against.
     *
     * @return array{name: string, radiusM: int, hasGeofence: bool}
     */
    private function site(Employee $emp, string $date): array
    {
        $spec = $this->resolveSite($emp, $date);

        return ['name' => $spec->label, 'radiusM' => $spec->radiusM, 'hasGeofence' => $spec->hasGeofence()];
    }

    private function resolveSite(Employee $emp, string $date): SiteSpec
    {
        $at = CarbonImmutable::parse($date);
        // A hybrid employee's site changes with the weekday and nothing else, so that
        // is the whole cache key.
        $key = $emp->id.':'.$at->isoWeekday();

        return $this->siteCache[$key] ??= $this->schedule->resolve($emp, $at);
    }

    /**
     * Metres between a punch and the site it should have come from, or null when that
     * site has no geofence to measure against. A work-from-home day has no coordinates,
     * and a distance invented from nothing would be a fabricated number in a record
     * somebody may be asked to explain.
     */
    private function awayFrom(Employee $emp, string $date, float $lat, float $lng): ?int
    {
        $spec = $this->resolveSite($emp, $date);

        if (! $spec->hasGeofence()) {
            return null;
        }

        return (int) round(Geo::distanceMeters($lat, $lng, (float) $spec->latitude, (float) $spec->longitude));
    }

    /**
     * Minutes from the expected start to the clock in, the start ClockService judged late against
     * (grace not taken off). Null when no start time is set, so a number is never made up.
     */
    private function lateMinutes(Employee $emp, string $date, string $clockIn): ?int
    {
        $site = $this->resolveSite($emp, $date);
        if ($site->workStart === null) {
            return null;
        }
        $toMinutes = fn (string $t): int => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $late = $toMinutes($clockIn) - $toMinutes($site->workStart);
        // An overnight shift: a clock in after midnight for a start the evening before.
        $overnight = $site->workEnd !== null && $toMinutes($site->workEnd) < $toMinutes($site->workStart);

        // Still before the start (the schedule changed since): unknown, not a made-up number.
        return $late >= 0 ? $late : ($overnight ? $late + 1440 : null);
    }

    private function flagged(AttendanceRecord $r, string $flag): bool
    {
        return in_array($flag, $r->flags ?? [], true);
    }

    /** @param  list<array{from: string, to: string, type: string|null}>  $leave */
    private function leaveOn(array $leave, string $date): string|false
    {
        foreach ($leave as $l) {
            if ($date >= $l['from'] && $date <= $l['to']) {
                return $l['type'] ?? '';
            }
        }

        return false;
    }

    private function hhmm(string $time): string
    {
        return (string) Str::of($time)->limit(5, '');
    }
}
