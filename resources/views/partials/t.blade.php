{{-- One piece of text in both languages, following the header's EN / BM switch. Params: $en, $ms --}}
<span x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</span>
