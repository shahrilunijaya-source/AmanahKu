{{-- One pull line and its posted pull_<key> tick. Expects $key, $en, $ms. --}}
<div class="pw-pull">
    <label class="pw-pull-name">
        <input type="hidden" name="pull_{{ $key }}" value="0">
        <input type="checkbox" name="pull_{{ $key }}" value="1" x-model="pulls.{{ $key }}" style="accent-color:var(--red);width:16px;height:16px;">
        <span x-text="t(@js($en), @js($ms))">{{ $en }}</span>
    </label>
</div>
