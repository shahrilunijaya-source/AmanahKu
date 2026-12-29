<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\LeaveType;
use App\Services\LeaveLedger;
use Illuminate\Support\Collection;

/**
 * What the leave type form on Leave Setup starts with. The form posts these values back
 * unchanged unless HR edits them, so a type opened and saved untouched keeps every value
 * it had (see LeaveSetupFormTest). After a failed save, only the form that was sent gets
 * its typed values back; every other card keeps its saved ones.
 */
class LeaveTypeForm
{
    /**
     * @param  Collection<int, LeaveType>  $allTypes
     * @return array<string, mixed>
     */
    public static function state(?LeaveType $type, Collection $allTypes, bool $hasErrors = false): array
    {
        $key = $type ? (string) $type->id : 'new';
        $mine = old('_form') === $key;
        $pick = fn (string $field, mixed $saved): mixed => $mine ? old($field, $saved) : $saved;
        $flag = fn (string $field, bool $saved): bool => $mine ? (bool) old($field) : $saved;

        $tiers = $mine
            ? collect((array) old('service_tiers', []))->filter(fn ($t) => is_array($t))
                ->map(fn (array $t) => ['years' => (string) ($t['years'] ?? ''), 'days' => (string) ($t['days'] ?? '')])->values()->all()
            : collect($type?->serviceTiers() ?? [])->map(fn (array $t) => ['years' => (string) $t['years'], 'days' => self::num($t['days'])])->all();
        $carry = $pick('max_carry_forward', $type?->max_carry_forward);
        $carries = $carry !== null && $carry !== '' && (float) $carry > 0;

        return [
            'key' => $key,
            'previewUrl' => $type ? route('leave.types.preview', $type) : null,
            'name' => (string) $pick('name', $type->name ?? ''),
            'ent' => $type || $mine ? self::num($pick('entitlement', $type?->entitlement)) : '',
            'tiers' => $tiers,
            'carry' => $carries ? 'carry' : 'lapse',
            'cf' => $carries ? self::num($carry) : '7',
            // A cap saved as 0 reads as "lapses" and goes back as 0, not as empty.
            'cfZero' => $carry !== null && $carry !== '' && (float) $carry === 0.0,
            'notice' => (string) $pick('min_notice_days', $type->min_notice_days ?? 0),
            'accrual' => self::num($pick('monthly_accrual_days', $type->monthly_accrual_days ?? 0)) ?: '0',
            'from' => (string) ($pick('deducts_from_leave_type_id', $type?->deducts_from_leave_type_id) ?? ''),
            'attach' => $flag('requires_attachment', (bool) ($type->requires_attachment ?? false)),
            'unplanned' => $flag('is_unplanned', (bool) ($type->is_unplanned ?? false)),
            'hr' => $flag('is_hr_granted_only', (bool) ($type->is_hr_granted_only ?? false)),
            'cal' => $flag('counts_calendar_days', (bool) ($type->counts_calendar_days ?? false)),
            'unpaid' => (bool) ($type->is_unpaid ?? false),
            'year' => now()->year,
            'rulesFrom' => LeaveLedger::RULES_FROM,
            'types' => $allTypes->reject(fn (LeaveType $o) => $type && $o->id === $type->id)
                ->map(fn (LeaveType $o) => ['id' => (string) $o->id, 'en' => $o->name, 'ms' => LeaveType::malayName($o->name)])->values()->all(),
            'tried' => $mine && $hasErrors,
        ];
    }

    private static function num(mixed $value): string
    {
        return $value === null || $value === '' ? '' : LeaveTypeSentence::num(is_numeric($value) ? $value : 0);
    }
}
