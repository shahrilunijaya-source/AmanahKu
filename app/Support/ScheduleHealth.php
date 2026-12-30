<?php

declare(strict_types=1);

namespace App\Support;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Last run of every scheduled job, for the super-admin console. Production has no shell
 * or log access for us, so without this a stopped cron is invisible.
 *
 * Kept in a JSON file on the private disk, not the cache: a deploy clears the cache,
 * and storage/app survives deploys (backups live there too). No migration needed.
 * A job only appears after its first run, so a cron that never ran shows an empty card.
 */
class ScheduleHealth
{
    private const FILE = 'schedule-health.json';

    /** Minutes a job may take after its due time before it counts as overdue. */
    private const GRACE_MINUTES = 15;

    public static function record(Event $event, bool $ok): void
    {
        $name = $event->description
            ?: (preg_match("/artisan'?\s+(.+)$/", (string) $event->command, $m) ? trim($m[1], "' ") : (string) $event->command);

        $path = Storage::disk('local')->path(self::FILE);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        // Jobs can finish at the same moment: lock, read, write back.
        $handle = fopen($path, 'c+');
        if ($handle === false) {
            return;
        }
        flock($handle, LOCK_EX);
        $rows = json_decode((string) stream_get_contents($handle), true) ?: [];
        $rows[$name] = [
            'expression' => $event->expression,
            // between()/when() add filters: such a job is not expected on every cron tick.
            'windowed' => (fn () => $this->filters !== [])->call($event),
            'ran_at' => now()->toIso8601String(),
            'ok' => $ok,
        ];
        ksort($rows);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) json_encode($rows));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** @return list<array{name: string, ran_at: Carbon, ok: bool, overdue: bool}> */
    public static function rows(): array
    {
        $disk = Storage::disk('local');
        $rows = $disk->exists(self::FILE) ? (json_decode((string) $disk->get(self::FILE), true) ?: []) : [];

        $out = [];
        foreach ($rows as $name => $row) {
            $ranAt = Carbon::parse($row['ran_at'])->timezone(config('app.timezone'));
            $out[] = [
                'name' => (string) $name,
                'ran_at' => $ranAt,
                'ok' => (bool) $row['ok'],
                'overdue' => $ranAt->lt(self::lastDue((string) $row['expression'], (bool) $row['windowed'])),
            ];
        }

        return $out;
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
}
