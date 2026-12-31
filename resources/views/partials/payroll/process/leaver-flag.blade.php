{{-- Final Pay: why a leaver is flagged, in plain words, and the one button to the fix (BuildsWorkData::finalPayLeavers).
     Opens in a new tab like the "outside" notice, so the ticks here stay. $v is the Alpine name of the leaver. --}}
<span x-show="{{ $v }}.reason" class="pw-lv-reason" :data-tone="{{ $v }}.flag && {{ $v }}.flag.state" x-text="{{ $v }}.reason && t({{ $v }}.reason[0], {{ $v }}.reason[1])"></span>
<span x-show="! {{ $v }}.reason && {{ $v }}.blocking.length" class="pw-lv-reason" x-text="t('Missing: ', 'Tiada: ') + {{ $v }}.blocking.join(', ')"></span>
<template x-if="{{ $v }}.flag">
    <span class="pw-lv-act">
        <a class="pw-fixlink" target="_blank" rel="noopener" data-leaver-flag-link :data-state="{{ $v }}.flag.state" :href="{{ $v }}.flag.link"
           :aria-label="t({{ $v }}.flag.label[0], {{ $v }}.flag.label[1]) + ': ' + {{ $v }}.name + ' ' + t('(opens in a new tab)', '(dibuka dalam tab baharu)')" x-text="t({{ $v }}.flag.label[0], {{ $v }}.flag.label[1])"></a>
        <span x-show="{{ $v }}.flag.hint" class="pw-lv-hint" x-text="{{ $v }}.flag.hint && t({{ $v }}.flag.hint[0], {{ $v }}.flag.hint[1])"></span>
    </span>
</template>
