<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnforceTwoFactor;
use App\Models\Payslip;
use App\Tenancy\CurrentTenant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The one page a person who has left sees (EnsureNotArchived sends them here): their own
 * payslips from runs issued to staff, each with a button to its PDF. No menu, no search,
 * no notifications. Anyone still employed is sent to their usual payslip screen.
 */
class LeaverPayslipController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        // ?payslip= is the payslip email's link. Whether the person has left is decided now,
        // not when the email went out: a leaver gets the PDF, anyone else their usual screen.
        $payslipId = filter_var($request->query('payslip'), FILTER_VALIDATE_INT) ?: null;

        if (! $request->attributes->get('leaver')) {
            return redirect()->route('app.screen', array_filter(['screen' => 'payroll-my', 'payslip' => $payslipId]));
        }

        if ($payslipId !== null) {
            return redirect()->route('payroll.payslips.preview', $payslipId);
        }

        $employee = $request->attributes->get('employee');

        $payslips = Payslip::query()
            ->where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($run) => $run->where('status', 'finalized')->whereNotNull('published_at'))
            ->with('payrollRun')
            ->get()
            ->sortByDesc(fn (Payslip $payslip) => [$payslip->payrollRun->period, $payslip->id])
            ->values();

        return view('screens.leaver-payslips', [
            'pageTitle' => 'Your payslips',
            'payslips' => $payslips,
            'hasOtherCompanies' => $request->user()->tenants()->count() > 1,
        ]);
    }

    /**
     * Two-factor setup for a leaver whose workspace requires it (EnforceTwoFactor sends them
     * here): the enrolment steps only, through Fortify's own endpoints. Once it is on, the
     * recovery codes are shown once with a button on to the payslip they had asked for.
     */
    public function twoFactor(Request $request): View|RedirectResponse
    {
        if (! $request->attributes->get('leaver')) {
            return redirect()->route('app.screen', 'security');
        }

        $user = $request->user();
        $enabled = $user->two_factor_secret !== null;
        $confirmed = $enabled && $user->two_factor_confirmed_at !== null;
        $justConfirmed = session('status') === 'two-factor-authentication-confirmed';

        if (! $justConfirmed && ! EnforceTwoFactor::owesEnrolment($user, app(CurrentTenant::class)->get())) {
            return redirect()->to(session()->pull('leaver_2fa_intended', route('leaver.payslips')));
        }

        return view('screens.leaver-two-factor', [
            'pageTitle' => 'Two-factor sign-in',
            'enabled' => $enabled,
            'confirmed' => $confirmed,
            'continueTo' => $confirmed ? session()->pull('leaver_2fa_intended', route('leaver.payslips')) : null,
        ]);
    }
}
