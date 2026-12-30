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
     and the balance the person is left with if you say yes.
     Every row says when it was applied; a pending one who it waits for, by name; a settled
     one (with $showDecision) when and by whom it was decided, and an approved one which
     year's balance paid for it (App\Support\LeaveFacts, $leaveFacts from the page). --}}
@php
    $a = $item;
    $showWhere ??= false;
    $verifyIds ??= [];
    $showDecision ??= false;
    $leaveFacts ??= new \App\Support\LeaveFacts;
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
        // Days waiting in words: "d"/"h" read as hours.
        [$waitedEn, $waitedMs] = match ($waitingDays) {
            0 => ['today', 'hari ini'],
            1 => ['1 day', '1 hari'],
            default => [$waitingDays.' days', $waitingDays.' hari'],
        };
        // Who it waits for, by name (the superiors from Employee::verifiers(), then management).
        $waiting = $leaveFacts->waitingFor($a, request()->attributes->get('employee')?->id);
        [$whereEn, $whereMs] = [$waiting['en'] ?? '', $waiting['ms'] ?? ''];
        [$stepEn, $stepMs] = match (true) {
            $a->status === 'verified' => ['to approve', 'untuk diluluskan'],
            $isOverdue => ['not verified in time, you can approve', 'tidak disahkan dalam masa, anda boleh lulus'],
            default => ['to verify', 'untuk disahkan'],
        };
        $isStuck = $isStuck || ($waiting['stuck'] ?? false);
    }
    $act = ['verify' => ['leave.verify', 'Verify', 'Sahkan'], 'approve' => ['leave.approve', 'Approve', 'Luluskan']][$mode ?? ''] ?? null;
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
    $dayModel = null;
    if ($act) {
        // How approving would charge it right now: each day off its own year's balance of
        // the type it spends (Emergency spends Annual), days not covered as unpaid. Read
        // only — nothing is opened or written until the approval itself.
        $after = null;
        if ($a->employee && $a->leaveType && ! $a->leaveType->is_hr_granted_only) {
            $plan = \App\Services\LeaveLedger::plan($a, create: false);
            if ($plan['hasQuota']) {
                $paidByYear = \App\Services\LeaveLedger::summary($plan['segments'])['paid'];
                $firstYear = array_key_first($plan['rows']);
                $firstRow = $firstYear !== null ? $plan['rows'][$firstYear] : null;
                $after = $firstRow ? max(0, (float) $firstRow->balance - ($paidByYear[$firstYear] ?? 0)) : null;
            }
        } elseif ($a->employee && $a->leaveType) {
            $bal = $a->employee->leaveBalances->firstWhere('leave_type_id', $a->leave_type_id);
            $after = $bal ? max(0, (float) $bal->balance - (float) $a->days) : null;
        }
        // The same day tiles the person saw before sending, at full width above the buttons,
        // always: with no balance row (or an unticked one) every day is unpaid, and the
        // approver must see that before cutting someone's pay.
        $dayModel = \App\Services\LeaveLedger::dayModel($a);
    }
@endphp
@php
    // The bulk-select tick sits at the start of the row, beside the name, labelled with it.
    $pickName = $a->employee?->display_name ?? '';
    $pick = $act && $mode === $queueMode
        ? new \Illuminate\Support\HtmlString('<input type="checkbox" class="uj-lv-ck" value="'.$a->id.'" x-model="sel" :aria-label="$store.ui.lang===\'en\' ? '.e(\Illuminate\Support\Js::from('Select '.$pickName)).' : '.e(\Illuminate\Support\Js::from('Pilih '.$pickName)).'" aria-label="'.e('Select '.$pickName).'">')
        : null;
@endphp
<div class="uj-lv-rw" x-data="{ open: false }" :data-open="open ? '' : null">
    <div class="uj-ap-row">
        @if ($showName)
            <span class="uj-ap-name @if ($pick) uj-ap-pick @endif">{{ $pick }}<span>{{ $a->employee?->display_name }}@if ($a->employee?->staff_id)<small>{{ $a->employee->staff_id }}</small>@endif</span></span>
        @endif
        @php
            // One request, one row: the parts an approval split off are folded in.
            $wholeTo = $a->wholeDateTo();
            $fromBalance = $act ? null : $leaveFacts->fromBalance($a);
            $decision = $showDecision ? $leaveFacts->decision($a) : null;
        @endphp
        <span @if ($pick && ! $showName) class="uj-ap-pick" @endif>
            @if (! $showName){{ $pick }}@endif
            <span>
                {{ $a->date_from?->format('d/m/Y') }}@if ($wholeTo && ! $wholeTo->isSameDay($a->date_from)) – {{ $wholeTo->format('d/m/Y') }}@endif
                <small class="uj-ap-sub"><span x-text="$store.ui.lang==='en' ? 'Applied' : 'Dimohon'">Applied</span> {{ $a->created_at?->format('d/m/Y') }}</small>
            </span>
        </span>
        <span>
            <span x-text="$store.ui.lang==='en' ? @js($a->leaveType?->name) : @js(\App\Models\LeaveType::malayName($a->leaveType?->name ?? ''))">{{ $a->leaveType?->name }}</span>
            @if ($fromBalance)
                <small class="uj-ap-sub uj-ap-from"><span x-text="$store.ui.lang==='en' ? 'From balance:' : 'Daripada baki:'">From balance:</span> <b x-text="$store.ui.lang==='en' ? @js($fromBalance['en']) : @js($fromBalance['ms'])">{{ $fromBalance['en'] }}</b></small>
                @if ($fromBalance['early'])
                    <small class="uj-stamp" data-tone="amber" x-text="$store.ui.lang==='en' ? @js('2027 leave, paid from 2026') : @js('Cuti 2027, dibayar daripada baki 2026')">2027 leave, paid from 2026</small>
                @endif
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
        @if ($decision)
            <span>
                <span style="font-weight:500;color:var(--ink);"><span x-text="$store.ui.lang==='en' ? @js($decision['en']) : @js($decision['ms'])">{{ $decision['en'] }}</span> {{ $decision['at']?->format('d/m/Y') }}</span>
                @if ($decision['by'])
                    <small class="uj-ap-sub"><span x-text="$store.ui.lang==='en' ? 'by' : 'oleh'">by</span> {{ $decision['by'] }}</small>
                @endif
            </span>
        @endif
        @if ($showWhere)
            <span style="color:{{ $isStuck ? 'var(--red-active,#b01b22)' : 'var(--muted)' }};">
                <span style="font-weight:500;color:{{ $isStuck ? 'inherit' : 'var(--ink)' }};" x-text="$store.ui.lang==='en' ? @js($whereEn) : @js($whereMs)">{{ $whereEn }}</span>
                <span x-text="$store.ui.lang==='en' ? @js(' · '.$stepEn.' · '.$waitedEn.($isStuck ? ' ⚠' : '')) : @js(' · '.$stepMs.' · '.$waitedMs.($isStuck ? ' ⚠' : ''))"> · {{ $stepEn }} · {{ $waitedEn }}{{ $isStuck ? ' ⚠' : '' }}</span>
                @if (! empty($waiting['hintEn']))
                    <small class="uj-ap-sub" style="color:inherit;" x-text="$store.ui.lang==='en' ? @js($waiting['hintEn']) : @js($waiting['hintMs'])">{{ $waiting['hintEn'] }}</small>
                @endif
            </span>
        @endif
        <span class="uj-ap-acts">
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
        @if ($act)
            {{-- Full width, on a phone too: what approving does, day by day, and the decision
                 beside the balance line it changes. The first press locks both buttons. --}}
            <div class="uj-ap-decide" style="grid-column:1 / -1;">
                @if ($dayModel)
                    <div class="uj-ap-days" x-data="{ dm: @js($dayModel) }">
                        @include('partials.leave-day-tiles', ['model' => $dayModel])
                    </div>
                @endif
                <div class="uj-ap-btns" x-data="{ busy: false }">
                    <form method="post" action="{{ route($act[0], $a) }}" id="lv-act-{{ $a->id }}" @submit="if (busy) { $event.preventDefault() } busy = true">
                        @csrf
                        <button type="submit" class="uj-ap-yes" :disabled="busy" :aria-busy="busy">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                            <span x-text="$store.ui.lang==='en' ? @js($act[1]) : @js($act[2])">{{ $act[1] }}</span>
                        </button>
                    </form>
                    <form method="post" action="{{ route('leave.reject', $a) }}" @submit="if (busy) { $event.preventDefault() } busy = true">
                        @csrf
                        <button type="submit" class="uj-ap-no" :disabled="busy" :aria-busy="busy">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                            <span x-text="$store.ui.lang==='en' ? 'Decline' : 'Tolak'">Decline</span>
                        </button>
                    </form>
                </div>
            </div>
        @endif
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
            @include('partials.leave-timeline', ['r' => $a, 'assignedVerifiers' => $a->status === 'submitted' ? $leaveFacts->verifiers($a) : collect()])
        </div></div>
    </div>
</div>
