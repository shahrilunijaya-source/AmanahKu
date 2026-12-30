<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's copy of one version of a memo: opened when the row is made, stamped when
 * `stamped_at` is filled. Never rewritten for a newer version, which gets its own row.
 */
class MemoRead extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['version' => 'integer', 'stamped_at' => 'datetime'];
    }

    /** @return BelongsTo<Memo, $this> */
    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
