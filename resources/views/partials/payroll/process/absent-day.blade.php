{{-- One absent day cell, in the list ($person = 'p') and the leave popup ($person = 'popupPerson()'). An undecided day, or one
     opened with Change, has a box; a decided day shows its ✓ or ✕ and remark, and Change on hover, focus or tap, so Select all
     can never reach it. A leave note shows only when there is a request (rejected, cancelled, waiting). --}}
<label class="pw-absent-day" data-day :data-day-key="absentKey({{ $person }}, d)" x-data="{ full: false }" @click="full = ! full" :data-full="full ? '' : null" :data-closed="absentIsOpen({{ $person }}, d) ? null : ''" :data-on="absentIsOpen({{ $person }}, d) && absentOn[absentKey({{ $person }}, d)] ? '' : null"
       :data-undecided="absentDecision({{ $person }}, d) ? null : ''">
    <span style="display:flex;align-items:center;gap:6px;min-width:0;">
        <template x-if="absentIsOpen({{ $person }}, d)"><input type="checkbox" x-model="absentOn[absentKey({{ $person }}, d)]" style="accent-color:var(--red);flex-shrink:0;margin:0;"></template>
        <span style="font-weight:500;white-space:nowrap;" x-text="absentDay(d.date)"></span>
        <span x-show="absentDecision({{ $person }}, d)" :style="{ color: absentDecisionTone({{ $person }}, d) === 'red' ? 'var(--red)' : '#1f7a4d' }" style="font-weight:700;" :aria-label="absentDecisionLabel({{ $person }}, d)" x-text="absentDecisionIcon({{ $person }}, d)"></span>
        <template x-if="! absentIsOpen({{ $person }}, d)">
            <button type="button" class="pw-absent-change" @click.prevent.stop="absentChange({{ $person }}, d, $el)" @keydown.enter.prevent.stop="absentChange({{ $person }}, d, $el)"
                    :aria-label="t('Change the decision for ' + absentDay(d.date), 'Ubah keputusan untuk ' + absentDay(d.date))" x-text="t('Change', 'Ubah')"></button>
        </template>
    </span>
    <span x-show="absentDayNote({{ $person }}, d)" class="pw-absent-note" :title="absentDayNote({{ $person }}, d)" x-text="absentDayNote({{ $person }}, d)"></span>
</label>
