<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Tp1Reliefs;
use PHPUnit\Framework\TestCase;

class Tp1ReliefsTest extends TestCase
{
    public function test_a_claim_over_the_cap_is_trimmed(): void
    {
        $this->assertSame(2500.0, Tp1Reliefs::allowed('lifestyle', 4000, 0, 2026));
        $this->assertSame(350.0, Tp1Reliefs::allowed('socso', 500, 0, 2026));
    }

    public function test_a_claim_after_the_cap_is_used_gives_nothing(): void
    {
        $this->assertSame(0.0, Tp1Reliefs::allowed('lifestyle', 800, 2500, 2026));
        $this->assertSame(200.0, Tp1Reliefs::allowed('lifestyle', 800, 2300, 2026));
    }

    public function test_every_entry_carries_a_label_in_both_languages_and_a_positive_cap(): void
    {
        $this->assertSame([2026, 2027], array_keys(Tp1Reliefs::YEARS));
        foreach (Tp1Reliefs::YEARS as $year => $list) {
            $this->assertNotSame([], $list, (string) $year);
            foreach ($list as $code => $entry) {
                $this->assertNotSame('', $entry['label'], $year.' '.$code);
                $this->assertNotSame('', $entry['label_ms'], $year.' '.$code);
                $this->assertGreaterThan(0, $entry['cap'], $year.' '.$code);
            }
        }
    }

    /** The 2026 list is pinned code by code, so nothing in it can move. */
    public function test_the_2026_caps_are_unchanged(): void
    {
        $caps = array_map(fn (array $r) => $r['cap'], Tp1Reliefs::forYear(2026));

        $this->assertSame([
            'parents-medical' => 8000.00, 'supporting-equipment' => 6000.00, 'higher-education' => 7000.00,
            'tourism-culture' => 1000.00, 'serious-disease' => 10000.00, 'sspn' => 8000.00, 'alimony' => 4000.00,
            'life-insurance-epf' => 3000.00, 'prs-annuity' => 3000.00, 'education-medical-insurance' => 4000.00,
            'socso' => 350.00, 'lifestyle' => 2500.00, 'breastfeeding-equipment' => 1000.00, 'child-care' => 3000.00,
            'lifestyle-sports' => 1000.00, 'ev-charging' => 2500.00, 'housing-loan-interest' => 7000.00,
        ], $caps);
        $this->assertSame(Tp1Reliefs::forYear(2026), Tp1Reliefs::forYear(2025));
    }

    /** 2027 spec pp.33 to 41: SOCSO RM500, breastfeeding folded into Health and Wellness. */
    public function test_the_2027_list(): void
    {
        $list = Tp1Reliefs::forYear(2027);

        $this->assertSame(500.0, Tp1Reliefs::allowed('socso', 600, 0, 2027));
        $this->assertSame(150.0, Tp1Reliefs::allowed('socso', 200, 350, 2027));
        $this->assertArrayNotHasKey('breastfeeding-equipment', $list);
        $this->assertSame(10000.0, $list['serious-disease']['cap']);
        $this->assertStringContainsString('Health and wellness', $list['serious-disease']['label']);
        $this->assertCount(16, $list);
        $this->assertSame($list, Tp1Reliefs::forYear(2030));
    }

    public function test_a_2026_only_code_still_has_a_label_in_any_year(): void
    {
        $this->assertSame('Purchase of breastfeeding equipment', Tp1Reliefs::label('breastfeeding-equipment', 2027));
        $this->assertSame('Medical expenses on serious diseases', Tp1Reliefs::label('serious-disease', 2026));
        $this->assertSame('unknown-code', Tp1Reliefs::label('unknown-code', 2027));
    }
}
