<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Peti Dokumen: one folder per staff member.
 *
 * HR and management (director included) see and manage every folder and every file.
 * Anyone else, managers included, has only their own folder, and in it never a file
 * marked HR-only (not its name, not its count, not its download link: 404). They may
 * delete only what they uploaded themselves.
 */
class DocumentController extends Controller
{
    /** Roles allowed to see and manage every employee's documents. */
    private const PRIVILEGED_ROLES = ['management', 'hr'];

    /** The private disk all documents live on. Never exposed via a public URL. */
    private const DISK = 'local';

    /** Per file. The browser sends files one request each, so PHP's post_max_size (50M) is never the limit. */
    private const MAX_KB = 8192;

    /**
     * Build only the data the documents screen needs.
     *
     * Privileged: the folder list (active and resigned staff with a file count and the
     * newest file date), or one folder when ?staff= is given. Anyone else: their own
     * folder, or a no-permission state when ?staff= names someone else.
     */
    public function screenData(Request $request, ?Employee $employee): array
    {
        $privileged = $this->isPrivileged($request);
        $staffId = $request->integer('staff') ?: null;

        if (! $privileged) {
            $denied = $staffId !== null && $staffId !== $employee?->id;

            return [
                'privileged' => false,
                'denied' => $denied,
                'folder' => $denied ? null : $employee,
                'documents' => $denied || ! $employee ? collect() : $this->folderDocuments($employee, false),
            ];
        }

        if ($staffId !== null) {
            $folder = Employee::with(['department', 'branch'])->findOrFail($staffId); // tenant scope: another tenant's id is a 404

            return ['privileged' => true, 'denied' => false, 'folder' => $folder, 'documents' => $this->folderDocuments($folder, true)];
        }

        $people = Employee::with('department')
            ->withCount('documents')
            ->withMax('documents', 'created_at')
            ->orderBy('name')
            ->get(['id', 'name', 'nickname', 'staff_id', 'department_id', 'status', 'archived_at']);

        return [
            'privileged' => true,
            'denied' => false,
            'folder' => null,
            'active' => $people->filter(fn (Employee $e) => $e->archived_at === null && $e->status !== 'resigned')->values(),
            'resigned' => $people->filter(fn (Employee $e) => $e->archived_at !== null || $e->status === 'resigned')->values(),
        ];
    }

    /**
     * One person's files, newest first, as the viewer may see them.
     *
     * @return Collection<int, EmployeeDocument>
     */
    public function folderDocuments(Employee $owner, bool $privileged): Collection
    {
        return EmployeeDocument::query()
            ->where('employee_id', $owner->id)
            ->with('uploader')
            ->when(! $privileged, fn ($q) => $q->where('visibility', EmployeeDocument::STAFF_CAN_SEE))
            ->latest()
            ->get();
    }

    /**
     * Upload one or more files into a folder. The browser sends one file per request so
     * each gets its own result; a plain form post with several still works.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $employee = $request->attributes->get('employee');
        abort_unless($employee, 403, 'No employee profile in this workspace.');

        $privileged = $this->isPrivileged($request);

        // The older single-file form (title + category + file) is read as a one-file upload.
        $input = $request->all();
        if ($request->hasFile('file') && ! $request->has('files')) {
            $input['files'] = [$request->file('file')];
            $input['types'] = [EmployeeDocument::TYPE_OF_CATEGORY[$request->input('category')] ?? 'other'];
        }

        $data = validator($input, [
            'employee_id' => ['required', 'integer'],
            'title' => ['nullable', 'string', 'max:160'],
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:'.self::MAX_KB],
            'types' => ['nullable', 'array'],
            'types.*' => ['nullable', Rule::in(array_keys(EmployeeDocument::TYPES))],
            'visibility' => ['nullable', 'array'],
            'visibility.*' => ['nullable', Rule::in([EmployeeDocument::HR_ONLY, EmployeeDocument::STAFF_CAN_SEE])],
        ], [
            'files.*.max' => 'File too big. The limit is 8 MB per file.',
            'files.*.mimes' => 'This format is not accepted. Use PDF, JPG, PNG, DOC or DOCX.',
        ])->validate();

        // Owner gating: privileged may upload for anyone in the tenant (resigned staff
        // included); a plain employee only ever into their own folder.
        $owner = $privileged ? Employee::find((int) $data['employee_id']) : $employee;
        abort_unless($owner, 422, 'Unknown document owner.');

        $files = $data['files'];
        foreach ($files as $i => $file) {
            $type = $data['types'][$i] ?? 'other';
            // A staff upload is always visible to them; HR uploads are HR-only unless HR says otherwise.
            $visibility = $privileged ? ($data['visibility'][$i] ?? EmployeeDocument::HR_ONLY) : EmployeeDocument::STAFF_CAN_SEE;
            $title = count($files) === 1 && filled($data['title'] ?? null)
                ? $data['title']
                : mb_substr(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 0, 160);

            $path = $file->store('employee-documents', self::DISK);
            abort_unless($path !== false, 500, 'File could not be stored.');

            $document = EmployeeDocument::create([
                'employee_id' => $owner->id,
                'title' => $title,
                'category' => EmployeeDocument::TYPES[$type][2],
                'doc_type' => $type,
                'visibility' => $visibility,
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getMimeType(),
                'size' => $file->getSize(),
                'uploaded_by_employee_id' => $employee->id,
            ]);

            AuditLog::record('Uploaded document', $this->auditLabel($document).' · '.$visibility);
        }

        if ($request->expectsJson()) {
            return response()->json(['saved' => count($files)]);
        }

        return back()->with('ok', count($files).' file(s) uploaded for '.$owner->name.'.');
    }

    /** Change who can see a file and its type. HR and management only. */
    public function update(Request $request, EmployeeDocument $document): RedirectResponse
    {
        $this->assertTenant($document);
        abort_unless($this->isPrivileged($request), 403);

        $data = $request->validate([
            'visibility' => ['nullable', Rule::in([EmployeeDocument::HR_ONLY, EmployeeDocument::STAFF_CAN_SEE])],
            'doc_type' => ['nullable', Rule::in(array_keys(EmployeeDocument::TYPES))],
        ]);

        // What a staff member put in their own folder stays visible to them.
        if (($data['visibility'] ?? null) === EmployeeDocument::HR_ONLY && $document->uploadedByOwner()) {
            throw ValidationException::withMessages(['visibility' => 'A file the staff member uploaded stays visible to them.']);
        }

        // Name the file by its title only if it is visible to staff both before and after.
        $label = $this->auditLabel($document, ($data['visibility'] ?? null) === EmployeeDocument::HR_ONLY);
        if (isset($data['visibility']) && $data['visibility'] !== $document->visibility) {
            AuditLog::record('Changed document visibility', $label.' · '.$document->visibility.' → '.$data['visibility']);
            $document->visibility = $data['visibility'];
        }
        if (isset($data['doc_type']) && $data['doc_type'] !== $document->typeKey()) {
            AuditLog::record('Changed document type', $label.' · '.$document->typeKey().' → '.$data['doc_type']);
            $document->doc_type = $data['doc_type'];
            $document->category = EmployeeDocument::TYPES[$data['doc_type']][2];
        }
        $document->save();

        return back()->with('ok', 'Document updated.');
    }

    /** Stream a stored document through an auth-gated action (never a public URL). */
    public function download(Request $request, EmployeeDocument $document): StreamedResponse
    {
        $privileged = $this->authorizeView($request, $document);
        abort_unless(Storage::disk(self::DISK)->exists($document->file_path), 404);

        if ($privileged && $document->isHrOnly()) {
            AuditLog::record('Downloaded HR-only document', $this->auditLabel($document));
        }

        return Storage::disk(self::DISK)->download($document->file_path, $document->original_name);
    }

    /** Delete the stored file and its metadata row. Staff: only what they uploaded themselves. */
    public function destroy(Request $request, EmployeeDocument $document): RedirectResponse
    {
        if (! $this->authorizeView($request, $document)) {
            abort_unless($document->uploadedByOwner(), 403, 'Only HR can delete a file HR keeps.');
        }

        Storage::disk(self::DISK)->delete($document->file_path);
        $label = $this->auditLabel($document);
        $document->delete();

        AuditLog::record('Deleted document', $label);

        return back()->with('ok', 'Document deleted.');
    }

    /**
     * Privileged roles see every file; the owner sees their own unless it is HR-only,
     * which answers 404 so its existence is not given away. Returns whether privileged.
     */
    private function authorizeView(Request $request, EmployeeDocument $document): bool
    {
        $this->assertTenant($document);

        if ($this->isPrivileged($request)) {
            return true;
        }

        $employee = $request->attributes->get('employee');
        abort_unless($employee && $document->employee_id === $employee->id, 403);
        abort_if($document->isHrOnly(), 404);

        return false;
    }

    /**
     * Audit target for a file. Managers can read the audit log, so an HR-only file is
     * named by its id, never its title.
     */
    private function auditLabel(EmployeeDocument $document, bool $hrOnly = false): string
    {
        return $document->employee->name.' · '.($hrOnly || $document->isHrOnly() ? 'HR-only file #'.$document->id : $document->title);
    }

    private function assertTenant(EmployeeDocument $document): void
    {
        abort_unless($document->tenant_id === app(CurrentTenant::class)->id(), 404);
    }

    private function isPrivileged(Request $request): bool
    {
        return $this->hasTenantRole($request, self::PRIVILEGED_ROLES);
    }
}
