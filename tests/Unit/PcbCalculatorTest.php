<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Payroll\PcbCalculator;
use App\Services\Payroll\PcbInputs;
use App\Services\Payroll\PcbResult;
use App\Services\Payroll\PcbRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PcbCalculatorTest extends TestCase
{
    private PcbCalculator $pcb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pcb = new PcbCalculator;
    }

    // ── Exhibit 5: the acceptance test ───────────────────────────
    // Category 3, married with working spouse, 3 children, RM5,500/month, EPF RM605.
    // Year-to-date figures are fed forward exactly as the spec's own worked example does.

    public function test_exhibit5_january(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            currentGrossY1: 5500.0,
            currentEpfK1: 605.0,
            monthsRemainingAfterCurrent: 11,
            qualifyingChildren: 3,
        ));

        $this->assertSame(308.63, $result->k2);
        $this->assertSame(47000.07, $result->chargeableIncomeP);
        $this->assertSame(110.00, $result->normalMtd);
        $this->assertSame(110.00, $result->totalPayable);
    }

    public function test_exhibit5_february(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            ytdGrossY: 5500.0,
            ytdEpfK: 605.0,
            currentGrossY1: 5500.0,
            currentEpfK1: 605.0,
            monthsRemainingAfterCurrent: 10,
            ytdMtdPaidX: 110.0,
            qualifyingChildren: 3,
        ));

        $this->assertSame(279.00, $result->k2);
        $this->assertSame(47000.00, $result->chargeableIncomeP);
        $this->assertSame(110.00, $result->normalMtd);
    }

    public function test_exhibit5_march_with_optional_tp1_deductions(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            ytdGrossY: 11000.0,
            ytdEpfK: 1210.0,
            currentGrossY1: 5500.0,
            currentEpfK1: 605.0,
            monthsRemainingAfterCurrent: 9,
            ytdMtdPaidX: 220.0,
            qualifyingChildren: 3,
            currentOptionalDeductions: 300.0, // books RM100 + parental medical RM200
        ));

        $this->assertSame(242.77, $result->k2);
        $this->assertSame(46700.07, $result->chargeableIncomeP);
        $this->assertSame(108.20, $result->normalMtd);
    }

    public function test_exhibit5_april_normal_and_additional_remuneration(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            ytdGrossY: 16500.0,
            ytdEpfK: 1815.0,
            currentGrossY1: 5500.0,
            currentEpfK1: 605.0,
            monthsRemainingAfterCurrent: 8,
            ytdMtdPaidX: 328.20,
            qualifyingChildren: 3,
            ytdOptionalDeductions: 300.0, // March's TP1 claims
            currentOptionalDeductions: 300.0, // sport equipment RM100 + SSPN RM200
            currentAdditionalGrossYt: 8250.0, // bonus
            currentAdditionalEpfKt: 908.0,
        ));

        $this->assertSame(84.00, $result->k2);
        $this->assertSame(54650.00, $result->chargeableIncomeP);
        $this->assertSame(106.20, $result->normalMtd);
        $this->assertSame(106.20, $result->netNormalMtd);
        $this->assertSame(727.50, $result->additionalMtd);
        $this->assertSame(833.70, $result->totalPayable);
    }

    // ── Rounding (spec E.2): round up to nearest 5c, or 10c on a 6-9c tail ────

    public function test_mtd_ending_in_one_to_four_cents_rounds_up_to_five_cents(): void
    {
        // Constructed so the raw MTD is exactly RM287.02, the spec's own example.
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: 109100.0,
            monthsRemainingAfterCurrent: 0,
            ytdMtdPaidX: 9137.98,
        ));

        $this->assertSame(287.05, $result->normalMtd);
    }

    public function test_mtd_ending_in_six_to_nine_cents_rounds_up_to_ten_cents(): void
    {
        // Raw MTD RM152.06, the spec's own example.
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: 109100.0,
            monthsRemainingAfterCurrent: 0,
            ytdMtdPaidX: 9272.94,
        ));

        $this->assertSame(152.10, $result->normalMtd);
    }

    // ── Under-RM10 rule (spec E.3/E.4), including the zakat exception ─────────

    public function test_mtd_under_ten_ringgit_is_not_deducted(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: 109100.0,
            monthsRemainingAfterCurrent: 0,
            ytdMtdPaidX: 9417.00, // raw MTD RM8.00
            currentZakat: 5.00,
        ));

        $this->assertSame(0.0, $result->normalMtd);
        // Net MTD would go negative (0 - 5); clamped to 0, matching the spec's own table.
        $this->assertSame(0.0, $result->netNormalMtd);
    }

    public function test_mtd_at_or_above_ten_ringgit_is_deducted_even_if_zakat_drops_it_under_ten(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: 109100.0,
            monthsRemainingAfterCurrent: 0,
            ytdMtdPaidX: 9410.00, // raw MTD RM15.00
            currentZakat: 8.00,
        ));

        $this->assertSame(15.00, $result->normalMtd);
        $this->assertSame(7.00, $result->netNormalMtd); // still deducted despite being < RM10
    }

    public function test_mtd_above_zakat_deducts_the_net_amount(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: 109100.0,
            monthsRemainingAfterCurrent: 0,
            ytdMtdPaidX: 9305.00, // raw MTD RM120.00
            currentZakat: 100.00,
        ));

        $this->assertSame(120.00, $result->normalMtd);
        $this->assertSame(20.00, $result->netNormalMtd);
    }

    public function test_chargeable_income_at_or_below_five_thousand_owes_no_mtd(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: 4000.0,
            monthsRemainingAfterCurrent: 0,
        ));

        $this->assertSame(0.0, $result->normalMtd);
    }

    // ── Reliefs per category (spec D.b.1 (i)-(iii), E.14.i) ────────────────────

    public function test_category1_single_gets_only_the_individual_relief(): void
    {
        // n=0, no EPF: P = Y1 - reliefs. Category 1: D=9000 only, S=0, C forced to 0
        // even though qualifyingChildren is supplied (spec's own category definition).
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: 50000.0,
            monthsRemainingAfterCurrent: 0,
            qualifyingChildren: 5,
        ));

        $this->assertSame(41000.00, $result->chargeableIncomeP); // 50000 - 9000
    }

    public function test_category2_gets_individual_spouse_and_child_reliefs(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 2,
            currentGrossY1: 50000.0,
            monthsRemainingAfterCurrent: 0,
            qualifyingChildren: 2,
        ));

        // 50000 - (9000 individual + 4000 spouse + 2000*2 children) = 33000
        $this->assertSame(33000.00, $result->chargeableIncomeP);
    }

    public function test_category3_gets_individual_and_child_reliefs_but_no_spouse_relief(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            currentGrossY1: 50000.0,
            monthsRemainingAfterCurrent: 0,
            qualifyingChildren: 2,
        ));

        // 50000 - (9000 individual + 2000*2 children), no spouse relief
        $this->assertSame(37000.00, $result->chargeableIncomeP);
    }

    public function test_disabled_individual_and_spouse_reliefs_stack(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            currentGrossY1: 50000.0,
            monthsRemainingAfterCurrent: 0,
            disabledIndividual: true,
            disabledSpouse: true,
        ));

        // 50000 - (9000 individual + 7000 disabled individual + 6000 disabled spouse)
        $this->assertSame(28000.00, $result->chargeableIncomeP);
    }

    // ── EPF relief cap (spec E.14.i.d, K2 formula) ─────────────────────────────

    public function test_k2_never_goes_negative_once_the_annual_epf_cap_is_used_up(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            ytdEpfK: 4000.0, // already at the annual cap
            currentGrossY1: 5000.0,
            currentEpfK1: 100.0,
            monthsRemainingAfterCurrent: 5,
        ));

        $this->assertSame(0.0, $result->k2);
    }

    public function test_k2_is_capped_at_k1_when_the_raw_estimate_is_higher(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: 5000.0,
            currentEpfK1: 50.0,
            monthsRemainingAfterCurrent: 1, // (4000-50)/1 = 3950, capped down to K1 = 50
        ));

        $this->assertSame(50.0, $result->k2);
    }

    // ── Non-resident (spec D.a) ─────────────────────────────────────────────────

    public function test_non_resident_pays_a_flat_thirty_percent_with_no_reliefs(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            isResident: false,
            currentGrossY1: 3000.0,
        ));

        $this->assertSame(900.00, $result->normalMtd);
    }

    public function test_non_resident_additional_remuneration_is_also_flat_thirty_percent(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            isResident: false,
            currentGrossY1: 3000.0,
            currentAdditionalGrossYt: 1000.0,
        ));

        $this->assertSame(900.00, $result->normalMtd);
        $this->assertSame(300.00, $result->additionalMtd);
        $this->assertSame(1200.00, $result->totalPayable);
    }

    /** Spec E (v): EPF of RM4,400 on RM40,000 salary is relieved only up to RM4,000 (K1*). */
    public function test_current_epf_relief_stops_at_four_thousand(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: 40000.0,
            currentEpfK1: 4400.0,
            monthsRemainingAfterCurrent: 11,
            currentOptionalDeductions: 3000.0,
        ));

        // P = (40,000 − 4,000) + (40,000 − 0) × 11 − (9,000 + 3,000)
        $this->assertSame(464000.0, $result->chargeableIncomeP);
        $this->assertSame(8420.00, $result->normalMtd);
    }

    /**
     * EPF already paid this year counts against the same RM4,000 (K + K1 + K2 + Kt). Once
     * January to August has used it up, September's EPF gives no further relief.
     */
    public function test_epf_paid_earlier_in_the_year_uses_up_the_four_thousand(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 2,
            ytdGrossY: 46800.0,
            ytdEpfK: 5148.0,
            currentGrossY1: 5700.0,
            currentEpfK1: 627.0,
            monthsRemainingAfterCurrent: 3,
            ytdMtdPaidX: 958.10,
            qualifyingChildren: 2,
        ));

        // P = (46,800 − 4,000) + (5,700 − 0) + 5,700 × 3 − (9,000 + 4,000 + 2 × 2,000)
        $this->assertSame(48600.0, $result->chargeableIncomeP);
        $this->assertSame(114.50, $result->normalMtd);
    }

    // ── 2027: LHDN "Amendment to: Specification for MTD … for 2027" ─────────────
    // docs/statutory/spesifikasi-kaedah-pengiraan-berkomputer-pcb-2027.pdf, Exhibit 5
    // (pp.51 to 57): the same employee as the 2026 example, now with the RM12,000
    // individual relief. Every value asserted below is printed in the PDF.

    public function test_2027_exhibit5_january(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            currentGrossY1: 5500.0,
            currentEpfK1: 605.0,
            monthsRemainingAfterCurrent: 11,
            qualifyingChildren: 3,
            taxYear: 2027,
        ));

        $this->assertSame(308.63, $result->k2);
        $this->assertSame(44000.07, $result->chargeableIncomeP);
        $this->assertSame(95.00, $result->normalMtd);
        $this->assertSame(95.00, $result->totalPayable);
    }

    public function test_2027_exhibit5_february(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            ytdGrossY: 5500.0,
            ytdEpfK: 605.0,
            currentGrossY1: 5500.0,
            currentEpfK1: 605.0,
            monthsRemainingAfterCurrent: 10,
            ytdMtdPaidX: 95.0,
            qualifyingChildren: 3,
            taxYear: 2027,
        ));

        $this->assertSame(279.00, $result->k2);
        $this->assertSame(44000.00, $result->chargeableIncomeP);
        $this->assertSame(95.00, $result->normalMtd);
    }

    public function test_2027_exhibit5_march_with_optional_tp1_deductions(): void
    {
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            ytdGrossY: 11000.0,
            ytdEpfK: 1210.0,
            currentGrossY1: 5500.0,
            currentEpfK1: 605.0,
            monthsRemainingAfterCurrent: 9,
            ytdMtdPaidX: 190.0,
            qualifyingChildren: 3,
            currentOptionalDeductions: 300.0,
            taxYear: 2027,
        ));

        $this->assertSame(242.77, $result->k2);
        $this->assertSame(43700.07, $result->chargeableIncomeP);
        $this->assertSame(93.20, $result->normalMtd);
    }

    public function test_2027_exhibit5_april_normal_and_additional_remuneration(): void
    {
        // The PDF's April header still reads "January until March – RM328.20" (copied from
        // the 2026 booklet); its own working uses X = RM283.20 (95 + 95 + 93.20), as here.
        $result = $this->pcb->calculate(new PcbInputs(
            category: 3,
            ytdGrossY: 16500.0,
            ytdEpfK: 1815.0,
            currentGrossY1: 5500.0,
            currentEpfK1: 605.0,
            monthsRemainingAfterCurrent: 8,
            ytdMtdPaidX: 283.20,
            qualifyingChildren: 3,
            ytdOptionalDeductions: 300.0,
            currentOptionalDeductions: 300.0,
            currentAdditionalGrossYt: 8250.0,
            currentAdditionalEpfKt: 908.0,
            taxYear: 2027,
        ));

        $this->assertSame(84.00, $result->k2);
        $this->assertSame(51650.00, $result->chargeableIncomeP);
        $this->assertSame(91.20, $result->normalMtd);
        $this->assertSame(91.20, $result->netNormalMtd);
        $this->assertSame(577.50, $result->additionalMtd);
        $this->assertSame(668.70, $result->totalPayable);
    }

    /**
     * December (n = 0), single, no EPF: P = Y1 − individual relief and the MTD is the
     * whole year's tax on P, so a Table 1 edge can be hit exactly.
     */
    private function decemberMtdAt(float $chargeableIncome, int $taxYear): PcbResult
    {
        $relief = $taxYear >= 2027 ? 12000.0 : 9000.0;

        return $this->pcb->calculate(new PcbInputs(
            category: 1,
            currentGrossY1: $chargeableIncome + $relief,
            taxYear: $taxYear,
        ));
    }

    /**
     * @return array<string, array{0: float, 1: float, 2: float}> P => [P, 2027 tax, 2026 tax]
     */
    public static function bandEdges(): array
    {
        return [
            // 2027: (P − M) × R + B from the 2027 Table 1 (p.16). 2026: from the 2026 table.
            'P 70,000' => [70000.0, 3700.00, 3700.00],
            'P 70,001' => [70001.0, 3700.20, 3700.20], // 2027 18% → 3,700.18; 2026 19% → 3,700.19
            'P 100,000' => [100000.0, 9100.00, 9400.00],
            'P 100,001' => [100001.0, 9100.25, 9400.25], // 24% → 9,100.24; 2026 25% → 9,400.25
            'P 150,000' => [150000.0, 21100.00, 21900.00],
            'P 150,001' => [150001.0, 21100.25, 21900.25],
            'P 400,000' => [400000.0, 83600.00, 84400.00],
            'P 400,001' => [400001.0, 83600.30, 84400.30], // 26% both years → .26 → .30
            'P 600,000' => [600000.0, 135600.00, 136400.00],
            'P 1,000,000' => [1000000.0, 247600.00, 248400.00],
            'P 1,000,100' => [1000100.0, 247630.00, 248428.00], // 2027 30%; 2026 still 28%
            'P 2,000,000' => [2000000.0, 547600.00, 528400.00],
        ];
    }

    #[DataProvider('bandEdges')]
    public function test_2027_table_1_band_edges(float $p, float $tax2027, float $tax2026): void
    {
        $this->assertSame($p, $this->decemberMtdAt($p, 2027)->chargeableIncomeP);
        $this->assertSame($tax2027, $this->decemberMtdAt($p, 2027)->normalMtd);
    }

    #[DataProvider('bandEdges')]
    public function test_2026_table_1_band_edges_are_unchanged(float $p, float $tax2027, float $tax2026): void
    {
        $this->assertSame($p, $this->decemberMtdAt($p, 2026)->chargeableIncomeP);
        $this->assertSame($tax2026, $this->decemberMtdAt($p, 2026)->normalMtd);
    }

    public function test_the_tax_year_defaults_to_2026(): void
    {
        $inputs = ['category' => 2, 'currentGrossY1' => 9000.0, 'currentEpfK1' => 990.0, 'monthsRemainingAfterCurrent' => 4, 'qualifyingChildren' => 2];

        $default = $this->pcb->calculate(new PcbInputs(...$inputs));
        $explicit = $this->pcb->calculate(new PcbInputs(...$inputs, taxYear: 2026));

        $this->assertEquals($explicit, $default);
        $this->assertNotEquals($explicit, $this->pcb->calculate(new PcbInputs(...$inputs, taxYear: 2027)));
    }

    public function test_years_outside_the_listed_ones_use_the_nearest_listed_rules(): void
    {
        $this->assertSame(2026, PcbRules::forYear(2025)->year);
        $this->assertSame(2026, PcbRules::forYear(2026)->year);
        $this->assertSame(2027, PcbRules::forYear(2027)->year);
        $this->assertSame(2027, PcbRules::forYear(2028)->year);
        $this->assertFalse(PcbRules::isNewerThanReviewed(2027));
        $this->assertTrue(PcbRules::isNewerThanReviewed(2028));
    }

    public function test_the_2027_rules_are_the_ones_lhdn_printed(): void
    {
        $rules = PcbRules::forYear(2027);
        $this->assertSame(12000.0, $rules->individualRelief);
        $this->assertSame(9000.0, PcbRules::forYear(2026)->individualRelief);
        // Every B is the tax at the top of the band before it (spec p.16), checked here so a
        // mistyped row cannot hide behind the edges above.
        $tax = 0.0;
        $previousUpper = 5000;
        foreach ($rules->table as [$upper, $m, $r, $bCat13]) {
            $this->assertSame($previousUpper, $m);
            if ($m > 20000) {
                $this->assertEqualsWithDelta($tax, (float) $bCat13, 0.001);
            }
            if ($upper !== PHP_INT_MAX) {
                $tax = ($m > 20000 ? (float) $bCat13 : $tax) + ($upper - $m) * $r / 100;
                $previousUpper = $upper;
            }
        }
    }
}
