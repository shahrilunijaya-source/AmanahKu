@extends('layouts.app')

{{--
    Leave — one view, two pages.

    My Leave (screen `leave`) holds a person's OWN things only, two tabs:

      Apply      staff — one application, asked as three questions
      My leave   staff — balances, own requests, who else is away

    Approvals > Leave (screen `approvals-leave`) holds other people's requests: the two
    review queues, as Waiting and Decided. AppController::screen sends the old
    `/app/leave?tab=approvals` address (and every notification that still carries it) here
    for anyone who can review, so those links open the queue as before.

    Tabs are client-side: partial-nav only intercepts sidebar links, so a real href
    here would full-reload the screen.
--}}

@php
    /**
     * Per-type presentation: icon accent, tile tint, and the plain-English sentence
     * for what the type covers. Category colour carries meaning — planned green,
     * health blue, family purple, life event slate, in-lieu teal, unplanned red,
     * unpaid grey. Quotas and the doc/notice flags are never hardcoded here; they
     * are read live from leave_types so HR changing a rule changes this screen.
     *
     * @var array<string, array{0:null, 1:string, 2:string, 3:string, 4:string}>
     */
    $leaveMeta = [
        'annual'          => [null, '#2f8f5b', '#e7f4ec', 'Planned paid time off from your yearly entitlement.', 'Cuti bergaji yang dirancang daripada kelayakan tahunan anda.'],
        'medical'         => [null, '#2d6fb3', '#e7f0f9', 'Sick leave certified by a doctor. Attach the MC.', 'Cuti sakit yang disahkan doktor. Lampirkan MC.'],
        'hospitalization' => [null, '#2d6fb3', '#e7f0f9', 'Extended sick leave while you are warded. Attach the hospital letter.', 'Cuti sakit lanjutan semasa dimasukkan ke hospital. Lampirkan surat hospital.'],
        'maternity'       => [null, '#8e5bd6', '#f1eafb', 'Paid leave for the mother around childbirth.', 'Cuti bergaji untuk ibu semasa bersalin.'],
        'paternity'       => [null, '#8e5bd6', '#f1eafb', 'Paid leave for the father around the birth of his child.', 'Cuti bergaji untuk bapa semasa kelahiran anak.'],
        'replacement'     => [null, '#1f8a8a', '#e3f4f4', 'Time off for working a rest day or public holiday.', 'Cuti ganti kerana bekerja pada hari rehat atau cuti umum.'],
        'emergency'       => [null, '#c0392b', '#fbeae8', 'A genuine unplanned absence. Comes off your Annual balance.', 'Ketiadaan mendadak yang sebenar. Ditolak daripada baki tahunan anda.'],
        'compassionate'   => [null, '#5b708a', '#eaeef3', 'Bereavement leave for an immediate family member.', 'Cuti ihsan atas kematian ahli keluarga terdekat.'],
        'marriage'        => [null, '#5b708a', '#eaeef3', 'Leave for your own marriage.', 'Cuti untuk perkahwinan anda sendiri.'],
        'unpaid'          => [null, '#8a8f98', '#eef0f2', 'Approved leave without pay, once your paid balance is spent.', 'Cuti tanpa gaji yang diluluskan, setelah baki bergaji anda habis.'],
    ];

    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');

    $pending = $myRequests->whereIn('status', ['submitted', 'verified']);
    $reviewCount = $leaveToVerify->count() + $leaveToApprove->count();
    // Final approvers get one list of every pending request, each row labelled with where it
    // is: theirs to verify, theirs to approve, or still with someone else's manager. A plain
    // manager only ever has the verify rows.
    $pendingList = $leaveToVerify->concat($leaveToApprove)->concat($leaveAwaitingVerification ?? collect())
        ->sortByDesc('created_at')->values();
    $pendingCount = $pendingList->count();

    // Ledger: every type the person carries a real entitlement in, with the days
    // already spent and the days still awaiting a decision.
    // Emergency spends Annual's balance, so its pending days are counted on Annual's line.
    // Split by year as LeaveLedger::pendingDays() does: a January request seen in December
    // is pending on next year's balance, and a request across 31 December on both.
    $pendingByTypeYear = [];
    foreach ($pending as $r) {
        $balanceTypeId = $r->leaveType?->deducts_from_leave_type_id ?: $r->leave_type_id;
        foreach (\App\Services\LeaveLedger::daysByYear($r) as $y => $d) {
            $pendingByTypeYear[$balanceTypeId][$y] = ($pendingByTypeYear[$balanceTypeId][$y] ?? 0.0) + $d;
        }
    }
    // A line without a year (a granted quota) counts every pending day of its type.
    $pendingFor = fn ($b) => (float) ($b->year
        ? ($pendingByTypeYear[$b->leave_type_id][$b->year] ?? 0.0)
        : array_sum($pendingByTypeYear[$b->leave_type_id] ?? []));
    // A granted type (Replacement) carries no yearly entitlement: its quota is the sum of
    // what HR has granted, so that sum is the denominator its line counts against.
    $myGrants = $myLeaveGrants ?? collect();
    $grantedByType = $myGrants->groupBy('leave_type_id')->map(fn ($g) => (float) $g->sum('days'));
    $quotaFor = fn ($b) => $b->leaveType?->is_hr_granted_only
        ? $grantedByType->get($b->leave_type_id, 0.0)
        : $b->effectiveEntitlement();
    $ledger = $balances->filter(fn ($b) => $quotaFor($b) > 0)
        ->sortByDesc($quotaFor);

    $statusTone = ['cancelled' => 'muted', 'approved' => 'success', 'verified' => 'amber', 'submitted' => 'amber', 'rejected' => 'error', 'draft' => 'muted'];
    $statusEn = ['cancelled' => 'Cancelled', 'approved' => 'Approved', 'verified' => 'With management', 'submitted' => 'With your manager', 'rejected' => 'Declined', 'draft' => 'Draft'];
    $statusMs = ['cancelled' => 'Dibatalkan', 'approved' => 'Diluluskan', 'verified' => 'Dengan pengurusan', 'submitted' => 'Dengan pengurus', 'rejected' => 'Ditolak', 'draft' => 'Draf'];

    // A plain manager only recommends — scopeToApprove() closes for them — so the tab is
    // named for what they can actually do.
    $givesFinalApproval = $givesFinalApproval ?? false;
    $tabWordEn = $givesFinalApproval ? 'Approvals' : 'To verify';
    $tabWordMs = $givesFinalApproval ? 'Kelulusan' : 'Untuk disahkan';

    // The queue page shows the queues and nothing else; My Leave never shows them.
    $queueMode = ($screen ?? 'leave') === 'approvals-leave';
    $showApprovals = $queueMode;

    $tabs = $queueMode ? ['approvals'] : ['apply', 'mine'];
    $initialTab = $queueMode ? 'approvals' : (in_array(request()->query('tab'), $tabs, true) ? request()->query('tab') : 'apply');
    // A failed submit must land back on the form holding the rejected input, not on
    // whichever tab the URL still says.
    $initialTab = $errors->any() ? 'apply' : $initialTab;
@endphp

@section('screen')
@if ($queueMode)
@include('partials.guide', [
    'key' => 'approvals-leave',
    'en'  => [
        'title' => 'Approvals: leave requests',
        'body'  => 'Other people\'s leave requests wait here for you. Waiting is what needs your decision; Decided is what you already did. The red number beside this page in the menu counts what is waiting.',
        'who'   => 'Managers verify · Directors approve',
        'steps' => [
            'Open Waiting and pick a request.',
            'Verify it, or give the final approval if that is your role. Say why when you send one back.',
            'Use Decided to look back at what you already did.',
        ],
    ],
    'ms'  => [
        'title' => 'Kelulusan: permohonan cuti',
        'body'  => 'Permohonan cuti orang lain menunggu anda di sini. Menunggu ialah yang perlukan keputusan anda; Diputuskan ialah yang sudah anda buat. Nombor merah di sebelah halaman ini dalam menu mengira yang sedang menunggu.',
        'who'   => 'Pengurus sahkan · Pengarah luluskan',
        'steps' => [
            'Buka Menunggu dan pilih satu permohonan.',
            'Sahkan, atau beri kelulusan akhir jika itu peranan anda. Nyatakan sebab jika anda menghantarnya semula.',
            'Guna Diputuskan untuk melihat semula apa yang sudah anda putuskan.',
        ],
    ],
])
@else
@include('partials.guide', [
    'key' => 'leave',
    'en'  => [
        'title' => 'Leave',
        'body'  => 'Apply for leave in three steps: the type, the days, then anything you need to attach. Each application is checked against the balance you have left and sent to your manager to verify, then to management for final approval. Approved days come off the balance shown at the top.',
        'who'   => 'Staff apply · Managers verify · Management approves',
        'steps' => [
            'Apply — pick the leave type. Your remaining balance is shown on each one.',
            'Choose the first and last day. The day count, and what it leaves you with, is worked out as you type.',
            'Attach a document if the type needs one. Sick and hospitalisation leave always do.',
            'Send it. Follow it under "My leave", where each request shows exactly who is holding it.',
        ],
    ],
    'ms'  => [
        'title' => 'Cuti',
        'body'  => 'Mohon cuti dalam tiga langkah: jenis, hari, kemudian apa-apa yang perlu dilampirkan. Setiap permohonan disemak dengan baki yang berbaki dan dihantar kepada pengurus untuk disahkan, kemudian kepada pengurusan untuk kelulusan akhir. Hari yang diluluskan ditolak daripada baki di bahagian atas.',
        'who'   => 'Staf mohon · Pengurus sahkan · Pengurusan luluskan',
        'steps' => [
            'Mohon — pilih jenis cuti. Baki anda ditunjukkan pada setiap satu.',
            'Pilih hari pertama dan terakhir. Bilangan hari, dan baki selepasnya, dikira sambil anda menaip.',
            'Lampirkan dokumen jika jenis itu memerlukannya. Cuti sakit dan hospital sentiasa perlu.',
            'Hantar. Ikuti di "Cuti saya", di mana setiap permohonan menunjukkan siapa yang memegangnya.',
        ],
    ],
])

@endif

<div class="uj-lv" x-data="{
        tab: @js($initialTab),
        go(t) {
            this.tab = t;
            // Keep the URL honest without navigating: a reload or a shared link lands
            // on the same tab, and partial-nav is never triggered.
            const u = new URL(window.location);
            t === 'apply' ? u.searchParams.delete('tab') : u.searchParams.set('tab', t);
            history.replaceState(null, '', u);
        },
    }">

    @unless ($queueMode)
    <div class="uj-lv-tabs" role="tablist">
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'apply' ? '' : null"
                :aria-selected="tab === 'apply'" @click="go('apply')"
                x-text="$store.ui.lang==='en' ? 'Apply' : 'Mohon'">Apply</button>
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'mine' ? '' : null"
                :aria-selected="tab === 'mine'" @click="go('mine')"
                x-text="$store.ui.lang==='en' ? 'My leave' : 'Cuti saya'">My leave</button>
    </div>

    {{-- ── Apply ── --}}
    <div role="tabpanel" x-show="tab === 'apply'" x-cloak>
        @include('partials.leave-apply', ['balances' => $applyBalances ?? $balances, 'applyYears' => $applyYears ?? []])
    </div>

    {{-- ── My leave ── --}}
    <div role="tabpanel" x-show="tab === 'mine'" x-cloak class="uj-lv-panel">
        @if (is_array(session('leaveCancelRefused')))
            {{-- A cancel refused because payroll already deducted part of the leave. --}}
            <div class="uj-lv-note" data-tone="bad" role="alert"
                 x-text="$store.ui.lang==='en' ? @js(session('leaveCancelRefused')['en']) : @js(session('leaveCancelRefused')['ms'])">{{ session('leaveCancelRefused')['en'] }}</div>
        @endif
        @if ($ledger->isNotEmpty())
            <div>
                <h3 class="uj-card-title" style="margin-bottom:3px;"><span x-text="$store.ui.lang==='en' ? 'Your balances, {{ now()->year }}' : 'Baki anda, {{ now()->year }}'">Your balances, {{ now()->year }}</span></h3>
                <p style="font-size:var(--t-sm);color:var(--muted);margin:0 0 12px;">
                    <span x-text="$store.ui.lang==='en'
                        ? 'Balances count approved days only. Days still awaiting a decision show in amber.'
                        : 'Baki mengira hari yang diluluskan sahaja. Hari yang masih menunggu keputusan ditunjukkan dalam warna amber.'"></span>
                    @if ($ledger->contains(fn ($b) => $b->carriedDays() > 0))
                        {{-- One pool: nothing records whether carried or new days go first, so nothing here says so. --}}
                        <span x-text="$store.ui.lang==='en'
                            ? 'Days carried from {{ now()->year - 1 }} join this year\'s days in one balance.'
                            : 'Hari yang dibawa dari {{ now()->year - 1 }} digabung dengan hari tahun ini dalam satu baki.'"></span>
                    @endif
                </p>
                <div class="uj-card">
                    @foreach ($ledger as $b)
                        @php
                            $slug = \App\Models\LeaveType::slug($b->leaveType?->name ?? '');
                            $m = $leaveMeta[$slug] ?? [null, '#8a8f98', '#eef0f2', '', ''];
                            $quota = $quotaFor($b);
                            $usedDays = max(0, $quota - (float) $b->balance);
                            $carried = $b->carriedDays();
                            $own = $quota - $carried;
                            $over = max(0, -(float) $b->balance);
                            $granted = (bool) $b->leaveType?->is_hr_granted_only;
                            $pendDays = $pendingFor($b);
                            $w = fn ($v) => $quota > 0 ? min(100, $v / $quota * 100) : 0;
                        @endphp
                        <div class="uj-lv-led" style="--acc:{{ $m[1] }};">
                            <span class="uj-lv-led-ico" style="background:{{ $m[2] }};">
                                @include('partials.leave-type-icon', ['slug' => $slug, 'accent' => $m[1]])
                            </span>
                            @php
                                $ledName = $b->leaveType?->name ?? '';
                                $ledYear = $b->year ? ' '.$b->year : '';
                                $ledNext = $b->year && ($showNextYear ?? false) ? (($myYears ?? [])[$b->leave_type_id][$b->year + 1] ?? null) : null;
                            @endphp
                            <span class="uj-lv-led-n">
                                <span x-text="$store.ui.lang==='en' ? @js(\App\Models\LeaveType::bareName($ledName).$ledYear) : @js(\App\Models\LeaveType::malayName($ledName).$ledYear)">{{ \App\Models\LeaveType::bareName($ledName).$ledYear }}</span>
                                @if ($ledNext)
                                    {{-- Side by side while both years matter: December, or leave booked in the next. --}}
                                    <small style="display:block;color:var(--muted);font-weight:400;"
                                           x-text="$store.ui.lang==='en' ? '{{ $b->year + 1 }}: {{ $num($ledNext['left']) }} of {{ $num($ledNext['quota']) }}' : '{{ $b->year + 1 }}: {{ $num($ledNext['left']) }} dari {{ $num($ledNext['quota']) }}'"></small>
                                @endif
                            </span>
                            @php
                                // One bar, full width = the year's days + carried. Taken, pending, then what is
                                // left in the type colour with the carried part hatched at the right end; that
                                // part shrinks only when fewer days are left than were carried.
                                $leftDays = max(0, (float) $b->balance - $pendDays);
                                $carryLeft = min($carried, $leftDays);
                            @endphp
                            <span class="uj-lv-led-bar" aria-hidden="true">
                                @if ($usedDays > 0)<i data-k="used" style="width:{{ $w($usedDays) }}%;"></i>@endif
                                @if ($pendDays > 0)<i data-k="pend" style="width:{{ $w($pendDays) }}%;"></i>@endif
                                @if ($leftDays - $carryLeft > 0)<i data-k="own" style="width:{{ $w($leftDays - $carryLeft) }}%;"></i>@endif
                                @if ($carryLeft > 0)<i data-k="carry" style="width:{{ $w($carryLeft) }}%;"></i>@endif
                            </span>
                            <span class="uj-lv-led-v" @if ($over > 0) data-over @endif>
                                <b>{{ $num($b->balance) }}</b>
                                <span x-text="$store.ui.lang==='en' ? 'days left' : 'hari lagi'">days left</span>
                            </span>
                            <span class="uj-lv-led-key">
                                @if ($granted)
                                    <span><i data-k="own"></i><span x-text="$store.ui.lang==='en' ? '{{ $num($quota) }} days granted' : '{{ $num($quota) }} hari diberi'">{{ $num($quota) }} days granted</span></span>
                                @else
                                    <span><i data-k="own"></i><span x-text="$store.ui.lang==='en' ? '{{ $num($own) }} days for {{ $b->year }}' : '{{ $num($own) }} hari untuk {{ $b->year }}'">{{ $num($own) }} days for {{ $b->year }}</span></span>
                                @endif
                                @if ($carried > 0)
                                    <span><i data-k="carry"></i><span x-text="$store.ui.lang==='en' ? '+ {{ $num($carried) }} days carried from {{ $b->year - 1 }}' : '+ {{ $num($carried) }} hari dibawa dari {{ $b->year - 1 }}'">+ {{ $num($carried) }} days carried from {{ $b->year - 1 }}</span></span>
                                @endif
                                @if ($usedDays > 0)
                                    <span><i data-k="used"></i><span x-text="$store.ui.lang==='en' ? '{{ $num($usedDays) }} days taken' : '{{ $num($usedDays) }} hari dah diambil'">{{ $num($usedDays) }} days taken</span></span>
                                @endif
                                @if ($pendDays > 0)
                                    <span><i data-k="pend"></i><span x-text="$store.ui.lang==='en' ? '{{ $num($pendDays) }} pending' : '{{ $num($pendDays) }} menunggu'">{{ $num($pendDays) }} pending</span></span>
                                @endif
                                @if ($over > 0)
                                    <span data-k="over" x-text="$store.ui.lang==='en' ? '{{ $num($over) }} over the balance' : 'Terlebih {{ $num($over) }} hari'">{{ $num($over) }} over the balance</span>
                                @endif
                            </span>
                        </div>
                    @endforeach
                    @if ($leaveTypes->contains('is_unpaid', true))
                        {{-- A bare count, shown at 0 too: there is no quota, so no "of", bar or "left". --}}
                        @php $unpaidMeta = $leaveMeta['unpaid']; @endphp
                        <div class="uj-lv-led" data-k="unpaid" style="--acc:{{ $unpaidMeta[1] }};">
                            <span class="uj-lv-led-ico" style="background:{{ $unpaidMeta[2] }};">
                                @include('partials.leave-type-icon', ['slug' => 'unpaid', 'accent' => $unpaidMeta[1]])
                            </span>
                            <span class="uj-lv-led-n" x-text="$store.ui.lang==='en' ? 'Unpaid leave {{ now()->year }}' : 'Cuti tanpa gaji {{ now()->year }}'">Unpaid leave {{ now()->year }}</span>
                            <span class="uj-lv-led-v">
                                <b>{{ $num($myUnpaidUsed ?? 0) }}</b>
                                <span x-text="$store.ui.lang==='en' ? 'days used' : 'hari dah digunakan'">days used</span>
                            </span>
                        </div>
                    @endif
                </div>
            </div>
        @endif

        @if ($myGrants->isNotEmpty())
            <div>
                <h3 class="uj-card-title" style="margin-bottom:3px;"><span x-text="$store.ui.lang==='en' ? 'Replacement quota granted to you' : 'Kuota cuti ganti yang diberi'">Replacement quota granted to you</span></h3>
                <p style="font-size:var(--t-sm);color:var(--muted);margin:0 0 12px;">
                    <span x-text="$store.ui.lang==='en'
                        ? 'HR grants these days for rest days you worked. Apply for them whenever you like, up to the balance above.'
                        : 'HR memberi hari ini kerana anda bekerja pada hari rehat. Mohon bila-bila masa, sehingga baki di atas.'"></span>
                </p>
                <div class="uj-card" style="padding:0;overflow-x:auto;">
                    <table style="width:100%;border-collapse:collapse;font-size:13px;">
                        <tbody>
                            @foreach ($myGrants as $g)
                                <tr style="{{ $loop->first ? '' : 'border-top:1px solid var(--hairline);' }}">
                                    <td style="padding:10px 16px;font-variant-numeric:tabular-nums;white-space:nowrap;width:1%;font-weight:600;color:{{ $g->days < 0 ? 'var(--danger, #c0392b)' : 'var(--ink)' }};">{{ $g->days > 0 ? '+' : '' }}{{ $num($g->days) }}</td>
                                    <td style="padding:10px 16px;">{{ $g->remark }}</td>
                                    <td style="padding:10px 16px;color:var(--muted);white-space:nowrap;text-align:right;">{{ $g->created_at?->format('j M Y') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div>
            <h3 class="uj-card-title" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Your requests' : 'Permohonan anda'">Your requests</span></h3>
            <div class="uj-card">
                @forelse ($myRequests as $r)
                    @php
                        $slug = \App\Models\LeaveType::slug($r->leaveType?->name ?? '');
                        // One request, one entry: the parts its approval split off are folded in.
                        $wholeTo = $r->wholeDateTo();
                        $wholeDays = $r->wholeDays();
                        $dayListEn = $r->status === 'approved' && ($r->parts->isNotEmpty() || ! empty($r->charged)) ? $r->chargedDayList('en') : '';
                        $dayListMs = $dayListEn !== '' ? $r->chargedDayList('ms') : '';
                        $m = $leaveMeta[$slug] ?? [null, '#8a8f98', '#eef0f2', '', ''];
                        $halfEn = $r->isHalfDay() ? ($r->half_day_period === 'am' ? 'morning' : 'afternoon') : null;
                        $halfMs = $r->isHalfDay() ? ($r->half_day_period === 'am' ? 'pagi' : 'petang') : null;
                    @endphp
                    <div class="uj-lv-rw" x-data="{ open: false }" :data-open="open ? '' : null">
                        <button type="button" class="uj-lv-rw-head" @click="open = !open">
                            <span class="uj-lv-rw-ico" style="background:{{ $m[2] }};">
                                @include('partials.leave-type-icon', ['slug' => $slug, 'accent' => $m[1]])
                            </span>
                            <span class="uj-lv-rw-t">
                                <span class="uj-lv-rw-1">
                                    <span x-text="$store.ui.lang==='en' ? @js(\App\Models\LeaveType::bareName($r->leaveType?->name ?? '').' leave') : @js(\App\Models\LeaveType::malayName($r->leaveType?->name ?? ''))">{{ \App\Models\LeaveType::bareName($r->leaveType?->name ?? '') }} leave</span> ·
                                    @if ($r->isHalfDay())
                                        {{ $r->date_from->format('j M') }}, <span x-text="$store.ui.lang==='en' ? @js($halfEn) : @js($halfMs)">{{ $halfEn }}</span>
                                    @else
                                        <span x-text="$store.ui.lang==='en' ? @js(\App\Services\LeaveLedger::rangeText($r->date_from, $wholeTo, 'en')) : @js(\App\Services\LeaveLedger::rangeText($r->date_from, $wholeTo, 'ms'))">{{ \App\Services\LeaveLedger::rangeText($r->date_from, $wholeTo, 'en') }}</span>
                                    @endif
                                </span>
                                <span class="uj-lv-rw-2">
                                    <span x-text="$store.ui.lang==='en' ? '{{ $num($wholeDays) }} {{ $wholeDays == 1 ? 'day' : 'days' }}' : '{{ $num($wholeDays) }} hari'">{{ $num($wholeDays) }}</span>
                                    @if ($dayListEn !== '')
                                        · <span x-text="$store.ui.lang==='en' ? @js($dayListEn) : @js($dayListMs)">{{ $dayListEn }}</span>
                                    @endif
                                    @if ($r->attachment_path)
                                        · <a href="{{ route('leave.attachment', $r) }}" target="_blank" rel="noopener" @click.stop style="color:var(--red);text-decoration:none;">{{ $r->attachment_name }}</a>
                                    @endif
                                </span>
                            </span>
                            <span class="uj-stamp" data-tone="{{ $statusTone[$r->status] ?? 'muted' }}"
                                  x-text="$store.ui.lang==='en' ? @js($statusEn[$r->status] ?? ucfirst($r->status)) : @js($statusMs[$r->status] ?? ucfirst($r->status))">{{ $statusEn[$r->status] ?? ucfirst($r->status) }}</span>
                            <svg class="uj-lv-chev" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                        </button>
                        <div class="uj-lv-fold" :style="open ? 'grid-template-rows:1fr' : 'grid-template-rows:0fr'">
                            <div><div class="uj-lv-rw-in">
                                @if ($r->reason)<div class="uj-lv-quote">“{{ $r->reason }}”</div>@endif
                                @if ($r->verify_note)
                                    <div class="uj-lv-quote" style="margin-bottom:11px;">
                                        “{{ $r->verify_note }}”
                                        <span style="display:block;color:var(--muted);font-size:var(--t-sm);">— {{ $r->verifiedBy?->name }}</span>
                                    </div>
                                @endif
                                @php $myDayModel = in_array($r->status, ['submitted', 'verified', 'approved'], true) ? \App\Services\LeaveLedger::dayModel($r) : null; @endphp
                                @if ($myDayModel)
                                    {{-- The days as a picture, as on the form: what pays for each one. --}}
                                    <div style="margin-bottom:11px;" x-data="{ dm: @js($myDayModel) }">
                                        @include('partials.leave-day-tiles', ['model' => $myDayModel])
                                    </div>
                                @endif
                                @include('partials.leave-timeline', ['r' => $r, 'assignedVerifiers' => $leaveVerifiers])
                                @php
                                    // A part a finalized payroll run already deducted: the server refuses the
                                    // cancel, so say why instead of offering the button.
                                    $paidPart = $r->status === 'approved' && $r->date_from->isFuture() ? $r->paidPart() : null;
                                    $paidNote = $paidPart?->paidPayslipMessage();
                                @endphp
                                @if ($paidNote)
                                    <div data-paid-note style="margin-top:11px;font-size:var(--t-sm);color:var(--muted);"
                                         x-text="$store.ui.lang==='en' ? @js($paidNote['en']) : @js($paidNote['ms'])">{{ $paidNote['en'] }}</div>
                                @elseif (in_array($r->status, ['submitted', 'verified'], true) || ($r->status === 'approved' && $r->date_from->isFuture()))
                                    <form method="post" action="{{ route('leave.cancel', $r) }}" style="margin-top:11px;">
                                        @csrf
                                        <button type="submit" class="uj-btn-ghost" style="height:34px;padding:0 14px;font-size:var(--t-sm);">
                                            <span x-text="$store.ui.lang==='en' ? 'Cancel this application' : 'Batalkan permohonan ini'">Cancel this application</span>
                                        </button>
                                    </form>
                                @endif
                            </div></div>
                        </div>
                    </div>
                @empty
                    <div class="uj-lv-empty">
                        <b x-text="$store.ui.lang==='en' ? 'No applications yet' : 'Belum ada permohonan'">No applications yet</b>
                        <span x-text="$store.ui.lang==='en'
                            ? 'Use the Apply tab to send your first one. It will appear here with the name of whoever is holding it.'
                            : 'Guna tab Mohon untuk menghantar yang pertama. Ia akan muncul di sini dengan nama sesiapa yang memegangnya.'"></span>
                    </div>
                @endforelse
            </div>
        </div>

        <div>
            <h3 class="uj-card-title" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Who else is away' : 'Siapa lagi bercuti'">Who else is away</span></h3>
            <div class="uj-card" style="padding:8px 0;">
                @forelse ($teamLeave as $l)
                    <div class="uj-lv-mini">
                        <span style="flex:0 0 30px;height:30px;border-radius:50%;background:{{ $l->employee?->avatar_color ?? '#3a6ea5' }};color:#fff;display:grid;place-items:center;font-size:var(--t-micro);font-weight:600;">{{ $l->employee?->initials }}</span>
                        <span class="uj-lv-mini-n">{{ $l->employee?->display_name }}@if ($l->employee?->position)<em>{{ $l->employee->position }}</em>@endif</span>
                        <span class="uj-lv-mini-d">{{ $l->date_from->format('j M') }}@if (! $l->date_from->isSameDay($l->date_to)) – {{ $l->date_to->format('j M') }}@endif</span>
                    </div>
                @empty
                    <div class="uj-lv-mini">
                        <span class="uj-lv-mini-n" style="color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Nobody is on approved leave right now.' : 'Tiada sesiapa bercuti yang diluluskan sekarang.'"></span>
                    </div>
                @endforelse
            </div>
        </div>

        <div x-data="{ open: false }">
            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;">
                <div>
                    <h3 class="uj-card-title" style="margin-bottom:3px;"><span x-text="$store.ui.lang==='en' ? 'What each type covers' : 'Apa yang setiap jenis merangkumi'">What each type covers</span></h3>
                    <p style="font-size:var(--t-sm);color:var(--muted);margin:0;">
                        <span x-text="$store.ui.lang==='en'
                            ? 'Quotas and rules come from HR\'s leave settings, so this stays current.'
                            : 'Kuota dan peraturan diambil daripada tetapan cuti HR, jadi ini kekal terkini.'"></span>
                    </p>
                </div>
                <button type="button" class="uj-lv-more" style="margin:0;flex-shrink:0;" @click="open = !open"
                        x-text="open
                            ? ($store.ui.lang==='en' ? 'Hide' : 'Sembunyi')
                            : ($store.ui.lang==='en' ? 'Show all ({{ $leaveTypes->count() }})' : 'Tunjuk semua ({{ $leaveTypes->count() }})')">Show all</button>
            </div>
            <div class="uj-lv-fold" :style="open ? 'grid-template-rows:1fr' : 'grid-template-rows:0fr'">
                <div><div style="padding-top:14px;">
                    <div class="uj-lv-ref">
                        @foreach ($leaveTypes as $t)
                            @php
                                $slug = \App\Models\LeaveType::slug($t->name);
                                $m = $leaveMeta[$slug] ?? [null, '#8a8f98', '#eef0f2', 'Company leave type.', 'Jenis cuti syarikat.'];
                                $deductsName = $t->deducts_from_leave_type_id
                                    ? ($leaveTypes->firstWhere('id', $t->deducts_from_leave_type_id)?->name ?? 'Annual')
                                    : null;
                            @endphp
                            <div class="uj-card uj-lv-ref-i">
                                <span class="uj-lv-ref-ico" style="background:{{ $m[2] }};">
                                    @include('partials.leave-type-icon', ['slug' => $slug, 'accent' => $m[1]])
                                </span>
                                <span style="min-width:0;flex:1;">
                                    <span class="uj-lv-ref-h">
                                        <span class="uj-lv-ref-n">{{ $t->name }}</span>
                                        <span class="uj-lv-ref-q" style="color:{{ $m[1] }};">
                                            @if ($t->is_unplanned && $t->deducts_from_leave_type_id)
                                                <span x-text="$store.ui.lang==='en' ? 'AS NEEDED' : 'IKUT PERLU'">AS NEEDED</span>
                                            @elseif ($t->is_hr_granted_only)
                                                {{-- Paid days, but no yearly figure to quote: the quota is whatever
                                                     HR granted for the rest days actually worked. --}}
                                                <span x-text="$store.ui.lang==='en' ? 'AS GRANTED' : 'IKUT DIBERI'">AS GRANTED</span>
                                            @elseif ($t->entitlement > 0)
                                                {{ (int) $t->entitlement }} <span x-text="$store.ui.lang==='en' ? 'DAYS/YR' : 'HARI/THN'">DAYS/YR</span>
                                            @else
                                                <span x-text="$store.ui.lang==='en' ? 'NO PAY' : 'TANPA GAJI'">NO PAY</span>
                                            @endif
                                        </span>
                                    </span>
                                    <p class="uj-lv-ref-d" x-text="$store.ui.lang==='en' ? @js($m[3]) : @js($m[4])">{{ $m[3] }}</p>
                                    <span class="uj-lv-tags">
                                        @if ($t->requires_attachment)
                                            <span class="uj-lv-tag" x-text="$store.ui.lang==='en' ? 'Document required' : 'Perlu dokumen'">Document required</span>
                                        @endif
                                        @if ($t->min_notice_days > 0)
                                            <span class="uj-lv-tag" x-text="$store.ui.lang==='en' ? '{{ $t->min_notice_days }} days notice' : 'notis {{ $t->min_notice_days }} hari'">{{ $t->min_notice_days }} days notice</span>
                                        @endif
                                        @if ($deductsName)
                                            <span class="uj-lv-tag" data-warn x-text="$store.ui.lang==='en' ? 'Comes off {{ $deductsName }}' : 'Ditolak dari {{ $deductsName }}'">Comes off {{ $deductsName }}</span>
                                        @endif
                                    </span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div></div>
            </div>
        </div>
    </div>

    @endunless

    {{-- ── Approvals ── --}}
    @if ($showApprovals)
        {{-- `st` is the status pill. Opens
             on the pill in the URL (the filter bar keeps it), else Pending when anything
             waits, else Approved, so an idle approver lands on something. --}}
        @php
            $stInitial = in_array(request()->query('st'), ['pending', 'approved', 'rejected', 'cancelled'], true)
                ? request()->query('st') : 'pending';
        @endphp
        <div role="tabpanel" x-show="tab === 'approvals'" x-cloak
             x-data="{ st: @js($stInitial) }"
             class="uj-lv-panel">
            @include('partials.approval-toolbar', [
                'queue' => true,
                'counts' => ['pending' => $pendingCount, 'approved' => $leaveApproved->count(), 'rejected' => $leaveRejected->count(), 'cancelled' => $leaveCancelled->count()],
                'filters' => $approvalFilters,
                'periodEn' => 'Apply period',
                'periodMs' => 'Tempoh cuti',
            ])

            {{-- ── Pending ── --}}
            <div x-show="st === 'pending'" class="uj-tab-stack">
                @if ($givesFinalApproval && $pendingList->isNotEmpty())
                    @include('partials.leave-review-queue', ['items' => $pendingList, 'mode' => 'approve', 'showWhere' => true, 'verifyIds' => $leaveToVerify->modelKeys(), 'approveIds' => $leaveToApprove->modelKeys(), 'title' => ['All pending leave', 'Semua cuti belum selesai']])
                @elseif ($leaveToVerify->isNotEmpty())
                    @include('partials.leave-review-queue', ['items' => $leaveToVerify, 'mode' => 'verify', 'title' => ['Yours to verify', 'Untuk anda sahkan']])
                @endif

                @if ($pendingCount === 0)
                    @include('partials.approval-empty', ['kind' => 'leave'])
                @endif
            </div>

            {{-- ── Settled: every request in that state from the people this viewer can act on ── --}}
            @foreach (['approved' => $leaveApproved, 'rejected' => $leaveRejected, 'cancelled' => $leaveCancelled] as $state => $list)
                <div x-show="st === @js($state)" x-cloak class="uj-tab-stack">
                    @if ($state === 'approved' && ($leavePaidFromLegacyCount ?? null) !== null)
                        {{-- HR and directors: find 2027 leave the old code took from 2026. Lists only;
                             correcting stays with leave:correct-year-charges. --}}
                        <div class="uj-ap-qhead">
                            <a class="uj-ap-filter" @if ($onlyPaidFromLegacy) data-on aria-current="true" @endif
                               href="{{ request()->fullUrlWithQuery(['tab' => 'approvals', 'st' => 'approved', 'early' => $onlyPaidFromLegacy ? null : 1]) }}">
                                <span x-text="$store.ui.lang==='en' ? '2027 leave paid from 2026' : 'Cuti 2027 dibayar daripada baki 2026'">2027 leave paid from 2026</span>
                                <b>{{ $leavePaidFromLegacyCount }}</b>
                            </a>
                            @if ($onlyPaidFromLegacy)
                                <a class="uj-lv-more" style="margin:0;" href="{{ request()->fullUrlWithQuery(['tab' => 'approvals', 'st' => 'approved', 'early' => null]) }}"
                                   x-text="$store.ui.lang==='en' ? 'Show all approved' : 'Tunjuk semua yang diluluskan'">Show all approved</a>
                            @endif
                        </div>
                    @endif
                    @if ($list->isEmpty())
                        <div class="uj-card uj-lv-empty">
                            <span x-text="$store.ui.lang==='en' ? 'No leave here for this filter.' : 'Tiada cuti di sini untuk penapis ini.'">No leave here for this filter.</span>
                        </div>
                    @else
                        @include('partials.leave-review-queue', ['items' => $list, 'mode' => null, 'state' => $state])
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection
