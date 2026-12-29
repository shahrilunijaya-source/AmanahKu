<?php

namespace App\Models;

use App\Services\LeaveLedger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveBalance extends Model
{
    protected $guarded = [];

    /**
     * A row of a yearly type written without a year is this year's: only HR-granted quota
     * (Replacement) is kept without one. Keeps every older writer (seeders, imports) on the
     * per-year ledger.
     */
    protected static function booted(): void
    {
        static::creating(function (LeaveBalance $row): void {
            if ($row->year === null && ! LeaveType::whereKey($row->leave_type_id)->value('is_hr_granted_only')) {
                $row->year = now()->year;
            }
        });

        // A closed year's balance moved (2026 leave approved in January): the carry into
        // the next year is worked out again from the real balance.
        static::updated(function (LeaveBalance $row): void {
            if ($row->year !== null && $row->wasChanged('balance')) {
                LeaveLedger::recarry($row);
            }
        });
    }

    protected function casts(): array
    {
        return ['balance' => 'float', 'entitlement' => 'float', 'carried_forward' => 'float', 'opted_out' => 'boolean', 'year' => 'integer', 'last_accrued_on' => 'date'];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /**
     * This person's total for the row's year: their own override when HR set one,
     * otherwise the leave type's length-of-service rule (or flat default), plus anything
     * carried in from last year. Every "X / Y" on screen reads this.
     */
    public function effectiveEntitlement(): float
    {
        if ($this->leaveType === null) {
            return (float) ($this->entitlement ?? 0);
        }

        if ($this->year === null || $this->employee === null) {
            return (float) ($this->entitlement ?? $this->leaveType->entitlement);
        }

        return LeaveLedger::entitlementFor($this->employee, $this->leaveType, $this->year, $this) + (float) $this->carried_forward;
    }

    /**
     * Days carried in from last year: 0 until the 1 January rollover has run for the row.
     * The balance is one pool; nothing records whether carried or new days are spent first.
     */
    public function carriedDays(): float
    {
        return $this->year === null ? 0.0 : (float) $this->carried_forward;
    }

    /** The row year's own days: the total less what was carried in. */
    public function yearEntitlement(): float
    {
        return $this->effectiveEntitlement() - $this->carriedDays();
    }

    /** True when HR gave this person a total different from the type's default. */
    public function hasCustomEntitlement(): bool
    {
        return $this->entitlement !== null;
    }
}
