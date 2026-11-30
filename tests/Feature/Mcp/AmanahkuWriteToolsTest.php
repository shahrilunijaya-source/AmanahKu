<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\ArchiveCardTool;
use App\Mcp\Tools\AssignTaskTool;
use App\Mcp\Tools\ConfirmWriteTool;
use App\Mcp\Tools\CreateCardTool;
use App\Mcp\Tools\CreateExternalTotEventTool;
use App\Mcp\Tools\MoveCardTool;
use App\Mcp\Tools\SaveTimesheetDraftTool;
use App\Mcp\Tools\TimesheetOptionsTool;
use App\Mcp\Tools\UpdateCardTool;
use App\Models\CompanyEvent;
use App\Models\Employee;
use App\Models\Project;
use App\Models\PublicHoliday;
use App\Models\Scopes\ParentOnly;
use App\Models\Tenant;
use App\Models\Timesheet;
use App\Models\TimesheetCategory;
use App\Models\TimesheetDay;
use App\Models\TimesheetEntry;
use App\Models\TotSession;
use App\Models\User;
use App\Models\WorkItem;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Coverage for the MCP server's write tools (routes/ai.php: POST /mcp/amanahku):
 * the two-step preview/confirm flow (App\Mcp\PendingWrite, ConfirmWriteTool) and
 * each write tool's own authorization, sitting on top of BoardRules and WeekWriter.
 */
class AmanahkuWriteToolsTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK = '2026-08-03'; // a Monday

    private Tenant $tenantA;

    private Tenant $tenantB;

    private User $hrA;

    private User $managerA;

    private User $staffA;

    private Employee $staffEmpA;

    private Employee $otherEmpA;

    private Project $projectA;

    private TimesheetCategory $categoryA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'initials' => 'AL', 'tot_saturday' => true]);
        $this->tenantB = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'initials' => 'BE']);

        app(CurrentTenant::class)->set($this->tenantA);

        $this->hrA = User::create(['name' => 'HR Ann', 'email' => 'hr.a@example.com', 'password' => Hash::make('password')]);
        $this->hrA->tenants()->attach($this->tenantA->id, ['role' => 'hr']);
        Employee::create(['tenant_id' => $this->tenantA->id, 'user_id' => $this->hrA->id, 'name' => 'HR Ann', 'status' => 'active', 'workload' => 'green']);

        $this->managerA = User::create(['name' => 'Manager Mia', 'email' => 'mgr.a@example.com', 'password' => Hash::make('password')]);
        $this->managerA->tenants()->attach($this->tenantA->id, ['role' => 'manager']);
        Employee::create(['tenant_id' => $this->tenantA->id, 'user_id' => $this->managerA->id, 'name' => 'Manager Mia', 'status' => 'active', 'workload' => 'green']);

        $this->staffA = User::create(['name' => 'Staff Sam', 'email' => 'staff.a@example.com', 'password' => Hash::make('password')]);
        $this->staffA->tenants()->attach($this->tenantA->id, ['role' => 'employee']);
        $this->staffEmpA = Employee::create(['tenant_id' => $this->tenantA->id, 'user_id' => $this->staffA->id, 'name' => 'Staff Sam', 'status' => 'active', 'workload' => 'green']);

        $this->otherEmpA = Employee::create(['tenant_id' => $this->tenantA->id, 'name' => 'Other Omar', 'status' => 'active', 'workload' => 'green']);

        $this->projectA = Project::create(['tenant_id' => $this->tenantA->id, 'code' => 'KPT', 'name' => 'KPT: RMS', 'is_active' => true]);
        $this->categoryA = TimesheetCategory::create(['tenant_id' => $this->tenantA->id, 'name' => 'Project Work', 'requires_project' => true, 'is_active' => true]);

        app(CurrentTenant::class)->set($this->tenantB);
        $hrB = User::create(['name' => 'HR Bea', 'email' => 'hr.b@example.com', 'password' => Hash::make('password')]);
        $hrB->tenants()->attach($this->tenantB->id, ['role' => 'hr']);
        Employee::create(['tenant_id' => $this->tenantB->id, 'user_id' => $hrB->id, 'name' => 'HR Bea', 'status' => 'active', 'workload' => 'green']);

        app(CurrentTenant::class)->set(null);

        // The fixtures below sit in the week of self::WEEK (2026-08-03, a Monday). Pin
        // "now" to that same week's Wednesday so self::WEEK stays inside the CR-03
        // 3-working-day backdate edit window across a first AND a second save, instead
        // of drifting further behind the real clock over time. A couple of tests that
        // touch dates further into the week override this locally.
        Carbon::setTestNow('2026-08-05 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    // --- helpers -----------------------------------------------------------

    private function bearer(User $user, Tenant $tenant, array $abilities = ['*']): array
    {
        $token = $user->mintApiToken($tenant, 'test', $abilities);

        return ['Authorization' => 'Bearer '.$token->plainTextToken];
    }

    private function callTool(string $toolClass, array $arguments, array $headers = []): TestResponse
    {
        $name = app($toolClass)->name();

        // Sanctum's guard caches the resolved user on first use; without forgetting it
        // here, a second call in the same test with a DIFFERENT bearer token would keep
        // resolving to the FIRST call's user (a real Laravel testing gotcha — never an
        // issue outside tests, since each real request is its own PHP process).
        Auth::forgetGuards();

        return $this->postJson('/mcp/amanahku', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ], $headers);
    }

    private function confirm(string $token, array $headers): TestResponse
    {
        return $this->callTool(ConfirmWriteTool::class, ['confirm_token' => $token], $headers);
    }

    private function toolData(TestResponse $response): array
    {
        $text = $response->json('result.content.0.text');

        return json_decode($text, true) ?? [];
    }

    private function toolIsError(TestResponse $response): bool
    {
        return (bool) $response->json('result.isError');
    }

    /**
     * A board card owned by $employee (defaults to staffEmpA), carrying the given
     * category/project so it is ready for save_timesheet_draft to log against.
     * Board-first (commit 84dc9cf): a timesheet row names one of these, it never
     * carries its own category/project.
     *
     * -1 (not null) is "use the default" for $categoryId/$projectId, since null is
     * itself a meaningful value here (an uncategorised card, or one with no project) —
     * `??` would silently replace an intentional null with the default.
     */
    private function card(?int $categoryId = -1, ?int $projectId = -1, ?Employee $employee = null): WorkItem
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $item = WorkItem::create([
            'tenant_id' => $this->tenantA->id,
            'employee_id' => ($employee ?? $this->staffEmpA)->id,
            'title' => 'Card '.WorkItem::count(),
            'type' => 'task',
            'priority' => 'medium',
            'status' => 'prog',
            'timesheet_category_id' => $categoryId === -1 ? $this->categoryA->id : $categoryId,
            'project_id' => $projectId === -1 ? $this->projectA->id : $projectId,
        ]);
        app(CurrentTenant::class)->set(null);

        return $item;
    }

    // --- create_card: preview writes nothing, confirm applies --------------

    public function test_preview_mints_a_token_and_writes_nothing(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $response = $this->callTool(CreateCardTool::class, [
            'title' => 'New card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $headers);

        $this->assertFalse($this->toolIsError($response));
        $data = $this->toolData($response);
        $this->assertArrayHasKey('confirm_token', $data);
        $this->assertArrayHasKey('summary', $data);
        $this->assertArrayHasKey('changes', $data);

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, WorkItem::count());
        app(CurrentTenant::class)->set(null);
    }

    public function test_confirm_applies_the_previewed_change(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'New card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $headers);
        $token = $this->toolData($preview)['confirm_token'];

        $response = $this->confirm($token, $headers);

        $this->assertFalse($this->toolIsError($response));
        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(1, WorkItem::count());
        $this->assertSame('New card', WorkItem::first()->title);
        app(CurrentTenant::class)->set(null);
    }

    public function test_a_reused_token_is_refused(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'New card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $headers);
        $token = $this->toolData($preview)['confirm_token'];

        $this->confirm($token, $headers);
        $second = $this->confirm($token, $headers);

        $this->assertTrue($this->toolIsError($second));
        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(1, WorkItem::count());
        app(CurrentTenant::class)->set(null);
    }

    public function test_an_expired_token_is_refused(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'New card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $headers);
        $token = $this->toolData($preview)['confirm_token'];

        $this->travel(11)->minutes();

        $response = $this->confirm($token, $headers);

        $this->assertTrue($this->toolIsError($response));
        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, WorkItem::count());
        app(CurrentTenant::class)->set(null);
    }

    public function test_a_different_users_token_is_refused_at_confirm(): void
    {
        $headersA = $this->bearer($this->staffA, $this->tenantA, ['board:write']);
        $headersOther = $this->bearer($this->hrA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'New card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $headersA);
        $token = $this->toolData($preview)['confirm_token'];

        $response = $this->confirm($token, $headersOther);

        $this->assertTrue($this->toolIsError($response));
        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, WorkItem::count());
        app(CurrentTenant::class)->set(null);
    }

    public function test_a_token_stashed_in_one_tenant_is_refused_when_confirmed_in_another(): void
    {
        // Same physical user, but a different tenant-bound token (mintApiToken requires
        // membership, so use the HR-Bea style setup: stash under tenant A, confirm under B).
        $headersA = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'New card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $headersA);
        $token = $this->toolData($preview)['confirm_token'];

        // staffA is not a member of tenantB, so mint a tenantB token for hrB instead, and
        // confirm staffA's stashed token from a request bound to tenant B.
        app(CurrentTenant::class)->set($this->tenantB);
        $hrB = User::where('email', 'hr.b@example.com')->first();
        app(CurrentTenant::class)->set(null);
        $headersB = $this->bearer($hrB, $this->tenantB, ['board:write']);

        $response = $this->confirm($token, $headersB);

        $this->assertTrue($this->toolIsError($response));
    }

    public function test_a_read_only_key_is_refused_at_both_preview_and_confirm(): void
    {
        $readOnly = $this->bearer($this->staffA, $this->tenantA, ['board:read']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'New card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $readOnly);
        $this->assertTrue($this->toolIsError($preview));
        $this->assertStringContainsString('board:write', $preview->json('result.content.0.text'));

        // Prove the scope re-check at confirm time is real, not just dead code: the
        // SAME user previews with a board:write token (so consume() matches on user +
        // tenant and succeeds), then confirms with a SECOND token for themselves that
        // only carries board:read. The scope gate — not the token match — must be what
        // refuses this.
        $writeKey = $this->bearer($this->staffA, $this->tenantA, ['board:write']);
        $validPreview = $this->callTool(CreateCardTool::class, [
            'title' => 'Another card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $writeKey);
        $token = $this->toolData($validPreview)['confirm_token'];

        $confirmWithReadOnly = $this->confirm($token, $readOnly);
        $this->assertTrue($this->toolIsError($confirmWithReadOnly));
        $this->assertStringContainsString('board:write', $confirmWithReadOnly->json('result.content.0.text'));

        // PendingWrite::consume() matches on user + tenant only (it has no notion of
        // scope), so it is single-use from the moment ANY request authenticated as the
        // right user redeems it — the scope check runs after, and a scope failure still
        // burns the token. Nothing was ever created, whichever key was used.
        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, WorkItem::where('title', 'Another card')->count());
        app(CurrentTenant::class)->set(null);
    }

    public function test_create_card_is_tenant_isolated_via_the_scope_check(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'Alpha-only card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $headers);
        $token = $this->toolData($preview)['confirm_token'];

        $this->confirm($token, $headers);

        app(CurrentTenant::class)->set($this->tenantB);
        $this->assertSame(0, WorkItem::count());
        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(1, WorkItem::count());
        app(CurrentTenant::class)->set(null);
    }

    /**
     * timesheet_category_id sticks on create — without it a card never turns up on
     * the timesheet screen (BoardSuggestions::categoryFor() holds an uncategorised
     * card's rows back).
     */
    public function test_create_card_accepts_timesheet_category_id(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'Categorised card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
            'timesheet_category_id' => $this->categoryA->id, 'project_id' => $this->projectA->id,
        ], $headers);
        $this->assertFalse($this->toolIsError($preview));

        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $card = WorkItem::where('title', 'Categorised card')->first();
        $this->assertSame($this->categoryA->id, $card->timesheet_category_id);
        $this->assertSame($this->projectA->id, $card->project_id);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * The same pairing guard WorkItemController runs (commit 9558b39): a project the
     * chosen category does not offer never sticks, however the card was created. A
     * project tagged to a DIFFERENT category only is not offered under categoryA, so
     * it must be dropped rather than silently paired with a category it disagrees with.
     */
    public function test_create_card_drops_a_project_the_chosen_category_does_not_allow(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $otherCategory = TimesheetCategory::create([
            'tenant_id' => $this->tenantA->id, 'name' => 'Other Delivery', 'requires_project' => true, 'is_active' => true,
        ]);
        $taggedProject = Project::create(['tenant_id' => $this->tenantA->id, 'code' => 'TAG', 'name' => 'Tagged Project', 'is_active' => true]);
        $taggedProject->categories()->attach($otherCategory->id);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'Mismatched card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
            'timesheet_category_id' => $this->categoryA->id, 'project_id' => $taggedProject->id,
        ], $headers);
        $this->assertFalse($this->toolIsError($preview));

        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $card = WorkItem::where('title', 'Mismatched card')->first();
        $this->assertSame($this->categoryA->id, $card->timesheet_category_id);
        $this->assertNull($card->project_id, 'the project is dropped, not silently paired with a category it does not fit');
        app(CurrentTenant::class)->set(null);
    }

    /** A standalone (no-project) category drops any project_id sent alongside it. */
    public function test_create_card_drops_project_for_a_standalone_category(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $standalone = TimesheetCategory::create([
            'tenant_id' => $this->tenantA->id, 'name' => 'HR & Admin', 'requires_project' => false, 'is_active' => true,
        ]);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'Admin card', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
            'timesheet_category_id' => $standalone->id, 'project_id' => $this->projectA->id,
        ], $headers);
        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $card = WorkItem::where('title', 'Admin card')->first();
        $this->assertSame($standalone->id, $card->timesheet_category_id);
        $this->assertNull($card->project_id);
        app(CurrentTenant::class)->set(null);
    }

    // --- update_card: preview must not hide a project the confirm step drops ----

    /**
     * Retagging a card to a category the CURRENT project does not fit must show the
     * project being dropped in the PREVIEW, not just apply it silently at confirm —
     * the same "preview and confirm can never disagree" invariant save_timesheet_draft
     * leans on. Without this, a human approving "change effort type to HR & Admin"
     * would not be told the card is about to lose its project too.
     */
    public function test_update_card_preview_shows_the_project_it_will_drop(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $standalone = TimesheetCategory::create([
            'tenant_id' => $this->tenantA->id, 'name' => 'HR & Admin', 'requires_project' => false, 'is_active' => true,
        ]);
        $card = WorkItem::create([
            'tenant_id' => $this->tenantA->id, 'employee_id' => $this->staffEmpA->id,
            'title' => 'Reclassify me', 'type' => 'task', 'priority' => 'medium', 'status' => 'todo',
            'timesheet_category_id' => $this->categoryA->id, 'project_id' => $this->projectA->id,
        ]);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(UpdateCardTool::class, [
            'work_item_id' => $card->id,
            'timesheet_category_id' => $standalone->id,
        ], $headers);
        $this->assertFalse($this->toolIsError($preview));
        $changes = $this->toolData($preview)['changes'];
        $this->assertArrayHasKey('project_id', $changes);
        $this->assertSame($this->projectA->id, $changes['project_id']['from']);
        $this->assertNull($changes['project_id']['to']);

        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $card->refresh();
        $this->assertSame($standalone->id, $card->timesheet_category_id);
        $this->assertNull($card->project_id, 'the preview promised this, and confirm must deliver exactly that');
        app(CurrentTenant::class)->set(null);
    }

    // --- update_card: participants by name ----------------------------------

    /** A card the caller owns, due-dated so it may carry participants at all. */
    private function shareableCard(): WorkItem
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $card = WorkItem::create([
            'tenant_id' => $this->tenantA->id, 'employee_id' => $this->staffEmpA->id,
            'title' => 'Share me', 'type' => 'task', 'priority' => 'medium', 'status' => 'todo',
            'due_at' => '2026-09-30',
        ]);
        app(CurrentTenant::class)->set(null);

        return $card;
    }

    /**
     * The reason this exists: no MCP tool hands out employee ids, so participant_ids
     * alone dead-ends any "add Nabil to this card" request.
     */
    public function test_update_card_resolves_participants_by_nickname(): void
    {
        $card = $this->shareableCard();

        app(CurrentTenant::class)->set($this->tenantA);
        $this->otherEmpA->update(['nickname' => 'omar']);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(UpdateCardTool::class, [
            'work_item_id' => $card->id,
            'participants' => ['Omar'],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $data = $this->toolData($preview);

        // Names, not ids — an id means nothing to the human approving the preview.
        $this->assertSame(['Omar'], $data['changes']['participant_ids']['to']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame([$this->otherEmpA->id], $card->participants()->pluck('employees.id')->all());
        app(CurrentTenant::class)->set(null);
    }

    /**
     * participant_ids is a FULL replacement list, so a partly-resolved one would
     * silently drop whoever failed to match off the card. All or nothing.
     */
    public function test_update_card_refuses_the_whole_edit_when_one_participant_name_is_ambiguous(): void
    {
        $card = $this->shareableCard();

        app(CurrentTenant::class)->set($this->tenantA);
        Employee::create(['tenant_id' => $this->tenantA->id, 'name' => 'Nabil Aziz', 'status' => 'active', 'workload' => 'green']);
        Employee::create(['tenant_id' => $this->tenantA->id, 'name' => 'Nabilah Rahim', 'status' => 'active', 'workload' => 'green']);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $response = $this->callTool(UpdateCardTool::class, [
            'work_item_id' => $card->id,
            'title' => 'Renamed too',
            'participants' => ['Nabil'],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
        $text = (string) json_encode($response->json('result.content'));
        $this->assertStringContainsString('Nabil Aziz', $text);
        $this->assertStringContainsString('Nabilah Rahim', $text);

        app(CurrentTenant::class)->set($this->tenantA);
        $card->refresh();
        $this->assertSame('Share me', $card->title, 'the rest of the edit must not land either');
        $this->assertSame(0, $card->participants()->count());
        app(CurrentTenant::class)->set(null);
    }

    /** Two full replacement lists for the same relation cannot both be honoured. */
    public function test_update_card_refuses_participants_and_participant_ids_together(): void
    {
        $card = $this->shareableCard();
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $response = $this->callTool(UpdateCardTool::class, [
            'work_item_id' => $card->id,
            'participants' => ['Omar'],
            'participant_ids' => [$this->otherEmpA->id],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
    }

    // --- create_card / assign_task: participants at creation ----------------

    /**
     * The bug this guards: create_card had no participants field, so names sent
     * along were silently dropped by validation and the card was created alone.
     */
    public function test_create_card_adds_participants_named_by_nickname(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $this->otherEmpA->update(['nickname' => 'omar']);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'Team job', 'type' => 'adhoc', 'priority' => 'medium', 'due_at' => '2026-08-10',
            'participants' => ['Omar'],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $data = $this->toolData($preview);
        $this->assertSame(['Omar'], $data['changes']['participants']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame([$this->otherEmpA->id], WorkItem::first()->participants()->pluck('employees.id')->all());
        app(CurrentTenant::class)->set(null);
    }

    /** The assignee owns the card, so naming them as a participant too is dropped, and the preview says who is really added. */
    public function test_assign_task_adds_participants_but_never_the_assignee(): void
    {
        $headers = $this->bearer($this->managerA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(AssignTaskTool::class, [
            'employee_id' => $this->otherEmpA->id, 'title' => 'Do it', 'type' => 'adhoc',
            'priority' => 'high', 'due_at' => '2026-08-10',
            'participants' => ['Staff Sam', 'Other Omar'],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $data = $this->toolData($preview);
        $this->assertSame(['Staff Sam'], $data['changes']['participants']);
        $this->assertStringContainsString('Staff Sam', $data['summary']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame([$this->staffEmpA->id], WorkItem::first()->participants()->pluck('employees.id')->all());
        app(CurrentTenant::class)->set(null);
    }

    public function test_assign_task_refuses_an_ambiguous_participant_name(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        Employee::create(['tenant_id' => $this->tenantA->id, 'name' => 'Nabil Aziz', 'status' => 'active', 'workload' => 'green']);
        Employee::create(['tenant_id' => $this->tenantA->id, 'name' => 'Nabilah Rahim', 'status' => 'active', 'workload' => 'green']);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->managerA, $this->tenantA, ['board:write']);

        $response = $this->callTool(AssignTaskTool::class, [
            'employee_id' => $this->otherEmpA->id, 'title' => 'Do it', 'type' => 'adhoc',
            'priority' => 'high', 'due_at' => '2026-08-10',
            'participants' => ['Nabil'],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
        $this->assertStringContainsString('Nabilah Rahim', (string) json_encode($response->json('result.content')));
    }

    // --- assign_task: role gate + notify wording ----------------------------

    public function test_plain_employee_cannot_assign_a_task(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        $response = $this->callTool(AssignTaskTool::class, [
            'employee_id' => $this->otherEmpA->id, 'title' => 'Do it', 'type' => 'adhoc',
            'priority' => 'high', 'due_at' => '2026-08-10',
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, WorkItem::count());
        app(CurrentTenant::class)->set(null);
    }

    public function test_manager_can_assign_a_task_and_preview_names_the_notification(): void
    {
        $headers = $this->bearer($this->managerA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(AssignTaskTool::class, [
            'employee_id' => $this->otherEmpA->id, 'title' => 'Do it', 'type' => 'adhoc',
            'priority' => 'high', 'due_at' => '2026-08-10',
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $data = $this->toolData($preview);
        $this->assertStringContainsString('Other Omar', $data['summary']);
        $this->assertStringContainsString('email', $data['summary']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $card = WorkItem::first();
        $this->assertNotNull($card);
        $this->assertSame($this->otherEmpA->id, $card->employee_id);
        $this->assertSame('2026-08-10', $card->due_at->toDateString());
        app(CurrentTenant::class)->set(null);
    }

    /**
     * No tool hands out a staff directory, so an MCP client has no way to reach an
     * employee_id on its own — naming the person the way people say it is the only
     * usable path in.
     */
    public function test_assign_task_resolves_the_assignee_by_nickname(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $this->otherEmpA->update(['nickname' => 'omar']);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->managerA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(AssignTaskTool::class, [
            'employee' => 'Omar', 'title' => 'Do it', 'type' => 'adhoc',
            'priority' => 'high', 'due_at' => '2026-08-10',
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $data = $this->toolData($preview);
        $this->assertStringContainsString('Omar', $data['summary']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame($this->otherEmpA->id, WorkItem::first()->employee_id);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * Assigning emails the assignee, so a half-matched name must never be guessed at:
     * the wrong guess mails the wrong person. The refusal carries the ids so the
     * caller can settle it in one more turn instead of dead-ending.
     */
    public function test_assign_task_refuses_a_name_matching_more_than_one_person_and_lists_them(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $nabil = Employee::create(['tenant_id' => $this->tenantA->id, 'name' => 'Nabil Aziz', 'status' => 'active', 'workload' => 'green']);
        $nabilah = Employee::create(['tenant_id' => $this->tenantA->id, 'name' => 'Nabilah Rahim', 'status' => 'active', 'workload' => 'green']);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->managerA, $this->tenantA, ['board:write']);

        $response = $this->callTool(AssignTaskTool::class, [
            'employee' => 'Nabil', 'title' => 'Do it', 'type' => 'adhoc',
            'priority' => 'high', 'due_at' => '2026-08-10',
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
        $text = (string) json_encode($response->json('result.content'));
        $this->assertStringContainsString('employee_id '.$nabil->id, $text);
        $this->assertStringContainsString('employee_id '.$nabilah->id, $text);

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, WorkItem::count());
        app(CurrentTenant::class)->set(null);
    }

    /**
     * An archived person is not assignable, so a name only they answer to means
     * "nobody here" — the same outcome as a typo, and never a silent assignment.
     */
    public function test_assign_task_refuses_a_name_that_matches_nobody_active(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        Employee::create(['tenant_id' => $this->tenantA->id, 'name' => 'Gone Ghazali', 'status' => 'archived', 'archived_at' => now(), 'workload' => 'green']);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->managerA, $this->tenantA, ['board:write']);

        foreach (['Ghazali', 'Nobody At All'] as $name) {
            $response = $this->callTool(AssignTaskTool::class, [
                'employee' => $name, 'title' => 'Do it', 'type' => 'adhoc',
                'priority' => 'high', 'due_at' => '2026-08-10',
            ], $headers);

            $this->assertTrue($this->toolIsError($response), $name.' must not resolve to anyone');
        }

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, WorkItem::count());
        app(CurrentTenant::class)->set(null);
    }

    /**
     * An assigned card is invisible to the assignee's timesheet until it carries an
     * effort type — see WorkItemController::assign()'s docblock. The preview must show
     * the category/project by NAME (an id means nothing to the human approving it), and
     * confirm must persist both.
     */
    public function test_assign_task_accepts_and_persists_the_effort_type(): void
    {
        $headers = $this->bearer($this->managerA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(AssignTaskTool::class, [
            'employee_id' => $this->otherEmpA->id, 'title' => 'Do it', 'type' => 'adhoc',
            'priority' => 'high', 'due_at' => '2026-08-10',
            'timesheet_category_id' => $this->categoryA->id, 'project_id' => $this->projectA->id,
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $data = $this->toolData($preview);
        $this->assertSame($this->categoryA->name, $data['changes']['timesheet_category']);
        $this->assertSame($this->projectA->name, $data['changes']['project']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $card = WorkItem::where('title', 'Do it')->first();
        $this->assertSame($this->categoryA->id, $card->timesheet_category_id);
        $this->assertSame($this->projectA->id, $card->project_id);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * The same BoardRules::dropProjectTheCategoryDisallows() guard applies to an
     * assigned card as to a self-made one — a project the chosen category does not
     * offer never sticks, and the preview must say so up front rather than letting it
     * happen silently at confirm time (mirrors UpdateCardTool's preview).
     */
    public function test_assign_task_drops_a_project_the_chosen_category_does_not_allow_and_says_so_in_preview(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $otherCategory = TimesheetCategory::create([
            'tenant_id' => $this->tenantA->id, 'name' => 'Other Delivery', 'requires_project' => true, 'is_active' => true,
        ]);
        $taggedProject = Project::create(['tenant_id' => $this->tenantA->id, 'code' => 'TAG', 'name' => 'Tagged Project', 'is_active' => true]);
        $taggedProject->categories()->attach($otherCategory->id);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->managerA, $this->tenantA, ['board:write']);

        $preview = $this->callTool(AssignTaskTool::class, [
            'employee_id' => $this->otherEmpA->id, 'title' => 'Mismatched assignment', 'type' => 'adhoc',
            'priority' => 'high', 'due_at' => '2026-08-10',
            'timesheet_category_id' => $this->categoryA->id, 'project_id' => $taggedProject->id,
        ], $headers);
        $this->assertFalse($this->toolIsError($preview));
        $changes = $this->toolData($preview)['changes'];
        $this->assertNull($changes['project'], 'the preview must not show the project as staying on the card');
        $this->assertArrayHasKey('project_dropped', $changes);

        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $card = WorkItem::where('title', 'Mismatched assignment')->first();
        $this->assertSame($this->categoryA->id, $card->timesheet_category_id);
        $this->assertNull($card->project_id, 'the project is dropped, not silently paired with a category it does not fit');
        app(CurrentTenant::class)->set(null);
    }

    public function test_assigning_to_an_archived_employee_is_refused(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $this->otherEmpA->update(['status' => 'archived', 'archived_at' => now()]);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->managerA, $this->tenantA, ['board:write']);

        $response = $this->callTool(AssignTaskTool::class, [
            'employee_id' => $this->otherEmpA->id, 'title' => 'Do it', 'type' => 'adhoc',
            'priority' => 'high', 'due_at' => '2026-08-10',
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
    }

    // --- create_external_tot_event: role gate + never tags anyone ----------

    public function test_plain_employee_cannot_post_an_external_tot_event(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['tot:write']);

        $response = $this->callTool(CreateExternalTotEventTool::class, [
            'title' => 'Conference', 'event_date' => '2026-09-01',
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
    }

    public function test_external_tot_event_is_created_with_no_tagged_employees(): void
    {
        $headers = $this->bearer($this->hrA, $this->tenantA, ['tot:write']);

        $preview = $this->callTool(CreateExternalTotEventTool::class, [
            'title' => 'Conference', 'host' => 'Acme Events Co', 'event_date' => '2026-09-01', 'description' => 'Feat @Other Omar',
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $data = $this->toolData($preview);
        $this->assertSame([], $data['changes']['tagged_employee_ids']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $event = CompanyEvent::whereNotNull('host')->first();
        $this->assertNotNull($event);
        $this->assertSame([], $event->tagged_employee_ids);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * host is what CompanyEvent::isExternal() reads, so an event posted without one
     * is an ordinary INTERNAL event -- RSVP instead of the organiser's sign-up link.
     * The browser cannot produce that (the "External" tick makes the field required);
     * this tool has no tick, so the rule lives in its validation instead.
     */
    public function test_an_event_posted_without_a_host_is_refused(): void
    {
        $headers = $this->bearer($this->hrA, $this->tenantA, ['tot:write']);

        $response = $this->callTool(CreateExternalTotEventTool::class, [
            'title' => 'Conference', 'event_date' => '2026-09-01',
        ], $headers);

        $this->assertTrue($this->toolIsError($response));

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, CompanyEvent::count(), 'nothing is posted when the host is missing');
        app(CurrentTenant::class)->set(null);
    }

    // --- save_timesheet_draft: the merge test -------------------------------

    public function test_saving_one_day_leaves_the_rest_of_the_draft_week_untouched(): void
    {
        // This one touches every day of the week (through Friday), so "now" needs to be
        // at or after that Friday for none of them to read as "not happened yet".
        Carbon::setTestNow('2026-08-07 12:00:00');

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet = Timesheet::create([
            'tenant_id' => $this->tenantA->id, 'employee_id' => $this->staffEmpA->id,
            'week_start' => self::WEEK, 'status' => 'draft',
        ]);
        // Tuesday deliberately left out: under board-first a saved row's line key
        // includes work_item_id (WeekWriter::lineKey()), so a fresh card-based row can
        // never upsert a typed legacy row the way same category/project once did — it
        // would simply add alongside it and blow the day's capacity. Seeding Tuesday
        // here would turn this into a capacity test, which isn't the point of this one.
        $days = ['Mon' => 0, 'Wed' => 2, 'Thu' => 3, 'Fri' => 4];
        foreach ($days as $offset) {
            TimesheetEntry::create([
                'tenant_id' => $this->tenantA->id, 'timesheet_id' => $timesheet->id,
                'entry_date' => date('Y-m-d', strtotime(self::WEEK.' +'.$offset.' day')),
                'category_id' => $this->categoryA->id, 'project_id' => $this->projectA->id,
                'percentage' => 100, 'hours' => 8,
            ]);
        }
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);
        $tuesday = date('Y-m-d', strtotime(self::WEEK.' +1 day'));
        $card = $this->card();

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday,
                'work_item_id' => $card->id,
                'percentage' => 50,
            ]],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $data = $this->toolData($preview);
        $resulting = $data['changes']['resulting_week'];
        // Five days present, Tuesday changed, the other four untouched at 100%.
        $this->assertCount(5, $resulting);
        $this->assertEquals(50.0, $resulting[$tuesday][0]['percentage']);
        $monday = self::WEEK;
        $this->assertEquals(100.0, $resulting[$monday][0]['percentage']);
        $friday = date('Y-m-d', strtotime(self::WEEK.' +4 day'));
        $this->assertEquals(100.0, $resulting[$friday][0]['percentage']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet->refresh();
        $byDate = $timesheet->entries()->whereNull('source')->get()->keyBy(fn (TimesheetEntry $e) => $e->entry_date->toDateString());
        $this->assertCount(5, $byDate);
        $this->assertEquals(50.0, (float) $byDate[$tuesday]->percentage);
        $this->assertEquals(100.0, (float) $byDate[$monday]->percentage);
        $this->assertEquals(100.0, (float) $byDate[$friday]->percentage);
        app(CurrentTenant::class)->set(null);
    }

    public function test_save_timesheet_draft_refuses_a_submitted_week(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        Timesheet::create([
            'tenant_id' => $this->tenantA->id, 'employee_id' => $this->staffEmpA->id,
            'week_start' => self::WEEK, 'status' => 'submitted',
        ]);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);
        $card = $this->card();

        $response = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $card->id,
                'percentage' => 50,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
    }

    // --- save_timesheet_draft: striking off prefilled lines ------------------

    /** A draft week for staffEmpA, optionally logging $loggedMonday at 100% on Monday. */
    private function draftWeek(array $dismissed = [], ?WorkItem $loggedMonday = null): Timesheet
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet = Timesheet::create([
            'tenant_id' => $this->tenantA->id, 'employee_id' => $this->staffEmpA->id,
            'week_start' => self::WEEK, 'status' => 'draft',
            'dismissed_suggestions' => $dismissed ?: null,
        ]);
        if ($loggedMonday !== null) {
            TimesheetEntry::create([
                'tenant_id' => $this->tenantA->id, 'timesheet_id' => $timesheet->id,
                'entry_date' => self::WEEK, 'work_item_id' => $loggedMonday->id,
                'category_id' => $this->categoryA->id, 'project_id' => $this->projectA->id,
                'percentage' => 100, 'hours' => 8,
            ]);
        }
        app(CurrentTenant::class)->set(null);

        return $timesheet;
    }

    /**
     * A prefilled card nobody worked on is struck off over MCP the way the screen's ×
     * does it: into dismissed_suggestions, ADDED to what is already struck off — both
     * before the preview and by the browser while the token sat — with no entries
     * needed alongside. Nothing is written until confirm.
     */
    public function test_dismiss_strikes_cards_off_on_top_of_earlier_dismissals(): void
    {
        $struckEarlier = $this->card();
        $struckInBrowser = $this->card();
        $unworked = $this->card();
        $tuesday = date('Y-m-d', strtotime(self::WEEK.' +1 day'));
        $timesheet = $this->draftWeek([self::WEEK => [$struckEarlier->id]], loggedMonday: $this->card());

        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'dismiss' => [
                ['entry_date' => self::WEEK, 'work_item_id' => $unworked->id],
                ['entry_date' => $tuesday, 'work_item_id' => $unworked->id],
            ],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview), (string) $preview->json('result.content.0.text'));
        $data = $this->toolData($preview);
        $this->assertSame([$unworked->title], $data['changes']['struck_off'][self::WEEK]);
        $this->assertSame([$unworked->title], $data['changes']['struck_off'][$tuesday]);
        $this->assertStringContainsString('Strikes off 2 prefilled lines', $data['summary']);

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame([self::WEEK => [$struckEarlier->id]], $timesheet->fresh()->dismissed_suggestions);
        $timesheet->update(['dismissed_suggestions' => [self::WEEK => [$struckEarlier->id], $tuesday => [$struckInBrowser->id]]]);
        app(CurrentTenant::class)->set(null);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm), (string) $confirm->json('result.content.0.text'));

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet->refresh();
        $this->assertSame([
            self::WEEK => [$struckEarlier->id, $unworked->id],
            $tuesday => [$struckInBrowser->id, $unworked->id],
        ], $timesheet->dismissed_suggestions);
        $this->assertSame(1, $timesheet->entries()->whereNull('source')->count());
        $this->assertSame('draft', $timesheet->status);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * Striking a card off hides it from the cost report, so it is a claim like any
     * logged row, and only where the screen's × is offered. Every bad row is named in
     * one refusal: someone else's card, a submitted day, a card logged that day, a day
     * not happened yet, a non-working day, a day outside the week. A dismiss-only call
     * on a week with nothing saved is refused before any of that, since it would open
     * an empty sheet and start its backdate window.
     */
    public function test_dismiss_refuses_cards_and_days_the_screen_would_not_let_you_strike(): void
    {
        $othersCard = $this->card(employee: $this->otherEmpA);
        $ownCard = $this->card();
        $loggedCard = $this->card();
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $noSheet = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'dismiss' => [['entry_date' => self::WEEK, 'work_item_id' => $ownCard->id]],
        ], $headers);
        $this->assertTrue($this->toolIsError($noSheet));
        $this->assertStringContainsString('Nothing is saved', (string) $noSheet->json('result.content.0.text'));

        $nothing = $this->callTool(SaveTimesheetDraftTool::class, ['week_start' => self::WEEK, 'entries' => []], $headers);
        $this->assertTrue($this->toolIsError($nothing));

        $timesheet = $this->draftWeek(loggedMonday: $loggedCard);
        app(CurrentTenant::class)->set($this->tenantA);
        TimesheetDay::create([
            'tenant_id' => $this->tenantA->id, 'timesheet_id' => $timesheet->id,
            'entry_date' => self::WEEK, 'status' => 'submitted', 'submitted_at' => now(),
        ]);
        app(CurrentTenant::class)->set(null);

        $tuesday = date('Y-m-d', strtotime(self::WEEK.' +1 day'));
        $thursday = date('Y-m-d', strtotime(self::WEEK.' +3 day'));
        $sunday = date('Y-m-d', strtotime(self::WEEK.' +6 day'));
        $nextMonday = date('Y-m-d', strtotime(self::WEEK.' +7 day'));

        $response = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [['entry_date' => $tuesday, 'work_item_id' => $loggedCard->id, 'percentage' => 50]],
            'dismiss' => [
                ['entry_date' => $tuesday, 'work_item_id' => $othersCard->id],
                ['entry_date' => self::WEEK, 'work_item_id' => $ownCard->id],
                ['entry_date' => $tuesday, 'work_item_id' => $loggedCard->id],
                ['entry_date' => $thursday, 'work_item_id' => $ownCard->id],
                ['entry_date' => $sunday, 'work_item_id' => $ownCard->id],
                ['entry_date' => $nextMonday, 'work_item_id' => $ownCard->id],
            ],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
        $message = (string) $response->json('result.content.0.text');
        $this->assertStringContainsString("Card id {$othersCard->id} is not yours", $message);
        $this->assertStringContainsString('submitted and locked', $message);
        $this->assertStringContainsString("is logged on {$tuesday}", $message);
        $this->assertStringContainsString($thursday, $message);
        $this->assertStringContainsString($sunday, $message);
        $this->assertStringContainsString($nextMonday, $message);

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertNull($timesheet->fresh()->dismissed_suggestions);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * Rows and strike-offs in one call: the day gets its percentage and the prefilled
     * line beside it goes, in a single confirm — on a week with nothing saved yet too.
     */
    public function test_entries_and_dismiss_apply_together_in_one_confirm(): void
    {
        $worked = $this->card();
        $unworked = $this->card();
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [['entry_date' => self::WEEK, 'work_item_id' => $worked->id, 'percentage' => 100]],
            'dismiss' => [['entry_date' => self::WEEK, 'work_item_id' => $unworked->id]],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview), (string) $preview->json('result.content.0.text'));
        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm), (string) $confirm->json('result.content.0.text'));

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet = Timesheet::where('employee_id', $this->staffEmpA->id)->firstOrFail();
        $this->assertSame([self::WEEK => [$unworked->id]], $timesheet->dismissed_suggestions);
        $this->assertEquals(100.0, (float) $timesheet->entries()->where('work_item_id', $worked->id)->value('percentage'));
        app(CurrentTenant::class)->set(null);
    }

    /** A call that strikes nothing off leaves what the browser struck off alone. */
    public function test_an_entries_only_save_leaves_struck_off_lines_alone(): void
    {
        $struck = $this->card();
        $timesheet = $this->draftWeek([self::WEEK => [$struck->id]]);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [['entry_date' => self::WEEK, 'work_item_id' => $this->card()->id, 'percentage' => 100]],
        ], $headers);
        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm), (string) $confirm->json('result.content.0.text'));

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame([self::WEEK => [$struck->id]], $timesheet->fresh()->dismissed_suggestions);
        app(CurrentTenant::class)->set(null);
    }

    /** A week submitted while the token sat is refused at confirm, and nothing is written. */
    public function test_confirm_refuses_a_week_submitted_after_the_preview(): void
    {
        $timesheet = $this->draftWeek();
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'dismiss' => [['entry_date' => self::WEEK, 'work_item_id' => $this->card()->id]],
        ], $headers);
        $this->assertFalse($this->toolIsError($preview), (string) $preview->json('result.content.0.text'));

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet->update(['status' => 'submitted']);
        app(CurrentTenant::class)->set(null);

        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertTrue($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertNull($timesheet->fresh()->dismissed_suggestions);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * A card carrying a standalone (no-project) category must still preview cleanly
     * — its project must come back null, read off the card, never guessed at.
     */
    public function test_preview_renders_an_entry_from_a_card_with_a_standalone_category(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $standalone = TimesheetCategory::create([
            'tenant_id' => $this->tenantA->id, 'name' => 'Admin', 'requires_project' => false, 'is_active' => true,
        ]);
        app(CurrentTenant::class)->set(null);
        $card = $this->card(categoryId: $standalone->id, projectId: null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $card->id,
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $row = $this->toolData($preview)['changes']['resulting_week'][self::WEEK][0];
        $this->assertSame('Admin', $row['category']);
        $this->assertNull($row['project']);
        $this->assertSame($card->title, $row['card']);
    }

    /**
     * A row naming a card that is not the caller's own — not owned, not
     * participated in — is refused rather than logged against it.
     */
    public function test_a_row_naming_another_employees_card_is_refused(): void
    {
        $othersCard = $this->card(employee: $this->otherEmpA);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $response = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $othersCard->id,
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, TimesheetEntry::where('work_item_id', $othersCard->id)->count());
        app(CurrentTenant::class)->set(null);
    }

    /**
     * A row with no work_item_id at all is refused outright — under board-first
     * there is no other way to name a timesheet line, and validation must catch
     * this before the tool ever tries to look a card up.
     */
    public function test_a_row_with_no_work_item_id_is_refused(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $response = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
    }

    /**
     * The category is derived from the card, never trusted from the caller: a bogus
     * category_id in the request is simply ignored, and the resulting row is costed
     * exactly as the card says.
     */
    public function test_a_sent_category_id_is_ignored_in_favour_of_the_cards_own(): void
    {
        $card = $this->card();
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $card->id,
                'category_id' => 999999, // bogus — must have no effect
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $row = $this->toolData($preview)['changes']['resulting_week'][self::WEEK][0];
        $this->assertSame($this->categoryA->name, $row['category']);

        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $stored = TimesheetEntry::where('work_item_id', $card->id)->first();
        $this->assertSame($this->categoryA->id, $stored->category_id);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * A card whose timesheet_category_id is null has not answered the board's
     * question yet — the row is refused with a message pointing at the board,
     * mirroring what BoardSuggestions::categoryFor() holds back on the capture
     * screen, rather than silently filing it under Others.
     */
    public function test_a_card_with_no_effort_type_set_is_refused(): void
    {
        $uncategorized = $this->card(categoryId: null, projectId: null);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $response = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $uncategorized->id,
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));

        // The ids inline, not a pointer at timesheet_options: the caller can retry
        // from the refusal alone instead of spending a round trip discovering them.
        $text = $response->json('result.content.0.text');
        $this->assertStringContainsString('no category set', $text);
        $this->assertStringContainsString($this->categoryA->id.' '.$this->categoryA->name, $text);
    }

    /**
     * The refusal's inline list and timesheet_options must offer the same categories.
     * They are two copies of one answer, and a caller told about a category the other
     * tool would not have offered — an inactive one, or a leave-module one — is being
     * pointed at a choice that fails one step later.
     */
    public function test_the_refusal_lists_exactly_what_timesheet_options_offers(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        TimesheetCategory::create([
            'tenant_id' => $this->tenantA->id, 'name' => 'Retired Bucket', 'requires_project' => false, 'is_active' => false,
        ]);
        app(CurrentTenant::class)->set(null);

        $card = $this->card(categoryId: null, projectId: null);

        $refusal = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $card->id,
                'percentage' => 100,
            ]],
        ], $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']));

        $text = $refusal->json('result.content.0.text');

        $options = $this->callTool(TimesheetOptionsTool::class, [], $this->bearer($this->staffA, $this->tenantA, ['timesheets:read']));
        $offered = $this->toolData($options)['categories'];

        $this->assertNotEmpty($offered);

        foreach ($offered as $category) {
            $this->assertStringContainsString($category['id'].' '.$category['name'], $text);
        }

        $this->assertStringNotContainsString('Retired Bucket', $text, 'an inactive category must not be offered by either tool');
    }

    /**
     * The capture overlay's fallback, over MCP: a card with NO effort type takes the
     * row's own category_id — costed on the entry, with the project still read off
     * the card — and the card itself is left unanswered for the board to settle.
     */
    public function test_a_row_category_fills_in_for_a_card_with_no_effort_type(): void
    {
        $card = $this->card(categoryId: null); // projectA stays — the category is the only gap
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $card->id,
                'category_id' => $this->categoryA->id,
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $row = $this->toolData($preview)['changes']['resulting_week'][self::WEEK][0];
        $this->assertSame($this->categoryA->name, $row['category']);
        $this->assertSame($this->projectA->name, $row['project']);

        $confirm = $this->confirm($this->toolData($preview)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $stored = TimesheetEntry::where('work_item_id', $card->id)->first();
        $this->assertSame($this->categoryA->id, $stored->category_id);
        $this->assertSame($this->projectA->id, $stored->project_id);
        $this->assertNull($card->refresh()->timesheet_category_id);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * The fallback is validated where it is USED: an unknown category_id on a card
     * that actually needs one is refused with a pointer at timesheet_options, never
     * silently filed. (On a card carrying its own category the same stray value stays
     * ignored — see test_a_sent_category_id_is_ignored_in_favour_of_the_cards_own.)
     */
    public function test_a_bogus_row_category_on_an_uncategorised_card_is_refused(): void
    {
        $card = $this->card(categoryId: null, projectId: null);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $response = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $card->id,
                'category_id' => 999999,
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
        $text = $response->json('result.content.0.text');
        $this->assertStringContainsString('not one of this workspace', $text);
        $this->assertStringContainsString($this->categoryA->id.' '.$this->categoryA->name, $text);
        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, TimesheetEntry::where('work_item_id', $card->id)->count());
        app(CurrentTenant::class)->set(null);
    }

    /**
     * EVERY offending card is named, not just the first. Drafting a week from a
     * project folder routinely touches several cards at once, and reporting one
     * problem per attempt costs the developer a trip to the board and a retry for
     * each — the same round-trip cost WeekWriter::assertDatesInWindow() and
     * assertNoBlankLines() gather their messages to avoid.
     */
    public function test_every_unusable_card_is_named_in_one_refusal(): void
    {
        $uncategorized = $this->card(categoryId: null, projectId: null);
        $projectless = $this->card(projectId: null);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $response = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [
                ['entry_date' => self::WEEK, 'work_item_id' => $uncategorized->id, 'percentage' => 50],
                ['entry_date' => self::WEEK, 'work_item_id' => $projectless->id, 'percentage' => 50],
            ],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));

        $text = $response->json('result.content.0.text');
        $this->assertStringContainsString($uncategorized->title, $text);
        $this->assertStringContainsString($projectless->title, $text, 'the second bad card is reported in the same refusal, not on a retry');
    }

    /**
     * A card whose category DOES require a project (categoryA — 'Project Work') but
     * carries none of its own is refused with a message pointing at the board, not
     * normaliseEntries()'s raw "Choose a project for X" — this tool has no project_id
     * field for the caller to answer that with any more.
     */
    public function test_a_card_whose_category_needs_a_project_it_does_not_have_is_refused(): void
    {
        $projectless = $this->card(projectId: null);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $response = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $projectless->id,
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
        $this->assertStringContainsString('needs a project', $response->json('result.content.0.text'));
    }

    /**
     * The split-day case work_item_id in lineKey() exists for: two different cards
     * on the SAME project on the SAME day must both survive the merge, not collapse
     * into "the same work listed twice".
     */
    public function test_two_different_cards_on_the_same_project_and_day_both_survive(): void
    {
        $cardOne = $this->card();
        $cardTwo = $this->card();
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $first = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK, 'work_item_id' => $cardOne->id, 'percentage' => 50,
            ]],
        ], $headers);
        $this->confirm($this->toolData($first)['confirm_token'], $headers);

        $second = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK, 'work_item_id' => $cardTwo->id, 'percentage' => 50,
            ]],
        ], $headers);
        $this->assertFalse($this->toolIsError($second));
        $rows = $this->toolData($second)['changes']['resulting_week'][self::WEEK];
        $this->assertCount(2, $rows, 'both cards survive, even though they share a project');

        $confirm = $this->confirm($this->toolData($second)['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $stored = TimesheetEntry::whereDate('entry_date', self::WEEK)->whereNull('source')->get();
        $this->assertCount(2, $stored);
        $this->assertEqualsCanonicalizing(
            [$cardOne->id, $cardTwo->id],
            $stored->pluck('work_item_id')->map(fn ($id) => (int) $id)->all(),
        );
        app(CurrentTenant::class)->set(null);
    }

    /**
     * Bug 2 (black-box): a valid date that simply belongs to a different week must be
     * refused, not silently filed under the week it was submitted against — both at
     * preview time (WeekWriter::resolveWeek()) and by the browser path that shares
     * WeekWriter::save().
     */
    public function test_an_entry_dated_outside_its_week_is_refused_at_preview_and_in_the_browser(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);
        // A valid Monday in its own right — just not the week being saved.
        $wrongWeekDate = date('Y-m-d', strtotime(self::WEEK.' -7 day'));
        $card = $this->card();

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $wrongWeekDate,
                'work_item_id' => $card->id,
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($preview));
        // Specifically the in-week refusal, not the (also true) backfill-window one — the
        // two dates are close enough that a weaker assertion here could pass for either.
        $this->assertStringContainsString('is not in the week', $preview->json('result.content.0.text'));

        // Same rule, same shared WeekWriter::save() — the browser grid must be refused too.
        $this->actingAs($this->staffA)->withSession(['current_tenant' => $this->tenantA->id]);
        $response = $this->post('/app/timesheets', [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $wrongWeekDate,
                'category_id' => $this->categoryA->id,
                'project_id' => $this->projectA->id,
                'percentage' => 100,
            ]],
        ]);
        $response->assertSessionHasErrors('entries.0.entry_date');
        $this->assertStringContainsString('is not in the week', session('errors')->first('entries.0.entry_date'));

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(0, TimesheetEntry::whereDate('entry_date', $wrongWeekDate)->count());
        app(CurrentTenant::class)->set(null);
    }

    /**
     * Bug 3 (black-box): the preview must render the SAME resulting week confirm actually
     * stores. A public holiday no longer drops a typed row — it keeps it and shrinks the
     * generated Public Holiday row to the remainder (LockedDays::entryRows()). At 100%
     * typed, that remainder is 0, so the holiday row is omitted entirely and only the
     * typed row appears, in both the preview and what confirm stores.
     */
    public function test_preview_matches_what_confirm_stores_on_a_public_holiday_now_that_typed_rows_survive_it(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        TimesheetCategory::create(['tenant_id' => $this->tenantA->id, 'name' => 'Public Holiday', 'requires_project' => false, 'is_active' => true]);
        PublicHoliday::create(['tenant_id' => $this->tenantA->id, 'name' => 'Test Holiday', 'date' => self::WEEK]);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);
        $card = $this->card();

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $card->id,
                'percentage' => 100,
            ]],
        ], $headers);

        $this->assertFalse($this->toolIsError($preview));
        $data = $this->toolData($preview);

        // The typed "Project Work" row survives; no generated holiday row is left to add.
        $rows = $data['changes']['resulting_week'][self::WEEK];
        $this->assertCount(1, $rows);
        $this->assertSame('Project Work', $rows[0]['category']);
        $this->assertSame([], $data['changes']['dropped']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet = Timesheet::forWeek(self::WEEK)->where('employee_id', $this->staffEmpA->id)->first();
        $stored = TimesheetEntry::where('timesheet_id', $timesheet->id)->whereDate('entry_date', self::WEEK)->get();
        $this->assertCount(1, $stored, 'exactly what the preview showed is what got stored');
        $this->assertNull($stored->first()->source);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * assertMergeWithinCapacity() (the MCP draft-time over-capacity guard) still fires on a
     * public holiday: since the holiday row shrinks to 0 once typed rows reach capacity,
     * pushing past 100% must still be refused rather than silently accepted.
     */
    public function test_merging_past_capacity_on_a_public_holiday_is_still_refused(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        TimesheetCategory::create(['tenant_id' => $this->tenantA->id, 'name' => 'Public Holiday', 'requires_project' => false, 'is_active' => true]);
        PublicHoliday::create(['tenant_id' => $this->tenantA->id, 'name' => 'Test Holiday', 'date' => self::WEEK]);
        app(CurrentTenant::class)->set(null);

        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);
        $card = $this->card();

        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $card->id,
                'percentage' => 120,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($preview));
    }

    // --- confirm_write throttle ---------------------------------------------

    public function test_confirm_write_is_throttled_tighter_than_the_route(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);

        // 20 confirmed writes is the budget (ConfirmWriteTool::WRITE_LIMIT_PER_MINUTE);
        // the 21st in the same minute must be refused even though the route-level
        // throttle:60,1 has room to spare.
        for ($i = 0; $i < 20; $i++) {
            $preview = $this->callTool(CreateCardTool::class, [
                'title' => "Card {$i}", 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
            ], $headers);
            $token = $this->toolData($preview)['confirm_token'];
            $confirm = $this->confirm($token, $headers);
            $this->assertFalse($this->toolIsError($confirm), "Write {$i} should not be throttled yet.");
        }

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'One too many', 'type' => 'task', 'priority' => 'medium', 'due_at' => '2026-07-01',
        ], $headers);
        $token = $this->toolData($preview)['confirm_token'];
        $response = $this->confirm($token, $headers);

        $this->assertTrue($this->toolIsError($response));
        $this->assertStringContainsString('Too many writes', $response->json('result.content.0.text'));

        app(CurrentTenant::class)->set($this->tenantA);
        $this->assertSame(20, WorkItem::count());
        app(CurrentTenant::class)->set(null);
    }

    public function test_save_timesheet_draft_is_refused_for_a_read_only_key(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:read']);
        $card = $this->card();

        $response = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK,
                'work_item_id' => $card->id,
                'percentage' => 50,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($response));
        $this->assertStringContainsString('timesheets:write', $response->json('result.content.0.text'));
    }

    // --- save_timesheet_draft: split-day merge, capacity cap, removal ------

    /**
     * The bug this whole change fixes: a Tuesday saved as project A 50% from one
     * project folder, then project B 50% from another, must leave BOTH halves
     * standing — not have the second call silently erase the first.
     */
    public function test_saving_two_different_projects_on_the_same_day_combines_them(): void
    {
        $projectB = Project::create(['tenant_id' => $this->tenantA->id, 'code' => 'IGM', 'name' => 'iGuaman', 'is_active' => true]);
        $cardA = $this->card(projectId: $this->projectA->id);
        $cardB = $this->card(projectId: $projectB->id);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);
        $tuesday = date('Y-m-d', strtotime(self::WEEK.' +1 day'));

        $first = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'work_item_id' => $cardA->id, 'percentage' => 50,
            ]],
        ], $headers);
        $this->assertFalse($this->toolIsError($first));
        $this->confirm($this->toolData($first)['confirm_token'], $headers);

        $second = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'work_item_id' => $cardB->id, 'percentage' => 50,
            ]],
        ], $headers);
        $this->assertFalse($this->toolIsError($second));
        $data = $this->toolData($second);
        $rows = $data['changes']['resulting_week'][$tuesday];
        $this->assertCount(2, $rows, 'both projects survive the second save');
        $byProject = collect($rows)->keyBy('project');
        $this->assertSame('already stored', $byProject['KPT: RMS']['status']);
        $this->assertSame('added by this change', $byProject['iGuaman']['status']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet = Timesheet::forWeek(self::WEEK)->where('employee_id', $this->staffEmpA->id)->first();
        $stored = TimesheetEntry::where('timesheet_id', $timesheet->id)->whereDate('entry_date', $tuesday)->whereNull('source')->get();
        $this->assertCount(2, $stored);
        $this->assertEqualsWithDelta(100.0, $stored->sum('percentage'), 0.01);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * A day already full must refuse another line rather than quietly going over
     * 100% — and the refusal must say what's stored, what was being added, and
     * what the total would become.
     */
    public function test_a_merge_that_would_exceed_the_days_capacity_is_refused_at_preview(): void
    {
        $projectB = Project::create(['tenant_id' => $this->tenantA->id, 'code' => 'IGM', 'name' => 'iGuaman', 'is_active' => true]);
        $cardA = $this->card(projectId: $this->projectA->id);
        $cardB = $this->card(projectId: $projectB->id);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);
        $tuesday = date('Y-m-d', strtotime(self::WEEK.' +1 day'));

        $full = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'work_item_id' => $cardA->id, 'percentage' => 100,
            ]],
        ], $headers);
        $this->confirm($this->toolData($full)['confirm_token'], $headers);

        $overflow = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'work_item_id' => $cardB->id, 'percentage' => 50,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($overflow));
        $message = $overflow->json('result.content.0.text');
        $this->assertStringContainsString('Tue', $message);
        $this->assertStringContainsString('100', $message);
        $this->assertStringContainsString('150', $message);
    }

    /**
     * The cap is re-checked at confirm, not just trusted from the preview: a
     * valid preview can be made stale by another save landing before confirm.
     */
    public function test_the_cap_is_re_checked_at_confirm_time(): void
    {
        $projectB = Project::create(['tenant_id' => $this->tenantA->id, 'code' => 'IGM', 'name' => 'iGuaman', 'is_active' => true]);
        $cardB = $this->card(projectId: $projectB->id);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);
        $tuesday = date('Y-m-d', strtotime(self::WEEK.' +1 day'));

        // Valid at preview time: the day is empty.
        $preview = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'work_item_id' => $cardB->id, 'percentage' => 50,
            ]],
        ], $headers);
        $this->assertFalse($this->toolIsError($preview));
        $token = $this->toolData($preview)['confirm_token'];

        // Now fill the day to capacity through a different path (the browser grid)
        // before the token is redeemed.
        $this->actingAs($this->staffA)->withSession(['current_tenant' => $this->tenantA->id]);
        $this->post('/app/timesheets', [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'category_id' => $this->categoryA->id,
                'project_id' => $this->projectA->id, 'percentage' => 100,
            ]],
        ]);
        Auth::forgetGuards();

        $confirm = $this->confirm($token, $headers);
        $this->assertTrue($this->toolIsError($confirm));
        $this->assertStringContainsString('150', $confirm->json('result.content.0.text'));

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet = Timesheet::forWeek(self::WEEK)->where('employee_id', $this->staffEmpA->id)->first();
        $stored = TimesheetEntry::where('timesheet_id', $timesheet->id)->whereDate('entry_date', $tuesday)->whereNull('source')->get();
        $this->assertCount(1, $stored, 'the confirm never landed');
        $this->assertSame($this->projectA->id, $stored->first()->project_id);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * The first Saturday of the month is the TOT half day (DayCapacity) — its cap
     * is 50%, not 100%.
     */
    public function test_the_tot_saturday_caps_at_50_percent(): void
    {
        $projectB = Project::create(['tenant_id' => $this->tenantA->id, 'code' => 'IGM', 'name' => 'iGuaman', 'is_active' => true]);
        $cardA = $this->card(projectId: $this->projectA->id);
        $cardB = $this->card(projectId: $projectB->id);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        // The first Saturday of the CURRENT month, falling back to last month's if
        // this month's has not happened yet — always in the past, always inside the
        // 6-week backfill window.
        // TotSession::totSaturday() is the app's own rule — "first saturday of" the
        // month, which is the 1st itself when the 1st IS a Saturday. startOfMonth()
        // ->next(SATURDAY) is NOT the same thing: it skips a 1st that already is one,
        // landing on the 8th, an ordinary 100% day that would never trip the cap.
        $today = Carbon::now()->startOfDay();
        $totSaturday = TotSession::totSaturday((int) $today->year, (int) $today->month);
        if ($totSaturday->greaterThan($today)) {
            $prev = $today->copy()->subMonthNoOverflow();
            $totSaturday = TotSession::totSaturday((int) $prev->year, (int) $prev->month);
        }
        $weekStart = $totSaturday->copy()->subDays(5)->toDateString();
        $totSaturday = $totSaturday->toDateString();

        $half = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => $weekStart,
            'entries' => [[
                'entry_date' => $totSaturday, 'work_item_id' => $cardA->id, 'percentage' => 50,
            ]],
        ], $headers);
        $this->assertFalse($this->toolIsError($half));
        $this->confirm($this->toolData($half)['confirm_token'], $headers);

        $overflow = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => $weekStart,
            'entries' => [[
                'entry_date' => $totSaturday, 'work_item_id' => $cardB->id, 'percentage' => 25,
            ]],
        ], $headers);

        $this->assertTrue($this->toolIsError($overflow));
        $message = $overflow->json('result.content.0.text');
        $this->assertStringContainsString('75', $message);
        $this->assertStringContainsString('50', $message);
    }

    /**
     * Re-sending the same card on the same day is a correction (upsert), not a
     * duplicate — assertNoDuplicateLines() would otherwise refuse it, and simple
     * addition would double-count it.
     */
    public function test_identical_lines_combine_instead_of_duplicating(): void
    {
        $card = $this->card();
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);

        $first = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK, 'work_item_id' => $card->id, 'percentage' => 50,
            ]],
        ], $headers);
        $this->confirm($this->toolData($first)['confirm_token'], $headers);

        // Same line, corrected percentage.
        $second = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => self::WEEK, 'work_item_id' => $card->id, 'percentage' => 100,
            ]],
        ], $headers);
        $this->assertFalse($this->toolIsError($second));
        $data = $this->toolData($second);
        $rows = $data['changes']['resulting_week'][self::WEEK];
        $this->assertCount(1, $rows, 'the correction replaces the line, it does not duplicate it');
        $this->assertEquals(100.0, $rows[0]['percentage']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet = Timesheet::forWeek(self::WEEK)->where('employee_id', $this->staffEmpA->id)->first();
        $stored = TimesheetEntry::where('timesheet_id', $timesheet->id)->whereDate('entry_date', self::WEEK)->whereNull('source')->get();
        $this->assertCount(1, $stored);
        $this->assertEquals(100.0, (float) $stored->first()->percentage);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * The only way to drop a line the tool never typed: naming its date in
     * replace_days, which falls back to the old whole-day replace for that date.
     */
    public function test_replace_days_drops_a_line_the_caller_never_typed(): void
    {
        $projectB = Project::create(['tenant_id' => $this->tenantA->id, 'code' => 'IGM', 'name' => 'iGuaman', 'is_active' => true]);
        $cardA = $this->card(projectId: $this->projectA->id);
        $cardB = $this->card(projectId: $projectB->id);
        $headers = $this->bearer($this->staffA, $this->tenantA, ['timesheets:write']);
        $tuesday = date('Y-m-d', strtotime(self::WEEK.' +1 day'));

        // Wrongly split across two projects, as in the bug report.
        $first = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'work_item_id' => $cardA->id, 'percentage' => 50,
            ]],
        ], $headers);
        $this->confirm($this->toolData($first)['confirm_token'], $headers);

        $second = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'work_item_id' => $cardB->id, 'percentage' => 50,
            ]],
        ], $headers);
        $this->confirm($this->toolData($second)['confirm_token'], $headers);

        // Correction: "actually it was all Amanahku" — replace_days drops the
        // iGuaman half the tool never mentioned this time.
        $correction = $this->callTool(SaveTimesheetDraftTool::class, [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'work_item_id' => $cardA->id, 'percentage' => 100,
            ]],
            'replace_days' => [$tuesday],
        ], $headers);
        $this->assertFalse($this->toolIsError($correction));
        $data = $this->toolData($correction);
        $rows = $data['changes']['resulting_week'][$tuesday];
        $this->assertCount(1, $rows);
        $this->assertSame('KPT: RMS', $rows[0]['project']);
        $this->assertEquals(100.0, $rows[0]['percentage']);

        $confirm = $this->confirm($data['confirm_token'], $headers);
        $this->assertFalse($this->toolIsError($confirm));

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet = Timesheet::forWeek(self::WEEK)->where('employee_id', $this->staffEmpA->id)->first();
        $stored = TimesheetEntry::where('timesheet_id', $timesheet->id)->whereDate('entry_date', $tuesday)->whereNull('source')->get();
        $this->assertCount(1, $stored);
        $this->assertSame($this->projectA->id, $stored->first()->project_id);
        app(CurrentTenant::class)->set(null);
    }

    /**
     * The regression guard for the whole split: TimesheetController::store()
     * (the browser grid) must keep replacing a day wholesale, exactly as before —
     * only the MCP tool's mergePartialIntoExisting() path merges.
     */
    public function test_the_browser_path_still_replaces_the_whole_day(): void
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet = Timesheet::create([
            'tenant_id' => $this->tenantA->id, 'employee_id' => $this->staffEmpA->id,
            'week_start' => self::WEEK, 'status' => 'draft',
        ]);
        $tuesday = date('Y-m-d', strtotime(self::WEEK.' +1 day'));
        TimesheetEntry::create([
            'tenant_id' => $this->tenantA->id, 'timesheet_id' => $timesheet->id,
            'entry_date' => $tuesday, 'category_id' => $this->categoryA->id,
            'project_id' => $this->projectA->id, 'percentage' => 100, 'hours' => 8,
        ]);
        app(CurrentTenant::class)->set(null);

        $projectB = Project::create(['tenant_id' => $this->tenantA->id, 'code' => 'IGM', 'name' => 'iGuaman', 'is_active' => true]);

        $this->actingAs($this->staffA)->withSession(['current_tenant' => $this->tenantA->id]);
        $response = $this->post('/app/timesheets', [
            'week_start' => self::WEEK,
            'entries' => [[
                'entry_date' => $tuesday, 'category_id' => $this->categoryA->id,
                'project_id' => $projectB->id, 'percentage' => 50,
            ]],
        ]);
        $response->assertSessionHasNoErrors();

        app(CurrentTenant::class)->set($this->tenantA);
        $timesheet->refresh();
        $stored = $timesheet->entries()->whereDate('entry_date', $tuesday)->whereNull('source')->get();
        // The whole grid replaces the week — the old projectA row is gone, only
        // the newly-posted projectB row remains.
        $this->assertCount(1, $stored, 'the browser grid replaces the day, it does not merge into it');
        $this->assertSame($projectB->id, $stored->first()->project_id);
        $this->assertEquals(50.0, (float) $stored->first()->percentage);
        app(CurrentTenant::class)->set(null);
    }

    private function childOf(WorkItem $parent, string $status = 'todo'): WorkItem
    {
        app(CurrentTenant::class)->set($this->tenantA);
        $child = $parent->children()->create(['tenant_id' => $parent->tenant_id, 'employee_id' => $parent->employee_id, 'title' => 'Sub', 'type' => 'task', 'priority' => 'low', 'status' => $status, 'progress' => 0]);
        app(CurrentTenant::class)->set(null);

        return $child;
    }

    public function test_create_card_with_a_parent_makes_a_subtask_on_the_parents_board(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);
        $parent = $this->card();

        $preview = $this->callTool(CreateCardTool::class, [
            'title' => 'Sub', 'priority' => 'low', 'parent_id' => $parent->id, 'due_at' => '2026-07-01',
        ], $headers);
        $this->assertFalse($this->toolIsError($preview), $preview->getContent());
        $confirmed = $this->confirm($this->toolData($preview)['confirm_token'], $headers);

        app(CurrentTenant::class)->set($this->tenantA);
        $child = WorkItem::withoutGlobalScope(ParentOnly::class)->find($this->toolData($confirmed)['card']['id']);
        $this->assertSame($parent->id, $child->parent_id);
        $this->assertSame('todo', $child->status);
        $this->assertSame($parent->type, $child->type);
        app(CurrentTenant::class)->set(null);
    }

    public function test_create_card_refuses_a_subtask_under_a_subtask(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);
        $child = $this->childOf($this->card());

        $preview = $this->callTool(CreateCardTool::class, ['title' => 'Grandchild', 'priority' => 'low', 'parent_id' => $child->id], $headers);

        $this->assertTrue($this->toolIsError($preview));
    }

    public function test_move_card_refuses_a_move_to_done_with_an_open_subtask(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);
        $parent = $this->card();
        $this->childOf($parent);

        $preview = $this->callTool(MoveCardTool::class, ['work_item_id' => $parent->id, 'status' => 'done'], $headers);

        $this->assertTrue($this->toolIsError($preview));
        $this->assertStringContainsString('Still open: Sub.', $preview->json('result.content.0.text'));
    }

    public function test_move_card_ticks_a_subtask_done(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);
        $child = $this->childOf($this->card());

        $preview = $this->callTool(MoveCardTool::class, ['work_item_id' => $child->id, 'status' => 'done'], $headers);
        $this->assertFalse($this->toolIsError($preview), $preview->getContent());
        $this->confirm($this->toolData($preview)['confirm_token'], $headers);

        $this->assertSame('done', WorkItem::withoutGlobalScope(ParentOnly::class)->withoutGlobalScope('tenant')->find($child->id)->status);

        $preview = $this->callTool(MoveCardTool::class, ['work_item_id' => $child->id, 'status' => 'prog'], $headers);
        $this->assertTrue($this->toolIsError($preview));
    }

    public function test_archive_card_refuses_a_subtask(): void
    {
        $headers = $this->bearer($this->staffA, $this->tenantA, ['board:write']);
        $child = $this->childOf($this->card(), 'done');

        $preview = $this->callTool(ArchiveCardTool::class, ['work_item_id' => $child->id], $headers);

        $this->assertTrue($this->toolIsError($preview));
    }
}
