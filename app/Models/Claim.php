<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Services\FeatureManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $date
 * @property string $status submitted, verified, approved, paid, rejected or cancelled
 * @property int|null $filed_by_id
 * @property Carbon|null $verified_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $paid_at
 * @property int|null $hr_changed_by_id
 * @property Carbon|null $hr_changed_at
 * @property string|null $hr_change_reason
 * @property float|null $mileage_rate RM per km this mileage claim was priced at; null = MILEAGE_RATES
 */
class Claim extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    /**
     * The mileage rate per km, by vehicle, before rates became a company setting. Still the
     * rate of every claim with no stored `mileage_rate`, and the setting defaults.
     */
    public const MILEAGE_RATES = ['car' => 0.60, 'motorcycle' => 0.30];

    /** Setting key holding each vehicle's current rate. */
    public const MILEAGE_RATE_SETTINGS = ['car' => 'claims.mileage_rate_car', 'motorcycle' => 'claims.mileage_rate_motorcycle'];

    /**
     * This company's current mileage rates, for pricing a claim sent now.
     *
     * @return array{car: float, motorcycle: float}
     */
    public static function currentMileageRates(?Tenant $tenant): array
    {
        $features = app(FeatureManager::class);

        return array_map(fn (string $key) => round((float) $features->value($tenant, $key), 2), self::MILEAGE_RATE_SETTINGS);
    }

    /** The last receipt date (Y-m-d) a medical claim may carry here, or null when there is no end. */
    public static function medicalLastDate(?Tenant $tenant): ?string
    {
        $date = app(FeatureManager::class)->value($tenant, 'claims.medical_last_date');

        return is_string($date) && $date !== '' ? $date : null;
    }

    /** The rate this claim was really priced at, or null when it is not a trip. */
    public function rateUsed(): ?float
    {
        if (! $this->vehicle) {
            return null;
        }

        return $this->mileage_rate !== null ? (float) $this->mileage_rate : (self::MILEAGE_RATES[$this->vehicle] ?? null);
    }

    protected function casts(): array
    {
        return ['date' => 'date', 'amount' => 'float', 'paid_at' => 'datetime', 'verified_at' => 'datetime', 'approved_at' => 'datetime', 'rejected_at' => 'datetime', 'hr_changed_at' => 'datetime', 'distance_km' => 'float', 'toll' => 'float', 'parking' => 'float', 'mileage_rate' => 'float'];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** The immediate superior who verified this claim (step 1 of the approval gate). */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'verified_by_id');
    }

    /** Management who gave final approval (step 2). Null on anything decided before
     *  the 2026_09_02 decision-trail migration, which had nothing to record. */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'approved_by_id');
    }

    /** HR who last corrected or cancelled it after approval (ClaimCorrectionController). */
    public function hrChangedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'hr_changed_by_id');
    }

    /** Whoever declined it — a verifier at step 1 or management at step 2. */
    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'rejected_by_id');
    }
}
