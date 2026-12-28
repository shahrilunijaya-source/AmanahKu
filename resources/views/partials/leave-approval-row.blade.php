{{-- One leave request on the Approvals tab: a table row (see partials.approval-groups)
     that folds open for the reason, the document and the timeline.

     Params: $item (LeaveRequest), $showName (lead with the requester's name),
             $mode ('verify' | 'approve' for a pending row, null for a settled one),
             $showWhere (show which stage it sits at and for how long, flagged after 5 days),
             $verifyIds (ids the viewer may verify, for a mixed list),
             $approveIds (ids the viewer may approve, for a mixed list; defaults to verified rows).
     In a mixed approve queue each row gets the action for its own stage: Verify for the
     viewer's own reports, Approve once verified (or once another manager has sat on it past
     the company's limit), none while it still sits with another manager.
     Only rows at the queue's own stage join the bulk selection.
     A pending row also carries the bulk-select checkbox (`sel` on the queue wrapper)
     and the balance the person is left with if you say yes. --}}
@php
    $a = $item;
    $showWhere ??= false;
    $verifyIds ??= [];
    $queueMode = $mode;
    $isMine = $a->status === 'submitted' && in_array($a->id, $verifyIds, true);
    // A submitted row in the approve set: its manager ran out of time to verify.
    $isOverdue = $a->status === 'submitted' && in_array($a->id, $approveIds ?? [], true);
    if ($mode === 'approve' && $a->status !== 'verified' && ! $isOverdue) {
        $mode = $isMine ? 'verify' : null;
    }
    if ($showWhere) {
        $waitingDays = (int) ($a->status === 'verified' ? $a->verified_at : $a->created_at)?->diffInDays(now());
        $isStuck = $waitingDays >= 5;
        [$whereEn, $whereMs, $stepEn, $stepMs] = match (true) {
            $a->status === 'verified' => ['With management', 'Dengan pengurusan', 'to approve', 'untuk diluluskan'],
            $isOverdue => ['Manager has not verified', 'Pengurus belum sahkan', 'you can approve', 'anda boleh lulus'],
            $isMine => ['With you', 'Dengan anda', 'to verify', 'sahkan'],
            default => ['With manager', 'Dengan pengurus', 'to verify', 'sahkan'],
        };
    }
    $act = ['verify' => ['leave.verify', 'Verify', 'Sahkan'], 'approve' => ['leave.approve', 'Approve', 'Luluskan']][$mode ?? ''] ?? null;
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
    if ($act) {
        // How approving would charge it right now: each day off its own year's balance of
        // the type it spends (Emergency spends Annual), days not covered as unpaid. Read
        // only — nothing is opened or written until the approval itself.
        $after = null;
        $chargeLine = null;
        if ($a->employee && $a->leaveType && ! $a->leaveType->is_hr_granted_only) {
            $plan = \App\Services\LeaveLedger::plan($a, create: false);
            if ($plan['hasQuota']) {
                ['paid' => $paidByYear, 'unpaid' => $unpaidDays] = \App\Services\LeaveLedger::summary($plan['segments']);
                $firstYear = array_key_first($plan['rows']);
                $firstRow = $firstYear !== null ? $plan['rows'][$firstYear] : null;
                $after = $firstRow ? max(0, (float) $firstRow->balance - ($paidByYear[$firstYear] ?? 0)) : null;
                $balName = $plan['balanceType']?->name ?? '';
                // The same day list the person saw before sending, at full width above the
                // buttons, always: with no balance row (or an unticked one) every day is
                // unpaid, and the approver must see that before cutting someone's pay.
                $lines = \App\Services\LeaveLedger::dayLines($a, $plan['segments']);
                $afterRows = collect($plan['rows'])->filter()->map(fn ($row, $y) => [$y, (float) $row->balance - ($paidByYear[$y] ?? 0)]);
                $chargeLine = [
                    'en' => \App\Services\LeaveLedger::dayListText($lines, $balName, 'en').'.',
                    'ms' => \App\Services\LeaveLedger::dayListText($lines, $balName, 'ms').'.',
                    'unpaidEn' => $unpaidDays > 0 ? $num($unpaidDays).' '.($unpaidDays == 1 ? 'day' : 'days').' unpaid: no pay for '.($unpaidDays == 1 ? 'that day' : 'those days').'.' : null,
                    'unpaidMs' => $unpaidDays > 0 ? $num($unpaidDays).' hari tanpa gaji: gaji tidak dibayar untuk hari itu.' : null,
                    'afterEn' => $afterRows->isEmpty() ? '' : 'Balance after approval: '.$afterRows->map(fn ($p) => \App\Models\LeaveType::bareName($balName).' '.$p[0].' '.$num($p[1]))->implode(' · '),
                    'afterMs' => $afterRows->isEmpty() ? '' : 'Baki selepas diluluskan: '.$afterRows->map(fn ($p) => \App\Models\LeaveType::malayName($balName).' '.$p[0].' '.$num($p[1]))->implode(' · '),
                ];
            }
        } elseif ($a->employee && $a->leaveType) {
            $bal = $a->employee->leaveBalances->firstWhere('leave_type_id', $a->leave_type_id);
            $after = $bal ? max(0, (float) $bal->balance - (float) $a->days) : null;
        }
    }
@endphp
<div class="uj-lv-rw" x-data="{ open: false }" :data-open="open ? '' : null">
    <div class="uj-ap-row">
        @if ($showName)
            <span class="uj-ap-name">{{ $a->employee?->display_name }}@if ($a->employee?->staff_id)<small>{{ $a->employee->staff_id }}</small>@endif</span>
        @endif
        @php
            // One request, one row: the parts an approval split off are folded in.
            $wholeTo = $a->wholeDateTo();
            $settledList = ! $act && $a->status === 'approved' && ($a->parts->isNotEmpty() || ! empty($a->charged))
                ? ['en' => $a->chargedDayList('en'), 'ms' => $a->chargedDayList('ms')] : null;
        @endphp
        <span>{{ $a->date_from?->format('d/m/Y') }}@if ($wholeTo && ! $wholeTo->isSameDay($a->date_from)) – {{ $wholeTo->format('d/m/Y') }}@endif</span>
        <span>
            <span x-text="$store.ui.lang==='en' ? @js($a->leaveType?->name) : @js(\App\Models\LeaveType::malayName($a->leaveType?->name ?? ''))">{{ $a->leaveType?->name }}</span>
            @if ($settledList)
                <small class="uj-ap-sub" x-text="$store.ui.lang==='en' ? @js($settledList['en']) : @js($settledList['ms'])">{{ $settledList['en'] }}</small>
            @endif
            @if ($act)
                <small class="uj-ap-sub">
                    @if ($after !== null)
                        <span x-text="$store.ui.lang==='en' ? 'Leaves them' : 'Baki mereka'">Leaves them</span> <b>{{ $num($after) }}</b>@if ($firstYear ?? null) <span>({{ $firstYear }})</span>@endif
                    @elseif ($a->leaveType?->deducts_from_leave_type_id)
                        <span x-text="$store.ui.lang==='en' ? 'No paid balance, approving makes this unpaid leave' : 'Tiada baki berbayar, kelulusan menjadikannya cuti tanpa gaji'"></span>
                    @endif
                </small>
            @endif
        </span>
        <span class="uj-ap-num">{{ $num($a->wholeDays()) }}</span>
        <span class="uj-ap-rem">
            {{ $a->reason }}
            @if ($mode === 'approve' && $a->verifiedBy)
                <small class="uj-ap-sub" x-text="$store.ui.lang==='en' ? 'verified by {{ $a->verifiedBy->name }}' : 'disahkan oleh {{ $a->verifiedBy->name }}'">verified by {{ $a->verifiedBy->name }}</small>
            @endif
        </span>
        @if ($showWhere)
            <span style="color:{{ $isStuck ? 'var(--red-active,#b01b22)' : 'var(--muted)' }};">
                <span style="font-weight:500;color:{{ $isStuck ? 'inherit' : 'var(--ink)' }};" x-text="$store.ui.lang==='en' ? @js($whereEn) : @js($whereMs)">{{ $whereEn }}</span>
                <span x-text="$store.ui.lang==='en' ? @js(' · '.$stepEn.' · '.$waitingDays.'d'.($isStuck ? ' ⚠' : '')) : @js(' · '.$stepMs.' · '.$waitingDays.'h'.($isStuck ? ' ⚠' : ''))"> · {{ $stepEn }} · {{ $waitingDays }}d{{ $isStuck ? ' ⚠' : '' }}</span>
            </span>
        @endif
        @if ($act && $chargeLine)
            {{-- Full width, above the buttons, on a phone too: what approving does, day by day. --}}
            <div class="uj-ap-days" style="grid-column:1 / -1;font-size:var(--t-sm);line-height:1.5;padding:8px 12px;border-radius:8px;background:var(--shelf, #f4f2ec);">
                <b style="display:block;color:var(--ink);" x-text="$store.ui.lang==='en' ? @js($chargeLine['en']) : @js($chargeLine['ms'])">{{ $chargeLine['en'] }}</b>
                @if ($chargeLine['unpaidEn'])
                    <b style="display:block;color:var(--red-active, #b01b22);" x-text="$store.ui.lang==='en' ? @js($chargeLine['unpaidEn']) : @js($chargeLine['unpaidMs'])">{{ $chargeLine['unpaidEn'] }}</b>
                @endif
                @if ($chargeLine['afterEn'] !== '')
                    <span style="color:var(--muted);" x-text="$store.ui.lang==='en' ? @js($chargeLine['afterEn']) : @js($chargeLine['afterMs'])">{{ $chargeLine['afterEn'] }}</span>
                @endif
            </div>
        @endif
        <span class="uj-ap-acts" @if ($act && $chargeLine) style="grid-column:1 / -1;" @endif>
            @if ($act)
                @if ($mode === $queueMode)
                    <input type="checkbox" class="uj-lv-ck" value="{{ $a->id }}" x-model="sel"
                           :aria-label="$store.ui.lang==='en' ? 'Select' : 'Pilih'">
                @endif
                <form method="post" action="{{ route($act[0], $a) }}" id="lv-act-{{ $a->id }}">
                    @csrf
                    <button type="submit" class="uj-btn-primary uj-ap-btn">
                        <span x-text="$store.ui.lang==='en' ? @js($act[1]) : @js($act[2])">{{ $act[1] }}</span>
                    </button>
                </form>
                <form method="post" action="{{ route('leave.reject', $a) }}">
                    @csrf
                    <button type="submit" class="uj-btn-ghost uj-ap-btn">
                        <span x-text="$store.ui.lang==='en' ? 'Decline' : 'Tolak'">Decline</span>
                    </button>
                </form>
            @endif
            @if ($a->attachment_path)
                {{-- Opens in a tab and renders there (the route streams inline), so an MC
                     is read before the decision instead of landing in Downloads. --}}
                <a class="uj-ap-ic" href="{{ route('leave.attachment', $a) }}" target="_blank" rel="noopener"
                   :title="$store.ui.lang==='en' ? 'Preview supporting document' : 'Pratonton dokumen sokongan'"
                   :aria-label="$store.ui.lang==='en' ? 'Preview supporting document' : 'Pratonton dokumen sokongan'">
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
            @if ($mode === 'approve' && $a->verify_note)
                <div class="uj-lv-quote" style="margin-bottom:11px;">
                    “{{ $a->verify_note }}”
                    <span style="display:block;color:var(--muted);font-size:var(--t-sm);">— {{ $a->verifiedBy?->name }}</span>
                </div>
            @endif
            @if ($mode === 'verify')
                {{-- Posts with the Verify button: the action form is a sibling of this fold,
                     so the field joins it by `form=` rather than restructuring the row. --}}
                <label class="uj-lv-field" for="lv-note-{{ $a->id }}">
                    <span x-text="$store.ui.lang==='en' ? 'Your comment' : 'Komen anda'">Your comment</span>
                    <span class="uj-lv-opt" x-text="$store.ui.lang==='en' ? '— optional, seen by the approver' : '— pilihan, dilihat oleh pelulus'"></span>
                </label>
                <textarea class="uj-lv-in" id="lv-note-{{ $a->id }}" form="lv-act-{{ $a->id }}"
                          name="verify_note" rows="2" maxlength="500" style="margin-bottom:11px;"
                          :placeholder="$store.ui.lang==='en' ? 'Anything management should know before approving.' : 'Apa-apa yang pengurusan patut tahu sebelum meluluskan.'"></textarea>
            @endif
            @include('partials.leave-timeline', ['r' => $a])
        </div></div>
    </div>
</div>
