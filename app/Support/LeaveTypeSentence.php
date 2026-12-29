<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\LeaveType;
use Illuminate\Support\Collection;

/**
 * A leave type's rules as one plain sentence, for its closed card on Leave Setup:
 * "15 hari, 18 selepas 5 tahun. Bawa ke hadapan maksimum 7. Notis 3 hari."
 * Reads the saved values only; it never decides anything the ledger does.
 */
class LeaveTypeSentence
{
    /**
     * @param  Collection<int, LeaveType>  $allTypes  the tenant's types, to name the one this draws from
     * @return array{en: string, ms: string}
     */
    public static function for(LeaveType $type, Collection $allTypes): array
    {
        return [
            'en' => self::build($type, $allTypes, 'en'),
            'ms' => self::build($type, $allTypes, 'ms'),
        ];
    }

    /** @param  Collection<int, LeaveType>  $allTypes */
    public static function build(LeaveType $type, Collection $allTypes, string $lang): string
    {
        $en = $lang === 'en';
        $parts = [];
        $source = $type->deducts_from_leave_type_id ? $allTypes->firstWhere('id', $type->deducts_from_leave_type_id) : null;
        $ownsDays = ! $type->deducts_from_leave_type_id && ! $type->is_unpaid && ! $type->is_hr_granted_only;

        if ($type->is_unpaid) {
            $parts[] = $en ? 'Unpaid, no quota.' : 'Tanpa gaji, tiada kuota.';
        } elseif ($type->is_hr_granted_only) {
            $parts[] = $en ? 'Days granted by HR, no yearly quota.' : 'Hari diberi oleh HR, tiada kuota tahunan.';
        } elseif ($type->deducts_from_leave_type_id) {
            $name = $source ? ($en ? $source->name : LeaveType::malayName($source->name)) : ($en ? 'another type' : 'jenis lain');
            $parts[] = $en
                ? 'Taken from the '.$name.' balance'.($type->is_unplanned ? ', then unpaid.' : '.')
                : 'Diambil daripada baki '.$name.($type->is_unplanned ? ', kemudian tanpa gaji.' : '.');
        } else {
            $parts[] = self::days($type, $en);
        }

        if ($ownsDays && $type->accrues()) {
            $parts[] = $en ? 'Earned '.self::num($type->monthly_accrual_days).' a month.' : 'Diperoleh '.self::num($type->monthly_accrual_days).' sebulan.';
        }

        if ($ownsDays) {
            $carry = (float) ($type->max_carry_forward ?? 0);
            $parts[] = $carry > 0
                ? ($en ? 'Carry forward up to '.self::num($carry).'.' : 'Bawa ke hadapan maksimum '.self::num($carry).'.')
                : ($en ? 'Unused days lapse on 1 January.' : 'Baki hangus pada 1 Januari.');
        }

        if ($type->is_unplanned) {
            $parts[] = $en ? 'No notice needed.' : 'Tanpa notis.';
        } elseif ($type->min_notice_days > 0) {
            $parts[] = $en
                ? $type->min_notice_days.' '.($type->min_notice_days === 1 ? 'day\'s' : 'days\'').' notice.'
                : 'Notis '.$type->min_notice_days.' hari.';
        }

        if ($type->requires_attachment) {
            $parts[] = $en ? 'Needs a certificate or proof.' : 'Perlu sijil atau bukti.';
        }

        if ($type->counts_calendar_days) {
            $parts[] = $en ? 'Counts every calendar day.' : 'Kira setiap hari kalendar.';
        }

        return implode(' ', $parts);
    }

    /** "15 hari, 18 selepas 5 tahun." or "16 hari setahun." */
    private static function days(LeaveType $type, bool $en): string
    {
        $tiers = $type->serviceTiers();
        if ($tiers === []) {
            return $en ? self::num($type->entitlement).' days a year.' : self::num($type->entitlement).' hari setahun.';
        }

        $first = array_shift($tiers);
        $line = self::num($first['days']).($en ? ' days' : ' hari');
        foreach ($tiers as $tier) {
            $line .= ', '.self::num($tier['days']).($en ? ' after '.$tier['years'].' '.($tier['years'] === 1 ? 'year' : 'years') : ' selepas '.$tier['years'].' tahun');
        }
        if ($tiers === []) {
            $line .= $en ? ' a year' : ' setahun';
        }

        return $line.'.';
    }

    public static function num(float|int|string|null $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}
