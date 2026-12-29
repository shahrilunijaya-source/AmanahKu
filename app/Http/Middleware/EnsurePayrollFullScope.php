<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Payroll covers all staff, so only a member whose data scope covers all staff may create,
 * recalculate, delete, approve, finalize, pay or edit a run, or decide its absent days
 * (Adri, 29 Dec). A limited scope (branch, department, team, own) is refused here, once,
 * for every such route. Who may reach payroll at all is still the controllers' role check.
 */
class EnsurePayrollFullScope
{
    public const MESSAGE = 'Payroll covers all staff, so it needs access to all staff. Your data scope is limited. HR or management with full access can change it in Administration, Roles & Permissions, Data scope. / Gaji meliputi semua staf, jadi ia perlu akses kepada semua staf. Skop data anda terhad. HR atau pengurusan dengan akses penuh boleh mengubahnya di Pentadbiran, Peranan & Kebenaran, Skop data.';

    /** True when the member's data scope is narrower than the whole company (same rule as DataScope::visibleEmployeeIds). */
    public static function limited(Request $request): bool
    {
        $scope = (string) $request->attributes->get('tenantScope', 'company');

        return $scope !== 'company' && Permissions::isValidScope($scope);
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_if(self::limited($request), 403, self::MESSAGE);

        return $next($request);
    }
}
