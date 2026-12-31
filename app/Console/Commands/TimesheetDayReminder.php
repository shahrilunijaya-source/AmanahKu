<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\Employee;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use App\Timesheet\DayReminder;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * The gentle daily timesheet bell: one row per person per working day, at 15 minutes before
 * their shift ends (18:00 at the latest), only while that day is not submitted.
 *
 * Bell only: no e-mail, and the row's dedupe key keeps phone alerts from picking it up
 * (NotificationController::unseen). Safe to run every five minutes and to run twice: the
 * per-day dedupe key makes a repeat a no-op. Tenant-aware like the other reminder commands.
 */
class TimesheetDayReminder extends Command
{
    protected $signature = 'timesheet:remind-day';

    protected $description = 'Bell-notify staff whose timesheet for today is not submitted, 15 minutes before their shift ends (18:00 at the latest).';

    /** Today's unread rows whose person no longer owes the day (leave approved after the bell): mark read. */
    private function clearUnowed(DayReminder $reminder, Carbon $now): void
    {
        $userIds = AppNotification::query()->where('dedupe_key', DayReminder::key($now))->whereNull('read_at')->pluck('user_id');

        if ($userIds->isEmpty()) {
            return;
        }

        $employees = Employee::query()->whereIn('user_id', $userIds)->with('tenant')->get();
        $stillOwing = $reminder->owing($employees, $now)->pluck('id')->all();

        foreach ($employees->reject(fn (Employee $e): bool => in_array($e->id, $stillOwing, true)) as $employee) {
            $reminder->clear($employee, $now);
        }
    }

    public function handle(CurrentTenant $context, DayReminder $reminder): int
    {
        $now = now();
        $sent = 0;

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $context->set($tenant);

            try {
                $alreadyHave = AppNotification::query()
                    ->where('dedupe_key', DayReminder::key($now))
                    ->pluck('user_id')
                    ->all();

                $this->clearUnowed($reminder, $now);

                $gotFridayReminder = $now->isFriday()
                    ? AppNotification::query()->where('title', TimesheetReminder::TITLE)->whereDate('created_at', $now->toDateString())->pluck('user_id')->all()
                    : [];

                $candidates = Employee::active()->attendanceTracked()
                    ->whereNotNull('user_id')
                    ->whereNotIn('user_id', array_merge($alreadyHave, $gotFridayReminder))
                    ->with(['branch', 'workSite', 'tenant'])
                    ->get()
                    ->filter(fn (Employee $e): bool => ($at = $reminder->bellTime($e, $now)) !== null && $now->format('H:i') >= $at);

                foreach ($reminder->owing($candidates, $now) as $employee) {
                    try {
                        $sent += (int) AppNotification::send(
                            $employee->user_id,
                            DayReminder::bellTitle($now),
                            DayReminder::BELL_BODY,
                            $reminder->url($now),
                            DayReminder::key($now),
                        );
                    } catch (UniqueConstraintViolationException) {
                        // Another run wrote this person's row between the check and the insert: it is there, carry on.
                    }
                }
            } catch (\Throwable $e) {
                report($e);
                $this->error("Timesheet day reminder failed for tenant {$tenant->id}: {$e->getMessage()}");
            }
        }

        $context->set(null);

        $this->info("Timesheet day reminders sent: {$sent}.");

        return self::SUCCESS;
    }
}
