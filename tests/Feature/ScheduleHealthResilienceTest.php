<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ScheduledJobRun;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Recording job health must never stop the scheduler: whatever is wrong with the store
 * (or with files the old version used), every job due in the same minute still runs and
 * the super-admin console still opens.
 */
class ScheduleHealthResilienceTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    public static array $ran = [];

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        self::$ran = [];
        Storage::fake('local');
        $this->root = Storage::disk('local')->path('');
        Carbon::setTestNow('2027-01-04 08:00:00');

        // Only our jobs: three due at the same minute, so a throw after the first would skip the rest.
        $schedule = new Schedule(config('app.timezone'));
        foreach (['first', 'second', 'third'] as $name) {
            $schedule->call(function () use ($name) {
                self::$ran[] = $name;
            })->everyMinute()->name($name);
        }
        $this->app->instance(Schedule::class, $schedule);
    }

    protected function tearDown(): void
    {
        @chmod($this->root, 0775);
        @chmod($this->root.'schedule-health.json', 0664);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function assertAllJobsRan(): void
    {
        $this->artisan('schedule:run')->assertSuccessful();
        $this->assertSame(['first', 'second', 'third'], self::$ran);
    }

    private function assertConsoleOpens(): TestResponse
    {
        $admin = User::create(['name' => 'Platform', 'email' => 'super@example.com', 'password' => Hash::make('password')]);
        $admin->forceFill(['is_super_admin' => true])->save();

        return $this->actingAs($admin)->get(route('superadmin.companies.index'))->assertOk()->assertSee('Companies');
    }

    public function test_healthy_store_records_every_job(): void
    {
        $this->assertAllJobsRan();

        $this->assertSame(['first', 'second', 'third'], ScheduledJobRun::where('name', '!=', '*')->orderBy('name')->pluck('name')->all());
        $this->assertConsoleOpens()->assertSee('Automatic clock out')->assertDontSee('data-schedule-unknown', false);
    }

    public function test_broken_store_lets_every_job_run_and_console_says_status_unknown(): void
    {
        Schema::drop('scheduled_job_runs');
        Log::spy();

        $this->assertAllJobsRan();

        // The first failure is logged once; the two later jobs of the same run do not try (or wait) again.
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $m) => str_starts_with($m, 'Schedule health not recorded:'));

        $admin = User::create(['name' => 'Platform', 'email' => 'super@example.com', 'password' => Hash::make('password')]);
        $admin->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($admin)->get(route('superadmin.companies.index'))
            ->assertOk()
            ->assertSee('data-schedule-unknown', false)
            ->assertSee('status unknown · Tugas berjadual: status tidak diketahui')
            ->assertSee('Rekod tugas tidak dapat dibaca.');
    }

    public function test_read_only_file_does_not_matter(): void
    {
        file_put_contents($this->root.'schedule-health.json', '{}');
        chmod($this->root.'schedule-health.json', 0444);

        $this->assertAllJobsRan();
        $this->assertConsoleOpens();
    }

    public function test_read_only_folder_does_not_matter(): void
    {
        chmod($this->root, 0555);

        $this->assertAllJobsRan();
        $this->assertConsoleOpens();
    }

    public function test_broken_or_wrong_shape_json_does_not_matter(): void
    {
        file_put_contents($this->root.'schedule-health.json', '{"since":"not a date","runs":"x"');

        $this->assertAllJobsRan();
        $this->assertConsoleOpens();
    }

    public function test_missing_folder_does_not_matter(): void
    {
        rmdir($this->root);
        // Parent read-only too, so nothing can recreate it (the closest we get to a wrong owner).
        @chmod(dirname($this->root), 0555);

        try {
            $this->assertAllJobsRan();
            $this->assertConsoleOpens();
        } finally {
            @chmod(dirname($this->root), 0775);
            @mkdir($this->root, 0775, true);
        }
    }
}
