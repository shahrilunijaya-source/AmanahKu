{{-- One amber line at the top of a group that has missing items. Expects $stripGroup, $fillItems. --}}
@php $stripItems = collect($fillItems)->where('canFill', true)->where('group', $stripGroup)->values(); @endphp
@if ($stripItems->isNotEmpty())
    <div x-show="group === '{{ $stripGroup }}'" x-cloak data-group-strip="{{ $stripGroup }}" class="pf-strip">
        <svg class="pf-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l10 18H2L12 3z"/><path d="M12 10v5M12 18v.01"/></svg><span><b>{{ $stripItems->count() }}</b> <span x-text="$store.ui.lang==='en' ? 'to fill in in this group' : 'perlu diisi di kumpulan ini'">to fill in in this group</span>:
        <span x-text="$store.ui.lang==='en' ? @js($stripItems->pluck('label')->implode(', ')) : @js($stripItems->pluck('label_ms')->implode(', '))">{{ $stripItems->pluck('label')->implode(', ') }}</span></span>
    </div>
@endif
