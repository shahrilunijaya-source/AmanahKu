<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Memo;
use App\Models\MemoAttachment;
use App\Models\MemoRead;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * HR memos: sent to every staff member inside the app instead of by email, with attached
 * documents, and optionally stamped as read. The rules worth guarding are the ones that make
 * a stamp count as proof: it belongs to the exact version that was read, and neither editing
 * nor deleting a memo ever removes it.
 */
class MemoTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private int $seq = 0;

    private Employee $hr;

    private Employee $ali;

    private Employee $siti;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);

        $this->hr = $this->member('Aina', 'hr');
        $this->ali = $this->member('Ali');
        $this->siti = $this->member('Siti');
    }

    private function member(string $name, string $role = 'employee', ?Tenant $tenant = null): Employee
    {
        $tenant ??= $this->tenant;
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $tenant->id, 'user_id' => $user->id,
            'name' => $name, 'status' => 'active', 'workload' => 'green',
        ]);
    }

    private function as(Employee $e): self
    {
        return $this->actingAs($e->user)->withSession(['current_tenant' => $e->tenant_id]);
    }

    /** @param array<string, mixed> $over */
    private function memo(array $over = []): Memo
    {
        return Memo::create($over + [
            'tenant_id' => $this->tenant->id, 'employee_id' => $this->hr->id,
            'title' => 'Memo Cuti 2027', 'body' => 'Sila rujuk lampiran.', 'needs_stamp' => true,
        ]);
    }

    private function attach(Memo $memo, string $name = 'Cuti.pdf'): MemoAttachment
    {
        Storage::disk('local')->put('memo-files/'.$name, 'pdf');

        return $memo->attachments()->create([
            'tenant_id' => $memo->tenant_id, 'path' => 'memo-files/'.$name, 'name' => $name,
            'mime' => 'application/pdf', 'size' => 3,
        ]);
    }

    private function stamp(Employee $e, Memo $memo): void
    {
        $this->as($e)->post("/app/memos/{$memo->id}/stamp", ['version' => $memo->fresh()->version])->assertRedirect();
    }

    // ── Sending ───────────────────────────────────────────────────────

    public function test_hr_sends_a_memo_with_a_document_to_everyone_without_email(): void
    {
        Mail::fake();
        Notification::fake();

        $this->as($this->hr)->post('/app/memos', [
            'title' => 'Memo Makluman Cuti 2027',
            'body' => 'Sila rujuk lampiran.',
            'needs_stamp' => '1',
            'files' => [UploadedFile::fake()->create('Senarai Cuti.pdf', 100, 'application/pdf')],
        ])->assertRedirect('/app/memos')->assertSessionHas('ok');

        $memo = Memo::with('attachments')->sole();
        $this->assertTrue($memo->needs_stamp);
        $this->assertSame($this->hr->id, $memo->employee_id);
        $this->assertSame('Senarai Cuti.pdf', $memo->attachments->sole()->name);
        Storage::disk('local')->assertExists($memo->attachments->sole()->path);

        $this->assertEqualsCanonicalizing(
            [$this->ali->user_id, $this->siti->user_id],
            AppNotification::pluck('user_id')->all(),
        );
        $this->assertSame(route('memos.show', $memo), AppNotification::first()->url);
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        $this->assertTrue(AuditLog::where('action', 'memo.created')->exists());
    }

    public function test_only_hr_and_management_can_write_or_manage_memos(): void
    {
        $memo = $this->memo();
        $manager = $this->member('Manager', 'manager');

        foreach ([$this->ali, $manager] as $person) {
            $this->as($person)->post('/app/memos', ['title' => 'X', 'body' => 'Y'])->assertForbidden();
            $this->as($person)->get('/app/memos/new')->assertForbidden();
            $this->as($person)->get("/app/memos/{$memo->id}/edit")->assertForbidden();
            $this->as($person)->post("/app/memos/{$memo->id}", ['title' => 'X', 'body' => 'Y'])->assertForbidden();
            $this->as($person)->post("/app/memos/{$memo->id}/remind")->assertForbidden();
            $this->as($person)->post("/app/memos/{$memo->id}/delete")->assertForbidden();
        }

        $this->assertSame('Memo Cuti 2027', $memo->fresh()->title);
        $this->as($this->member('Director', 'director'))->get('/app/memos/new')->assertOk();
    }

    public function test_a_memo_needs_a_subject_and_either_text_or_a_document(): void
    {
        $this->as($this->hr)->post('/app/memos', ['title' => '', 'body' => 'Y'])->assertSessionHasErrors('title');
        $this->as($this->hr)->post('/app/memos', ['title' => 'X', 'body' => ''])->assertSessionHasErrors('body');
        $this->assertSame(0, Memo::count());

        $this->as($this->hr)->post('/app/memos', [
            'title' => 'X', 'files' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, Memo::count());
    }

    public function test_wrong_type_oversized_and_too_many_files_are_refused(): void
    {
        $send = fn (array $files) => $this->as($this->hr)->post('/app/memos', ['title' => 'X', 'body' => 'Y', 'files' => $files]);

        $send([UploadedFile::fake()->create('a.zip', 10, 'application/zip')])->assertSessionHasErrors('files.0');
        $send([UploadedFile::fake()->create('a.pdf', 8193, 'application/pdf')])->assertSessionHasErrors('files.0');
        $send(array_fill(0, Memo::MAX_FILES + 1, UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')))->assertSessionHasErrors('files');

        $this->assertSame(0, Memo::count());
        $this->assertSame(0, AppNotification::count());
    }

    // ── Reading and stamping ──────────────────────────────────────────

    public function test_opening_a_plain_memo_counts_as_read(): void
    {
        $memo = $this->memo(['needs_stamp' => false]);
        $this->assertSame([$memo->id], Memo::waitingFor($this->ali)->pluck('id')->all());

        $this->as($this->ali)->get("/app/memos/{$memo->id}")->assertOk()->assertSee('Sila rujuk lampiran.');

        $this->assertSame(0, Memo::waitingFor($this->ali)->count());
        $this->assertTrue($memo->fresh()->isDoneBy($this->ali));
        $this->assertSame(1, Memo::waitingFor($this->siti)->count());
    }

    public function test_a_memo_that_needs_a_stamp_waits_until_it_is_stamped(): void
    {
        $memo = $this->memo();

        $this->as($this->ali)->get("/app/memos/{$memo->id}")->assertOk();
        $this->assertFalse($memo->fresh()->isDoneBy($this->ali));
        $this->assertSame(1, Memo::waitingFor($this->ali)->count());

        $this->stamp($this->ali, $memo);
        $this->assertTrue($memo->fresh()->isDoneBy($this->ali));
        $this->assertSame(0, Memo::waitingFor($this->ali)->count());
    }

    public function test_stamping_twice_keeps_the_first_time(): void
    {
        $memo = $this->memo();
        $this->travelTo('2026-12-23 09:00:00');
        $this->stamp($this->ali, $memo);
        $this->travelTo('2026-12-24 15:00:00');
        $this->stamp($this->ali, $memo);

        $this->assertSame('2026-12-23 09:00:00', MemoRead::sole()->stamped_at->toDateTimeString());
    }

    public function test_a_stamp_from_a_page_opened_before_an_edit_is_refused(): void
    {
        $memo = $this->memo();
        $this->as($this->hr)->post("/app/memos/{$memo->id}", ['title' => $memo->title, 'body' => 'Tarikh baharu.', 'needs_stamp' => '1']);

        $this->as($this->ali)->post("/app/memos/{$memo->id}/stamp", ['version' => 1])
            ->assertRedirect(route('memos.show', $memo))->assertSessionHasErrors('version');

        $this->assertFalse($memo->fresh()->isDoneBy($this->ali));
    }

    public function test_a_memo_without_a_stamp_box_cannot_be_stamped(): void
    {
        $memo = $this->memo(['needs_stamp' => false]);

        $this->as($this->ali)->post("/app/memos/{$memo->id}/stamp", ['version' => 1])->assertNotFound();
    }

    // ── Editing, deleting, reminding ──────────────────────────────────

    public function test_editing_a_stamped_memo_asks_for_a_new_stamp_and_keeps_the_old_one(): void
    {
        $memo = $this->memo();
        $this->stamp($this->ali, $memo);

        $this->as($this->hr)->post("/app/memos/{$memo->id}", [
            'title' => $memo->title, 'body' => 'Tarikh baharu.', 'needs_stamp' => '1',
        ])->assertRedirect(route('memos.show', $memo));

        $memo->refresh();
        $this->assertSame(2, $memo->version);
        $this->assertFalse($memo->isDoneBy($this->ali));
        $this->assertSame(1, Memo::waitingFor($this->ali)->count());
        $this->assertNotNull(MemoRead::where('version', 1)->where('employee_id', $this->ali->id)->sole()->stamped_at);

        // Only the person whose stamp no longer counts is told; Siti still has the first bell.
        $this->assertSame([$this->ali->user_id], AppNotification::pluck('user_id')->all());

        // The wording Ali stamped stays on record.
        $this->assertStringContainsString('Sila rujuk lampiran.', AuditLog::where('action', 'memo.body')->sole()->old_value);
    }

    public function test_saving_without_changing_anything_keeps_the_stamps(): void
    {
        $memo = $this->memo();
        $this->stamp($this->ali, $memo);

        $this->as($this->hr)->post("/app/memos/{$memo->id}", ['title' => $memo->title, 'body' => $memo->body, 'needs_stamp' => '1']);

        $this->assertTrue($memo->fresh()->isDoneBy($this->ali));
        $this->assertSame(0, AppNotification::count());
    }

    public function test_swapping_a_document_also_asks_for_a_new_stamp_and_keeps_the_old_file(): void
    {
        $memo = $this->memo();
        $old = $this->attach($memo);
        $this->stamp($this->ali, $memo);

        $this->as($this->hr)->post("/app/memos/{$memo->id}", [
            'title' => $memo->title, 'body' => $memo->body, 'needs_stamp' => '1',
            'remove_files' => [$old->id],
            'files' => [UploadedFile::fake()->create('Baharu.pdf', 10, 'application/pdf')],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Baharu.pdf'], $memo->fresh()->attachments->pluck('name')->all());
        $this->assertFalse($memo->fresh()->isDoneBy($this->ali));
        Storage::disk('local')->assertExists($old->path);
        $this->as($this->ali)->get("/app/memos/files/{$old->id}")->assertNotFound();
    }

    public function test_an_edit_cannot_leave_a_memo_empty_or_over_the_file_limit(): void
    {
        $memo = $this->memo(['body' => null]);
        $only = $this->attach($memo);
        $this->as($this->hr)->post("/app/memos/{$memo->id}", ['title' => 'X', 'body' => '', 'remove_files' => [$only->id]])
            ->assertSessionHasErrors('body');

        $this->as($this->hr)->post("/app/memos/{$memo->id}", [
            'title' => 'X',
            'files' => array_fill(0, Memo::MAX_FILES, UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')),
        ])->assertSessionHasErrors('files');

        $this->assertSame(1, $memo->attachments()->count());
    }

    public function test_asking_for_a_stamp_later_tells_everyone_who_still_has_to(): void
    {
        $memo = $this->memo(['needs_stamp' => false]);
        $this->as($this->ali)->get("/app/memos/{$memo->id}");

        $this->as($this->hr)->post("/app/memos/{$memo->id}", ['title' => $memo->title, 'body' => $memo->body, 'needs_stamp' => '1']);

        $this->assertSame(1, Memo::waitingFor($this->ali)->count());
        $this->assertEqualsCanonicalizing([$this->ali->user_id, $this->siti->user_id], AppNotification::pluck('user_id')->all());
    }

    public function test_deleting_hides_the_memo_but_keeps_the_proof(): void
    {
        $memo = $this->memo();
        $file = $this->attach($memo);
        $this->stamp($this->ali, $memo);

        $this->as($this->hr)->post("/app/memos/{$memo->id}/delete")->assertRedirect('/app/memos');

        $this->as($this->ali)->get("/app/memos/{$memo->id}")->assertNotFound();
        $this->as($this->ali)->get("/app/memos/files/{$file->id}")->assertNotFound();
        $this->as($this->ali)->get('/app/memos')->assertOk()->assertDontSee('Memo Cuti 2027');
        $this->assertSame(0, Memo::waitingFor($this->siti)->count());

        $this->assertNotNull(Memo::withTrashed()->find($memo->id));
        $this->assertNotNull(MemoRead::sole()->stamped_at);
        Storage::disk('local')->assertExists($file->path);
    }

    public function test_the_bell_never_leads_to_a_deleted_memo(): void
    {
        $memo = $this->memo();
        $this->as($this->hr)->post("/app/memos/{$memo->id}/remind");
        AppNotification::where('user_id', $this->ali->user_id)->update(['read_at' => now()->subHour()]);

        $this->as($this->hr)->post("/app/memos/{$memo->id}/delete");

        $this->assertSame([route('app.screen', 'memos')], AppNotification::pluck('url')->unique()->values()->all());
        $this->assertSame(0, AppNotification::whereNull('read_at')->count());
    }

    public function test_the_bell_is_found_whatever_address_the_app_was_opened_on(): void
    {
        $memo = $this->memo();
        $this->as($this->hr)->post("/app/memos/{$memo->id}/remind");
        AppNotification::query()->update(['url' => "http://another-address.test/app/memos/{$memo->id}"]);
        $other = AppNotification::where('user_id', $this->ali->user_id)->first()->replicate(['dedupe_key']);
        $other->fill(['url' => "http://another-address.test/app/memos/{$memo->id}1"])->save();

        $this->as($this->ali)->get("/app/memos/{$memo->id}")->assertOk();

        $this->assertSame([$other->id], AppNotification::where('user_id', $this->ali->user_id)->whereNull('read_at')->pluck('id')->all());
    }

    public function test_a_reminder_goes_only_to_people_still_waiting_and_once_a_day(): void
    {
        $memo = $this->memo();
        $this->stamp($this->ali, $memo);

        $this->as($this->hr)->post("/app/memos/{$memo->id}/remind")->assertRedirect();
        $this->as($this->hr)->post("/app/memos/{$memo->id}/remind")->assertRedirect();
        $this->assertSame([$this->siti->user_id], AppNotification::pluck('user_id')->all());

        $this->travel(1)->days();
        $this->as($this->hr)->post("/app/memos/{$memo->id}/remind");
        $this->assertSame(2, AppNotification::count());
    }

    // ── Who it is for ─────────────────────────────────────────────────

    public function test_the_count_ignores_people_who_left_have_no_login_or_wrote_it(): void
    {
        $memo = $this->memo();
        $left = $this->member('Left');
        $this->stamp($left, $memo);
        $left->update(['archived_at' => now()]);
        Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'No Login', 'status' => 'active', 'workload' => 'green']);

        $names = $memo->recipientsFrom(Memo::roster())->pluck('name')->all();

        $this->assertEqualsCanonicalizing(['Ali', 'Siti'], $names);
        $this->assertSame(0, Memo::waitingFor($this->hr)->count());
    }

    public function test_a_new_joiner_owes_only_the_older_memos_that_need_a_stamp(): void
    {
        $policy = $this->memo(['title' => 'Polisi']);
        $plain = $this->memo(['title' => 'Makluman', 'needs_stamp' => false]);
        $this->travel(5)->days();
        $new = $this->member('New');

        $this->assertSame(['Polisi'], Memo::waitingFor($new)->pluck('title')->all());
        $this->assertTrue($policy->isFor($new));
        $this->assertFalse($plain->isFor($new));
        $this->as($new)->get("/app/memos/{$plain->id}")->assertOk();
    }

    public function test_another_company_cannot_reach_a_memo_or_its_file(): void
    {
        $memo = $this->memo();
        $file = $this->attach($memo);
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $outsider = $this->member('Outsider', 'hr', $other);

        $this->as($outsider)->get("/app/memos/{$memo->id}")->assertNotFound();
        $this->as($outsider)->get("/app/memos/files/{$file->id}")->assertNotFound();
        $this->as($outsider)->post("/app/memos/{$memo->id}/delete")->assertNotFound();
        $this->assertNotNull(Memo::withoutGlobalScopes()->find($memo->id));
    }

    // ── Where it shows up ─────────────────────────────────────────────

    public function test_staff_open_the_document_in_the_browser(): void
    {
        $file = $this->attach($this->memo());

        $this->as($this->ali)->get("/app/memos/files/{$file->id}")->assertOk()
            ->assertHeader('content-disposition', 'inline; filename=Cuti.pdf');
    }

    public function test_hr_sees_who_has_stamped_and_staff_do_not(): void
    {
        $memo = $this->memo();
        $this->stamp($this->ali, $memo);

        $this->as($this->hr)->get("/app/memos/{$memo->id}")->assertOk()->assertSee('data-memo-slip', false)->assertSee('Siti');
        $this->as($this->ali)->get("/app/memos/{$memo->id}")->assertOk()->assertDontSee('data-memo-slip', false)->assertDontSee('Siti');
    }

    public function test_the_menu_dot_and_notice_board_show_a_waiting_memo_until_it_is_stamped(): void
    {
        $memo = $this->memo();
        $this->travelTo(now()->startOfMonth()->addDays(9));

        $this->as($this->ali)->get('/app/dash')->assertOk()->assertSee('data-memo-peek', false)->assertSee('uj-nav-wait');

        $this->stamp($this->ali, $memo);
        $this->as($this->ali)->get('/app/dash')->assertOk()
            ->assertDontSee('data-memo-peek', false)->assertDontSee('uj-nav-wait')->assertSee('Memo Cuti 2027');
    }

    public function test_plain_dashboards_list_the_memo_without_the_paper(): void
    {
        $this->memo();
        $this->as($this->ali)->postJson('/app/dashboard/prefs', ['plain' => true])->assertOk();

        $this->as($this->ali)->get('/app/dash')->assertOk()
            ->assertDontSee('data-memo-peek', false)->assertSee('Memo Cuti 2027');
    }

    public function test_opening_a_memo_clears_its_bell(): void
    {
        $this->as($this->hr)->post('/app/memos', ['title' => 'X', 'body' => 'Y']);
        $this->as($this->ali)->get('/app/memos/'.Memo::sole()->id);

        $this->assertNotNull(AppNotification::where('user_id', $this->ali->user_id)->sole()->read_at);
        $this->assertNull(AppNotification::where('user_id', $this->siti->user_id)->sole()->read_at);
    }
}
