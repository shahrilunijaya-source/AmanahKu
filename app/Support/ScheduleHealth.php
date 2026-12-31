<?php

declare(strict_types=1);

namespace App\Support;

use App\Console\AppSchedule;
use App\Models\ScheduledJobRun;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Pdo\Mysql;

/**
 * Every scheduled job with its last run, for the super-admin console. Production has no
 * shell or log access for us, so without this a stopped cron is invisible.
 *
 * The job list comes from the schedule itself (AppSchedule), so a job that never ran is
 * listed too. Runs are kept in the scheduled_job_runs table: cron and web may run as
 * different users (a file would break on permissions) and a deploy that clears the cache
 * keeps it. The '*' row marks when the feature went live: a job with no run turns overdue
 * once its first due time after that has passed.
 *
 * Recording must never stop the scheduler: record() swallows every failure with one log
 * line, so the remaining jobs of that minute still run. report() returns null when the
 * store cannot be read, and the console says "status unknown".
 */
class ScheduleHealth
{
    /** Row name that marks when this feature first wrote or read the table. */
    private const SINCE = '*';

    /** Its own MySQL connection, see connection(). */
    private const CONNECTION = 'schedule_health';

    /** Bound in the container after the first failed write: one schedule:run (or request) is one application. */
    private const UNAVAILABLE = 'schedule-health.unavailable';

    /** Minutes a job may take after its due time before it counts as overdue. */
    private const GRACE_MINUTES = 15;

    /** Plain names for the console, English and Malay. A job missing here shows its command. */
    private const NAMES = [
        'leave:carry-forward' => ['Leave carry-forward (1 Jan)', 'Bawa ke hadapan cuti (1 Jan)'],
        'leave:accrue' => ['Monthly leave accrual', 'Perolehan cuti bulanan'],
        'digest:weekly' => ['Weekly HR digest', 'Ringkasan HR mingguan'],
        'timesheet:remind' => ['Timesheet reminder', 'Peringatan lembaran masa'],
        'staff:archive-departed' => ['Archive staff who left', 'Arkib staf yang telah berhenti'],
        'work:archive-done' => ['Archive done cards', 'Arkib kad yang selesai'],
        'work:recurring' => ['Recurring tasks', 'Tugasan berulang'],
        'attendance:remind' => ['Clock in and out reminders', 'Peringatan masuk dan keluar'],
        'calendar:pull' => ['Google Calendar sync', 'Segerak Google Calendar'],
        'attendance:holiday-eve' => ['Holiday eve greeting', 'Ucapan sebelum cuti umum'],
        'tot:remind' => ['TOT reminders', 'Peringatan TOT'],
        'birthday:notify' => ['Birthday notice', 'Notis hari jadi'],
        'management:digest' => ['Daily management digest', 'Ringkasan harian pengurusan'],
        'approvals:verify-digest' => ['Approvals waiting email', 'Emel kelulusan menunggu'],
        'payroll:deadline-digest' => ['Statutory filing reminder', 'Peringatan penghantaran berkanun'],
        'hr:yearly-setup-reminder' => ['Yearly setup reminder for HR', 'Peringatan persediaan tahunan HR'],
        'payroll:payslip-ready' => ['Payslip ready email', 'Emel slip gaji sedia'],
        'management:meeting-tasks' => ['Management meeting tasks', 'Tugasan mesyuarat pengurusan'],
        'management:meeting-reminder' => ['Management meeting reminder', 'Peringatan mesyuarat pengurusan'],
        'attendance:clock-out-push' => ['Clock out reminder (phone)', 'Peringatan keluar (telefon)'],
        'attendance:auto-clock-out' => ['Automatic clock out', 'Keluar automatik'],
        'awards:freeze' => ['Freeze monthly awards', 'Bekukan anugerah bulanan'],
        'awards:publish' => ['Publish monthly awards', 'Terbitkan anugerah bulanan'],
        'awards:tasks' => ['Award nomination cards', 'Kad pencalonan anugerah'],
        'wrapped:build' => ['Monthly Wrapped stories', 'Cerita Wrapped bulanan'],
        'board:auto-done' => ['Auto-done prompts (off by default)', 'Gesaan auto-selesai (asalnya tutup)'],
        'error-events:prune' => ['Clear old error records', 'Padam rekod ralat lama'],
        'attendance-attempts:prune' => ['Clear old punch attempts', 'Padam cubaan punch lama'],
    ];

    public static function record(Event $event, bool $ok): void
    {
        // One failure per schedule:run is enough: later jobs of the same run do not wait again.
        if (app()->bound(self::UNAVAILABLE)) {
            return;
        }

        try {
            $now = now();
            $db = self::connection();
            ScheduledJobRun::on($db)->insertOrIgnore(['name' => self::SINCE, 'ran_at' => null, 'ok' => true, 'created_at' => $now, 'updated_at' => $now]);
            ScheduledJobRun::on($db)->upsert([
                ['name' => self::nameOf($event), 'ran_at' => $now, 'ok' => $ok, 'created_at' => $now, 'updated_at' => $now],
            ], ['name'], ['ran_at', 'ok', 'updated_at']);
        } catch (\Throwable $e) {
            // Never throw into schedule:run: the next due job of this minute must still start.
            app()->instance(self::UNAVAILABLE, true);
            logger()->warning('Schedule health not recorded: '.$e->getMessage());
        }
    }

    /**
     * The connection health reads and writes use. On MySQL it is a connection of its own
     * (its own session), with a 1-second wait on any table or row lock, so a held lock
     * costs a second instead of stalling the scheduler or the console, the short wait never
     * reaches the job's or the page's session, and a write can never commit or roll back
     * a transaction a job left open.
     */
    private static function connection(): string
    {
        $default = (string) config('database.default');
        $config = (array) config("database.connections.{$default}");

        // shortcut: other drivers (the sqlite test database) share the main connection with no short wait; production is MySQL.
        if (! in_array($config['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            return $default;
        }

        if (config('database.connections.'.self::CONNECTION) === null) {
            $config['options'] = ($config['options'] ?? []) + [Mysql::ATTR_INIT_COMMAND => 'SET SESSION lock_wait_timeout = 1, innodb_lock_wait_timeout = 1'];
            config(['database.connections.'.self::CONNECTION => $config]);
        }

        return self::CONNECTION;
    }

    /**
     * Null when the store cannot be read (the console then says "status unknown").
     *
     * @return array{
     *   quiet: bool,
     *   jobs: list<array{name: string, label: string, label_ms: string, ran_at: ?Carbon, ok: bool, overdue: bool}>
     * }|null
     */
    public static function report(): ?array
    {
        try {
            return self::build();
        } catch (\Throwable $e) {
            logger()->warning('Schedule health not readable: '.$e->getMessage());

            return null;
        }
    }

    /** @return array{quiet: bool, jobs: list<array{name: string, label: string, label_ms: string, ran_at: ?Carbon, ok: bool, overdue: bool}>} */
    private static function build(): array
    {
        $db = self::connection();
        $first = ScheduledJobRun::on($db)->firstOrCreate(['name' => self::SINCE], ['ok' => true]);
        $since = $first->created_at;
        $runs = ScheduledJobRun::on($db)->where('name', '!=', self::SINCE)->whereNotNull('ran_at')->get()->keyBy('name');

        $schedule = new Schedule(config('app.timezone'));
        (new AppSchedule)($schedule);

        $jobs = [];
        foreach ($schedule->events() as $event) {
            $name = self::nameOf($event);
            $run = $runs->get($name);
            $ranAt = $run?->ran_at?->copy()->timezone(config('app.timezone'));
            $windowed = (fn () => $this->filters !== [])->call($event);
            $jobs[] = [
                'name' => $name,
                'label' => self::NAMES[$name][0] ?? $name,
                'label_ms' => self::NAMES[$name][1] ?? $name,
                'ran_at' => $ranAt,
                'ok' => $run === null || $run->ok,
                'overdue' => $ranAt
                    ? $ranAt->lt(self::lastDue($event->expression, $windowed))
                    : self::firstDue($event->expression, $windowed, $since)->lt(now()),
            ];
        }

        // Nothing at all for 15 minutes: the every-five-minute jobs alone would have run.
        $latest = $runs->max('ran_at');
        $quiet = $since->lt(now()->subMinutes(self::GRACE_MINUTES))
            && ($latest === null || $latest->lt(now()->subMinutes(self::GRACE_MINUTES)));

        return ['quiet' => $quiet, 'jobs' => $jobs];
    }

    /** Same key for a recorded run and for the schedule's own event: a closure's name(), else the artisan command. */
    private static function nameOf(Event $event): string
    {
        return $event->description
            ?: (preg_match("/artisan'?\s+(.+)$/", (string) $event->command, $m) ? trim($m[1], "' ") : (string) $event->command);
    }

    /** The latest time the job should have started by, grace included. */
    private static function lastDue(string $expression, bool $windowed): Carbon
    {
        $now = now()->timezone(config('app.timezone'));

        // shortcut: a windowed job only gets a 24-hour check; good enough for the one we have (attendance:remind).
        if ($windowed) {
            return $now->copy()->subDay();
        }

        $cron = new CronExpression($expression);
        $due = Carbon::instance($cron->getPreviousRunDate($now, 0, true));
        if ($due->diffInMinutes($now) < self::GRACE_MINUTES) {
            $due = Carbon::instance($cron->getPreviousRunDate($now, 1, true));
        }

        return $due;
    }

    /** A job that never ran: its first due time after the feature went live, plus grace. */
    private static function firstDue(string $expression, bool $windowed, Carbon $since): Carbon
    {
        if ($windowed) {
            return $since->copy()->addDay();
        }

        $from = $since->copy()->timezone(config('app.timezone'));

        return Carbon::instance((new CronExpression($expression))->getNextRunDate($from, 0, true))->addMinutes(self::GRACE_MINUTES);
    }
}
