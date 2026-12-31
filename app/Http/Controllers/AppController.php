<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuildsDashboardData;
use App\Http\Controllers\Concerns\BuildsDashboardWidgets;
use App\Http\Controllers\Concerns\BuildsNav;
use App\Http\Controllers\Concerns\BuildsPeopleData;
use App\Http\Controllers\Concerns\BuildsSettingsData;
use App\Http\Controllers\Concerns\BuildsWorkData;
use App\Http\Controllers\Concerns\RoutesApprovalsByReportingLine;
use App\Http\Requests\UpdateDashboardPrefsRequest;
use App\Models\AuditLog;
use App\Models\CompanyEvent;
use App\Models\Employee;
use App\Models\Memo;
use App\Models\Tenant;
use App\Models\Timesheet;
use App\Services\FeatureManager;
use App\Support\Amanahku;
use App\Support\Changelog;
use App\Support\DashboardPrefs;
use App\Support\DashboardWidgets;
use App\Support\Permissions;
use App\Support\ProfileCompletion;
use App\Support\WorkWeek;
use App\Tenancy\CurrentTenant;
use App\Timesheet\DayCapacity;
use App\Timesheet\DayRules;
use App\Timesheet\LockedDays;
use App\Timesheet\TimesheetCompliance;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as ViewContract;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Workspace entry (branded login → tenant select → enter) and the shared
 * screen shell: authorises the requested screen, dispatches to the matching
 * data builder, and renders it inside the app chrome. The per-domain data
 * builders live in the Concerns\Builds* traits — split by screen family so
 * each file stays readable; they all run on this controller instance.
 */
class AppController extends Controller
{
    use BuildsDashboardData;
    use BuildsDashboardWidgets;
    use BuildsNav;
    use BuildsPeopleData;
    use BuildsSettingsData;
    use BuildsWorkData;
    use RoutesApprovalsByReportingLine;

    /**
     * Company-branded sign-in page (/login/{slug}). Renders the standard login form
     * dressed in the company's logo, colours and welcome message, and remembers the
     * intended workspace so a successful sign-in lands the member straight in it.
     * Unknown slugs 404 via route-model binding — no other company's data is exposed.
     */
    public function brandedLogin(Tenant $tenant): ViewContract|RedirectResponse
    {
        $request = request();
        $request->session()->put('intended_tenant', $tenant->slug);

        if ($request->user()) {
            return redirect()->route('tenant.select');
        }

        return view('auth.login', ['brandTenant' => $tenant]);
    }

    /** Post-login: pick a workspace from the user's real memberships. */
    public function tenantSelect(Request $request): ViewContract|RedirectResponse
    {
        // Honour a company-branded entry point: if the member arrived via /login/{slug}
        // and genuinely belongs to that company, drop them straight in (consumed once).
        // A non-member intent is silently ignored — they only ever see their own tenants.
        $intended = $request->session()->pull('intended_tenant');
        if ($intended) {
            $tenant = Tenant::where('slug', $intended)->first();
            if ($tenant && $request->user()->canAccessTenant($tenant)) {
                return redirect()->route('tenant.enter', $tenant);
            }
        }

        // A super-admin picks from every company (invisible observer access); everyone
        // else only ever sees the companies they hold a membership in.
        $tenants = $request->user()->isSuperAdmin()
            ? Tenant::query()
            : $request->user()->tenants();

        // A plain member of exactly one company skips the picker entirely — nothing to
        // choose. Super-admins still see the full picker, since their "membership" is
        // every tenant.
        if (! $request->user()->isSuperAdmin()) {
            $only = $tenants->get();
            if ($only->count() === 1) {
                return redirect()->route('tenant.enter', $only->first());
            }
        }

        return view('tenant.select', [
            'tenants' => $tenants
                ->withCount([
                    'branches',
                    'employees as active_employees_count' => fn ($q) => $q->whereNull('archived_at'),
                ])
                ->get(),
        ]);
    }

    /** Activate a tenant for the session and jump into the shell. */
    public function enterTenant(Tenant $tenant): RedirectResponse
    {
        abort_unless(request()->user()->canAccessTenant($tenant), 403);

        session([
            'current_tenant' => $tenant->id,
            'persona' => request()->user()->roleIn($tenant),
        ]);

        // Set by ResolveTenant when a page view had to come here first (an expired session).
        $intended = session()->pull('intended_screen');

        return is_string($intended) && str_starts_with($intended, url('/app/'))
            ? redirect()->to($intended)
            : redirect()->route('app.screen', 'dash');
    }

    /** The three queue pages of the Approvals section. */
    private const APPROVAL_SCREENS = ['approvals-leave', 'approvals-claims', 'approvals-timesheet'];

    /**
     * The page an old queue address belongs to now. Only people who can open the queue are
     * moved: anyone else keeps what the old address gave them (the Apply tab, a 403 from the
     * gates above), so a typed address is refused or served exactly as before.
     */
    private function canonicalScreen(Request $request, string $screen): string
    {
        $tab = $request->query('tab');

        return match (true) {
            $screen === 'leave' && $tab === 'approvals' && $this->approvalAccess($request, 'approvals-leave') => 'approvals-leave',
            $screen === 'claims' && $tab === 'approvals' && $this->approvalAccess($request, 'approvals-claims') => 'approvals-claims',
            $screen === 'claims' && $tab === 'all' && $this->hasTenantRole($request, ['management', 'hr']) => 'claims-all',
            $screen === 'claims-approvals' => 'approvals-claims',
            $screen === 'claim-approvals' => $this->approvalAccess($request, 'approvals-claims') ? 'approvals-claims' : 'claims',
            $screen === 'timesheet-reports' && $tab === 'approve' && $this->approvalAccess($request, 'approvals-timesheet') => 'approvals-timesheet',
            default => $screen,
        };
    }

    /** Render an app screen inside the shared shell with tenant-scoped data. */
    public function screen(Request $request, string $screen = 'dash'): ViewContract|RedirectResponse
    {
        $tenant = app(CurrentTenant::class)->get();
        // Directors act as management for every screen gate, nav item and persona view —
        // the "Director" identity itself surfaces on the roles screen and the org chart, not
        // in what they can reach. Collapsing here means no blade `in_array($role, …)` gate
        // has to learn about the new role.
        $role = Permissions::effectiveRole($request->attributes->get('tenantRole', 'employee'));
        $employee = $request->attributes->get('employee');

        // Persona is a demo/role-preview toggle. A role may only preview personas on its
        // own whitelist (Amanahku::PERSONA_ACCESS) — downward/lateral, never upward. This
        // rejects e.g. a manager forcing `?persona=hr` to peek at HR's dashboard (AK-AUTHZ-02).
        // A plain employee's whitelist is just 'employee', so the same guard locks them in.
        if ($request->filled('persona')
            && in_array($request->query('persona'), Amanahku::personaIdsFor($role), true)) {
            session(['persona' => $request->query('persona')]);
        } elseif ($role === 'employee') {
            session(['persona' => 'employee']);
        }
        // A director's stored persona would be 'director'; collapse it so the persona label,
        // dash heading and preview switcher (which only know the four base roles) stay valid.
        $persona = Permissions::effectiveRole(session('persona', $role));
        // Clamp to the role's whitelist. Guards a session that stored a now-disallowed persona
        // before this gate existed (e.g. a manager who had switched to 'hr'): fall back to the
        // user's own role rather than keep rendering a dashboard they may no longer preview.
        if (! in_array($persona, Amanahku::personaIdsFor($role), true)) {
            $persona = $role;
            session(['persona' => $role]);
        }

        // Settings (/app/setup) is for HR and management, as always. Anyone else still gets a
        // 403, now inside the app with words and a way out instead of a bare error page.
        if ($screen === 'setup' && ! $this->hasTenantRole($request, ['management', 'hr'])) {
            $denied = ['title' => 'Settings', 'title_ms' => 'Tetapan', 'sub' => 'Company settings', 'sub_ms' => 'Tetapan syarikat'];

            throw new HttpResponseException(response($this->wrapScreen($request, $screen, $role, $persona, $employee, $tenant, $denied, [], 'screens.settings-denied'), 403));
        }
        // Administration screens are restricted to privileged roles.
        if (in_array($screen, ['setup', 'settings', 'roles', 'cases', 'profile-test-admin', 'attendance-admin', 'position', 'timesheet-setup', 'leave-setup', 'staff-load', 'recurring', 'management-meeting', 'progression'], true)) {
            $this->authorizeTenantRole($request, ['management', 'hr']);
        }
        // The all-staff timesheet view used to sit behind a tighter management/HR gate
        // because it carries RM cost. Money is gated separately (TimesheetController
        // MONEY_ROLES hides RM from managers) and DataScope narrows the roster to the
        // viewer's branch/department, so the canSeeAll block below is enough (CR-02):
        // a line manager sees their people's time, never their money.
        // Reports & Audit oversight surface + company-wide "see all" views (reachable
        // from the quick-action dock) open to management, HR, and immediate superiors —
        // anyone who oversees other staff. 'audit' left this list (29 Dec): its rows carry
        // pay figures, so it has its own HR/management gate just below. 'reports' is
        // the company-wide analytics hub (headcount, department capacity, workload
        // split) — same oversight class as its siblings, just missing from this list.
        if (in_array($screen, ['oversight', 'attendance-report', 'timesheet-reports', 'leave-report', 'team-board', 'profile-test-results', 'reports'], true)) {
            abort_unless(Permissions::canSeeAll($employee, $role), 403);
        }
        // Audit Logs carry pay figures (salary changes, allowances, back pay) of named
        // people, so the screen has the audience of pay: director and HR (Permissions::PAY_ROLES,
        // Adri, 29 Dec 22:41). Not management, not managers.
        if ($screen === 'audit') {
            $this->authorizePay($request);
        }
        // Probation tracking also covers managers (their own new hires).
        if ($screen === 'probation') {
            $this->authorizeTenantRole($request, ['manager', 'management', 'hr']);
        }
        // Payroll working screens are for the pay roles only (director, HR); My Payroll is for everyone.
        if (in_array($screen, ['payroll-transaction', 'payroll-process', 'payroll-review', 'payroll-payment', 'payroll-form'], true)) {
            $this->authorizePay($request);
        }
        // The Claims menu under Pay & Benefits is management and HR only.
        if (in_array($screen, ['claims-approvals', 'claims-all', 'claims-settings'], true)) {
            $this->authorizeTenantRole($request, ['management', 'hr']);
        }
        // Old addresses that held a queue open (`?tab=approvals`, the claim-approvals slugs,
        // the timesheet "To approve" tab) land on the Approvals page that holds it now, so
        // bookmarks and stored notification links still open the queue.
        $screen = $this->canonicalScreen($request, $screen);
        // Approvals pages: a module that is off reads as absent (404); anyone who fails the
        // page's own test (BuildsNav::approvalAccess) gets the no-access page, not a blank one.
        if (in_array($screen, self::APPROVAL_SCREENS, true)) {
            abort_unless(app(FeatureManager::class)->screenAllowed($tenant, $screen), 404);
            if (! $this->approvalAccess($request, $screen)) {
                $denied = ['title' => 'You do not have access to this page', 'title_ms' => 'Anda tiada akses ke halaman ini', 'sub' => 'Approvals are for people who verify or approve requests.', 'sub_ms' => 'Kelulusan untuk orang yang mengesahkan atau meluluskan permohonan.', 'crumb' => ['Approvals']];

                throw new HttpResponseException(response($this->wrapScreen($request, $screen, $role, $persona, $employee, $tenant, $denied, [], 'screens.approvals-denied'), 403));
            }
        }
        // Feature gate: a screen whose gating module is disabled for this tenant reads
        // as absent (404), so a switched-off module looks like it was never installed.
        // Core screens have no gating module and always pass.
        if (! app(FeatureManager::class)->screenAllowed($tenant, $screen)) {
            abort(404);
        }

        // Parent "Payroll" is a landing: the pay roles start at Process, everyone else
        // (management included) at their own payslips.
        if ($screen === 'payroll') {
            return redirect()->route('app.screen', $this->canSeePay($request) ? 'payroll-process' : 'payroll-my');
        }

        $data = $this->screenData($request, $screen, $persona, $employee);

        $page = Amanahku::page($screen);
        // Page words follow today's rule: a verifier verifies, the final approvers approve.
        if (in_array($screen, ['approvals-leave', 'approvals-claims'], true)) {
            $final = $this->hasTenantRole($request, Permissions::FINAL_APPROVAL_ROLES);
            $page['sub'] = $final ? 'You give the final approval.' : 'You verify. Management gives the final approval.';
            $page['sub_ms'] = $final ? 'Anda memberi kelulusan akhir.' : 'Anda mengesahkan. Pengurusan memberi kelulusan akhir.';
        }
        if ($screen === 'dash') {
            $dashData = $this->dashboardData($request, $employee, $role);
            $data = array_merge($data, $dashData);
            // Legacy title/sub kept in sync from $head so anything still reading
            // pageTitle/pageSub (the shared layout's <title> tag, breadcrumb h1) shows the
            // real greeting rather than the static "Dashboard" placeholder.
            $page = array_merge($page, ['title' => $dashData['head']['h1'], 'title_ms' => $dashData['head']['h1_ms'] ?? $dashData['head']['h1'], 'sub' => $dashData['head']['sub'], 'sub_ms' => $dashData['head']['sub']]);
        }
        // Once setup is finished the same page is Settings: one name in the sidebar, the
        // title and the card (DESIGN.md rule 1).
        if ($screen === 'setup') {
            $page = array_merge($page, match (true) {
                $data['setupMode'] === 'settings' && $data['setupComplete'] => ['title' => 'Settings', 'title_ms' => 'Tetapan', 'sub' => 'Find one setting and change it. Every company setting is here.', 'sub_ms' => 'Cari satu tetapan dan ubahnya. Semua tetapan syarikat ada di sini.'],
                $data['setupMode'] === 'guide' => ['title' => 'Settings · Setup guide', 'title_ms' => 'Tetapan · Panduan persediaan', 'sub' => 'The setup steps again, for reference.', 'sub_ms' => 'Langkah persediaan sekali lagi, untuk rujukan.'],
                default => ['title' => 'Company Setup', 'title_ms' => 'Persediaan Syarikat', 'sub' => 'Follow the steps. All settings stay one click away.', 'sub_ms' => 'Ikut langkah di bawah. Semua tetapan sentiasa satu klik sahaja.'],
            });
        }
        // Profile header reflects the actual employee being viewed.
        if ($screen === 'profile' && ! empty($data['profile'])) {
            // A person looking at their own page, with no right to edit staff, sees "My profile"; HR and management keep "Staff profile".
            $ownSimple = $employee?->id === $data['profile']->id && ! ($data['canEdit'] ?? false);
            $page = [
                'title' => $ownSimple ? 'My profile' : 'Staff profile',
                'title_ms' => $ownSimple ? 'Profil saya' : 'Profil staf',
                'sub' => $ownSimple ? 'Your details, leave and pay in a few groups.' : 'Everything about this person, in a few groups.',
                'sub_ms' => $ownSimple ? 'Butiran, cuti dan gaji anda dalam beberapa kumpulan.' : 'Semua tentang staf ini dalam beberapa kumpulan.',
                'crumb' => ['People', 'Employees', $data['profile']->name],
            ];
        }

        return $this->wrapScreen($request, $screen, $role, $persona, $employee, $tenant, $page, $data);
    }

    /**
     * The page chrome every screen shares: nav, persona strip, quick actions, the
     * Knowledge/Message header context, and the view resolution (a legacy slug that
     * was merged into another screen, a `$viewOverride` for a screen rendered from a
     * route that isn't the `/app/{screen}` catch-all, or `screens.$screen`/`screens.empty`).
     * Split out of screen() so a one-off page — e.g. the CR-11 event detail page, which
     * needs its own `/app/events/{event}` route rather than a screen slug — gets exactly
     * the same shell without duplicating this assembly.
     *
     * @param  array{title: string, sub: string, title_ms?: string, sub_ms?: string, crumb?: list<string>}  $page
     * @param  array<string, mixed>  $data
     */
    private function wrapScreen(Request $request, string $screen, string $role, string $persona, ?Employee $employee, Tenant $tenant, array $page, array $data, ?string $viewOverride = null): ViewContract
    {
        // claim-approvals was merged into the unified claims screen, and
        // project-quick-create into the Projects register; both slugs still resolve
        // (deep links, bookmarks) and land on the screen that replaced them.
        $viewScreen = $viewOverride ?? match ($screen) {
            'approvals-claims', 'claims-all' => 'claims',
            'approvals-leave' => 'leave',
            'project-quick-create' => 'projects',
            default => $screen,
        };
        $view = View::exists($viewScreen) ? $viewScreen : (View::exists("screens.$viewScreen") ? "screens.$viewScreen" : 'screens.empty');

        return view($view, array_merge([
            'screen' => $screen,
            // Embed mode ( ?embed=1 ): renders the screen bare — no sidebar, header or
            // side panels — so the Setup wizard can inline it in a same-origin iframe.
            'embed' => $request->boolean('embed'),
            'persona' => $persona,
            'role' => $role,
            // Pay roles (Permissions::PAY_ROLES): views hide pay links and cards behind this.
            'canSeePay' => $this->canSeePay($request),
            'roleLabel' => Amanahku::roleLabel($persona),
            'tenant' => ['name' => $tenant->name, 'initials' => $tenant->initials, 'color' => $tenant->color, 'plan' => $tenant->plan],
            'nav' => $this->navModel($screen, $role, $tenant),
            'aiEnabled' => app(FeatureManager::class)->enabled($tenant, 'ai.assistant'),
            // Gates KPI/performance widgets embedded on OTHER screens (e.g. the profile
            // KPI stat card + KPI History tab). Screen-scoped so it also tracks a future
            // KPI-only split, not just the whole Performance module being off.
            'perfEnabled' => app(FeatureManager::class)->screenAllowed($tenant, 'kpi'),
            // Only the personas this role may preview (manager sees Employee + Manager, not
            // Management/HR). Keyed off the real role — not $persona — so a user previewing
            // 'employee' still gets their full tab set and can switch back.
            'personas' => Amanahku::personasFor($role),
            // Strip appears only where there is more than one persona to switch between,
            // i.e. every privileged role; a plain employee (single tab) never sees it.
            'showPersona' => $screen === 'dash' && count(Amanahku::personasFor($role)) > 1,
            'pageTitle' => $page['title'],
            'pageSub' => $page['sub'],
            'pageTitleMs' => $page['title_ms'] ?? $page['title'],
            'pageSubMs' => $page['sub_ms'] ?? $page['sub'],
            'aiMessages' => Amanahku::aiMessages($persona, $screen),
            'aiPrompts' => Amanahku::aiPrompts(),
            'employee' => $employee,
            // Drives the persistent "finish your profile" nudge (banner + dash). Null when
            // the signed-in user has no employee record in this workspace.
            'profileCompletion' => $employee ? app(ProfileCompletion::class)->summary($employee) : null,
        ], $this->quickActions($employee, $role), app(KnowledgeController::class)->context($employee), app(MessageController::class)->context($employee), $data));
    }

    /**
     * CR-11: one event's detail page — attendee list, and (once
     * CompanyEvent::isOver()) the Photos/Comments/Lessons learnt sections. Same shell
     * as the `events` screen; nav highlighting and the module gate both key off
     * 'events' even though the URL carries an id, not a screen slug.
     */
    public function eventShow(Request $request, CompanyEvent $event): ViewContract
    {
        $tenant = app(CurrentTenant::class)->get();
        abort_unless($event->tenant_id === $tenant?->id, 404);
        abort_unless(app(FeatureManager::class)->screenAllowed($tenant, 'events'), 404);

        $role = Permissions::effectiveRole($request->attributes->get('tenantRole', 'employee'));
        $employee = $request->attributes->get('employee');
        $persona = Permissions::effectiveRole(session('persona', $role));
        if (! in_array($persona, Amanahku::personaIdsFor($role), true)) {
            $persona = $role;
        }

        $data = app(EventController::class)->show($request, $event, $employee);

        $page = [
            'title' => $event->title,
            'sub' => 'Company event',
            'crumb' => ['Events', $event->title],
        ];

        return $this->wrapScreen($request, 'events', $role, $persona, $employee, $tenant, $page, $data, 'screens.event-show');
    }

    /** One memo, open on the desk. Opening it is what marks a plain memo as read. */
    public function memoShow(Request $request, Memo $memo): ViewContract
    {
        $data = app(MemoController::class)->show($request, $memo, $request->attributes->get('employee'));

        return $this->memoPage($request, $memo->title, $memo->title, $data, 'screens.memo-show');
    }

    public function memoCreate(Request $request): ViewContract
    {
        $data = app(MemoController::class)->form($request, null, $request->attributes->get('employee'));

        return $this->memoPage($request, 'Write a memo', 'Tulis memo', $data, 'screens.memo-form');
    }

    public function memoEdit(Request $request, Memo $memo): ViewContract
    {
        $data = app(MemoController::class)->form($request, $memo, $request->attributes->get('employee'));

        return $this->memoPage($request, 'Edit memo', 'Sunting memo', $data, 'screens.memo-form');
    }

    /**
     * The shell around a single memo sheet. The sheet carries its own heading, so the
     * shared page heading is switched off ($bareHead).
     *
     * @param  array<string, mixed>  $data
     */
    private function memoPage(Request $request, string $title, string $titleMs, array $data, string $view): ViewContract
    {
        $role = Permissions::effectiveRole($request->attributes->get('tenantRole', 'employee'));
        $persona = Permissions::effectiveRole(session('persona', $role));
        if (! in_array($persona, Amanahku::personaIdsFor($role), true)) {
            $persona = $role;
        }

        $page = ['title' => $title, 'title_ms' => $titleMs, 'sub' => '', 'sub_ms' => ''];

        return $this->wrapScreen(
            $request, 'memos', $role, $persona, $request->attributes->get('employee'),
            app(CurrentTenant::class)->get(), $page, $data + ['bareHead' => true], $view,
        );
    }

    /**
     * CR-21: Office Requests Insights — requests per month, average days to close and the
     * top-voted items. PM and above only (`Permissions::effectiveRole` in manager/hr/
     * management, director collapses into management). JSON for an API/AJAX caller, the
     * same numbers rendered as HTML otherwise — same shell as the `office-requests` screen.
     */
    public function officeRequestInsights(Request $request): ViewContract|JsonResponse
    {
        $tenant = app(CurrentTenant::class)->get();
        $role = Permissions::effectiveRole($request->attributes->get('tenantRole', 'employee'));
        abort_unless(in_array($role, ['manager', 'hr', 'management'], true), 403);

        $data = app(OfficeRequestController::class)->insightsData($request);

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        $employee = $request->attributes->get('employee');
        $persona = Permissions::effectiveRole(session('persona', $role));
        if (! in_array($persona, Amanahku::personaIdsFor($role), true)) {
            $persona = $role;
        }

        $page = [
            'title' => 'Office Requests — Insights',
            'title_ms' => 'Permintaan Pejabat — Wawasan',
            'sub' => 'Requests per month, average time to close, and the top-voted items.',
            'sub_ms' => 'Permintaan setiap bulan, purata masa untuk selesai, dan item paling banyak undian.',
            'crumb' => ['Office Requests', 'Insights'],
        ];

        return $this->wrapScreen($request, 'office-requests', $role, $persona, $employee, $tenant, $page, $data, 'screens.office-requests-insights');
    }

    /**
     * CR-17: the dedicated page for a branch/company-scope manager (dashboard-slots.md
     * keeps the `management` band FINAL_APPROVAL_ROLES-only; CR32Test pins that a manager
     * never sees it). FINAL_APPROVAL_ROLES read the same page company-wide. Authorization
     * and scope resolution live in ManagementExceptionsController::pageData(), which
     * aborts 403 itself for anyone the screen is not for.
     */
    public function managementExceptions(Request $request): ViewContract
    {
        $tenant = app(CurrentTenant::class)->get();
        $role = Permissions::effectiveRole($request->attributes->get('tenantRole', 'employee'));

        $data = app(ManagementExceptionsController::class)->pageData($request);

        $employee = $request->attributes->get('employee');
        $persona = Permissions::effectiveRole(session('persona', $role));
        if (! in_array($persona, Amanahku::personaIdsFor($role), true)) {
            $persona = $role;
        }

        $page = [
            'title' => 'Management Exceptions',
            'title_ms' => 'Pengecualian Pengurusan',
            'sub' => 'Lateness today and overdue tasks, grouped by owner.',
            'sub_ms' => 'Lewat hari ini dan tugasan tertunggak, mengikut pemilik.',
            'crumb' => ['Management Exceptions'],
        ];

        return $this->wrapScreen($request, 'management-exceptions', $role, $persona, $employee, $tenant, $page, $data, 'screens.management-exceptions');
    }

    /**
     * One dashboard card, rebuilt for the period its arrows are pointing at.
     *
     * The arrows swap this markup into the card in place rather than reloading
     * the dashboard, so scroll position, open folds and the other cards' periods
     * all survive. Every gate the dashboard applies is applied again here: the
     * page not rendering a card is not a gate, and a hand-typed URL must not be
     * able to reach a widget the viewer's role or the tenant's modules keep off.
     */
    public function dashboardWidgetPartial(Request $request, string $widget): ViewContract
    {
        // Only the cards that actually carry arrows. Everything else has no period
        // to ask for, so the request is meaningless rather than merely empty.
        abort_unless(DashboardWidgets::periodUnit($widget) !== null, 404);

        $role = Permissions::effectiveRole($request->attributes->get('tenantRole', 'employee'));
        abort_unless(in_array($widget, DashboardWidgets::forRole($role, $this->canSeePay($request)), true), 404);

        $screen = DashboardWidgets::gatingScreen($widget);
        abort_unless(
            $screen === null || app(FeatureManager::class)->screenAllowed(app(CurrentTenant::class)->get(), $screen),
            404,
        );

        $at = $request->query('at');

        return view('partials.dash.widget-inner', [
            'id' => $widget,
            'w' => $this->dashboardWidget($widget, $request, $request->attributes->get('employee'), is_string($at) ? $at : null),
        ]);
    }

    /**
     * Save the signed-in user's widget visibility and drag order.
     * `tasks` is pinned (DashboardPrefs::merge strips it from `hidden` no matter
     * what the client sends) — a user must never be able to bury their own
     * action list.
     */
    public function updateDashboardPrefs(UpdateDashboardPrefsRequest $request): JsonResponse
    {
        $user = $request->user();

        $user->dashboard_prefs = DashboardPrefs::merge(
            $user->dashboard_prefs,
            $request->input('hidden', []),
            $request->input('order', []),
            $request->has('plain') ? $request->boolean('plain') : null,
        );
        $user->save();

        return response()->json(['ok' => true]);
    }

    /**
     * CSV export of the tenant's audit log, newest first. Same audience as the screen:
     * director and HR (Permissions::PAY_ROLES), because the rows carry pay figures.
     */
    public function auditExport(Request $request): StreamedResponse
    {
        $this->authorizePay($request);

        $columns = ['id', 'created_at', 'actor_name', 'action', 'target', 'subject_type', 'subject_id', 'field', 'old_value', 'new_value', 'reason', 'source'];

        return response()->streamDownload(function () use ($columns) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $columns);

            AuditLog::query()->latest('id')->chunk(500, function ($rows) use ($out) {
                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row->id,
                        $row->created_at?->timezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s'),
                        $row->actor_name,
                        $row->action,
                        $row->target,
                        $row->subject_type,
                        $row->subject_id,
                        $row->field,
                        $row->old_value,
                        $row->new_value,
                        $row->reason,
                        $row->source,
                    ]);
                }
            });

            fclose($out);
        }, 'audit-log.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Always-on data for the persistent sidebar quick-action dock (clock · task · timesheet)
     * that sits above the nav on every screen. Returns qaShow=false when the signed-in user
     * has no employee record in this workspace — nothing to clock or log against.
     */
    private function quickActions(?Employee $employee, string $role = 'employee'): array
    {
        if (! $employee) {
            return ['qaShow' => false, 'qaCanSeeAll' => false];
        }

        $tenant = app(CurrentTenant::class)->get();
        // Prefer the still-open punch over today's record: an overnight shift's open
        // record is dated yesterday, so an onDate() lookup showed "not clocked in" and
        // offered "Clock in" to someone mid-shift. Falls back to today's row so a
        // normally closed day still reports its in/out times.
        $today = $employee->attendanceRecords()->openPunch(now())->first()
            ?? $employee->attendanceRecords()->onDate(now())->first();

        // CR-03: approved days divided by working days from Monday to today (this
        // week), excluding days fully locked by leave/holiday — the sidebar's only
        // "Timesheet %" figure.
        $tsEnabled = app(FeatureManager::class)->screenAllowed($tenant, 'timesheets');
        $tsPct = 0.0;
        $ts = null;
        if ($tsEnabled) {
            $ts = Timesheet::with(['entries', 'days'])
                ->where('employee_id', $employee->id)
                ->forWeek(now()->startOfWeek())
                ->first();

            $weekStart = now()->startOfWeek();
            $locked = app(LockedDays::class)->forWeek($employee, $weekStart);
            $rules = app(DayRules::class);
            $todayDate = now()->startOfDay();

            $workingDays = array_filter(
                $rules->weekWorkingDays($weekStart),
                fn (string $iso) => Carbon::parse($iso)->lte($todayDate) && ($locked[$iso]['percentage'] ?? 0) < DayCapacity::for($iso),
            );

            if ($workingDays !== []) {
                $approved = $ts
                    ? $ts->days->filter(fn ($d) => $d->status === 'approved' && in_array($d->entry_date->toDateString(), $workingDays, true))->count()
                    : 0;
                $tsPct = round($approved / count($workingDays) * 100, 1);
            }
        }

        // Overdue = past Friday 5pm AND this week isn't fully filled. Drives the
        // app-wide red banner. One light indexed lookup per page load.
        $tsOverdue = false;
        if ($tsEnabled) {
            // Reuse the sheet fetched above instead of letting isLate re-query it.
            $tsOverdue = app(TimesheetCompliance::class)
                ->isLate($employee, now()->startOfWeek(), $ts, true);
        }

        return [
            'qaShow' => true,
            'qaCi' => $today?->clock_in,
            'qaCo' => $today?->clock_out,
            'qaSpecial' => $this->todaySpecialLine($tenant),
            'qaTsEnabled' => $tsEnabled,
            'qaTsPct' => $tsPct,
            'qaTsOverdue' => $tsOverdue,
            // Unlocks the "See all" company-wide links under each dock row.
            'qaCanSeeAll' => Permissions::canSeeAll($employee, $role),
        ];
    }

    /**
     * The sidebar dock's "special work day" line for today, or null when no rule matches.
     *
     * @return array{en: string, ms: string, hours: string}|null
     */
    private function todaySpecialLine(?Tenant $tenant): ?array
    {
        $rule = WorkWeek::for($tenant)->specialRule(now());
        if (! $rule) {
            return null;
        }

        $ordinals = [
            'en' => [1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', -1 => 'Last'],
            'ms' => [1 => 'pertama', 2 => 'kedua', 3 => 'ketiga', 4 => 'keempat', -1 => 'terakhir'],
        ];
        $days = [
            'en' => [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'],
            'ms' => [1 => 'Isnin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Khamis', 5 => 'Jumaat', 6 => 'Sabtu', 7 => 'Ahad'],
        ];
        $weeks = collect($rule->weeks)->sortBy(fn ($w) => $w === -1 ? 9 : $w)->values();

        $title = [];
        foreach (['en', 'ms'] as $lang) {
            $names = $weeks->map(fn ($w) => $ordinals[$lang][$w])->all();
            $joined = count($names) > 1
                ? implode(', ', array_slice($names, 0, -1)).($lang === 'en' ? ' and ' : ' dan ').end($names)
                : $names[0];
            $title[$lang] = $lang === 'en'
                ? "{$joined} {$days['en'][$rule->weekday]}"
                : "{$days['ms'][$rule->weekday]} {$joined}";
        }

        return $title + ['hours' => $rule->startHhmm().'–'.$rule->endHhmm()];
    }

    /** Build only the data the requested screen needs. */
    private function screenData(Request $request, string $screen, string $persona, ?Employee $employee): array
    {
        return match ($screen) {
            // Dashboard scope data (head/chips/queue/railCards/…) is built and merged in
            // by screen() itself, once $scope is known — nothing to add here.
            'dash' => [],
            'directory' => $this->directoryData($request),
            'staff-load' => $this->staffLoadData($request),
            'profile' => $this->profileData($request),
            'profile-test' => app(ProfileTestController::class)->screenData($request, $employee),
            'profile-test-admin' => app(ProfileTestController::class)->adminData($request),
            'profile-test-results' => app(ProfileTestController::class)->resultsData($request, $employee),
            'board' => $this->boardScreenData($request, $employee),
            'team-board' => $this->teamBoardData($request),
            'workload' => $this->workloadData(),
            'attendance' => $this->attendanceData($employee),
            'leave' => $this->leaveData($request, $employee, queues: false),
            'approvals-leave' => $this->leaveData($request, $employee),
            'payroll-my', 'payroll-transaction', 'payroll-process', 'payroll-review', 'payroll-payment', 'payroll-form' => $this->payrollData($request, $employee),
            'kpi' => ['items' => $employee?->kpiItems()->get() ?? collect()],
            'achievements' => $this->achievementsData($request->attributes->get('tenantRole', 'employee')),
            'reviews' => $this->reviewsData($employee, $request->attributes->get('tenantRole', 'employee')),
            // One claims view serves My Claims, Approvals > Claims and All Claims, each showing
            // its own part (see screens/claims.blade.php and the view resolve below).
            'claims' => $this->claimsData($request, $employee),
            'approvals-claims' => $this->claimsData($request, $employee, 'queue'),
            'claims-all' => $this->claimsData($request, $employee, 'all'),
            'approvals-timesheet' => app(TimesheetController::class)->approvalsData($employee),
            'claims-settings' => app(ClaimController::class)->settingsData(),
            'assets' => $this->assetsData($request),
            'training' => $this->trainingData($request),
            'orgchart' => app(OrgController::class)->screenData($request, $employee),
            'progression' => app(ProgressionController::class)->screenData($request),
            'reports' => $this->reportsData(),
            'handbook' => $this->handbookData($employee),
            'settings' => $this->settingsData($request),
            'attendance-admin' => app(AttendanceAdminController::class)->screenData($request),
            'leave-setup' => app(LeaveSetupController::class)->screenData($request),
            'recurring' => app(RecurringTaskController::class)->screenData($request),
            'management-meeting' => app(ManagementMeetingController::class)->screenData($request),
            'attendance-report' => app(AttendanceReportController::class)->screenData($request),
            'leave-report' => app(LeaveReportController::class)->screenData($request),
            'position' => app(PositionController::class)->screenData($request),
            'roles' => $this->rolesData(),
            'setup' => app(SetupController::class)->screenData($request),
            'audit' => ['logs' => $this->auditLogsData()],
            'changelog' => ['releases' => Changelog::releases()],
            'roster' => app(RosterController::class)->screenData($request, $employee),
            'documents' => app(DocumentController::class)->screenData($request, $employee),
            'surveys' => app(SurveyController::class)->screenData($request, $employee),
            'helpdesk' => app(HelpdeskController::class)->screenData($request, $employee),
            'events' => app(EventController::class)->screenData($request, $employee),
            'memos' => app(MemoController::class)->screenData($request, $employee),
            'office-requests' => app(OfficeRequestController::class)->screenData($request, $employee),
            'shared-resources' => app(SharedResourceController::class)->screenData($request),
            'offboarding' => app(OffboardingController::class)->screenData($request, $employee),
            'goals' => app(GoalController::class)->screenData($request, $employee),
            'recruitment' => app(RecruitmentController::class)->screenData($request, $employee),
            'loans' => app(LoanController::class)->screenData($request, $employee),
            'travel' => app(TravelController::class)->screenData($request, $employee),
            'rooms' => app(RoomController::class)->screenData($request, $employee),
            'cases' => app(CaseController::class)->screenData($request, $employee),
            'ideas' => app(IdeaController::class)->screenData($request, $employee),
            'knowledge-bank' => app(KnowledgeController::class)->screenData($request, $employee),
            'awards' => app(AwardController::class)->screenData($request, $employee),
            'wins' => $this->winsData($request, $employee),
            'wrapped' => app(WrappedController::class)->screenData($request, $employee),
            'plot-twist' => app(PlotTwistController::class)->screenData($request, $employee),
            'side-quests' => app(SideQuestController::class)->screenData($request, $employee),
            'tot' => app(TotController::class)->screenData($request, $employee),
            'tot-roster' => app(TotController::class)->rosterData($request, $employee),
            'messages' => app(MessageController::class)->screenData($request, $employee),
            'benefits' => app(BenefitController::class)->screenData($request, $employee),
            'expenses' => app(ExpenseController::class)->screenData($request, $employee),
            'probation' => app(ProbationController::class)->screenData($request, $employee),
            'overtime' => app(OvertimeController::class)->screenData($request, $employee),
            'calendar' => app(CalendarController::class)->screenData($request, $employee),
            'resignation' => app(ResignationController::class)->screenData($request, $employee),
            'compliance' => app(ComplianceController::class)->screenData($request, $employee),
            'timesheets' => app(TimesheetController::class)->screenData($request, $employee),
            'timesheet-setup' => app(TimesheetAdminController::class)->screenData($request),
            'projects', 'project-quick-create' => app(ProjectController::class)->screenData($request),
            'timesheet-reports' => app(TimesheetController::class)->reportData($request, $employee),
            'learning' => app(LearningController::class)->screenData($request, $employee),
            'skills' => app(SkillController::class)->screenData($request, $employee),
            'referrals' => app(ReferralController::class)->screenData($request, $employee),
            'shiftswap' => app(ShiftSwapController::class)->screenData($request, $employee),
            'pettycash' => app(PettyCashController::class)->screenData($request, $employee),
            'vehicles' => app(VehicleController::class)->screenData($request, $employee),
            'wellness' => app(WellnessController::class)->screenData($request, $employee),
            'security' => ['passkeyEnabled' => app(FeatureManager::class)->value(app(CurrentTenant::class)->get(), 'security.passkey') !== 'off'],
            default => [],
        };
    }

    /**
     * Wins page (The Playground): Big Deals, Victory Bells and shared Amanahku Wrapped
     * stories interleaved newest-first, an archive not a window (CR-24 + CR-28 + CR-22).
     *
     * @return array{deals: Collection, bells: Collection, rows: Collection}
     */
    private function winsData(Request $request, ?Employee $employee): array
    {
        $bigDeal = app(BigDealController::class)->screenData($request, $employee);
        $victoryBell = app(VictoryBellController::class)->screenData($request, $employee);

        // CR-22: shared Wrapped stories join the same archive, newest-shared first.
        $wrapped = app(WrappedController::class)->winsRows();

        $rows = $bigDeal['deals']->map(fn (array $row) => $row + ['kind' => 'big-deal', 'at' => $row['deal']->published_at])
            ->concat($victoryBell['bells']->map(fn (array $row) => $row + ['kind' => 'victory-bell', 'at' => $row['bell']->rung_at]))
            ->concat($wrapped)
            ->sortByDesc('at')
            ->values();

        return $bigDeal + $victoryBell + ['rows' => $rows];
    }

    private function auditLogsData(): Collection
    {
        $logs = AuditLog::latest()->take(50)->get();

        $displayNames = Employee::withoutGlobalScope('tenant')
            ->whereIn('user_id', $logs->pluck('user_id')->filter())
            ->get()
            ->keyBy('user_id');

        return $logs->map(function (AuditLog $log) use ($displayNames): object {
            $emp = $displayNames->get($log->user_id);

            return (object) [
                'action' => $log->action,
                'target' => $log->target,
                'actor_name' => $emp?->display_name ?? $log->actor_name,
                'created_at' => $log->created_at,
                'field' => $log->field,
                'old' => $log->displayValue('old_value'),
                'new' => $log->displayValue('new_value'),
                'reason' => $log->reason,
            ];
        });
    }
}
