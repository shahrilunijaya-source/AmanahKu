{{-- One day without clock in in the person's calendar (absent-person). Open (undecided, or opened with Change): the whole
     cell ticks, Enter and Space both work. Decided: ✓ or ✕, and choosing it shows the day in words with Change beside the calendar. --}}
<div style="display:contents;" x-data="{ d: absentListed(p, date) }">
    <template x-if="absentIsOpen(p, d)">
        <label class="pw-cal-day" data-day :data-day-key="absentKey(p, d)" :data-on="absentOn[absentKey(p, d)] ? '' : null" :data-undecided="absentDecision(p, d) ? null : ''"
               :data-dim="absentShownDays(p).includes(d) ? null : ''" @focusin="absentPick[p.id] = d.date" @click="absentPick[p.id] = d.date">
            <input type="checkbox" class="pw-cal-box" x-model="absentOn[absentKey(p, d)]" :aria-label="absentDayName(p, d)"
                   @keydown.enter.prevent.stop="absentOn[absentKey(p, d)] = ! absentOn[absentKey(p, d)]">
            <span class="pw-cal-num" x-text="+d.date.slice(8)"></span>
            <span class="pw-cal-word" x-text="absentCellWord(p, d)"></span>
            <span class="pw-cal-sym" aria-hidden="true" x-text="absentDecision(p, d) ? absentDecisionIcon(p, d) : (absentDayLeave(p, d) ? '!' : '')"></span>
        </label>
    </template>
    <template x-if="! absentIsOpen(p, d)">
        <button type="button" class="pw-cal-day" data-day data-closed :data-day-key="absentKey(p, d)" :data-tone="absentDecision(p, d)?.decision"
                :data-picked="absentPick[p.id] === d.date ? '' : null" :data-dim="absentShownDays(p).includes(d) ? null : ''"
                @click="absentPick[p.id] = d.date" @focus="absentPick[p.id] = d.date" :aria-label="absentDayName(p, d)">
            <span class="pw-cal-num" x-text="+d.date.slice(8)"></span>
            <span class="pw-cal-mark" aria-hidden="true" x-text="absentDecisionIcon(p, d)"></span>
            <span class="pw-cal-word" x-text="absentCellWord(p, d)"></span>
        </button>
    </template>
</div>
