<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeCertificate;
use App\Models\EmployeeDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ProfileCompletion;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Peti Dokumen as one folder per staff member (SPEC-20261229-staff-folder): who sees which
 * file, who may delete it, and the folder on the profile. One test per rule and role.
 */
class StaffDocumentFolderTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Employee $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
        $this->staff = $this->emp('Nurul Demo', 'employee');
    }

    private function emp(string $name, ?string $role = null, array $attrs = [], ?Tenant $tenant = null): Employee
    {
        $tenant ??= $this->tenant;
        $userId = null;
        if ($role !== null) {
            $user = User::create(['name' => $name, 'email' => str($name)->slug().'@example.com', 'password' => Hash::make('password')]);
            $user->tenants()->attach($tenant->id, ['role' => $role]);
            $userId = $user->id;
        }

        return Employee::withoutGlobalScopes()->create(array_merge([
            'tenant_id' => $tenant->id, 'user_id' => $userId, 'name' => $name,
            'status' => 'active', 'workload' => 'green', 'joined_at' => '2025-01-06',
        ], $attrs));
    }

    private function as(Employee $employee): self
    {
        $this->actingAs(User::findOrFail($employee->user_id))->withSession(['current_tenant' => $employee->tenant_id]);

        return $this;
    }

    /** A stored file; no visibility given = a row as old code (or the backfill) leaves it. */
    private function doc(Employee $owner, string $title, ?Employee $uploader = null, array $attrs = []): EmployeeDocument
    {
        $path = UploadedFile::fake()->create($title.'.pdf', 16, 'application/pdf')->store('employee-documents', 'local');

        return EmployeeDocument::withoutGlobalScopes()->create(array_merge([
            'tenant_id' => $owner->tenant_id, 'employee_id' => $owner->id, 'title' => $title, 'category' => 'Other',
            'file_path' => $path, 'original_name' => $title.'.pdf', 'mime' => 'application/pdf', 'size' => 16384,
            'uploaded_by_employee_id' => $uploader?->id,
        ], $attrs))->fresh();
    }

    private function hrOnlyDoc(string $title = 'Salinan IC rahsia'): EmployeeDocument
    {
        return $this->doc($this->staff, $title, $this->emp('Uploader HR', 'hr'), ['visibility' => 'hr', 'doc_type' => 'id', 'category' => 'ID']);
    }

    // ── Rule 1: defaults ───────────────────────────────────────────

    public function test_existing_files_stay_visible_to_staff(): void
    {
        $old = $this->doc($this->staff, 'Kontrak lama', $this->emp('Old HR', 'hr'));
        $this->assertSame('staff', $old->visibility);
        $this->as($this->staff)->get('/app/documents')->assertOk()->assertSee('Kontrak lama');
    }

    public function test_hr_uploads_several_files_hr_only_by_default(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        $this->as($hr)->post('/app/documents', [
            'employee_id' => $this->staff->id,
            'files' => [UploadedFile::fake()->create('Surat tawaran.pdf', 64, 'application/pdf'), UploadedFile::fake()->create('IC depan.jpg', 64, 'image/jpeg')],
            'types' => ['contract', 'id'],
        ])->assertRedirect();

        $docs = EmployeeDocument::orderBy('id')->get();
        $this->assertCount(2, $docs);
        $this->assertSame(['hr', 'hr'], $docs->pluck('visibility')->all());
        $this->assertSame(['contract', 'id'], $docs->pluck('doc_type')->all());
        $this->assertSame(['Contract', 'ID'], $docs->pluck('category')->all(), 'old category still written for old code');
        $this->assertSame(['Surat tawaran', 'IC depan'], $docs->pluck('title')->all());
        $this->assertSame(2, AuditLog::where('action', 'Uploaded document')->count());
    }

    public function test_hr_can_upload_a_file_staff_can_see(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        $this->as($hr)->post('/app/documents', [
            'employee_id' => $this->staff->id, 'files' => [UploadedFile::fake()->create('Kontrak.pdf', 64, 'application/pdf')],
            'types' => ['contract'], 'visibility' => ['staff'],
        ])->assertRedirect();
        $this->assertSame('staff', EmployeeDocument::firstOrFail()->visibility);
    }

    public function test_staff_upload_is_visible_to_them_whatever_they_send(): void
    {
        $colleague = $this->emp('Colleague');
        $this->as($this->staff)->post('/app/documents', [
            'employee_id' => $colleague->id, 'files' => [UploadedFile::fake()->create('Lesen.jpg', 64, 'image/jpeg')],
            'types' => ['id'], 'visibility' => ['hr'],
        ])->assertRedirect();

        $doc = EmployeeDocument::firstOrFail();
        $this->assertSame($this->staff->id, $doc->employee_id);
        $this->assertSame('staff', $doc->visibility);
        $this->as($this->staff)->get('/app/documents')->assertSee('Lesen');
    }

    public function test_legacy_single_file_form_still_works(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        $this->as($hr)->post('/app/documents', [
            'title' => 'Ijazah', 'category' => 'Certificate', 'employee_id' => $this->staff->id,
            'file' => UploadedFile::fake()->create('ijazah.pdf', 64, 'application/pdf'),
        ])->assertRedirect();
        $doc = EmployeeDocument::firstOrFail();
        $this->assertSame(['Ijazah', 'certificate', 'Certificate'], [$doc->title, $doc->typeKey(), $doc->category]);
    }

    // ── Rule 2: staff never see an HR-only file ─────────────────────

    public function test_staff_list_hides_hr_only_file_name_and_count(): void
    {
        $this->hrOnlyDoc();
        $this->doc($this->staff, 'Buku panduan', null, ['category' => 'Other']);

        $this->as($this->staff)->get('/app/documents')->assertOk()
            ->assertDontSee('Salinan IC rahsia')->assertSee('Buku panduan')
            ->assertSee('data-folder-count="1"', false);
    }

    public function test_staff_cannot_download_hr_only_file_by_guessing_the_url(): void
    {
        $doc = $this->hrOnlyDoc();
        $this->as($this->staff)->get("/app/documents/{$doc->id}/download")->assertNotFound();
        $shared = $this->doc($this->staff, 'Kongsi', null);
        $this->as($this->staff)->get("/app/documents/{$shared->id}/download")->assertOk();
    }

    public function test_staff_profile_has_no_documents_tab_and_picker_hides_hr_only(): void
    {
        $doc = $this->hrOnlyDoc();
        $this->doc($this->staff, 'Sijil kongsi', null);
        EmployeeCertificate::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'name' => 'Cert A', 'document_id' => $doc->id]);

        $this->as($this->staff)->get('/app/profile')->assertOk()
            ->assertDontSee('data-section="attachment"', false)
            ->assertDontSee('Salinan IC rahsia')
            ->assertSee('Sijil kongsi');
    }

    public function test_staff_cannot_attach_an_hr_only_file_to_an_experience_record(): void
    {
        $doc = $this->hrOnlyDoc();
        $this->as($this->staff)->post("/app/employees/{$this->staff->id}/experience/certificate", ['name' => 'X', 'document_id' => $doc->id])
            ->assertSessionHasErrors('document_id');
    }

    public function test_staff_editing_a_record_keeps_its_hr_only_attachment(): void
    {
        $doc = $this->hrOnlyDoc();
        $cert = EmployeeCertificate::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'name' => 'Cert A', 'document_id' => $doc->id]);
        $this->as($this->staff)->post("/app/experience/certificate/{$cert->id}", ['name' => 'Cert B', 'document_id' => ''])->assertRedirect();
        $this->assertSame([$doc->id, 'Cert B'], [$cert->fresh()->document_id, $cert->fresh()->name]);
    }

    public function test_welcome_wizard_certificate_list_hides_hr_only(): void
    {
        $this->doc($this->staff, 'Sijil rahsia', $this->emp('HR Two', 'hr'), ['category' => 'Certificate', 'doc_type' => 'certificate', 'visibility' => 'hr']);
        $this->as($this->staff)->get('/app/welcome')->assertOk()->assertDontSee('Sijil rahsia');
    }

    public function test_profile_completion_does_not_count_an_hr_only_certificate(): void
    {
        $this->doc($this->staff, 'Sijil rahsia', $this->emp('HR Three', 'hr'), ['category' => 'Certificate', 'doc_type' => 'certificate', 'visibility' => 'hr']);
        $this->assertContains('certs', app(ProfileCompletion::class)->missing($this->staff->fresh()));
    }

    public function test_staff_never_deletes_a_file_hr_uploaded(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        $existing = $this->doc($this->staff, 'Kontrak lama', $hr); // staff-visible, uploaded by HR before this change
        $this->as($this->staff)->post("/app/documents/{$existing->id}/delete")->assertForbidden();
        $this->assertModelExists($existing);
        $this->as($this->staff)->get('/app/documents')->assertSee('Kontrak lama')
            ->assertDontSee(route('documents.destroy', $existing), false);

        $noUploader = $this->doc($this->staff, 'Tiada pemuat naik', null);
        $this->as($this->staff)->post("/app/documents/{$noUploader->id}/delete")->assertForbidden();
        $hrOnly = $this->hrOnlyDoc();
        $this->as($this->staff)->post("/app/documents/{$hrOnly->id}/delete")->assertNotFound();
    }

    public function test_staff_deletes_own_upload(): void
    {
        $mine = $this->doc($this->staff, 'Lesen saya', $this->staff);
        $this->as($this->staff)->post("/app/documents/{$mine->id}/delete")->assertRedirect();
        $this->assertModelMissing($mine);
        $this->assertSame(1, AuditLog::where('action', 'Deleted document')->count());
    }

    public function test_staff_cannot_change_visibility_or_type(): void
    {
        $mine = $this->doc($this->staff, 'Lesen saya', $this->staff);
        $this->as($this->staff)->post("/app/documents/{$mine->id}/update", ['visibility' => 'hr'])->assertForbidden();
        $this->assertSame('staff', $mine->fresh()->visibility);
    }

    // ── Rule 3: HR and management see and manage all ────────────────

    public function test_hr_changes_visibility_and_type_and_it_is_audited(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        $doc = $this->doc($this->staff, 'Kontrak Zeta', $hr);
        $this->as($this->staff)->get('/app/documents')->assertSee('Kontrak Zeta');
        $this->as($hr)->post("/app/documents/{$doc->id}/update", ['visibility' => 'hr', 'doc_type' => 'official'])->assertRedirect();
        $doc->refresh();
        $this->assertSame(['hr', 'official', 'Other'], [$doc->visibility, $doc->doc_type, $doc->category]);
        $this->assertSame(1, AuditLog::where('action', 'Changed document visibility')->count());
        $this->as($this->staff)->get('/app/documents')->assertDontSee('Kontrak Zeta');
    }

    public function test_a_staff_own_upload_cannot_be_made_hr_only(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        $mine = $this->doc($this->staff, 'Lesen saya', $this->staff);
        $this->as($hr)->post("/app/documents/{$mine->id}/update", ['visibility' => 'hr'])->assertSessionHasErrors('visibility');
        $this->assertSame('staff', $mine->fresh()->visibility);
    }

    public function test_hr_download_of_hr_only_file_is_audited(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        $doc = $this->hrOnlyDoc();
        $this->as($hr)->get("/app/documents/{$doc->id}/download")->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'Downloaded HR-only document')->count());
    }

    /** A title written while a file is visible to staff would stay readable after it turns HR-only, so none is ever written. */
    public function test_audit_log_names_person_and_file_id_never_the_title(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        // Uploaded as staff-visible, then made HR-only, retyped, downloaded and deleted.
        $this->as($hr)->post('/app/documents', ['employee_id' => $this->staff->id, 'visibility' => ['staff'], 'files' => [UploadedFile::fake()->create('Laporan disiplin.pdf', 16, 'application/pdf')]])->assertRedirect();
        $doc = EmployeeDocument::firstOrFail();
        $this->assertSame('staff', $doc->visibility);
        $this->as($hr)->post("/app/documents/{$doc->id}/update", ['visibility' => 'hr', 'doc_type' => 'official'])->assertRedirect();
        $this->as($hr)->get("/app/documents/{$doc->id}/download")->assertOk();
        $this->as($hr)->post("/app/documents/{$doc->id}/delete")->assertRedirect();
        // Staff's own upload and a Welcome wizard certificate.
        $this->as($this->staff)->post('/app/documents', ['employee_id' => $this->staff->id, 'files' => [UploadedFile::fake()->create('Lesen memandu.pdf', 16, 'application/pdf')]])->assertRedirect();
        $this->as($this->staff)->post('/app/welcome/certificate', ['title' => 'Sijil peribadi', 'file' => UploadedFile::fake()->create('sijil.pdf', 16, 'application/pdf')])->assertRedirect();

        $rows = AuditLog::whereIn('action', ['Uploaded document', 'Changed document visibility', 'Changed document type', 'Downloaded HR-only document', 'Deleted document', 'Uploaded certificate'])->get();
        $this->assertSame(['Uploaded document', 'Changed document visibility', 'Changed document type', 'Downloaded HR-only document', 'Deleted document', 'Uploaded document', 'Uploaded certificate'], $rows->pluck('action')->all());
        $targets = $rows->pluck('target')->implode("\n");
        foreach (['Laporan disiplin', 'Lesen memandu', 'Sijil peribadi'] as $title) {
            $this->assertStringNotContainsString($title, $targets);
        }
        $this->assertStringStartsWith('Nurul Demo · file #'.$doc->id, $rows->first()->target);
        $this->assertSame(7, substr_count($targets, 'Nurul Demo · file #'));

        // Audit Logs are HR and management only now (AuditLogRolesTest), so HR is the reader.
        $this->as($hr)->get('/app/audit')->assertOk()->assertDontSee('Laporan disiplin')->assertDontSee('Lesen memandu')->assertDontSee('Sijil peribadi');
        $manager = $this->emp('Faizal Manager', 'manager');
        $this->staff->update(['reports_to_id' => $manager->id]);
        $this->as($manager)->get('/app/audit')->assertForbidden();
    }

    /** @return array<string, array{string}> */
    public static function privilegedRoles(): array
    {
        return ['hr' => ['hr'], 'management' => ['management'], 'director' => ['director']];
    }

    #[DataProvider('privilegedRoles')]
    public function test_privileged_role_sees_folder_list_and_hr_only_file(string $role): void
    {
        $me = $this->emp('Boss '.$role, $role);
        $doc = $this->hrOnlyDoc();
        $this->as($me)->get('/app/documents')->assertOk()->assertSee('Nurul Demo')->assertSee('data-folder-list', false);
        $this->as($me)->get("/app/documents?staff={$this->staff->id}")->assertOk()->assertSee('Salinan IC rahsia');
        $this->as($me)->get("/app/profile?emp={$this->staff->id}")->assertOk()
            ->assertSee('data-section="attachment"', false)->assertSee('Salinan IC rahsia');
        $this->as($me)->post("/app/documents/{$doc->id}/delete")->assertRedirect();
        $this->assertModelMissing($doc);
    }

    // ── Managers get no new access ──────────────────────────────────

    public function test_manager_cannot_open_a_report_folder(): void
    {
        $manager = $this->emp('Faizal Manager', 'manager');
        $this->staff->update(['reports_to_id' => $manager->id]);
        $shared = $this->doc($this->staff, 'Kontrak kongsi', null);

        $this->as($manager)->get("/app/documents?staff={$this->staff->id}")->assertOk()
            ->assertSee('data-no-permission', false)->assertDontSee('Kontrak kongsi');
        $this->as($manager)->get("/app/documents/{$shared->id}/download")->assertForbidden();
        $this->as($manager)->post("/app/documents/{$shared->id}/delete")->assertForbidden();
        $this->as($manager)->get("/app/profile?emp={$this->staff->id}")->assertOk()->assertDontSee('data-section="attachment"', false);
        $this->as($manager)->get('/app/documents')->assertOk()->assertDontSee('data-folder-list', false);
    }

    // ── Rule 4: resigned staff ──────────────────────────────────────

    public function test_hr_uploads_into_a_resigned_persons_folder(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        $gone = $this->emp('Hafiz Resigned', null, ['status' => 'resigned']);
        $this->as($hr)->get('/app/documents')->assertSee('Hafiz Resigned');
        $this->as($hr)->post('/app/documents', [
            'employee_id' => $gone->id, 'files' => [UploadedFile::fake()->create('Surat letak jawatan.pdf', 64, 'application/pdf')], 'types' => ['official'],
        ])->assertRedirect();
        $this->assertSame($gone->id, EmployeeDocument::firstOrFail()->employee_id);
        $this->as($hr)->get("/app/documents?staff={$gone->id}")->assertOk()->assertSee('Surat letak jawatan');
    }

    // ── Other tenant ────────────────────────────────────────────────

    public function test_hr_of_another_tenant_reaches_nothing(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $outsider = $this->emp('Outsider HR', 'hr', [], $other);
        $doc = $this->hrOnlyDoc();

        $this->as($outsider)->get("/app/documents/{$doc->id}/download")->assertNotFound();
        $this->as($outsider)->post("/app/documents/{$doc->id}/delete")->assertNotFound();
        $this->as($outsider)->post("/app/documents/{$doc->id}/update", ['visibility' => 'staff'])->assertNotFound();
        $this->as($outsider)->post('/app/documents', [
            'employee_id' => $this->staff->id, 'files' => [UploadedFile::fake()->create('x.pdf', 8, 'application/pdf')], 'types' => ['other'],
        ])->assertStatus(422);
        $this->as($outsider)->get("/app/documents?staff={$this->staff->id}")->assertNotFound();
        $this->assertSame('hr', $doc->fresh()->visibility);
    }

    // ── Limits ──────────────────────────────────────────────────────

    public function test_too_big_or_wrong_format_is_refused_per_file_as_json(): void
    {
        $hr = $this->emp('Aisyah HR', 'hr');
        $this->as($hr)->postJson('/app/documents', [
            'employee_id' => $this->staff->id, 'files' => [UploadedFile::fake()->create('big.pdf', 9000, 'application/pdf')], 'types' => ['other'],
        ])->assertStatus(422)->assertJsonValidationErrors('files.0');
        $this->as($hr)->postJson('/app/documents', [
            'employee_id' => $this->staff->id, 'files' => [UploadedFile::fake()->create('list.zip', 10, 'application/zip')], 'types' => ['other'],
        ])->assertStatus(422);
        $this->as($hr)->postJson('/app/documents', [
            'employee_id' => $this->staff->id, 'files' => [UploadedFile::fake()->create('ok.pdf', 10, 'application/pdf')], 'types' => ['medical'],
        ])->assertOk()->assertJson(['saved' => 1]);
        $this->assertSame('medical', EmployeeDocument::firstOrFail()->doc_type);
    }

    public function test_old_category_maps_to_a_new_type(): void
    {
        foreach (['Contract' => 'contract', 'Certificate' => 'certificate', 'ID' => 'id', 'Other' => 'other'] as $category => $type) {
            $this->assertSame($type, $this->doc($this->staff, $category, null, ['category' => $category])->typeKey());
        }
    }
}
