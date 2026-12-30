<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the active tenant from the session, verifies the user is a member,
 * and binds it for the request (used by the BelongsToTenant global scope).
 */
class ResolveTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = session('current_tenant');
        $user = $request->user();

        $tenant = $tenantId ? Tenant::find($tenantId) : null;

        // No active tenant, or the user is not a member of it → back to selection.
        if (! $tenant || ! $user || ! $user->canAccessTenant($tenant)) {
            // Remember the screen this was for, so getting back in after an expired session
            // (which also drops the workspace) lands there instead of the dashboard. A form
            // post, such as a clock-out from a page left open all day, returns to the page it
            // was sent from: the post itself is not replayed, the person sends it again.
            if ($user && ! $request->expectsJson()) {
                session(['intended_screen' => $request->isMethod('GET') ? $request->fullUrl() : url()->previous()]);
            }

            return redirect()->route('tenant.select');
        }

        app(CurrentTenant::class)->set($tenant);

        // The signed-in user's role, data scope + employee record within this tenant.
        $request->attributes->set('tenantRole', $user->roleIn($tenant));
        $request->attributes->set('tenantScope', $user->dataScopeIn($tenant));
        $request->attributes->set('employee', $user->employeeFor($tenant));

        view()->share('currentTenant', $tenant);

        return $next($request);
    }
}
