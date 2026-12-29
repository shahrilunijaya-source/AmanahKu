<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Permissions;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\Request;

abstract class Controller
{
    /** The acting user's role in the current tenant (set by ResolveTenant). */
    protected function tenantRole(Request $request): ?string
    {
        return $request->attributes->get('tenantRole');
    }

    /**
     * True when the acting user's tenant role is one of $roles. A `director` also satisfies
     * any check that lists `management` — director is a management super-set (see
     * Permissions::effectiveRole), so this one line carries director access through every
     * management-gated controller without editing each call site.
     */
    protected function hasTenantRole(Request $request, array $roles): bool
    {
        $role = $this->tenantRole($request);

        if ($role === null) {
            return false;
        }

        // A super admin passes director checks too, so money and Bank & Statutory are
        // visible when they look around a tenant (they sit there as a management observer).
        return in_array($role, $roles, true)
            || in_array(Permissions::effectiveRole($role), $roles, true)
            || (in_array('director', $roles, true) && (bool) $request->user()?->isSuperAdmin());
    }

    /**
     * May the acting user see and set the pay of everyone (Permissions::PAY_ROLES)? A super
     * admin looking around a tenant keeps the director view they had through hasTenantRole.
     */
    protected function canSeePay(Request $request): bool
    {
        return Permissions::canSeePay($this->tenantRole($request))
            || (in_array('director', Permissions::PAY_ROLES, true) && (bool) $request->user()?->isSuperAdmin());
    }

    /**
     * May the acting user change a member who holds, or would be given, one of $roles?
     * Only the pay roles (and a super admin) may give or take a pay role, or administer an
     * account that holds one (role, scope, overrides, password, invite, login email);
     * anyone else may still administer everybody who holds no pay role.
     */
    protected function mayAdministerPayRole(Request $request, ?string ...$roles): bool
    {
        if ($this->canSeePay($request)) {
            return true;
        }

        foreach ($roles as $role) {
            if (Permissions::canSeePay($role)) {
                return false;
            }
        }

        return true;
    }

    /**
     * May the acting user take over $target's login (password, invite, login email)? The
     * login is global, so a pay role the target holds in ANY company counts: in the current
     * company the actor must be a pay role here, in another company the actor must hold a
     * pay role there too. A super admin login is handled only by a super admin.
     */
    protected function mayAdministerLogin(Request $request, ?User $target): bool
    {
        if (! $target) {
            return true;
        }

        $actor = $request->user();
        if ($actor?->isSuperAdmin()) {
            return true;
        }
        if ($target->isSuperAdmin()) {
            return false;
        }

        $currentTenantId = app(CurrentTenant::class)->id();
        foreach ($target->tenants()->get() as $tenant) {
            if (! Permissions::canSeePay($tenant->pivot->role)) {
                continue;
            }
            $allowed = $tenant->id === $currentTenantId
                ? $this->canSeePay($request)
                : Permissions::canSeePay($actor?->tenants()->where('tenants.id', $tenant->id)->first()?->pivot->role);
            if (! $allowed) {
                return false;
            }
        }

        return true;
    }

    /** 403 unless the acting user may see and process the pay of everyone (canSeePay). */
    protected function authorizePay(Request $request): void
    {
        abort_unless($this->canSeePay($request), 403);
    }

    /** 403 unless the acting user's tenant role is one of $roles. */
    protected function authorizeTenantRole(Request $request, array $roles): void
    {
        abort_unless($this->hasTenantRole($request, $roles), 403);
    }
}
