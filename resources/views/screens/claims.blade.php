@extends('layouts.app')

{{--
    Claims — one view, three pages (public/_claims-revamp.html is the approved mock).

    My Claims (screen `claims`), a person's OWN things only, two tabs:
      Claim back   one claim, asked as three questions (partials.claims-apply)
      My claims    spend-by-category ledger + own claims with an approval timeline

    Approvals > Claims (screen `approvals-claims`), other people's claims:
      the verify and approve queues, as Waiting and Decided

    Payroll & Claims > All Claims (screen `claims-all`), management/hr:
      the HR view: by payroll, what is stuck, who approved (partials.claims-hr-ledger)

    AppController::screen sends the old `?tab=approvals` / `?tab=all` addresses and the
    `claims-approvals` / `claim-approvals` slugs to the page that now holds them, so
    notification links still land on the queue. Tabs are client-side (partial-nav only
    intercepts sidebar links).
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
    // Which of the three pages this is. Each shows its own part only.
    $queueMode = ($screen ?? 'claims') === 'approvals-claims';
    $allMode = ($screen ?? 'claims') === 'claims-all';
    $ownMode = ! $queueMode && ! $allMode;
    $showQueue = $queueMode && $isApprover;
    $showAll = $allMode && $privileged;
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

    // My claims filter: month by the claim's own date (the claim form PDF's rule) and a status group.
    $mineGroup = ['submitted' => 'waiting', 'verified' => 'waiting', 'approved' => 'approved', 'paid' => 'paid', 'rejected' => 'declined', 'cancelled' => 'cancelled'];
    $mineRows = $myClaims->map(fn ($c) => ['m' => $c->date->format('Y-m'), 's' => $mineGroup[$c->status] ?? $c->status, 'a' => (float) $c->amount])->values();
    $mineMonthLabels = $mineRows->pluck('m')->push(now()->format('Y-m'))->unique()->sortDesc()
        ->mapWithKeys(fn ($m) => [$m => [($d = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $m))->format('M Y'), $d->locale('ms')->translatedFormat('M Y')]]);
    $mineMonths = $mineRows->pluck('m')->unique()->sortDesc()->values();

    // The tab belongs to anyone who can approve, not to whoever happens to have
    // something pending — a cleared queue must not take the decision history with it.
    $tabs = $queueMode ? ['approvals'] : ($allMode ? ['all'] : ['apply', 'mine']);
    $requested = request()->query('tab');
    $defaultTab = $queueMode ? 'approvals' : ($allMode ? 'all' : 'apply');
    $initialTab = in_array($requested, $tabs, true) ? $requested : $defaultTab;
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
    /* Summary chips (My claims) and the by-type / by-person split (company ledger). */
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
    /* The medical note on an approval row: its own line under the claim text, wrapping inside the Remark column. */
    .uj-cl .cl-ap-rem { min-width:0; }
    .uj-cl .cl-ap-rem .uj-stamp[data-medical-note] { display:flex; width:fit-content; max-width:100%; margin:4px 0 0; white-space:normal; line-height:1.35; }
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
        /* The payroll month on its own line under the claim, so no tap is needed to see it. */
        .uj-cl .uj-ap-row:has(.cl-ap-pay) { grid-template-areas:"name name name" "rem rem num" "pay pay pay" "date type acts"; }
        /* A pending row's Approve and Decline get their own line, so they squeeze nothing. */
        .uj-cl .uj-ap-row:has(.cl-ap-acts form) { grid-template-areas:"name name name" "rem rem num" "date type type" "acts acts acts"; }
        .uj-cl .uj-ap-row:has(.cl-ap-pay):has(.cl-ap-acts form) { grid-template-areas:"name name name" "rem rem num" "pay pay pay" "date type type" "acts acts acts"; }
        .uj-cl .cl-ap-pay { grid-area:pay; display:flex; gap:6px; align-items:baseline; flex-wrap:wrap; }
    }
    .uj-cl .cl-ap-pay b { font-weight:500; color:var(--ink); }
    /* The company ledger, HR view (partials.claims-hr-ledger). */
    /* Room under the list so the floating Setup pill never sits on the pager. */
    .uj-ch { display:flex; flex-direction:column; gap:14px; min-width:0; padding-bottom:56px; }
    /* 1. The payroll month, with previous and next. */
    .uj-ch-month { display:flex; flex-direction:column; gap:4px; }
    .uj-ch-month-nav { display:flex; align-items:center; gap:8px; }
    .uj-ch-month-t { font-size:22px; font-weight:600; letter-spacing:-.015em; color:var(--ink); margin:0; }
    .uj-ch-arrow { display:inline-flex; align-items:center; justify-content:center; width:32px; height:32px; border-radius:9px; border:1px solid var(--hairline); color:var(--ink); background:var(--card,#fff); }
    .uj-ch-arrow:hover { border-color:var(--muted-soft); }
    .uj-ch-arrow:focus-visible { outline:2px solid var(--red); outline-offset:2px; }
    .uj-ch-arrow svg { width:16px; height:16px; }
    .uj-ch-month-s { font-size:13px; color:var(--muted); margin:0; }
    /* 2. Three steps joined by arrows. */
    .uj-ch-flow { display:grid; grid-template-columns:minmax(0,1fr) 28px minmax(0,1fr) 28px minmax(0,1fr); align-items:stretch; }
    .uj-ch-flow-arrow { display:flex; align-items:center; justify-content:center; color:var(--muted-soft); }
    .uj-ch-flow-arrow svg { width:18px; height:18px; }
    .uj-ch-step { display:flex; flex-direction:column; gap:3px; padding:14px 16px; text-decoration:none; color:inherit; transition:border-color .15s, box-shadow .15s; min-width:0; position:relative; }
    /* Only the chosen step gets the dark outline; hover just tints. */
    .uj-ch-step:hover { background:var(--shelf,#fbfbf9); }
    .uj-ch-step:focus-visible { outline:2px solid var(--red); outline-offset:2px; }
    .uj-ch-step[data-on] { border-color:var(--ink); box-shadow:0 0 0 1px var(--ink); background:var(--shelf,#fbfbf9); }
    .uj-ch-step .n { width:22px; height:22px; border-radius:50%; background:var(--ink); color:#fff; font-size:12px; font-weight:600; display:inline-flex; align-items:center; justify-content:center; margin-bottom:4px; }
    .uj-ch-step .l { font-size:13px; font-weight:600; color:var(--ink); }
    .uj-ch-step .v { font-family:var(--font-mono); font-variant-numeric:tabular-nums; font-size:22px; font-weight:600; letter-spacing:-.02em; color:var(--ink); margin:2px 0; }
    .uj-ch-step .s { font-size:12.5px; color:var(--muted); line-height:1.4; }
    .uj-ch-step .d { font-size:12.5px; color:var(--ink); line-height:1.4; margin-top:6px; padding-top:8px; border-top:1px solid var(--hairline-soft); }
    .uj-ch-total { font-size:13px; color:var(--ink); font-weight:500; margin:-4px 0 0; }
    .uj-ch-total a { color:var(--red); font-weight:600; text-decoration:none; }
    .uj-ch-filters { display:flex; gap:9px; align-items:center; flex-wrap:wrap; }
    .uj-ch-filters .uj-tr-sel { height:38px; max-width:100%; }
    .uj-ch-search { position:relative; flex:1 1 220px; min-width:0; }
    .uj-ch-search svg { position:absolute; left:12px; top:50%; transform:translateY(-50%); width:15px; height:15px; color:var(--muted-soft); }
    .uj-ch-search input { height:38px; padding-left:34px; font-size:13px; }
    .uj-ch-btn { height:38px; padding:0 14px; font-size:12.5px; display:inline-flex; align-items:center; gap:7px; text-decoration:none; white-space:nowrap; }
    .uj-ch-btn[aria-disabled] { opacity:.45; pointer-events:none; }
    .uj-ch-list { overflow:hidden; }
    /* 3. Needs attention: one calm box, one line per matter, each with its button. */
    .uj-ch-att { border:1px solid var(--amber-line, #ecd9a8); background:var(--amber-tint, #fdf8ec); border-radius:12px; padding:12px 16px; }
    .uj-ch-att h3 { margin:0 0 6px; font-size:13px; font-weight:600; color:var(--amber-ink); }
    .uj-ch-att ul { list-style:none; margin:0; padding:0; display:flex; flex-direction:column; }
    .uj-ch-att li { display:flex; align-items:center; gap:12px; padding:6px 0; font-size:13px; color:var(--ink); }
    .uj-ch-att li + li { border-top:1px solid var(--amber-line, #ecd9a8); }
    .uj-ch-att li span { flex:1 1 auto; min-width:0; }
    .uj-ch-att .uj-ch-btn { height:32px; background:var(--card,#fff); }
    .uj-ch-count { display:inline-flex; align-items:center; justify-content:center; min-width:18px; height:18px; padding:0 5px; border-radius:9px; background:var(--ink); color:#fff; font-size:11px; font-weight:600; }
    .uj-ch-more-f { flex:1 1 100%; display:flex; flex-wrap:wrap; align-items:flex-end; gap:10px 14px; padding:12px 14px; border:1px solid var(--hairline); border-radius:12px; background:var(--card,#fff); }
    .uj-ch-more-f label { display:flex; flex-direction:column; gap:4px; font-size:12px; color:var(--muted); }
    .uj-ch-more-f .uj-ch-check { flex-direction:row; align-items:center; gap:7px; height:38px; font-size:13px; color:var(--ink); }
    .uj-ch-more-f .uj-ch-check input { width:16px; height:16px; accent-color:var(--ink); }
    .uj-ch-clear { font-size:var(--t-sm); color:var(--red); text-decoration:none; white-space:nowrap; align-self:center; }
    .uj-lv-empty .uj-ch-link { display:inline-block; margin-top:10px; font-weight:600; }
    .uj-lv-empty .uj-ch-link span { display:inline; color:var(--red); max-width:none; margin:0; }
    /* 4. The list: who, what for, amount, now. */
    .uj-ch-grid { display:grid; grid-template-columns:minmax(160px,1fr) minmax(180px,1.3fr) 110px minmax(240px,1.5fr) 10px; gap:16px; align-items:start; padding:12px 20px; }
    .uj-ch-cols { border-bottom:1px solid var(--hairline); padding-top:9px; padding-bottom:9px; font-size:12px; font-weight:600; color:var(--muted); background:var(--shelf,#fbfbf9); }
    .uj-ch-cols .r { text-align:right; }
    .uj-ch-grp { display:flex; align-items:baseline; gap:8px; margin:0; padding:14px 20px 8px; font-size:13px; font-weight:600; color:var(--ink); border-top:1px solid var(--hairline); }
    .uj-ch-cols + .uj-ch-grp { border-top:0; }
    .uj-ch-grp small { font-size:12px; font-weight:400; color:var(--muted); }
    .uj-ch-grp-x > summary { cursor:pointer; list-style:revert; }
    .uj-ch-grp-x > summary:focus-visible { outline:2px solid var(--red); outline-offset:-2px; }
    .uj-ch-rw { border-top:1px solid var(--hairline-soft); }
    .uj-ch-grp + .uj-ch-rw { border-top:0; }
    .uj-ch-row { cursor:pointer; font-size:13.5px; color:var(--ink); transition:background .14s; }
    .uj-ch-row:hover { background:#fbfbf9; }
    .uj-ch-row:focus-visible { outline:2px solid var(--red); outline-offset:-2px; }
    .uj-ch-row > span { min-width:0; overflow-wrap:anywhere; line-height:1.4; }
    .uj-ch-row small { display:block; font-size:12px; color:var(--muted); margin-top:2px; }
    .uj-ch-row b { font-weight:600; }
    .uj-ch-row .c-what small { display:flex; align-items:center; gap:6px; }
    .uj-ch-row .c-what small i { width:7px; height:7px; border-radius:50%; flex:none; }
    .uj-ch-row .c-amt { font-family:var(--font-mono); font-variant-numeric:tabular-nums; font-weight:600; text-align:right; white-space:nowrap; }
    .uj-ch-row .c-now .t { font-weight:500; }
    .uj-ch-row .c-now[data-tone="amber"] .t { color:var(--amber-ink); }
    .uj-ch-row .c-now[data-tone="error"] .t { color:var(--red-active,#b01b22); font-weight:600; }
    .uj-ch-row .c-now[data-tone="info"] .t { color:var(--info-ink); }
    .uj-ch-row .c-now[data-tone="success"] .t { color:var(--success-ink); }
    .uj-ch-row .c-now[data-tone="muted"] .t { color:var(--muted); }
    .uj-ch-from { display:inline !important; margin-left:6px; padding:1px 6px; border-radius:6px; background:var(--shelf,#f4f4f1); color:var(--muted) !important; font-weight:400; font-size:11.5px !important; white-space:nowrap; }
    .uj-ch-row .uj-lv-chev { margin-top:5px; }
    .uj-ch-rw[data-open] .uj-lv-chev { transform:rotate(90deg); }
    .uj-ch-late { color:var(--red-active,#b01b22) !important; font-weight:600; }
    .uj-ch-dim { color:var(--muted-soft); }
    .uj-ch-in { display:grid; grid-template-columns:minmax(0,1.4fr) minmax(0,1fr); gap:20px; padding:4px 20px 16px; }
    .uj-ch-facts { display:grid; grid-template-columns:max-content minmax(0,1fr); gap:5px 16px; margin:0 0 14px; font-size:13px; }
    .uj-ch-facts > div { display:contents; }
    .uj-ch-facts dt { color:var(--muted); }
    .uj-ch-facts dd { margin:0; color:var(--ink); overflow-wrap:anywhere; }
    .uj-ch-in-side { display:flex; flex-direction:column; gap:8px; align-items:flex-start; }
    .uj-ch-link { font-size:var(--t-sm); color:var(--red); text-decoration:none; overflow-wrap:anywhere; }
    .uj-ch-dl { display:inline-flex; align-items:center; gap:6px; font-size:var(--t-sm); color:var(--muted); text-decoration:none; }
    .uj-ch-dl:hover { color:var(--ink); }
    .uj-ch-foot { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; padding:12px 20px; border-top:1px solid var(--hairline); font-size:var(--t-sm); color:var(--muted); }
    .uj-ch-pager { display:inline-flex; align-items:center; gap:8px; }
    .uj-ch-pg { font-family:var(--font-mono); font-size:12px; white-space:nowrap; }
    .uj-ch-split { padding:0; }
    .uj-ch-split summary { cursor:pointer; padding:14px 20px; font-size:13px; font-weight:600; color:var(--ink); }
    .uj-ch-split[open] summary { border-bottom:1px solid var(--hairline-soft); }
    .uj-ch-split .uj-ct-split { margin:0; padding:14px 20px 16px; }
    .uj-ch-more { font-size:12px; color:var(--muted); padding-top:6px; }
    /* Phone: the steps stack, with the arrows pointing down; each claim is a small card. */
    @media (max-width:900px) {
        .uj-ch-cols { display:none; }
        .uj-ch-grid.uj-ch-row { grid-template-columns:minmax(0,1fr) auto; grid-template-areas:"emp amt" "what what" "now now"; gap:6px 12px; padding:13px 16px; }
        .uj-ch-row .c-emp { grid-area:emp; }
        .uj-ch-row .c-amt { grid-area:amt; }
        .uj-ch-row .c-what { grid-area:what; }
        .uj-ch-row .c-now { grid-area:now; }
        .uj-ch-row .uj-lv-chev { display:none; }
        .uj-ch-grp { padding:14px 16px 8px; }
        .uj-ch-in { grid-template-columns:1fr; padding:2px 16px 16px; gap:12px; }
        .uj-ch-foot { padding:12px 16px; }
    }
    @media (max-width:720px) {
        .uj-ch-flow { grid-template-columns:1fr; grid-template-rows:auto 22px auto 22px auto; }
        .uj-ch-flow-arrow svg { transform:rotate(90deg); }
        .uj-ch-month-t { font-size:19px; }
        .uj-ch-btn { flex:1 1 calc(50% - 5px); justify-content:center; }
        .uj-ch-search { flex-basis:100%; }
        .uj-ch-filters [data-claims-export] { flex-basis:100%; white-space:normal; height:auto; min-height:38px; padding:8px 14px; text-align:center; }
        .uj-ch-grp { flex-wrap:wrap; }
        .uj-ch-more-f label { flex:1 1 calc(50% - 7px); }
        .uj-ch-more-f .uj-tr-sel { width:100%; }
        .uj-ch-att li { flex-wrap:wrap; }
        .uj-ch-att li .uj-ch-btn { flex:0 0 auto; }
    }
</style>

@if ($showQueue)
@include('partials.guide', [
    'key' => 'approvals-claims',
    'en'  => [
        'title' => 'Approvals: claims',
        'body'  => 'Other people\'s claims wait here for you. Waiting is what needs your decision; Decided is what you already did. The red number beside this page in the menu counts what is waiting.',
        'who'   => 'Managers verify · Directors approve',
        'steps' => [
            'Open Waiting and pick a request.',
            'Verify it, or give the final approval if that is your role. Say why when you reject one.',
            'Use Decided to look back at what you already did.',
        ],
    ],
    'ms'  => [
        'title' => 'Kelulusan: tuntutan',
        'body'  => 'Tuntutan orang lain menunggu anda di sini. Menunggu ialah yang perlukan keputusan anda; Diputuskan ialah yang sudah anda buat. Nombor merah di sebelah halaman ini dalam menu mengira yang sedang menunggu.',
        'who'   => 'Pengurus sahkan · Pengarah luluskan',
        'steps' => [
            'Buka Menunggu dan pilih satu permohonan.',
            'Sahkan, atau beri kelulusan akhir jika itu peranan anda. Nyatakan sebab jika anda menolak.',
            'Guna Diputuskan untuk melihat semula apa yang sudah anda putuskan.',
        ],
    ],
])
@else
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
    // The All claims tab speaks to HR; the screen switches the copy with the tab.
    'alt' => $showAll ? [
        'en' => [
            'title' => 'All claims',
            'body' => 'Each payroll month and the claims in it, from approval to payment.',
            'who' => 'HR · Management',
            'steps' => [
                'Pick the payroll month at the top. It opens on the month to act on next.',
                'Read the three steps: not approved yet, approved, paid in payroll. Click a step to see its claims.',
                'Check anything under Needs attention.',
            ],
        ],
        'ms' => [
            'title' => 'Semua tuntutan',
            'body' => 'Setiap bulan gaji dan tuntutan di dalamnya, dari kelulusan hingga bayaran.',
            'who' => 'HR · Pengurusan',
            'steps' => [
                'Pilih bulan gaji di atas. Ia dibuka pada bulan yang perlu diuruskan dahulu.',
                'Baca tiga langkah: belum lulus, sudah lulus, dibayar dalam gaji. Klik langkah untuk melihat tuntutannya.',
                'Semak apa-apa di bawah Perlu perhatian.',
            ],
        ],
    ] : null,
    'altOn' => $initialTab === 'all',
])

@endif

<div class="uj-lv uj-cl" x-data="{
        tab: @js($initialTab),
        {{-- The All claims table takes the wide page measure; the staff tabs keep theirs. --}}
        measure() {
            this.$root.closest('.uj-main')?.classList.toggle('uj-main--wide', this.tab === 'all');
            {{-- The page intro speaks to staff; on All claims it speaks to HR. --}}
            window.dispatchEvent(new CustomEvent('uj-page-sub', { detail: this.tab === 'all'
                ? { en: 'Each month\'s claims: who they wait for, what goes into the payroll and what is paid.', ms: 'Tuntutan setiap bulan: siapa yang ditunggu, apa yang masuk gaji dan apa yang sudah dibayar.' }
                : null }));
            window.dispatchEvent(new CustomEvent('uj-guide-alt', { detail: this.tab === 'all' }));
            this.tabInView();
        },
        {{-- On a phone the tab bar scrolls: keep the open tab fully in view. --}}
        {{-- After layout and fonts, and again when the language changes the tab widths. --}}
        tabInView() {
            const settle = document.fonts?.ready ?? Promise.resolve();
            this.$nextTick(() => settle.then(() => requestAnimationFrame(() => {
                const bar = this.$root.querySelector('.uj-lv-tabs');
                const on = bar?.querySelector('[data-on]');
                if (!bar || !on || bar.scrollWidth <= bar.clientWidth) { return; }
                const b = bar.getBoundingClientRect(), r = on.getBoundingClientRect();
                if (r.right > b.right) { bar.scrollLeft += r.right - b.right + 12; } else if (r.left < b.left) { bar.scrollLeft -= b.left - r.left + 12; }
            })));
        },
        go(t) {
            this.tab = t;
            this.measure();
            const u = new URL(window.location);
            t === @js($defaultTab) ? u.searchParams.delete('tab') : u.searchParams.set('tab', t);
            history.replaceState(null, '', u);
        },
    }" x-init="measure(); $watch('$store.ui.lang', () => tabInView())">

    @if ($ownMode)
    <div class="uj-lv-tabs" role="tablist">
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'apply' ? '' : null"
                :aria-selected="tab === 'apply'" @click="go('apply')"
                x-text="$store.ui.lang==='en' ? 'Claim back' : 'Tuntut balik'">Claim back</button>
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'mine' ? '' : null"
                :aria-selected="tab === 'mine'" @click="go('mine')"
                x-text="$store.ui.lang==='en' ? 'My claims' : 'Tuntutan saya'">My claims</button>
    </div>

    {{-- ── Claim back ── --}}
    <div role="tabpanel" x-show="tab === 'apply'" x-cloak>
        @include('partials.claims-apply')
    </div>

    {{-- ── My claims: the list first (status, amount, payroll month), the yearly ledger after ── --}}
    <div role="tabpanel" x-show="tab === 'mine'" x-cloak class="uj-lv-panel">
        <div x-data="{ fm: '', fs: '', rows: @js($mineRows), labels: @js($mineMonthLabels), now: @js(now()->format('Y-m')),
                       keep(m, s) { return (! this.fm || m === this.fm) && (! this.fs || s === this.fs) },
                       get shown() { return this.rows.filter(r => this.keep(r.m, r.s)) } }">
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
                {{-- On All months it is this month's form. --}}
                <form method="get" action="{{ route('claims.form', $employee) }}" style="display:flex;gap:9px;align-items:center;flex-wrap:wrap;margin:0 0 12px;">
                    @if ($myClaims->isNotEmpty())
                        <label class="uj-sr-only" for="mine-month" x-text="$store.ui.lang==='en' ? 'Month' : 'Bulan'">Month</label>
                        <select id="mine-month" class="uj-tr-sel" style="height:36px;" x-model="fm" data-mine-month>
                            <option value="" x-text="$store.ui.lang==='en' ? 'All months' : 'Semua bulan'">All months</option>
                            @foreach ($mineMonths as $m)
                                <option value="{{ $m }}" x-text="$store.ui.lang==='en' ? @js($mineMonthLabels[$m][0]) : @js($mineMonthLabels[$m][1])">{{ $mineMonthLabels[$m][0] }}</option>
                            @endforeach
                        </select>
                        <label class="uj-sr-only" for="mine-status">Status</label>
                        <select id="mine-status" class="uj-tr-sel" style="height:36px;" x-model="fs" data-mine-status>
                            @foreach (['' => ['All', 'Semua'], 'waiting' => ['Waiting', 'Menunggu'], 'approved' => ['Approved', 'Diluluskan'], 'paid' => ['Paid', 'Dibayar'], 'declined' => ['Declined', 'Ditolak'], 'cancelled' => ['Cancelled', 'Dibatalkan']] as $v => [$en, $ms])
                                <option value="{{ $v }}" x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</option>
                            @endforeach
                        </select>
                        <span style="font-size:var(--t-sm);color:var(--muted);" data-mine-count
                              x-text="shown.length + ($store.ui.lang==='en' ? (shown.length === 1 ? ' claim, ' : ' claims, ') : ' tuntutan, ') + 'RM ' + shown.reduce((t, r) => t + r.a, 0).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })">{{ $myClaims->count() }} {{ Str::plural('claim', $myClaims->count()) }}, {{ $money($myClaims->sum('amount')) }}</span>
                    @endif
                    <input type="hidden" name="month" value="{{ now()->format('Y-m') }}" :value="fm || now" data-form-month>
                    <button type="submit" class="uj-btn-ghost" style="height:36px;padding:0 14px;font-size:var(--t-sm);display:inline-flex;align-items:center;gap:7px;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
                        <span x-text="$store.ui.lang==='en' ? 'Download form, ' + labels[fm || now][0] : 'Muat turun borang, ' + labels[fm || now][1]">Download form, {{ now()->format('M Y') }}</span>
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
                    <div class="uj-lv-rw" x-data="{ open: false }" :data-open="open ? '' : null" x-show="keep(@js($c->date->format('Y-m')), @js($mineGroup[$c->status] ?? $c->status))">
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
                    @if ($loop->last)
                        <div class="uj-lv-empty" x-show="! shown.length" x-cloak data-mine-none>
                            <span x-text="$store.ui.lang==='en' ? 'No claims match this month and status.' : 'Tiada tuntutan untuk bulan dan status ini.'">No claims match this month and status.</span>
                            <button type="button" class="uj-btn-ghost" style="height:34px;padding:0 14px;font-size:var(--t-sm);margin-top:8px;" @click="fm = ''; fs = ''"
                                    x-text="$store.ui.lang==='en' ? 'Show all' : 'Tunjuk semua'">Show all</button>
                        </div>
                    @endif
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

    @endif

    {{-- ── Approvals ── --}}
    @if ($showQueue)
        {{-- `st` is the status pill, `queue` the verify/approve split inside Pending. Opens
             on the pill in the URL (the filter bar keeps it), else Pending when anything
             waits, else Approved, so an idle approver lands on something. --}}
        @php
            $stInitial = in_array(request()->query('st'), ['pending', 'approved', 'rejected', 'cancelled'], true)
                ? request()->query('st') : 'pending';
        @endphp
        <div role="tabpanel" x-show="tab === 'approvals'" x-cloak
             x-data="{ st: @js($stInitial), queue: @js($verifyCount > 0 ? 'verify' : 'approve') }"
             class="uj-lv-panel">
            @include('partials.approval-toolbar', [
                'queue' => true,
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
                    @include('partials.approval-empty', ['kind' => 'claims'])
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
                        @include('partials.claims-review-queue', ['items' => $list, 'mode' => null, 'payCol' => $state === 'approved'])
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    {{-- ── All claims — the HR view (management / hr): each payroll month in three steps ── --}}
    @if ($showAll)
        <div role="tabpanel" x-show="tab === 'all'" x-cloak class="uj-lv-panel">
            @include('partials.claims-hr-ledger')
        </div>
    @endif
</div>
@endsection
