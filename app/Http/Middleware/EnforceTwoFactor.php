<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces a tenant's two-factor policy (security.2fa). When the active workspace
 * requires 2FA and the signed-in user has not finished enrolling (no confirmed
 * authenticator), every route funnels to the security screen so they can set it up.
 *
 * Runs after ForcePasswordChange in the web group. A user with no active tenant is
 * never trapped — there is no policy to enforce until they pick a workspace.
 */
class EnforceTwoFactor
{
    /** Route names reachable while a user still owes a 2FA enrolment. */
    private const ALLOWED = [
        'two-factor.enable', 'two-factor.disable', 'two-factor.confirm',
        'two-factor.qr-code', 'two-factor.secret-key',
        'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes',
        'logout', 'password.change', 'password.change.update', 'tenant.select',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        $tenant = $this->activeTenant();

        // No user or no active workspace → nothing to enforce; never trap them.
        if (! $user || ! $tenant) {
            return $next($request);
        }

        $leaver = self::isLeaverIn($user, $tenant);
        $required = app(FeatureManager::class)->value($tenant, 'security.2fa') === 'required';

        // A leaver keeps two-factor once a workspace requires it: turning a confirmed one off
        // is refused (cancelling a setup still in progress is not).
        if ($leaver && $required && $request->routeIs('two-factor.disable') && $user->two_factor_confirmed_at !== null) {
            abort(403, 'Your workspace requires two-factor authentication.');
        }

        if (self::owesEnrolment($user, $tenant) && ! $this->onAllowlist($request, $leaver)) {
            if ($request->expectsJson()) {
                abort(403, 'Two-factor authentication is required for this workspace.');
            }

            // A leaver sets it up on the plain page next to their payslips, never inside the app
            // shell, and then goes on to the payslip they asked for.
            if ($leaver) {
                // Only a payslip address is remembered, so a page typed on the way cannot replace it.
                if ($request->isMethod('GET') && ($request->routeIs('leaver.payslips', 'payroll.payslips.pdf', 'payroll.payslips.preview')
                    || ($request->routeIs('app.screen') && $request->route('screen') === 'payroll-my'))) {
                    session(['leaver_2fa_intended' => $request->fullUrl()]);
                }

                return redirect()->route('leaver.two-factor');
            }

            return redirect()->route('app.screen', 'security')
                ->with('ok', 'Your workspace requires two-factor authentication. Enable it to continue.');
        }

        return $next($request);
    }

    /** The workspace requires two-factor and this user has not set it up yet. */
    public static function owesEnrolment(User $user, Tenant $tenant): bool
    {
        $enrolled = $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null;

        return ! $enrolled && app(FeatureManager::class)->value($tenant, 'security.2fa') === 'required';
    }

    /** Someone who has left this workspace (Employee::hasLeft); a super admin never is. */
    public static function isLeaverIn(User $user, Tenant $tenant): bool
    {
        return ! $user->isSuperAdmin() && (bool) $user->employeeFor($tenant)?->hasLeft();
    }

    /** The security screen GET + the 2FA/escape routes a non-enrolled user may still reach. */
    private function onAllowlist(Request $request, bool $leaver = false): bool
    {
        if ($request->routeIs(self::ALLOWED)) {
            return true;
        }

        // A leaver enrols on their own plain page; the security screen is not theirs.
        if ($leaver) {
            return $request->routeIs('leaver.two-factor', 'password.confirm', 'password.confirm.store', 'password.confirmation');
        }

        // The security screen itself (GET /app/security) — that is where they enrol.
        return $request->routeIs('app.screen') && $request->route('screen') === 'security';
    }

    private function activeTenant(): ?Tenant
    {
        $id = session('current_tenant');

        return $id ? Tenant::find($id) : null;
    }
}
