<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\EnsureNotArchived;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\PayslipPublished;
use App\Services\EmploymentRecordService;
use App\Services\FeatureManager;
use App\Tenancy\CurrentTenant;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Item 1354 (31 Dec 2026): a person who has left a company can open only their own issued
 * payslips there, and nothing else, on the web, the API and MCP.
 */
class LeaverPayslipOnlyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $leaverUser;

    private Employee $leaver;

    private Employee $colleague;

    private Payslip $own;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 10:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->leaverUser = $this->user('leaver@example.com', $this->tenant, 'employee');
        $this->leaver = $this->employee($this->tenant, $this->leaverUser, ['status' => 'resigned', 'resigned_at' => '2026-11-01', 'last_working_day' => '2026-11-30']);
        $this->colleague = $this->employee($this->tenant, null);

        $this->own = $this->slip($this->tenant, $this->leaver, '2026-11', published: true, kind: 'final', paymentDate: '2026-12-05');
    }

    private function user(string $email, Tenant $tenant, string $role): User
    {
        $user = User::create(['name' => Str::before($email, '@'), 'email' => $email, 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => $role]);

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function employee(Tenant $tenant, ?User $user, array $attributes = []): Employee
    {
        return Employee::create(['tenant_id' => $tenant->id, 'user_id' => $user?->id, 'name' => $user?->name ?? 'Colleague',
            'status' => 'active', 'workload' => 'green', 'joined_at' => '2020-01-01', ...$attributes]);
    }

    private function slip(Tenant $tenant, Employee $employee, string $period, bool $published = true, string $status = 'finalized', string $kind = 'monthly', ?string $paymentDate = null): Payslip
    {
        $run = PayrollRun::forceCreate(['tenant_id' => $tenant->id, 'period' => $period, 'kind' => $kind, 'status' => $status,
            'label' => $period.' '.$kind, 'payment_date' => $paymentDate, 'published_at' => $published ? now() : null,
            'employee_id' => $kind === 'final' ? $employee->id : null]);

        return Payslip::forceCreate(['tenant_id' => $tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id, 'net_pay' => 2500]);
    }

    private function asUser(User $user, ?Tenant $tenant = null): self
    {
        Auth::forgetGuards();
        $this->actingAs($user->fresh())->withSession(['current_tenant' => ($tenant ?? $this->tenant)->id]);

        return $this;
    }

    private function asLeaver(): self
    {
        return $this->asUser($this->leaverUser);
    }

    // ── Who has left ─────────────────────────────────────────────────────────

    public function test_who_counts_as_having_left(): void
    {
        $cases = [
            'archived' => [['archived_at' => now()], true],
            'resigned without dates' => [['status' => 'resigned'], true],
            'last day yesterday' => [['resigned_at' => '2026-12-01', 'last_working_day' => '2026-12-30'], true],
            'last day today' => [['resigned_at' => '2026-12-01', 'last_working_day' => '2026-12-31'], false],
            'last day tomorrow' => [['resigned_at' => '2026-12-01', 'last_working_day' => '2027-01-01'], false],
            'active' => [[], false],
        ];

        foreach ($cases as $name => [$attributes, $left]) {
            $employee = new Employee(['status' => 'active', ...$attributes]);
            $employee->forceFill($attributes);
            $this->assertSame($left, $employee->hasLeft(), $name);
        }
    }

    public function test_serving_notice_keeps_full_access(): void
    {
        $this->leaver->forceFill(['status' => 'active', 'resigned_at' => '2026-12-01', 'last_working_day' => '2026-12-31'])->save();
        $this->asLeaver()->get('/app/leave')->assertOk();

        $this->leaver->forceFill(['last_working_day' => '2027-01-15'])->save();
        $this->asLeaver()->get('/app/leave')->assertOk();
    }

    public function test_a_withdrawn_resignation_and_a_rehire_give_full_access_back(): void
    {
        $service = app(EmploymentRecordService::class);
        app(CurrentTenant::class)->set($this->tenant);

        $serving = $this->employee($this->tenant, $withdrawUser = $this->user('withdraw@example.com', $this->tenant, 'employee'));
        $service->resign($serving, '2026-12-01', '2027-01-31', 'resigned', null, null);
        $service->withdrawResignation($serving->fresh(), null, null);
        $this->assertFalse($serving->fresh()->hasLeft());
        $this->asUser($withdrawUser)->get('/app/leave')->assertOk();

        $service->rehire($this->leaver->fresh(), '2026-12-15', [], null, null);
        $this->assertFalse($this->leaver->fresh()->hasLeft());
        $this->asLeaver()->get('/app/leave')->assertOk();
    }

    // ── Every route, deny by default ─────────────────────────────────────────

    /**
     * Every tenant route in the router, run through the leaver gate with the request a
     * leaver would send. Only the allow list reaches the controller, so a route added later
     * is covered without touching this test.
     */
    public function test_every_tenant_route_is_refused_to_a_leaver_except_the_payslip_ones(): void
    {
        $this->asLeaver()->get('/app/my-payslips')->assertOk(); // binds the session tenant for the gate below
        app(CurrentTenant::class)->set($this->tenant);
        $passed = [];
        $checked = 0;

        foreach ($this->tenantRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $request = Request::create('/'.$route->uri(), $method);
                $request->setUserResolver(fn () => $this->leaverUser);
                $route = clone $route;
                $route->bind($request);
                foreach ($route->parameterNames() as $name) {
                    $route->setParameter($name, $name === 'payslip' ? $this->own : '1');
                }
                $request->setRouteResolver(fn () => $route);
                $request->attributes->set('employee', $this->leaver->fresh());

                $response = (new EnsureNotArchived)->handle($request, fn () => new Response('REACHED'));
                $checked++;
                if ($response->getContent() === 'REACHED') {
                    $passed[] = $method.' '.$route->getName();
                }
            }
        }

        $this->assertGreaterThan(300, $checked);
        sort($passed);
        $this->assertSame(['GET leaver.payslips', 'GET payroll.payslips.pdf', 'GET payroll.payslips.preview'], $passed);
    }

    /** The same walk over real HTTP: nothing but the payslip routes answers a leaver with success. */
    public function test_every_tenant_route_over_http_answers_a_leaver_only_on_the_payslip_routes(): void
    {
        $allowed = ['leaver.payslips', 'payroll.payslips.pdf', 'payroll.payslips.preview'];
        // Rate limits would answer 429 after a few hundred calls and hide what the gate does.
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach ($this->tenantRoutes() as $route) {
            $uri = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $m[1] === 'payslip' ? (string) $this->own->id : $this->sample($route, $m[1]), $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $response = $this->asLeaver()->call($method, $uri);
                $status = $response->getStatusCode();
                $label = $method.' '.$uri.' ('.$route->getName().')';

                if (in_array($route->getName(), $allowed, true)) {
                    $this->assertSame(200, $status, $label);
                } elseif ($route->getName() === 'app.screen' && $status === 302) {
                    // Only the home screen redirects, and only to the payslip page.
                    $this->assertSame(route('leaver.payslips'), $response->headers->get('Location'), $label);
                } else {
                    $this->assertContains($status, [403, 404, 405], $label);
                }
            }
        }
    }

    public function test_a_typed_address_shows_the_refused_page_and_the_home_screen_the_payslips(): void
    {
        $this->asLeaver()->get('/app/leave')->assertForbidden()->assertSee('You cannot open this page')->assertSee('Anda tidak lagi bekerja di Acme, jadi hanya slip gaji anda boleh dibuka.')->assertSee(route('leaver.payslips'));
        $this->asLeaver()->getJson('/app/leave')->assertForbidden();
        $this->asLeaver()->post('/app/leave', [])->assertForbidden();
        $this->asLeaver()->get('/app/dash')->assertRedirect(route('leaver.payslips'));
        $this->asLeaver()->get('/app')->assertRedirect(route('leaver.payslips'));
        $this->asLeaver()->get('/app/payroll-my')->assertRedirect(route('leaver.payslips'));
        $this->asLeaver()->get('/tenant')->assertRedirect(); // picker / auto-enter still open
        $this->asLeaver()->post('/logout')->assertRedirect();
    }

    // ── The page and the PDF ─────────────────────────────────────────────────

    public function test_the_page_lists_only_their_issued_payslips_with_no_menu(): void
    {
        $this->slip($this->tenant, $this->leaver, '2026-10', published: false);
        $this->slip($this->tenant, $this->leaver, '2026-09', status: 'draft', published: false);
        $this->slip($this->tenant, $this->colleague, '2026-11');

        $response = $this->asLeaver()->get(route('leaver.payslips'))->assertOk()
            ->assertSee('Your payslips')->assertSee('Slip gaji anda')
            ->assertSee('You no longer work at Acme. You can still open your payslips here.')
            ->assertSee('Anda tidak lagi bekerja di Acme. Slip gaji anda masih boleh dibuka di sini.')
            ->assertSee('Paid on 5 December 2026')
            ->assertSee(route('payroll.payslips.preview', $this->own))
            ->assertDontSee('/app/leave')->assertDontSee('Search');

        $this->assertSame(1, substr_count((string) $response->getContent(), '/app/payroll/payslips/'));
    }

    public function test_an_empty_page_says_so(): void
    {
        $this->own->delete();
        $this->asLeaver()->get(route('leaver.payslips'))->assertOk()->assertSee('No payslip has been issued to you yet.');
    }

    public function test_the_page_opens_even_when_payroll_is_switched_off(): void
    {
        app(FeatureManager::class)->setTenant($this->tenant, 'module.payroll', false);
        $this->asLeaver()->get(route('leaver.payslips'))->assertOk();
    }

    public function test_own_payslip_opens_and_any_other_is_refused(): void
    {
        $this->asLeaver()->get(route('payroll.payslips.pdf', $this->own))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->asLeaver()->get(route('payroll.payslips.preview', $this->own))->assertOk()->assertHeader('content-type', 'application/pdf');

        $other = $this->slip($this->tenant, $this->colleague, '2026-11');
        $unpublished = $this->slip($this->tenant, $this->leaver, '2026-10', published: false);
        $draft = $this->slip($this->tenant, $this->leaver, '2026-09', status: 'draft', published: false);
        $otherTenant = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'initials' => 'BE']);
        $foreign = $this->slip($otherTenant, $this->employee($otherTenant, null), '2026-11');

        foreach ([$other, $unpublished, $draft] as $slip) {
            $this->asLeaver()->get(route('payroll.payslips.pdf', $slip))->assertForbidden();
            $this->asLeaver()->get(route('payroll.payslips.preview', $slip))->assertForbidden();
        }
        // Another company's payslip is not even found from here.
        $this->asLeaver()->get(route('payroll.payslips.pdf', $foreign))->assertNotFound();
        $this->asLeaver()->get(route('payroll.payslips.preview', $foreign))->assertNotFound();
        $this->asLeaver()->get('/app/payroll/payslips/999999/preview')->assertNotFound();
    }

    public function test_an_hr_who_has_left_is_held_to_the_leaver_rule(): void
    {
        $hrUser = $this->user('hr@example.com', $this->tenant, 'hr');
        $hr = $this->employee($this->tenant, $hrUser, ['archived_at' => now()]);
        $hrSlip = $this->slip($this->tenant, $hr, '2026-11');

        $this->asUser($hrUser)->get(route('payroll.payslips.preview', $hrSlip))->assertOk();
        $this->asUser($hrUser)->get(route('payroll.payslips.preview', $this->own))->assertForbidden();
        $this->asUser($hrUser)->get(route('payroll.payslips.pdf', $this->own))->assertForbidden();
        $this->asUser($hrUser)->get('/app/payroll')->assertForbidden();
        $this->asUser($hrUser)->get('/app/directory')->assertForbidden();
    }

    public function test_left_one_company_keeps_full_access_to_another(): void
    {
        $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'initials' => 'BE']);
        $this->leaverUser->tenants()->attach($other->id, ['role' => 'employee']);
        $this->employee($other, $this->leaverUser);

        $this->asUser($this->leaverUser, $other)->get('/app/leave')->assertOk();
        $this->asLeaver()->get('/app/leave')->assertForbidden();
        $this->asLeaver()->get(route('leaver.payslips'))->assertOk()->assertSee(route('tenant.select'));
    }

    public function test_super_admin_and_people_without_a_staff_record_are_unchanged(): void
    {
        $noRecord = $this->user('norecord@example.com', $this->tenant, 'hr');
        $this->asUser($noRecord)->get('/app/leave')->assertOk();

        $super = User::create(['name' => 'Root', 'email' => 'root@example.com', 'password' => Hash::make('password'), 'is_super_admin' => true]);
        $super->forceFill(['is_super_admin' => true])->save();
        $this->employee($this->tenant, $super, ['status' => 'resigned']);
        $this->asUser($super)->get('/app/leave')->assertOk();

        $this->asUser($noRecord)->get(route('leaver.payslips'))->assertRedirect(route('app.screen', 'payroll-my'));
    }

    public function test_a_leaver_owing_two_factor_can_reach_the_security_screen_only_then(): void
    {
        $this->asLeaver()->get('/app/security')->assertForbidden();

        app(FeatureManager::class)->setTenant($this->tenant, 'security.2fa', 'required');
        $this->asLeaver()->get('/app/my-payslips')->assertRedirect(route('app.screen', 'security'));
        $this->asLeaver()->get('/app/security')->assertOk();
    }

    // ── The email ────────────────────────────────────────────────────────────

    public function test_the_email_to_a_leaver_opens_the_pdf_and_carries_no_amount(): void
    {
        foreach ([[], ['archived_at' => now()]] as $extra) {
            $this->leaver->forceFill($extra)->save();
            $mail = (new PayslipPublished($this->own->fresh()))->toMail($this->leaverUser);

            $this->assertSame(route('leaver.payslips', ['payslip' => $this->own->id]), $mail->actionUrl);
            $this->assertDoesNotMatchRegularExpression('/\bRM\b|\d[\d,]*\.\d{2}/', strip_tags((string) $mail->render()));
        }

        // Current staff keep today's link.
        $staffUser = $this->user('staff@example.com', $this->tenant, 'employee');
        $staff = $this->employee($this->tenant, $staffUser);
        $staffSlip = $this->slip($this->tenant, $staff, '2026-11');
        $this->assertSame(route('app.screen', ['screen' => 'payroll-my', 'payslip' => $staffSlip->id]),
            (new PayslipPublished($staffSlip))->toMail($staffUser)->actionUrl);
    }

    public function test_publish_emails_a_leaver_and_an_archived_leaver(): void
    {
        Notification::fake();
        $hrUser = $this->user('hr@example.com', $this->tenant, 'hr');
        $archivedUser = $this->user('archived@example.com', $this->tenant, 'employee');
        $archived = $this->employee($this->tenant, $archivedUser, ['archived_at' => now()]);
        $run = PayrollRun::forceCreate(['tenant_id' => $this->tenant->id, 'period' => '2026-12', 'kind' => 'monthly', 'status' => 'finalized', 'label' => 'December 2026']);
        foreach ([$this->leaver, $archived] as $employee) {
            Payslip::forceCreate(['tenant_id' => $this->tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id, 'net_pay' => 100]);
        }

        $this->asUser($hrUser)->post(route('payroll.runs.publish', $run))->assertSessionHasNoErrors();

        foreach ([$this->leaverUser, $archivedUser] as $user) {
            Notification::assertSentTo($user, PayslipPublished::class,
                fn (PayslipPublished $n) => str_starts_with($n->toMail($user)->actionUrl, route('leaver.payslips')));
        }
    }

    public function test_the_link_is_decided_when_it_is_opened(): void
    {
        $link = route('leaver.payslips', ['payslip' => $this->own->id]);
        $this->asLeaver()->get($link)->assertRedirect(route('payroll.payslips.preview', $this->own->id));

        // A link sent while they still worked here opens the PDF now that they have left.
        $this->asLeaver()->get(route('app.screen', ['screen' => 'payroll-my', 'payslip' => $this->own->id]))
            ->assertRedirect(route('payroll.payslips.preview', $this->own->id));

        // Rehired since the leaver email: the same link takes them to their usual screen.
        $this->leaver->forceFill(['status' => 'active', 'resigned_at' => null, 'last_working_day' => null])->save();
        $this->asLeaver()->get($link)->assertRedirect(route('app.screen', ['screen' => 'payroll-my', 'payslip' => $this->own->id]));
    }

    public function test_logged_out_the_link_goes_through_login_and_the_company_picker_to_the_pdf(): void
    {
        $link = route('leaver.payslips', ['payslip' => $this->own->id]);
        $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'initials' => 'BE']);
        $this->leaverUser->tenants()->attach($other->id, ['role' => 'employee']);

        $this->get($link)->assertRedirect('/login');
        $this->post('/login', ['email' => 'leaver@example.com', 'password' => 'password'])->assertRedirect($link);
        $this->get($link)->assertRedirect(route('tenant.select'));
        $this->get(route('tenant.select'))->assertOk()->assertSee('Acme');
        $this->get(route('tenant.enter', $this->tenant))->assertRedirect($link);
        $this->get($link)->assertRedirect(route('payroll.payslips.preview', $this->own->id));
        $this->get(route('payroll.payslips.preview', $this->own->id))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    // ── Forgot password, and HR moving the login email (coordinator, 31 Dec) ──

    public function test_a_resigned_and_an_archived_leaver_reset_the_password_from_the_email_link_and_reach_the_pdf(): void
    {
        foreach ([[], ['archived_at' => now()]] as $extra) {
            $this->leaver->forceFill($extra)->save();
            Notification::fake();
            Auth::forgetGuards();
            $this->flushSession();
            $link = route('leaver.payslips', ['payslip' => $this->own->id]);

            $this->get($link)->assertRedirect('/login');
            $this->get('/forgot-password')->assertOk();
            $this->post('/forgot-password', ['email' => 'leaver@example.com'])->assertSessionHasNoErrors();

            $token = null;
            Notification::assertSentTo($this->leaverUser, ResetPassword::class, function (ResetPassword $n) use (&$token) {
                $token = $n->token;

                return true;
            });
            $this->get('/reset-password/'.$token.'?email=leaver@example.com')->assertOk();
            $this->post('/reset-password', ['token' => $token, 'email' => 'leaver@example.com',
                'password' => 'Fresh-Leaver-Pass-2026', 'password_confirmation' => 'Fresh-Leaver-Pass-2026'])
                ->assertSessionHasNoErrors()->assertRedirect('/login');

            // Same browser: the login goes straight back to the email link, then the PDF.
            $this->post('/login', ['email' => 'leaver@example.com', 'password' => 'Fresh-Leaver-Pass-2026'])->assertRedirect($link);
            $this->get($link)->assertRedirect(route('tenant.select'));
            $this->get(route('tenant.select'))->assertRedirect(route('tenant.enter', $this->tenant));
            $this->get(route('tenant.enter', $this->tenant))->assertRedirect($link);
            $this->get($link)->assertRedirect(route('payroll.payslips.preview', $this->own->id));
            $this->get(route('payroll.payslips.preview', $this->own->id))->assertOk()->assertHeader('content-type', 'application/pdf');

            // Still payslips only after the reset.
            $this->get('/app/leave')->assertForbidden();
            $this->post('/logout');
            $this->leaverUser->forceFill(['password' => Hash::make('password')])->save();
        }
    }

    public function test_hr_can_still_change_the_login_email_of_a_resigned_and_an_archived_leaver(): void
    {
        $hrUser = $this->user('hr@example.com', $this->tenant, 'hr');
        $this->employee($this->tenant, $hrUser);

        foreach (['resigned' => [], 'archived' => ['archived_at' => now()]] as $case => $extra) {
            $this->leaver->forceFill($extra)->save();
            $personal = $case.'.personal@example.com';

            $this->asUser($hrUser)->post(route('employees.update', $this->leaver), [
                'name' => $this->leaver->name, 'email' => $personal, 'status' => 'resigned',
            ])->assertSessionHasNoErrors();

            $this->assertSame($personal, $this->leaverUser->fresh()->email, $case);
        }
    }

    // ── API and MCP ──────────────────────────────────────────────────────────

    public function test_api_token_and_mcp_are_refused_for_a_leaver(): void
    {
        $token = $this->leaverUser->mintApiToken($this->tenant, 'cli')->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token];

        Auth::forgetGuards();
        $this->getJson('/api/v1/payslips', $headers)->assertUnauthorized();
        Auth::forgetGuards();
        $this->postJson('/mcp/amanahku', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)->assertUnauthorized();

        // The same token works again once they are back on staff.
        $this->leaver->forceFill(['status' => 'active', 'resigned_at' => null, 'last_working_day' => null])->save();
        Auth::forgetGuards();
        $this->getJson('/api/v1/payslips', $headers)->assertOk();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @return list<Route> */
    private function tenantRoutes(): array
    {
        return array_values(array_filter(
            app('router')->getRoutes()->getRoutes(),
            fn (Route $route) => in_array('not.archived', $route->gatherMiddleware(), true),
        ));
    }

    /** A value that satisfies the route's own constraint for one parameter. */
    private function sample(Route $route, string $name): string
    {
        $pattern = $route->wheres[$name] ?? null;
        foreach (['1', '2026', '2026-11', 'xlsx', 'cp21', 'x'] as $candidate) {
            if ($pattern === null || preg_match('#^('.$pattern.')$#', $candidate)) {
                return $candidate;
            }
        }

        return '1';
    }
}
