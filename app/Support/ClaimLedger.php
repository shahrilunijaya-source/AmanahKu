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
     * The status filter: one of the three steps (`waiting`, `ready`, `paid`), one stage, or
     * `unpaid` for a leaver's claims no payroll will take as it stands (ClaimPayroll's
     * outside and rebuild).
     */
    public const STATUS_FILTERS = ['waiting', 'ready', 'submitted', 'verified', 'approved', 'in_payroll', 'paid', 'rejected', 'cancelled', 'unpaid'];

    /**
     * The three steps of a payroll month, in order. Every counted claim of a month is in
     * exactly one, so the three add up to the month's total.
     */
    public const STEPS = ['waiting', 'ready', 'paid'];

    /** Each list group as HR reads it, [English, Malay], in the order the list shows them. */
    public const GROUP_NAMES = [
        'waiting' => ['Not approved yet', 'Belum lulus'],
        'ready' => ['Approved', 'Sudah lulus'],
        'paid' => ['Paid in payroll', 'Dibayar dalam gaji'],
        'unpaid' => ['Not in any payroll', 'Tiada dalam mana-mana gaji'],
        'excluded' => ['Rejected and cancelled', 'Ditolak dan dibatalkan'],
    ];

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
     * @param  array{stage: string, unpaid: bool, finalPay?: bool, stateText: array{0: string, 1: string}|null, since: CarbonImmutable|null, waitingDays: int|null, paidOn: CarbonImmutable|null}  $meta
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
            'approved' => ['chip' => self::STAGE_NAMES['approved'], 'note' => ($meta['finalPay'] ?? false)
                ? ['Waiting for '.self::firstName($c)."'s final pay", 'Tunggu gaji akhir '.self::firstName($c)] : $none],
            'submitted' => ['chip' => $manager ? ['Waiting for '.$manager, 'Menunggu '.$manager] : self::STAGE_NAMES['submitted'], 'note' => $waiting()],
            'verified' => ['chip' => self::STAGE_NAMES['verified'], 'note' => $waiting()],
            'paid' => ['chip' => $meta['paidOn'] ? ['Paid '.$day($meta['paidOn'])[0], 'Dibayar '.$day($meta['paidOn'])[1]] : self::STAGE_NAMES['paid'], 'note' => $none],
            'rejected' => ['chip' => self::STAGE_NAMES['rejected'], 'note' => $c->rejectedBy?->name ? ['by '.$c->rejectedBy->name, 'oleh '.$c->rejectedBy->name] : $none],
            'cancelled' => ['chip' => self::STAGE_NAMES['cancelled'], 'note' => self::cancelledBy($c, ['by HR, ', 'oleh HR, '], ['by the claimant', 'oleh penuntut'])],
            default => ['chip' => self::STAGE_NAMES[$meta['stage']] ?? [ucfirst($meta['stage']), ucfirst($meta['stage'])], 'note' => $none],
        };
    }

    /**
     * Who cancelled it: HR by name when HR cancelled it after approval (ClaimCorrectionController),
     * else the claimant, the only other person who can.
     *
     * @param  array{0: string, 1: string}  $hrPrefix
     * @param  array{0: string, 1: string}  $claimant
     * @return array{0: string, 1: string}
     */
    private static function cancelledBy(Claim $c, array $hrPrefix, array $claimant): array
    {
        if ($c->hr_changed_at === null) {
            return $claimant;
        }
        $name = $c->hrChangedBy->name ?? 'HR';

        return [$hrPrefix[0].$name, $hrPrefix[1].$name];
    }

    /** The claimant's first name, as the cards and rows use it ("Ravi"). */
    public static function firstName(Claim $c): string
    {
        return (string) strtok((string) ($c->employee->display_name ?? ''), ' ');
    }

    /**
     * Each full name in $names mapped to its first word, where that first word is unique
     * among them; else the full name stays.
     *
     * @param  list<string>  $names
     * @return array<string, string>
     */
    public static function shortNames(array $names): array
    {
        $names = array_values(array_unique($names));
        $first = array_map(fn (string $name) => strtok($name, ' ') ?: $name, $names);
        $counts = array_count_values($first);
        $out = [];
        foreach ($names as $i => $name) {
            $out[$name] = $counts[$first[$i]] === 1 ? $first[$i] : $name;
        }

        return $out;
    }

    /**
     * The row's one plain sentence on where the claim is now and who has to act, with one
     * tone: who holds a waiting claim and for how long (red from STUCK_DAYS), the payroll
     * that takes it, when it was paid, or who stopped it. A leaver's claim no payroll takes
     * says so, except while it still waits for approval: then the wait stays first and the
     * payroll line goes in `note` under it. Each line is [English, Malay].
     *
     * @param  array{stage: string, unpaid: bool, finalPay?: bool, payState?: string|null, runKind?: string|null, runFinalized?: bool, payDate?: CarbonImmutable|null, stateText: array{0: string, 1: string}|null, waitingDays: int|null, stuck: bool, month: string|null, paidOn: CarbonImmutable|null}  $meta
     * @param  array<string, string>  $short  shortNames() of the managers shown
     * @return array{text: array{0: string, 1: string}, tone: string, note: array{0: string, 1: string}|null}
     */
    public static function nowLine(Claim $c, array $meta, bool $payrollAllowed = true, array $short = []): array
    {
        $days = $meta['waitingDays'] ?? 0;
        $dayWord = [$days.' '.($days === 1 ? 'day' : 'days'), $days.' hari'];
        $month = fn (string $period) => [
            CarbonImmutable::createFromFormat('!Y-m', $period)->format('F'),
            CarbonImmutable::createFromFormat('!Y-m', $period)->locale('ms')->translatedFormat('F'),
        ];
        $waitTone = $meta['stuck'] ? 'error' : 'amber';
        // Which pay: a leaver's final pay, or the month's ("December pay" / "gaji Disember").
        $pay = fn (array $m) => ($m['runKind'] ?? null) === 'final' ? 'final pay' : $month((string) $m['month'])[0].' pay';
        $payMs = fn (array $m) => ($m['runKind'] ?? null) === 'final' ? 'gaji akhir' : 'gaji '.$month((string) $m['month'])[1];
        $note = match (true) {
            ! $meta['unpaid'] => null,
            // Shown under a claim still waiting for approval: redoing the pay takes it only once approved.
            ($meta['payState'] ?? null) === ClaimPayroll::STATE_REBUILD && $meta['month'] !== null => [
                'Approve first, then redo the '.$month($meta['month'])[0].' pay', 'Luluskan dahulu, kemudian buat semula gaji '.$month($meta['month'])[1]],
            default => $meta['stateText'],
        };
        $line = fn (array $text, string $tone, ?array $note = null) => ['text' => $text, 'tone' => $tone, 'note' => $note];
        $manager = $c->employee?->reportsTo?->display_name;
        $manager = $manager === null ? null : ($short[$manager] ?? $manager);

        return match (true) {
            $meta['stage'] === 'submitted' => $line($manager
                ? ['Waiting for '.$manager.' to verify, '.$dayWord[0], 'Tunggu '.$manager.' sahkan, '.$dayWord[1]]
                : ['Waiting for the manager to verify, '.$dayWord[0], 'Tunggu pengurus sahkan, '.$dayWord[1]], $waitTone, $note),
            $meta['stage'] === 'verified' => $line(['Waiting for management to approve, '.$dayWord[0], 'Tunggu pengurusan lulus, '.$dayWord[1]], $waitTone, $note),
            // The row says what to do; how to do it is in the opened row (details()).
            $meta['unpaid'] && ($meta['payState'] ?? null) === ClaimPayroll::STATE_REBUILD && $meta['month'] !== null => $line(
                ['Redo the '.$month($meta['month'])[0].' pay', 'Buat semula gaji '.$month($meta['month'])[1]], 'error'),
            $meta['unpaid'] && $meta['stateText'] !== null => $line($meta['stateText'], 'error'),
            // A leaver's final pay takes it, and HR has not made that run yet.
            $meta['stage'] === 'approved' && $payrollAllowed && ($meta['finalPay'] ?? false) => $line(
                ['Waiting for '.self::firstName($c)."'s final pay. HR to make it.", 'Tunggu gaji akhir '.self::firstName($c).'. HR perlu buat gaji akhir.'], 'amber'),
            $meta['stage'] === 'approved' && $payrollAllowed && $meta['month'] !== null => $line(
                ['Goes into '.$month($meta['month'])[0].' pay', 'Masuk gaji '.$month($meta['month'])[1]], 'info'),
            $meta['stage'] === 'approved' => $line(['Approved, to be paid', 'Diluluskan, menunggu bayaran'], 'info'),
            // In a finalised run whose pay date has not come yet, or has none stored.
            $meta['stage'] === 'in_payroll' && $meta['month'] !== null => $line(match (true) {
                // A draft, or a finalised run whose pay date has not come yet, or has none stored.
                ! ($meta['runFinalized'] ?? false) => ['In the '.$pay($meta).' draft', 'Dalam draf '.$payMs($meta)],
                ($meta['payDate'] ?? null) !== null => ['Goes into '.$pay($meta).', to be paid '.$meta['payDate']->format('j M'), 'Masuk '.$payMs($meta).', akan dibayar '.$meta['payDate']->locale('ms')->translatedFormat('j M')],
                default => [ucfirst($pay($meta)).' finalised, no pay date', ucfirst($payMs($meta)).' dimuktamadkan, tiada tarikh bayaran'],
            }, 'info'),
            $meta['stage'] === 'paid' && ($meta['runKind'] ?? null) !== null && $meta['paidOn'] !== null => $line(
                [ucfirst($pay($meta)).', paid '.$meta['paidOn']->format('j M'), ucfirst($payMs($meta)).', dibayar '.$meta['paidOn']->locale('ms')->translatedFormat('j M')], 'success'),
            $meta['stage'] === 'paid' && $meta['paidOn'] !== null => $line(
                ['Paid '.$meta['paidOn']->format('j M'), 'Dibayar '.$meta['paidOn']->locale('ms')->translatedFormat('j M')], 'success'),
            $meta['stage'] === 'paid' => $line(['Paid', 'Dibayar'], 'success'),
            $meta['stage'] === 'rejected' => $line($c->rejectedBy?->name
                ? ['Rejected by '.$c->rejectedBy->name, 'Ditolak oleh '.$c->rejectedBy->name] : ['Rejected', 'Ditolak'], 'error'),
            $meta['stage'] === 'cancelled' => $line(self::cancelledBy($c, ['Cancelled by HR, ', 'Dibatalkan oleh HR, '], ['Cancelled by the claimant', 'Dibatalkan oleh penuntut']), 'muted'),
            default => $line(self::STAGE_NAMES[$meta['stage']] ?? [ucfirst($meta['stage']), ucfirst($meta['stage'])], 'muted'),
        };
    }

    /**
     * The opened row's labelled lines, above the timeline: everything the four columns
     * leave out. Lines that have nothing to say are left out. Each value is [English, Malay].
     *
     * @param  array{stage: string, unpaid: bool, finalPay?: bool, hasPayroll: bool, month: string|null, payNote: array{0: string, 1: string}|null, stateText?: array{0: string, 1: string}|null, paidByFinal?: bool}  $meta
     * @return list<array{label: array{0: string, 1: string}, value: array{0: string, 1: string}, key: string}>
     */
    public static function details(Claim $c, array $meta, bool $payrollAllowed = true): array
    {
        $day = fn ($d) => [$d->format('j M Y'), $d->locale('ms')->translatedFormat('j M Y')];
        $lines = [['key' => 'date', 'label' => ['Claim date', 'Tarikh tuntutan'], 'value' => $day($c->date)]];
        if ($c->verifiedBy?->name) {
            $lines[] = ['key' => 'verified', 'label' => ['Verified by', 'Disahkan oleh'], 'value' => [$c->verifiedBy->name, $c->verifiedBy->name]];
        }
        if (in_array($meta['stage'], ['approved', 'in_payroll', 'paid'], true)) {
            $approver = $c->approvedBy->name ?? null;
            $lines[] = ['key' => 'approved', 'label' => ['Approved by', 'Diluluskan oleh'], 'value' => [$approver ?? 'Management', $approver ?? 'Pengurusan']];
        }
        $lines[] = ['key' => 'receipt', 'label' => ['Receipt', 'Resit'], 'value' => $c->receipt_path
            ? [$c->receipt_name ?: 'Attached', $c->receipt_name ?: 'Dilampirkan'] : ['None attached', 'Tiada dilampirkan']];
        if ($payrollAllowed && $meta['hasPayroll'] && ! $meta['unpaid'] && $meta['month'] !== null) {
            $m = CarbonImmutable::createFromFormat('!Y-m', $meta['month']);
            $lines[] = ['key' => 'month', 'label' => ['Payroll month', 'Bulan gaji'], 'value' => [$m->format('F Y'), $m->locale('ms')->translatedFormat('F Y')]];
        }
        if ($meta['paidByFinal'] ?? false) {
            $lines[] = ['key' => 'final-pay', 'label' => ['Paid in', 'Dibayar dalam'], 'value' => [
                'Their own final pay on leaving, apart from the monthly pay', 'Gaji akhir semasa berhenti, berasingan daripada gaji bulanan']];
        }
        if ($payrollAllowed && ($meta['finalPay'] ?? false)) {
            $first = self::firstName($c);
            $lines[] = ['key' => 'final-pay', 'label' => ['Paid in', 'Dibayar dalam'], 'value' => [$first."'s final pay, not made yet", 'Gaji akhir '.$first.', belum dibuat']];
            $lines[] = ['key' => 'hr-does', 'label' => ['What HR does', 'Tindakan HR'], 'value' => ['Make '.$first."'s final pay", 'Buat gaji akhir '.$first]];
        }
        if ($meta['unpaid'] && ($meta['stateText'] ?? null) !== null) {
            $lines[] = ['key' => 'hr-does', 'label' => ['What HR does', 'Tindakan HR'], 'value' => $meta['stateText']];
        }
        if ($payrollAllowed && $meta['payNote'] !== null) {
            $lines[] = ['key' => 'moved', 'label' => ['Why this month', 'Sebab bulan ini'], 'value' => $meta['payNote']];
        }

        return $lines;
    }

    /**
     * @return array{
     *     filters: array{pm: string, status: string, type: string, q: string},
     *     months: list<string>,
     *     thisPeriod: string,
     *     nextPeriod: string,
     *     focusPeriod: string,
     *     shortNames: array<string, string>,
     *     summary: array{
     *         unpaid: array{amount: float, count: int, people: list<array{name: string, amount: float, count: int, redo: string|null, approved: bool}>},
     *         finalPay: list<array{name: string, first: string, amount: float, count: int, month: string}>,
     *         otherWaiting: array{amount: float, count: int, months: array<string, array{count: int, amount: float}>},
     *     },
     *     flow: array{
     *         period: string,
     *         steps: array{
     *             waiting: array{amount: float, count: int, stuck: int, holders: list<array{name: array{0: string, 1: string}, count: int}>},
     *             ready: array{amount: float, count: int, finalPay: array{count: int, names: list<string>}, finalRun: array{count: int, names: list<string>}},
     *             paid: array{amount: float, count: int, runs: list<array{kind: string, period: string, name: string, date: CarbonImmutable|null}>, finals: int, monthly: int},
     *         },
     *         total: array{amount: float, count: int},
     *         run: string|null,
     *         payDate: CarbonImmutable|null,
     *         paidOut: bool,
     *         deadline: CarbonImmutable|null,
     *         prev: string|null,
     *         next: string|null,
     *     },
     *     groups: array<string, array{count: int, amount: float}>,
     *     list: Collection<int, Claim>,
     *     page: LengthAwarePaginator<int, Claim>,
     *     totals: array{amount: float, count: int, excluded: int, listAmount: float, listCount: int},
     *     byType: array<string, float>,
     *     byPerson: array<string, float>,
     *     meta: array<int, array{stage: string, step: string, fromMonth: string|null, payState: string|null, paidByFinal: bool, runKind: string|null, runFinalized: bool, payDate: CarbonImmutable|null, runId: int|null, finalPay: bool, stateText: array{0: string, 1: string}|null, payNote: array{0: string, 1: string}|null, unpaid: bool, month: string|null, hasPayroll: bool, since: CarbonImmutable|null, waitingDays: int|null, stuck: bool, paidOn: CarbonImmutable|null}>,
     *     payroll: array<int, array{period: string, due: string, late: bool, state: string, run: PayrollRun|null, leaverDay: string|null, finalPay: bool}>,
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
            'verifiedBy:id,name', 'approvedBy:id,name', 'rejectedBy:id,name', 'hrChangedBy:id,name',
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
            // Display only: a claim a finalised run marked paid counts as paid from that run's
            // pay date on. Before it, or with no pay date stored, it is still on its way (in payroll).
            $today = $now->copy()->setTimezone($tz)->toDateString();
            $paidOut = $run === null || ($run->payment_date !== null && $run->payment_date->toDateString() <= $today);
            $stage = match (true) {
                $c->status === 'approved' && $run !== null => 'in_payroll',
                $c->status === 'paid' && ! $paidOut => 'in_payroll',
                default => $c->status,
            };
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
                // The list group, and for a counted claim its step: every claim is in exactly one.
                'step' => match (true) {
                    $stateText !== null => 'unpaid',
                    in_array($stage, self::NOT_COUNTED, true) => 'excluded',
                    in_array($stage, ['submitted', 'verified'], true) => 'waiting',
                    $stage === 'paid' => 'paid',
                    default => 'ready',
                },
                // The month the submission date gave, shown small when the payroll month differs.
                'fromMonth' => $payNote === null ? null : ($dueMonth?->format('Y-m') ?? ClaimPayroll::periodFor($c->created_at ?? $c->date, $cutoffDay)),
                // A leaver's claim no payroll will take as it stands: its own line, never in a payroll total.
                'stateText' => $stateText,
                'payNote' => $payNote,
                'payState' => $pay['state'] ?? null,
                // Paid by a leaver's own final pay run, apart from the monthly pay.
                'paidByFinal' => $stage === 'paid' && $run?->kind === 'final',
                // The run holding it: its kind, whether it is finalised, and its pay date.
                'runKind' => $run?->kind,
                'runFinalized' => $run !== null && $run->finalized_at !== null,
                'payDate' => $run?->payment_date ? CarbonImmutable::instance($run->payment_date) : null,
                'runId' => $run?->id,
                'unpaid' => $stateText !== null,
                // An approved claim of a leaver no monthly run takes any more: only their own
                // final pay run, which HR has not made yet, will pay it.
                'finalPay' => $c->status === 'approved' && $stateText === null && ($pay['finalPay'] ?? false),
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

        // The months the arrows reach, newest first: the usual window, widened to every month
        // that holds a claim, so a month the page links to (Needs attention) is always there.
        $claimMonths = collect($meta)->pluck('month')->filter()->values();
        $top = max($nextPeriod, (string) ($claimMonths->max() ?? $nextPeriod));
        $bottom = min($month($nextPeriod, -(self::MONTHS_BACK + 1)), (string) ($claimMonths->min() ?? $nextPeriod));
        $months = [];
        for ($p = $top; $p >= $bottom; $p = $month($p, -1)) {
            $months[] = $p;
        }
        // The month HR acts on next: the first from this one whose monthly run is not finalised.
        $finalized = PayrollRun::where('kind', 'monthly')->where('period', '>=', $thisPeriod)->whereNotNull('finalized_at')->pluck('period')->all();
        $focusPeriod = $thisPeriod;
        while (in_array($focusPeriod, $finalized, true) && $focusPeriod < $top) {
            $focusPeriod = $month($focusPeriod, 1);
        }
        $filters = self::filters($request, $focusPeriod, $months);
        $pm = $filters['pm'];

        $counted = fn (Claim $c) => in_array($meta[$c->id]['step'], self::STEPS, true);
        $inMonth = fn (Claim $c) => $pm === 'all' || $meta[$c->id]['month'] === $pm;

        // The chosen month's payroll: its run, cut-off day and the three steps.
        $run = $pm === 'all' ? null : PayrollRun::where('kind', 'monthly')->where('period', $pm)->first(['id', 'period', 'finalized_at', 'payment_date']);
        $monthClaims = $claims->filter(fn (Claim $c) => $inMonth($c) && $counted($c));
        $steps = [];
        foreach (self::STEPS as $step) {
            $set = $monthClaims->filter(fn (Claim $c) => $meta[$c->id]['step'] === $step);
            $steps[$step] = ['amount' => round((float) $set->sum('amount'), 2), 'count' => $set->count()];
        }
        $waitingSet = $monthClaims->filter(fn (Claim $c) => $meta[$c->id]['step'] === 'waiting');
        $steps['waiting']['stuck'] = $waitingSet->filter(fn (Claim $c) => $meta[$c->id]['stuck'])->count();
        // Who each waiting claim waits for: its claimant's manager, or management. A first
        // name alone where it is unique among the managers on the page.
        $short = self::shortNames($claims->filter(fn (Claim $c) => $c->status === 'submitted')
            ->map(fn (Claim $c) => $c->employee?->reportsTo?->display_name)->filter()->values()->all());
        $steps['waiting']['holders'] = $waitingSet
            ->groupBy(fn (Claim $c) => $c->status === 'verified' ? "\0management" : ($c->employee->reportsTo->display_name ?? "\0manager"))
            ->map(fn (Collection $g, string $who) => ['name' => match ($who) {
                "\0management" => ['management', 'pengurusan'],
                "\0manager" => ['the manager', 'pengurus'],
                default => [$short[$who] ?? $who, $short[$who] ?? $who],
            }, 'count' => $g->count()])
            // Most claims first; on a tie the managers before management, then by name.
            ->sortBy([['count', 'desc'], fn (array $a, array $b) => [$a['name'][0] === 'management', $a['name'][0]] <=> [$b['name'][0] === 'management', $b['name'][0]]])
            ->values()->all();
        // The runs that paid the claims in step 3, so the card can name them: the month's pay,
        // a leaver's final pay, or several. Older claims marked paid with no run name none.
        $paidRuns = $monthClaims->filter(fn (Claim $c) => $meta[$c->id]['step'] === 'paid' && $meta[$c->id]['runId'] !== null)
            ->groupBy(fn (Claim $c) => $meta[$c->id]['runId'])
            ->map(fn (Collection $g) => [
                'kind' => (string) $meta[$g->first()->id]['runKind'],
                'period' => (string) $meta[$g->first()->id]['month'],
                'name' => self::firstName($g->first()),
                'date' => $meta[$g->first()->id]['payDate'],
            ])->values();
        $steps['paid']['runs'] = $paidRuns->all();
        $steps['paid']['finals'] = $paidRuns->where('kind', 'final')->count();
        $steps['paid']['monthly'] = $paidRuns->where('kind', '!=', 'final')->count();
        // Approved claims in step 2 that the month's pay does not take: a leaver's final pay does.
        $finalSet = $monthClaims->filter(fn (Claim $c) => $meta[$c->id]['step'] === 'ready' && $meta[$c->id]['finalPay']);
        $steps['ready']['finalPay'] = ['count' => $finalSet->count(),
            'names' => $finalSet->map(fn (Claim $c) => self::firstName($c))->unique()->values()->all()];
        // And those a leaver's final pay run already holds (a draft, or not paid out yet).
        $finalRunSet = $monthClaims->filter(fn (Claim $c) => $meta[$c->id]['step'] === 'ready' && $meta[$c->id]['runKind'] === 'final');
        $steps['ready']['finalRun'] = ['count' => $finalRunSet->count(),
            'names' => $finalRunSet->map(fn (Claim $c) => self::firstName($c))->unique()->values()->all()];
        $index = array_search($pm, $months, true);
        $flow = [
            'period' => $pm,
            'steps' => $steps,
            'total' => ['amount' => round(array_sum(array_column($steps, 'amount')), 2), 'count' => array_sum(array_column($steps, 'count'))],
            'run' => $run === null ? null : ($run->finalized_at ? 'finalized' : 'open'),
            'payDate' => $run?->payment_date ? CarbonImmutable::instance($run->payment_date) : null,
            'paidOut' => $run?->payment_date !== null && $run->finalized_at !== null && $run->payment_date->toDateString() <= $now->copy()->setTimezone($tz)->toDateString(),
            'deadline' => $pm === 'all' ? null : ClaimPayroll::deadlineFor($pm, $cutoffDay)->setTimezone($tz),
            // $months runs newest first: the later month is one place before.
            'prev' => $index === false ? null : ($months[$index + 1] ?? null),
            'next' => $index === false || $index === 0 ? null : $months[$index - 1],
        ];

        // Needs attention, whatever month is open: leavers' claims no payroll takes, and
        // claims of other months still waiting for approval.
        $unpaid = $claims->filter(fn (Claim $c) => $meta[$c->id]['unpaid']);
        $otherWaiting = $pm === 'all' ? collect() : $claims->filter(fn (Claim $c) => $meta[$c->id]['step'] === 'waiting' && $meta[$c->id]['month'] !== $pm);
        $summary = [
            'unpaid' => ['amount' => round((float) $unpaid->sum('amount'), 2), 'count' => $unpaid->count(),
                // One line per person: how much, and whether HR redoes that pay (rebuild) or checks it.
                'people' => $unpaid->groupBy('employee_id')->map(fn (Collection $g) => [
                    'name' => (string) ($g->first()->employee->display_name ?? ''),
                    'amount' => round((float) $g->sum('amount'), 2),
                    'count' => $g->count(),
                    'redo' => $g->every(fn (Claim $c) => $meta[$c->id]['payState'] === ClaimPayroll::STATE_REBUILD) ? $meta[$g->first()->id]['month'] : null,
                    // Redoing the pay takes only approved claims: with none yet, approval comes first.
                    'approved' => $g->contains(fn (Claim $c) => ! in_array($c->status, ['submitted', 'verified'], true)),
                ])->values()->all()],
            // Leavers whose approved claims wait for their own final pay run, not made yet.
            'finalPay' => $claims->filter(fn (Claim $c) => $meta[$c->id]['finalPay'])->groupBy('employee_id')->map(fn (Collection $g) => [
                'name' => (string) ($g->first()->employee->display_name ?? ''),
                'first' => self::firstName($g->first()),
                'amount' => round((float) $g->sum('amount'), 2),
                'count' => $g->count(),
                'month' => (string) $meta[$g->first()->id]['month'],
            ])->values()->all(),
            'otherWaiting' => ['amount' => round((float) $otherWaiting->sum('amount'), 2), 'count' => $otherWaiting->count(),
                'months' => $otherWaiting->groupBy(fn (Claim $c) => (string) $meta[$c->id]['month'])->sortKeys()
                    ->map(fn (Collection $g) => ['count' => $g->count(), 'amount' => round((float) $g->sum('amount'), 2)])->all()],
        ];

        $needle = mb_strtolower($filters['q']);
        $list = $claims->filter(function (Claim $c) use ($filters, $meta, $needle) {
            $m = $meta[$c->id];
            if ($filters['pm'] !== 'all' && $m['month'] !== $filters['pm']) {
                return false;
            }
            $statusMatches = match ($filters['status']) {
                '' => true,
                'waiting', 'ready', 'unpaid' => $m['step'] === $filters['status'],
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
            // By group (the three steps, then not in any payroll, then rejected and cancelled),
            // the longest wait first among the waiting, newest claim date first otherwise.
            ->sortBy([fn (Claim $a, Claim $b) => array_search($meta[$a->id]['step'], array_keys(self::GROUP_NAMES), true) <=> array_search($meta[$b->id]['step'], array_keys(self::GROUP_NAMES), true),
                fn (Claim $a, Claim $b) => ($meta[$b->id]['waitingDays'] ?? -1) <=> ($meta[$a->id]['waitingDays'] ?? -1),
                fn (Claim $a, Claim $b) => [$b->date->toDateString(), $b->id] <=> [$a->date->toDateString(), $a->id]])
            ->values();

        // A list adds up what the payroll pays: the three steps. A leaver's claim no payroll
        // takes, and rejected and cancelled claims, are listed in their own groups but not added in.
        $countedList = $list->filter($counted);
        $sumBy = fn (callable $key) => $countedList->groupBy($key)->map(fn (Collection $g) => round((float) $g->sum('amount'), 2))->sortDesc()->all();
        $groups = [];
        foreach (array_keys(self::GROUP_NAMES) as $key) {
            $set = $list->filter(fn (Claim $c) => $meta[$c->id]['step'] === $key);
            if ($set->isNotEmpty()) {
                $groups[$key] = ['count' => $set->count(), 'amount' => round((float) $set->sum('amount'), 2)];
            }
        }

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
            'focusPeriod' => $focusPeriod,
            'shortNames' => $short,
            'summary' => $summary,
            'flow' => $flow,
            'groups' => $groups,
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
    private static function filters(Request $request, string $defaultPeriod, array $months): array
    {
        // A value sent as an array (pm[]=x) is read as missing, never cast.
        $text = fn (string $key) => is_string($v = $request->query($key)) ? $v : '';
        $pm = $text('pm') !== '' ? $text('pm') : $text('claims_month');
        $status = $text('cst');
        $type = $text('ctype');

        return [
            'pm' => $pm === 'all' || in_array($pm, $months, true) ? $pm : $defaultPeriod,
            'status' => in_array($status, self::STATUS_FILTERS, true) ? $status : '',
            'type' => in_array($type, self::TYPES, true) ? $type : '',
            'q' => mb_substr(trim($text('cq')), 0, 100),
        ];
    }
}
