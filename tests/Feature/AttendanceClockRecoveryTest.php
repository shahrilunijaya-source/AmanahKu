<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\ErrorEvent;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Js;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A clock page left open for hours, a selfie the host will not take, and a punch that never
 * got its answer: each must end with the staff member knowing they have not clocked yet,
 * never on a bare error page and never on a success the server did not give.
 */
class AttendanceClockRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        // The captured reference is static; one left by an earlier test suppresses the capture.
        ErrorEvent::forgetCurrentReference();

        $this->travelTo(CarbonImmutable::parse('2026-07-15 19:05:00'));

        $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'initials' => 'AL']);
        $this->user = User::create([
            'name' => 'Test User',
            'email' => 'user@example.com',
            'password' => Hash::make('password'),
        ]);
        $this->user->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        Employee::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'name' => 'Test User',
            'status' => 'active',
            'workload' => 'green',
        ]);
    }

    public function test_token_endpoint_hands_a_signed_in_staff_member_the_current_session_token(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_tenant' => $this->tenant->id, '_token' => 'fresh-token'])
            ->getJson('/app/attendance/token');

        $response->assertOk()->assertExactJson(['token' => 'fresh-token']);
    }

    /** The page reads a 401 as "signed out" and offers to sign in again, sending nothing. */
    public function test_token_endpoint_answers_401_once_the_session_is_gone(): void
    {
        $this->getJson('/app/attendance/token')->assertUnauthorized();
    }

    /** A remembered sign-in comes back without its workspace; the page reads the redirect as signed out. */
    public function test_token_endpoint_redirects_when_the_session_lost_its_workspace(): void
    {
        $this->actingAs($this->user)->getJson('/app/attendance/token')->assertRedirect(route('tenant.select'));
    }

    public function test_a_stale_token_on_the_clock_form_lands_back_on_the_clock_screen_with_a_reason(): void
    {
        $response = $this->postToClockThrowing(new TokenMismatchException('CSRF token mismatch.'), ['action' => 'out']);

        $response->assertRedirect(route('app.screen', 'attendance'));
        $response->assertSessionHas('error', 'Your session had expired, so you have not clocked out yet. Clock out again.');
        // The refusal is still on the record for whoever investigates "my punch vanished".
        $this->assertSame(1, ErrorEvent::count());
    }

    public function test_a_body_over_the_host_limit_lands_back_on_the_clock_screen_with_a_reason(): void
    {
        $response = $this->postToClockThrowing(new PostTooLargeException, ['action' => 'in']);

        $response->assertRedirect(route('app.screen', 'attendance'));
        $response->assertSessionHas('error', 'That selfie was too large to send, so you have not clocked in yet. Clock in again with the camera on this screen.');
    }

    /** Only the clock form is rerouted; every other stale form keeps Laravel's own 419. */
    public function test_a_stale_token_elsewhere_keeps_the_ordinary_419(): void
    {
        Route::post('/app/some-other-form', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $this->actingAs($this->user)->post('/app/some-other-form')->assertStatus(419);
    }

    /** Signing back in after an expired session goes straight back to the clock screen. */
    public function test_entering_the_workspace_returns_to_the_screen_that_was_asked_for(): void
    {
        $this->actingAs($this->user)->get('/app/attendance')->assertRedirect(route('tenant.select'));

        $this->get(route('tenant.enter', $this->tenant))->assertRedirect(route('app.screen', 'attendance'));
        // Used once: the next time the workspace is entered, it is the dashboard again.
        $this->get(route('tenant.enter', $this->tenant))->assertRedirect(route('app.screen', 'dash'));
    }

    /**
     * Laravel 13 lets a same-origin browser post through on its Sec-Fetch-Site header even
     * with a dead token, so a clock-out from a page left open past a remembered sign-in
     * reaches the workspace check instead of a 419. It must come back to the clock screen,
     * not the dashboard, and must not have punched.
     */
    public function test_a_clock_post_that_lost_its_workspace_comes_back_to_the_clock_screen(): void
    {
        $this->actingAs($this->user)
            ->from('/app/attendance')
            ->post('/app/attendance/clock', ['action' => 'out'])
            ->assertRedirect(route('tenant.select'));

        $this->get(route('tenant.enter', $this->tenant))->assertRedirect('/app/attendance');
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_a_json_call_without_a_workspace_does_not_become_the_return_screen(): void
    {
        $this->actingAs($this->user)->getJson('/app/attendance/token');

        $this->get(route('tenant.enter', $this->tenant))->assertRedirect(route('app.screen', 'dash'));
    }

    /** Smoke check: PHPUnit cannot run the screen's script, only prove it is wired in. */
    public function test_screen_ships_the_fresh_token_send_and_the_not_clocked_line(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/attendance');

        $response->assertOk();
        $response->assertSee('tokenUrl: '.Js::from(route('attendance.token')), false);
        $response->assertSee('this.send();', false);
        $response->assertSee("sessionStorage.setItem('amanahku:clock-send', this.action)", false);
        $response->assertSee('notSentText($store.ui.lang)', false);
        $response->assertSee('@click.self="cancelSheet()"', false);
        $response->assertSee('serverAnswered: false', false);
    }

    /** The selfie budget follows the host's real upload ceiling, with headroom, never the 4MB app rule. */
    public function test_screen_caps_the_selfie_under_the_hosts_upload_ceiling(): void
    {
        $budget = (int) floor(min(UploadedFile::getMaxFilesize(), 4096 * 1024) * 0.9);

        $this->actingAs($this->user)
            ->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/attendance')
            ->assertSee('photoBudget: '.$budget.',', false);

        $this->assertLessThan(4096 * 1024, $budget);
    }

    public function test_a_refused_punch_is_reported_as_answered_not_lost(): void
    {
        $this->actingAs($this->user)
            ->withSession(['current_tenant' => $this->tenant->id])
            ->post('/app/attendance/clock', ['action' => 'in', 'latitude' => 3.1, 'longitude' => 101.6])
            ->assertSessionHas('attendance_photo');

        $this->get('/app/attendance')->assertSee('serverAnswered: true', false);
    }

    /**
     * The test environment skips CSRF and the post-size check, so the refusal is raised by a
     * middleware placed in front of the real clock route instead.
     *
     * @param  array<string, mixed>  $payload
     */
    private function postToClockThrowing(\Throwable $e, array $payload): TestResponse
    {
        Route::getRoutes()->getByName('attendance.clock')
            ->middleware(ThrowingMiddleware::class);
        ThrowingMiddleware::$throw = $e;

        return $this->actingAs($this->user)
            ->withSession(['current_tenant' => $this->tenant->id])
            ->post('/app/attendance/clock', $payload);
    }
}

/** Test-only: raises the refusal a real CSRF or post-size check would. */
class ThrowingMiddleware
{
    public static ?\Throwable $throw = null;

    public function handle(mixed $request, \Closure $next): mixed
    {
        throw self::$throw;
    }
}
