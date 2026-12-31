<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Attendance\ReminderTargets;
use App\Models\AttendanceRecord;
use App\Models\PushSubscription;
use App\Models\Tenant;
use App\Support\WebPushSender;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Evening Web Push for staff still clocked in, so the reminder reaches a phone whose app is
 * closed. The in-app bell only shows while Amanahku is open.
 *
 * Sent after 19:00, or after the shift's own end when that is later, to anyone whose record
 * for today has a clock-in and no clock-out. Never to someone on approved leave today,
 * someone already clocked out, or someone who never clocked in. Clock-exempt staff have no
 * shift end, so they are left alone (the same rule the clock-out bell and the 23:59 close
 * use). At most once a day per device. Off entirely until the VAPID settings exist.
 *
 * Only reminds. The record, its time and the 23:59 automatic close are not touched.
 */
class ClockOutPush extends Command
{
    protected $signature = 'attendance:clock-out-push';

    protected $description = 'Web Push a clock-out reminder after 19:00 to staff still clocked in today.';

    /** No reminder before this, whatever the shift end says. */
    public const EARLIEST = '19:00';

    /** No pay, hours or names: a lock screen is not private. */
    private const TITLE = 'Clock-out reminder';

    private const BODY = 'You are still clocked in. Tap to clock out.';

    public function handle(CurrentTenant $context, ReminderTargets $targets, WebPushSender $push): int
    {
        if (! WebPushSender::configured()) {
            $this->info('Web Push is not configured; nothing sent.');

            return self::SUCCESS;
        }

        $now = Carbon::now();
        $userIds = [];

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $context->set($tenant);

            try {
                $onLeave = $targets->employeeIdsOnLeave($now)->all();

                $records = AttendanceRecord::query()
                    ->onDate($now)
                    ->whereNotNull('clock_in')
                    ->whereNull('clock_out')
                    ->whereNotNull('expected_end')
                    ->whereNotIn('employee_id', $onLeave)
                    ->with('employee')
                    ->get();

                foreach ($records as $record) {
                    $userId = $record->employee?->user_id;
                    if ($userId !== null && $now->greaterThanOrEqualTo($this->dueAt($record))) {
                        $userIds[$userId] = true;
                    }
                }
            } catch (\Throwable $e) {
                // One bad tenant must not silence everyone after it (AK-REL-04).
                report($e);
                $this->error("Clock-out push failed for tenant {$tenant->id}: {$e->getMessage()}");
            }
        }

        $context->set(null);

        $today = $now->toDateString();
        $subscriptions = PushSubscription::query()
            ->whereIn('user_id', array_keys($userIds))
            ->where(fn ($q) => $q->whereNull('reminded_on')->orWhereDate('reminded_on', '<', $today))
            ->get();

        $accepted = $subscriptions->isEmpty() ? [] : $push->send($subscriptions, [
            'title' => self::TITLE,
            'body' => self::BODY,
            'url' => route('app.screen', 'attendance'),
            'tag' => 'clock-out-'.$today,
        ]);

        PushSubscription::query()->whereKey(array_map(fn (PushSubscription $s) => $s->id, $accepted))->update(['reminded_on' => $today]);

        $this->info('Clock-out reminders pushed: '.count($accepted).'.');

        return self::SUCCESS;
    }

    /**
     * 19:00 on the record's day, or the shift end when that is later. An overnight shift's
     * end falls on the next day, so it is never due on the day it started.
     */
    private function dueAt(AttendanceRecord $record): Carbon
    {
        $day = Carbon::parse($record->date);
        $earliest = $day->copy()->setTimeFromTimeString(self::EARLIEST);
        $end = $day->copy()->setTimeFromTimeString((string) $record->expected_end);

        if ($record->expected_start !== null && $record->expected_start > $record->expected_end) {
            $end->addDay();
        }

        return $end->greaterThan($earliest) ? $end : $earliest;
    }
}
