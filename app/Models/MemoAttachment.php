<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A document on a memo. Lives on the private 'local' disk and is only reached through
 * MemoController::attachment. Removing it from a memo is a soft delete and leaves the file
 * alone, because someone may already have stamped the memo it came with.
 */
class MemoAttachment extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    /** @return BelongsTo<Memo, $this> */
    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    /** "PDF", "DOCX": the label drawn on the little sheet. */
    public function extension(): string
    {
        return strtoupper(pathinfo($this->name, PATHINFO_EXTENSION));
    }

    public function sizeLabel(): string
    {
        return $this->size >= 1048576
            ? number_format($this->size / 1048576, 1).' MB'
            : max(1, (int) round($this->size / 1024)).' KB';
    }
}
