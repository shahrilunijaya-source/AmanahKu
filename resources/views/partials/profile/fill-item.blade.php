{{-- One line of "To fill in or update". Expects $item (ProfileCompletion::missingItems + canFill), $p. A button only where the viewer may fill it in; every other line says who will. --}}
@php
    $sectionName = \App\Support\ProfileGroups::SECTIONS[$item['section']] ?? ['', ''];
    [$gEn, $gMs] = \App\Support\ProfileGroups::GROUPS[$item['group']];
    $href = $item['key'] === 'personality'
        ? route('app.screen', 'profile-test')
        : route('app.screen', 'profile').'?emp='.$p->id.'&tab='.$item['section'].($item['edit'] ? '&edit='.$item['edit'] : '');
@endphp
<li data-fill-item="{{ $item['key'] }}" style="break-inside:avoid;display:flex;align-items:center;gap:10px;justify-content:space-between;padding:8px 0;border-bottom:1px solid var(--hairline-soft);font-size:13px;">
    <span style="min-width:0;"><b style="color:var(--ink);font-weight:500;" x-text="$store.ui.lang==='en' ? @js($item['label']) : @js($item['label_ms'])">{{ $item['label'] }}</b>
        <span style="color:var(--muted);font-size:12px;"> · <span x-text="$store.ui.lang==='en' ? @js($gEn) : @js($gMs)">{{ $gEn }}</span> › <span x-text="$store.ui.lang==='en' ? @js($sectionName[0]) : @js($sectionName[1])">{{ $sectionName[0] }}</span></span></span>
    @if ($item['canFill'])
        <a href="{{ $href }}" class="uj-btn-ghost" data-fill-button style="height:30px;padding:0 12px;font-size:12px;display:inline-flex;align-items:center;text-decoration:none;flex-shrink:0;" :aria-label="($store.ui.lang==='en' ? 'Fill in ' : 'Isi ') + ($store.ui.lang==='en' ? @js($item['label']) : @js($item['label_ms']))"><span x-text="$store.ui.lang==='en' ? 'Fill in' : 'Isi'">Fill in</span></a>
    @else
        <span data-fill-waiting style="color:var(--muted);font-size:12px;flex-shrink:0;" x-text="$store.ui.lang==='en' ? @js($item['by'] === 'hr' ? 'HR will fill this in' : 'The staff member fills this in') : @js($item['by'] === 'hr' ? 'HR akan mengisi' : 'Staf akan mengisi')">{{ $item['by'] === 'hr' ? 'HR will fill this in' : 'The staff member fills this in' }}</span>
    @endif
</li>
