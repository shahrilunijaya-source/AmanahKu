<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveType extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'entitlement' => 'float',
            'requires_attachment' => 'boolean',
            'is_unplanned' => 'boolean',
            'is_unpaid' => 'boolean',
            'is_hr_granted_only' => 'boolean',
            'counts_calendar_days' => 'boolean',
            'min_notice_days' => 'integer',
            'monthly_accrual_days' => 'float',
            'max_balance' => 'float',
            'max_carry_forward' => 'float',
            'service_tiers' => 'array',
        ];
    }

    /**
     * The length-of-service rule HR set, lowest tier first: from `years` completed years
     * of service the person gets `days` a year. Empty when the type has a flat entitlement.
     *
     * @return list<array{years: int, days: float}>
     */
    public function serviceTiers(): array
    {
        /** @var list<array{years: int|string, days: float|int|string}> $tiers */
        $tiers = $this->service_tiers ?? [];

        return collect($tiers)
            ->map(fn (array $t): array => ['years' => (int) $t['years'], 'days' => (float) $t['days']])
            ->sortBy('years')->values()->all();
    }

    /** "0y 15 · 5y 18", for the type list and the audit line. Empty for a flat entitlement. */
    public function serviceTiersLabel(): string
    {
        return collect($this->serviceTiers())
            ->map(fn (array $t) => $t['years'].'y '.rtrim(rtrim(number_format($t['days'], 1), '0'), '.'))
            ->implode(' · ');
    }

    /**
     * A leave type accrues monthly when it grants more than zero days per month.
     */
    public function accrues(): bool
    {
        return (float) $this->monthly_accrual_days > 0;
    }

    public function balances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class);
    }

    /** The type whose balance this one draws down (e.g. Emergency → Annual), if any. */
    public function deductsFrom(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'deducts_from_leave_type_id');
    }

    /**
     * Which balance an approval of this type should decrement: its own, unless it is
     * configured to draw down another type (emergency leave spends the annual balance).
     */
    public function effectiveBalanceTypeId(): int
    {
        return $this->deducts_from_leave_type_id ?? $this->id;
    }
}
