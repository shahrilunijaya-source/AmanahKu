<?php

use App\Console\AppSchedule;
use App\Http\Middleware\ApiTenant;
use App\Http\Middleware\BlockRegistrationWhenDisabled;
use App\Http\Middleware\DevClock;
use App\Http\Middleware\EnforceTwoFactor;
use App\Http\Middleware\EnsureCompanyIsActive;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsureNotArchived;
use App\Http\Middleware\EnsurePayrollFullScope;
use App\Http\Middleware\EnsureProfileComplete;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\EnsureSystemLaunched;
use App\Http\Middleware\ForcePasswordChange;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Models\ErrorEvent;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // The schedule lives in AppSchedule so the super-admin console can list every job (ScheduleHealth).
    ->withSchedule(new AppSchedule)
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind a TLS-terminating proxy (Nginx/ALB) the app only sees HTTP unless it
        // trusts the proxy's X-Forwarded-* headers. Without this, $request->secure() is
        // false for genuine HTTPS, so HSTS is never sent and cookie/scheme decisions
        // misfire (AK-SEC-08). Restrict `at:` to your load-balancer CIDRs if known.
        $middleware->trustProxies(at: '*');

        // The EN|BM toggle sets amanahku-lang from JavaScript, so it is never encrypted;
        // EncryptCookies would drop it and every server message would stay English.
        // Only this one cookie, and SetLocale accepts only the languages it knows.
        $middleware->encryptCookies(except: ['amanahku-lang']);

        $middleware->alias([
            'tenant' => ResolveTenant::class,
            'company.active' => EnsureCompanyIsActive::class,
            'not.archived' => EnsureNotArchived::class,
            'super.admin' => EnsureSuperAdmin::class,
            'api.tenant' => ApiTenant::class,
            'module.enabled' => EnsureModuleEnabled::class,
            'system.launched' => EnsureSystemLaunched::class,
            'profile.complete' => EnsureProfileComplete::class,
            'payroll.full-scope' => EnsurePayrollFullScope::class,
        ]);
        $middleware->web(append: [
            DevClock::class,
            SetLocale::class,
            SecurityHeaders::class,
            ForcePasswordChange::class,
            EnforceTwoFactor::class,
            BlockRegistrationWhenDisabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Render JSON for API routes and any request that asks for it (fetch/XHR with
        // Accept: application/json), so in-app JSON endpoints get proper 4xx payloads.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A punch refused before it reached the controller, for a stale CSRF token (a page
        // left open past the session) or a body over post_max_size, used to end on a bare
        // "Page Expired" / "Content Too Large" page with nothing to do next. Send it back to
        // the clock screen instead, which says plainly that the punch was not saved. The
        // respond() hook below still records the refusal.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if (! $request->is('app/attendance/clock') || $request->expectsJson()
                || ! in_array($e->getStatusCode(), [413, 419], true)) {
                return null;
            }

            $out = $request->input('action') === 'out';
            $message = $e->getStatusCode() === 419
                ? ($out ? 'Your session had expired, so you have not clocked out yet. Clock out again.' : 'Your session had expired, so you have not clocked in yet. Clock in again.')
                : ($out ? 'That selfie was too large to send, so you have not clocked out yet. Clock out again with the camera on this screen.' : 'That selfie was too large to send, so you have not clocked in yet. Clock in again with the camera on this screen.');

            return redirect()->route('app.screen', 'attendance')->with('error', $message);
        });

        // Every reportable exception is written to the app's own database, because
        // production offers no shell, no database client and no log file to read one
        // from. Returning nothing (not false) keeps Laravel's normal logging as well.
        // 404s, CSRF expiries and validation failures never reach here: Laravel skips
        // reportable callbacks for anything it does not report.
        $exceptions->report(function (Throwable $e): void {
            ErrorEvent::capture($e);
        });

        // Sentry rides alongside the table above rather than replacing it. It reaches the
        // same reportable exceptions and no more — it hooks this same chain, so the punches
        // refused at 413/419/429 stay invisible to it and the respond() hook below is still
        // what catches those. What Sentry adds is the half no server can see: the browser
        // SDK in resources/js/sentry.js reports faults that never became a request.
        //
        // A no-op until SENTRY_LARAVEL_DSN is set, so this is safe on a host that has no DSN.
        Integration::handles($exceptions);

        // The reference is only useful if the person who hit the fault can read it out
        // loud. Browsers get it from errors/500.blade.php; the header and the JSON key
        // carry it to fetch callers and to the API.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            // Punches refused before they ever reach the controller: a body over PHP's
            // post_max_size (413), a stale token (419), the route's own rate limit (429).
            // None of these are reportable, so report() above never fires for them and the
            // punch failed leaving no trace at all. stopIgnoring() cannot reach them —
            // it drops exact class names, and PostTooLargeException still matches the
            // HttpException entry that stays in the list.
            //
            // Path, not routeIs(): ValidatePostSize throws before routing resolves.
            // ValidationException is excluded because the controller already records those
            // in attendance_attempts, with the employee and payload attached.
            if ($request->is('app/attendance/clock')
                && ! $e instanceof ValidationException
                && ErrorEvent::currentReference() === null) {
                ErrorEvent::capture($e);
            }

            $reference = ErrorEvent::currentReference();

            if ($reference === null) {
                return $response;
            }

            $response->headers->set('X-Error-Reference', $reference);

            if ($response instanceof JsonResponse && $response->getStatusCode() >= 500) {
                $response->setData($response->getData(true) + ['reference' => $reference]);
            }

            return $response;
        });
    })->create();
