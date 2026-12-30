<?php

declare(strict_types=1);

namespace App\Support;

use App\Console\AppSchedule;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Every scheduled job with its last run, for the super-admin console. Production has no
 * shell or log access for us, so without this a stopped cron is invisible.
 *
 * The job list comes from the schedule itself (AppSchedule), so a job that never ran is
 * listed too. Runs are kept in a JSON file on the private disk, not the cache: a deploy
 * clears the cache, and storage/app survives deploys (backups live there too). No
 * migration needed. `since` is when this feature first saw the file: a job with no run
 * turns overdue once its first due time after that has passed.
 */
class ScheduleHealth
{
    private const FILE = 'schedule-health.json';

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
        self::update(function (array $data) use ($event, $ok): array {
            $data['runs'][self::nameOf($event)] = ['ran_at' => now()->toIso8601String(), 'ok' => $ok];

            return $data;
        });
    }

    /**
     * @return array{
     *   quiet: bool,
     *   jobs: list<array{name: string, label: string, label_ms: string, ran_at: ?Carbon, ok: bool, overdue: bool}>
     * }
     */
    public static function report(): array
    {
        $data = self::update(fn (array $data): array => $data);
        $since = Carbon::parse($data['since']);
        $runs = $data['runs'] ?? [];

        $schedule = new Schedule(config('app.timezone'));
        (new AppSchedule)($schedule);

        $jobs = [];
        foreach ($schedule->events() as $event) {
            $name = self::nameOf($event);
            $run = $runs[$name] ?? null;
            $ranAt = $run ? Carbon::parse($run['ran_at'])->timezone(config('app.timezone')) : null;
            $windowed = (fn () => $this->filters !== [])->call($event);
            $jobs[] = [
                'name' => $name,
                'label' => self::NAMES[$name][0] ?? $name,
                'label_ms' => self::NAMES[$name][1] ?? $name,
                'ran_at' => $ranAt,
                'ok' => $run ? (bool) $run['ok'] : true,
                'overdue' => $ranAt
                    ? $ranAt->lt(self::lastDue($event->expression, $windowed))
                    : self::firstDue($event->expression, $windowed, $since)->lt(now()),
            ];
        }

        // Nothing at all for 15 minutes: the every-five-minute jobs alone would have run.
        $latest = collect($runs)->map(fn (array $r) => Carbon::parse($r['ran_at']))->max();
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

    /**
     * Read, change and write the file under a lock (jobs can finish at the same moment).
     * Stamps `since` the first time.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private static function update(callable $change): array
    {
        $path = Storage::disk('local')->path(self::FILE);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        $handle = fopen($path, 'c+');
        if ($handle === false) {
            return ['since' => now()->toIso8601String(), 'runs' => []];
        }
        flock($handle, LOCK_EX);
        $data = json_decode((string) stream_get_contents($handle), true) ?: [];
        $data['since'] ??= now()->toIso8601String();
        $data['runs'] ??= [];
        $data = $change($data);
        ksort($data['runs']);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) json_encode($data));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        return $data;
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
