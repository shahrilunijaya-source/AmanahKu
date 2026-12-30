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

/** Every scheduled run is remembered on the private disk and shown, with an overdue mark, on the super-admin console. */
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

    /** @return array<string, array{name: string, ran_at: Carbon, ok: bool, overdue: bool}> */
    private function rows(): array
    {
        return collect(ScheduleHealth::rows())->keyBy('name')->all();
    }

    public function test_a_finished_run_is_recorded_by_command_name(): void
    {
        Carbon::setTestNow('2027-01-01 02:00:30');
        $this->finish((new Schedule)->command('leave:accrue')->monthlyOn(1, '02:00'));

        $row = $this->rows()['leave:accrue'];
        $this->assertTrue($row['ok']);
        $this->assertFalse($row['overdue']);
        $this->assertSame('2027-01-01 02:00', $row['ran_at']->format('Y-m-d H:i'));
        Storage::disk('local')->assertExists('schedule-health.json');
    }

    public function test_a_job_past_its_next_due_time_is_overdue(): void
    {
        Carbon::setTestNow('2027-01-05 08:00:10');
        $this->finish((new Schedule)->command('digest:weekly')->dailyAt('08:00'));

        Carbon::setTestNow('2027-01-06 08:10');
        $this->assertFalse($this->rows()['digest:weekly']['overdue'], 'inside the grace period');

        Carbon::setTestNow('2027-01-06 08:20');
        $this->assertTrue($this->rows()['digest:weekly']['overdue']);
    }

    public function test_a_windowed_job_is_only_overdue_after_a_day(): void
    {
        Carbon::setTestNow('2027-01-05 22:00');
        $this->finish((new Schedule)->command('attendance:remind')->everyFiveMinutes()->between('6:00', '22:00'));

        Carbon::setTestNow('2027-01-06 05:59');
        $this->assertFalse($this->rows()['attendance:remind']['overdue']);

        Carbon::setTestNow('2027-01-06 22:05');
        $this->assertTrue($this->rows()['attendance:remind']['overdue']);
    }

    public function test_a_non_zero_exit_or_exception_is_failed_and_a_closure_uses_its_name(): void
    {
        $schedule = new Schedule;
        $this->finish($schedule->command('leave:carry-forward')->yearlyOn(1, 1, '01:00'), 1);

        $prune = $schedule->call(fn () => null)->dailyAt('03:00')->name('error-events:prune');
        Events::dispatch(new ScheduledTaskFailed($prune, new \RuntimeException('boom')));

        $this->assertFalse($this->rows()['leave:carry-forward']['ok']);
        $this->assertFalse($this->rows()['error-events:prune']['ok']);
    }

    public function test_console_lists_jobs_and_marks_problems(): void
    {
        $admin = User::create(['name' => 'Platform', 'email' => 'super@example.com', 'password' => Hash::make('password')]);
        $admin->forceFill(['is_super_admin' => true])->save();

        $this->actingAs($admin)->get(route('superadmin.companies.index'))
            ->assertOk()->assertSee('Scheduled jobs')->assertSee('No job has reported yet');

        Carbon::setTestNow('2027-01-05 08:00');
        $schedule = new Schedule;
        $this->finish($schedule->command('digest:weekly')->dailyAt('08:00'));
        $this->finish($schedule->command('leave:carry-forward')->yearlyOn(1, 1, '01:00'), 1);

        $this->actingAs($admin)->get(route('superadmin.companies.index'))
            ->assertOk()
            ->assertSee('digest:weekly')
            ->assertSee('05/01/2027 08:00')
            ->assertSee('Failed · Gagal')
            ->assertSee('1 need a look');
    }
}
