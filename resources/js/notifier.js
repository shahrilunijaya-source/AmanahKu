const POLL_MS = 60_000;
const CURSOR_KEY = 'amanahku:lastNotificationId';
const PUSH_SYNC_KEY = 'amanahku:pushSynced';

/** The VAPID public key as the Uint8Array pushManager.subscribe() wants. */
function keyBytes(base64url) {
    const padded = (base64url + '='.repeat((4 - (base64url.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    return Uint8Array.from(atob(padded), (c) => c.charCodeAt(0));
}

function sameKey(buffer, bytes) {
    if (!buffer) {
        return false;
    }
    const current = new Uint8Array(buffer);
    return current.length === bytes.length && current.every((b, i) => b === bytes[i]);
}

/**
 * Raises OS-level notifications for new bells while the app is open.
 *
 * Polling fires while a tab or installed window is running, including when the browser is
 * minimised. With the app closed, only Web Push reaches the phone: when the server has VAPID
 * keys (the webpush-key meta tag), turning alerts on also subscribes this browser, and the
 * evening clock-out reminder arrives through public/sw.js.
 *
 * Alerts go through the service worker's showNotification() rather than `new Notification()`
 * because iOS has no such constructor; the worker path is the only one that works on every
 * platform.
 */
export function registerNotifier(Alpine) {
    Alpine.store('alerts', {
        permission: 'Notification' in window ? Notification.permission : 'unsupported',
        timer: null,
        pushMeta: document.querySelector('meta[name="webpush-key"]'),

        init() {
            if (this.permission === 'granted') {
                this.startPolling();
                // Already said yes to alerts: keep this browser's push subscription current
                // (a renewed endpoint, a rotated key) without asking again.
                this.subscribePush();
            } else if (this.permission === 'denied' && this.pushReady) {
                // Blocked later in the phone's settings: drop the subscription the server holds.
                navigator.serviceWorker.ready
                    .then((registration) => registration.pushManager.getSubscription())
                    .then((subscription) => subscription && this.forgetPush(subscription))
                    .catch(() => {});
            }
        },

        get pushReady() {
            return this.pushMeta !== null && 'PushManager' in window;
        },

        /** Only offer the opt-in when the browser has not already decided. */
        get canAsk() {
            return this.permission === 'default';
        },

        async enable() {
            // Browsers reject a permission request that is not driven by a click, so this
            // must stay wired to a real button and never run on page load.
            this.permission = await Notification.requestPermission();

            if (this.permission === 'granted') {
                this.startPolling();
                await this.subscribePush();
            }
        },

        /**
         * Subscribe this browser to Web Push and hand the subscription to the server. Sent at
         * most once a day per account and endpoint. Any failure leaves the open-app alerts
         * working as before, so it fails quiet.
         */
        async subscribePush() {
            if (!this.pushReady || this.permission !== 'granted') {
                return;
            }
            try {
                const key = keyBytes(this.pushMeta.content);
                const registration = await navigator.serviceWorker.ready;
                let subscription = await registration.pushManager.getSubscription();
                // A subscription made under an older server key can no longer be pushed to.
                if (subscription && !sameKey(subscription.options.applicationServerKey, key)) {
                    await this.forgetPush(subscription);
                    subscription = null;
                }
                if (!subscription) {
                    // userVisibleOnly is required: browsers allow no silent pushes.
                    subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
                }

                const json = subscription.toJSON();
                const stamp = [new Date().toDateString(), this.pushMeta.dataset.user, json.endpoint].join('|');
                if (localStorage.getItem(PUSH_SYNC_KEY) === stamp) {
                    return;
                }
                const response = await fetch('/app/push-subscriptions', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: JSON.stringify({
                        endpoint: json.endpoint,
                        keys: json.keys,
                        contentEncoding: (PushManager.supportedContentEncodings || ['aes128gcm'])[0],
                    }),
                });
                if (response.ok) {
                    localStorage.setItem(PUSH_SYNC_KEY, stamp);
                }
            } catch {
                // Push refused or unavailable here; the open-app alerts still work.
            }
        },

        /** Unsubscribe this browser and tell the server to forget the endpoint. */
        async forgetPush(subscription) {
            try {
                await fetch('/app/push-subscriptions/delete', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: JSON.stringify({ endpoint: subscription.endpoint }),
                });
            } catch {
                // Offline: the server drops it anyway once the push service answers 404/410.
            }
            await subscription.unsubscribe().catch(() => {});
            localStorage.removeItem(PUSH_SYNC_KEY);
        },

        startPolling() {
            if (this.timer !== null) {
                return;
            }
            this.poll();
            // Background tabs are throttled to roughly one timer callback per minute, so a
            // shorter interval buys nothing once the window is hidden.
            this.timer = setInterval(() => this.poll(), POLL_MS);
        },

        // Nothing calls this today — there is no SPA router or DOM morphing to tear the
        // bell down mid-session, and a full page load resets the whole JS runtime anyway.
        // It stays as the paired teardown for startPolling() should that ever change.
        stopPolling() {
            if (this.timer !== null) {
                clearInterval(this.timer);
                this.timer = null;
            }
        },

        async poll() {
            const cursor = localStorage.getItem(CURSOR_KEY);

            let payload;
            try {
                const response = await fetch(`/app/notifications/unseen?since=${cursor ?? '0'}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    return; // signed out, or the session expired: stay quiet
                }
                payload = await response.json();
            } catch {
                return; // offline: try again on the next tick
            }

            const firstRun = cursor === null;
            // Notification ids are global across tenants, but latestId is scoped to the
            // current tenant. Writing it verbatim would rewind the cursor on a workspace
            // switch and replay alerts already seen in the other tenant. Monotonic keeps
            // genuinely new notifications working (their id is always above the high-water
            // mark) while never moving the cursor backwards.
            localStorage.setItem(CURSOR_KEY, String(Math.max(Number(cursor ?? 0), payload.latestId)));

            // A first run only records the starting point. Without this, a returning user
            // is hit with a burst of alerts for bells they already know about.
            if (firstRun) {
                return;
            }

            try {
                // permission is only a snapshot from init()/enable(); a user can revoke it in
                // site settings mid-session, and showNotification() then rejects on every tick.
                // It must be awaited for the catch below to see that rejection at all, since an
                // un-awaited call's rejection escapes as an unhandled promise rejection instead.
                // A missed reminder is not worth spamming the console once a minute, so fail quiet.
                const registration = await navigator.serviceWorker.ready;
                for (const notification of payload.notifications) {
                    await registration.showNotification(notification.title, {
                        body: notification.body ?? '',
                        icon: '/icons/icon-192.png',
                        badge: '/icons/icon-192.png',
                        tag: `amanahku-${notification.id}`,
                        data: { url: notification.url ?? '/app' },
                    });
                }
            } catch {
                return;
            }
        },
    });
}
