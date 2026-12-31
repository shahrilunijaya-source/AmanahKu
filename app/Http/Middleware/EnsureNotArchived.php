<?php

namespace App\Http\Middleware;

use App\Models\Employee;
use App\Models\Payslip;
use App\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The single request-time choke-point for people who have left a company (Employee::hasLeft:
 * archived, resigned, or past their last working day). A leaver keeps their login so they can
 * fetch their final payslip, and nothing else: every tenant route is refused unless it is on
 * the allow list below (deny by default), so a route added later is refused for them by itself.
 * A role still held after leaving (HR, manager, director) changes nothing here.
 *
 * Allowed: the plain payslip page, and the PDF (show/preview) of their OWN payslip from a
 * finalized, published run. The app home and the old payslip-email link (payroll-my) send
 * them to that page or PDF. Logout, the workspace picker, password change and two-factor sit
 * outside the tenant group and are untouched; the security screen opens only while a workspace
 * that requires two-factor is still waiting for them to set it up.
 *
 * Runs after ResolveTenant (which binds the `employee` attribute) and company.active. Scoped
 * per tenant, so someone who left one company keeps full access to another where they are
 * active. A super admin is not subject to the leaver rule; an archived record still blocks them
 * as it always has.
 */
class EnsureNotArchived
{
    /** Tenant routes a leaver may open. Everything else is refused. */
    private const LEAVER_ALLOWED = ['leaver.payslips', 'payroll.payslips.pdf', 'payroll.payslips.preview'];

    public function handle(Request $request, Closure $next): Response
    {
        $employee = $request->attributes->get('employee');

        if (! $employee instanceof Employee) {
            return $next($request);
        }

        if ($request->user()?->isSuperAdmin()) {
            return $employee->isArchived() ? $this->refuse($request, 'errors.workspace-access-removed') : $next($request);
        }

        if (! $employee->hasLeft()) {
            return $next($request);
        }

        $request->attributes->set('leaver', true);
        $route = $request->route()?->getName();

        if ($route === 'app.screen' && $request->isMethod('GET')) {
            $screen = $request->route('screen');
            if ($screen === 'payroll-my' && filter_var($request->query('payslip'), FILTER_VALIDATE_INT)) {
                return redirect()->route('payroll.payslips.preview', $request->query('payslip'));
            }
            if (in_array($screen, [null, 'dash', 'dashboard', 'payroll-my'], true)) {
                return redirect()->route('leaver.payslips');
            }
            // A workspace that requires two-factor sends them here to set it up before anything else.
            if ($screen === 'security' && EnforceTwoFactor::owesEnrolment($request->user(), app(CurrentTenant::class)->get())) {
                return $next($request);
            }
        }

        if (! in_array($route, self::LEAVER_ALLOWED, true)) {
            return $this->refuse($request, 'errors.leaver-refused');
        }

        // The PDF routes: only their own payslip, from a run issued to staff.
        $payslip = $request->route('payslip');
        if ($route !== 'leaver.payslips') {
            $payslip = $payslip instanceof Payslip ? $payslip : Payslip::find($payslip);
            $own = $payslip !== null
                && $payslip->tenant_id === $employee->tenant_id
                && $payslip->employee_id === $employee->id
                && $payslip->payrollRun?->status === 'finalized'
                && $payslip->payrollRun->isPublished();
            if (! $own) {
                return $this->refuse($request, 'errors.leaver-refused');
            }
        }

        return $next($request);
    }

    private function refuse(Request $request, string $view): Response
    {
        if ($request->expectsJson()) {
            abort(403, 'Your access to this workspace has been removed.');
        }

        return response()->view($view, ['tenant' => app(CurrentTenant::class)->get()], 403);
    }
}
