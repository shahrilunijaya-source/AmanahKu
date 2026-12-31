<?php

declare(strict_types=1);

namespace App\Timesheet;

use App\Attendance\ScheduleResolver;
use App\Models\AppNotification;
use App\Models\Employee;
use App\Models\TimesheetDay;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The gentle daily timesheet reminder: who is still owed a day, what the words are, and
 * where the link goes. One place decides "does this person owe this day", so the bell job,
 * the clock-out line and the clock-in line can never disagree.
 *
 * A day is owed when the person is active and tracked, had joined and not yet left, the day
 * is a working day (not a day off, not a public holiday), it is not fully covered by approved
 * leave, and the day is not submitted or approved. A day that was sent back ("returned") or
 * never saved counts as not submitted. A half-day leave still owes the day: the person fills
 * the other half. Read-only apart from clear().
 */
final class DayReminder
{
    /** Dedupe key prefix of the bell row; the date follows. Also how the bell shows Malay and how phone alerts skip it. */
    public const KEY_PREFIX = 'timesheet-day-';

    /** The bell time when the shift ends after 18:00 or has no configured end. */
    public const LATEST_BELL = '18:00';

    /** How far before the shift end the bell goes. */
    private const LEAD_MINUTES = 15;

    /** Furthest the clock-in line looks back for the previous working day. */
    private const LOOKBACK_DAYS = 14;

    private const DAYS_MS = [1 => 'Isnin', 'Selasa', 'Rabu', 'Khamis', 'Jumaat', 'Sabtu', 'Ahad'];

    private const MONTHS_MS = [1 => 'Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];

    public function __construct(
        private readonly DayRules $rules,
        private readonly LockedDays $lockedDays,
        private readonly ScheduleResolver $resolver,
    ) {}

    public static function key(CarbonInterface $day): string
    {
        return self::KEY_PREFIX.$day->toDateString();
    }

    /**
     * Whoever in $employees still owes $day. One set of queries for the whole list, so the
     * bell job does not ask the database per person.
     *
     * @param  Collection<int, Employee>  $employees
     * @return Collection<int, Employee>
     */
    public function owing(Collection $employees, CarbonInterface $day): Collection
    {
        $day = CarbonImmutable::parse($day)->startOfDay();

        if (! $this->rules->isWorkingDay($day)) {
            return collect();
        }

        $eligible = $employees->filter(fn (Employee $e): bool => $this->isExpectedAtWork($e, $day))->values();

        if ($eligible->isEmpty()) {
            return $eligible;
        }

        $locked = $this->lockedDays->forWeekMany($eligible, $day->startOfWeek());
        $capacity = DayCapacity::for($day);

        $submitted = TimesheetDay::query()
            ->whereDate('entry_date', $day->toDateString())
            ->whereIn('status', [TimesheetDay::STATUS_SUBMITTED, TimesheetDay::STATUS_APPROVED])
            ->whereHas('timesheet', fn ($q) => $q->whereIn('employee_id', $eligible->pluck('id')->all()))
            ->with('timesheet:id,employee_id')
            ->get()
            ->pluck('timesheet.employee_id')
            ->all();

        return $eligible->reject(
            fn (Employee $e): bool => in_array($e->id, $submitted, true)
                || (($locked[$e->id][$day->toDateString()]['percentage'] ?? 0) >= $capacity)
        )->values();
    }

    public function owes(Employee $employee, CarbonInterface $day): bool
    {
        return $this->owing(collect([$employee]), $day)->isNotEmpty();
    }

    /**
     * The working day before $today the clock-in line speaks about: weekends, public
     * holidays and days fully on leave are stepped over. Null when that day is before the
     * person joined, past their last day, or outside the three-working-day edit window
     * (a day the person can no longer fill without a manager unlock).
     */
    public function previousOwedDay(Employee $employee, CarbonInterface $today): ?CarbonImmutable
    {
        $today = CarbonImmutable::parse($today)->startOfDay();
        $earliest = $this->rules->earliestEditable($today);
        $day = $today->subDay();

        for ($i = 0; $i < self::LOOKBACK_DAYS && $day->greaterThanOrEqualTo($earliest); $i++, $day = $day->subDay()) {
            if (! $this->rules->isWorkingDay($day) || $this->fullyOnLeave($employee, $day)) {
                continue;
            }

            return $this->owes($employee, $day) ? $day : null;
        }

        return null;
    }

    /**
     * "H:i" of today's bell for this person: 15 minutes before the shift ends when it ends by
     * 18:00, else 18:00. Null for a shift that crosses midnight: no bell, the line after the
     * next clock in covers that person.
     */
    public function bellTime(Employee $employee, CarbonInterface $day): ?string
    {
        $site = $this->resolver->resolve($employee, $day);
        $end = $site->workEnd;

        if ($end !== null && $site->workStart !== null && $end < $site->workStart) {
            return null;
        }

        if ($end === null || $end > self::LATEST_BELL) {
            return self::LATEST_BELL;
        }

        return CarbonImmutable::parse($day)->setTimeFromTimeString($end)->subMinutes(self::LEAD_MINUTES)->format('H:i');
    }

    /** The timesheet opened on that day's week, with that day selected. */
    public function url(CarbonInterface $day): string
    {
        $day = CarbonImmutable::parse($day);

        return route('app.screen', ['screen' => 'timesheets', 'week' => $day->startOfWeek()->toDateString(), 'day' => $day->toDateString()]);
    }

    /** Mark that day's bell row read, once the day is submitted. A row that never existed is fine. */
    public function clear(Employee $employee, CarbonInterface $day): void
    {
        $tenantId = app(CurrentTenant::class)->id();

        if ($employee->user_id === null || $tenantId === null) {
            return;
        }

        AppNotification::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $employee->user_id)
            ->where('dedupe_key', self::key(CarbonImmutable::parse($day)))
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    /**
     * Both languages of the line on the clock card. Today's line has no date ("hari ini");
     * a past day names weekday and date. The card picks the language on the page.
     *
     * @return array{en: string, ms: string, link_en: string, link_ms: string, url: string}
     */
    public function cardLine(CarbonInterface $day, bool $today): array
    {
        $day = CarbonImmutable::parse($day);

        return [
            'en' => $today
                ? "Today's timesheet has not been submitted yet"
                : 'Timesheet for '.$day->format('l, j M').' has not been submitted yet',
            'ms' => $today
                ? 'Lembaran Masa hari ini belum dihantar'
                : 'Lembaran Masa '.self::DAYS_MS[$day->isoWeekday()].', '.$this->dayMonthMs($day).' belum dihantar',
            'link_en' => 'Fill in now',
            'link_ms' => 'Isi sekarang',
            'url' => $this->url($day),
        ];
    }

    /**
     * Title and link text of the bell row for a dedupe key, in both languages; null for any
     * other row. The stored title and body are English, as for every bell.
     *
     * @return array{title_ms: string, body_ms: string}|null
     */
    public static function bellMalay(?string $dedupeKey): ?array
    {
        if ($dedupeKey === null || ! str_starts_with($dedupeKey, self::KEY_PREFIX)) {
            return null;
        }

        $day = CarbonImmutable::parse(substr($dedupeKey, strlen(self::KEY_PREFIX)));

        return [
            'title_ms' => 'Lembaran Masa '.$day->day.' '.self::MONTHS_MS[$day->month].' belum dihantar',
            'body_ms' => 'Buka lembaran masa',
        ];
    }

    public static function bellTitle(CarbonInterface $day): string
    {
        return 'Timesheet for '.$day->format('j M').' not submitted';
    }

    public const BELL_BODY = 'Open timesheet';

    private function dayMonthMs(CarbonImmutable $day): string
    {
        return $day->day.' '.self::MONTHS_MS[$day->month];
    }

    private function fullyOnLeave(Employee $employee, CarbonImmutable $day): bool
    {
        $locked = $this->lockedDays->forWeek($employee, $day->startOfWeek());

        return ($locked[$day->toDateString()]['percentage'] ?? 0) >= DayCapacity::for($day);
    }

    private function isExpectedAtWork(Employee $employee, CarbonImmutable $day): bool
    {
        return $employee->user_id !== null
            && $employee->status === 'active'
            && $employee->archived_at === null
            && ! $employee->payroll_only
            && ($employee->joined_at === null || $employee->joined_at->startOfDay()->lessThanOrEqualTo($day))
            && ($employee->last_working_day === null || $employee->last_working_day->startOfDay()->greaterThanOrEqualTo($day));
    }
}
