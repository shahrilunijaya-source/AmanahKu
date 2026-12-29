{{-- One absent day chip, in the list ($person = 'p') and the leave popup ($person = 'popupPerson()'). An undecided day, or one
     opened with Change, has a box; a decided day shows only its pill and Change, so Select all can never reach it. --}}
<label class="pw-fbtn" data-day style="width:auto;height:auto;min-height:32px;margin:0;padding:4px 10px;display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;"
       :style="{ cursor: absentIsOpen({{ $person }}, d) ? 'pointer' : 'default' }" :aria-pressed="absentIsOpen({{ $person }}, d) ? !! absentOn[absentKey({{ $person }}, d)] : null"
       :data-undecided="absentDecision({{ $person }}, d) ? null : ''" :data-closed="absentIsOpen({{ $person }}, d) ? null : ''">
    <template x-if="absentIsOpen({{ $person }}, d)"><input type="checkbox" x-model="absentOn[absentKey({{ $person }}, d)]" style="accent-color:var(--red);"></template>
    <span x-text="absentDay(d.date)"></span>
    <span class="uj-stamp" :data-tone="absentDecisionTone({{ $person }}, d)" style="font-size:10.5px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" :title="absentDecisionLabel({{ $person }}, d)" x-text="absentDecisionIcon({{ $person }}, d) + ' ' + absentDecisionLabel({{ $person }}, d)"></span>
    <span class="uj-stamp" :data-tone="absentLeaveTone({{ $person }}, d)" style="font-size:10.5px;" x-text="absentLeaveLabel({{ $person }}, d)"></span>
    <template x-if="! absentIsOpen({{ $person }}, d)">
        <button type="button" class="pw-absent-change" @click.prevent="absentChange({{ $person }}, d, $el)"
                :aria-label="t('Change the decision for ' + absentDay(d.date), 'Ubah keputusan untuk ' + absentDay(d.date))" x-text="t('Change', 'Ubah')"></button>
    </template>
</label>
