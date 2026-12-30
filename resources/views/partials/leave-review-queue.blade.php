{{-- One list of leave requests on the Approvals tab, grouped by requester.

     Params: $items (LeaveRequest collection; balances eager-loaded on employee for a
             pending queue), $mode ('verify' | 'approve' for a pending queue, null for a
             settled list), $title ([en, ms], optional heading), $showWhere (add a
             "Where it is" column; an approve queue with it may hold still-submitted rows,
             verifiable when their id is in $verifyIds, read-only otherwise), $state (for a
             settled list: 'approved' | 'rejected' | 'cancelled', adds the Decided column).

     A pending queue carries the bulk actions: tick rows (or all of them) and verify or
     approve them in one go. --}}
@php
    $mode ??= null;
    $showWhere ??= false;
    $verifyIds ??= [];
    $state ??= null;
    $leaveFacts ??= new \App\Support\LeaveFacts($items->pluck('employee_id'));
    // Only rows at the stage this queue acts on can be ticked.
    $actionable = $mode === 'approve' ? $items->where('status', 'verified') : $items;
    $isVerify = $mode === 'verify';
    $bulkRoute = $isVerify ? 'leave.bulk-verify' : 'leave.bulk-approve';
    $bulkEn = $isVerify ? 'Verify selected' : 'Approve selected';
    $bulkMs = $isVerify ? 'Sahkan dipilih' : 'Luluskan dipilih';
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
@endphp
<div class="uj-tab-stack" @if ($mode) x-data="{ sel: [], allIds: @js($actionable->pluck('id')->map(fn ($i) => (string) $i)->values()) }" @endif>
    @if (! empty($title) || $mode)
        <div class="uj-ap-qhead">
            @if (! empty($title))
                <h3 class="uj-card-title"><span x-text="$store.ui.lang==='en' ? @js($title[0]) : @js($title[1])">{{ $title[0] }}</span></h3>
                <span class="uj-pill">{{ $items->count() }}</span>
            @endif
            @if ($mode && $actionable->isNotEmpty())
                <label class="uj-ap-selall">
                    <input type="checkbox" class="uj-lv-ck" @change="sel = $event.target.checked ? [...allIds] : []"
                           :checked="allIds.length && sel.length === allIds.length">
                    <span x-text="$store.ui.lang==='en' ? 'Select all {{ $actionable->count() }}' : 'Pilih semua {{ $actionable->count() }}'">Select all</span>
                </label>
                <div class="uj-lv-bulk" x-show="sel.length" x-cloak x-data="{ busy: false }">
                    <button type="button" class="uj-lv-more" style="margin:0;" @click="sel = []"
                            x-text="$store.ui.lang==='en' ? 'Clear' : 'Kosongkan'">Clear</button>
                    <form method="post" action="{{ route($bulkRoute) }}" @submit="if (busy) { $event.preventDefault() } busy = true">
                        @csrf
                        <template x-for="id in sel" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                        <button type="submit" class="uj-ap-yes" :disabled="busy" :aria-busy="busy">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                            <span x-text="$store.ui.lang==='en' ? @js($bulkEn) : @js($bulkMs)">{{ $bulkEn }}</span>
                            (<span x-text="sel.length"></span>)
                        </button>
                    </form>
                </div>
            @endif
        </div>
    @endif
    @include('partials.approval-groups', [
        'items' => $items,
        'row' => 'partials.leave-approval-row',
        'rowWith' => ['mode' => $mode, 'showWhere' => $showWhere, 'verifyIds' => $verifyIds, 'showDecision' => (bool) $state, 'leaveFacts' => $leaveFacts],
        'cols' => [['Apply period', 'Tempoh cuti'], ['Leave type', 'Jenis cuti'], ['Days', 'Hari'], ['Reason', 'Sebab'], ...($showWhere ? [['Waiting for', 'Menunggu']] : []), ...($state ? [['Decided', 'Keputusan']] : [])],
        // The extra column has to come out of the others, or the action buttons get pushed off the card.
        'grid' => match (true) {
            // A row with an action puts its buttons on a full-width line of their own (under
            // the day tiles), so the last cell only holds the fold toggle and the waiting
            // column takes the room.
            $showWhere => 'minmax(100px, 1fr) minmax(90px, .9fr) 44px minmax(100px, 1.2fr) minmax(200px, 2.6fr) 72px',
            (bool) $state => 'minmax(110px, 1.1fr) minmax(130px, 1.4fr) 44px minmax(100px, 1.6fr) minmax(110px, 1.1fr) 72px',
            default => 'minmax(150px, 1.3fr) minmax(110px, 1fr) 56px minmax(140px, 2fr) 72px',
        },
        // Whole requests (split parts included), with the unit in the screen's language,
        // named for what it counts: approved days are not a balance.
        'totalLabel' => match ($state) {
            'approved' => ['Approved leave', 'Cuti diluluskan'],
            'rejected' => ['Declined leave', 'Cuti ditolak'],
            'cancelled' => ['Cancelled leave', 'Cuti dibatalkan'],
            default => ['Pending leave', 'Cuti belum selesai'],
        },
        'total' => function ($group) use ($num) {
            $days = (float) $group->sum(fn ($r) => $r->wholeDays());

            return new \Illuminate\Support\HtmlString(e($num($days)).' <span x-text="$store.ui.lang===\'en\' ? \''.($days == 1 ? 'day' : 'days').'\' : \'hari\'">'.($days == 1 ? 'day' : 'days').'</span>');
        },
        // Beside it, the balance itself: Annual this year and next, loaded once for the page.
        'bandExtra' => function ($group) use ($leaveFacts) {
            $rows = $leaveFacts->annualBalances((int) $group->first()->employee_id);
            if ($rows === []) {
                return '';
            }
            $text = fn (string $lang) => ($lang === 'en' ? 'Annual balance' : 'Baki cuti tahunan').' '.collect($rows)
                ->map(fn ($row, $year) => $year.': '.($row->opted_out ? ($lang === 'en' ? 'not entitled' : 'tiada kelayakan') : \App\Support\LeaveFacts::num((float) $row->balance)))->implode(' · ');

            return new \Illuminate\Support\HtmlString('<span x-text="$store.ui.lang===\'en\' ? '.e(\Illuminate\Support\Js::from($text('en'))).' : '.e(\Illuminate\Support\Js::from($text('ms'))).'">'.e($text('en')).'</span>');
        },
    ])
</div>
