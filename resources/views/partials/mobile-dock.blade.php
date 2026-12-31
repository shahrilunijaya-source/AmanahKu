{{-- ── Mobile bottom dock (≤900px) ──────────────────────────────────────────
     Four tabs (Dashboard, Attendance, Leave, Claims) and More. More opens a full-screen sheet
     listing EVERY page this person can reach, the current section first. The tabs are looked up
     in $nav by id, so a hidden module or a role without the page never leaves a dead tab here;
     $nav is already role- and module-gated upstream (BuildsNav). Marks use the same partial as
     the sidebar: red number = waiting for you, "Due" = Knowledge Bank reminder. --}}
@php
    $flat = collect($nav)->flatMap(fn ($i) => ! empty($i['children']) ? collect($i['children'])->map(fn ($c) => $c + ['icon' => $c['icon'] ?? $i['icon'], 'section' => $i['section'], 'section_ms' => $i['section_ms'] ?? $i['section']]) : collect([$i]))->values();
    $tabIds = ['dash' => ['Dashboard', 'Papan Pemuka'], 'attendance' => ['Attendance', 'Kehadiran'], 'leave' => ['Leave', 'Cuti'], 'claims' => ['Claims', 'Tuntutan']];
    $tabs = collect($tabIds)->map(fn ($l, $id) => ($f = $flat->firstWhere('id', $id)) ? $f + ['tab_en' => $l[0], 'tab_ms' => $l[1]] : null)->filter()->values();
    $href = fn (array $i): string => route('app.screen', ['screen' => $i['id']] + ($i['query'] ?? []));
    $groups = $flat->where('id', '!=', 'dash')->groupBy('section')->map(function ($items, $section) {
        return [
            'name' => $section,
            'ms' => $items->first()['section_ms'] ?? $section,
            'items' => $items,
            'wait' => (int) $items->sum(fn ($i) => (int) ($i['attention'] ?? 0)),
            'due' => $items->contains(fn ($i) => $i['due'] ?? false),
            'on' => $items->contains(fn ($i) => $i['active'] ?? false),
        ];
    })->values();
    // Sections holding a single page (Projects, Helpdesk, Office Requests) share one closing group.
    $solo = $groups->filter(fn ($g) => $g['items']->count() === 1)->values();
    $multi = $groups->reject(fn ($g) => $g['items']->count() === 1)->values();
    $ordered = $multi->sortByDesc('on')->values();
    if ($solo->isNotEmpty()) {
        $ordered->push([
            'name' => 'Projects, requests, help', 'ms' => 'Projek, permintaan, bantuan',
            'items' => $solo->flatMap(fn ($g) => $g['items'])->values(),
            'wait' => 0, 'due' => false, 'on' => false, 'mixed' => true,
        ]);
    }
    $moreWait = (int) $flat->sum(fn ($i) => (int) ($i['attention'] ?? 0));
    $svg = fn (string $d, int $size = 20) => '<svg width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.e($d).'"></path></svg>';
@endphp
<div x-data="{ more: false }" @keydown.escape.window="more = false">

    <div class="uj-dockmore" x-show="more" x-cloak x-transition.opacity.duration.150ms @click.self="more = false">
        <div class="uj-dockmore-sheet">
            @foreach ($ordered as $g)
                <div class="uj-dockmore-sec">
                    <h2 x-text="$store.ui.lang==='en' ? @js($g['name']) : @js($g['ms'])">{{ $g['name'] }}</h2>
                    @if ($g['wait'] > 0)
                        <span class="uj-nav-wait" style="margin-left:auto;">
                            <span x-text="@js($g['wait']) + ($store.ui.lang==='en' ? ' waiting' : ' menunggu')">{{ $g['wait'] }}</span>
                        </span>
                    @endif
                </div>
                <div class="uj-dockmore-grid">
                    @foreach ($g['items'] as $item)
                        <a href="{{ $href($item) }}" class="uj-dockmore-tile" @click="more = false"
                           @if ($item['active'] ?? false) data-on aria-current="page" @endif>
                            <span class="uj-dockmore-ico">{!! $svg($item['icon']) !!}</span>
                            <span class="uj-dockmore-lbl" x-text="$store.ui.lang==='en' ? @js($item['label']) : @js($item['label_ms'] ?? $item['label'])">{{ $item['label'] }}</span>
                            <span class="uj-dockmore-mark">@include('partials.nav-badge', ['id' => $item['id'], 'n' => (int) ($item['attention'] ?? 0), 'due' => (bool) ($item['due'] ?? false)])</span>
                        </a>
                    @endforeach
                </div>
            @endforeach
            <p class="uj-dockmore-key" x-text="$store.ui.lang==='en' ? 'A red number means that many items wait for you. A ring with Due is a reminder.' : 'Nombor merah bermaksud ada perkara menunggu anda. Cincin bertanda Perlu hantar ialah peringatan.'">A red number means that many items wait for you. A ring with Due is a reminder.</p>
        </div>
    </div>

    <nav class="uj-dock" style="backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);"
         :aria-label="$store.ui.lang==='en' ? 'Main' : 'Utama'">
        @foreach ($tabs as $item)
            <a href="{{ $href($item) }}" class="uj-dock-tab"
               @if ($item['active'] ?? false) data-on aria-current="page" :data-on="more ? null : ''" @endif>
                {!! $svg($item['icon'], 21) !!}
                <span x-text="$store.ui.lang==='en' ? @js($item['tab_en']) : @js($item['tab_ms'])">{{ $item['tab_en'] }}</span>
            </a>
        @endforeach

        <button type="button" class="uj-dock-tab" @click="more = ! more" :data-on="more ? '' : null"
                :aria-expanded="more ? 'true' : 'false'">
            <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
                <path x-show="! more" d="M5 12h.01M12 12h.01M19 12h.01" stroke-width="3"></path>
                <path x-show="more" x-cloak d="M6 6l12 12M18 6L6 18"></path>
            </svg>
            @if ($moreWait > 0)
                <span class="uj-nav-wait uj-dock-count" x-show="! more" aria-hidden="true">{{ $moreWait }}</span>
            @endif
            <span x-text="$store.ui.lang==='en' ? (more ? 'Close' : 'More') : (more ? 'Tutup' : 'Lagi')">More</span>
            @if ($moreWait > 0)
                <span class="uj-sr-only" x-show="! more">, <span x-text="$store.ui.lang==='en' ? @js($moreWait.' waiting for you') : @js($moreWait.' menunggu anda')">{{ $moreWait }}</span></span>
            @endif
        </button>
    </nav>
</div>
