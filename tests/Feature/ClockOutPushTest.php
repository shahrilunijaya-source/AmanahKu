<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PushSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\WebPushSender;
use App\Tenancy\CurrentTenant;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Minishlink\WebPush\VAPID;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * The evening clock-out Web Push: who gets it, when, how often, and what the push services
 * see. The push services themselves are a mocked HTTP client; the encryption and VAPID
 * signing in between are the real library.
 */
class ClockOutPushTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private Employee $employee;

    /** @var list<array{request: RequestInterface}> */
    private array $sent = [];

    private MockHandler $pushService;

    protected function setUp(): void
    {
        parent::setUp();

        $keys = VAPID::createVapidKeys();
        config([
            'services.webpush.public_key' => $keys['publicKey'],
            'services.webpush.private_key' => $keys['privateKey'],
            'services.webpush.subject' => 'mailto:it@example.com',
        ]);

        $this->pushService = new MockHandler;
        $stack = HandlerStack::create($this->pushService);
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(WebPushSender::class, new WebPushSender(new Client(['handler' => $stack])));

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->user = User::create(['name' => 'Clocker', 'email' => 'clocker@example.com', 'password' => Hash::make('password')]);
        $this->user->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        $this->employee = Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->user->id,
            'name' => 'Clocker', 'status' => 'active', 'workload' => 'green',
        ]);
    }

    public function test_after_19_00_a_staff_member_still_clocked_in_gets_one_push(): void
    {
        $this->openRecord('2026-07-15', end: '18:00');
        $device = $this->subscribe();

        $this->runAt('2026-07-15 19:00:00', accepts: 1);

        $this->assertCount(1, $this->sent);
        $this->assertSame('2026-07-15', $device->fresh()->reminded_on?->toDateString());
    }

    public function test_nothing_before_19_00_even_when_the_shift_ended_earlier(): void
    {
        $this->openRecord('2026-07-15', end: '17:30');
        $this->subscribe();

        $this->runAt('2026-07-15 18:59:00');

        $this->assertCount(0, $this->sent);
    }

    public function test_a_shift_ending_after_19_00_is_reminded_after_its_own_end(): void
    {
        $this->openRecord('2026-07-15', start: '12:00', end: '21:00');
        $this->subscribe();

        $this->runAt('2026-07-15 20:55:00');
        $this->assertCount(0, $this->sent);

        $this->runAt('2026-07-15 21:00:00', accepts: 1);
        $this->assertCount(1, $this->sent);
    }

    public function test_once_a_day_per_device(): void
    {
        $this->openRecord('2026-07-15', end: '18:00');
        $this->subscribe();

        $this->runAt('2026-07-15 19:00:00', accepts: 1);
        $this->runAt('2026-07-15 19:05:00');
        $this->runAt('2026-07-15 23:55:00');

        $this->assertCount(1, $this->sent);
    }

    public function test_every_device_of_the_person_gets_it(): void
    {
        $this->openRecord('2026-07-15', end: '18:00');
        $this->subscribe('https://fcm.googleapis.com/fcm/send/phone');
        $this->subscribe('https://web.push.apple.com/QGiphone');

        $this->runAt('2026-07-15 19:00:00', accepts: 2);

        $this->assertCount(2, $this->sent);
    }

    public function test_nobody_already_clocked_out(): void
    {
        $this->openRecord('2026-07-15', end: '18:00', overrides: ['clock_out' => '18:10:00']);
        $this->subscribe();

        $this->runAt('2026-07-15 19:30:00');

        $this->assertCount(0, $this->sent);
    }

    public function test_nobody_without_a_clock_in(): void
    {
        $this->openRecord('2026-07-15', end: '18:00', overrides: ['clock_in' => null]);
        $this->subscribe();

        $this->runAt('2026-07-15 19:30:00');

        $this->assertCount(0, $this->sent);
    }

    public function test_nobody_on_approved_leave_today(): void
    {
        $this->openRecord('2026-07-15', end: '18:00');
        $this->subscribe();
        app(CurrentTenant::class)->set($this->tenant);
        LeaveRequest::create([
            'employee_id' => $this->employee->id, 'date_from' => '2026-07-15', 'date_to' => '2026-07-15',
            'days' => 1, 'status' => 'approved',
        ]);
        app(CurrentTenant::class)->set(null);

        $this->runAt('2026-07-15 19:30:00');

        $this->assertCount(0, $this->sent);
    }

    /** Yesterday's forgotten record is the 23:59 close's job, not this reminder's. */
    public function test_only_todays_record_counts(): void
    {
        $this->openRecord('2026-07-14', end: '18:00');
        $this->subscribe();

        $this->runAt('2026-07-15 19:30:00');

        $this->assertCount(0, $this->sent);
    }

    /** Clock-exempt staff have no shift end; the bell and the 23:59 close leave them alone too. */
    public function test_clock_exempt_staff_are_left_alone(): void
    {
        $this->openRecord('2026-07-15', end: null);
        $this->subscribe();

        $this->runAt('2026-07-15 19:30:00');

        $this->assertCount(0, $this->sent);
    }

    public function test_without_the_vapid_settings_the_feature_stays_quietly_off(): void
    {
        config(['services.webpush.private_key' => null]);
        $this->openRecord('2026-07-15', end: '18:00');
        $this->subscribe();

        Carbon::setTestNow('2026-07-15 19:30:00');
        $this->artisan('attendance:clock-out-push')->expectsOutput('Web Push is not configured; nothing sent.')->assertSuccessful();

        $this->assertCount(0, $this->sent);
    }

    /** What reaches the push service: signed, encrypted, and nothing personal in the plain parts. */
    public function test_the_push_is_vapid_signed_encrypted_and_short_lived(): void
    {
        $this->openRecord('2026-07-15', end: '18:00');
        $this->subscribe();

        $this->runAt('2026-07-15 19:00:00', accepts: 1);

        $request = $this->sent[0]['request'];
        $this->assertStringStartsWith('vapid t=', $request->getHeaderLine('Authorization'));
        $this->assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
        $this->assertSame('3600', $request->getHeaderLine('TTL'));
        $this->assertSame('high', $request->getHeaderLine('Urgency'));
        $body = (string) $request->getBody();
        $this->assertNotSame('', $body);
        $this->assertStringNotContainsString('Clock-out reminder', $body);
        $this->assertStringNotContainsString('Clocker', $body);
    }

    public function test_the_payload_holds_no_pay_or_personal_details(): void
    {
        $captured = null;
        $this->app->instance(WebPushSender::class, new class($captured) extends WebPushSender
        {
            /** @param  array<string, string>|null  $captured */
            public function __construct(public ?array &$captured) {}

            public function send(iterable $subscriptions, array $payload): array
            {
                $this->captured = $payload;

                return [...$subscriptions];
            }
        });
        $this->openRecord('2026-07-15', end: '18:00');
        $this->subscribe();

        Carbon::setTestNow('2026-07-15 19:00:00');
        $this->artisan('attendance:clock-out-push')->assertSuccessful();

        $this->assertSame([
            'title' => 'Clock-out reminder',
            'body' => 'You are still clocked in. Tap to clock out.',
            'url' => route('app.screen', 'attendance'),
            'tag' => 'clock-out-2026-07-15',
        ], $captured);
    }

    public function test_a_dead_subscription_is_removed(): void
    {
        $this->openRecord('2026-07-15', end: '18:00');
        $device = $this->subscribe();
        $this->pushService->append(new Response(410));

        Carbon::setTestNow('2026-07-15 19:00:00');
        $this->artisan('attendance:clock-out-push')->assertSuccessful();

        $this->assertNull($device->fresh());
    }

    /** A device whose stored keys cannot be encrypted to costs only itself. */
    public function test_one_broken_subscription_does_not_stop_the_others(): void
    {
        $this->openRecord('2026-07-15', end: '18:00');
        $broken = $this->subscribe('https://fcm.googleapis.com/fcm/send/broken');
        $broken->update(['public_key' => 'not-a-key']);
        $good = $this->subscribe('https://fcm.googleapis.com/fcm/send/good');

        $this->runAt('2026-07-15 19:00:00', accepts: 1);

        $this->assertNull($broken->fresh());
        $this->assertSame('2026-07-15', $good->fresh()->reminded_on?->toDateString());
        $this->assertCount(1, $this->sent);
    }

    /** A push service hiccup is retried on the next five-minute run, not counted as sent. */
    public function test_a_failed_send_is_tried_again_later(): void
    {
        $this->openRecord('2026-07-15', end: '18:00');
        $device = $this->subscribe();
        $this->pushService->append(new Response(500));

        Carbon::setTestNow('2026-07-15 19:00:00');
        $this->artisan('attendance:clock-out-push')->assertSuccessful();
        $this->assertNull($device->fresh()->reminded_on);

        $this->runAt('2026-07-15 19:05:00', accepts: 1);
        $this->assertSame('2026-07-15', $device->fresh()->reminded_on?->toDateString());
    }

    public function test_the_schedule_runs_it_every_five_minutes_in_the_evening(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'attendance:clock-out-push'));

        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
    }

    // --- helpers -----------------------------------------------------------------------

    /** @param  array<string, mixed>  $overrides */
    private function openRecord(string $date, ?string $end, string $start = '09:00', array $overrides = []): AttendanceRecord
    {
        app(CurrentTenant::class)->set($this->tenant);
        $record = AttendanceRecord::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'date' => $date,
            'clock_in' => '09:00:00',
            'expected_start' => $end === null ? null : $start,
            'expected_end' => $end,
            'status' => 'on_time',
        ], $overrides));
        app(CurrentTenant::class)->set(null);

        return $record;
    }

    /** A subscription with a real P-256 key pair, so the library can actually encrypt to it. */
    private function subscribe(string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc'): PushSubscription
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($key)['ec'];
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return PushSubscription::create([
            'user_id' => $this->user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => $b64("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)),
            'auth_token' => $b64(random_bytes(16)),
        ]);
    }

    private function runAt(string $at, int $accepts = 0): void
    {
        for ($i = 0; $i < $accepts; $i++) {
            $this->pushService->append(new Response(201));
        }
        Carbon::setTestNow($at);
        $this->artisan('attendance:clock-out-push')->assertSuccessful();
    }
}
