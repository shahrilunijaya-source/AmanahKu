<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Support\WebPushSender;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Saves or forgets this browser's Web Push subscription for the signed-in user. The page
 * sends it after the person turned reminders on, and again on later visits so a renewed
 * endpoint replaces the old one.
 */
class PushSubscriptionController extends Controller
{
    private const MAX_PER_USER = 10;

    public function store(Request $request): Response
    {
        abort_unless(WebPushSender::configured(), 404);

        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:2048', 'url:https', function (string $attribute, string $value, \Closure $fail): void {
                if (! WebPushSender::isAllowedEndpoint($value)) {
                    $fail('That push service is not supported.');
                }
            }],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'contentEncoding' => ['nullable', 'in:aesgcm,aes128gcm'],
        ]);

        if (! WebPushSender::hasValidKeys($validated['keys']['p256dh'], $validated['keys']['auth'])) {
            throw ValidationException::withMessages(['keys' => 'Those push keys are not valid.']);
        }

        // updateOrCreate on the hash: the same browser re-sending its subscription, or a
        // device passed to another account, ends up as one row owned by whoever sent it.
        PushSubscription::updateOrCreate(
            ['endpoint_hash' => PushSubscription::hashEndpoint($validated['endpoint'])],
            [
                'user_id' => $request->user()->id,
                'endpoint' => $validated['endpoint'],
                'public_key' => $validated['keys']['p256dh'],
                'auth_token' => $validated['keys']['auth'],
                'content_encoding' => $validated['contentEncoding'] ?? 'aes128gcm',
            ],
        );

        // A person has a handful of devices, not hundreds: keep the newest few.
        PushSubscription::query()->where('user_id', $request->user()->id)
            ->orderByDesc('updated_at')->orderByDesc('id')->skip(self::MAX_PER_USER)->take(PHP_INT_MAX)
            ->get()->each->delete();

        return response()->noContent();
    }

    public function destroy(Request $request): Response
    {
        $validated = $request->validate(['endpoint' => ['required', 'string', 'max:2048']]);

        PushSubscription::query()
            ->where('user_id', $request->user()->id)
            ->where('endpoint_hash', PushSubscription::hashEndpoint($validated['endpoint']))
            ->delete();

        return response()->noContent();
    }
}
