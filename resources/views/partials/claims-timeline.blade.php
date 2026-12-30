{{-- Chronology timeline for one claim: each step with who did it and when, then the payroll
     it goes into. Names come from the verifiedBy / approvedBy / rejectedBy relations when
     the caller eager-loaded them (claimsData() does for every list), so this never fires a
     per-row query. Claims decided before the 2026_09_02 decision-trail migration have no
     approver recorded and show the step without a name.

     The payroll step reads $claimPayroll[claim id] (ClaimPayroll::forClaims): the run whose
     payslip holds the claim, or the month it is due in. "Paid" only once that run is
     finalized, which is when payroll flips the claim to paid.

     Params: $c (Claim); $finalPayAware (bool, HR view only): a claim only a leaver's final pay
     run, not made yet, will take (ClaimPayroll `finalPay`) names that pay instead of the month's.
     Shared from claims.blade.php's scope: $payrollAllowed, $claimPayroll. --}}
@php
    $actor = fn (string $relation) => $c->relationLoaded($relation) ? $c->{$relation}?->name : null;
    // Defaults on so a caller that omits it keeps today's behaviour.
    $payrollAllowed = $payrollAllowed ?? true;
    $pay = ($claimPayroll ?? [])[$c->id] ?? null;
    $run = $pay['run'] ?? null;
    $month = $pay ? \Illuminate\Support\Carbon::createFromFormat('!Y-m', $pay['period']) : null;
    $payEn = $month ? ($run?->label ?: $month->format('F Y')).' payroll' : null;
    $payMs = $month ? 'gaji '.($run && $run->label !== $month->format('F Y') ? $run->label : $month->locale('ms')->translatedFormat('F Y')) : null;
    $paidOn = $run?->payment_date ?? $c->paid_at?->copy()->setTimezone(\App\Support\ClaimPayroll::TIMEZONE);
    $inRun = $run !== null && $c->status !== 'paid';
    // Moved: said only when HR ran the claim's own month before it was approved (ClaimPayroll's
    // `late`). A claim moved for another reason, such as a new cut-off day, just names its month.
    $dueMonth = ($pay['late'] ?? false) ? \Illuminate\Support\Carbon::createFromFormat('!Y-m', $pay['due']) : null;
    $movedEn = $dueMonth ? ' Moved from the '.$dueMonth->format('F Y').' payroll, which HR ran before this claim was approved.' : '';
    $movedMs = $dueMonth ? ' Dipindahkan daripada gaji '.$dueMonth->locale('ms')->translatedFormat('F Y').' kerana HR memproses gaji itu sebelum tuntutan ini diluluskan.' : '';
    // Times always in Malaysian time, whatever timezone the server runs in.
    $myt = fn ($d) => $d?->copy()->setTimezone(\App\Support\ClaimPayroll::TIMEZONE);
    // Before payment: the pay date HR set on the run, once there is a run with one.
    $payDate = $inRun ? $run->payment_date : null;
    $payNote = [$payDate ? 'Pay date '.$payDate->format('j M Y') : 'Pay date not set yet', $payDate ? 'Tarikh bayaran '.$payDate->locale('ms')->translatedFormat('j M Y') : 'Tarikh bayaran belum ditetapkan'];
    $msDate = fn ($d) => $d->locale('ms')->translatedFormat('j M Y');
    // A leaver's claim their last payroll left out: ClaimPayroll words it, the same in every view.
    $stateText = $pay ? \App\Support\ClaimPayroll::stateText($pay) : null;
    // HR view: a leaver's claim that only their own final pay, not made yet, will take.
    $finalPay = ($finalPayAware ?? false) && $run === null && $stateText === null && ($pay['finalPay'] ?? false);
    $first = $finalPay ? \App\Support\ClaimLedger::firstName($c) : '';

    $steps = [['state' => 'done', 'en' => 'Submitted', 'ms' => 'Dihantar', 'who' => null, 'at' => $c->created_at]];
    $verified = ['state' => 'done', 'en' => 'Verified by manager', 'ms' => 'Disahkan oleh pengurus', 'who' => $actor('verifiedBy'), 'at' => $c->verified_at];
    if (in_array($c->status, ['rejected', 'cancelled'], true)) {
        if ($c->verified_at) {
            $steps[] = $verified;
        }
        $steps[] = $c->status === 'cancelled'
            ? ['state' => 'rejected', 'en' => 'Cancelled', 'ms' => 'Dibatalkan', 'who' => $c->hr_changed_at ? $actor('hrChangedBy') : null, 'at' => $c->hr_changed_at ?? $c->updated_at]
            : ['state' => 'rejected', 'en' => 'Declined', 'ms' => 'Ditolak', 'who' => $actor('rejectedBy'), 'at' => $c->rejected_at ?? $c->updated_at];
    } else {
        $approved = in_array($c->status, ['approved', 'paid'], true);
        $steps[] = match (true) {
            (bool) $c->verified_at => $verified,
            // Approved while still unverified: the manager ran out of time (approval shortcut).
            $approved => ['state' => 'done', 'en' => 'Manager did not verify in time, management approved directly', 'ms' => 'Pengurus tidak mengesahkan dalam masa, pengurusan meluluskan terus', 'who' => null, 'at' => null],
            default => ['state' => 'pending', 'en' => 'Verified by manager', 'ms' => 'Disahkan oleh pengurus', 'who' => null, 'at' => null],
        };
        $steps[] = $approved
            ? ['state' => 'done', 'en' => 'Approved by management', 'ms' => 'Diluluskan oleh pengurusan', 'who' => $actor('approvedBy'), 'at' => $c->approved_at]
            : ['state' => 'pending', 'en' => 'Approved by management', 'ms' => 'Diluluskan oleh pengurusan', 'who' => null, 'at' => null];
        // Skip the payroll step entirely when payroll is off, unless this claim was already
        // paid (a fact from before payroll was switched off, so it still shows). Otherwise it
        // would sit as a permanently "pending" step promising a run that never happens.
        if ($payrollAllowed || $c->status === 'paid') {
            $steps[] = match (true) {
                $c->status === 'paid' => ['state' => 'done', 'en' => $payEn ? 'Paid in the '.$payEn : 'Paid', 'ms' => $payMs ? 'Dibayar dalam '.$payMs : 'Dibayar', 'who' => null, 'at' => null, 'on' => $paidOn],
                $inRun => ['state' => 'current', 'en' => 'In the '.$payEn, 'ms' => 'Dalam '.$payMs, 'who' => null, 'at' => null, 'note' => $payNote],
                $stateText !== null => ['state' => ($pay['state'] ?? null) === \App\Support\ClaimPayroll::STATE_OUTSIDE ? 'rejected' : 'pending', 'en' => $stateText[0], 'ms' => $stateText[1], 'who' => null, 'at' => null],
                $finalPay => ['state' => 'pending', 'en' => 'Goes into '.$first."'s final pay", 'ms' => 'Akan masuk gaji akhir '.$first, 'who' => null, 'at' => null, 'note' => ['Final pay not made yet', 'Gaji akhir belum dibuat']],
                $payEn !== null && $dueMonth => ['state' => 'pending', 'en' => 'Moved to the '.$payEn, 'ms' => 'Dipindahkan ke '.$payMs, 'who' => null, 'at' => null, 'note' => $payNote],
                $payEn !== null => ['state' => 'pending', 'en' => 'Goes into the '.$payEn, 'ms' => 'Akan masuk '.$payMs, 'who' => null, 'at' => null, 'note' => $payNote],
                default => ['state' => 'pending', 'en' => 'Pays next payroll run', 'ms' => 'Dibayar dalam gaji berikutnya', 'who' => null, 'at' => null],
            };
        }
    }

    // Only the claimant can cancel, so "You cancelled this" is true for them alone. Anyone
    // else reading the trail (manager, HR, a super-admin) is told who did it.
    $viewerIsClaimant = request()->attributes->get('employee')?->id === $c->employee_id;
    $cancelledBy = $viewerIsClaimant ? null : $c->employee?->display_name;
    // HR cancelled or corrected it after approval: named, with their reason, for everyone.
    $byHr = $c->hr_changed_at !== null ? ($actor('hrChangedBy') ?? 'HR') : null;
    $hrReason = $byHr && $c->hr_change_reason ? ': '.$c->hr_change_reason : '';
    // "Your manager" is true for the claimant alone; HR reads the manager's name when loaded.
    $holder = $viewerIsClaimant ? null : ($c->employee?->relationLoaded('reportsTo') ? $c->employee->reportsTo?->display_name : null);
    $managerEn = $viewerIsClaimant ? 'your manager' : ($holder ?? 'the manager');
    $managerMs = $viewerIsClaimant ? 'pengurus anda' : ($holder ?? 'pengurus');
    $thenEn = $payEn && $payrollAllowed ? match (true) {
        $stateText !== null => ' '.$stateText[0].'.',
        $finalPay => ' Goes into '.$first."'s final pay once approved.",
        default => ' Goes into the '.$payEn.' once approved.'.$movedEn,
    } : '';
    $thenMs = $payMs && $payrollAllowed ? match (true) {
        $stateText !== null => ' '.$stateText[1].'.',
        $finalPay => ' Akan masuk gaji akhir '.$first.' selepas diluluskan.',
        default => ' Akan masuk '.$payMs.' selepas diluluskan.'.$movedMs,
    } : '';
    $declinedBy = $actor('rejectedBy');
    $nextEn = match (true) {
        $c->status === 'submitted' => 'Waiting for '.$managerEn.' to verify.'.$thenEn,
        $c->status === 'verified' => 'Waiting for management’s final approval.'.$thenEn,
        $c->status === 'approved' && $inRun => 'In the '.$payEn.'. Paid when HR confirms that payroll.'.$movedEn,
        $c->status === 'approved' && $stateText && $payrollAllowed => 'Approved. '.$stateText[0].'.',
        $c->status === 'approved' && $finalPay && $payrollAllowed => 'Approved. Goes into '.$first."'s final pay, which HR has not made yet.",
        $c->status === 'approved' => 'Approved.'.($payrollAllowed ? ($payEn ? ' Goes into the '.$payEn.'.'.$movedEn : ' Pays in the next payroll run.') : ''),
        $c->status === 'paid' => 'Paid'.($payEn ? ' in the '.$payEn : '').($paidOn ? ' on '.$paidOn->format('j M Y') : '').'.'.$movedEn,
        // Declining records no reason (claims have no column for one), so say so plainly.
        $c->status === 'rejected' => ($declinedBy ? "Declined by {$declinedBy}." : 'Declined.').' No reason given.',
        $c->status === 'cancelled' && $byHr => "Cancelled by HR, {$byHr}{$hrReason}.",
        $c->status === 'cancelled' => $cancelledBy ? "Cancelled by {$cancelledBy}." : 'You cancelled this claim.',
        default => '',
    };
    $nextMs = match (true) {
        $c->status === 'submitted' => 'Menunggu '.$managerMs.' mengesahkan.'.$thenMs,
        $c->status === 'verified' => 'Menunggu kelulusan akhir pengurusan.'.$thenMs,
        $c->status === 'approved' && $inRun => 'Dalam '.$payMs.'. Dibayar apabila HR mengesahkan gaji itu.'.$movedMs,
        $c->status === 'approved' && $stateText && $payrollAllowed => 'Diluluskan. '.$stateText[1].'.',
        $c->status === 'approved' && $finalPay && $payrollAllowed => 'Diluluskan. Akan masuk gaji akhir '.$first.', yang belum dibuat oleh HR.',
        $c->status === 'approved' => 'Diluluskan.'.($payrollAllowed ? ($payMs ? ' Akan masuk '.$payMs.'.'.$movedMs : ' Dibayar dalam gaji berikutnya.') : ''),
        $c->status === 'paid' => 'Dibayar'.($payMs ? ' dalam '.$payMs : '').($paidOn ? ' pada '.$msDate($paidOn) : '').'.'.$movedMs,
        $c->status === 'rejected' => ($declinedBy ? "Ditolak oleh {$declinedBy}." : 'Ditolak.').' Tiada sebab diberikan.',
        $c->status === 'cancelled' && $byHr => "Dibatalkan oleh HR, {$byHr}{$hrReason}.",
        $c->status === 'cancelled' => $cancelledBy ? "Dibatalkan oleh {$cancelledBy}." : 'Anda telah membatalkan tuntutan ini.',
        default => '',
    };
    // Corrected by HR after approval (amount down or receipt date), said under the next line.
    $correctedEn = $byHr && $c->status !== 'cancelled' ? "Corrected by HR, {$byHr}{$hrReason}." : null;
    $correctedMs = $byHr && $c->status !== 'cancelled' ? "Dibetulkan oleh HR, {$byHr}{$hrReason}." : null;
    $dotCol = ['done' => 'var(--success)', 'current' => 'var(--info)', 'pending' => 'var(--muted-soft)', 'rejected' => 'var(--error)'];
@endphp
<div style="padding:2px 0;" data-claim-timeline="{{ $c->id }}">
    @foreach ($steps as $st)
        <div style="display:flex;gap:10px;">
            <div style="display:flex;flex-direction:column;align-items:center;">
                <span style="width:11px;height:11px;border-radius:50%;background:{{ $st['state'] === 'pending' ? '#fff' : $dotCol[$st['state']] }};border:2px solid {{ $dotCol[$st['state']] }};flex-shrink:0;margin-top:2px;"></span>
                @if (! $loop->last)<span style="width:2px;flex:1;min-height:20px;background:var(--hairline);"></span>@endif
            </div>
            <div style="padding-bottom:9px;">
                <div style="font-size:12.5px;font-weight:600;color:{{ $st['state'] === 'rejected' ? 'var(--error)' : ($st['state'] === 'pending' ? 'var(--muted)' : 'var(--ink)') }};">
                    <span x-text="$store.ui.lang==='en' ? @js($st['en']) : @js($st['ms'])">{{ $st['en'] }}</span>
                    @if ($st['state'] === 'pending')<span style="font-weight:400;color:var(--muted);"> · <span x-text="$store.ui.lang==='en' ? 'pending' : 'menunggu'">pending</span></span>@endif
                    @if ($st['state'] === 'current')<span style="font-weight:400;color:var(--muted);"> · <span x-text="$store.ui.lang==='en' ? 'not paid yet' : 'belum dibayar'">not paid yet</span></span>@endif
                </div>
                <div style="font-size:11.5px;color:var(--muted);display:flex;flex-wrap:wrap;gap:6px;align-items:baseline;">
                    @if (! empty($st['who']))
                        <span style="color:var(--ink);font-weight:500;">{{ $st['who'] }}</span>
                    @endif
                    @if ($st['at'])<span x-text="$store.ui.lang==='en' ? @js($myt($st['at'])->format('j M Y, g:ia')) : @js($myt($st['at'])->locale('ms')->translatedFormat('j M Y, g:i a'))">{{ $myt($st['at'])->format('j M Y, g:ia') }}</span>@endif
                    @if (! empty($st['on']))<span x-text="$store.ui.lang==='en' ? @js($st['on']->format('j M Y')) : @js($msDate($st['on']))">{{ $st['on']->format('j M Y') }}</span>@endif
                    @if (! empty($st['note']))<span data-pay-date x-text="$store.ui.lang==='en' ? @js($st['note'][0]) : @js($st['note'][1])">{{ $st['note'][0] }}</span>@endif
                </div>
            </div>
        </div>
    @endforeach
    <div style="font-size:13px;line-height:1.45;color:{{ in_array($c->status, ['rejected', 'cancelled'], true) ? 'var(--error)' : 'var(--info)' }};padding-left:21px;">
        <span x-text="$store.ui.lang==='en' ? @js($nextEn) : @js($nextMs)">{{ $nextEn }}</span>
    </div>
    @if ($correctedEn)
        <div data-hr-corrected style="font-size:12px;line-height:1.45;color:var(--muted);padding-left:21px;margin-top:2px;">
            <span x-text="$store.ui.lang==='en' ? @js($correctedEn) : @js($correctedMs)">{{ $correctedEn }}</span>
        </div>
    @endif
</div>
