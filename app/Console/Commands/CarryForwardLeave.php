<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Services\LeaveLedger;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Year-boundary leave rollover (1 January).
 *
 * Every yearly leave type a person held last year gets this year's row: the year's
 * entitlement from the rules (an accruing type starts at 0 and earns it monthly), plus
 * last year's unused days up to the type's max_carry_forward. Anything above the cap
 * expires; a null max_carry_forward means nothing carries. Last year's row is kept as
 * it was, so that year's history stays readable. HR-granted quota (Replacement) has no
 * year and is not touched. Idempotent: a row already rolled over is skipped.
 *
 * Tenant-aware: sets the active tenant per loop, the same approach the seeders use.
 */
class CarryForwardLeave extends Command
{
    protected $signature = 'leave:carry-forward';

    protected $description = 'Open this year\'s leave balances from the rules, carry unused days up to the cap and expire the rest (run at year start).';

    public function handle(CurrentTenant $context): int
    {
        $year = now()->year;
        $expiredTotal = 0.0;
        $opened = 0;
        $failed = 0;

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $context->set($tenant);
            [$openedBefore, $expiredBefore, $failedBefore] = [$opened, $expiredTotal, $failed];

            try {
                $types = LeaveType::query()
                    ->where('is_hr_granted_only', false)
                    ->whereNull('deducts_from_leave_type_id')
                    ->get()->keyBy('id');

                $lastYear = LeaveBalance::query()
                    ->whereIn('leave_type_id', $types->keys())
                    ->where('year', $year - 1)->where('opted_out', false)
                    ->whereIn('employee_id', Employee::active()->select('id'))
                    ->with('employee')
                    ->orderBy('id')
                    ->get();

                foreach ($lastYear as $previous) {
                    $type = $types->get($previous->leave_type_id);

                    // One person at a time, each in its own transaction with their lock
                    // taken first (see LeaveLedger::lockPerson): a deadlock is retried,
                    // and one person failing is reported without stopping the rest.
                    try {
                        $carried = DB::transaction(function () use ($previous, $type, $year): ?float {
                            LeaveLedger::lockPerson($previous->employee_id);
                            $done = LeaveBalance::where('employee_id', $previous->employee_id)->where('leave_type_id', $type->id)
                                ->where('year', $year)->whereNotNull('carried_forward')->exists();
                            $row = LeaveLedger::rowFor($previous->employee, $type, $year);

                            return $done || $row === null ? null : (float) $row->carried_forward;
                        }, LeaveLedger::ATTEMPTS);
                    } catch (\Throwable $e) {
                        report($e);
                        $failed++;
                        $this->error("Carry-forward failed for {$previous->employee->name} ({$type->name}): {$e->getMessage()}");

                        continue;
                    }

                    if ($carried === null) {
                        continue;
                    }
                    $expiredTotal += max(0.0, (float) $previous->balance - $carried);
                    $opened++;
                }

                $this->tellHr($tenant, $year, $opened - $openedBefore, $expiredTotal - $expiredBefore, $failed - $failedBefore);
            } catch (\Throwable $e) {
                // Isolate per-tenant failures so one tenant's error can't abort the
                // year-boundary run for the rest.
                report($e);
                $this->error("Carry-forward failed for tenant {$tenant->id}: {$e->getMessage()}");
            }
        }

        $context->set(null);

        $this->info("Carry-forward complete: {$opened} balance(s) opened for {$year}, ".rtrim(rtrim(number_format($expiredTotal, 2), '0'), '.').' day(s) expired.'
            .($failed > 0 ? " {$failed} failed: run it again, it only opens what is still missing." : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * One bell per HR user with this company's result, so HR knows the year opened without
     * a server log. A rerun that opens nothing sends nothing; a different result is a new bell.
     */
    private function tellHr(Tenant $tenant, int $year, int $opened, float $expired, int $failed): void
    {
        if ($opened === 0 && $failed === 0) {
            return;
        }

        $days = rtrim(rtrim(number_format($expired, 2), '0'), '.');
        $body = "{$opened} balances opened, {$days} days expired. · {$opened} baki dibuka, {$days} hari luput.";
        if ($failed > 0) {
            $body .= " {$failed} failed: ask IT to run it again. · {$failed} gagal: minta IT jalankan semula.";
        }

        AppNotification::sendMany(
            $tenant->users()->wherePivot('role', 'hr')->pluck('users.id'),
            $failed > 0 ? "Leave carry-forward {$year} needs a rerun · Bawa ke hadapan cuti {$year} perlu diulang" : "Leave carried into {$year} · Cuti dibawa ke {$year}",
            $body,
            route('app.screen', ['screen' => 'leave-setup', 'tab' => 'balances']),
            "leave-carry-forward-{$tenant->id}-{$year}-{$opened}-{$failed}",
        );
    }
}
