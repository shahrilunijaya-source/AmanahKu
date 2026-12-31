<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\PushSubscription;
use GuzzleHttp\Client;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;

/**
 * Sends Web Push through the browser vendors' push services (Google FCM for Chrome and
 * Android, Apple for Home Screen web apps on iPhone, Mozilla, Microsoft). The VAPID keys
 * come from the environment only. Without all three settings the feature is off and
 * nothing is sent.
 */
class WebPushSender
{
    /** The push services a subscription may point at. Anything else is refused. */
    public const ALLOWED_HOSTS = [
        'fcm.googleapis.com',
        'android.googleapis.com',
        'push.apple.com',
        'push.services.mozilla.com',
        'notify.windows.com',
    ];

    public function __construct(private ?ClientInterface $client = null) {}

    public static function configured(): bool
    {
        return filled(config('services.webpush.public_key'))
            && filled(config('services.webpush.private_key'))
            && filled(config('services.webpush.subject'));
    }

    /**
     * The server would POST to whatever URL a browser hands over, so only the real push
     * services are accepted (no internal hosts, no plain http).
     */
    public static function isAllowedEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        $host = strtolower($parts['host'] ?? '');

        // No userinfo and no port other than 443: those are not how a push service looks.
        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        foreach (self::ALLOWED_HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The browser's encryption keys, checked the way the library will use them: p256dh an
     * uncompressed P-256 point (65 bytes, 0x04 first), auth 16 bytes. A malformed pair would
     * only fail later, inside the evening run.
     */
    public static function hasValidKeys(string $p256dh, string $auth): bool
    {
        $point = base64_decode(strtr($p256dh, '-_', '+/'), true);
        $secret = base64_decode(strtr($auth, '-_', '+/'), true);

        return is_string($point) && strlen($point) === 65 && $point[0] === "\x04"
            && is_string($secret) && strlen($secret) === 16;
    }

    /**
     * Send one notification to each subscription. Expired ones (the push service answered
     * 404 or 410) are deleted. Returns the subscriptions that were accepted.
     *
     * @param  iterable<PushSubscription>  $subscriptions
     * @param  array{title:string, body:string, url:string, tag:string}  $payload
     * @return list<PushSubscription>
     */
    public function send(iterable $subscriptions, array $payload): array
    {
        $push = new WebPush(
            ['VAPID' => [
                'subject' => (string) config('services.webpush.subject'),
                'publicKey' => (string) config('services.webpush.public_key'),
                'privateKey' => (string) config('services.webpush.private_key'),
            ]],
            // A reminder an hour late is useless, so the push services may drop it after that.
            ['TTL' => 3600, 'urgency' => 'high'],
            // Discovery would build a client with no timeout; one stuck push service must not hang the run.
            $this->client ?? new Client(['connect_timeout' => 5, 'timeout' => 10]),
        );
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $accepted = [];
        // One at a time, each on its own: a subscription that cannot be encrypted to or sent
        // must cost only itself, never everyone queued after it.
        foreach ($subscriptions as $subscription) {
            try {
                $push->queueNotification(Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'publicKey' => $subscription->public_key,
                    'authToken' => $subscription->auth_token,
                    'contentEncoding' => $subscription->content_encoding,
                ]), $body);

                foreach ($push->flush() as $report) {
                    if ($report->isSuccess()) {
                        $accepted[] = $subscription;
                    } elseif ($report->isSubscriptionExpired()) {
                        $subscription->delete();
                    } else {
                        // Status and host only: the endpoint path identifies the device.
                        logger()->warning('Web Push was refused by the push service.', [
                            'status' => $report->getResponse()?->getStatusCode() ?? 'transport error',
                            'host' => parse_url($subscription->endpoint, PHP_URL_HOST),
                            'subscription_id' => $subscription->id,
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                // Keys the library cannot use will never work: drop the row.
                logger()->warning('Web Push subscription could not be used and was removed.', ['subscription_id' => $subscription->id, 'error' => $e::class]);
                $subscription->delete();
            }
        }

        return $accepted;
    }
}
