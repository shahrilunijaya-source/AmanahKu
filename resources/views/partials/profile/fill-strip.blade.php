{{-- One amber line at the top of a group that has missing items. Expects $stripGroup, $fillItems. --}}
@php $stripItems = collect($fillItems)->where('canFill', true)->where('group', $stripGroup)->values(); @endphp
@if ($stripItems->isNotEmpty())
    <div x-show="group === '{{ $stripGroup }}'" x-cloak data-group-strip="{{ $stripGroup }}" style="margin:10px 10px 0;padding:8px 14px;border:1px solid var(--amber-line);background:var(--amber-tint);color:var(--amber-ink);border-radius:8px;font-size:13px;">
        <b>{{ $stripItems->count() }}</b> <span x-text="$store.ui.lang==='en' ? 'to fill in in this group' : 'perlu diisi di kumpulan ini'">to fill in in this group</span>:
        <span x-text="$store.ui.lang==='en' ? @js($stripItems->pluck('label')->implode(', ')) : @js($stripItems->pluck('label_ms')->implode(', '))">{{ $stripItems->pluck('label')->implode(', ') }}</span>
    </div>
@endif
