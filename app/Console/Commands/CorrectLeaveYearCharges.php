<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\Tenant;
use App\Services\LeaveLedger;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Corrects approved leave in the new year that the old code took from the old year's
 * balance (SPEC-20261228). Before the per-year ledger every approval came off one running
 * balance, now stamped as the 2026 row, so 1–5 January 2027 came off 2026.
 *
 * By default it only lists each request and each person's balances before and after, and
 * changes nothing. With --apply and the request ids HR agreed to, it gives those days back
 * to 2026, charges them to 2027, records the charge on the request (so a cancel later
 * returns each day to the right year, and a second run refuses it) and writes an audit row.
 * Safe before 1 January: 2027 is opened from the rules and the carry-forward is then worked
 * out from the corrected 2026 balance. After 1 January the carry is reworked as it is changed.
 */
class CorrectLeaveYearCharges extends Command
{
    public const ACTION = 'Corrected leave year (2026 → 2027)';

    protected $signature = 'leave:correct-year-charges
        {--tenant= : Company slug (default: every company)}
        {--apply : Change the records for the requests given with --request}
        {--request=* : Request id to correct (repeat for each); only with --apply}';

    protected $description = 'Lists approved 2027 leave the old code took from 2026, with balances before and after. Changes nothing unless --apply --request=ID.';

    public function handle(CurrentTenant $context): int
    {
        $apply = (bool) $this->option('apply');
        $chosen = array_values(array_unique(array_map('intval', (array) $this->option('request'))));

        if ($apply && $chosen === []) {
            $this->error('Name the requests to correct: --apply --request=ID [--request=ID …]. Run without --apply first to see the list.');

            return self::FAILURE;
        }
        if (! $apply && $chosen !== []) {
            $this->error('--request only works with --apply. Without --apply this command lists everything and changes nothing.');

            return self::FAILURE;
        }

        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->orderBy('id')->get();
        if ($tenants->isEmpty()) {
            $this->error('Unknown --tenant slug.');

            return self::FAILURE;
        }

        $failed = 0;
        $done = [];
        try {
            foreach ($tenants as $tenant) {
                $context->set($tenant);
                $candidates = $this->candidates();

                if (! $apply) {
                    $this->newLine();
                    $this->info("== {$tenant->name} ({$tenant->slug}) ==");
                    $this->listing($candidates);

                    continue;
                }

                foreach ($chosen as $id) {
                    $request = $candidates->firstWhere('id', $id);
                    if ($request === null) {
                        continue;
                    }
                    $error = $this->correct($request);
                    $done[] = $id;
                    if ($error !== null) {
                        $failed++;
                        $this->error("#{$id}: {$error}");
                    }
                }
            }
        } finally {
            $context->set(null);
        }

        if (! $apply) {
            $this->newLine();
            $this->info('Nothing was changed. To correct chosen requests: --apply --request=ID [--request=ID …]');

            return self::SUCCESS;
        }

        foreach (array_diff($chosen, $done) as $id) {
            $failed++;
            $this->error("#{$id}: not approved 2027 leave charged to 2026 (already corrected, charged by the new code, or not found). Nothing changed.");
        }

        $this->info((count($chosen) - $failed).' request(s) corrected, '.$failed.' refused.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Approved leave with days in 2027 and no recorded charge: the old code took all of it
     * from the single balance, now the 2026 row.
     *
     * @return Collection<int, LeaveRequest>
     */
    private function candidates(): Collection
    {
        $next = LeaveLedger::LEGACY_YEAR + 1;

        return LeaveRequest::with(['employee', 'leaveType'])
            ->where('status', 'approved')->whereNull('charged')
            ->whereDate('date_to', '>=', $next.'-01-01')
            ->orderBy('date_from')->orderBy('id')->get()
            ->filter(function (LeaveRequest $request) use ($next) {
                $type = $request->leaveType;
                $balanceType = $type ? LeaveLedger::balanceTypeOf($type) : null;

                return $request->employee !== null && $balanceType !== null && ! $balanceType->is_hr_granted_only
                    && ! $type->is_unpaid && $this->daysIn($request, $next) > 0;
            })->values();
    }

    private function daysIn(LeaveRequest $request, int $year): float
    {
        return min((float) $request->days, (float) (LeaveLedger::daysByYear($request)[$year] ?? 0.0));
    }

    /**
     * What correcting the request would do, nothing written.
     *
     * @return array{days: float, old: ?LeaveBalance, new: ?LeaveBalance, oldAfter: ?float, newBefore: float, newAfter: float, carryDelta: float}
     */
    private function preview(LeaveRequest $request, bool $lock = false): array
    {
        $legacy = LeaveLedger::LEGACY_YEAR;
        $balanceType = LeaveLedger::balanceTypeOf($request->leaveType);
        $days = $this->daysIn($request, $legacy + 1);
        $old = LeaveLedger::rowFor($request->employee, $balanceType, $legacy, $lock, create: false);
        $new = LeaveLedger::rowFor($request->employee, $balanceType, $legacy + 1, $lock, create: $lock);

        // Once 2027 has its carry, handing days back to 2026 raises the carry too (up to the cap).
        $carryDelta = 0.0;
        if ($old !== null && $new !== null && $new->carried_forward !== null && ! $old->opted_out) {
            $cap = (float) ($balanceType->max_carry_forward ?? 0);
            $carryDelta = min(max(0.0, (float) $old->balance + $days), $cap) - (float) $new->carried_forward;
        }
        $newBefore = (float) ($new->balance ?? 0);

        return [
            'days' => $days, 'old' => $old, 'new' => $new,
            'oldAfter' => $old ? (float) $old->balance + $days : null,
            'newBefore' => $newBefore,
            'newAfter' => $newBefore + $carryDelta - $days,
            'carryDelta' => $carryDelta,
        ];
    }

    /** @param  Collection<int, LeaveRequest>  $candidates */
    private function listing(Collection $candidates): void
    {
        $legacy = LeaveLedger::LEGACY_YEAR;
        $this->line('Approved leave in '.($legacy + 1)." that was taken from the {$legacy} balance:");
        if ($candidates->isEmpty()) {
            $this->line('  none');

            return;
        }

        $rows = $candidates->map(function (LeaveRequest $request) use ($legacy) {
            $p = $this->preview($request);
            $note = match (true) {
                $p['old'] === null => "no {$legacy} row: refused",
                $p['newAfter'] < 0 => 'short by '.$this->num(-$p['newAfter']).': refused',
                $p['carryDelta'] > 0 => 'carry +'.$this->num($p['carryDelta']),
                default => '',
            };

            return [
                $request->id,
                $request->employee->name,
                $request->leaveType->name,
                $request->date_from->toDateString().' to '.$request->date_to->toDateString(),
                $this->num($p['days']),
                $p['old'] ? $this->num((float) $p['old']->balance).' -> '.$this->num((float) $p['oldAfter']) : '-',
                ($p['new']?->exists ? '' : '(opens) ').$this->num($p['newBefore']).' -> '.$this->num($p['newAfter']),
                $note,
            ];
        })->all();

        $this->table(['Request', 'Person', 'Type', 'Dates', ($legacy + 1).' days', "{$legacy} left now -> after", ($legacy + 1).' left now -> after', 'Note'], $rows);
    }

    /** One request in its own transaction, the person locked first. Returns why it was refused, or null. */
    private function correct(LeaveRequest $candidate): ?string
    {
        $legacy = LeaveLedger::LEGACY_YEAR;

        return DB::transaction(function () use ($candidate, $legacy): ?string {
            LeaveLedger::lockPerson($candidate->employee_id);
            $request = LeaveRequest::with(['employee', 'leaveType'])->lockForUpdate()->find($candidate->id);
            if ($request === null || $request->status !== 'approved' || $request->charged !== null) {
                return 'already corrected or no longer approved. Nothing changed.';
            }

            $p = $this->preview($request, lock: true);
            if ($p['old'] === null) {
                return "{$request->employee->name} has no {$legacy} balance row to give the days back to. Nothing changed.";
            }
            if ($p['newAfter'] < 0) {
                return "{$request->employee->name}'s ".($legacy + 1).' balance cannot cover '.$this->num($p['days']).' days (short by '
                    .$this->num(-$p['newAfter']).'). HR to decide. Nothing changed.';
            }

            $balanceType = LeaveLedger::balanceTypeOf($request->leaveType);
            $oldBefore = (float) $p['old']->balance;
            // Saved through the model so the carry into the new year is reworked if it has one.
            $p['old']->update(['balance' => $oldBefore + $p['days']]);
            $new = $p['new']->fresh();
            $newBefore = (float) $new->balance;
            $new->update(['balance' => $newBefore - $p['days']]);

            $rest = (float) $request->days - $p['days'];
            $request->update(['charged' => array_values(array_filter([
                $rest > 0 ? [$balanceType->id, $legacy, $rest] : null,
                [$balanceType->id, $legacy + 1, $p['days']],
            ]))]);

            AuditLog::record(self::ACTION, mb_substr($request->employee->name.' · '.$request->leaveType->name.' #'.$request->id
                .' '.$request->date_from->format('j M Y').' – '.$request->date_to->format('j M Y')
                .' · '.$this->num($p['days']).' days moved to '.($legacy + 1)
                .' · '.$legacy.' '.$this->num($oldBefore).' → '.$this->num((float) $p['old']->fresh()->balance)
                .' · '.($legacy + 1).' '.$this->num($newBefore).' → '.$this->num((float) $new->fresh()->balance), 0, 255));

            $this->line("#{$request->id} {$request->employee->name}: ".$this->num($p['days']).' days moved from '.$legacy.' to '.($legacy + 1).'.');

            return null;
        }, LeaveLedger::ATTEMPTS);
    }

    private function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1), '0'), '.');
    }
}
