<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveBalance extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['balance' => 'float', 'entitlement' => 'float', 'last_accrued_on' => 'date'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /**
     * This person's yearly total for the type: their own override when HR set one,
     * otherwise the leave type's default. Every "X / Y" on screen reads this.
     */
    public function effectiveEntitlement(): float
    {
        return (float) ($this->entitlement ?? $this->leaveType?->entitlement ?? 0);
    }

    /** True when HR gave this person a total different from the type's default. */
    public function hasCustomEntitlement(): bool
    {
        return $this->entitlement !== null;
    }
}
