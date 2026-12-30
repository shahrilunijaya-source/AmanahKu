<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\ScheduleHealth;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Every job in the schedule is listed on the super-admin console, run or not. A job with
 * no run turns overdue after its first due time since the feature went live, and a
 * scheduler that ran nothing for 15 minutes is called out at the top.
 */
class ScheduleHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function finish(Event $event, int $exitCode = 0): void
    {
        $event->exitCode = $exitCode;
        Events::dispatch(new ScheduledTaskFinished($event, 1.0));
    }

    /** @return array<string, array{name: string, label: string, label_ms: string, ran_at: ?Carbon, ok: bool, overdue: bool}> */
    private function jobs(): array
    {
        return collect(ScheduleHealth::report()['jobs'])->keyBy('name')->all();
    }

    private function superAdmin(): User
    {
        $admin = User::create(['name' => 'Platform', 'email' => 'super@example.com', 'password' => Hash::make('password')]);
        $admin->forceFill(['is_super_admin' => true])->save();

        return $admin;
    }

    public function test_every_scheduled_job_is_listed_with_a_plain_name_before_any_run(): void
    {
        Carbon::setTestNow('2027-01-05 09:00');

        $jobs = $this->jobs();

        foreach (['leave:carry-forward', 'attendance:auto-clock-out', 'calendar:pull', 'hr:yearly-setup-reminder', 'error-events:prune'] as $name) {
            $this->assertArrayHasKey($name, $jobs);
            $this->assertNull($jobs[$name]['ran_at']);
            $this->assertFalse($jobs[$name]['overdue'], "{$name} is not due yet");
        }
        $this->assertSame('Automatic clock out', $jobs['attendance:auto-clock-out']['label']);
        $this->assertSame('Keluar automatik', $jobs['attendance:auto-clock-out']['label_ms']);
    }

    public function test_a_job_that_never_ran_is_overdue_after_its_first_due_time_since_go_live(): void
    {
        Carbon::setTestNow('2027-01-05 09:00');
        ScheduleHealth::report(); // the console's first look stamps "since"

        Carbon::setTestNow('2027-01-05 23:59');
        $this->assertFalse($this->jobs()['attendance:auto-clock-out']['overdue']);

        Carbon::setTestNow('2027-01-06 00:15');
        $jobs = $this->jobs();
        $this->assertTrue($jobs['attendance:auto-clock-out']['overdue']);
        $this->assertTrue($jobs['calendar:pull']['overdue']);
        // A yearly job is not overdue until its own first date comes round.
        $this->assertFalse($jobs['leave:carry-forward']['overdue']);
    }

    public function test_a_finished_run_is_recorded_and_goes_overdue_after_its_next_due_time(): void
    {
        Carbon::setTestNow('2027-01-05 08:00:10');
        $this->finish((new Schedule)->command('digest:weekly')->weeklyOn(1, '08:00'));
        $this->finish((new Schedule)->command('management:digest')->dailyAt('08:00'));

        $this->assertSame('2027-01-05 08:00', $this->jobs()['management:digest']['ran_at']->format('Y-m-d H:i'));
        Storage::disk('local')->assertExists('schedule-health.json');

        Carbon::setTestNow('2027-01-06 08:10');
        $this->assertFalse($this->jobs()['management:digest']['overdue'], 'inside the grace period');

        Carbon::setTestNow('2027-01-06 08:20');
        $this->assertTrue($this->jobs()['management:digest']['overdue']);
    }

    public function test_the_windowed_reminder_is_only_overdue_after_a_day(): void
    {
        Carbon::setTestNow('2027-01-05 22:00');
        $this->finish((new Schedule)->command('attendance:remind')->everyFiveMinutes()->between('6:00', '22:00'));

        Carbon::setTestNow('2027-01-06 05:59');
        $this->assertFalse($this->jobs()['attendance:remind']['overdue']);

        Carbon::setTestNow('2027-01-06 22:05');
        $this->assertTrue($this->jobs()['attendance:remind']['overdue']);
    }

    public function test_a_non_zero_exit_or_exception_is_failed_and_a_closure_uses_its_name(): void
    {
        $schedule = new Schedule;
        $this->finish($schedule->command('leave:carry-forward')->yearlyOn(1, 1, '01:00'), 1);
        Events::dispatch(new ScheduledTaskFailed($schedule->call(fn () => null)->dailyAt('03:00')->name('error-events:prune'), new \RuntimeException('boom')));

        $this->assertFalse($this->jobs()['leave:carry-forward']['ok']);
        $this->assertFalse($this->jobs()['error-events:prune']['ok']);
    }

    public function test_quiet_scheduler_is_called_out_after_fifteen_minutes(): void
    {
        Carbon::setTestNow('2027-01-05 09:00');
        $this->assertFalse(ScheduleHealth::report()['quiet'], 'just went live');

        Carbon::setTestNow('2027-01-05 09:16');
        $this->assertTrue(ScheduleHealth::report()['quiet']);

        $this->finish((new Schedule)->command('calendar:pull')->everyFiveMinutes());
        $this->assertFalse(ScheduleHealth::report()['quiet']);

        Carbon::setTestNow('2027-01-05 09:32');
        $this->assertTrue(ScheduleHealth::report()['quiet']);
    }

    public function test_console_shows_plain_names_never_run_jobs_and_the_quiet_warning(): void
    {
        $admin = $this->superAdmin();

        Carbon::setTestNow('2027-01-05 09:00');
        $this->actingAs($admin)->get(route('superadmin.companies.index'))
            ->assertOk()
            ->assertSee('Scheduled jobs')
            ->assertSee('Automatic clock out')
            ->assertSee('attendance:auto-clock-out')
            ->assertSee('No run recorded yet · Belum pernah berjalan')
            ->assertSee('Waiting · Menunggu')
            ->assertDontSee('data-schedule-quiet', false);

        Carbon::setTestNow('2027-01-06 01:00');
        $this->finish((new Schedule)->command('leave:carry-forward')->yearlyOn(1, 1, '01:00'), 1);
        Carbon::setTestNow('2027-01-06 01:30');

        $this->actingAs($admin)->get(route('superadmin.companies.index'))
            ->assertOk()
            ->assertSee('data-schedule-quiet', false)
            ->assertSee('No job has run in the last 15 minutes · Tiada tugas berjalan dalam 15 minit lepas')
            ->assertSee('Cron pelayan mungkin tidak berjalan')
            ->assertSee('Failed · Gagal')
            ->assertSee('Overdue · Lewat');
    }
}
