<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Services\LeaveLedger;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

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

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $context->set($tenant);

            try {
                $types = LeaveType::query()
                    ->where('is_hr_granted_only', false)
                    ->whereNull('deducts_from_leave_type_id')
                    ->get()->keyBy('id');

                $lastYear = LeaveBalance::query()
                    ->whereIn('leave_type_id', $types->keys())
                    ->where('year', $year - 1)
                    ->whereIn('employee_id', Employee::active()->select('id'))
                    ->with('employee')
                    ->orderBy('id')
                    ->get();

                foreach ($lastYear as $previous) {
                    $type = $types->get($previous->leave_type_id);
                    $row = LeaveLedger::rowFor($previous->employee, $type, $year);
                    if ($row === null) {
                        continue;
                    }

                    $expiredTotal += max(0.0, (float) $previous->balance - (float) $row->carried_forward);
                    $opened++;
                }
            } catch (\Throwable $e) {
                // Isolate per-tenant failures so one tenant's error can't abort the
                // year-boundary run for the rest.
                report($e);
                $this->error("Carry-forward failed for tenant {$tenant->id}: {$e->getMessage()}");
            }
        }

        $context->set(null);

        $this->info("Carry-forward complete: {$opened} balance(s) opened for {$year}, ".rtrim(rtrim(number_format($expiredTotal, 2), '0'), '.').' day(s) expired.');

        return self::SUCCESS;
    }
}
