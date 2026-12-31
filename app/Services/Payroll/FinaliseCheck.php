<?php

declare(strict_types=1);

namespace App\Services\Payroll;

use App\Models\Claim;
use App\Models\Employee;
use App\Models\FixedTransaction;
use App\Models\LeaveRequest;
use App\Models\OffboardingCase;
use App\Models\OvertimeRequest;
use App\Models\PayrollAbsentDecision;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Support\ClaimPayroll;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * "Before you finalise": what an open monthly run may have missed, read only. Each point is
 * a count, the names behind it and the screen to fix it on. Nothing here blocks finalizing or
 * writes anything; a fixed set of queries per run, never one per person.
 */
final class FinaliseCheck
{
    /** Request statuses still waiting for a decision (same as AbsentDays and the approval queues). */
    private const array UNDECIDED = ['submitted', 'verified'];

    public function __construct(private readonly AbsentDays $absent, private readonly PcbMissingPay $pcb) {}

    /**
     * Only the points whose count is above zero, in the spec's order.
     *
     * @return list<array{key: string, en: string, ms: string, names: list<string>, url: string|null}>
     */
    public function forRun(PayrollRun $run, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $from = CarbonImmutable::parse($run->period.'-01');
        $to = $from->endOfMonth()->startOfDay();
        $slips = $run->payslips()->with('employee')->get();
        $ids = $slips->pluck('employee_id')->all();
        $names = $slips->pluck('employee.name', 'employee_id');
        $review = route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $run->id]);
        $who = fn (Collection $rows) => $rows->map(fn ($r) => $names[$r->employee_id] ?? null)->filter()->unique()->sort()->values()->all();
        $points = [];
        // Every count is people, never records. $en is [plural, singular]: "2 people have" / "1 person has".
        $add = function (string $key, array $people, array $en, string $ms, ?string $url) use (&$points) {
            if ($people !== []) {
                $points[] = ['key' => $key, 'en' => count($people).' '.$en[count($people) === 1 ? 1 : 0], 'ms' => count($people).' '.$ms, 'names' => $people, 'url' => $url];
            }
        };
        $cutoff = ClaimPayroll::firstMomentAfter($run->period);
        // Same rule as the pull (PayrollController::pullableClaimsFor): a leaver whose last working day is in this
        // month or earlier takes every claim, whatever the cut-off, since they have no next monthly run.
        $leavers = array_keys(array_filter(ClaimPayroll::leaverMonths($ids), fn (string $month) => $month <= $run->period));
        $dueByCutoff = fn ($q) => $q->where(fn ($w) => $w->whereIn('employee_id', $leavers)->orWhereNull('created_at')->orWhere('created_at', '<', $cutoff));
        $inPeriod = fn ($q, string $column) => $q->whereBetween($column, [$from->toDateString(), $to->toDateString()]);
        $overlaps = fn ($q) => $q->where('date_from', '<=', $to->toDateString())->where('date_to', '>=', $from->toDateString());
        $used = fn (string $column) => Payslip::whereNotNull($column)->pluck($column)->flatten()->filter()->unique()->all();

        // What this month has waiting that no payslip holds: approved, unpaid claims due by the cut-off, overtime, unpaid leave.
        $waiting = [
            'claims' => Claim::whereIn('employee_id', $ids)->where('status', 'approved')->whereNull('paid_at')
                ->whereNotIn('id', $used('claim_ids'))->where($dueByCutoff)->get(['employee_id']),
            'overtime' => $inPeriod(OvertimeRequest::whereIn('employee_id', $ids)->where('status', 'approved')->whereNull('paid_at')
                ->whereNotIn('id', $used('overtime_request_ids')), 'ot_date')->get(['employee_id']),
            'unpaid' => $overlaps(LeaveRequest::whereIn('employee_id', $ids)->where('status', 'approved')->whereNull('paid_at')
                ->whereHas('leaveType', fn ($q) => $q->where('is_unpaid', true))->whereNotIn('id', $used('unpaid_leave_request_ids')))->get(['employee_id']),
        ];

        // 9. Made without a box that has records waiting: only a new draft with the box ticked takes them.
        $absentPulled = (bool) ($run->pull_options['absent'] ?? false);
        $skipped = collect([
            'fixed' => $run->pulls('fixed') ? collect() : FixedTransaction::whereIn('employee_id', $ids)->activeDuring($run->period)->whereHas('payrollItem')->get(['employee_id']),
            'claims' => $run->pulls('claims') ? collect() : $waiting['claims'],
            'overtime' => $run->pulls('overtime') ? collect() : $waiting['overtime'],
            'unpaid' => $run->pulls('unpaid') ? collect() : $waiting['unpaid'],
            'absent' => $absentPulled ? collect() : collect(array_keys($this->absent->candidates($slips->pluck('employee')->filter(), $run->period, $run->id, $today)))
                ->map(fn (int $id) => (object) ['employee_id' => $id]),
        ])->map($who)->filter();
        if ($skipped->isNotEmpty()) {
            $labels = ['fixed' => ['Monthly allowance/deduction', 'Elaun/Potongan bulanan'], 'claims' => ['Claims', 'Tuntutan'], 'overtime' => ['Overtime', 'Lebih masa'],
                'unpaid' => ['Unpaid leave', 'Cuti tanpa gaji'], 'absent' => ['Days without clock in', 'Hari tanpa clock in']];
            $list = fn (int $i, string $staff) => $skipped->map(fn (array $people, string $src) => $labels[$src][$i].' ('.count($people).' '.$staff.')')->implode(', ');
            $points[] = ['key' => 'unticked', 'url' => route('app.screen', ['screen' => 'payroll-process', 'tab' => 'monthly']),
                'names' => $skipped->flatten()->unique()->sort()->values()->all(),
                'en' => 'This draft was made without: '.$list(0, 'staff').'. To include them, delete this draft and process again with the box ticked.',
                'ms' => 'Draf ini dibuat tanpa: '.$list(1, 'staf').'. Untuk memasukkannya, padam draf ini dan proses semula dengan kotak ditanda.'];
        }

        // 1. Approved since the draft was made: every approved, unpaid claim due this month that no payslip holds.
        if ($run->pulls('claims')) {
            [$leaverClaims, $otherClaims] = $waiting['claims']->partition(fn ($c) => in_array((int) $c->employee_id, $leavers, true));
            $add('claims_late', $who($otherClaims),
                ['people have approved claims due this month that are not in this draft. They go into next month, or delete this draft and process it again.',
                    'person has approved claims due this month that are not in this draft. They go into next month, or delete this draft and process it again.'],
                'orang ada tuntutan diluluskan yang patut dibayar bulan ini tetapi tiada dalam draf ini. Ia masuk bulan depan, atau padam draf ini dan proses semula.',
                route('app.screen', 'claims-all'));
            // A leaver has no next monthly run: the only way to pay these is a new draft.
            $add('claims_late_leaver', $who($leaverClaims),
                ['leavers have approved claims not in this draft. They have no next month: delete this draft and process it again.',
                    'leaver has approved claims not in this draft. They have no next month: delete this draft and process it again.'],
                'staf yang berhenti ada tuntutan diluluskan yang tiada dalam draf ini. Mereka tiada bulan depan: padam draf ini dan proses semula.',
                route('app.screen', 'claims-all'));
        }

        // 2. Approved since a payslip was calculated: a save on that payslip pulls them.
        $add('recalculate', $who(collect()->merge($run->pulls('overtime') ? $waiting['overtime'] : [])->merge($run->pulls('unpaid') ? $waiting['unpaid'] : [])),
            ['people have a payslip that misses overtime or unpaid leave approved after it was calculated. Open the payslip, Save & recalculate.',
                'person has a payslip that misses overtime or unpaid leave approved after it was calculated. Open the payslip, Save & recalculate.'],
            'orang ada slip yang belum ambil kira lebih masa atau cuti tanpa gaji yang diluluskan selepas ia dikira. Buka slip, Simpan & kira semula.',
            $review);

        // 3. Still waiting for approval, dated in this month.
        $add('pending_leave', $who($overlaps(LeaveRequest::whereIn('employee_id', $ids)->whereIn('status', self::UNDECIDED))->get(['employee_id'])),
            ['people have leave this month still waiting for approval.', 'person has leave this month still waiting for approval.'], 'orang ada cuti bulan ini yang masih menunggu kelulusan.', route('app.screen', 'leave'));
        $add('pending_overtime', $who($inPeriod(OvertimeRequest::whereIn('employee_id', $ids)->whereIn('status', self::UNDECIDED), 'ot_date')->get(['employee_id'])),
            ['people have overtime this month still waiting for approval.', 'person has overtime this month still waiting for approval.'], 'orang ada lebih masa bulan ini yang masih menunggu kelulusan.', route('app.screen', 'overtime'));
        $add('pending_claims', $who(Claim::whereIn('employee_id', $ids)->whereIn('status', self::UNDECIDED)->where($dueByCutoff)->get(['employee_id'])),
            ['people have claims due this month still waiting for approval.', 'person has claims due this month still waiting for approval.'], 'orang ada tuntutan bulan ini yang masih menunggu kelulusan.', route('app.screen', 'approvals-claims'));

        // 4. Days of the period attendance cannot count yet.
        $firstUncounted = ($this->absent->lastDayCounted($run->period, $today) ?? $from->subDay())->addDay();
        if ($firstUncounted->lte($to)) {
            $span = fn (string $locale) => $firstUncounted->equalTo($to)
                ? $to->locale($locale)->translatedFormat('j M')
                : $firstUncounted->locale($locale)->translatedFormat('j').($locale === 'ms' ? ' hingga ' : ' to ').$to->locale($locale)->translatedFormat('j M');
            $next = $from->addMonth();
            $points[] = ['key' => 'uncounted', 'names' => [], 'url' => null,
                'en' => 'Days '.$span('en').' are not counted yet and do not go into '.$next->locale('en')->translatedFormat('F').' pay automatically.',
                'ms' => 'Hari '.$span('ms').' belum dikira dan tidak akan masuk gaji '.$next->locale('ms')->translatedFormat('F').' secara automatik.'];
        }

        // 5. Days without clock in nobody has decided, when this run pulls absent days.
        if ($absentPulled) {
            $decided = PayrollAbsentDecision::forMonth($ids, $run->period);
            $held = $slips->pluck('absent_dates', 'employee_id');
            $open = collect($this->absent->candidates($slips->pluck('employee')->filter(), $run->period, $run->id, $today))
                ->filter(fn (array $c, int $id) => collect($c['days'])->contains(fn (array $d) => ! isset($decided[$id][$d['date']]) && ! in_array($d['date'], $held[$id] ?? [], true)))
                ->keys()->map(fn (int $id) => $names[$id] ?? null)->filter()->sort()->values()->all();
            $add('absent_open', $open, ['people have days without clock in not decided yet.', 'person has days without clock in not decided yet.'], 'orang ada hari tanpa clock in yang belum diputuskan.', $review);
        }

        // 6. PCB RM0 for joiners this year whose earlier pay is unknown (PcbMissingPay, the Take On reminder).
        $zeroPcb = $slips->filter(fn (Payslip $p) => (float) $p->pcb <= 0)->pluck('employee_id')->flip();
        $add('pcb_zero', collect($this->pcb->forPeriod($run->period))->filter(fn (array $r) => $r['joined'] && $zeroPcb->has($r['id']))->pluck('name')->sort()->values()->all(),
            ['people joined this year with PCB RM0 and no TP3 or opening figures.', 'person joined this year with PCB RM0 and no TP3 or opening figures.'], 'orang masuk tahun ini dengan PCB RM0 tanpa TP3 atau angka pembukaan.',
            route('app.screen', ['screen' => 'payroll-transaction', 'tab' => 'takeon']));

        // 7. In the run although they have left or are leaving.
        $offboarding = OffboardingCase::whereIn('employee_id', $ids)->where('status', 'in_progress')->pluck('employee_id')->flip();
        $add('leavers', $slips->filter(fn (Payslip $p) => $p->employee !== null && ($offboarding->has($p->employee_id)
            || ($p->employee->resigned_at !== null && $p->employee->resigned_at->lt($today))
            || ($p->employee->last_working_day !== null && $p->employee->last_working_day->lt($today))))
            ->map(fn (Payslip $p) => $p->employee->name)->sort()->values()->all(),
            ['people in this run have resigned, passed their last working day, or have an open offboarding.',
                'person in this run has resigned, passed their last working day, or has an open offboarding.'],
            'orang dalam run ini sudah berhenti, melepasi hari bekerja terakhir, atau ada offboarding terbuka.',
            route('app.screen', 'offboarding'));

        // 8. Current staff not in this run, and last month's finalized run people missing now.
        $add('not_in_run', Employee::active()->whereIn('status', ['active', 'probation', 'on_leave'])->whereNull('final_pay_run_id')
            ->whereNotIn('id', $ids)
            // A leaver in a final run for this month is paid there.
            ->whereNotIn('id', Payslip::whereHas('payrollRun', fn ($r) => $r->where('period', $run->period)->where('kind', 'final'))->select('employee_id'))
            ->where(fn ($q) => $q->whereNull('joined_at')->orWhere('joined_at', '<=', $to->toDateString()))
            ->orderBy('name')->pluck('name')->all(),
            ['active staff are not in this run (left out, or with red gaps). To include them: delete the draft and process again. Manual PCB and overridden figures must be entered again.',
                'active staff member is not in this run (left out, or with red gaps). To include them: delete the draft and process again. Manual PCB and overridden figures must be entered again.'],
            'staf aktif tiada dalam run ini (dikecualikan, atau ada ruangan merah). Untuk masukkan mereka: padam draf dan proses semula. PCB manual dan angka yang ditindih perlu diisi semula.',
            route('app.screen', ['screen' => 'payroll-process', 'tab' => 'monthly']));
        $previous = PayrollRun::where('kind', 'monthly')->where('status', 'finalized')->where('period', $from->subMonth()->format('Y-m'))->first();
        if ($previous !== null) {
            $add('missing_since', $previous->payslips()->whereNotIn('employee_id', $ids)->with('employee:id,name')->get()
                ->map(fn (Payslip $p) => $p->employee?->name)->filter()->sort()->values()->all(),
                ['people in '.$previous->label.' are not in this run.', 'person in '.$previous->label.' is not in this run.'], 'orang dalam '.$previous->label.' tiada dalam run ini.', null);
        }

        return $points;
    }
}
