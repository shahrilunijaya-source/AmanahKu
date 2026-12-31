{{-- One claim on the Approvals tab: a table row (see partials.approval-groups) that
     folds open for the reason and the timeline.

     Params: $item (Claim), $showName (lead with the requester's name),
             $mode ('verify' | 'approve' for a pending row, null for a settled one),
             $payCol (bool, the queue's Payroll column). Shared: $claimPayroll (ClaimPayroll::forClaims). --}}
@php
    $c = $item;
    $act = ['verify' => ['claims.verify', 'Verify', 'Sahkan'], 'approve' => ['claims.approve', 'Approve', 'Luluskan']][$mode ?? ''] ?? null;
    $waitingDays = $act ? (int) $c->updated_at?->diffInDays(now()) : 0;
    $payCol = $payCol ?? false;
    if ($payCol) {
        // Payroll cell: the same ClaimPayroll answer the timeline under the row reads.
        $pay = ($claimPayroll ?? [])[$c->id] ?? null;
        $payState = $pay ? \App\Support\ClaimPayroll::stateText($pay) : null;
        $payMonth = $pay && $payState === null ? \Illuminate\Support\Carbon::createFromFormat('!Y-m', $pay['period']) : null;
        $finalRun = ($pay['run'] ?? null)?->kind === 'final';
        // Paid with no payslip holding it (older data): no month is known, so none is guessed.
        $payHead = $c->status === 'paid' && $pay === null ? ['Paid', 'Dibayar'] : null;
        $payWord = match (true) {
            $payState !== null => $payState,
            $payHead !== null => ['no payroll on record', 'tiada rekod gaji'],
            $c->status === 'paid' => $finalRun ? ['paid in final pay', 'dibayar dalam gaji akhir'] : ['paid', 'dibayar'],
            $pay === null => null,
            $pay['run'] !== null => $finalRun ? ['in final pay', 'dalam gaji akhir'] : ['in payroll', 'dalam gaji'],
            // No final run holds it yet; the timeline below says the same (finalPayAware).
            $pay['finalPay'] => ['due in final pay', 'menunggu gaji akhir'],
            $pay['late'] => ['moved, due', 'dipindah, akan dibayar'],
            default => ['due', 'akan dibayar'],
        };
    }
@endphp
<div class="uj-lv-rw" x-data="{ open: false }" :data-open="open ? '' : null">
    <div class="uj-ap-row">
        @if ($showName)
            <span class="uj-ap-name cl-ap-name">{{ $c->employee?->display_name }}@if ($c->employee?->staff_id)<small>{{ $c->employee->staff_id }}</small>@endif</span>
        @endif
        <span class="cl-ap-date">{{ $c->date?->format('d/m/Y') }}</span>
        @php $typeNames = $typeName[$c->type] ?? [ucfirst($c->type), ucfirst($c->type)]; @endphp
        <span class="cl-ap-type" x-text="$store.ui.lang==='en' ? @js($typeNames[0]) : @js($typeNames[1])">{{ $typeNames[0] }}</span>
        <span class="uj-ap-rem cl-ap-rem">
            {{ $c->title }}
            @if ($payCol)
            @elseif ($c->status === 'paid')<span class="uj-stamp" x-text="$store.ui.lang==='en' ? 'paid' : 'dibayar'">paid</span>
            @elseif ($c->status === 'approved' && (($claimPayroll ?? [])[$c->id]['run'] ?? null))<span class="uj-stamp" data-tone="info" x-text="$store.ui.lang==='en' ? 'in payroll' : 'dalam gaji'">in payroll</span>@endif
            {{-- A waiting medical claim that breaks the confirmation rule: noted for the verifier or approver, not blocked. --}}
            @php $medNote = in_array($c->status, ['submitted', 'verified'], true) && $c->type === 'medical' ? $c->employee?->medicalClaimRefusal($c->date?->toDateString(), true) : null; @endphp
            @if ($medNote)<span class="uj-stamp" data-tone="error" data-medical-note x-text="$store.ui.lang==='en' ? @js($medNote['en']) : @js($medNote['ms'])">{{ $medNote['en'] }}</span>@endif
            @if ($mode === 'approve' && $c->status === 'submitted')<span class="uj-stamp" data-tone="error" x-text="$store.ui.lang==='en' ? 'manager has not verified' : 'pengurus belum sahkan'">manager has not verified</span>@endif
            @if ($waitingDays >= 5)<span class="uj-stamp" data-tone="error">{{ $waitingDays }}<span x-text="$store.ui.lang==='en' ? 'd waiting' : ' hari'">d waiting</span></span>@endif
        </span>
        @if ($payCol)
            <span class="cl-ap-pay" data-pay-cell="{{ $c->id }}">
                @if ($payHead)<b x-text="$store.ui.lang==='en' ? @js($payHead[0]) : @js($payHead[1])">{{ $payHead[0] }}</b>@endif
                @if ($payMonth)<b x-text="$store.ui.lang==='en' ? @js($payMonth->format('M Y')) : @js($payMonth->locale('ms')->translatedFormat('M Y'))">{{ $payMonth->format('M Y') }}</b>@endif
                @if ($payWord)<small class="uj-ap-sub" x-text="$store.ui.lang==='en' ? @js($payWord[0]) : @js($payWord[1])">{{ $payWord[0] }}</small>@elseif (! $payMonth)<span aria-hidden="true">–</span>@endif
            </span>
        @endif
        <span class="uj-ap-num cl-ap-num">{{ number_format((float) $c->amount, 2) }}</span>
        <span class="uj-ap-acts cl-ap-acts">
            @if ($act)
                <form method="post" action="{{ route($act[0], $c) }}">
                    @csrf
                    <button type="submit" class="uj-btn-primary uj-ap-btn">
                        <span x-text="$store.ui.lang==='en' ? @js($act[1]) : @js($act[2])">{{ $act[1] }}</span>
                    </button>
                </form>
                <form method="post" action="{{ route('claims.reject', $c) }}">
                    @csrf
                    <button type="submit" class="uj-btn-ghost uj-ap-btn">
                        <span x-text="$store.ui.lang==='en' ? 'Decline' : 'Tolak'">Decline</span>
                    </button>
                </form>
            @endif
            @if ($c->receipt_path)
                <a class="uj-ap-ic" href="{{ route('claims.receipt', $c) }}" target="_blank" rel="noopener"
                   :title="$store.ui.lang==='en' ? 'Open receipt' : 'Buka resit'" :aria-label="$store.ui.lang==='en' ? 'Open receipt' : 'Buka resit'">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
                </a>
            @endif
            <button type="button" class="uj-ap-ic" @click="open = !open" :aria-expanded="open"
                    :aria-label="$store.ui.lang==='en' ? 'Details' : 'Butiran'">
                <svg class="uj-lv-chev" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
            </button>
        </span>
    </div>
    <div class="uj-lv-fold" :style="open ? 'grid-template-rows:1fr' : 'grid-template-rows:0fr'">
        <div><div class="uj-lv-rw-in uj-ap-in">
            @if ($c->reason)<div class="uj-lv-quote">“{{ $c->reason }}”</div>@endif
            @include('partials.claims-timeline', ['c' => $c, 'finalPayAware' => true])
            @include('partials.claims-hr-correct', ['c' => $c])
        </div></div>
    </div>
</div>
