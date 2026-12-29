{{-- One pull line: its posted pull_<key> tick and its preview button. Expects $key, $en, $ms. --}}
<div class="pw-pull">
    <label class="pw-pull-name">
        <input type="hidden" name="pull_{{ $key }}" value="0">
        <input type="checkbox" name="pull_{{ $key }}" value="1" x-model="pulls.{{ $key }}" style="accent-color:var(--red);width:16px;height:16px;">
        <span x-text="t(@js($en), @js($ms))">{{ $en }}</span>
    </label>
    <button type="button" class="pw-pillbtn" style="height:26px;padding:0 12px;font-size:12px;" @click="pvShow('{{ $key }}', $event)" :disabled="! pvReady()"
            :aria-label="t('Preview', 'Lihat') + ': ' + t(@js($en), @js($ms))"
            x-text="t('Preview', 'Lihat') + (pvCount('{{ $key }}') === null ? '' : ' (' + pvCount('{{ $key }}') + ')')">Preview</button>
</div>
