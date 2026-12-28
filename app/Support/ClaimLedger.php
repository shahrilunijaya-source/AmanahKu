<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Claim;
use App\Models\PayrollRun;
use App\Models\Payslip;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * The company claims ledger HR reads on the All claims tab, and its CSV export: every
 * claim of the current company, grouped by the payroll that pays it, never by claim date.
 *
 * The payroll month and the stage of each claim come only from ClaimPayroll::forClaims()
 * (the run whose payslip holds it, or the month it is due in). A rejected or cancelled
 * claim has no payroll; it is listed under the month its submission falls in
 * (ClaimPayroll::periodFor), so HR still finds it, but it is never counted in a total.
 * A leaver's claim no payroll takes is in no payroll month's total, but is in the
 * waiting-for-approval and all-months totals, since HR still owes it.
 *
 * Claims load once with their people and approvers eager-loaded, so the number of queries
 * does not grow with the number of claims. Callers check permissions first.
 */
final class ClaimLedger
{
    public const PER_PAGE = 50;

    /** Waiting this many days or more counts as stuck. */
    public const STUCK_DAYS = 5;

    /** How many months back the month picker offers. */
    public const MONTHS_BACK = 12;

    /** Statuses still on their way to payroll. */
    private const OPEN = ['submitted', 'verified', 'approved'];

    /** Stages that are not paid out and never count in a total. */
    public const NOT_COUNTED = ['rejected', 'cancelled'];

    /**
     * The status filter: one stage, `waiting` for both approval steps, or `unpaid` for a
     * leaver's claims no payroll will take as it stands (ClaimPayroll's outside and rebuild).
     */
    public const STATUS_FILTERS = ['waiting', 'submitted', 'verified', 'approved', 'in_payroll', 'paid', 'rejected', 'cancelled', 'unpaid'];

    public const TYPES = ['mileage', 'medical', 'expense', 'travel', 'other'];

    /** Each stage as HR reads it, [English, Malay]. */
    public const STAGE_NAMES = [
        'submitted' => ['Waiting for manager', 'Menunggu pengurus'],
        'verified' => ['Waiting for management', 'Menunggu pengurusan'],
        'approved' => ['Approved', 'Diluluskan'],
        'in_payroll' => ['In payroll', 'Dalam gaji'],
        'paid' => ['Paid', 'Dibayar'],
        'rejected' => ['Rejected', 'Ditolak'],
        'cancelled' => ['Cancelled', 'Dibatalkan'],
        'unpaid' => ['Not in any payroll', 'Tiada dalam mana-mana gaji'],
    ];

    /** Claim types, [English, Malay]; the stored type stays the English slug. */
    public const TYPE_NAMES = [
        'expense' => ['Expense', 'Perbelanjaan'], 'mileage' => ['Mileage', 'Mileage'], 'medical' => ['Medical', 'Perubatan'],
        'travel' => ['Travel', 'Perjalanan'], 'other' => ['Other', 'Lain-lain'],
    ];

    /**
     * The "Approved by" column: who gave final approval, and under it who verified. Empty
     * until management approves; a waiting claim's holder is in its status instead. Names
     * come from the eager-loaded relations. Each line is [English, Malay].
     *
     * @param  array{stage: string}  $meta
     * @return array{main: array{0: string, 1: string}, sub: array{0: string, 1: string}}
     */
    public static function approvedBy(Claim $c, array $meta): array
    {
        $none = ['', ''];
        $verifier = $c->verifiedBy?->name;
        $verified = $verifier ? ['Verified by '.$verifier, 'Disahkan oleh '.$verifier] : $none;

        return match ($meta['stage']) {
            'approved', 'in_payroll', 'paid' => [
                'main' => [$c->approvedBy->name ?? 'Management', $c->approvedBy->name ?? 'Pengurusan'],
                'sub' => $verifier === null && $c->verified_at === null && $c->approved_at !== null
                    ? ['Approved without manager verification', 'Diluluskan tanpa pengesahan pengurus'] : $verified,
            ],
            default => ['main' => $none, 'sub' => $verified],
        };
    }

    /**
     * The status: the chip, and a note under it. A waiting claim names who has it now and
     * since when: since it was submitted while with the manager, since the manager verified
     * it while with management. The days count from that same moment, so the red flag
     * (STUCK_DAYS or more) reads the same rule. Each line is [English, Malay].
     *
     * @param  array{stage: string, unpaid: bool, stateText: array{0: string, 1: string}|null, since: CarbonImmutable|null, waitingDays: int|null, paidOn: CarbonImmutable|null}  $meta
     * @return array{chip: array{0: string, 1: string}, note: array{0: string, 1: string}, reason: array{0: string, 1: string}}
     */
    public static function statusLine(Claim $c, array $meta): array
    {
        $none = ['', ''];
        // No payroll takes it: an approved claim says so in its chip; a claim still waiting for
        // approval keeps its waiting chip, and the reason goes under it.
        if ($meta['unpaid'] && $meta['stateText'] !== null && ! in_array($meta['stage'], ['submitted', 'verified'], true)) {
            return ['chip' => self::STAGE_NAMES['unpaid'], 'note' => $meta['stateText'], 'reason' => ['', '']];
        }
        $reason = $meta['unpaid'] && $meta['stateText'] !== null ? $meta['stateText'] : ['', ''];
        $day = fn (CarbonImmutable $d) => [$d->format('j M Y'), $d->locale('ms')->translatedFormat('j M Y')];
        $waiting = function () use ($meta, $day) {
            $days = $meta['waitingDays'] ?? 0;
            $since = $meta['since'] ? $day($meta['since']) : ['', ''];

            return ['since '.$since[0].' · '.$days.' '.($days === 1 ? 'day' : 'days'), 'sejak '.$since[1].' · '.$days.' hari'];
        };
        $manager = $c->employee?->reportsTo?->display_name;

        return ['reason' => $reason] + match ($meta['stage']) {
            'submitted' => ['chip' => $manager ? ['Waiting for '.$manager, 'Menunggu '.$manager] : self::STAGE_NAMES['submitted'], 'note' => $waiting()],
            'verified' => ['chip' => self::STAGE_NAMES['verified'], 'note' => $waiting()],
            'paid' => ['chip' => $meta['paidOn'] ? ['Paid '.$day($meta['paidOn'])[0], 'Dibayar '.$day($meta['paidOn'])[1]] : self::STAGE_NAMES['paid'], 'note' => $none],
            'rejected' => ['chip' => self::STAGE_NAMES['rejected'], 'note' => $c->rejectedBy?->name ? ['by '.$c->rejectedBy->name, 'oleh '.$c->rejectedBy->name] : $none],
            'cancelled' => ['chip' => self::STAGE_NAMES['cancelled'], 'note' => ['by the claimant', 'oleh penuntut']],
            default => ['chip' => self::STAGE_NAMES[$meta['stage']] ?? [ucfirst($meta['stage']), ucfirst($meta['stage'])], 'note' => $none],
        };
    }

    /**
     * @return array{
     *     filters: array{pm: string, status: string, type: string, q: string},
     *     months: list<string>,
     *     thisPeriod: string,
     *     nextPeriod: string,
     *     summary: array{
     *         this: array{period: string, amount: float, count: int, waiting: int, deadline: CarbonImmutable, run: string|null, payDate: CarbonImmutable|null},
     *         next: array{period: string, amount: float, count: int, waiting: int, deadline: CarbonImmutable, run: string|null, payDate: CarbonImmutable|null},
     *         waiting: array{amount: float, count: int, stuck: int},
     *         paid: array{period: string, amount: float, count: int},
     *         unpaid: array{amount: float, count: int},
     *     },
     *     list: Collection<int, Claim>,
     *     page: LengthAwarePaginator<int, Claim>,
     *     totals: array{amount: float, count: int, excluded: int, listAmount: float, listCount: int},
     *     byType: array<string, float>,
     *     byPerson: array<string, float>,
     *     meta: array<int, array{stage: string, stateText: array{0: string, 1: string}|null, payNote: array{0: string, 1: string}|null, unpaid: bool, month: string|null, hasPayroll: bool, since: CarbonImmutable|null, waitingDays: int|null, stuck: bool, paidOn: CarbonImmutable|null}>,
     *     payroll: array<int, array{period: string, due: string, late: bool, state: string, run: PayrollRun|null}>,
     * }
     */
    public static function build(Request $request): array
    {
        $tz = ClaimPayroll::TIMEZONE;
        $calendar = now()->setTimezone($tz)->format('Y-m');
        $month = fn (string $period, int $add) => CarbonImmutable::createFromFormat('!Y-m', $period)->addMonthsNoOverflow($add)->format('Y-m');
        $earliest = $month($calendar, -self::MONTHS_BACK);

        // Everything submitted inside the picker's window, everything still open whenever it
        // was submitted, and anything a run inside the window paid even if submitted earlier.
        $inRuns = Payslip::whereNotNull('claim_ids')
            ->whereHas('payrollRun', fn ($q) => $q->where('period', '>=', $earliest))
            ->pluck('claim_ids')->flatten()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $claims = Claim::with([
            'employee.department:id,name', 'employee.reportsTo:id,name,nickname',
            'verifiedBy:id,name', 'approvedBy:id,name', 'rejectedBy:id,name',
        ])
            ->where(fn ($q) => $q->where('created_at', '>=', ClaimPayroll::firstMomentAfter($month($earliest, -1)))
                ->orWhereIn('status', self::OPEN)
                ->orWhereIn('id', $inRuns))
            ->orderByDesc('date')->orderByDesc('id')
            ->get();

        $payroll = ClaimPayroll::forClaims($claims);
        $cutoffDay = ClaimPayroll::cutoffDay();
        $now = now();

        $meta = [];
        foreach ($claims as $c) {
            $pay = $payroll[$c->id] ?? null;
            $run = $pay['run'] ?? null;
            $stage = $c->status === 'approved' && $run ? 'in_payroll' : $c->status;
            $since = match ($c->status) {
                'submitted' => $c->created_at,
                'verified' => $c->verified_at ?? $c->created_at,
                default => null,
            };
            $waitingDays = $since ? (int) floor($since->diffInDays($now)) : null;
            $sinceLocal = $since ? CarbonImmutable::instance($since)->setTimezone($tz) : null;
            $paidOn = $stage === 'paid' ? ($run->payment_date ?? $c->paid_at?->copy()->setTimezone($tz)) : null;
            $stateText = $pay ? ClaimPayroll::stateText($pay) : null;
            $dueMonth = $pay && $pay['late'] ? CarbonImmutable::createFromFormat('!Y-m', $pay['due']) : null;
            $leaves = $pay && $pay['leaverDay'] !== null ? CarbonImmutable::createFromFormat('!Y-m-d', $pay['leaverDay'], $tz) : null;
            // Why a claim's payroll is not the one its submission date gives: its own month was
            // run before it was approved, or the leaver rule (ClaimPayroll::forClaims) gave it
            // the month of the last working day, and that last payroll takes it.
            $payNote = match (true) {
                $pay === null || $stateText !== null || $stage === 'paid' => null,
                $dueMonth !== null => [
                    'Moved from '.$dueMonth->format('M Y').': that payroll was made before approval',
                    'Dipindah dari '.$dueMonth->locale('ms')->translatedFormat('M Y').': gaji itu dibuat sebelum kelulusan',
                ],
                $leaves !== null && $pay['period'] === $pay['due'] => [
                    ($leaves->lt($now->copy()->setTimezone($tz)->startOfDay()) ? 'Left ' : 'Leaving ').$leaves->format('j M Y').': paid in the last payroll',
                    'Berhenti '.$leaves->locale('ms')->translatedFormat('j M Y').': dibayar dalam gaji terakhir',
                ],
                default => null,
            };
            $meta[$c->id] = [
                'stage' => $stage,
                // A leaver's claim no payroll will take as it stands: its own line, never in a payroll total.
                'stateText' => $stateText,
                'payNote' => $payNote,
                'unpaid' => $stateText !== null,
                // A claim marked paid with no payslip holding it (older data) has no payroll
                // month to name: it is listed under All months only, and in no month's total.
                'month' => $pay['period'] ?? ($c->status === 'paid' ? null : ClaimPayroll::periodFor($c->created_at ?? $c->date, $cutoffDay)),
                'hasPayroll' => $pay !== null,
                'since' => $sinceLocal,
                'waitingDays' => $waitingDays,
                'stuck' => $waitingDays !== null && $waitingDays >= self::STUCK_DAYS,
                'paidOn' => $paidOn ? CarbonImmutable::instance($paidOn) : null,
            ];
        }

        // This payroll: the calendar month, or an earlier one (never more than one back) that
        // still has claims on their way to it, e.g. on 3 January before December is run.
        $unsettled = collect($meta)->where('unpaid', false)->whereNotNull('month')->whereIn('stage', ['submitted', 'verified', 'approved', 'in_payroll'])->pluck('month');
        $thisPeriod = max($month($calendar, -1), min($calendar, $unsettled->min() ?? $calendar));
        $nextPeriod = $month($thisPeriod, 1);

        $months = collect(range(0, self::MONTHS_BACK + 1))->map(fn (int $i) => $month($nextPeriod, -$i))->all();
        $filters = self::filters($request, $thisPeriod, $months);

        $counted = fn (Claim $c) => ! in_array($meta[$c->id]['stage'], self::NOT_COUNTED, true) && ! $meta[$c->id]['unpaid'];
        $forMonth = fn (string $period) => $claims->filter(fn (Claim $c) => $meta[$c->id]['month'] === $period && $counted($c));
        // Each card says whether HR has made that month's run yet, and whether it is paid out.
        $runs = PayrollRun::where('kind', 'monthly')->whereIn('period', [$thisPeriod, $nextPeriod])
            ->get(['id', 'period', 'finalized_at', 'payment_date'])->keyBy('period');
        $card = function (string $period) use ($forMonth, $meta, $cutoffDay, $tz, $runs) {
            $set = $forMonth($period);
            $run = $runs->get($period);

            return [
                'period' => $period,
                'amount' => round((float) $set->sum('amount'), 2),
                'count' => $set->count(),
                'waiting' => $set->filter(fn (Claim $c) => in_array($meta[$c->id]['stage'], ['submitted', 'verified'], true))->count(),
                'deadline' => ClaimPayroll::deadlineFor($period, $cutoffDay)->setTimezone($tz),
                'run' => $run === null ? null : ($run->finalized_at ? 'finalized' : 'open'),
                'payDate' => $run?->payment_date ? CarbonImmutable::instance($run->payment_date) : null,
            ];
        };
        $waiting = $claims->filter(fn (Claim $c) => in_array($meta[$c->id]['stage'], ['submitted', 'verified'], true));
        $paidPeriod = $filters['pm'] === 'all' ? $thisPeriod : $filters['pm'];
        $paid = $claims->filter(fn (Claim $c) => $meta[$c->id]['stage'] === 'paid' && $meta[$c->id]['month'] === $paidPeriod);

        $unpaid = $claims->filter(fn (Claim $c) => $meta[$c->id]['unpaid']);
        $summary = [
            'unpaid' => ['amount' => round((float) $unpaid->sum('amount'), 2), 'count' => $unpaid->count()],
            'this' => $card($thisPeriod),
            'next' => $card($nextPeriod),
            'waiting' => [
                'amount' => round((float) $waiting->sum('amount'), 2),
                'count' => $waiting->count(),
                'stuck' => $waiting->filter(fn (Claim $c) => $meta[$c->id]['stuck'])->count(),
            ],
            'paid' => ['period' => $paidPeriod, 'amount' => round((float) $paid->sum('amount'), 2), 'count' => $paid->count()],
        ];

        $needle = mb_strtolower($filters['q']);
        $list = $claims->filter(function (Claim $c) use ($filters, $meta, $needle) {
            $m = $meta[$c->id];
            if ($filters['pm'] !== 'all' && $m['month'] !== $filters['pm']) {
                return false;
            }
            $statusMatches = match ($filters['status']) {
                '' => true,
                'waiting' => in_array($m['stage'], ['submitted', 'verified'], true),
                'unpaid' => $m['unpaid'],
                default => $m['stage'] === $filters['status'],
            };
            if (! $statusMatches) {
                return false;
            }
            if ($filters['type'] !== '' && $c->type !== $filters['type']) {
                return false;
            }
            if ($needle === '') {
                return true;
            }
            $hay = mb_strtolower(implode(' ', [$c->employee?->name, $c->employee?->nickname, $c->employee?->staff_id, $c->employee?->department?->name, $c->title]));

            return str_contains($hay, $needle);
        })
            // Stuck claims first, rejected and cancelled last, newest claim date first within each.
            ->sortBy([fn (Claim $a, Claim $b) => $meta[$b->id]['stuck'] <=> $meta[$a->id]['stuck'],
                fn (Claim $a, Claim $b) => in_array($meta[$a->id]['stage'], self::NOT_COUNTED, true) <=> in_array($meta[$b->id]['stage'], self::NOT_COUNTED, true),
                fn (Claim $a, Claim $b) => [$b->date->toDateString(), $b->id] <=> [$a->date->toDateString(), $a->id]])
            ->values();

        // A month's list adds up what that payroll pays, so a leaver's claim no payroll takes
        // is listed but not added in. Across all months it is still money HR owes (and may
        // still wait for approval), so it is added in: every card matches its own list.
        $countedList = $filters['pm'] === 'all'
            ? $list->reject(fn (Claim $c) => in_array($meta[$c->id]['stage'], self::NOT_COUNTED, true))
            : $list->filter($counted);
        $sumBy = fn (callable $key) => $countedList->groupBy($key)->map(fn (Collection $g) => round((float) $g->sum('amount'), 2))->sortDesc()->all();

        $pageNo = max(1, $request->integer('claims_page', 1));
        $page = new LengthAwarePaginator($list->forPage($pageNo, self::PER_PAGE)->values(), $list->count(), self::PER_PAGE, $pageNo, [
            'path' => $request->url(),
            'pageName' => 'claims_page',
        ]);
        $page->withQueryString();

        return [
            'filters' => $filters,
            'months' => $months,
            'thisPeriod' => $thisPeriod,
            'nextPeriod' => $nextPeriod,
            'summary' => $summary,
            'list' => $list,
            'page' => $page,
            'totals' => ['amount' => round((float) $countedList->sum('amount'), 2), 'count' => $countedList->count(), 'excluded' => $list->count() - $countedList->count(),
                'listAmount' => round((float) $list->sum('amount'), 2), 'listCount' => $list->count()],
            'byType' => $sumBy(fn (Claim $c) => $c->type),
            'byPerson' => $sumBy(fn (Claim $c) => $c->employee->display_name),
            'meta' => $meta,
            'payroll' => $payroll,
        ];
    }

    /**
     * The filter bar's values, each checked against what it may be. Named apart from the
     * Approvals tab's own filters (`st`, `q`) so one tab never filters the other.
     * `claims_month` is the older name of the month picker and still works.
     *
     * @param  list<string>  $months
     * @return array{pm: string, status: string, type: string, q: string}
     */
    private static function filters(Request $request, string $thisPeriod, array $months): array
    {
        $pm = (string) ($request->query('pm') ?? $request->query('claims_month') ?? '');
        $status = (string) $request->query('cst', '');
        $type = (string) $request->query('ctype', '');

        return [
            'pm' => $pm === 'all' || in_array($pm, $months, true) ? $pm : $thisPeriod,
            'status' => in_array($status, self::STATUS_FILTERS, true) ? $status : '',
            'type' => in_array($type, self::TYPES, true) ? $type : '',
            'q' => mb_substr(trim((string) $request->query('cq', '')), 0, 100),
        ];
    }
}
