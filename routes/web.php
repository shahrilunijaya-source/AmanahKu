<?php

use App\Http\Controllers\AchievementController;
use App\Http\Controllers\ActivationController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\ApiDocsController;
use App\Http\Controllers\AppController;
use App\Http\Controllers\AppearanceController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AttendanceAdminController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceReportController;
use App\Http\Controllers\AttendanceReportExportController;
use App\Http\Controllers\AwardController;
use App\Http\Controllers\BatchProgressionController;
use App\Http\Controllers\BenefitController;
use App\Http\Controllers\BigDealController;
use App\Http\Controllers\BirthdayWishController;
use App\Http\Controllers\CalendarNoteController;
use App\Http\Controllers\CalendarSyncController;
use App\Http\Controllers\CaseController;
use App\Http\Controllers\ClaimController;
use App\Http\Controllers\ClaimCorrectionController;
use App\Http\Controllers\CompanySignupController;
use App\Http\Controllers\ComplianceController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EaFormController;
use App\Http\Controllers\EasterEggController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeCoverController;
use App\Http\Controllers\EmploymentRecordController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ExperienceRecordController;
use App\Http\Controllers\FamilyMemberController;
use App\Http\Controllers\FlowerController;
use App\Http\Controllers\ForcePasswordChangeController;
use App\Http\Controllers\FormEController;
use App\Http\Controllers\FridayController;
use App\Http\Controllers\GoalController;
use App\Http\Controllers\GoogleCalendarConnectionController;
use App\Http\Controllers\GreetingLineController;
use App\Http\Controllers\HandbookController;
use App\Http\Controllers\HelpdeskController;
use App\Http\Controllers\IdeaController;
use App\Http\Controllers\KnowledgeController;
use App\Http\Controllers\KpiController;
use App\Http\Controllers\LearningController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\LeaverBackfillController;
use App\Http\Controllers\LeaverPayslipController;
use App\Http\Controllers\LeaveSetupController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\ManagementExceptionsController;
use App\Http\Controllers\ManagementMeetingController;
use App\Http\Controllers\McpDocsController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MemoController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OffboardingController;
use App\Http\Controllers\OfficeRequestController;
use App\Http\Controllers\OidcController;
use App\Http\Controllers\OrgController;
use App\Http\Controllers\OvertimeController;
use App\Http\Controllers\PayrollAbsentController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PayrollCp38Controller;
use App\Http\Controllers\PayrollExportController;
use App\Http\Controllers\PayrollNoticeController;
use App\Http\Controllers\PayrollPcbClearController;
use App\Http\Controllers\PayrollPdfController;
use App\Http\Controllers\PayrollStaffFormController;
use App\Http\Controllers\PayrollSubmissionController;
use App\Http\Controllers\PayrollTp1Controller;
use App\Http\Controllers\PersonalRecordController;
use App\Http\Controllers\PettyCashController;
use App\Http\Controllers\PlotTwistController;
use App\Http\Controllers\PositionController;
use App\Http\Controllers\ProbationController;
use App\Http\Controllers\ProfileTestController;
use App\Http\Controllers\ProgressionController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ReactionController;
use App\Http\Controllers\RecruitmentController;
use App\Http\Controllers\RecurringTaskController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ResignationController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\RosterController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\SharedResourceController;
use App\Http\Controllers\ShiftSwapController;
use App\Http\Controllers\SideQuestController;
use App\Http\Controllers\SkillController;
use App\Http\Controllers\SuperAdmin\ApiKeyController;
use App\Http\Controllers\SuperAdmin\AttendanceAttemptController;
use App\Http\Controllers\SuperAdmin\CompanyController as SuperCompanyController;
use App\Http\Controllers\SuperAdmin\CompanyInviteController as SuperCompanyInviteController;
use App\Http\Controllers\SuperAdmin\ErrorEventController;
use App\Http\Controllers\SuperAdmin\FeatureController;
use App\Http\Controllers\SurveyController;
use App\Http\Controllers\TimesheetAdminController;
use App\Http\Controllers\TimesheetController;
use App\Http\Controllers\TotController;
use App\Http\Controllers\TrainingController;
use App\Http\Controllers\TravelController;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\VictoryBellController;
use App\Http\Controllers\WelcomeWizardController;
use App\Http\Controllers\WellnessController;
use App\Http\Controllers\WorkforceController;
use App\Http\Controllers\WorkItemController;
use App\Http\Controllers\WorkRecordController;
use App\Http\Controllers\WrappedController;
use App\Http\Middleware\ReturnToSettings;
use App\Support\Changelog;
use App\Support\ExperienceOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

// Entry: guests → Fortify login (custom view), authed users → tenant select.
Route::get('/', fn () => Auth::check() ? redirect()->route('tenant.select') : redirect('/login'));

// Enterprise SSO (OIDC, authorization-code flow). Guest-accessible; the controller
// 404s when OIDC isn't configured. Sign-in only — no tenant/role is ever granted here.
Route::get('/auth/oidc/redirect', [OidcController::class, 'redirect'])->name('oidc.redirect');
Route::get('/auth/oidc/callback', [OidcController::class, 'callback'])->name('oidc.callback');

// Company-branded login portal. The standard sign-in form dressed in a company's
// logo, colours and welcome message; remembers the intended workspace so a
// successful sign-in drops the member straight into it. Unknown slugs 404.
Route::get('/login/{tenant:slug}', [AppController::class, 'brandedLogin'])->name('login.branded');

// Account activation via signed, expiring link (alternative to the one-time password).
// Guest-accessible; the signature is validated before the user is shown the form.
Route::get('/activate/{user}', [ActivationController::class, 'show'])->middleware('signed')->name('activation.show');
Route::post('/activate/{user}', [ActivationController::class, 'update'])->middleware('signed')->name('activation.update');

// Public API reference for the apps that consume AmanahKu (Track, DevStage 01,
// SupportOS). No auth on purpose: it documents shapes, not data, and public/openapi.json
// is already served unauthenticated. Deliberately not under /api/*, where the exception
// handler renders every error as JSON — a typo'd URL there would hand a developer a raw
// JSON body instead of a 404 page.
Route::get('/docs/api', [ApiDocsController::class, 'show'])->name('docs.api');

// Invite-link company signup. Fortify's registration feature is off (config/fortify.php),
// so these two routes own /register. The names stay `register` / `register.store`
// because BlockRegistrationWhenDisabled keys on them. Not guest-only: a signed-in
// member may use a link to start a second company. GET is throttled per IP so a
// token cannot be scanned for; POST keeps Fortify's old 5/min.
Route::get('/register', [CompanySignupController::class, 'show'])
    ->middleware('throttle:20,1,signup')->name('register');
Route::post('/register', [CompanySignupController::class, 'store'])
    ->middleware('throttle:5,1,signup-post')->name('register.store');

// Linked from Google's OAuth consent screen, whose reviewers open them logged out.
Route::view('/privacy', 'legal.privacy')->name('privacy');
Route::view('/terms', 'legal.terms')->name('terms');

Route::middleware('auth')->group(function () {
    // Staff-facing guide for the self-service AI access key (Account & security).
    // Authenticated, unlike /docs/api above: this page walks one signed-in person
    // through generating a key that reads their own account's data, so it belongs
    // behind login. Outside the tenant group on purpose — the content doesn't
    // depend on tenant state and stays reachable from anywhere in the app.
    Route::get('/docs/mcp', [McpDocsController::class, 'show'])->name('docs.mcp');

    // Build fingerprint for open tabs. A deploy that ships new JS/CSS changes the Vite
    // manifest hash; the app shell polls this and offers a reload so nobody keeps
    // clicking a page whose assets no longer match the server. Outside the tenant group
    // on purpose — a redirect from those gates would come back as HTML, not JSON.
    // The What's new popup's contents. Fetched only when the popup is about to show,
    // so release notes stay off every other page (see partials/whats-new.blade.php).
    Route::get('/whats-new', function () {
        $latest = Changelog::releases()[0] ?? null;
        $major = array_values(array_filter($latest['entries'] ?? [], fn (array $entry): bool => $entry['major']));

        return response()->json([
            'html' => $major ? view('partials.whats-new-body', ['major' => $major])->render() : '',
            'rest' => count($latest['entries'] ?? []) - count($major),
        ])->header('Cache-Control', 'no-store');
    })->middleware('throttle:60,1,whats-new')->name('whats-new');

    Route::get('/build-id', fn () => response()
        ->json(['id' => Vite::manifestHash()])
        ->header('Cache-Control', 'no-store'))
        ->middleware('throttle:120,1,build-id')
        ->name('build.id');

    // First-sign-in password rotation for invited members (I-008). Outside the tenant
    // group so a freshly-invited user can rotate before selecting a tenant. The
    // ForcePasswordChange middleware funnels every other route here until done.
    Route::get('/password/change', [ForcePasswordChangeController::class, 'show'])->name('password.change');
    Route::post('/password/change', [ForcePasswordChangeController::class, 'update'])->name('password.change.update');

    Route::get('/tenant', [AppController::class, 'tenantSelect'])->name('tenant.select');
    Route::get('/tenant/{tenant:slug}', [AppController::class, 'enterTenant'])->name('tenant.enter');

    // Cross-tenant provisioning console — super-admins only. Sits outside the tenant
    // group because a super-admin operates above any single company.
    Route::middleware('super.admin')->prefix('admin')->name('superadmin.')->group(function () {
        Route::get('/companies', [SuperCompanyController::class, 'index'])->name('companies.index');
        Route::get('/companies/new', [SuperCompanyController::class, 'create'])->name('companies.create');
        Route::post('/companies', [SuperCompanyController::class, 'store'])->name('companies.store');
        Route::get('/companies/{tenant:slug}/edit', [SuperCompanyController::class, 'edit'])->name('companies.edit');
        Route::get('/companies/{tenant:slug}', [SuperCompanyController::class, 'show'])->name('companies.show');
        Route::post('/companies/{tenant:slug}', [SuperCompanyController::class, 'update'])->name('companies.update');
        Route::post('/companies/{tenant:slug}/category', [SuperCompanyController::class, 'updateCategory'])->name('companies.category');
        Route::post('/companies/{tenant:slug}/status', [SuperCompanyController::class, 'setStatus'])->name('companies.status');
        Route::post('/companies/{tenant:slug}/members', [SuperCompanyController::class, 'assignMember'])->name('companies.members.assign');
        // Empty companies only (test or mistaken signups); see CompanyController::destroy.
        Route::post('/companies/{tenant:slug}/delete', [SuperCompanyController::class, 'destroy'])->name('companies.destroy');
        Route::get('/companies/{tenant:slug}/features', [FeatureController::class, 'show'])->name('companies.features');
        Route::post('/companies/{tenant:slug}/features', [FeatureController::class, 'update'])->name('companies.features.update');
        // Signup links: one-use, seven-day invites that let the person in charge of a
        // new company provision it themselves (see CompanySignupController).
        Route::post('/invites', [SuperCompanyInviteController::class, 'store'])->name('invites.store');
        Route::post('/invites/{invite}/delete', [SuperCompanyInviteController::class, 'destroy'])->name('invites.destroy');

        // Machine API keys, per company. An app key belongs to an ApiClient rather than
        // a staff member, so it survives that person leaving and carries only the scopes
        // ticked here. Super-admin only: a key that reads projects is one mis-tick away
        // from a key that reads payslips.
        Route::get('/companies/{tenant:slug}/api-keys', [ApiKeyController::class, 'index'])->name('companies.api-keys');
        Route::post('/companies/{tenant:slug}/api-keys', [ApiKeyController::class, 'store'])->name('companies.api-keys.store');
        Route::post('/companies/{tenant:slug}/api-keys/{token}/revoke', [ApiKeyController::class, 'revoke'])->name('companies.api-keys.revoke');

        // Captured production faults. A user reports the reference printed on the error
        // page and this is where it is read back. Super-admin only: a stack trace names
        // internal files and the person who hit it.
        Route::get('/errors', [ErrorEventController::class, 'index'])->name('errors.index');
        // Declared before the bound route, so the word is never read as a record id.
        Route::get('/errors/self-test', [ErrorEventController::class, 'selfTest'])->name('errors.self-test');
        Route::get('/errors/{errorEvent}', [ErrorEventController::class, 'show'])->name('errors.show');
        // Recorded clock attempts, refusals included. A refused punch is ordinary HTTP
        // traffic, so it reaches no log and no error tracker; this is where it is read
        // back. Super-admin only: it names staff and their devices.
        Route::get('/attendance-attempts', [AttendanceAttemptController::class, 'index'])->name('attendance-attempts.index');
    });

    // Everything inside the shell is tenant-scoped. company.active blocks suspended/
    // expired companies; module.enabled 404s any /app/* path (screen OR write route)
    // whose owning module is disabled for the tenant.
    // ReturnToSettings: a setting saved from a screen opened by a Settings row lands back on Settings.
    Route::middleware(['tenant', 'company.active', 'not.archived', 'module.enabled', ReturnToSettings::class])->group(function () {
        // Write-paths (state-changing) — defined before the catch-all screen route.
        Route::post('/app/dashboard/prefs', [AppController::class, 'updateDashboardPrefs'])->name('dashboard.prefs.update');
        Route::get('/app/audit/export', [AppController::class, 'auditExport'])->name('audit.export');
        // One dashboard card, rebuilt for another period. Read-only and gated the
        // same way the dashboard gates the card itself, so the arrows cannot reach
        // a widget the viewer's role or the tenant's modules keep off their page.
        Route::get('/app/dashboard/widget/{widget}', [AppController::class, 'dashboardWidgetPartial'])->name('dashboard.widget');
        // Personal tab of the calendar widget: private day notes and pinned cards.
        Route::post('/app/dashboard/calendar-notes', [CalendarNoteController::class, 'store'])->name('calendar-notes.store');
        Route::patch('/app/dashboard/calendar-notes/{note}', [CalendarNoteController::class, 'update'])->name('calendar-notes.update');
        Route::delete('/app/dashboard/calendar-notes/{note}', [CalendarNoteController::class, 'destroy'])->name('calendar-notes.destroy');
        Route::post('/app/leave', [LeaveController::class, 'store'])->name('leave.store');
        // HR grants quota of an HR-granted type (Replacement) — see LeaveController::grant.
        Route::post('/app/leave/grant', [LeaveController::class, 'grant'])->name('leave.grant');
        // HR fixes a grant it already made — days and remark only, see LeaveController::updateGrant.
        Route::patch('/app/leave/grant/{grant}', [LeaveController::class, 'updateGrant'])->name('leave.grant.update');
        Route::post('/app/leave/{leaveRequest}/verify', [LeaveController::class, 'verify'])->name('leave.verify');
        Route::post('/app/leave/{leaveRequest}/approve', [LeaveController::class, 'approve'])->name('leave.approve');
        Route::post('/app/leave/{leaveRequest}/reject', [LeaveController::class, 'reject'])->name('leave.reject');
        Route::post('/app/leave/{leaveRequest}/cancel', [LeaveController::class, 'cancel'])->name('leave.cancel');
        Route::post('/app/leave/bulk-verify', [LeaveController::class, 'bulkVerify'])->name('leave.bulk-verify');
        Route::post('/app/leave/bulk-approve', [LeaveController::class, 'bulkApprove'])->name('leave.bulk-approve');
        Route::get('/app/leave/{leaveRequest}/attachment', [LeaveController::class, 'attachment'])->name('leave.attachment');
        Route::post('/app/leave-setup', [LeaveSetupController::class, 'save'])->name('leave.setup.save');
        // Leave-type master list managed on the Leave Setup screen. 'standard' is declared
        // before the {leaveType} wildcard so it isn't parsed as an id.
        Route::post('/app/leave-setup/types', [LeaveSetupController::class, 'storeLeaveType'])->name('leave.types.store');
        Route::post('/app/leave-setup/types/standard', [LeaveSetupController::class, 'loadStandardTypes'])->name('leave.types.standard');
        Route::post('/app/leave-setup/types/{leaveType}', [LeaveSetupController::class, 'updateLeaveType'])->name('leave.types.update');
        // Read-only: how many staff a change to this type would move, shown before saving.
        Route::post('/app/leave-setup/types/{leaveType}/preview', [LeaveSetupController::class, 'previewLeaveType'])->name('leave.types.preview');
        Route::post('/app/leave-setup/types/{leaveType}/delete', [LeaveSetupController::class, 'deleteLeaveType'])->name('leave.types.delete');
        // Public holidays managed alongside leave types on the Leave Setup screen.
        Route::post('/app/leave-setup/holidays', [LeaveSetupController::class, 'storeHoliday'])->name('holiday.store');
        Route::post('/app/leave-setup/holidays/standard', [LeaveSetupController::class, 'loadStandardHolidays'])->name('holiday.standard');
        Route::post('/app/leave-setup/holidays/{holiday}', [LeaveSetupController::class, 'updateHoliday'])->name('holiday.update');
        Route::post('/app/leave-setup/holidays/{holiday}/greeting', [LeaveSetupController::class, 'updateHolidayGreeting'])->name('holiday.greeting');
        Route::post('/app/leave-setup/holidays/{holiday}/delete', [LeaveSetupController::class, 'deleteHoliday'])->name('holiday.delete');
        // Throttled: every post accepts a 4MB selfie, and a real day needs two punches, not
        // twenty. The cap stops a stuck client (or a bored one) from filling the disk.
        //
        // The third argument is the bucket name, and it is not optional decoration. An
        // authenticated request is keyed on sha1(user id) ALONE — the route plays no part
        // (ThrottleRequests::resolveRequestSignature) — so every bare `throttle:` in this
        // file used to share one counter per person. The header pollers on every app page
        // (messages.summary every 5-7s, notifications.summary every 15-20s) spend ~13 of
        // these 20 attempts a minute on their own, and a second open tab spends the rest:
        // staff were then refused three clock-ins in a row for traffic they never made
        // (21 Aug 2026, and twice on 12 Aug). Naming the bucket is what makes this cap mean
        // "twenty punches" rather than "twenty of anything". Every throttle in this file is
        // named for the same reason — do not drop the name when editing one.
        Route::post('/app/attendance/clock', [AttendanceController::class, 'clock'])
            ->middleware('throttle:20,1,clock')
            ->name('attendance.clock');
        // A fresh CSRF token for a clock page left open for hours, fetched just before the
        // punch is sent; a signed-out or workspace-less session answers 401 / a redirect.
        Route::get('/app/attendance/token', [AttendanceController::class, 'token'])->name('attendance.token');
        // Auth-gated clock selfie stream from the private disk — {slot} is 'in' or 'out' (AK-SEC-05).
        Route::get('/app/attendance/photos/{record}/{slot}', [AttendanceController::class, 'photo'])->name('attendance.photo');
        // Attendance setup (client sites + work arrangements) — privileged; screen GET is role-gated in AppController.
        // Branch geofences moved to Company Settings → Branches (admin.branches.*).
        Route::post('/app/attendance-admin/sites', [AttendanceAdminController::class, 'storeSite'])->name('attendance.admin.sites.store');
        Route::post('/app/attendance-admin/sites/{site}', [AttendanceAdminController::class, 'updateSite'])->name('attendance.admin.sites.update');
        Route::post('/app/attendance-admin/sites/{site}/delete', [AttendanceAdminController::class, 'deleteSite'])->name('attendance.admin.sites.delete');
        Route::post('/app/attendance-admin/staff/{employee}', [AttendanceAdminController::class, 'updateEmployee'])->name('attendance.admin.staff');
        Route::post('/app/attendance-admin/wfh-policy', [AttendanceAdminController::class, 'updateWfhPolicy'])->name('attendance.admin.wfh-policy');
        // Reverse a misclicked punch — narrower than the rest of this group (hr/director/super-admin only, checked in the controller).
        Route::post('/app/attendance-admin/records/{record}/reverse', [AttendanceAdminController::class, 'reversePunch'])->name('attendance.admin.records.reverse');
        // Fill in a forgotten clock-out — same narrow gate as reversing one.
        Route::post('/app/attendance-admin/records/{record}/clock-out', [AttendanceAdminController::class, 'amendClockOut'])->name('attendance.admin.records.amend');
        // Position rate card (manday/manhour costing bands) — privileged; screen GET is role-gated in AppController.
        Route::post('/app/position', [PositionController::class, 'store'])->name('position.store');
        // Bulk import — register before the /{position} wildcard so "import" isn't read as an id.
        Route::post('/app/position/import', [PositionController::class, 'import'])->name('position.import');
        Route::post('/app/position/{position}', [PositionController::class, 'update'])->name('position.update');
        Route::post('/app/position/{position}/delete', [PositionController::class, 'destroy'])->name('position.destroy');
        Route::post('/app/position/assign/{employee}', [PositionController::class, 'assign'])->name('position.assign');
        Route::post('/app/claims', [ClaimController::class, 'store'])->name('claims.store');
        Route::post('/app/claims/settings', [ClaimController::class, 'updateSettings'])->name('claims.settings.update');
        Route::post('/app/claims/{claim}/verify', [ClaimController::class, 'verify'])->name('claims.verify');
        Route::post('/app/claims/{claim}/approve', [ClaimController::class, 'approve'])->name('claims.approve');
        Route::post('/app/claims/{claim}/reject', [ClaimController::class, 'reject'])->name('claims.reject');
        Route::post('/app/claims/{claim}/cancel', [ClaimController::class, 'cancel'])->name('claims.cancel');
        // HR corrects or cancels someone else's approved claim; payroll follows (ClaimCorrectionController).
        Route::post('/app/claims/{claim}/hr-cancel', [ClaimCorrectionController::class, 'cancel'])->name('claims.hr.cancel');
        Route::post('/app/claims/{claim}/hr-correct', [ClaimCorrectionController::class, 'correct'])->name('claims.hr.correct');
        // The All claims ledger as CSV, same filters and columns as the screen (management/hr).
        Route::get('/app/claims/export', [ClaimController::class, 'export'])->name('claims.export');
        Route::get('/app/claims/{claim}/receipt', [ClaimController::class, 'receipt'])->name('claims.receipt');
        Route::get('/app/claims/form/{employee}', [ClaimController::class, 'form'])->name('claims.form');
        Route::post('/app/handbook/{section}/acknowledge', [HandbookController::class, 'acknowledge'])->name('handbook.acknowledge');
        Route::post('/app/achievements', [AchievementController::class, 'store'])->name('achievements.store');
        Route::post('/app/reviews/{review}/acknowledge', [ReviewController::class, 'acknowledge'])->name('reviews.acknowledge');
        Route::post('/app/reviews/{review}/self-assessment', [ReviewController::class, 'selfAssessment'])->name('reviews.self');
        Route::post('/app/reviews/{review}/complete', [ReviewController::class, 'complete'])->name('reviews.complete');
        Route::post('/app/reviews/{review}/rate', [ReviewController::class, 'rate'])->name('reviews.rate');
        Route::post('/app/board', [WorkItemController::class, 'store'])->name('work.store');
        Route::post('/app/board/assign/{employee}', [WorkItemController::class, 'assign'])->name('work.assign');
        // Ahead of the {workItem} show route below — otherwise "archived" would bind as an id.
        Route::get('/app/board/archived', [WorkItemController::class, 'archived'])->name('work.archived');
        Route::get('/app/board/{workItem}', [WorkItemController::class, 'show'])->name('work.show');
        Route::post('/app/board/{workItem}/move', [WorkItemController::class, 'move'])->name('work.move');
        // CR-30: explicit escalation, the one thing a reaction never is.
        Route::post('/app/board/{workItem}/request-help', [WorkItemController::class, 'requestHelp'])->name('work.request-help');
        // CR-18: the social activity's event link and HR's off-boarding hand-over.
        Route::post('/app/board/{workItem}/link-event', [WorkItemController::class, 'linkEvent'])->name('work.link-event');
        Route::post('/app/board/{workItem}/reassign', [WorkItemController::class, 'reassign'])->name('work.reassign');
        Route::post('/app/board/{workItem}/archive', [WorkItemController::class, 'archive'])->name('work.archive');
        Route::post('/app/board/{workItem}/cancel', [WorkItemController::class, 'cancel'])->name('work.cancel');
        Route::post('/app/board/{workItem}/restore', [WorkItemController::class, 'restore'])->name('work.restore');
        Route::patch('/app/board/{workItem}', [WorkItemController::class, 'update'])->name('work.update');
        Route::delete('/app/board/{workItem}', [WorkItemController::class, 'destroy'])->name('work.destroy');
        // AI Workforce Intelligence — "Apply" a recommendation as an in-app nudge (privileged only).
        Route::post('/app/workload/apply', [WorkforceController::class, 'apply'])->name('workforce.apply');
        Route::post('/app/board/{workItem}/bell', [WorkItemController::class, 'ring'])->name('work.bell');
        Route::post('/app/board/{workItem}/comments', [WorkItemController::class, 'comment'])->name('work.comment');
        Route::post('/app/board/{workItem}/comments/preview', [WorkItemController::class, 'commentPreview'])->name('work.comment.preview');
        Route::patch('/app/board/comments/{comment}', [WorkItemController::class, 'commentUpdate'])->name('work.comment.update');
        Route::delete('/app/board/comments/{comment}', [WorkItemController::class, 'commentDestroy'])->name('work.comment.destroy');
        Route::get('/app/board/comments/attachments/{attachment}', [WorkItemController::class, 'commentAttachment'])->name('work.comment.attachment');
        Route::get('/app/settings/google-calendar/connect', [GoogleCalendarConnectionController::class, 'redirect'])->name('google-calendar.redirect');
        Route::get('/app/settings/google-calendar/callback', [GoogleCalendarConnectionController::class, 'callback'])->name('google-calendar.callback');
        Route::post('/app/settings/google-calendar/disconnect', [GoogleCalendarConnectionController::class, 'disconnect'])->name('google-calendar.disconnect');
        // The task board's Google Calendar control (status, Sync now, Retry). JSON only.
        Route::get('/app/calendar-sync/status', [CalendarSyncController::class, 'status'])->name('calendar-sync.status');
        Route::post('/app/calendar-sync/sync', [CalendarSyncController::class, 'sync'])->name('calendar-sync.sync');
        Route::post('/app/calendar-sync/retry/{workItem}', [CalendarSyncController::class, 'retry'])->name('calendar-sync.retry');
        Route::post('/app/calendar-sync/retry-event/{event}', [CalendarSyncController::class, 'retryEvent'])->name('calendar-sync.retry-event');
        Route::post('/app/employees', [EmployeeController::class, 'store'])->name('employees.store');
        Route::post('/app/employees/import', [EmployeeController::class, 'import'])->name('employees.import');
        Route::post('/app/employees/joined-dates/preview', [EmployeeController::class, 'joinedDatesPreview'])->name('employees.joined-dates.preview');
        Route::post('/app/employees/joined-dates/apply', [EmployeeController::class, 'joinedDatesApply'])->name('employees.joined-dates.apply');
        Route::post('/app/employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
        Route::post('/app/employees/{employee}/employment', [EmploymentRecordController::class, 'update'])->name('employees.employment.update');
        Route::post('/app/employees/{employee}/personal', [PersonalRecordController::class, 'update'])->whereNumber('employee')->name('employees.personal.update');
        Route::post('/app/employees/{employee}/family', [FamilyMemberController::class, 'store'])->whereNumber('employee')->name('employees.family.store');
        Route::post('/app/family/{member}', [FamilyMemberController::class, 'update'])->whereNumber('member')->name('employees.family.update');
        Route::post('/app/family/{member}/delete', [FamilyMemberController::class, 'destroy'])->whereNumber('member')->name('employees.family.destroy');
        $experienceTypes = array_keys(ExperienceOptions::TYPES);
        Route::post('/app/employees/{employee}/experience/{type}', [ExperienceRecordController::class, 'store'])->whereNumber('employee')->whereIn('type', $experienceTypes)->name('employees.experience.store');
        Route::post('/app/experience/{type}/{id}', [ExperienceRecordController::class, 'update'])->whereIn('type', $experienceTypes)->whereNumber('id')->name('employees.experience.update');
        Route::post('/app/experience/{type}/{id}/delete', [ExperienceRecordController::class, 'destroy'])->whereIn('type', $experienceTypes)->whereNumber('id')->name('employees.experience.destroy');
        Route::post('/app/employees/{employee}/work', [WorkRecordController::class, 'update'])->name('employees.work.update');
        Route::post('/app/employees/assets/{asset}/details', [AssetController::class, 'updateDetails'])->name('assets.details');
        Route::post('/app/employees/{employee}/delete', [EmployeeController::class, 'destroy'])->name('employees.destroy');
        Route::post('/app/employees/{employee}/restore', [EmployeeController::class, 'restore'])->name('employees.restore');
        Route::post('/app/leavers/preview', [LeaverBackfillController::class, 'preview'])->name('leavers.preview');
        Route::post('/app/leavers/apply', [LeaverBackfillController::class, 'apply'])->name('leavers.apply');
        Route::post('/app/employees/{employee}/payroll-only', [EmployeeController::class, 'payrollOnly'])->name('employees.payroll-only');
        // Profile cover photo. Owner uploads; owner or HR/management removes. See EmployeeCoverController.
        Route::post('/app/employees/{employee}/cover', [EmployeeCoverController::class, 'update'])->name('employees.cover.update');
        Route::post('/app/employees/{employee}/cover/delete', [EmployeeCoverController::class, 'destroy'])->name('employees.cover.destroy');
        Route::post('/app/employees/{employee}/force-delete', [EmployeeController::class, 'forceDelete'])->name('employees.force-delete');
        Route::post('/app/progression/batch/update', [BatchProgressionController::class, 'batchUpdate'])->name('progression.batch.update');
        Route::post('/app/progression/batch/salary', [BatchProgressionController::class, 'batchSalary'])->name('progression.batch.salary');
        Route::post('/app/progression/{employee}/confirm', [ProgressionController::class, 'confirm'])->whereNumber('employee')->name('progression.confirm');
        Route::post('/app/progression/{employee}/update', [ProgressionController::class, 'update'])->whereNumber('employee')->name('progression.update');
        Route::post('/app/progression/{employee}/resign', [ProgressionController::class, 'resign'])->whereNumber('employee')->name('progression.resign');
        Route::post('/app/progression/record/{progression}', [ProgressionController::class, 'updateRecord'])->whereNumber('progression')->name('progression.record.update');
        Route::post('/app/progression/{employee}/withdraw-resignation', [ProgressionController::class, 'withdrawResignation'])->whereNumber('employee')->name('progression.withdraw');
        Route::post('/app/progression/{employee}/undo-confirmation', [ProgressionController::class, 'undoConfirmation'])->whereNumber('employee')->name('progression.undo-confirmation');
        Route::post('/app/progression/{employee}/rehire', [ProgressionController::class, 'rehire'])->whereNumber('employee')->name('progression.rehire');
        Route::post('/app/org/move', [OrgController::class, 'move'])->name('org.move');
        Route::post('/app/org/verifiers/{employee}', [OrgController::class, 'setVerifiers'])->name('org.verifiers');
        Route::post('/app/kpi/{kpiItem}', [KpiController::class, 'update'])->name('kpi.update');
        Route::post('/app/training', [TrainingController::class, 'store'])->name('training.store');
        Route::post('/app/training/{training}/complete', [TrainingController::class, 'complete'])->name('training.complete');
        Route::post('/app/assets', [AssetController::class, 'store'])->name('assets.store');
        Route::post('/app/assets/{asset}/assign', [AssetController::class, 'assign'])->name('assets.assign');
        Route::post('/app/assets/{asset}/release', [AssetController::class, 'release'])->name('assets.release');
        Route::post('/app/announcements', [AnnouncementController::class, 'store'])->name('announcements.store');
        // Company onboarding wizard (privileged) — ordered shell over existing CRUD.
        Route::post('/app/setup/step', [SetupController::class, 'markStep'])->name('setup.step');
        Route::post('/app/setup/finish', [SetupController::class, 'finish'])->name('setup.finish');
        // Staff first-login wizard (self-service). Reachable while profile.complete gates
        // the rest of the shell; each step also doubles as the self-edit path for that data.
        Route::get('/app/welcome', [WelcomeWizardController::class, 'show'])->name('welcome.show');
        Route::post('/app/welcome/personal', [WelcomeWizardController::class, 'savePersonal'])->name('welcome.personal');
        Route::post('/app/welcome/bank', [WelcomeWizardController::class, 'saveBank'])->name('welcome.bank');
        Route::post('/app/welcome/certificate', [WelcomeWizardController::class, 'uploadCertificate'])->middleware('throttle:20,1,welcome-cert')->name('welcome.certificate');
        Route::post('/app/welcome/finish', [WelcomeWizardController::class, 'finish'])->name('welcome.finish');
        Route::post('/app/admin/settings', [AdminController::class, 'updateSettings'])->name('admin.settings.update');
        Route::post('/app/admin/settings/statutory', [AdminController::class, 'updateStatutory'])->name('admin.settings.statutory');
        Route::post('/app/admin/work-week', [AdminController::class, 'updateWorkWeek'])->name('admin.workweek.update');
        Route::post('/app/admin/work-day-rules', [AdminController::class, 'storeWorkDayRule'])->name('admin.workdayrules.store');
        Route::put('/app/admin/work-day-rules/{workDayRule}', [AdminController::class, 'updateWorkDayRule'])->name('admin.workdayrules.update');
        Route::delete('/app/admin/work-day-rules/{workDayRule}', [AdminController::class, 'destroyWorkDayRule'])->name('admin.workdayrules.destroy');
        Route::post('/app/admin/approval-escalation', [AdminController::class, 'updateApprovalEscalation'])->name('admin.approval-escalation.update');
        // Dashboard greeting bank (CR-33) — HR curates it on Company Settings.
        Route::post('/app/admin/greetings', [GreetingLineController::class, 'store'])->name('admin.greetings.store');
        // CR-30 reaction set: read by every picker, curated by HR on Company Settings.
        Route::get('/app/reactions', [ReactionController::class, 'index'])->name('reactions.index');
        Route::post('/app/admin/reactions', [ReactionController::class, 'store'])->name('admin.reactions.store');
        Route::post('/app/admin/reactions/{key}/retire', [ReactionController::class, 'retire'])->name('admin.reactions.retire');
        // CR-18 recurring schedules: HR and management create, skip a period, pause, resume.
        Route::post('/app/admin/recurring', [RecurringTaskController::class, 'store'])->name('admin.recurring.store');
        Route::post('/app/admin/recurring/{recurringTask}/skip', [RecurringTaskController::class, 'skip'])->name('admin.recurring.skip');
        Route::post('/app/admin/recurring/{recurringTask}/pause', [RecurringTaskController::class, 'pause'])->name('admin.recurring.pause');
        Route::post('/app/admin/recurring/{recurringTask}/resume', [RecurringTaskController::class, 'resume'])->name('admin.recurring.resume');
        // CR-34: management meeting day/time, reminder recipients and HR pause.
        Route::post('/app/admin/management-meeting', [ManagementMeetingController::class, 'update'])->name('admin.management-meeting.update');
        Route::post('/app/admin/greetings/{greetingLine}', [GreetingLineController::class, 'update'])->name('admin.greetings.update');
        Route::post('/app/admin/greetings/{greetingLine}/delete', [GreetingLineController::class, 'delete'])->name('admin.greetings.delete');
        // Any signed-in employee can suggest a line; HR approves it above.
        Route::post('/app/greetings/suggest', [GreetingLineController::class, 'suggest'])->name('greetings.suggest');
        // CR-31 dashboard/board easter-egg bank — HR curates it on Company Settings.
        Route::post('/app/admin/eggs', [EasterEggController::class, 'store'])->name('admin.eggs.store');
        Route::post('/app/admin/eggs/{easterEgg}', [EasterEggController::class, 'update'])->name('admin.eggs.update');
        Route::post('/app/admin/eggs/{easterEgg}/delete', [EasterEggController::class, 'delete'])->name('admin.eggs.delete');
        Route::post('/app/admin/features', [AdminController::class, 'updateFeatures'])->name('admin.features.update');
        Route::post('/app/admin/roles/{user}', [AdminController::class, 'updateRole'])->name('admin.roles.update');
        Route::post('/app/admin/scope/{user}', [AdminController::class, 'updateScope'])->name('admin.scope.update');
        Route::post('/app/admin/permissions/{user}', [AdminController::class, 'updatePermissions'])->name('admin.permissions.update');
        // Org structure (branches + departments) — name/state CRUD; geofence stays on Attendance Setup.
        Route::post('/app/admin/branches', [AdminController::class, 'storeBranch'])->name('admin.branches.store');
        Route::post('/app/admin/branches/{branch}', [AdminController::class, 'updateBranch'])->name('admin.branches.update');
        Route::post('/app/admin/branches/{branch}/delete', [AdminController::class, 'deleteBranch'])->name('admin.branches.delete');
        Route::post('/app/admin/departments', [AdminController::class, 'storeDepartment'])->name('admin.departments.store');
        Route::post('/app/admin/departments/{department}', [AdminController::class, 'updateDepartment'])->name('admin.departments.update');
        Route::post('/app/admin/departments/{department}/delete', [AdminController::class, 'deleteDepartment'])->name('admin.departments.delete');
        // Staff levels (grades) + employment types — tenant lookups used on staff records.
        Route::post('/app/admin/staff-levels', [AdminController::class, 'storeStaffLevel'])->name('admin.staff-levels.store');
        Route::post('/app/admin/staff-levels/{staffLevel}', [AdminController::class, 'updateStaffLevel'])->name('admin.staff-levels.update');
        Route::post('/app/admin/staff-levels/{staffLevel}/delete', [AdminController::class, 'deleteStaffLevel'])->name('admin.staff-levels.delete');
        Route::post('/app/admin/employment-types', [AdminController::class, 'storeEmploymentType'])->name('admin.employment-types.store');
        Route::post('/app/admin/employment-types/{employmentType}', [AdminController::class, 'updateEmploymentType'])->name('admin.employment-types.update');
        Route::post('/app/admin/employment-types/{employmentType}/delete', [AdminController::class, 'deleteEmploymentType'])->name('admin.employment-types.delete');
        Route::post('/app/members', [MemberController::class, 'store'])->name('members.store');
        Route::post('/app/members/provision', [MemberController::class, 'provisionLogins'])->name('members.provision');
        Route::post('/app/members/{employee}/login', [MemberController::class, 'createLogin'])->name('members.create-login');
        Route::post('/app/members/{employee}/reset-password', [MemberController::class, 'resetPassword'])->name('members.reset-password');
        Route::post('/app/members/{employee}/resend-invite', [MemberController::class, 'resendInvite'])->name('members.resend-invite');
        Route::post('/app/security/two-factor/disable', [SecurityController::class, 'disableTwoFactor'])->name('security.2fa.disable');
        Route::post('/app/security/ai-key/generate', [SecurityController::class, 'generateAiKey'])->middleware('throttle:10,1,ai-key-generate')->name('security.ai-key.generate');
        Route::post('/app/security/ai-key/revoke', [SecurityController::class, 'revokeAiKey'])->name('security.ai-key.revoke');
        Route::post('/app/security/birthday-privacy', [SecurityController::class, 'birthdayPrivacy'])->name('security.birthday-privacy');

        // Personal workspace wallpaper (Account & security → Appearance). Own row only.
        Route::post('/app/account/appearance', [AppearanceController::class, 'update'])->name('account.appearance');
        Route::post('/app/account/appearance/photo/delete', [AppearanceController::class, 'destroyPhoto'])->name('account.appearance.photo.destroy');
        Route::post('/app/assistant', [AssistantController::class, 'reply'])->middleware('throttle:20,1,assistant')->name('assistant.reply');
        Route::post('/app/notifications/read', [NotificationController::class, 'markRead'])->name('notifications.read');
        Route::post('/app/notifications/{notification}/read', [NotificationController::class, 'readOne'])->name('notifications.read-one');
        Route::get('/app/notifications/unseen', [NotificationController::class, 'unseen'])->middleware('throttle:120,1,notif-unseen')->name('notifications.unseen');
        // Web Push: this browser's subscription, so a clock-out reminder reaches a closed app.
        Route::post('/app/push-subscriptions', [PushSubscriptionController::class, 'store'])->middleware('throttle:10,1,push-sub')->name('push.subscribe');
        Route::post('/app/push-subscriptions/delete', [PushSubscriptionController::class, 'destroy'])->middleware('throttle:10,1,push-sub')->name('push.unsubscribe');
        Route::get('/app/notifications/summary', [NotificationController::class, 'summary'])->middleware('throttle:120,1,notif-summary')->name('notifications.summary');
        // Roster (shift scheduling)
        Route::post('/app/roster', [RosterController::class, 'store'])->name('roster.store');
        Route::post('/app/roster/{shift}/cancel', [RosterController::class, 'cancel'])->name('roster.cancel');
        // Document vault
        Route::post('/app/documents', [DocumentController::class, 'store'])->name('documents.store');
        Route::post('/app/documents/{document}/delete', [DocumentController::class, 'destroy'])->name('documents.destroy');
        Route::post('/app/documents/{document}/update', [DocumentController::class, 'update'])->name('documents.update');
        // Pulse surveys
        Route::post('/app/surveys', [SurveyController::class, 'store'])->name('surveys.store');
        Route::post('/app/surveys/{survey}/respond', [SurveyController::class, 'respond'])->name('surveys.respond');
        Route::post('/app/surveys/{survey}/close', [SurveyController::class, 'close'])->name('surveys.close');
        // Helpdesk / IT tickets
        // 20/min per user — carried over from the retiring feedback.store route. This modal is
        // on every screen and takes uploads, so it stays rate-limited.
        Route::post('/app/helpdesk', [HelpdeskController::class, 'store'])->middleware('throttle:20,1,helpdesk')->name('helpdesk.store');
        Route::post('/app/helpdesk/{ticket}', [HelpdeskController::class, 'update'])->name('helpdesk.update');
        // Stream a ticket's screenshot/document — auth-gated (raiser or an appropriate viewer), never public.
        Route::get('/app/helpdesk/attachments/{attachment}', [HelpdeskController::class, 'attachment'])->name('helpdesk.attachment');
        // Shared company resources (Gmail, Canva, WhatsApp, inhouse system, etc.) —
        // all staff view via the screen; privileged roles (manager/management/hr) maintain.
        Route::post('/app/shared-resources', [SharedResourceController::class, 'store'])->name('shared-resources.store');
        Route::post('/app/shared-resources/{resource}', [SharedResourceController::class, 'update'])->name('shared-resources.update');
        Route::post('/app/shared-resources/{resource}/delete', [SharedResourceController::class, 'destroy'])->name('shared-resources.destroy');
        // Company events
        Route::post('/app/events', [EventController::class, 'store'])->name('events.store');
        // Static segments registered ahead of the /app/events/{event} wildcard routes
        // below, or they would bind as {event}'s trailing segment instead.
        Route::get('/app/events/photos/{photo}', [EventController::class, 'photoShow'])->name('events.photos.show');
        Route::post('/app/events/{event}/rsvp', [EventController::class, 'rsvp'])->name('events.rsvp');
        Route::post('/app/events/{event}/attendees', [EventController::class, 'attendees'])->name('events.attendees');
        Route::post('/app/events/{event}/photos', [EventController::class, 'storePhotos'])->name('events.photos.store');
        Route::post('/app/events/{event}/comments', [EventController::class, 'storeComment'])->name('events.comments.store');
        Route::post('/app/events/{event}/lessons', [EventController::class, 'storeLesson'])->name('events.lessons.store');
        Route::post('/app/events/{event}/lessons/{lesson}/react', [EventController::class, 'lessonReact'])->name('events.lessons.react');
        Route::post('/app/events/{event}/react', [EventController::class, 'react'])->name('events.react');
        Route::get('/app/events/{event}', [AppController::class, 'eventShow'])->name('events.show');
        Route::post('/app/events/{event}', [EventController::class, 'update'])->name('events.update');
        Route::post('/app/events/{event}/delete', [EventController::class, 'destroy'])->name('events.destroy');
        // HR memos. The list rides the /app/{screen?} catch-all as 'memos'; the static
        // segments (new, files) come before {memo} or they would bind as one.
        Route::get('/app/memos/new', [AppController::class, 'memoCreate'])->name('memos.create');
        Route::get('/app/memos/files/{memoAttachment}', [MemoController::class, 'attachment'])->name('memos.files.show');
        Route::post('/app/memos', [MemoController::class, 'store'])->name('memos.store');
        Route::get('/app/memos/{memo}', [AppController::class, 'memoShow'])->name('memos.show');
        Route::get('/app/memos/{memo}/edit', [AppController::class, 'memoEdit'])->name('memos.edit');
        Route::post('/app/memos/{memo}', [MemoController::class, 'update'])->name('memos.update');
        Route::post('/app/memos/{memo}/stamp', [MemoController::class, 'stamp'])->name('memos.stamp');
        Route::post('/app/memos/{memo}/remind', [MemoController::class, 'remind'])->name('memos.remind');
        Route::post('/app/memos/{memo}/delete', [MemoController::class, 'destroy'])->name('memos.destroy');
        // Office Requests (CR-21). GET board itself needs no route here — it rides the
        // /app/{screen?} catch-all below with $screen = 'office-requests'. Static segments
        // (similar, insights) registered ahead of the {officeRequest} wildcard routes, same
        // caution as the events block above.
        Route::post('/app/office-requests', [OfficeRequestController::class, 'store'])->name('office-requests.store');
        Route::get('/app/office-requests/similar', [OfficeRequestController::class, 'similar'])->name('office-requests.similar');
        Route::get('/app/office-requests/insights', [AppController::class, 'officeRequestInsights'])->name('office-requests.insights');
        Route::get('/app/office-requests/{officeRequest}/photo', [OfficeRequestController::class, 'photoShow'])->name('office-requests.photo');
        Route::post('/app/office-requests/{officeRequest}/upvote', [OfficeRequestController::class, 'upvote'])->name('office-requests.upvote');
        Route::delete('/app/office-requests/{officeRequest}/upvote', [OfficeRequestController::class, 'unvote'])->name('office-requests.unvote');
        Route::post('/app/office-requests/{officeRequest}/comments', [OfficeRequestController::class, 'comment'])->name('office-requests.comments.store');
        Route::post('/app/office-requests/{officeRequest}/admin-note', [OfficeRequestController::class, 'adminNote'])->name('office-requests.admin-note');
        Route::post('/app/office-requests/{officeRequest}/done', [OfficeRequestController::class, 'done'])->name('office-requests.done');
        Route::post('/app/office-requests/{officeRequest}/reopen', [OfficeRequestController::class, 'reopen'])->name('office-requests.reopen');
        // Management exceptions (CR-17): lateness + overdue-by-Primary-Owner. The page
        // needs its own route — /app/{screen?} only matches one path segment — registered
        // ahead of the {card} wildcard routes, same caution as office-requests above.
        Route::get('/app/management/exceptions', [AppController::class, 'managementExceptions'])->name('management.exceptions');
        Route::post('/app/management/overdue/{card}/nudge', [ManagementExceptionsController::class, 'nudge'])->name('management.overdue.nudge');
        Route::post('/app/management/overdue/{card}/reassign', [ManagementExceptionsController::class, 'reassign'])->name('management.overdue.reassign');
        Route::post('/app/attendance/incidents', [AttendanceAdminController::class, 'storeIncident'])->name('attendance.incidents.store');
        // Offboarding / exit clearance
        Route::post('/app/offboarding', [OffboardingController::class, 'store'])->name('offboarding.store');
        Route::post('/app/offboarding/items/{item}/toggle', [OffboardingController::class, 'toggleItem'])->name('offboarding.toggle');
        Route::post('/app/offboarding/{case}/items', [OffboardingController::class, 'addItem'])->name('offboarding.items.add');
        Route::post('/app/offboarding/items/{item}/remove', [OffboardingController::class, 'removeItem'])->name('offboarding.items.remove');
        // Goals / OKRs
        Route::post('/app/goals', [GoalController::class, 'store'])->name('goals.store');
        Route::post('/app/goals/{goal}/key-results', [GoalController::class, 'addKeyResult'])->name('goals.kr.store');
        Route::post('/app/goals/key-results/{keyResult}/progress', [GoalController::class, 'updateProgress'])->name('goals.kr.progress');
        // Recruitment / ATS
        Route::post('/app/recruitment/requisitions', [RecruitmentController::class, 'storeRequisition'])->name('recruitment.requisitions');
        Route::post('/app/recruitment/{requisition}/candidates', [RecruitmentController::class, 'storeCandidate'])->name('recruitment.candidates');
        Route::post('/app/recruitment/candidates/{candidate}/move', [RecruitmentController::class, 'moveCandidate'])->name('recruitment.move');
        // Loans & advances
        Route::post('/app/loans', [LoanController::class, 'store'])->middleware('throttle:20,1,loans')->name('loans.store');
        Route::post('/app/loans/{loan}/approve', [LoanController::class, 'approve'])->name('loans.approve');
        Route::post('/app/loans/{loan}/reject', [LoanController::class, 'reject'])->name('loans.reject');
        // Travel & business trips
        Route::post('/app/travel', [TravelController::class, 'store'])->middleware('throttle:20,1,travel')->name('travel.store');
        Route::post('/app/travel/{travel}/approve', [TravelController::class, 'approve'])->name('travel.approve');
        Route::post('/app/travel/{travel}/reject', [TravelController::class, 'reject'])->name('travel.reject');
        // Meeting room booking
        Route::post('/app/rooms/book', [RoomController::class, 'store'])->name('rooms.book');
        Route::post('/app/rooms/bookings/{booking}/cancel', [RoomController::class, 'cancel'])->name('rooms.cancel');
        Route::post('/app/rooms', [RoomController::class, 'storeRoom'])->name('rooms.store');
        // Disciplinary & grievance cases (confidential, privileged-only)
        Route::post('/app/cases', [CaseController::class, 'store'])->name('cases.store');
        Route::post('/app/cases/{case}', [CaseController::class, 'update'])->name('cases.update');
        // Profile test (self-service personality instrument) + HR question editor
        Route::post('/app/profile-test', [ProfileTestController::class, 'submit'])->name('profile-test.submit');
        Route::post('/app/profile-test/questions', [ProfileTestController::class, 'storeQuestion'])->name('profile-test.questions.store');
        Route::post('/app/profile-test/questions/{question}', [ProfileTestController::class, 'updateQuestion'])->name('profile-test.questions.update');
        Route::post('/app/profile-test/questions/{question}/delete', [ProfileTestController::class, 'destroyQuestion'])->name('profile-test.questions.destroy');
        // Suggestion box / ideas
        Route::post('/app/ideas', [IdeaController::class, 'store'])->name('ideas.store');
        Route::post('/app/ideas/{idea}/vote', [IdeaController::class, 'vote'])->name('ideas.vote');
        Route::post('/app/ideas/{idea}/status', [IdeaController::class, 'setStatus'])->name('ideas.status');
        // Knowledge Bank — company lesson sharing. Paths share the `knowledge-bank`
        // first segment so EnsureModuleEnabled gates them under module.knowledge.
        Route::post('/app/knowledge-bank', [KnowledgeController::class, 'store'])->name('knowledge.store');
        Route::post('/app/knowledge-bank/segments', [KnowledgeController::class, 'storeSegment'])->name('knowledge.segments');
        Route::post('/app/knowledge-bank/read-all', [KnowledgeController::class, 'markAllRead'])->name('knowledge.read');
        Route::put('/app/knowledge-bank/{entry}', [KnowledgeController::class, 'update'])->name('knowledge.update');
        Route::post('/app/knowledge-bank/{entry}/star', [KnowledgeController::class, 'toggleStar'])->name('knowledge.star');
        Route::post('/app/knowledge-bank/{entry}/react', [KnowledgeController::class, 'react'])->name('knowledge.react');
        Route::get('/app/knowledge-bank/{entry}/comments', [KnowledgeController::class, 'commentsList'])->name('knowledge.comments.list');
        Route::post('/app/knowledge-bank/{entry}/comments', [KnowledgeController::class, 'comment'])->name('knowledge.comments');
        Route::delete('/app/knowledge-bank/comments/{comment}', [KnowledgeController::class, 'deleteComment'])->name('knowledge.comments.delete');
        Route::get('/app/knowledge-bank/attachments/{attachment}', [KnowledgeController::class, 'attachment'])->name('knowledge.attachments.show');
        // TOT sessions — the monthly Transfer of Technology board. Paths share the `tot`
        // first segment so EnsureModuleEnabled gates them under module.knowledge.
        Route::post('/app/tot', [TotController::class, 'store'])->name('tot.store');
        Route::delete('/app/tot/comments/{comment}', [TotController::class, 'deleteComment'])->name('tot.comments.delete');
        Route::get('/app/tot/{session}/comments', [TotController::class, 'comments'])->name('tot.comments');
        Route::post('/app/tot/{session}/comment', [TotController::class, 'comment'])->name('tot.comment');
        Route::post('/app/tot/{session}/react', [TotController::class, 'react'])->name('tot.react');
        // Birthday band wishes (CR-13).
        Route::post('/app/birthday/{employee}/wish', [BirthdayWishController::class, 'wish'])->name('birthday.wish');
        Route::post('/app/birthday/{employee}/thanks', [BirthdayWishController::class, 'thanks'])->name('birthday.thanks');
        Route::post('/app/birthday/wish/{wish}/react', [BirthdayWishController::class, 'react'])->name('birthday.react');
        // Flowers (CR-23) — "Caught Being Brilliant" recognition on the profile Wall.
        Route::post('/app/flowers/{employee}', [FlowerController::class, 'store'])->name('flowers.store');
        Route::post('/app/flowers/{flower}/hide', [FlowerController::class, 'hide'])->name('flowers.hide');
        Route::post('/app/tot/{session}/watched', [TotController::class, 'watched'])->name('tot.watched');
        Route::post('/app/tot/{session}/rate', [TotController::class, 'rate'])->name('tot.rate');
        // CR-09: ordered slots, per-slot discussion, attendance and Tindakan Susulan.
        Route::post('/app/tot/{session}/slots', [TotController::class, 'storeSlot'])->name('tot.slots.store');
        Route::post('/app/tot/{session}/slots/{slot}', [TotController::class, 'updateSlot'])->name('tot.slots.update');
        Route::post('/app/tot/{session}/slots/{slot}/delete', [TotController::class, 'destroySlot'])->name('tot.slots.delete');
        Route::post('/app/tot/{session}/slots/{slot}/comment', [TotController::class, 'slotComment'])->name('tot.slots.comment');
        Route::get('/app/tot/{session}/slots/{slot}/comments', [TotController::class, 'slotComments'])->name('tot.slots.comments');
        Route::post('/app/tot/{session}/slots/{slot}/react', [TotController::class, 'slotReact'])->name('tot.slots.react');
        Route::post('/app/tot/{session}/attendance', [TotController::class, 'storeAttendance'])->name('tot.attendance');
        Route::post('/app/tot/{session}/actions', [TotController::class, 'storeAction'])->name('tot.actions.store');
        Route::post('/app/tot/{session}/actions/{action}', [TotController::class, 'updateAction'])->name('tot.actions.update');
        Route::post('/app/tot/{session}/actions/{action}/delete', [TotController::class, 'deleteAction'])->name('tot.actions.delete');
        Route::post('/app/tot/{session}/actions/{action}/card', [TotController::class, 'createActionCard'])->name('tot.actions.card');
        Route::post('/app/tot/{session}', [TotController::class, 'update'])->name('tot.update');
        Route::post('/app/tot/{session}/delete', [TotController::class, 'destroy'])->name('tot.destroy');
        // CR-14b: peer nominations, the two director/PM manual picks, reactions/comments on
        // a result, and the Global Clause item 3 Director override.
        Route::post('/app/awards/nominate', [AwardController::class, 'nominate'])->name('awards.nominate');
        Route::post('/app/awards/select', [AwardController::class, 'select'])->name('awards.select');
        Route::post('/app/awards/{result}/react', [AwardController::class, 'react'])->name('awards.react');
        Route::post('/app/awards/{result}/comments', [AwardController::class, 'comment'])->name('awards.comments');
        Route::post('/app/awards/{result}/adjust', [AwardController::class, 'adjust'])->name('awards.adjust');
        // CR-27: the Mystery Award — director/committee pick and the director-only
        // committee roster, both on the Awards screen's Select tab.
        Route::post('/app/awards/mystery', [AwardController::class, 'mysteryPick'])->name('awards.mystery.pick');
        Route::post('/app/awards/mystery/committee', [AwardController::class, 'mysteryCommittee'])->name('awards.mystery.committee');
        // CR-24: Big Deal Alert — raised from a project or T.A.A. card, shown on the
        // dashboard's moments band for 3 days, archived to /app/wins after (screen
        // route rides the existing /app/{screen} catch-all, see AppController).
        Route::post('/app/big-deals', [BigDealController::class, 'store'])->name('big-deals.store');
        Route::get('/app/big-deals/{deal}/photos/{photo}', [BigDealController::class, 'photo'])->name('big-deals.photos.show');
        Route::post('/app/big-deals/{deal}/react', [BigDealController::class, 'react'])->name('big-deals.react');
        Route::post('/app/victory-bells/{bell}/react', [VictoryBellController::class, 'react'])->name('victory-bells.react');
        // CR-22: Amanahku Wrapped. Unlike most Playground screens, /app/wrapped is its
        // OWN route (not left to the /app/{screen?} catch-all below) because
        // CR22Test::test_acceptance_5 scans every route's uri() for the literal string
        // "wrapped" and expects 'app/wrapped' among them — the catch-all's own uri() is
        // literally "app/{screen?}", which would never match. Still dispatches through
        // the same AppController::screen()/screenData() shell as every other screen.
        Route::get('/app/wrapped', [AppController::class, 'screen'])->defaults('screen', 'wrapped')
            ->middleware(['system.launched', 'profile.complete'])->name('wrapped.show');
        Route::post('/app/wrapped/arcs', [WrappedController::class, 'addArc'])->name('wrapped.arcs.store');
        Route::post('/app/wrapped/arcs/{arc}/retire', [WrappedController::class, 'retireArc'])->name('wrapped.arcs.retire');
        Route::post('/app/wrapped/{story}/share', [WrappedController::class, 'share'])->name('wrapped.share');
        Route::post('/app/wrapped/{story}/unshare', [WrappedController::class, 'unshare'])->name('wrapped.unshare');
        Route::post('/app/wrapped/{story}/react', [WrappedController::class, 'react'])->name('wrapped.react');
        // CR-25: This Week's Plot Twist — weekly anonymous poll (screen route rides the
        // existing /app/{screen} catch-all, see AppController). Vote/opt-out/results all
        // need the {poll} segment so they must be declared ahead of that catch-all.
        Route::post('/app/plot-twist', [PlotTwistController::class, 'store'])->name('plot-twist.store');
        Route::post('/app/plot-twist/suggest', [PlotTwistController::class, 'suggest'])->name('plot-twist.suggest');
        Route::post('/app/plot-twist/{poll}/vote', [PlotTwistController::class, 'vote'])->name('plot-twist.vote');
        Route::post('/app/plot-twist/{poll}/opt-out', [PlotTwistController::class, 'optOut'])->name('plot-twist.opt-out');
        Route::get('/app/plot-twist/{poll}/results', [PlotTwistController::class, 'results'])->name('plot-twist.results');
        // CR-29: Friday Sign-Off — one tap, anonymous mood, on the `friday` dashboard
        // widget only (S04 slot). No screen, no GET route: everything reads back
        // through the widget (docs/build/OPEN.md "QA / CR-29").
        Route::post('/app/friday-signoff', [FridayController::class, 'signOff'])->name('friday.signoff');
        // CR-26: Side Quests — optional non-KPI challenges, 2-3 live at a time (screen
        // route rides the existing /app/{screen} catch-all, see AppController).
        Route::post('/app/side-quests', [SideQuestController::class, 'store'])->name('side-quests.store');
        Route::post('/app/side-quests/suggest', [SideQuestController::class, 'suggest'])->name('side-quests.suggest');
        Route::post('/app/side-quests/{quest}/retire', [SideQuestController::class, 'retire'])->name('side-quests.retire');
        Route::post('/app/side-quests/{quest}/approve', [SideQuestController::class, 'approve'])->name('side-quests.approve');
        Route::post('/app/side-quests/{quest}/complete', [SideQuestController::class, 'complete'])->name('side-quests.complete');
        Route::get('/app/side-quests/posts/{post}/photo', [SideQuestController::class, 'photo'])->name('side-quests.posts.photo');
        Route::post('/app/side-quests/posts/{post}/react', [SideQuestController::class, 'react'])->name('side-quests.posts.react');
        // Direct messaging — 1-to-1 threads. Paths share the `messages` first segment so
        // EnsureModuleEnabled gates them under module.messages.
        Route::post('/app/messages/send', [MessageController::class, 'send'])->middleware('throttle:60,1,messages-send')->name('messages.send');
        Route::post('/app/messages/{conversation}/read', [MessageController::class, 'markRead'])->name('messages.read');
        // Benefits & insurance enrollment
        Route::post('/app/benefits/{plan}/enroll', [BenefitController::class, 'enroll'])->name('benefits.enroll');
        Route::post('/app/benefits/plans', [BenefitController::class, 'storePlan'])->name('benefits.plans');
        // Expense reports (multi-line, with approval)
        Route::post('/app/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
        Route::post('/app/expenses/{report}/lines', [ExpenseController::class, 'addLine'])->name('expenses.lines');
        Route::post('/app/expenses/{report}/submit', [ExpenseController::class, 'submit'])->name('expenses.submit');
        Route::post('/app/expenses/{report}/approve', [ExpenseController::class, 'approve'])->name('expenses.approve');
        Route::post('/app/expenses/{report}/reject', [ExpenseController::class, 'reject'])->name('expenses.reject');
        // Probation tracking (privileged — manager and above)
        Route::post('/app/probation', [ProbationController::class, 'store'])->name('probation.store');
        Route::post('/app/probation/{review}/checkin', [ProbationController::class, 'checkin'])->name('probation.checkin');
        Route::post('/app/probation/{review}/decide', [ProbationController::class, 'decide'])->name('probation.decide');
        // Overtime requests
        Route::post('/app/overtime', [OvertimeController::class, 'store'])->middleware('throttle:20,1,overtime')->name('overtime.store');
        Route::post('/app/overtime/{overtime}/verify', [OvertimeController::class, 'verify'])->name('overtime.verify');
        Route::post('/app/overtime/{overtime}/approve', [OvertimeController::class, 'approve'])->name('overtime.approve');
        Route::post('/app/overtime/{overtime}/reject', [OvertimeController::class, 'reject'])->name('overtime.reject');
        // Resignation & exit interview
        Route::post('/app/resignation', [ResignationController::class, 'store'])->name('resignation.store');
        Route::post('/app/resignation/{resignation}/acknowledge', [ResignationController::class, 'acknowledge'])->name('resignation.acknowledge');
        Route::post('/app/resignation/{resignation}/withdraw', [ResignationController::class, 'withdraw'])->name('resignation.withdraw');
        Route::post('/app/resignation/{resignation}/interview', [ResignationController::class, 'interview'])->name('resignation.interview');
        // Compliance & license tracking (privileged manage)
        Route::post('/app/compliance', [ComplianceController::class, 'store'])->name('compliance.store');
        Route::post('/app/compliance/{item}/renew', [ComplianceController::class, 'renew'])->name('compliance.renew');
        Route::delete('/app/compliance/{item}', [ComplianceController::class, 'destroy'])->name('compliance.destroy');
        // Timesheets (weekly hours, parent + entries; staff self-finalise, no approval)
        Route::post('/app/timesheets', [TimesheetController::class, 'store'])->name('timesheets.store');
        Route::post('/app/timesheets/preferences', [TimesheetController::class, 'preferences'])->name('timesheets.preferences');
        Route::post('/app/timesheets/{timesheet}/recall', [TimesheetController::class, 'recall'])->name('timesheets.recall');
        // Per-day manager actions (CR-03): return for correction, approve, unlock the
        // backdate window, or bulk-approve a week — {employee} is the sheet owner, not
        // the actor (see TimesheetController::authorizeManagesDays).
        Route::post('/app/timesheets/{employee}/days/{date}/return', [TimesheetController::class, 'returnDay'])->name('timesheets.day.return');
        Route::post('/app/timesheets/{employee}/days/{date}/approve', [TimesheetController::class, 'approveDay'])->name('timesheets.day.approve');
        Route::post('/app/timesheets/{employee}/days/{date}/unlock', [TimesheetController::class, 'unlockDay'])->name('timesheets.day.unlock');
        Route::post('/app/timesheets/{employee}/approve-week', [TimesheetController::class, 'approveWeek'])->name('timesheets.approve-week');
        Route::post('/app/timesheet-reports/nudge/{employee}', [TimesheetController::class, 'nudge'])->name('timesheet.reports.nudge');
        // Timesheet categories — privileged (management / HR)
        Route::post('/app/timesheet-setup/categories', [TimesheetAdminController::class, 'storeCategory'])->name('timesheet.admin.categories.store');
        Route::post('/app/timesheet-setup/categories/{category}', [TimesheetAdminController::class, 'updateCategory'])->name('timesheet.admin.categories.update');
        Route::post('/app/timesheet-setup/categories/{category}/delete', [TimesheetAdminController::class, 'deleteCategory'])->name('timesheet.admin.categories.delete');
        // Projects register (Workplace → Projects) — manager / management / HR write,
        // everyone reads. Sub-pillars are tenant-wide, not nested under a project.
        Route::post('/app/projects', [ProjectController::class, 'storeProject'])->name('projects.store');
        Route::post('/app/projects/{project}', [ProjectController::class, 'updateProject'])->name('projects.update');
        Route::post('/app/projects/{project}/reopen', [ProjectController::class, 'reopenProject'])->name('projects.reopen');
        Route::post('/app/projects/{project}/delete', [ProjectController::class, 'deleteProject'])->name('projects.delete');
        Route::post('/app/projects/{project}/archive', [ProjectController::class, 'archiveProject'])->name('projects.archive');
        // Contract variations (CR-06b §E4, E5) — raise (finance), decide (management tier).
        Route::post('/app/projects/{project}/variations', [ProjectController::class, 'storeVariation'])->name('projects.variations.store');
        Route::post('/app/projects/{project}/variations/{variation}/approve', [ProjectController::class, 'approveVariation'])->name('projects.variations.approve');
        Route::post('/app/projects/{project}/variations/{variation}/reject', [ProjectController::class, 'rejectVariation'])->name('projects.variations.reject');
        Route::get('/app/projects/{project}/variations/{variation}/attachment', [ProjectController::class, 'variationAttachment'])->name('projects.variations.attachment');
        Route::post('/app/sub-pillars', [ProjectController::class, 'storeSubPillar'])->name('sub-pillars.store');
        Route::post('/app/sub-pillars/{subPillar}', [ProjectController::class, 'updateSubPillar'])->name('sub-pillars.update');
        Route::post('/app/sub-pillars/{subPillar}/delete', [ProjectController::class, 'deleteSubPillar'])->name('sub-pillars.delete');

        // Learning library / LMS
        Route::post('/app/learning/courses', [LearningController::class, 'storeCourse'])->name('learning.courses');
        Route::post('/app/learning/{course}/enroll', [LearningController::class, 'enroll'])->name('learning.enroll');
        Route::post('/app/learning/{course}/progress', [LearningController::class, 'updateProgress'])->name('learning.progress');
        Route::post('/app/learning/{course}/complete', [LearningController::class, 'complete'])->name('learning.complete');
        // Skills matrix
        Route::post('/app/skills/catalog', [SkillController::class, 'storeSkill'])->name('skills.catalog');
        Route::post('/app/skills/rate', [SkillController::class, 'rate'])->name('skills.rate');
        Route::post('/app/skills/verify/{employeeSkill}', [SkillController::class, 'verify'])->name('skills.verify');
        // Employee referrals
        Route::post('/app/referrals', [ReferralController::class, 'store'])->middleware('throttle:20,1,referrals')->name('referrals.store');
        Route::post('/app/referrals/{referral}/status', [ReferralController::class, 'setStatus'])->name('referrals.status');
        // Shift swaps / cover (extends Roster)
        Route::post('/app/shiftswap', [ShiftSwapController::class, 'store'])->name('shiftswap.store');
        Route::post('/app/shiftswap/{swap}/accept', [ShiftSwapController::class, 'accept'])->name('shiftswap.accept');
        Route::post('/app/shiftswap/{swap}/approve', [ShiftSwapController::class, 'approve'])->name('shiftswap.approve');
        Route::post('/app/shiftswap/{swap}/reject', [ShiftSwapController::class, 'reject'])->name('shiftswap.reject');
        // Petty cash / float (privileged manage)
        Route::post('/app/pettycash', [PettyCashController::class, 'storeFloat'])->name('pettycash.floats');
        Route::post('/app/pettycash/{float}/disburse', [PettyCashController::class, 'disburse'])->name('pettycash.disburse');
        Route::post('/app/pettycash/{float}/replenish', [PettyCashController::class, 'replenish'])->name('pettycash.replenish');
        Route::post('/app/pettycash/{float}/delete', [PettyCashController::class, 'destroyFloat'])->name('pettycash.delete');
        // Vehicle / fleet booking (overlap-checked)
        Route::post('/app/vehicles/book', [VehicleController::class, 'store'])->name('vehicles.book');
        Route::post('/app/vehicles/bookings/{booking}/cancel', [VehicleController::class, 'cancel'])->name('vehicles.cancel');
        Route::post('/app/vehicles', [VehicleController::class, 'storeVehicle'])->name('vehicles.store');
        // Wellness / EAP (confidential)
        Route::post('/app/wellness/checkin', [WellnessController::class, 'checkin'])->name('wellness.checkin');
        Route::post('/app/wellness/request', [WellnessController::class, 'requestSession'])->name('wellness.request');
        Route::post('/app/wellness/requests/{req}', [WellnessController::class, 'resolveRequest'])->name('wellness.resolve');
        Route::post('/app/wellness/resources', [WellnessController::class, 'storeResource'])->name('wellness.resources');
        Route::get('/app/payroll/absent-days', [PayrollAbsentController::class, 'candidates'])->name('payroll.absent-days');
        Route::get('/app/payroll/attendance', [PayrollAbsentController::class, 'attendance'])->name('payroll.attendance');
        Route::get('/app/payroll/pull-preview', [PayrollController::class, 'pullPreview'])->name('payroll.pull-preview');
        Route::get('/app/payroll/absent-days/{employee}/leave', [PayrollAbsentController::class, 'leave'])->name('payroll.absent-days.leave');
        Route::post('/app/payroll/absent-days/decide', [PayrollAbsentController::class, 'decide'])->middleware('throttle:60,1')->middleware('payroll.full-scope')->name('payroll.absent-days.decide');
        Route::middleware('throttle:30,1,payroll')->group(function () {
            Route::post('/app/payroll/salary', [PayrollController::class, 'storeSalary'])->name('payroll.salary');
            Route::post('/app/payroll/opening', [PayrollController::class, 'storeOpening'])->name('payroll.opening');
            Route::post('/app/payroll/opening/preview', [PayrollController::class, 'previewOpening'])->name('payroll.opening.preview');
            Route::post('/app/payroll/opening/import', [PayrollController::class, 'importOpening'])->name('payroll.opening.import');
            Route::post('/app/payroll/pcb-clear', [PayrollPcbClearController::class, 'store'])->name('payroll.pcb-clear');
            Route::post('/app/payroll/pcb-clear/undo', [PayrollPcbClearController::class, 'destroy'])->name('payroll.pcb-clear.undo');
            Route::post('/app/payroll/fixed-transactions', [PayrollController::class, 'storeFixedTransaction'])->name('payroll.fixed-transactions.store');
            Route::post('/app/payroll/fixed-transactions/{fixedTransaction}', [PayrollController::class, 'updateFixedTransaction'])->name('payroll.fixed-transactions.update');
            Route::post('/app/payroll/fixed-transactions/{fixedTransaction}/end', [PayrollController::class, 'endFixedTransaction'])->name('payroll.fixed-transactions.end');
            Route::post('/app/payroll/individual-transactions', [PayrollController::class, 'storeIndividualTransaction'])->name('payroll.individual-transactions.store');
            Route::post('/app/payroll/individual-transactions/{individualTransaction}', [PayrollController::class, 'updateIndividualTransaction'])->name('payroll.individual-transactions.update');
            Route::post('/app/payroll/individual-transactions/{individualTransaction}/delete', [PayrollController::class, 'destroyIndividualTransaction'])->name('payroll.individual-transactions.delete');
            Route::post('/app/payroll/runs', [PayrollController::class, 'createRun'])->middleware('payroll.full-scope')->name('payroll.runs.create');
            // Final Pay for several leavers in one press: one draft final run per person, all or nothing.
            Route::post('/app/payroll/runs/final', [PayrollController::class, 'storeFinalRuns'])->middleware('payroll.full-scope')->name('payroll.runs.final');
            Route::post('/app/payroll/runs/{run}/approve', [PayrollController::class, 'approveRun'])->middleware('payroll.full-scope')->name('payroll.runs.approve');
            Route::post('/app/payroll/runs/{run}/finalize', [PayrollController::class, 'finalizeRun'])->middleware('payroll.full-scope')->name('payroll.runs.finalize');
            Route::post('/app/payroll/runs/{run}/recheck-absent', [PayrollController::class, 'recheckAbsentDays'])->middleware('payroll.full-scope')->name('payroll.runs.recheck-absent');
            Route::post('/app/payroll/runs/{run}/publish', [PayrollController::class, 'publishRun'])->middleware('payroll.full-scope')->name('payroll.runs.publish');
            Route::post('/app/payroll/runs/{run}/mark-paid', [PayrollController::class, 'markPaid'])->middleware('payroll.full-scope')->name('payroll.runs.mark-paid');
            Route::post('/app/payroll/runs/{run}/delete', [PayrollController::class, 'destroyRun'])->middleware('payroll.full-scope')->name('payroll.runs.delete');
            Route::post('/app/payroll/runs/{run}/unlock', [PayrollController::class, 'unlockRun'])->middleware('payroll.full-scope')->name('payroll.runs.unlock');
            Route::post('/app/payroll/payslips/{payslip}', [PayrollController::class, 'updatePayslip'])->middleware('payroll.full-scope')->name('payroll.payslips.update');
            Route::post('/app/payroll/payslips/{payslip}/lock', [PayrollController::class, 'lockPayslip'])->middleware('payroll.full-scope')->name('payroll.payslips.lock');
            Route::post('/app/payroll/payslips/{payslip}/unlock', [PayrollController::class, 'unlockPayslip'])->middleware('payroll.full-scope')->name('payroll.payslips.unlock');
            Route::post('/app/payroll/payslips/{payslip}/reset', [PayrollController::class, 'resetPayslip'])->middleware('payroll.full-scope')->name('payroll.payslips.reset');
            Route::post('/app/payroll/payslips/{payslip}/remark', [PayrollController::class, 'updatePayslipRemark'])->middleware('payroll.full-scope')->name('payroll.payslips.remark');
            Route::post('/app/payroll/payslips/{payslip}/acknowledge', [PayrollController::class, 'acknowledgePayslip'])->name('payroll.payslips.acknowledge');
            Route::post('/app/payroll/payslips/{payslip}/consent', [PayrollController::class, 'confirmDeductionConsent'])->middleware('payroll.full-scope')->name('payroll.payslips.consent');
            Route::post('/app/payroll/payslips/{payslip}/release-hold', [PayrollController::class, 'releaseHold'])->middleware('payroll.full-scope')->name('payroll.payslips.release-hold');
            Route::post('/app/payroll/payslips/{payslip}/carry-forward', [PayrollController::class, 'carryForward'])->middleware('payroll.full-scope')->name('payroll.payslips.carry-forward');
            Route::post('/app/payroll/cp38', [PayrollCp38Controller::class, 'update'])->name('payroll.cp38.update');
            Route::post('/app/payroll/tp1-claims', [PayrollTp1Controller::class, 'store'])->name('payroll.tp1.store');
            Route::post('/app/payroll/tp1-claims/{claim}/delete', [PayrollTp1Controller::class, 'destroy'])->name('payroll.tp1.delete');
            Route::post('/app/payroll/notices/{notice}/file', [PayrollNoticeController::class, 'file'])->name('payroll.notices.file');
            Route::post('/app/payroll/notices/{notice}/clear', [PayrollNoticeController::class, 'clear'])->name('payroll.notices.clear');
            Route::post('/app/payroll/submissions/{submission}/submit', [PayrollSubmissionController::class, 'submit'])->name('payroll.submissions.submit');
            Route::post('/app/payroll/employees/{employee}/cp21', [PayrollNoticeController::class, 'cp21'])->name('payroll.notices.cp21');
            Route::post('/app/payroll/employees/{employee}/forms/{form}/{year}', [PayrollStaffFormController::class, 'update'])
                ->whereIn('form', ['cp21', 'cp22', 'cp22a', 'pcb2'])->whereNumber('year')->name('payroll.staff-forms.update');
            Route::post('/app/payroll/items/{item}', [PayrollController::class, 'updateItem'])->name('payroll.items.update');
            Route::post('/app/payroll/items/{item}/delete', [PayrollController::class, 'destroyItem'])->name('payroll.items.delete');
        });

        // GET endpoints — before the catch-all so they aren't swallowed by /app/{screen?}.
        Route::get('/app/search', [SearchController::class, 'index'])->middleware('throttle:60,1,search')->name('search.index');
        // Messaging JSON — the ~30s unread poll + the slide-over's inline thread load.
        // Must sit above the /app/{screen?} catch-all or they resolve as screen names.
        Route::get('/app/messages/unread', [MessageController::class, 'unread'])->middleware('throttle:120,1,messages-unread')->name('messages.unread');
        Route::get('/app/messages/summary', [MessageController::class, 'summary'])->middleware('throttle:60,1,messages-summary')->name('messages.summary');
        Route::get('/app/messages/thread/{conversation}', [MessageController::class, 'thread'])->middleware('throttle:60,1,messages-thread')->name('messages.thread');
        // The screen's thread column as an HTML fragment — swapped in place of a reload.
        Route::get('/app/messages/pane', [MessageController::class, 'pane'])->name('messages.pane');
        Route::get('/app/messages/attachments/{attachment}', [MessageController::class, 'attachment'])->name('messages.attachment');
        Route::get('/app/employees/import-template', [EmployeeController::class, 'importTemplate'])->name('employees.import.template');
        Route::get('/app/employees/joined-dates/template', [EmployeeController::class, 'joinedDatesTemplate'])->name('employees.joined-dates.template');
        Route::get('/app/position/import-template', [PositionController::class, 'importTemplate'])->name('position.import.template');
        Route::get('/app/reports/export/employees', [ReportController::class, 'exportEmployees'])->name('reports.export.employees');
        // The attendance ledger as a file. Must stay above /app/{screen?} or the
        // catch-all reads "attendance-report/export" as a screen name and serves HTML.
        Route::get('/app/attendance-report/export', [AttendanceReportExportController::class, 'download'])->name('attendance.report.export');
        // The ledger body as a fragment, so a filter change does not rebuild the page.
        Route::get('/app/attendance-report/body', [AttendanceReportController::class, 'body'])->name('attendance.report.body');
        // The person drawer as a fragment, so opening one does not rebuild the table.
        Route::get('/app/attendance-report/person/{employee}', [AttendanceReportController::class, 'drawer'])
            ->whereNumber('employee')->name('attendance.report.person');
        // One staff member's recent weeks as a read-only fragment for the timesheet
        // report's chase tab. Above the catch-all or it resolves as a screen name.
        Route::get('/app/timesheet-reports/person/{employee}', [TimesheetController::class, 'personWeeks'])
            ->whereNumber('employee')->name('timesheet.reports.person');
        Route::get('/app/documents/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
        Route::get('/app/payroll/runs/{run}/bank-file', [PayrollExportController::class, 'bankFile'])->name('payroll.export.bank');
        Route::get('/app/payroll/runs/{run}/journal', [PayrollExportController::class, 'journal'])->name('payroll.export.journal');
        Route::get('/app/payroll/runs/{run}/statutory-report', [PayrollExportController::class, 'statutoryReport'])->name('payroll.export.statutory');
        Route::get('/app/payroll/runs/{run}/register', [PayrollExportController::class, 'register'])->name('payroll.export.register');
        // Salary Listing as Excel, laid out like the screen; drafts too (marked), unlike the register CSV.
        Route::get('/app/payroll/runs/{run}/salary-listing', [PayrollExportController::class, 'listing'])->name('payroll.export.listing');
        Route::get('/app/payroll/summary/{year}', [PayrollExportController::class, 'summary'])->whereNumber('year')->name('payroll.export.summary');
        Route::get('/app/payroll/runs/{run}/statutory-file/{key}', [PayrollExportController::class, 'statutoryFile'])
            ->where('key', '[a-z0-9\-]+')->name('payroll.export.statutory-file');
        // Payroll → Form's monthly table as Excel or PDF, for checking and filing on paper (not the agency upload).
        Route::get('/app/payroll/runs/{run}/form-listing/{key}/{format}', [PayrollExportController::class, 'formListing'])
            ->where('key', '[a-z0-9\-]+')->whereIn('format', ['xlsx', 'pdf'])->name('payroll.export.form-listing');
        Route::get('/app/payroll/zakat/{period}', [PayrollExportController::class, 'zakat'])
            ->where('period', '\d{4}-(0[1-9]|1[0-2])')->name('payroll.export.zakat');
        // PCB 2(II) statement for a CP22A — HR/management only, audited (carries NRIC).
        Route::get('/app/payroll/notices/{notice}/pcb2ii', [PayrollNoticeController::class, 'pcb2ii'])->name('payroll.notices.pcb2ii');
        // Payroll → Form: one LHDN staff form for everyone it lists that year, one per page.
        Route::get('/app/payroll/forms/{form}/{year}/pdf', [PayrollStaffFormController::class, 'batchPdf'])
            ->whereIn('form', ['cp21', 'cp22', 'cp22a', 'pcb2'])->whereNumber('year')->name('payroll.staff-forms.pdf');
        Route::get('/app/payroll/forms/sip2/pdf', [PayrollStaffFormController::class, 'sip2Pdf'])->name('payroll.sip2.pdf');
        // The one page a person who has left can open: their own issued payslips (EnsureNotArchived).
        Route::get('/app/my-payslips', [LeaverPayslipController::class, 'index'])->name('leaver.payslips');
        // Two-factor setup for a leaver whose workspace requires it, on the same plain page.
        Route::get('/app/my-payslips/two-factor', [LeaverPayslipController::class, 'twoFactor'])->name('leaver.two-factor');
        // Payslip PDF — own payslip (finalized only) for anyone, any payslip for HR/management.
        Route::get('/app/payroll/payslips/{payslip}/pdf', [PayrollPdfController::class, 'show'])->name('payroll.payslips.pdf');
        Route::get('/app/payroll/payslips/{payslip}/preview', [PayrollPdfController::class, 'preview'])->name('payroll.payslips.preview');
        // Bulk payslip PDF for a finalized run — HR/management only.
        Route::get('/app/payroll/runs/{run}/payslips-pdf', [PayrollPdfController::class, 'bulk'])->name('payroll.export.payslips-pdf');
        // Form EA — HR-only on-screen incomplete-box preview, per-employee PDF (own for
        // anyone, any employee for HR/management), and the bulk PDF (HR/management only).
        Route::get('/app/payroll/employees/{employee}/ea-form/{year}', [EaFormController::class, 'show'])
            ->whereNumber(['employee', 'year'])->name('payroll.ea-form.show');
        Route::get('/app/payroll/employees/{employee}/ea-form/{year}/pdf', [EaFormController::class, 'pdf'])
            ->whereNumber(['employee', 'year'])->name('payroll.ea-form.pdf');
        Route::get('/app/payroll/ea-forms/{year}', [EaFormController::class, 'bulk'])
            ->whereNumber('year')->name('payroll.export.ea-forms');

        // Employer's annual return — Form E (C.P.8) and its C.P.8D employee schedule.
        // Company-wide export of everyone's tax data — HR/management only, no
        // employee-facing route at all (unlike Form EA above).
        Route::get('/app/payroll/form-e/{year}', [FormEController::class, 'show'])
            ->whereNumber('year')->name('payroll.form-e.show');
        Route::get('/app/payroll/form-e/{year}/pdf', [FormEController::class, 'pdf'])
            ->whereNumber('year')->name('payroll.form-e.pdf');
        Route::get('/app/payroll/form-e/{year}/cp8d', [FormEController::class, 'cp8d'])
            ->whereNumber('year')->name('payroll.form-e.cp8d');

        // App shell — all screens render through one controller action. Two gates run
        // only here (the staff navigation funnel), never on write-paths: system.launched
        // holds plain staff on a "being set up" screen until HR finishes critical setup;
        // profile.complete funnels a staff member with an unfinished essential profile into
        // the first-login wizard. The /app/welcome routes above are separate, so the wizard
        // itself is always reachable (no redirect loop).
        Route::get('/app/{screen?}', [AppController::class, 'screen'])
            ->middleware(['system.launched', 'profile.complete'])
            ->name('app.screen');
    });
});

if (app()->isLocal()) {
    Route::post('/dev/clock', function (Request $request) {
        $request->validate(['now' => ['nullable', 'date']]);
        $request->filled('now')
            ? $request->session()->put('dev_now', $request->input('now'))
            : $request->session()->forget('dev_now');

        return back();
    })->name('dev.clock');
}
