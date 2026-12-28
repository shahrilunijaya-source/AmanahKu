<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Claim;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\FeatureManager;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Which payroll a claim goes into. A claim submitted up to 23:59:59 on the cut-off day
 * (claims.cutoff_day, default the 25th, Malaysian time) belongs to that month's payroll;
 * from 00:00 the next day it belongs to next month's, and December rolls into January.
 *
 * A monthly run takes every approved, unpaid claim due in its month or earlier, so a claim
 * approved after its month's run was created rolls into the next run instead of being lost.
 * Settled means taken into a payslip, never erased.
 */
final class ClaimPayroll
{
    /** The cut-off is a wall-clock day in Malaysia, whatever APP_TIMEZONE is set to. */
    public const TIMEZONE = 'Asia/Kuala_Lumpur';

    public static function cutoffDay(): int
    {
        $day = (int) app(FeatureManager::class)->value(app(CurrentTenant::class)->get(), 'claims.cutoff_day');

        return max(1, min(28, $day ?: 25));
    }

    /** The payroll month (Y-m) for a claim submitted at $submittedAt. */
    public static function periodFor(CarbonInterface $submittedAt, ?int $cutoffDay = null): string
    {
        $local = CarbonImmutable::instance($submittedAt)->setTimezone(self::TIMEZONE);

        return ($local->day > ($cutoffDay ?? self::cutoffDay()) ? $local->startOfMonth()->addMonthNoOverflow() : $local)->format('Y-m');
    }

    /** The last moment a claim can be submitted and still be due in $period (23:59:59 on the cut-off day). */
    public static function deadlineFor(string $period, ?int $cutoffDay = null): CarbonImmutable
    {
        return self::firstMomentAfter($period, $cutoffDay)->subSecond();
    }

    /**
     * 00:00 on the day after $period's cut-off, in the app's own timezone so it compares
     * straight against claims.created_at. Everything submitted before it is due by $period.
     */
    public static function firstMomentAfter(string $period, ?int $cutoffDay = null): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $period.'-01', self::TIMEZONE)
            ->addDays($cutoffDay ?? self::cutoffDay())
            ->setTimezone((string) config('app.timezone'));
    }

    /**
     * The payroll a claim submitted now would go into: its own month, or the first later
     * month with no monthly run yet (a run's claims are fixed when it is created).
     */
    public static function periodForNewClaim(): string
    {
        return self::nextOpen(self::periodFor(now()), self::monthlyRunPeriods());
    }

    /**
     * Each claim's payroll, keyed by claim id: the run whose payslip holds it, or else the
     * month it is expected to go into, plus `due`, the month its submission date gave it.
     * `period` later than `due` means the claim moved to a later payroll (approved after
     * its month was run). Rejected and cancelled claims have no entry.
     *
     * @param  Collection<int, Claim>  $claims
     * @return array<int, array{period: string, due: string, run: PayrollRun|null}>
     */
    public static function forClaims(Collection $claims): array
    {
        $claims = $claims->unique('id');
        if ($claims->isEmpty()) {
            return [];
        }

        $runByClaim = [];
        Payslip::with('payrollRun:id,period,label,status,payment_date,finalized_at')
            ->whereIn('employee_id', $claims->pluck('employee_id')->unique()->values())
            ->whereNotNull('claim_ids')
            ->get(['id', 'employee_id', 'payroll_run_id', 'claim_ids'])
            ->each(function (Payslip $payslip) use (&$runByClaim) {
                foreach ($payslip->claim_ids ?? [] as $id) {
                    $runByClaim[(int) $id] = $payslip->payrollRun;
                }
            });

        $taken = self::monthlyRunPeriods();
        $cutoffDay = self::cutoffDay();
        $out = [];
        foreach ($claims as $claim) {
            $run = $runByClaim[$claim->id] ?? null;
            $due = self::periodFor($claim->created_at ?? $claim->date, $cutoffDay);
            if ($run !== null) {
                $out[$claim->id] = ['period' => $run->period, 'due' => $due, 'run' => $run];
            } elseif (in_array($claim->status, ['submitted', 'verified', 'approved'], true)) {
                $out[$claim->id] = ['period' => self::nextOpen($due, $taken), 'due' => $due, 'run' => null];
            }
        }

        return $out;
    }

    /** @return array<string, int> periods that already have a monthly run, as keys */
    private static function monthlyRunPeriods(): array
    {
        return PayrollRun::where('kind', 'monthly')->pluck('period')->flip()->all();
    }

    /** @param  array<string, int>  $taken */
    private static function nextOpen(string $period, array $taken): string
    {
        while (isset($taken[$period])) {
            $period = CarbonImmutable::createFromFormat('!Y-m', $period)->addMonthNoOverflow()->format('Y-m');
        }

        return $period;
    }
}
