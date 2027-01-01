<?php

declare(strict_types=1);

namespace App\Console;

use App\Models\AttendanceAttempt;
use App\Models\ErrorEvent;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Every scheduled job. Registered from bootstrap/app.php (withSchedule) for the cron, and
 * read by ScheduleHealth so the super-admin console lists jobs that have never run too.
 */
class AppSchedule
{
    public function __invoke(Schedule $schedule): void
    {
        // withoutOverlapping guards against a slow run colliding with the next tick;
        // onFailure leaves a trace if the whole command aborts (per-tenant errors are
        // already isolated + logged inside each command — see AK-REL-04).
        $onFailure = fn (string $cmd) => fn () => logger()->error("Scheduled command failed: {$cmd}");

        // Year-boundary carry-forward + expiry MUST run before January's accrual:
        // if accrual lands first, carry-forward then caps/expires balances that
        // already include the new year's first month — silently destroying it.
        $schedule->command('leave:carry-forward')->yearlyOn(1, 1, '01:00')
            ->withoutOverlapping()->onFailure($onFailure('leave:carry-forward'));
        // Monthly leave accrual: 1st of each month at 02:00 (after carry-forward
        // on Jan 1). Idempotent within the month, so a missed/duplicate run is safe.
        $schedule->command('leave:accrue')->monthlyOn(1, '02:00')
            ->withoutOverlapping()->onFailure($onFailure('leave:accrue'));
        // Weekly HR digest: Monday 08:00. Queued notification, so it returns fast
        // and the queue worker delivers the mail.
        $schedule->command('digest:weekly')->weeklyOn(1, '08:00')
            ->withoutOverlapping()->onFailure($onFailure('digest:weekly'));
        // Timesheet reminder: Friday 17:00. Bell-notifies staff who haven't
        // fully filled the current week. Idempotent, so a retry is safe.
        $schedule->command('timesheet:remind')->fridays()->at('17:00')
            ->withoutOverlapping()->onFailure($onFailure('timesheet:remind'));
        // Daily timesheet bell: every 5 minutes across the working day, because each person's
        // time is their own shift end minus 15 minutes. One row per person per day (dedupe
        // key), so the short cadence and a double run cost nothing.
        $schedule->command('timesheet:remind-day')->everyFiveMinutes()->between('6:00', '22:00')
            ->withoutOverlapping()->onFailure($onFailure('timesheet:remind-day'));
        // Auto-archive departed staff: daily 00:30. Archives anyone whose acknowledged
        // resignation last working day has passed — runs the full detach cascade and closes
        // the resignation. Idempotent, so a missed/duplicate run is safe.
        $schedule->command('staff:archive-departed')->dailyAt('00:30')
            ->withoutOverlapping()->onFailure($onFailure('staff:archive-departed'));
        // Board hygiene: archive Done cards a full day after they were marked done.
        // Hourly (not daily) so "a day" means close to 24h rather than up to 48h on
        // a fixed daily tick. Idempotent: archived_at is only ever set once.
        $schedule->command('work:archive-done')->hourly()
            ->withoutOverlapping()->onFailure($onFailure('work:archive-done'));
        // CR-18: recurring schedules spawn their card on the first working day of each
        // period. Daily at 06:00 so the card is on the board before anyone starts; a
        // period is keyed unique, so a second run the same day makes nothing.
        $schedule->command('work:recurring')->dailyAt('06:00')
            ->withoutOverlapping()->onFailure($onFailure('work:recurring'));
        // Clock nudges: every 5 minutes across the working day. The cadence has to be
        // this short because one of the four nudges fires 5 minutes BEFORE the shift
        // boundary — a 15-minute tick would miss that window. Each bell carries its own
        // per-day dedupe key, so the short cadence still costs at most one notification
        // per staffer per type per day regardless of how many ticks fire.
        $schedule->command('attendance:remind')->everyFiveMinutes()->between('6:00', '22:00')
            ->withoutOverlapping()->onFailure($onFailure('attendance:remind'));
        // CR-01: calendar pull, every five minutes so a Google-side change lands within
        // the spec's minute-ish window. Each connection is one unique queued job.
        $schedule->command('calendar:pull')->everyFiveMinutes()
            ->withoutOverlapping()->onFailure($onFailure('calendar:pull'));
        // CR-20: holiday-eve greeting for whoever never clocked out. Dedupes against the
        // clock-out card, so it only reaches the people the card did not.
        $schedule->command('attendance:holiday-eve')->weekdays()->at('17:30')
            ->withoutOverlapping()->onFailure($onFailure('attendance:holiday-eve'));
        // TOT reminders: 14 days out when the topic is blank, 7 days out for the presenter,
        // 1 day out for everybody. Every send is deduped, so a retry is harmless.
        $schedule->command('tot:remind')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('tot:remind'));
        // Birthday notice (CR-13): everyone but the celebrant, including the advance
        // case shown early on the last working day before a weekend/holiday.
        $schedule->command('birthday:notify')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('birthday:notify'));
        // CR-17: management digest — lateness today + overdue by Primary Owner, one
        // MailPort intent per tenant. Idempotent per tenant per day, so a retry is safe.
        $schedule->command('management:digest')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('management:digest'));
        // One email per manager / final approver listing the leave + claims waiting on them
        // (HR asked for email, grouped, instead of one mail per request).
        $schedule->command('approvals:verify-digest')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('approvals:verify-digest'));
        // Spec F12: statutory filing reminders on the 10th and 14th (monthly 15th) and on
        // 20 Feb / 20 Mar (Form EA, Form E). Runs daily; the command picks the days.
        $schedule->command('payroll:deadline-digest')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('payroll:deadline-digest'));
        // From 1 Nov: bell HR once about next year's missing public holidays or special
        // work days. Runs daily; the command picks the months.
        $schedule->command('hr:yearly-setup-reminder')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('hr:yearly-setup-reminder'));
        // Emails staff on the 5th about last month's payslip, only for a run published before publishing sent the email itself.
        $schedule->command('payroll:payslip-ready')->monthlyOn(5, '08:00')
            ->withoutOverlapping()->onFailure($onFailure('payroll:payslip-ready'));
        // CR-34: Friday morning T.A.A. task, one per manager/attendee, moved to Thursday on
        // a holiday Friday. Runs daily; the command itself decides whether today is the day.
        $schedule->command('management:meeting-tasks')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('management:meeting-tasks'));
        // CR-34: the deferred 3 PM reminder — one MailPort intent per tenant, same trigger
        // day as the task above.
        $schedule->command('management:meeting-reminder')->dailyAt('15:00')
            ->withoutOverlapping()->onFailure($onFailure('management:meeting-reminder'));
        // Web Push clock-out reminder for staff still clocked in after 19:00 (or after a
        // later shift end). Every 5 minutes so a 20:00 shift end is reminded within 5; each
        // device gets one a day. Quietly does nothing until the VAPID settings exist.
        $schedule->command('attendance:clock-out-push')->everyFiveMinutes()->between('19:00', '23:55')
            ->withoutOverlapping()->onFailure($onFailure('attendance:clock-out-push'));
        // Close punches nobody clocked out of, stamped at the shift end. Last thing at
        // night so the whole working day has had its chance to clock out honestly, and
        // late enough that an overnight shift started this evening is still inside its
        // own hours and gets left alone until tomorrow's run.
        $schedule->command('attendance:auto-clock-out')->dailyAt('23:59')
            ->withoutOverlapping()->onFailure($onFailure('attendance:auto-clock-out'));
        // CR-14a / Global Clause: freeze this month's award snapshot at 23:59, acting only
        // on the last calendar day of the month (the command itself gates the day).
        $schedule->command('awards:freeze')->dailyAt('23:59')
            ->withoutOverlapping()->onFailure($onFailure('awards:freeze'));
        // CR-14a: publish last month's awards from the frozen snapshot, acting only on the
        // first working day of the month.
        $schedule->command('awards:publish')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('awards:publish'));
        // CR-14b: create the monthly Nominate/Select award cards, acting only on the
        // last Monday of the month.
        $schedule->command('awards:tasks')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('awards:tasks'));
        // CR-22: build last month's Amanahku Wrapped stories, acting only on the first
        // working day of the month (same trigger day as awards:publish, so Wrapped's
        // frozen-snapshot numbers are always available by the time it runs).
        $schedule->command('wrapped:build')->dailyAt('08:00')
            ->withoutOverlapping()->onFailure($onFailure('wrapped:build'));
        // CR-19: ships FLAGGED OFF (config('services.auto_done.enabled'), env
        // AMANAHKU_AUTO_DONE) — prompts the organiser once an event's attendance is
        // pending, archives an unsubmitted awards nomination once its window closes.
        $schedule->command('board:auto-done')->everyFifteenMinutes()
            ->withoutOverlapping()->onFailure($onFailure('board:auto-done'));
        // Captured faults are a debugging aid, not a record to keep. Without this the
        // table only grows, and one exception inside a loop can fill it in a day.
        $schedule->call(fn () => ErrorEvent::where('created_at', '<', now()->subDays(30))->delete())
            ->dailyAt('03:00')->name('error-events:prune')->withoutOverlapping();
        // Same reasoning for recorded punch attempts, and the same window: two rows per
        // employee per day is small, but it is a diagnostic trail, not a record to keep.
        // The attendance record itself is the lasting one.
        $schedule->call(fn () => AttendanceAttempt::where('created_at', '<', now()->subDays(30))->delete())
            ->dailyAt('03:05')->name('attendance-attempts:prune')->withoutOverlapping();
    }
}
