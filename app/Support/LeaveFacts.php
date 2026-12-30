<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What HR reads on a leave row without opening it (SPEC-20261230): which year's balance
 * paid for it, when it was applied and decided and by whom, and who a pending one waits
 * for. Display only: nothing here counts, charges or writes.
 *
 * Built once per page, so the rows add no queries: the leave types, and the Annual
 * balances of the people given, are loaded here. Rows need employee, leaveType,
 * parts.leaveType and the actor relations loaded; pending rows employee.reportsTo and
 * employee.additionalManagers.
 */
final class LeaveFacts
{
    /** @var Collection<int, LeaveType> */
    private Collection $types;

    private ?int $annualTypeId;

    /** @var Collection<string, LeaveBalance> keyed "employee:year" */
    private Collection $annual;

    /** @param  iterable<int>  $employeeIds  whose Annual balances the page shows */
    public function __construct(iterable $employeeIds = [])
    {
        $this->types = LeaveType::all()->keyBy('id');
        // The type the others spend (Emergency spends Annual), else the one named Annual,
        // as Employee::annualLeaveRow() picks it.
        $drawnDown = $this->types->pluck('deducts_from_leave_type_id')->filter()->first();
        $this->annualTypeId = $drawnDown ?? $this->types->first(fn (LeaveType $t) => str_starts_with(mb_strtolower($t->name), 'annual'))?->id;

        $ids = collect($employeeIds)->filter()->unique()->values();
        $this->annual = $ids->isEmpty() || $this->annualTypeId === null ? collect() : LeaveBalance::query()
            ->whereIn('employee_id', $ids)->where('leave_type_id', $this->annualTypeId)
            ->whereIn('year', [now()->year, now()->year + 1])->get()
            ->keyBy(fn (LeaveBalance $b) => $b->employee_id.':'.$b->year);
    }

    /**
     * Which balance paid for an approved request, its split parts included: "Annual 2026",
     * "Unpaid", or "Annual · 2026: 2 days, 2027: 3 days". Approved before charges were
     * recorded (charged null) means it came off the 2026 balance, unless it ended before
     * 2026: then no balance is named. `early` marks 2027 leave the old code took from 2026
     * (LeaveLedger::paidFromLegacyYear). Null when not approved or no balance is known.
     *
     * @return array{en: string, ms: string, early: bool}|null
     */
    public function fromBalance(LeaveRequest $request): ?array
    {
        if ($request->status !== 'approved') {
            return null;
        }

        /** @var array<string, array{type: ?LeaveType, year: ?int, kind: string, days: float}> $buckets */
        $buckets = [];
        $early = false;
        $add = function (string $kind, ?LeaveType $type, ?int $year, float $days) use (&$buckets): void {
            $key = $kind.':'.($type->id ?? '').':'.($year ?? '');
            $buckets[$key] ??= ['type' => $type, 'year' => $year, 'kind' => $kind, 'days' => 0.0];
            $buckets[$key]['days'] += $days;
        };

        foreach ($request->wholeRequest()->where('status', 'approved') as $part) {
            $type = $part->leaveType;
            $balanceType = $type ? $this->balanceType($type) : null;
            $early = $early || LeaveLedger::paidFromLegacyYear($part, $balanceType);
            $entries = $part->charged;
            if ($entries === null && $part->date_to->year < LeaveLedger::LEGACY_YEAR) {
                // Ended before the per-year balances: which year's balance paid is not known.
                continue;
            }
            if ($entries === null && $type !== null && ! $type->is_unpaid) {
                // Approved before charges were recorded: off the 2026 balance (a granted quota has no year).
                $entries = $type->is_hr_granted_only ? [[$type->id, null, (float) $part->days]]
                    : ($balanceType ? [[$balanceType->id, LeaveLedger::LEGACY_YEAR, (float) $part->days]] : []);
            }
            if (empty($entries)) {
                $add($type?->is_unpaid ? 'unpaid' : 'none', null, null, (float) $part->days);

                continue;
            }
            foreach ($entries as [$typeId, $year, $days]) {
                $add('paid', $this->types->get($typeId) ?? $balanceType, $year, (float) $days);
            }
        }

        if ($buckets === []) {
            return null;
        }

        $label = function (array $b, string $lang): string {
            return match ($b['kind']) {
                'unpaid' => $lang === 'en' ? 'Unpaid' : 'Tanpa gaji',
                'none' => $lang === 'en' ? 'No balance used' : 'Tiada baki digunakan',
                default => trim(($lang === 'en' ? LeaveType::bareName($b['type']->name ?? '') : LeaveType::malayName($b['type']->name ?? '')).' '.($b['year'] ?? '')),
            };
        };
        $days = fn (float $n, string $lang) => self::num($n).' '.($lang === 'en' ? ($n == 1 ? 'day' : 'days') : 'hari');

        $text = function (string $lang) use ($buckets, $label, $days): string {
            if (count($buckets) === 1) {
                return $label(reset($buckets), $lang);
            }
            // One balance type across the years: name it once, then each year's days.
            $paid = collect($buckets)->where('kind', 'paid');
            $oneType = $paid->isNotEmpty() && $paid->every(fn ($b) => $b['year'] !== null)
                && $paid->pluck('type.id')->unique()->count() === 1;
            $parts = collect($buckets)->map(fn ($b) => ($oneType && $b['kind'] === 'paid' ? (string) $b['year'] : $label($b, $lang)).': '.$days($b['days'], $lang));

            return ($oneType ? $label(['kind' => 'paid', 'type' => $paid->first()['type'], 'year' => null], $lang).' · ' : '').$parts->implode(', ');
        };

        return ['en' => $text('en'), 'ms' => $text('ms'), 'early' => $early];
    }

    /** True for 2027 leave the old code took from 2026, any split part included. */
    public function paidFromLegacyYear(LeaveRequest $request): bool
    {
        return $request->wholeRequest()->contains(fn (LeaveRequest $part) => LeaveLedger::paidFromLegacyYear(
            $part, $part->leaveType ? $this->balanceType($part->leaveType) : null));
    }

    /**
     * How a settled request was decided: approved, declined or cancelled, when and by whom.
     * Only the applicant can cancel, so a cancel is theirs.
     *
     * @return array{en: string, ms: string, at: ?Carbon, by: ?string}|null
     */
    public function decision(LeaveRequest $request): ?array
    {
        return match ($request->status) {
            'approved' => ['en' => 'Approved', 'ms' => 'Diluluskan', 'at' => $request->approved_at, 'by' => $request->approvedBy?->name],
            'rejected' => ['en' => 'Declined', 'ms' => 'Ditolak', 'at' => $request->rejected_at, 'by' => $request->rejectedBy?->name],
            'cancelled' => ['en' => 'Cancelled', 'ms' => 'Dibatalkan', 'at' => $request->updated_at, 'by' => $request->employee?->display_name],
            default => null,
        };
    }

    /**
     * Who a pending request waits for, by name: its superior(s) until verified, then
     * management. With no live superior it says so and what HR can do.
     *
     * @return array{en: string, ms: string, stuck: bool, hintEn?: string, hintMs?: string}|null
     */
    public function waitingFor(LeaveRequest $request, ?int $viewerId = null): ?array
    {
        if ($request->status === 'verified') {
            return ['en' => 'Waiting for management', 'ms' => 'Menunggu pengurusan', 'stuck' => false];
        }
        if ($request->status !== 'submitted') {
            return null;
        }

        $verifiers = $this->verifiers($request);
        if ($verifiers->isNotEmpty()) {
            $names = fn (string $you) => $verifiers->map(fn (Employee $m) => $m->id === $viewerId ? $you : $m->name)->implode(', ');

            return ['en' => 'Waiting for '.$names('you'), 'ms' => 'Menunggu '.$names('anda'), 'stuck' => false];
        }

        $left = $request->employee?->reportsTo;

        return $left !== null ? [
            'en' => "Superior {$left->name} has left.", 'ms' => "Penyelia {$left->name} sudah tiada.", 'stuck' => true,
            'hintEn' => 'HR: set a new Reports to on their profile.', 'hintMs' => 'HR: tetapkan Melapor kepada yang baharu di profil mereka.',
        ] : [
            'en' => 'No superior recorded.', 'ms' => 'Tiada penyelia direkodkan.', 'stuck' => true,
            'hintEn' => 'HR: set Reports to on their profile.', 'hintMs' => 'HR: tetapkan Melapor kepada di profil mereka.',
        ];
    }

    /**
     * The live superiors a submitted request waits for (Employee::verifiers()).
     *
     * @return Collection<int, Employee>
     */
    public function verifiers(LeaveRequest $request): Collection
    {
        return $request->employee?->verifiers() ?? collect();
    }

    /**
     * The person's Annual balance this year and next, the rows that exist: [year => row].
     *
     * @return array<int, LeaveBalance>
     */
    public function annualBalances(int $employeeId): array
    {
        $out = [];
        foreach ([now()->year, now()->year + 1] as $year) {
            if ($row = $this->annual->get($employeeId.':'.$year)) {
                $out[$year] = $row;
            }
        }

        return $out;
    }

    private function balanceType(LeaveType $type): ?LeaveType
    {
        return $type->deducts_from_leave_type_id ? $this->types->get($type->deducts_from_leave_type_id) : $type;
    }

    public static function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1), '0'), '.');
    }
}
