<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Claim;
use App\Models\Employee;
use App\Models\OffboardingCase;
use App\Models\PayrollRun;
use App\Models\PayrollSubmission;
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
    /** Waiting for a run that will take it: `period` names that run's month. */
    public const STATE_WAITING = 'waiting';

    /** In a run's payslip, not paid yet. */
    public const STATE_IN_PAYROLL = 'in_payroll';

    public const STATE_PAID = 'paid';

    /**
     * A leaver's claim their last payroll left out, while that payroll can still be redone
     * (a draft, or finalised but not yet paid, filed or followed by a finalised month): HR
     * deletes it (unlocking it first if finalised) and creates it again, and it takes the claim.
     */
    public const STATE_REBUILD = 'rebuild';

    /** A leaver's claim no payroll will ever take: their last payroll can no longer be redone. */
    public const STATE_OUTSIDE = 'outside';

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
     * run takes them all, as a final pay run does, since there is no next run for them. If
     * that last payroll already holds their payslip without the claim, `state` says whether
     * it can still be redone (rebuild) or not (outside); stateText() words every state.
     * `leaverDay` is the last working day (Y-m-d) only when it gave `due` an earlier month
     * than the submission date does, else null. `finalPay` is true when no monthly run takes the
     * claim any more and only the leaver's own final pay run, not made yet, will: it says
     * which run, and changes nothing about which month or state the claim has.
     *
     * @param  Collection<int, Claim>  $claims
     * @return array<int, array{period: string, due: string, late: bool, state: string, run: PayrollRun|null, leaverDay: string|null, finalPay: bool}>
     */
    public static function forClaims(Collection $claims): array
    {
        $claims = $claims->unique('id');
        if ($claims->isEmpty()) {
            return [];
        }

        $runByClaim = [];
        Payslip::with('payrollRun:id,period,kind,label,status,payment_date,finalized_at')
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
        $leaverDay = self::leaverDays($claims->pluck('employee_id')->unique()->values()->all());
        $leaverMonth = array_map(fn (string $day) => substr($day, 0, 7), $leaverDay);
        // Leavers no monthly run includes any more: their last payroll decides.
        $gone = array_diff(array_keys($leaverMonth), self::stillOnMonthlyPayroll(array_keys($leaverMonth)));
        $lastPayroll = self::lastPayrolls($gone);
        $out = [];
        foreach ($claims as $claim) {
            $run = $runByClaim[$claim->id] ?? null;
            $due = self::periodFor($claim->created_at ?? $claim->date, $cutoffDay);
            // Set only when the leaver rule gave an earlier month than the submission date does.
            $byLeaving = null;
            if (isset($leaverMonth[$claim->employee_id]) && $leaverMonth[$claim->employee_id] < $due) {
                $due = $leaverMonth[$claim->employee_id];
                $byLeaving = $leaverDay[$claim->employee_id];
            }
            $period = $run?->period;
            $state = $run === null ? self::STATE_WAITING : ($claim->status === 'paid' ? self::STATE_PAID : self::STATE_IN_PAYROLL);
            $finalPay = false;
            if ($period === null) {
                if (! in_array($claim->status, ['submitted', 'verified', 'approved'], true)) {
                    continue;
                }
                $holder = $lastPayroll[$claim->employee_id] ?? null;
                // Only a final run, or the monthly run of their leaving month (or later), is
                // their last payroll. An earlier month's payslip is not: a final pay run for the
                // leaving month can still be made, and it takes the claim.
                $isLast = $holder !== null && ($holder->kind === 'final' || $holder->period >= $leaverMonth[$claim->employee_id]);
                if ($isLast) {
                    // Their last payroll already holds their payslip, without this claim.
                    $period = $holder->period;
                    $state = self::canBeRedone($holder) ? self::STATE_REBUILD : self::STATE_OUTSIDE;
                } elseif (in_array((int) $claim->employee_id, $gone, true)) {
                    // Gone from the monthly payroll with no last payroll yet: their final pay run
                    // for the leaving month will take it.
                    $period = $leaverMonth[$claim->employee_id];
                    $finalPay = true;
                } else {
                    // Still on the monthly payroll, the next run takes all a leaver's claims.
                    $period = self::nextOpen(max($due, $floor), $taken);
                }
            }
            // Its own month's run exists and was created before the claim was approved (or
            // while it still waits): that run could not take it. A leaver has no later run to move to.
            $dueRunAt = $taken[$due] ?? null;
            $late = $period > $due && array_key_exists($due, $taken)
                && ($claim->approved_at === null || $dueRunAt === null || $claim->approved_at->gte($dueRunAt));
            $out[$claim->id] = ['period' => $period, 'due' => $due, 'late' => $late, 'state' => $state, 'run' => $run, 'leaverDay' => $byLeaving, 'finalPay' => $finalPay];
        }

        return $out;
    }

    /**
     * The line every claims view shows for a claim no payroll will simply take, as
     * [English, Malay], or null when the payroll month says it all.
     *
     * @param  array{period: string, state: string}  $entry  one forClaims() entry
     * @return array{0: string, 1: string}|null
     */
    public static function stateText(array $entry): ?array
    {
        $month = CarbonImmutable::createFromFormat('!Y-m', $entry['period']);

        return match ($entry['state']) {
            // Neutral on purpose: a later run may still take the claim (a paid run deleted and
            // created again, a final run after the last day moves), and HR has no way to mark a
            // claim paid by hand, so paying it separately could pay it twice.
            self::STATE_OUTSIDE => ['Not in any payroll: HR to check', 'Tiada dalam mana-mana gaji: HR perlu semak'],
            self::STATE_REBUILD => [
                'HR to delete and recreate the '.$month->format('F Y').' payroll',
                'HR perlu padam dan buat semula gaji '.$month->locale('ms')->translatedFormat('F Y'),
            ],
            default => null,
        };
    }

    /**
     * Claim ids in $map that no payroll holds or will take as things stand (STATE_OUTSIDE),
     * for a count on the HR view.
     *
     * @param  array<int, array{state: string}>  $map  forClaims() output
     * @return list<int>
     */
    public static function outsidePayroll(array $map): array
    {
        return array_keys(array_filter($map, fn (array $entry) => $entry['state'] === self::STATE_OUTSIDE));
    }

    /**
     * Of $employeeIds, those a new monthly run still includes: the same allowlist as
     * PayrollController::createRun() (not archived or resigned, still employed, never paid
     * out in a final run). Keep the two alike.
     *
     * @param  list<int>  $employeeIds
     * @return list<int>
     */
    private static function stillOnMonthlyPayroll(array $employeeIds): array
    {
        return Employee::active()->whereIn('id', $employeeIds)
            ->whereIn('status', ['active', 'probation', 'on_leave'])->whereNull('final_pay_run_id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Each leaver's last payroll: the run holding their payslip, a final pay run first,
     * else the latest monthly run.
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, PayrollRun>
     */
    private static function lastPayrolls(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }
        $last = [];
        Payslip::with('payrollRun:id,period,kind,label,status,paid_at')
            ->whereIn('employee_id', array_values($employeeIds))
            ->whereHas('payrollRun', fn ($r) => $r->whereIn('kind', ['monthly', 'final']))
            ->get(['id', 'employee_id', 'payroll_run_id'])
            ->each(function (Payslip $payslip) use (&$last) {
                $run = $payslip->payrollRun;
                $current = $last[$payslip->employee_id] ?? null;
                $better = $current === null
                    || ($run->kind === 'final' && $current->kind !== 'final')
                    || ($run->kind === $current->kind && $run->period > $current->period);
                if ($better) {
                    $last[$payslip->employee_id] = $run;
                }
            });

        return $last;
    }

    /**
     * Whether HR can still redo $run the ordinary way: a draft is deleted and created again,
     * and a finalised run is first unlocked, which PayrollController::unlockRun() refuses once
     * it is marked paid, filed with an agency, or a later month is finalised. Keep the two alike.
     */
    private static function canBeRedone(PayrollRun $run): bool
    {
        if ($run->status === 'draft') {
            return true;
        }

        return $run->paid_at === null
            && ! PayrollSubmission::where('payroll_run_id', $run->id)->whereNotNull('submitted_at')->exists()
            && ! PayrollRun::where('period', '>', $run->period)->where('status', 'finalized')->exists();
    }

    /**
     * The month (Y-m) of each leaver's last working day, for claims: the month of
     * leaverDays(). The one source for both the status line and which claims a monthly run
     * takes, so the two always agree. (Salary proration reads only cases inside the run
     * month; that is apart.)
     *
     * @param  list<int>  $employeeIds
     * @return array<int, string>
     */
    public static function leaverMonths(array $employeeIds): array
    {
        return array_map(fn (string $day) => substr($day, 0, 7), self::leaverDays($employeeIds));
    }

    /**
     * Each leaver's last working day (Y-m-d): the employee record's own, else the latest
     * open or completed offboarding case's, in any month.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, string>
     */
    public static function leaverDays(array $employeeIds): array
    {
        $days = Employee::whereIn('id', $employeeIds)->whereNotNull('last_working_day')->get(['id', 'last_working_day'])
            ->mapWithKeys(fn (Employee $e) => [$e->id => $e->last_working_day->format('Y-m-d')])->all();
        OffboardingCase::whereIn('employee_id', array_diff($employeeIds, array_keys($days)))
            ->whereIn('status', ['in_progress', 'completed'])->whereNotNull('last_day')
            // The raw Y-m-d column (toBase keeps the tenant scope), latest case last.
            ->orderBy('last_day')->toBase()->get(['employee_id', 'last_day'])
            ->each(function (object $case) use (&$days) {
                $days[(int) $case->employee_id] = substr((string) $case->last_day, 0, 10);
            });

        return $days;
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
