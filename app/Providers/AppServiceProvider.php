<?php

namespace App\Providers;

use App\Models\AppNotification;
use App\Models\Employee;
use App\Models\PersonalAccessToken;
use App\Models\WorkItem;
use App\Observers\EmployeeLifecycleObserver;
use App\Observers\WorkItemObserver;
use App\Services\Ai\AiProvider;
use App\Services\Ai\CannedAiProvider;
use App\Services\Ai\ClaudeAiProvider;
use App\Services\FeatureManager;
use App\Services\GoogleCalendarClient;
use App\Services\LeaveLedger;
use App\Services\OidcClient;
use App\Support\ScheduleHealth;
use App\Tenancy\CurrentTenant;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use Sentry\Laravel\Integration;
use Sentry\State\Scope;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CurrentTenant::class);
        $this->app->singleton(FeatureManager::class);

        // Enterprise SSO relying-party, built from config/services.php oidc block.
        $this->app->bind(OidcClient::class, fn () => OidcClient::fromConfig());

        // Personal Google Calendar sync, built from config/services.php google_calendar block.
        $this->app->bind(GoogleCalendarClient::class, fn () => GoogleCalendarClient::fromConfig());

        // Resolve the workforce assistant: live Claude when configured, canned otherwise.
        $this->app->singleton(AiProvider::class, function () {
            $canned = new CannedAiProvider;
            $key = config('services.ai.anthropic_key');

            if (config('services.ai.driver') === 'claude' && $key) {
                return new ClaudeAiProvider($key, config('services.ai.model'), $canned);
            }

            return $canned;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        WorkItem::observe(WorkItemObserver::class);
        Employee::observe(EmployeeLifecycleObserver::class);
        // Leave entitlement follows length of service, so a corrected joined date moves this
        // year's balances with it (see LeaveLedger::followJoinedDate).
        Employee::updated(function (Employee $employee): void {
            if ($employee->wasChanged('joined_at')) {
                $previous = $employee->getOriginal('joined_at');
                LeaveLedger::followJoinedDate($employee, $previous === null ? null : Carbon::parse($previous));
            }
        });

        // Last run of each scheduled job, for the super-admin console (ScheduleHealth).
        Event::listen(fn (ScheduledTaskFinished $e) => ScheduleHealth::record($e->task, (int) $e->task->exitCode === 0));
        Event::listen(fn (ScheduledTaskFailed $e) => ScheduleHealth::record($e->task, false));

        // Use the tenant-aware token model so /api/v1 calls resolve to the token's tenant.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Who hit a Sentry-reported fault, by id only — never the name or the email that
        // send_default_pii would attach. It answers the one question a fault needs a user
        // for ("one person or everybody?"), and the id resolves to a person in this
        // application, where the staff list belongs, rather than in a vendor's dashboard.
        Event::listen(function (Authenticated $event): void {
            Integration::configureScope(function (Scope $scope) use ($event): void {
                $scope->setUser(['id' => $event->user->getAuthIdentifier()]);
            });
        });

        // Surface deliverability risk in `php artisan about` (AK-CONFIG-02): a production
        // deploy still on the `log` mailer silently drops password-reset + invite emails to
        // the log file instead of sending them. Flag it loudly rather than discover it when
        // a locked-out user never receives their reset link.
        AboutCommand::add('Amanahku', fn () => [
            'Mail transport' => config('mail.default'),
            'Mail deliverability' => $this->app->isProduction() && config('mail.default') === 'log'
                ? 'WARNING: mailer is "log" in production — reset & invite emails are written to the log, not sent'
                : 'OK',
        ]);

        // Baseline password strength for every set-password path (register, reset, forced
        // first-login change, activation) — Laravel's 8-char default is too weak, and it
        // undermines the forced-rotation off a one-time password (AK-SEC-11). The breach
        // check (uncompromised) is production-only so tests/local never call the k-anonymity
        // HaveIBeenPwned API.
        Password::defaults(function () {
            $rule = Password::min(10)->mixedCase()->numbers();

            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });

        // Share the current user's notifications with the app header bell. Shaped as a
        // plain array (not raw models) because the same shape also seeds the notifbell
        // Alpine store's first-paint state. Composed onto both views: partials.header
        // renders the bell markup, but the @js(...) seed for the store lives in the
        // layouts.app script block (alongside kbadge/msgbadge) — either alone would
        // leave the other without $notifications/$unreadCount in scope.
        View::composer(['partials.header', 'layouts.app'], function ($view) {
            $notifications = collect();
            $unreadCount = 0;

            if (Auth::check() && app(CurrentTenant::class)->check()) {
                $uid = Auth::id();
                $tid = app(CurrentTenant::class)->id();
                // orderByDesc('id'), not latest(): created_at ties on same-second inserts
                // and sorts non-deterministically (see NotificationController::summary()).
                $notifications = AppNotification::where('user_id', $uid)->where('tenant_id', $tid)
                    ->orderByDesc('id')->take(8)->get()
                    ->map(fn (AppNotification $n) => [
                        'id' => $n->id,
                        'title' => $n->title,
                        'body' => $n->body,
                        'url' => $n->url,
                        'read_at' => $n->read_at !== null,
                        'at' => $n->created_at->diffForHumans(),
                    ])->values();
                $unreadCount = AppNotification::where('user_id', $uid)->where('tenant_id', $tid)->whereNull('read_at')->count();
            }

            $view->with('notifications', $notifications)->with('unreadCount', $unreadCount);
        });

        // Share whether Helpdesk is enabled for the current tenant: both views gate
        // helpdesk-only markup on it (the sidebar's "Raise a ticket" button, the ticket-raise
        // modal itself) so a tenant that turns the module off doesn't keep dangling a button
        // that opens a modal whose submit route now 404s.
        View::composer(['partials.ticket-raise', 'partials.sidebar'], function ($view) {
            $tenant = app(CurrentTenant::class)->get();
            $view->with('helpdeskEnabled', app(FeatureManager::class)->enabled($tenant, 'module.helpdesk'));
        });
    }
}
