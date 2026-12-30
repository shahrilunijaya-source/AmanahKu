<?php

declare(strict_types=1);

namespace App\Services\Payroll;

/**
 * The parts of LHDN's computerised MTD specification that change from year to year: the
 * individual relief (D) and Table 1 (P, M, R, B). Everything else in the formula has not
 * changed between the 2026 and 2027 specifications and stays a constant on PcbCalculator.
 *
 * Sources, both under docs/statutory/:
 *   2026 — spesifikasi-kaedah-pengiraan-berkomputer-pcb-2026.pdf, Table 1 and E.14.i(a).
 *   2027 — spesifikasi-kaedah-pengiraan-berkomputer-pcb-2027.pdf ("Updated: 01 January
 *          2027"), Table 1 on p.16 and relief (a) on p.31: RM12,000, new 18% and 24% bands,
 *          30% from RM1,000,000 (Budget 2027, effective from the year of assessment 2027).
 *
 * The year is the payroll period's year (see PayrollController::pcbInputsFor). A year
 * before the first one listed uses the first; a year after the last uses the last, and
 * Payroll Process warns while the run's year is newer than REVIEWED_THROUGH.
 */
final readonly class PcbRules
{
    /**
     * The last year someone checked LHDN (PCB, TP1), KWSP, PERKESO, HRD Corp and the
     * minimum wage order against this code. Raise it only after doing that check again.
     */
    public const int REVIEWED_THROUGH = 2027;

    /**
     * year => [individual relief, Table 1]. Table 1 rows: [upper P bound, M, R%, B for
     * category 1 & 3, B for category 2]. P at or under RM5,000 owes no MTD (no row).
     *
     * @var array<int, array{relief: float, table: list<array{0: int|float, 1: int|float, 2: int|float, 3: int|float, 4: int|float}>}>
     */
    private const array YEARS = [
        2026 => [
            'relief' => 9000.0,
            'table' => [
                [20000, 5000, 1, -400, -800],
                [35000, 20000, 3, -250, -650],
                [50000, 35000, 6, 600, 600],
                [70000, 50000, 11, 1500, 1500],
                [100000, 70000, 19, 3700, 3700],
                [400000, 100000, 25, 9400, 9400],
                [600000, 400000, 26, 84400, 84400],
                [2000000, 600000, 28, 136400, 136400],
                [PHP_INT_MAX, 2000000, 30, 528400, 528400],
            ],
        ],
        2027 => [
            'relief' => 12000.0,
            'table' => [
                [20000, 5000, 1, -400, -800],
                [35000, 20000, 3, -250, -650],
                [50000, 35000, 6, 600, 600],
                [70000, 50000, 11, 1500, 1500],
                [100000, 70000, 18, 3700, 3700],
                [150000, 100000, 24, 9100, 9100],
                [400000, 150000, 25, 21100, 21100],
                [600000, 400000, 26, 83600, 83600],
                [1000000, 600000, 28, 135600, 135600],
                [PHP_INT_MAX, 1000000, 30, 247600, 247600],
            ],
        ],
    ];

    /**
     * @param  list<array{0: int|float, 1: int|float, 2: int|float, 3: int|float, 4: int|float}>  $table
     */
    private function __construct(
        public int $year,
        public float $individualRelief,
        public array $table,
    ) {}

    /** The rules for a tax year: the latest listed year at or before it (or the first). */
    public static function forYear(int $year): self
    {
        $years = array_keys(self::YEARS);
        $chosen = $years[0];
        foreach ($years as $listed) {
            if ($listed <= $year) {
                $chosen = $listed;
            }
        }

        return new self($chosen, self::YEARS[$chosen]['relief'], self::YEARS[$chosen]['table']);
    }

    /** True when a payroll year is newer than the last reviewed one. */
    public static function isNewerThanReviewed(int $year): bool
    {
        return $year > self::REVIEWED_THROUGH;
    }
}
