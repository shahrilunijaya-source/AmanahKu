<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Claim;
use App\Models\Employee;
use App\Models\OffboardingCase;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\FeatureManager;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /**
     * Takes the company's own row lock, so only one step at a time can hand claims to
     * payroll or take one back: creating a run, and a staff member cancelling a claim.
     * Call it first inside the transaction; on MySQL every read after it then sees the
     * other step's committed payslips. One row lock, held for the length of the step.
     */
    public static function lockForTenant(): void
    {
        DB::table('tenants')->where('id', app(CurrentTenant::class)->id())->lockForUpdate()->first();
    }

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
        return self::nextOpen(self::periodFor(now()), self::monthlyRuns());
    }

    /**
     * Each claim's payroll, keyed by claim id: the run whose payslip holds it, or else the
     * month it is expected to go into, plus `due`, the month its submission date gives it
     * under today's cut-off day. A waiting claim is taken by the next monthly run HR makes,
     * so the expected month is never one already behind us: at least the month after the
     * latest monthly run, and at least this month. Last month is still allowed up to this
     * month's cut-off day, while HR may yet run it late; after that a month without a run
     * is skipped for good. With no run at all yet, this month. Malaysian time throughout. `late` is true only when the claim missed its own
     * month because HR ran that payroll before the claim was approved; a claim that moved
     * for another reason (the cut-off day changed, its month was never run) carries none.
     * Rejected and cancelled claims have no entry. A leaver's claims belong to the month of
     * their last working day at the latest, whatever the submission date: their last monthly
     * run takes them all, as a final pay run does, since there is no next run for them.
     *
     * @param  Collection<int, Claim>  $claims
     * @return array<int, array{period: string, due: string, late: bool, run: PayrollRun|null}>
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

        $taken = self::monthlyRuns();
        $cutoffDay = self::cutoffDay();
        $today = now()->setTimezone(self::TIMEZONE);
        $thisMonth = $today->copy()->startOfMonth();
        $earliest = ($taken !== [] && $today->day <= $cutoffDay ? $thisMonth->copy()->subMonthNoOverflow() : $thisMonth)->format('Y-m');
        $floor = $taken === [] ? $earliest : max(
            $earliest,
            CarbonImmutable::createFromFormat('!Y-m', max(array_keys($taken)))->addMonthNoOverflow()->format('Y-m'),
        );
        $leaverMonth = self::leaverMonths($claims->pluck('employee_id')->unique()->values()->all());
        $out = [];
        foreach ($claims as $claim) {
            $run = $runByClaim[$claim->id] ?? null;
            $due = self::periodFor($claim->created_at ?? $claim->date, $cutoffDay);
            if (isset($leaverMonth[$claim->employee_id]) && $leaverMonth[$claim->employee_id] < $due) {
                $due = $leaverMonth[$claim->employee_id];
            }
            $period = $run?->period;
            if ($period === null) {
                if (! in_array($claim->status, ['submitted', 'verified', 'approved'], true)) {
                    continue;
                }
                $period = self::nextOpen(max($due, $floor), $taken);
            }
            // Its own month's run exists and was created before the claim was approved (or
            // while it still waits): that run could not take it.
            $dueRunAt = $taken[$due] ?? null;
            $late = $period > $due && array_key_exists($due, $taken)
                && ($claim->approved_at === null || $dueRunAt === null || $claim->approved_at->gte($dueRunAt));
            $out[$claim->id] = ['period' => $period, 'due' => $due, 'late' => $late, 'run' => $run];
        }

        return $out;
    }

    /**
     * The month (Y-m) of each leaver's last working day: the employee record's own, else an
     * open or completed offboarding case's, as PayrollController::lastWorkingDayFor() reads it.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, string>
     */
    private static function leaverMonths(array $employeeIds): array
    {
        $months = Employee::whereIn('id', $employeeIds)->whereNotNull('last_working_day')->get(['id', 'last_working_day'])
            ->mapWithKeys(fn (Employee $e) => [$e->id => $e->last_working_day->format('Y-m')])->all();
        OffboardingCase::whereIn('employee_id', array_diff($employeeIds, array_keys($months)))
            ->whereIn('status', ['in_progress', 'completed'])->whereNotNull('last_day')
            // The raw Y-m-d column (toBase keeps the tenant scope): only its month is needed.
            ->orderBy('last_day')->toBase()->get(['employee_id', 'last_day'])
            ->each(function (object $case) use (&$months) {
                $months[(int) $case->employee_id] = substr((string) $case->last_day, 0, 7);
            });

        return $months;
    }

    /** @return array<string, CarbonInterface|null> when each period's monthly run was created, keyed by period */
    private static function monthlyRuns(): array
    {
        return PayrollRun::where('kind', 'monthly')->get(['period', 'created_at'])
            ->mapWithKeys(fn (PayrollRun $r) => [$r->period => $r->created_at])->all();
    }

    /** @param  array<string, CarbonInterface|null>  $taken */
    private static function nextOpen(string $period, array $taken): string
    {
        while (array_key_exists($period, $taken)) {
            $period = CarbonImmutable::createFromFormat('!Y-m', $period)->addMonthNoOverflow()->format('Y-m');
        }

        return $period;
    }
}
