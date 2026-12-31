{{-- Section title inside a profile group; only drawn when the group holds more than one section. Expects $k and $multiSections. --}}
@if (in_array($k, $multiSections ?? [], true))
    @php [$secEn, $secMs] = \App\Support\ProfileGroups::SECTIONS[$k]; @endphp
    <div class="uj-section-head" data-section-head="{{ $k }}" style="margin:{{ $headMargin ?? '0 0 4px' }};"><span x-text="$store.ui.lang==='en' ? @js($secEn) : @js($secMs)">{{ $secEn }}</span></div>
@endif
