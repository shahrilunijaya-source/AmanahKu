<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PushSubscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

/** Saving and forgetting a browser's push subscription, and turning the feature on and off. */
class PushSubscriptionEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $keys = VAPID::createVapidKeys();
        config([
            'services.webpush.public_key' => $keys['publicKey'],
            'services.webpush.private_key' => $keys['privateKey'],
            'services.webpush.subject' => 'mailto:it@example.com',
        ]);

        $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'initials' => 'AL']);
        $this->user = $this->member('a@example.com');
    }

    public function test_a_staff_member_saves_this_browsers_subscription(): void
    {
        $this->subscribeAs($this->user, 'https://fcm.googleapis.com/fcm/send/abc')->assertNoContent();

        $row = PushSubscription::sole();
        $this->assertSame($this->user->id, $row->user_id);
        $this->assertSame(self::keys()['p256dh'], $row->public_key);
        $this->assertSame(self::keys()['auth'], $row->auth_token);
        $this->assertSame('aes128gcm', $row->content_encoding);
    }

    public function test_sending_the_same_subscription_again_keeps_one_row(): void
    {
        $this->subscribeAs($this->user, 'https://web.push.apple.com/QGabc');
        $renewed = self::keys(seed: 'renewed');
        $this->subscribeAs($this->user, 'https://web.push.apple.com/QGabc', $renewed);

        $this->assertSame(1, PushSubscription::count());
        $this->assertSame($renewed['p256dh'], PushSubscription::sole()->public_key);
    }

    /** The server POSTs to the endpoint, so only real push services are accepted. */
    public function test_an_endpoint_that_is_not_a_push_service_is_refused(): void
    {
        foreach ([
            'http://fcm.googleapis.com/x',
            'https://169.254.169.254/latest',
            'https://evil.example/fcm.googleapis.com',
            'https://fcm.googleapis.com.evil.example/x',
            'https://fcm.googleapis.com:8443/x',
            'https://user:pass@fcm.googleapis.com/x',
        ] as $endpoint) {
            $this->subscribeAs($this->user, $endpoint)->assertJsonValidationErrors('endpoint');
        }

        $this->assertSame(0, PushSubscription::count());
    }

    public function test_keys_the_browser_could_not_have_made_are_refused(): void
    {
        $this->subscribeAs($this->user, 'https://fcm.googleapis.com/fcm/send/abc', ['p256dh' => 'pub', 'auth' => 'auth'])
            ->assertJsonValidationErrors('keys');

        $this->assertSame(0, PushSubscription::count());
    }

    public function test_a_person_keeps_at_most_ten_devices(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->travel(1)->minutes();
            $this->subscribeAs($this->user, 'https://fcm.googleapis.com/fcm/send/device-'.$i)->assertNoContent();
        }

        $this->assertSame(10, PushSubscription::count());
        $this->assertFalse(PushSubscription::where('endpoint', 'like', '%/device-1')->exists());
        $this->assertTrue(PushSubscription::where('endpoint', 'like', '%/device-12')->exists());
    }

    public function test_turning_it_off_forgets_only_that_persons_subscription(): void
    {
        $other = $this->member('b@example.com');
        $this->subscribeAs($this->user, 'https://fcm.googleapis.com/fcm/send/mine');
        $this->subscribeAs($other, 'https://fcm.googleapis.com/fcm/send/theirs');

        $this->actingAs($this->user)->withSession(['current_tenant' => $this->tenant->id])
            ->postJson('/app/push-subscriptions/delete', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/theirs'])->assertNoContent();
        $this->actingAs($this->user)->withSession(['current_tenant' => $this->tenant->id])
            ->postJson('/app/push-subscriptions/delete', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/mine'])->assertNoContent();

        $this->assertSame(['https://fcm.googleapis.com/fcm/send/theirs'], PushSubscription::pluck('endpoint')->all());
    }

    public function test_signed_out_cannot_subscribe(): void
    {
        $this->postJson('/app/push-subscriptions', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc'])->assertUnauthorized();
    }

    public function test_without_the_vapid_settings_nothing_is_saved_and_the_page_offers_no_push(): void
    {
        config(['services.webpush.subject' => null]);

        $this->subscribeAs($this->user, 'https://fcm.googleapis.com/fcm/send/abc')->assertNotFound();
        $this->actingAs($this->user)->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/attendance')->assertDontSee('name="webpush-key"', false);
    }

    /** The page carries the public key only; the private key never reaches a browser. */
    public function test_with_the_settings_the_page_carries_the_public_key_only(): void
    {
        $response = $this->actingAs($this->user)->withSession(['current_tenant' => $this->tenant->id])->get('/app/attendance');

        $response->assertSee('<meta name="webpush-key" content="'.config('services.webpush.public_key').'"', false);
        $response->assertDontSee((string) config('services.webpush.private_key'), false);
    }

    private function member(string $email): User
    {
        $user = User::create(['name' => 'Member', 'email' => $email, 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => 'Member', 'status' => 'active', 'workload' => 'green']);

        return $user;
    }

    /**
     * Keys shaped like a browser's: a 65-byte uncompressed P-256 point and a 16-byte secret.
     *
     * @return array{p256dh: string, auth: string}
     */
    private static function keys(string $seed = 'default'): array
    {
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return ['p256dh' => $b64("\x04".substr(hash('sha512', $seed, true), 0, 64)), 'auth' => $b64(substr(md5($seed, true), 0, 16))];
    }

    /** @param  array<string, string>|null  $keys */
    private function subscribeAs(User $user, string $endpoint, ?array $keys = null): TestResponse
    {
        $keys ??= self::keys();

        return $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id])
            ->postJson('/app/push-subscriptions', ['endpoint' => $endpoint, 'keys' => $keys, 'contentEncoding' => 'aes128gcm']);
    }
}
