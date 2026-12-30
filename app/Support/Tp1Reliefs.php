<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Spec F8: the optional deductions an employee may claim monthly through LHDN's Form
 * TP1. Codes, labels and yearly caps are transcribed from "List of deductions must be
 * provided in the system as follows" in each year's LHDN computerised MTD specification
 * under docs/statutory/: spesifikasi-kaedah-pengiraan-berkomputer-pcb-2026.pdf (pages 28
 * to 35) and -2027.pdf (pages 33 to 41); every entry carries its page. A claim is capped
 * by the list for its own year (PayrollTp1Claim::$year), so a 2026 claim keeps its 2026
 * code and cap. Statutory figures, never tenant-editable.
 */
final class Tp1Reliefs
{
    /**
     * year => code => [label, label_ms, cap]. A year before the first listed uses the
     * first; a year after the last uses the last (see forYear()).
     *
     * @var array<int, array<string, array{label: string, label_ms: string, cap: float}>>
     */
    public const array YEARS = [
        2026 => [
            // 2026 spec p.28 item (a).
            'parents-medical' => ['label' => 'Medical treatment, special needs or carer expenses for parents / grandparents', 'label_ms' => 'Rawatan perubatan, keperluan khas atau penjagaan ibu bapa / datuk nenek', 'cap' => 8000.00],
            // p.29 item (b).
            'supporting-equipment' => ['label' => 'Basic supporting equipment for a disabled person', 'label_ms' => 'Peralatan sokongan asas untuk orang kurang upaya', 'cap' => 6000.00],
            // p.29 item (c).
            'higher-education' => ['label' => 'Higher education fees (self)', 'label_ms' => 'Yuran pengajian tinggi (sendiri)', 'cap' => 7000.00],
            // p.29 item (d).
            'tourism-culture' => ['label' => 'Admission fees to tourist centres and cultural programmes', 'label_ms' => 'Yuran masuk pusat pelancongan dan program kebudayaan', 'cap' => 1000.00],
            // p.30 item (e).
            'serious-disease' => ['label' => 'Medical expenses on serious diseases', 'label_ms' => 'Perbelanjaan perubatan penyakit serius', 'cap' => 10000.00],
            // p.32 item (f).
            'sspn' => ['label' => 'Net deposit in SSPN', 'label_ms' => 'Deposit bersih dalam SSPN', 'cap' => 8000.00],
            // p.32 item (g).
            'alimony' => ['label' => 'Payment of alimony to former wife', 'label_ms' => 'Bayaran nafkah kepada bekas isteri', 'cap' => 4000.00],
            // p.33 item (h). The PDF's own worked examples (p.24) treat a TP1 voluntary EPF
            // claim as LP1 only up to RM3,000 under para 49(1)(a) when mandatory EPF already
            // fills K1, which is the single figure the table states and the one used here.
            'life-insurance-epf' => ['label' => 'Life insurance and EPF', 'label_ms' => 'Insurans hayat dan KWSP', 'cap' => 3000.00],
            // p.33 item (i).
            'prs-annuity' => ['label' => 'Private Retirement Scheme (PRS) and deferred annuity', 'label_ms' => 'Skim Persaraan Swasta (PRS) dan anuiti tertunda', 'cap' => 3000.00],
            // p.33 item (j).
            'education-medical-insurance' => ['label' => 'Education and medical insurance', 'label_ms' => 'Insurans pendidikan dan perubatan', 'cap' => 4000.00],
            // p.34 item (k).
            'socso' => ['label' => 'Contribution to SOCSO', 'label_ms' => 'Caruman PERKESO', 'cap' => 350.00],
            // p.34 item (l).
            'lifestyle' => ['label' => 'Lifestyle', 'label_ms' => 'Gaya hidup', 'cap' => 2500.00],
            // p.34 item (m).
            'breastfeeding-equipment' => ['label' => 'Purchase of breastfeeding equipment', 'label_ms' => 'Pembelian peralatan penyusuan susu ibu', 'cap' => 1000.00],
            // p.34 item (n).
            'child-care' => ['label' => 'Child care fees to a registered centre or kindergarten', 'label_ms' => 'Yuran taska atau tadika berdaftar', 'cap' => 3000.00],
            // p.35 item (o).
            'lifestyle-sports' => ['label' => 'Additional lifestyle (sports)', 'label_ms' => 'Gaya hidup tambahan (sukan)', 'cap' => 1000.00],
            // p.35 item (p).
            'ev-charging' => ['label' => 'EV charging facilities / food waste composting machines', 'label_ms' => 'Kemudahan pengecas EV / mesin kompos sisa makanan', 'cap' => 2500.00],
            // p.35 item (q). RM7,000 is the stated maximum; the lower RM5,000 band for a home
            // valued RM500,001 to RM750,000 is a condition on the claim, not a second cap.
            'housing-loan-interest' => ['label' => 'Interest on housing loan (first-time buyer)', 'label_ms' => 'Faedah pinjaman perumahan (pembeli kali pertama)', 'cap' => 7000.00],
        ],
        2027 => [
            // 2027 spec p.33 item (a). Same cap; all caregiving now counts, no medical certificate.
            'parents-medical' => ['label' => 'Medical treatment, special needs or carer expenses for parents / grandparents', 'label_ms' => 'Rawatan perubatan, keperluan khas atau penjagaan ibu bapa / datuk nenek', 'cap' => 8000.00],
            // p.34 item (b).
            'supporting-equipment' => ['label' => 'Basic supporting equipment for a disabled person', 'label_ms' => 'Peralatan sokongan asas untuk orang kurang upaya', 'cap' => 6000.00],
            // p.34 item (c), renamed: now holds TVET (RM3,000) and skills courses (RM2,000) inside the same RM7,000.
            'higher-education' => ['label' => 'Tuition fees and skills training (self)', 'label_ms' => 'Yuran pengajian dan latihan kemahiran (sendiri)', 'cap' => 7000.00],
            // p.35 item (d), extended to 2027.
            'tourism-culture' => ['label' => 'Admission fees to tourist centres and cultural programmes', 'label_ms' => 'Yuran masuk pusat pelancongan dan program kebudayaan', 'cap' => 1000.00],
            // p.36 item (e), renamed Health and Wellness. Breastfeeding equipment (RM1,000) and
            // postnatal care (RM3,000) are inside this one RM10,000 cap from 2027, so the 2026
            // 'breastfeeding-equipment' code has no 2027 entry.
            'serious-disease' => ['label' => 'Health and wellness expenses (incl. serious diseases, breastfeeding equipment, postnatal care)', 'label_ms' => 'Perbelanjaan kesihatan dan kesejahteraan (termasuk penyakit serius, peralatan penyusuan, penjagaan selepas bersalin)', 'cap' => 10000.00],
            // p.38 item (f).
            'sspn' => ['label' => 'Net deposit in SSPN', 'label_ms' => 'Deposit bersih dalam SSPN', 'cap' => 8000.00],
            // p.38 item (g).
            'alimony' => ['label' => 'Payment of alimony to former wife', 'label_ms' => 'Bayaran nafkah kepada bekas isteri', 'cap' => 4000.00],
            // p.39 item (h), same RM3,000 reading as 2026.
            'life-insurance-epf' => ['label' => 'Life insurance and EPF', 'label_ms' => 'Insurans hayat dan KWSP', 'cap' => 3000.00],
            // p.39 item (i).
            'prs-annuity' => ['label' => 'Private Retirement Scheme (PRS) and deferred annuity', 'label_ms' => 'Skim Persaraan Swasta (PRS) dan anuiti tertunda', 'cap' => 3000.00],
            // p.39 item (j).
            'education-medical-insurance' => ['label' => 'Education and medical insurance', 'label_ms' => 'Insurans pendidikan dan perubatan', 'cap' => 4000.00],
            // p.40 item (k): RM350, plus up to RM150 for voluntary LINDUNG KENDIRI / LINDUNG 24 contributions.
            'socso' => ['label' => 'Contribution to SOCSO', 'label_ms' => 'Caruman PERKESO', 'cap' => 500.00],
            // p.40 item (l).
            'lifestyle' => ['label' => 'Lifestyle', 'label_ms' => 'Gaya hidup', 'cap' => 2500.00],
            // p.40 item (m).
            'child-care' => ['label' => 'Child care fees to a registered centre or kindergarten', 'label_ms' => 'Yuran taska atau tadika berdaftar', 'cap' => 3000.00],
            // p.41 item (n).
            'lifestyle-sports' => ['label' => 'Additional lifestyle (sports)', 'label_ms' => 'Gaya hidup tambahan (sukan)', 'cap' => 1000.00],
            // p.41 item (o).
            'ev-charging' => ['label' => 'EV charging facilities / food waste composting machines', 'label_ms' => 'Kemudahan pengecas EV / mesin kompos sisa makanan', 'cap' => 2500.00],
            // p.41 item (p).
            'housing-loan-interest' => ['label' => 'Interest on housing loan (first-time buyer)', 'label_ms' => 'Faedah pinjaman perumahan (pembeli kali pertama)', 'cap' => 7000.00],
        ],
    ];

    /**
     * The relief list that applies to a tax year.
     *
     * @return array<string, array{label: string, label_ms: string, cap: float}>
     */
    public static function forYear(int $year): array
    {
        return self::YEARS[self::listedYear($year)];
    }

    /** The year whose list applies: the latest listed year at or before $year (or the first). */
    public static function listedYear(int $year): int
    {
        $years = array_keys(self::YEARS);
        $chosen = $years[0];
        foreach ($years as $listed) {
            if ($listed <= $year) {
                $chosen = $listed;
            }
        }

        return $chosen;
    }

    /**
     * A claim's label for display. Falls back to any year that knows the code, so a 2026
     * 'breastfeeding-equipment' claim still reads properly when shown beside 2027 ones.
     */
    public static function label(string $code, int $year): string
    {
        $entry = self::forYear($year)[$code] ?? null;
        foreach (array_reverse(self::YEARS, true) as $list) {
            $entry ??= $list[$code] ?? null;
        }

        return $entry['label'] ?? $code;
    }

    /** What of a claim is still allowed once the year's cap for that relief is counted. */
    public static function allowed(string $code, float $claim, float $claimedEarlierThisYear, int $year): float
    {
        $claim = max(0.0, $claim);
        $list = self::forYear($year);
        if (! array_key_exists($code, $list)) {
            return round($claim, 2);
        }

        return round(min($claim, max(0.0, $list[$code]['cap'] - max(0.0, $claimedEarlierThisYear))), 2);
    }
}
