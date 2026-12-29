<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeDocument extends Model
{
    use BelongsToTenant;

    /**
     * The six file types of a staff folder, in display order: key => [EN, BM, old category].
     * The old category is still written with every upload so code that only knows the
     * four categories (and the Welcome wizard's certificate list) keeps working.
     */
    public const TYPES = [
        'contract' => ['Offer letter & contract', 'Surat tawaran & kontrak', 'Contract'],
        'id' => ['ID & personal', 'IC & peribadi', 'ID'],
        'certificate' => ['Certificates', 'Sijil', 'Certificate'],
        'official' => ['Official letters', 'Surat rasmi', 'Other'],
        'medical' => ['Medical', 'Perubatan', 'Other'],
        'other' => ['Other', 'Lain-lain', 'Other'],
    ];

    /** Old category => type, for rows saved before doc_type existed. */
    public const TYPE_OF_CATEGORY = ['Contract' => 'contract', 'Certificate' => 'certificate', 'ID' => 'id', 'Other' => 'other'];

    /** Only HR and management can see the file. */
    public const HR_ONLY = 'hr';

    /** The staff member can see the file too. */
    public const STAFF_CAN_SEE = 'staff';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    /** The employee this document belongs to (its owner). */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** The employee who uploaded the document (may differ from the owner). */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'uploaded_by_employee_id');
    }

    /** One of the TYPES keys; a row from before doc_type existed maps from its category. */
    public function typeKey(): string
    {
        return $this->doc_type ?? self::TYPE_OF_CATEGORY[$this->category];
    }

    public function isHrOnly(): bool
    {
        return $this->visibility === self::HR_ONLY;
    }

    /**
     * Audit target for a file: the person and the file id, never the title. Managers can
     * read the audit log and a file can turn HR-only later, so a title is never written.
     */
    public function auditLabel(): string
    {
        return $this->employee->name.' · file #'.$this->id;
    }

    /** The owner put this file in their own folder. */
    public function uploadedByOwner(): bool
    {
        return $this->uploaded_by_employee_id !== null && $this->uploaded_by_employee_id === $this->employee_id;
    }
}
