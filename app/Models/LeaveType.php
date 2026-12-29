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
     * Names for the day tiles: short on a tile ("Annual" / "Tahunan"), full on the balance
     * line ("Annual leave" / "Cuti tahunan").
     *
     * @return array{en: string, ms: string, enFull: string, msFull: string}
     */
    public static function tileNames(string $name): array
    {
        $bare = self::bareName($name);
        $malay = self::malayName($name);
        $short = preg_replace('/^Cuti\s+/u', '', $malay) ?: $malay;

        return ['en' => $bare, 'ms' => mb_strtoupper(mb_substr($short, 0, 1)).mb_substr($short, 1), 'enFull' => $bare.' leave', 'msFull' => $malay];
    }

    /**
     * Service tiers as HR reads them: "under 2 yrs 14 days · 2–4 yrs 18 · 5+ yrs 22".
     *
     * @param  array<int, mixed>  $tiers  as stored, so any shape is tolerated
     */
    public static function tiersText(array $tiers): string
    {
        $tiers = collect($tiers)->filter(fn ($t) => is_array($t) && isset($t['years'], $t['days']))
            ->sortBy(fn ($t) => (int) $t['years'])->values();
        $days = fn ($t) => rtrim(rtrim(number_format((float) $t['days'], 1), '0'), '.');

        if ($tiers->count() === 1) {
            return 'all staff '.$days($tiers[0]).' days';
        }

        return $tiers->map(function ($t, $i) use ($tiers, $days) {
            $next = $tiers[$i + 1] ?? null;
            $from = (int) $t['years'];
            $span = match (true) {
                $next === null => $from.'+ yrs',
                $from === 0 => 'under '.(int) $next['years'].' yrs',
                default => $from.'–'.((int) $next['years'] - 1).' yrs',
            };

            return $span.' '.$days($t).($i === 0 ? ' days' : '');
        })->implode(' · ');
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

    /**
     * The name without a trailing "leave": a type called "Annual Leave" must not read
     * "Annual Leave leave" where the screen adds the word itself.
     */
    public static function bareName(string $name): string
    {
        return preg_replace('/\s+leave$/i', '', $name) ?: $name;
    }

    /**
     * The key a screen picks a type's colour and icon by: "Annual Leave" is 'annual',
     * "Sick" is 'medical', "Hospitalisation" is 'hospitalization'. Display only.
     */
    public static function slug(string $name): string
    {
        $bare = strtolower(self::bareName($name));

        return match ($bare) {
            'sick' => 'medical',
            'hospitalisation' => 'hospitalization',
            default => $bare,
        };
    }

    /**
     * The Malay name in its natural order ("Cuti kecemasan", never "Emergency cuti").
     * A type the company named itself keeps its own name after "Cuti".
     */
    public static function malayName(string $name): string
    {
        $bare = self::bareName($name);

        return match (self::slug($name)) {
            'annual' => 'Cuti tahunan',
            'medical' => 'Cuti sakit',
            'hospitalization' => 'Cuti hospital',
            'maternity' => 'Cuti bersalin',
            'paternity' => 'Cuti paterniti',
            'replacement' => 'Cuti ganti',
            'emergency' => 'Cuti kecemasan',
            'compassionate' => 'Cuti ihsan',
            'marriage' => 'Cuti kahwin',
            'unpaid' => 'Cuti tanpa gaji',
            'study' => 'Cuti belajar',
            default => 'Cuti '.$bare,
        };
    }
}
