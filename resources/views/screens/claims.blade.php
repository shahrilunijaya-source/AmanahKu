@extends('layouts.app')

{{--
    Claims — four tabs, brought up to the Leave screen's structure and polish
    (public/_claims-revamp.html is the approved mock).

      Claim back   staff — one claim, asked as three questions (partials.claims-apply)
      My claims    staff — spend-by-category ledger + own claims with an approval timeline
      Approvals    superior/management — the verify and approve queues
      All claims   management/hr — the company-wide finance ledger

    Approvals renders only when a queue has rows; All claims only for privileged
    viewers. Non-approvers get neither key from claimsData(), so neither tab.

    Tabs are client-side (partial-nav only intercepts sidebar links). `?tab=` seeds
    the opening tab so a notification can deep-link into Approvals.
--}}

@php
    // Icon path + tint per claim type, shared by the apply form, list rows and queues.
    $typeMeta = [
        'expense' => ['tint' => 'var(--amber)', 'bg' => 'var(--amber-tint,#f7efe0)', 'icon' => 'M3 6h18M3 12h18M3 18h18'],
        'mileage' => ['tint' => 'var(--info)', 'bg' => 'var(--info-tint,#eef4fb)', 'icon' => 'M5 17h14M5 17a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2M9 17v2M15 17v2'],
        'medical' => ['tint' => 'var(--red)', 'bg' => 'var(--red-tint)', 'icon' => 'M12 5v14M5 12h14'],
        'travel' => ['tint' => 'var(--success)', 'bg' => 'var(--success-tint,#e7f4ec)', 'icon' => 'M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20'],
        'other' => ['tint' => 'var(--muted)', 'bg' => 'var(--shelf)', 'icon' => 'M5 12h.01M12 12h.01M19 12h.01'],
    ];

    // Category names for display only; the stored type stays the English slug.
    $typeName = ['expense' => ['Expense', 'Perbelanjaan'], 'mileage' => ['Mileage', 'Mileage'], 'medical' => ['Medical', 'Perubatan'], 'travel' => ['Travel', 'Perjalanan'], 'other' => ['Other', 'Lain-lain']];

    $medicalCap = (float) ($medicalCap ?? 0);
    $medicalRemaining = max(0, $medicalCap - (float) ($medicalUsedYtd ?? 0));

    // "Your year" ledger: money reimbursed per category (approved + paid), and medical
    // shown against its cap rather than a share of spend.
    $settledByType = $myClaims->whereIn('status', ['approved', 'paid'])
        ->groupBy('type')->map(fn ($g) => (float) $g->sum('amount'));
    $settledTotal = (float) $settledByType->sum();

    $isApprover = $isApprover ?? false;
    $privileged = $privileged ?? false;
    // Whether the "pays next run" payroll suffix means anything for this tenant: it
    // can be switched off, and this screen must not promise a payroll run that never
    // happens (defaults to on, matching today's behaviour, if the caller omits it).
    $payrollAllowed = $payrollAllowed ?? true;

    // A plain manager only recommends — scopeToApprove() closes for them — so the tab is
    // named for what they can actually do.
    $givesFinalApproval = $givesFinalApproval ?? false;
    $tabWordEn = $givesFinalApproval ? 'Approvals' : 'To verify';
    $tabWordMs = $givesFinalApproval ? 'Kelulusan' : 'Untuk disahkan';

    // The count on the Approvals tab, and whether the tab shows at all.
    $verifyCount = $isApprover ? ($claimsToVerify?->count() ?? 0) : 0;
    $approveCount = $isApprover ? ($claimsToApprove?->count() ?? 0) : 0;
    $reviewCount = $verifyCount + $approveCount;

    // Each claim's payroll (ClaimPayroll::forClaims): the run holding it, or the month it is due in.
    $claimPayroll = $claimPayroll ?? [];
    $runOf = fn ($c) => $claimPayroll[$c->id]['run'] ?? null;
    $monthOf = fn ($c) => isset($claimPayroll[$c->id]) ? \Illuminate\Support\Carbon::createFromFormat('!Y-m', $claimPayroll[$c->id]['period']) : null;
    // One word for where a claim stands. An approved claim a payroll run already holds is "In payroll".
    $stageOf = fn ($c) => $c->status === 'approved' && $runOf($c) ? 'in_payroll' : $c->status;

    $sc = ['cancelled' => 'muted', 'submitted' => 'amber', 'verified' => 'info', 'approved' => 'success', 'in_payroll' => 'info', 'paid' => 'success', 'rejected' => 'error'];
    $statusEn = ['cancelled' => 'Cancelled', 'submitted' => 'With your manager', 'verified' => 'With management', 'approved' => 'Approved', 'in_payroll' => 'In payroll', 'paid' => 'Paid', 'rejected' => 'Declined'];
    $statusMs = ['cancelled' => 'Dibatalkan', 'submitted' => 'Dengan pengurus anda', 'verified' => 'Dengan pihak pengurusan', 'approved' => 'Diluluskan', 'in_payroll' => 'Dalam gaji', 'paid' => 'Dibayar', 'rejected' => 'Ditolak'];

    // The progress line on each claim: submitted, verified, approved, paid. `now` marks the
    // step it is waiting on, `bad` where it stopped.
    $progressOf = function ($c) use ($runOf) {
        $done = ['submitted' => 1, 'verified' => 2, 'approved' => 3, 'paid' => 4, 'rejected' => $c->verified_at ? 2 : 1, 'cancelled' => $c->verified_at ? 2 : 1][$c->status] ?? 1;
        $stop = ['rejected' => 'bad', 'cancelled' => 'off'][$c->status] ?? 'now';

        return collect(range(0, 3))->map(fn ($i) => $i < $done ? 'done' : ($i === $done ? $stop : ''))->all();
    };

    // "Your claims" summary: what is still waiting, approved but not paid yet, and paid this year.
    $mineSum = fn (array $statuses, ?callable $also = null) => $myClaims->whereIn('status', $statuses)->filter($also ?? fn () => true);
    $mineWaiting = $mineSum(['submitted', 'verified']);
    $mineToPay = $mineSum(['approved']);
    $minePaid = $mineSum(['paid'], fn ($c) => ($c->paid_at ?? $c->updated_at)?->year === now()->year);

    $money = fn ($v) => 'RM ' . number_format((float) $v, 2);

    // The tab belongs to anyone who can approve, not to whoever happens to have
    // something pending — a cleared queue must not take the decision history with it.
    $tabs = array_merge(['apply', 'mine'], $isApprover ? ['approvals'] : [], $privileged ? ['all'] : []);
    $requested = request()->query('tab');
    $initialTab = in_array($requested, $tabs, true) ? $requested : 'apply';
    // The claim-approvals slug opens straight on the queue when there is one,
    // unless the link names a tab (the ledger's month picker reloads onto ?tab=all).
    if (($screen ?? null) === 'claim-approvals' && $reviewCount > 0 && ! in_array($requested, $tabs, true)) {
        $initialTab = 'approvals';
    }
    // "Claim again" on a declined claim reopens the form filled in from it. Only the viewer's
    // own declined claims qualify, so nothing of anyone else's is ever prefilled.
    $claimAgain = request()->filled('again') ? $myClaims->first(fn ($c) => $c->id === (int) request('again') && $c->status === 'rejected') : null;
    $initialTab = $claimAgain ? 'apply' : $initialTab;
    // A failed submit lands back on the form holding the rejected input.
    $initialTab = $errors->any() ? 'apply' : $initialTab;
@endphp

@section('screen')
<style>
    /* Claims-only widgets. Everything else reuses the Leave (.uj-lv-*) vocabulary. */
    /* The Send bar sits over the form as it scrolls: solid, so the fields under it never show through. */
    .uj-cl .uj-lv-commit { background:var(--card,#fff); backdrop-filter:none; -webkit-backdrop-filter:none; box-shadow:0 -6px 18px rgba(20,20,20,.06); }
    .uj-cl-amount { display:flex; align-items:center; gap:8px; border:1px solid var(--hairline); border-radius:12px; padding:2px 16px; background:var(--canvas); transition:border-color .15s, box-shadow .15s; }
    .uj-cl-amount:focus-within { border-color:var(--info); box-shadow:0 0 0 3px rgba(58,110,165,.13); }
    .uj-cl-amount .cur { font-family:var(--font-mono); font-size:20px; font-weight:600; color:var(--muted-soft); }
    .uj-cl-amount input { flex:1; min-width:0; border:0; background:transparent; padding:12px 0; font-family:var(--font-mono); font-size:28px; font-weight:600; letter-spacing:-.02em; color:var(--ink); outline:none; }
    .uj-cl-amount input::-webkit-outer-spin-button, .uj-cl-amount input::-webkit-inner-spin-button { -webkit-appearance:none; margin:0; }
    .uj-cl-km { display:flex; align-items:center; gap:12px; }
    .uj-cl-km-in { display:flex; align-items:center; flex:1; min-width:0; border:1px solid var(--hairline); border-radius:11px; padding:0 14px; background:var(--card); transition:border-color .15s, box-shadow .15s; }
    .uj-cl-km-in:focus-within { border-color:var(--info); box-shadow:0 0 0 3px rgba(58,110,165,.13); }
    .uj-cl-km-in input { flex:1; min-width:0; border:0; background:transparent; padding:12px 0; font-family:var(--font-mono); font-size:18px; font-weight:600; color:var(--ink); outline:none; }
    .uj-cl-km-in .u { font-family:var(--font-mono); font-size:13px; color:var(--muted-soft); }
    .uj-cl-km-rate { font-size:var(--t-sm); color:var(--muted); white-space:nowrap; }
    .uj-cl-amt { font-family:var(--font-mono); font-weight:600; color:var(--ink); text-align:right; flex-shrink:0; }
    /* Company ledger totals: three figures, then the month split by type and by person. */
    .uj-ct { padding:16px 20px; }
    .uj-ct-chips { display:flex; flex-wrap:wrap; gap:10px; }
    .uj-ct-chip { display:inline-flex; gap:8px; align-items:baseline; border:1px solid var(--hairline); border-radius:10px; padding:10px 14px; min-width:150px; }
    .uj-ct-chip .l { font-size:12.5px; color:var(--muted); }
    .uj-ct-chip .v { font-family:var(--font-mono); font-variant-numeric:tabular-nums; font-size:16px; font-weight:600; color:var(--ink); }
    .uj-ct-split { display:grid; grid-template-columns:1fr 1fr; gap:24px; margin-top:16px; }
    .uj-ct-split h4 { font-size:11px; font-weight:600; letter-spacing:.03em; text-transform:uppercase; color:var(--muted); margin:0 0 6px; }
    .uj-ct-bar { display:grid; grid-template-columns:minmax(0,1fr) auto; gap:4px 10px; align-items:center; font-size:12.5px; color:var(--ink); padding:6px 0; border-bottom:1px solid var(--hairline-soft); }
    .uj-ct-bar:last-child { border-bottom:0; }
    .uj-ct-bar .k { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .uj-ct-bar .v { font-family:var(--font-mono); font-variant-numeric:tabular-nums; }
    .uj-ct-bar .trk { grid-column:1 / -1; height:4px; border-radius:999px; background:var(--hairline-soft); overflow:hidden; }
    .uj-ct-bar .trk i { display:block; height:100%; background:var(--ink); border-radius:999px; }
    @media (max-width:640px) { .uj-ct-split { grid-template-columns:1fr; } .uj-ct-chips { flex-direction:column; } .uj-ct-chip { justify-content:space-between; } }
    /* Claims status: the info pill, the payroll month and the four-step progress line. */
    .uj-cl .uj-stamp[data-tone="info"] { background:#eaf1f8; color:#1b4a72; }
    .uj-cl-pm { color:var(--ink); font-weight:500; }
    .uj-cl .uj-lv-rw-1, .uj-cl .uj-lv-rw-2 { display:block; }
    .uj-cl-prog { display:flex; gap:3px; width:132px; margin-top:7px; }
    .uj-cl-prog i { flex:1; height:4px; border-radius:999px; background:var(--hairline); }
    .uj-cl-prog i[data-s="done"] { background:var(--success); }
    .uj-cl-prog i[data-s="now"] { background:color-mix(in srgb, var(--info) 45%, #fff); }
    .uj-cl-prog i[data-s="bad"] { background:var(--error); }
    .uj-cl-prog i[data-s="off"] { background:var(--muted-soft); }
    .uj-cl-side { display:flex; flex-direction:column; align-items:flex-end; gap:5px; flex-shrink:0; }
    .uj-cl-sum { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:10px; margin:0 0 12px; }
    .uj-cl-sum .uj-ct-chip { min-width:0; flex-direction:column; gap:2px; }
    .uj-cl-sum .uj-ct-chip small { font-size:11.5px; color:var(--muted); }
    @media (max-width:640px) {
        .uj-cl-sum { grid-template-columns:1fr; }
        .uj-cl-sum .uj-ct-chip { flex-direction:row; justify-content:space-between; align-items:baseline; }
        .uj-cl .uj-lv-rw-head { padding:12px 14px; gap:10px; }
        .uj-cl .uj-lv-rw-ico { display:none; }
        /* Approvals on a phone: the claim and its amount on top, date, type and actions under them. */
        .uj-cl .uj-ap-row { grid-template-columns:auto minmax(0,1fr) auto; grid-template-areas:"name name name" "rem rem num" "date type acts"; gap:4px 12px; }
        .uj-cl .cl-ap-name { grid-area:name; }
        .uj-cl .cl-ap-rem { grid-area:rem; color:var(--ink); font-weight:500; }
        .uj-cl .cl-ap-num { grid-area:num; text-align:right; }
        .uj-cl .cl-ap-date { grid-area:date; color:var(--muted); }
        .uj-cl .cl-ap-type { grid-area:type; color:var(--muted); }
        .uj-cl .cl-ap-acts { grid-area:acts; justify-content:flex-end; }
        /* Company ledger on a phone: each row becomes a small card, name and amount on top,
           type and date under them, then where the claim stands. */
        .uj-cl .uj-cl-all-head { display:none !important; }
        .uj-cl .uj-cl-all-row { display:grid !important; grid-template-columns:minmax(0,1fr) auto; grid-template-areas:"name amt" "type date" "st st"; gap:2px 12px; padding:12px 16px !important; }
        .uj-cl .uj-cl-all-row > * { width:auto !important; }
        .uj-cl .uj-cl-all-row .c-name { grid-area:name; white-space:normal !important; font-weight:600 !important; }
        .uj-cl .uj-cl-all-row .c-amt { grid-area:amt; }
        .uj-cl .uj-cl-all-row .c-type { grid-area:type; }
        .uj-cl .uj-cl-all-row .c-date { grid-area:date; text-align:right; }
        .uj-cl .uj-cl-all-row .c-st { grid-area:st; margin-top:4px; }
        .uj-cl .uj-cl-all-row .c-form { display:none !important; }
    }
</style>

@include('partials.guide', [
    'key' => 'claims',
    'en'  => [
        'title' => 'Claims',
        'body'  => 'Claim back what you spent for work in three steps: the type, the amount, then the receipt. Mileage is worked out from the distance; medical is checked against your yearly cap. Each claim goes to your manager to verify, then to management to approve' . ($payrollAllowed ? '. Claims submitted by the cut-off day (the 25th unless HR changed it) are paid in that month\'s payroll; from the next day, in the next month\'s.' : '.'),
        'who'   => 'Staff claim · Managers verify · Management approves',
        'steps' => [
            'Claim back — pick the type. Medical shows what is left of your cap.',
            'Enter the amount. For mileage, type the distance and the amount is worked out.',
            'Attach the receipt if the type needs one, then submit.',
            'Follow it under "My claims", where each claim shows exactly who is holding it.',
        ],
    ],
    'ms'  => [
        'title' => 'Tuntutan',
        'body'  => 'Tuntut balik wang yang anda belanja untuk kerja dalam tiga langkah: jenis, jumlah, kemudian resit. Mileage dikira daripada jarak; perubatan disemak dengan had tahunan. Setiap tuntutan dihantar kepada pengurus untuk disahkan, kemudian pengurusan untuk diluluskan' . ($payrollAllowed ? '. Tuntutan yang dihantar sebelum hari tutup (25hb kecuali HR menukarnya) dibayar dalam gaji bulan itu; mulai hari berikutnya, dalam gaji bulan depan.' : '.'),
        'who'   => 'Staf tuntut · Pengurus sahkan · Pengurusan luluskan',
        'steps' => [
            'Tuntut balik — pilih jenis. Perubatan menunjukkan baki had anda.',
            'Masukkan jumlah. Untuk mileage, taip jarak dan jumlahnya dikira.',
            'Lampirkan resit jika jenis itu memerlukannya, kemudian hantar.',
            'Ikuti di "Tuntutan saya", di mana setiap tuntutan menunjukkan siapa memegangnya.',
        ],
    ],
])

<div class="uj-lv uj-cl" x-data="{
        tab: @js($initialTab),
        go(t) {
            this.tab = t;
            const u = new URL(window.location);
            t === 'apply' ? u.searchParams.delete('tab') : u.searchParams.set('tab', t);
            history.replaceState(null, '', u);
        },
    }">

    <div class="uj-lv-tabs" role="tablist">
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'apply' ? '' : null"
                :aria-selected="tab === 'apply'" @click="go('apply')"
                x-text="$store.ui.lang==='en' ? 'Claim back' : 'Tuntut balik'">Claim back</button>
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'mine' ? '' : null"
                :aria-selected="tab === 'mine'" @click="go('mine')"
                x-text="$store.ui.lang==='en' ? 'My claims' : 'Tuntutan saya'">My claims</button>
        @if ($isApprover)
            <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'approvals' ? '' : null"
                    :aria-selected="tab === 'approvals'" @click="go('approvals')">
                {{-- A manager recommends, they don't approve — so the tab says what they do. --}}
                <span x-text="$store.ui.lang==='en' ? {{ Js::from($tabWordEn) }} : {{ Js::from($tabWordMs) }}">{{ $tabWordEn }}</span>
                @if ($reviewCount > 0)
                    <span class="uj-lv-tab-n">{{ $reviewCount }}</span>
                @endif
            </button>
        @endif
        @if ($privileged)
            <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'all' ? '' : null"
                    :aria-selected="tab === 'all'" @click="go('all')"
                    x-text="$store.ui.lang==='en' ? 'All claims' : 'Semua tuntutan'">All claims</button>
        @endif
    </div>

    {{-- ── Claim back ── --}}
    <div role="tabpanel" x-show="tab === 'apply'" x-cloak>
        @include('partials.claims-apply')
    </div>

    {{-- ── My claims: the list first (status, amount, payroll month), the yearly ledger after ── --}}
    <div role="tabpanel" x-show="tab === 'mine'" x-cloak class="uj-lv-panel">
        <div>
            <h3 class="uj-card-title" style="margin-bottom:3px;"><span x-text="$store.ui.lang==='en' ? 'Your claims' : 'Tuntutan anda'">Your claims</span></h3>
            <p style="font-size:var(--t-sm);color:var(--muted);margin:0 0 12px;">
                <span x-text="$store.ui.lang==='en'
                    ? 'Tap any claim to see who approved it, when, and which payroll pays it.'
                    : 'Ketik mana-mana tuntutan untuk lihat siapa meluluskannya, bila, dan gaji mana yang membayarnya.'"></span>
            </p>
            @if ($myClaims->isNotEmpty())
                <div class="uj-cl-sum">
                    @foreach ([[$mineWaiting, 'Waiting for approval', 'Menunggu kelulusan'], [$mineToPay, 'Approved, not paid yet', 'Diluluskan, belum dibayar'], [$minePaid, 'Paid this year', 'Dibayar tahun ini']] as [$set, $en, $ms])
                        <div class="uj-ct-chip">
                            <span class="l" x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</span>
                            <span class="v">{{ $money($set->sum('amount')) }}</span>
                            <small x-text="$store.ui.lang==='en' ? @js($set->count().' '.Str::plural('claim', $set->count())) : @js($set->count().' tuntutan')">{{ $set->count() }} {{ Str::plural('claim', $set->count()) }}</small>
                        </div>
                    @endforeach
                </div>
            @endif
            @if ($employee ?? null)
                {{-- The month's claims on the Borang Tuntutan Perjalanan, ready to sign and hand in. --}}
                <form method="get" action="{{ route('claims.form', $employee) }}" style="display:flex;gap:9px;align-items:center;flex-wrap:wrap;margin:0 0 12px;">
                    <input type="month" name="month" value="{{ now()->format('Y-m') }}" required class="uj-lv-in" style="width:auto;height:36px;">
                    <button type="submit" class="uj-btn-ghost" style="height:36px;padding:0 14px;font-size:var(--t-sm);display:inline-flex;align-items:center;gap:7px;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
                        <span x-text="$store.ui.lang==='en' ? 'Download claim form' : 'Muat turun borang tuntutan'">Download claim form</span>
                    </button>
                </form>
            @endif
            <div class="uj-card">
                @forelse ($myClaims as $c)
                    @php
                        $tm = $typeMeta[$c->type] ?? $typeMeta['other'];
                        $stage = $stageOf($c);
                        $pm = $monthOf($c);
                    @endphp
                    <div class="uj-lv-rw" x-data="{ open: false }" :data-open="open ? '' : null">
                        <button type="button" class="uj-lv-rw-head" @click="open = !open">
                            <span class="uj-lv-rw-ico" style="background:{{ $tm['bg'] }};color:{{ $tm['tint'] }};">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $tm['icon'] }}"/></svg>
                            </span>
                            <span class="uj-lv-rw-t">
                                <span class="uj-lv-rw-1">{{ $c->title }}</span>
                                <span class="uj-lv-rw-2">
                                    <span x-text="$store.ui.lang==='en' ? @js($typeName[$c->type][0] ?? ucfirst($c->type)) : @js($typeName[$c->type][1] ?? ucfirst($c->type))">{{ $typeName[$c->type][0] ?? ucfirst($c->type) }}</span> · <span x-text="$store.ui.lang==='en' ? @js($c->date->format('j M Y')) : @js($c->date->locale('ms')->translatedFormat('j M Y'))">{{ $c->date->format('j M Y') }}</span>
                                    @if ($payrollAllowed && ($payState = isset($claimPayroll[$c->id]) ? \App\Support\ClaimPayroll::stateText($claimPayroll[$c->id]) : null))
                                        · <span class="uj-cl-pm" data-pay-state="{{ $claimPayroll[$c->id]['state'] }}" x-text="$store.ui.lang==='en' ? @js($payState[0]) : @js($payState[1])">{{ $payState[0] }}</span>
                                    @elseif ($pm && $payrollAllowed)
                                        · <span class="uj-cl-pm" x-text="$store.ui.lang==='en' ? @js($pm->format('M Y').' payroll') : @js('Gaji '.$pm->locale('ms')->translatedFormat('M Y'))">{{ $pm->format('M Y') }} payroll</span>
                                    @endif
                                </span>
                                <span class="uj-cl-prog" role="img" :aria-label="$store.ui.lang==='en' ? @js('Progress: '.($statusEn[$stage] ?? $c->status)) : @js('Kemajuan: '.($statusMs[$stage] ?? $c->status))">
                                    @foreach ($progressOf($c) as $seg)<i data-s="{{ $seg }}"></i>@endforeach
                                </span>
                            </span>
                            <span class="uj-cl-side">
                                <span class="uj-cl-amt">{{ $c->currency }} {{ number_format($c->amount, 2) }}</span>
                                <span class="uj-stamp" data-tone="{{ $sc[$stage] ?? 'muted' }}"
                                      x-text="$store.ui.lang==='en' ? @js($statusEn[$stage] ?? ucfirst($c->status)) : @js($statusMs[$stage] ?? ucfirst($c->status))">{{ $statusEn[$stage] ?? ucfirst($c->status) }}</span>
                            </span>
                            <svg class="uj-lv-chev" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                        </button>
                        <div class="uj-lv-fold" :style="open ? 'grid-template-rows:1fr' : 'grid-template-rows:0fr'">
                            <div><div class="uj-lv-rw-in">
                                @if ($c->reason)
                                    <div style="font-size:11.5px;color:var(--muted);margin-bottom:3px;" x-text="$store.ui.lang==='en' ? 'Your note' : 'Nota anda'">Your note</div>
                                    <div class="uj-lv-quote">“{{ $c->reason }}”</div>
                                @endif
                                @if ($c->receipt_path)
                                    <div style="margin-bottom:11px;">
                                        <a href="{{ route('claims.receipt', $c) }}" style="font-size:var(--t-sm);color:var(--red);text-decoration:none;">
                                            <span x-text="$store.ui.lang==='en' ? 'Open receipt' : 'Buka resit'">Open receipt</span>@if ($c->receipt_name) — {{ $c->receipt_name }}@endif
                                        </a>
                                    </div>
                                @endif
                                @include('partials.claims-timeline', ['c' => $c])
                                {{-- A claim a payroll run already holds is HR's to take out, not the claimant's to cancel. --}}
                                @if (in_array($c->status, ['submitted', 'verified', 'approved'], true) && ! $c->paid_at && ! $runOf($c))
                                    <form method="post" action="{{ route('claims.cancel', $c) }}" style="margin-top:11px;">
                                        @csrf
                                        <button type="submit" class="uj-btn-ghost" style="height:34px;padding:0 14px;font-size:var(--t-sm);">
                                            <span x-text="$store.ui.lang==='en' ? 'Cancel this claim' : 'Batalkan tuntutan ini'">Cancel this claim</span>
                                        </button>
                                    </form>
                                @elseif ($c->status === 'approved' && $runOf($c))
                                    <p style="font-size:var(--t-sm);color:var(--muted);margin:11px 0 0;" data-no-cancel
                                       x-text="$store.ui.lang==='en' ? 'This claim cannot be cancelled now that it is in a payroll. Ask HR if it needs to come out.' : 'Tuntutan ini tidak boleh dibatalkan kerana sudah dalam gaji. Hubungi HR jika perlu dikeluarkan.'">This claim cannot be cancelled now that it is in a payroll. Ask HR if it needs to come out.</p>
                                @elseif ($c->status === 'rejected')
                                    <a href="{{ route('app.screen', ['screen' => 'claims', 'again' => $c->id]) }}" class="uj-btn-primary" data-claim-again
                                       style="margin-top:11px;height:34px;padding:0 14px;font-size:var(--t-sm);display:inline-flex;align-items:center;text-decoration:none;">
                                        <span x-text="$store.ui.lang==='en' ? 'Claim again' : 'Tuntut semula'">Claim again</span>
                                    </a>
                                @endif
                            </div></div>
                        </div>
                    </div>
                @empty
                    <div class="uj-lv-empty">
                        <b x-text="$store.ui.lang==='en' ? 'No claims yet' : 'Belum ada tuntutan'">No claims yet</b>
                        <span x-text="$store.ui.lang==='en'
                            ? 'Use the Claim back tab to submit your first one. It will appear here with the name of whoever is holding it.'
                            : 'Guna tab Tuntut balik untuk menghantar yang pertama. Ia akan muncul di sini dengan nama sesiapa yang memegangnya.'"></span>
                    </div>
                @endforelse
            </div>
        </div>

        <div>
            <h3 class="uj-card-title" style="margin-bottom:3px;"><span x-text="$store.ui.lang==='en' ? 'Your year' : 'Tahun anda'">Your year</span></h3>
            <p style="font-size:var(--t-sm);color:var(--muted);margin:0 0 12px;">
                <span x-text="$store.ui.lang==='en'
                    ? 'What you have claimed back this year, by category. Medical counts against its yearly cap.'
                    : 'Apa yang anda tuntut balik tahun ini, mengikut kategori. Perubatan dikira terhadap had tahunannya.'"></span>
            </p>
            <div class="uj-card">
                @foreach ($typeName as $slug => $l)
                    @php
                        $tm = $typeMeta[$slug];
                        $isMed = $slug === 'medical';
                        $val = (float) ($settledByType[$slug] ?? 0);
                        if ($isMed) {
                            $barW = $medicalCap > 0 ? min(100, ($medicalCap - $medicalRemaining) / $medicalCap * 100) : 0;
                        } else {
                            $barW = $settledTotal > 0 ? min(100, $val / $settledTotal * 100) : 0;
                        }
                    @endphp
                    <div class="uj-lv-led">
                        <span class="uj-lv-led-ico" style="background:{{ $tm['bg'] }};color:{{ $tm['tint'] }};">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $tm['icon'] }}"/></svg>
                        </span>
                        <span class="uj-lv-led-n" x-text="$store.ui.lang==='en' ? @js($l[0]) : @js($l[1])">{{ $l[0] }}</span>
                        <span class="uj-lv-led-bar"><i data-k="used" style="width:{{ $barW }}%;{{ $val > 0 || $isMed ? "background:{$tm['tint']}" : '' }}"></i></span>
                        <span class="uj-lv-led-v">
                            <b>{{ $money($isMed ? ($medicalCap - $medicalRemaining) : $val) }}</b>
                            @if ($isMed)<em style="color:var(--muted);" x-text="$store.ui.lang==='en' ? 'of {{ $money($medicalCap) }}' : 'dari {{ $money($medicalCap) }}'">of {{ $money($medicalCap) }}</em>@endif
                        </span>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- ── Approvals ── --}}
    @if ($isApprover)
        {{-- `st` is the status pill, `queue` the verify/approve split inside Pending. Opens
             on the pill in the URL (the filter bar keeps it), else Pending when anything
             waits, else Approved, so an idle approver lands on something. --}}
        @php
            $stInitial = in_array(request()->query('st'), ['pending', 'approved', 'rejected', 'cancelled'], true)
                ? request()->query('st') : ($reviewCount > 0 ? 'pending' : 'approved');
        @endphp
        <div role="tabpanel" x-show="tab === 'approvals'" x-cloak
             x-data="{ st: @js($stInitial), queue: @js($verifyCount > 0 ? 'verify' : 'approve') }"
             class="uj-lv-panel">
            @include('partials.approval-toolbar', [
                'counts' => ['pending' => $reviewCount, 'approved' => $claimsApproved->count(), 'rejected' => $claimsRejected->count(), 'cancelled' => $claimsCancelled->count()],
                'filters' => $approvalFilters,
                'periodEn' => 'Trans. date',
                'periodMs' => 'Tarikh urus niaga',
            ])

            {{-- ── Pending ── --}}
            <div x-show="st === 'pending'" class="uj-tab-stack">
                @if ($verifyCount > 0 && $approveCount > 0)
                    <div class="uj-lv-qbar">
                        <button type="button" class="uj-lv-qchip" :data-on="queue === 'verify' ? '' : null" @click="queue = 'verify'">
                            <span x-text="$store.ui.lang==='en' ? 'Yours to verify' : 'Untuk anda sahkan'">Yours to verify</span>
                            <b>{{ $verifyCount }}</b>
                        </button>
                        <button type="button" class="uj-lv-qchip" :data-on="queue === 'approve' ? '' : null" @click="queue = 'approve'">
                            <span x-text="$store.ui.lang==='en' ? 'Final approval' : 'Kelulusan akhir'">Final approval</span>
                            <b>{{ $approveCount }}</b>
                        </button>
                    </div>
                @endif

                @if ($verifyCount > 0)
                    <div x-show="queue === 'verify'" class="uj-tab-stack">
                        @include('partials.claims-review-queue', ['items' => $claimsToVerify, 'mode' => 'verify', 'title' => ['Yours to verify', 'Untuk anda sahkan']])
                    </div>
                @endif
                @if ($approveCount > 0)
                    <div x-show="queue === 'approve'" class="uj-tab-stack">
                        @include('partials.claims-review-queue', ['items' => $claimsToApprove, 'mode' => 'approve', 'title' => ['Waiting for final approval', 'Menunggu kelulusan akhir']])
                    </div>
                @endif

                @if ($reviewCount === 0)
                    <div class="uj-card uj-lv-empty">
                        <span x-text="$store.ui.lang==='en' ? 'Nothing is waiting on you.' : 'Tiada apa-apa menunggu anda.'">Nothing is waiting on you.</span>
                    </div>
                @endif
            </div>

            {{-- ── Settled: every claim in that state from the people this viewer can act on ── --}}
            @foreach (['approved' => $claimsApproved, 'rejected' => $claimsRejected, 'cancelled' => $claimsCancelled] as $state => $list)
                <div x-show="st === @js($state)" x-cloak class="uj-tab-stack">
                    @if ($list->isEmpty())
                        <div class="uj-card uj-lv-empty">
                            <span x-text="$store.ui.lang==='en' ? 'No claims here for this filter.' : 'Tiada tuntutan di sini untuk penapis ini.'">No claims here for this filter.</span>
                        </div>
                    @else
                        @include('partials.claims-review-queue', ['items' => $list, 'mode' => null])
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    {{-- ── All claims — finance & audit (management / hr) ── --}}
    @if ($privileged)
        <div role="tabpanel" x-show="tab === 'all'" x-cloak x-data="{
                rows: @js($allClaims->map(fn ($c) => [
                    'name' => $c->employee?->display_name ?? '—',
                    'type' => $c->type,
                    'status' => $c->status,
                    'amount' => (float) $c->amount,
                    'currency' => $c->currency,
                    'date' => $c->date?->toDateString(),
                    'changed' => optional($c->updated_at)->toIso8601String(),
                    'payroll' => $monthOf($c)?->format('M Y'),
                    'inRun' => $runOf($c) !== null,
                    'form' => $c->employee ? route('claims.form', ['employee' => $c->employee, 'month' => $c->date?->format('Y-m')]) : null,
                ])->values()),
                q: '', fstatus: 'all', ftype: 'all', month: @js($claimsMonth),
                {{-- The month is loaded server-side (one whole month), the other filters run here. --}}
                goMonth() { const u = new URL(location.href); u.searchParams.set('tab', 'all'); u.searchParams.set('claims_month', this.month); location.assign(u); },
                isCounted(r) { return !['rejected', 'cancelled'].includes(r.status); },
                sum(rows) { return rows.reduce((t, r) => t + r.amount, 0); },
                get total() { return this.sum(this.list.filter(r => this.isCounted(r))); },
                get waitingTotal() { return this.sum(this.list.filter(r => ['submitted', 'verified'].includes(r.status))); },
                byKey(k) {
                    const m = {};
                    this.list.filter(r => this.isCounted(r)).forEach(r => { m[r[k]] = (m[r[k]] || 0) + r.amount; });
                    return Object.entries(m).map(([key, v]) => ({ key, v })).sort((a, b) => b.v - a.v);
                },
                daysAgo(iso) { return iso ? Math.floor((Date.now() - new Date(iso)) / 864e5) : null; },
                isStuck(r) { return ['submitted', 'verified'].includes(r.status) && this.daysAgo(r.changed) >= 5; },
                get list() {
                    return this.rows.filter(r => {
                        const hay = (r.name + ' ' + r.type).toLowerCase();
                        const mq = !this.q || hay.includes(this.q.toLowerCase());
                        const ms = this.fstatus === 'all'
                            || (this.fstatus === 'waiting' ? ['submitted', 'verified'].includes(r.status) : r.status === this.fstatus);
                        const mt = this.ftype === 'all' || r.type === this.ftype;
                        return mq && ms && mt;
                    }).sort((a, b) => (this.isStuck(b) ? 1 : 0) - (this.isStuck(a) ? 1 : 0));
                },
                get stuckCount() { return this.rows.filter(r => this.isStuck(r)).length; },
                money(v) { return 'RM ' + v.toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
                /** 27 Dec 2026, or 27 Dis 2026 on a Malay screen (the same month names the server uses). */
                fmtDate(d) {
                    if (!d) return '';
                    const [y, m, day] = d.split('-').map(Number);
                    const months = this.$store.ui.lang === 'en'
                        ? ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
                        : ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogs', 'Sep', 'Okt', 'Nov', 'Dis'];
                    return day + ' ' + months[m - 1] + ' ' + y;
                },
                cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); },
                typeNames: @js($typeName),
                /** A category in the screen's language; the stored value stays the slug. */
                typeLabel(s) { const n = this.typeNames[s]; return n ? n[this.$store.ui.lang === 'en' ? 0 : 1] : this.cap(s); },
                exportCsv() {
                    const head = ['Date', 'Employee', 'Type', 'Amount', 'Status'];
                    const Q = String.fromCharCode(34);
                    const esc = v => Q + String(v).split(Q).join(Q + Q) + Q;
                    const body = this.list.map(r => [r.date, esc(r.name), r.type, r.amount.toFixed(2), r.status].join(','));
                    {{-- Declined and cancelled claims are listed but not added in, same as the Total on screen. --}}
                    const foot = ['TOTAL', '', '', this.total.toFixed(2), 'excludes rejected and cancelled'].join(',');
                    const blob = new Blob([[head.join(','), ...body, foot].join('\n')], { type: 'text/csv;charset=utf-8' });
                    const a = document.createElement('a');
                    a.href = URL.createObjectURL(blob);
                    a.download = 'company-claims-' + this.month + '.csv';
                    a.click(); URL.revokeObjectURL(a.href);
                },
            }" class="uj-lv-panel">
            {{-- Search · filter · export, over the loaded ledger. --}}
            <div style="display:flex;gap:9px;align-items:center;flex-wrap:wrap;">
                <label style="position:relative;flex:1;min-width:200px;">
                    <svg style="position:absolute;left:12px;top:50%;transform:translateY(-50%);width:15px;height:15px;color:var(--muted-soft,#8b887e);" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3" stroke-linecap="round"/></svg>
                    <input type="text" x-model="q" :placeholder="$store.ui.lang==='en' ? 'Search employee or type…' : 'Cari pekerja atau jenis…'" style="width:100%;height:38px;padding:0 12px 0 34px;border:1px solid var(--hairline);border-radius:10px;font-size:13px;color:var(--ink);outline:none;background:#fff;" />
                </label>
                <select x-model="month" @change="goMonth()" class="uj-tr-sel" style="height:38px;" :aria-label="$store.ui.lang==='en' ? 'Month' : 'Bulan'">
                    @foreach (collect(range(0, 11))->map(fn ($i) => now()->startOfMonth()->subMonths($i)->format('Y-m'))->push($claimsMonth)->unique()->sortDesc() as $ym)
                        @php $d = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $ym.'-01'); @endphp
                        <option value="{{ $ym }}" x-text="$store.ui.lang==='en' ? @js($d->format('F Y')) : @js($d->locale('ms')->translatedFormat('F Y'))">{{ $d->format('F Y') }}</option>
                    @endforeach
                </select>
                <select x-model="fstatus" class="uj-tr-sel" style="height:38px;">
                    <option value="all" x-text="$store.ui.lang==='en' ? 'All status' : 'Semua status'">All status</option>
                    <option value="waiting" x-text="$store.ui.lang==='en' ? 'Waiting' : 'Menunggu'">Waiting</option>
                    <option value="approved" x-text="$store.ui.lang==='en' ? 'Approved' : 'Diluluskan'">Approved</option>
                    <option value="paid" x-text="$store.ui.lang==='en' ? 'Paid' : 'Dibayar'">Paid</option>
                </select>
                <select x-model="ftype" class="uj-tr-sel" style="height:38px;">
                    <option value="all" x-text="$store.ui.lang==='en' ? 'All types' : 'Semua jenis'">All types</option>
                    @foreach ($typeName as $slug => [$en, $ms])
                        <option value="{{ $slug }}" x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</option>
                    @endforeach
                </select>
                <button type="button" @click="exportCsv()" class="uj-btn-ghost" style="height:38px;padding:0 14px;font-size:12.5px;display:inline-flex;align-items:center;gap:7px;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
                    <span x-text="$store.ui.lang==='en' ? 'Export CSV' : 'Eksport CSV'">Export CSV</span>
                </button>
            </div>

            <p style="font-size:var(--t-sm);color:var(--muted);margin:0 0 -10px;">
                <span x-text="$store.ui.lang==='en'
                    ? 'Every claim across the company for the month, newest first. Rows waiting more than five days are flagged.'
                    : 'Setiap tuntutan seluruh syarikat untuk bulan ini, terbaharu dahulu. Baris yang menunggu lebih lima hari ditandakan.'"></span>
            </p>
            {{-- Totals over whatever the filters show. Declined and cancelled claims are not added in. --}}
            <div class="uj-card uj-ct" x-show="list.length > 0" x-cloak>
                <div class="uj-ct-chips">
                    <div class="uj-ct-chip"><span class="l" x-text="$store.ui.lang==='en' ? 'Total' : 'Jumlah'">Total</span><span class="v" x-text="money(total)"></span></div>
                    <div class="uj-ct-chip"><span class="l" x-text="$store.ui.lang==='en' ? 'Claims' : 'Tuntutan'">Claims</span><span class="v" x-text="list.filter(r => isCounted(r)).length"></span><span class="l" x-show="list.length > list.filter(r => isCounted(r)).length" x-text="'(' + (list.length - list.filter(r => isCounted(r)).length) + ($store.ui.lang==='en' ? ' rejected or cancelled not counted)' : ' ditolak atau dibatalkan tidak dikira)')"></span></div>
                    <div class="uj-ct-chip"><span class="l" x-text="$store.ui.lang==='en' ? 'Still waiting' : 'Masih menunggu'">Still waiting</span><span class="v" x-text="money(waitingTotal)"></span></div>
                </div>
                <div class="uj-ct-split">
                    @foreach (['type' => ['By type', 'Mengikut jenis'], 'name' => ['By person', 'Mengikut orang']] as $key => [$en, $ms])
                        <div>
                            <h4 x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</h4>
                            <template x-for="t in byKey(@js($key)).slice(0, 8)" :key="t.key">
                                <div class="uj-ct-bar">
                                    <span class="k" x-text="@js($key) === 'type' ? typeLabel(t.key) : t.key"></span>
                                    <span class="v" x-text="money(t.v)"></span>
                                    <span class="trk"><i :style="'width:' + (t.v / byKey(@js($key))[0].v * 100) + '%'"></i></span>
                                </div>
                            </template>
                            <div x-show="byKey(@js($key)).length > 8" style="font-size:12px;color:var(--muted);padding-top:6px;" x-text="($store.ui.lang==='en' ? 'and ' : 'dan ') + (byKey(@js($key)).length - 8) + ($store.ui.lang==='en' ? ' more in the CSV' : ' lagi dalam CSV')"></div>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="uj-card">
                <div class="uj-card-head" style="justify-content:space-between;">
                    <h3 class="uj-card-title" x-text="$store.ui.lang==='en' ? 'Company claims' : 'Tuntutan syarikat'">Company claims</h3>
                    <span x-show="stuckCount > 0" x-cloak style="font-size:11.5px;font-weight:600;color:var(--red-active,#b01b22);background:var(--red-tint);padding:4px 10px;border-radius:8px;display:inline-flex;align-items:center;gap:6px;">
                        <span style="width:6px;height:6px;border-radius:50%;background:var(--red);"></span>
                        <span x-text="stuckCount + ($store.ui.lang==='en' ? ' stuck > 5 days' : ' tersekat > 5 hari')"></span>
                    </span>
                </div>
                <div class="uj-cl-all-head" style="display:flex;gap:14px;padding:9px 20px;font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.03em;border-top:1px solid var(--hairline);">
                    <div style="width:78px;" x-text="$store.ui.lang==='en' ? 'Date' : 'Tarikh'">Date</div>
                    <div style="flex:1;min-width:0;" x-text="$store.ui.lang==='en' ? 'Employee' : 'Pekerja'">Employee</div>
                    <div style="width:15px;flex:none;"></div>
                    <div class="uj-cl-all-type" style="width:84px;" x-text="$store.ui.lang==='en' ? 'Type' : 'Jenis'">Type</div>
                    <div style="width:96px;text-align:right;" x-text="$store.ui.lang==='en' ? 'Amount' : 'Jumlah'">Amount</div>
                    <div class="uj-cl-all-st" style="width:180px;" x-text="$store.ui.lang==='en' ? 'Where it is' : 'Di mana'">Where it is</div>
                </div>
                <template x-for="(r, i) in list" :key="i">
                    <div class="uj-cl-all-row" style="display:flex;align-items:center;gap:14px;padding:11px 20px;border-bottom:1px solid var(--hairline-soft);"
                         :style="isStuck(r) ? { background: 'linear-gradient(90deg,rgba(214,35,43,.045),transparent 55%)' } : {}">
                        <div class="c-date" style="width:78px;font-size:12px;color:var(--muted);" x-text="fmtDate(r.date)"></div>
                        <div class="c-name" style="flex:1;min-width:0;font-size:13px;color:var(--ink);font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" x-text="r.name"></div>
                        {{-- That person's claim form for the claim's month. --}}
                        <a class="c-form" x-show="r.form" :href="r.form" style="flex:none;color:var(--muted);display:inline-flex;"
                           :title="$store.ui.lang==='en' ? 'Claim form for this month' : 'Borang tuntutan bulan ini'"
                           :aria-label="$store.ui.lang==='en' ? 'Claim form for this month' : 'Borang tuntutan bulan ini'">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
                        </a>
                        <div class="uj-cl-all-type c-type" style="width:84px;font-size:12px;color:var(--muted);" x-text="typeLabel(r.type)"></div>
                        <div class="c-amt" style="width:96px;text-align:right;font-size:13px;font-weight:600;color:var(--ink);font-family:var(--font-mono);" x-text="r.currency + ' ' + r.amount.toFixed(2)"></div>
                        <div class="uj-cl-all-st c-st" style="width:180px;font-size:11.5px;line-height:1.35;display:flex;flex-direction:column;">
                            <template x-if="r.status === 'submitted'"><span><span style="font-weight:500;" :style="isStuck(r) ? 'color:var(--red-active,#b01b22)' : 'color:var(--ink)'" x-text="$store.ui.lang==='en' ? 'With manager' : 'Dengan pengurus'"></span><span :style="isStuck(r) ? 'color:var(--red-active,#b01b22)' : 'color:var(--muted)'" x-text="($store.ui.lang==='en' ? ' · to verify · ' : ' · sahkan · ') + daysAgo(r.changed) + ($store.ui.lang==='en' ? 'd' : 'h') + (isStuck(r) ? ' ⚠' : '')"></span></span></template>
                            <template x-if="r.status === 'verified'"><span><span style="font-weight:500;" :style="isStuck(r) ? 'color:var(--red-active,#b01b22)' : 'color:var(--ink)'" x-text="$store.ui.lang==='en' ? 'With management' : 'Dengan pihak pengurusan'"></span><span :style="isStuck(r) ? 'color:var(--red-active,#b01b22)' : 'color:var(--muted)'" x-text="($store.ui.lang==='en' ? ' · to approve · ' : ' · lulus · ') + daysAgo(r.changed) + ($store.ui.lang==='en' ? 'd' : 'h') + (isStuck(r) ? ' ⚠' : '')"></span></span></template>
                            <template x-if="r.status === 'approved' && !r.inRun"><span><span style="font-weight:500;color:var(--success-ink,#14614a);" x-text="$store.ui.lang==='en' ? 'Approved' : 'Diluluskan'"></span>@if($payrollAllowed)<span style="color:var(--muted);" x-text="r.payroll ? ($store.ui.lang==='en' ? ' · ' + r.payroll + ' payroll' : ' · gaji ' + r.payroll) : ($store.ui.lang==='en' ? ' · pays next run' : ' · gaji berikutnya')"></span>@endif</span></template>
                            <template x-if="r.status === 'approved' && r.inRun"><span><span style="font-weight:500;color:#1b4a72;" x-text="$store.ui.lang==='en' ? 'In payroll' : 'Dalam gaji'"></span><span style="color:var(--muted);" x-text="' · ' + r.payroll"></span></span></template>
                            <template x-if="r.status === 'paid'"><span style="color:var(--muted);" x-text="($store.ui.lang==='en' ? 'Paid' : 'Dibayar') + (r.payroll ? ' · ' + r.payroll : '')"></span></template>
<template x-if="r.status === 'cancelled'"><span style="color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Cancelled' : 'Dibatalkan'"></span></template>
                                                        <template x-if="r.status === 'rejected'"><span style="color:var(--error,#cf2d56);font-weight:500;" x-text="$store.ui.lang==='en' ? 'Rejected' : 'Ditolak'"></span></template>
                        </div>
                    </div>
                </template>
                <div x-show="list.length === 0" x-cloak style="padding:32px 20px;text-align:center;">
                    <div style="font-size:13px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'No claims match those filters.' : 'Tiada tuntutan padan dengan penapis itu.'">No claims match those filters.</div>
                </div>
            </div>
        </div>
    @endif
</div>
@endsection
