<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SettingsHome;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Brings HR back to Settings after saving a setting they opened from a Settings row: the
 * save posts from a page whose URL carries ?from_settings=<row>, and its redirect back to
 * that page is turned into a redirect to Settings at that row, flash message kept.
 *
 * Only the saves of a single setting do this. List screens (branches, holidays, leave
 * types, positions, sites, staff...) keep HR on the screen, where the way back stays in the
 * URL, so adding fifteen holidays does not bounce HR out fifteen times. A save that failed
 * (validation errors or an error flash) stays on the page, so the message is seen.
 */
class ReturnToSettings
{
    /** Route names of the forms that save one setting (DESIGN.md: the 37 rows). */
    private const SAVES = [
        'admin.settings.update',             // Company profile, payroll journal codes
        'admin.settings.statutory',          // Statutory and tax
        'admin.features.update',             // Modules, sign-in security, payroll controls
        'admin.workweek.update',             // Work week
        'admin.approval-escalation.update',  // Approval shortcut
        'attendance.admin.wfh-policy',       // Late grace, work from home policy
        'claims.settings.update',            // Cut-off, medical limit, receipt date, mileage
        'admin.management-meeting.update',   // Management meeting
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethodSafe() || ! $response instanceof RedirectResponse
            || ! in_array($request->route()?->getName(), self::SAVES, true)) {
            return $response;
        }

        $from = (string) $request->headers->get('referer', '');
        parse_str((string) parse_url($from, PHP_URL_QUERY), $query);
        $row = SettingsHome::row($query[SettingsHome::FROM] ?? null);
        $flashed = (array) $request->session()->get('_flash.new', []);

        if ($row === null || in_array('errors', $flashed, true) || in_array('error', $flashed, true)
            || parse_url($response->getTargetUrl(), PHP_URL_PATH) !== parse_url($from, PHP_URL_PATH)) {
            return $response;
        }

        return $response->setTargetUrl(SettingsHome::homeUrl($row['id']));
    }
}
