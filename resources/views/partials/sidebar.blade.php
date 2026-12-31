<aside class="uj-sidebar">
    <div class="uj-sb-brand">
        <a href="{{ route('app.screen', 'dash') }}" style="display:flex;align-items:center;gap:10px;text-decoration:none;min-width:0;">
            <div style="width:26px;height:26px;border-radius:7px;background:var(--red);display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700;font-size:var(--t-base);flex-shrink:0;">A</div>
            <span class="uj-sb-hide" style="font-weight:600;font-size:var(--t-lg);color:#fff;letter-spacing:-0.2px;white-space:nowrap;">Amanah<span style="color:var(--red);">ku</span></span>
        </a>
        <div class="uj-sb-hide" style="flex:1;"></div>
        {{-- Collapse to the rail (desktop). Same action as the topbar menu button and Ctrl+B.
             The old second layout (arrows button) is gone: one menu, one way to open it. --}}
        <button type="button" @click="toggleSb()" class="uj-sb-tgl uj-sb-hide" aria-keyshortcuts="Control+B"
                :aria-label="$store.ui.lang==='en' ? 'Collapse sidebar' : 'Kecilkan bar sisi'"
                :title="$store.ui.lang==='en' ? 'Collapse sidebar (Ctrl+B)' : 'Kecilkan bar sisi (Ctrl+B)'">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2"></rect><path d="M9 4v16"></path></svg>
        </button>
    </div>
    <div class="uj-sb-hide uj-sb-envwrap" style="padding:0 14px 8px;">@include('partials.env-badge', ['onDark' => true])</div>

    {{-- ── TODAY — reports the clock state and nothing else. The three screens this
         dock used to be the only route to (attendance · T.A.A. · timesheet) are
         ordinary nav rows under My Work now, so collapsing the sidebar no longer
         hides them. Shown only when the signed-in user has an employee record. ── --}}
    @if (($qaShow ?? false))
        @php
            $qci = $qaCi ? \Illuminate\Support\Str::of($qaCi)->limit(5, '') : null;
            $qco = $qaCo ? \Illuminate\Support\Str::of($qaCo)->limit(5, '') : null;
            $qPct = rtrim(rtrim(number_format($qaTsPct ?? 0, 1), '0'), '.');
            $qFull = abs(($qaTsPct ?? 0) - 100) < 0.01;
        @endphp
        <div class="uj-sb-today">
            {{-- One row: the clock and the one button. No date and no timesheet bar here (Adri,
                 31 Dec). The state the small words used to say is read aloud and is what the
                 button says: Clock in, Clock out, or Attendance once the day is done. --}}
            <div class="uj-sb-hide uj-sb-today-row">
                @if ($qco)
                    <span class="uj-sb-clock uj-sb-clock-state"><small x-text="$store.ui.lang==='en' ? 'Out' : 'Keluar'">Out</small> {{ $qco }}</span>
                @elseif ($qci)
                    <span class="uj-sb-clock uj-sb-clock-state"><small x-text="$store.ui.lang==='en' ? 'In' : 'Masuk'">In</small> {{ $qci }}</span>
                @else
                    {{-- Not clocked in: the time now, ticking each minute (app timezone). It is never a clock-in time. --}}
                    <span class="uj-sb-clock uj-sb-clock-state"><small x-text="$store.ui.lang==='en' ? 'Now' : 'Sekarang'">Now</small><span x-data="ujNowClock(@js(config('app.timezone')))" x-text="t">{{ now()->format('H:i') }}</span></span>
                @endif
                <span class="uj-sr-only">
                    @if ($qco)
                        <span x-text="$store.ui.lang==='en' ? 'clocked out' : 'sudah keluar'">clocked out</span>
                    @elseif ($qci)
                        <span x-text="$store.ui.lang==='en' ? 'clocked in' : 'sudah masuk'">clocked in</span>
                    @else
                        <span x-text="$store.ui.lang==='en' ? 'not clocked in' : 'belum masuk'">not clocked in</span>
                    @endif
                </span>
                <a href="{{ route('app.screen', 'attendance') }}" class="uj-sb-ghost" style="text-decoration:none;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path></svg>
                    @if ($qco)
                        <span x-text="$store.ui.lang==='en' ? 'Attendance' : 'Kehadiran'">Attendance</span>
                    @elseif ($qci)
                        <span x-text="$store.ui.lang==='en' ? 'Clock out' : 'Clock out'">Clock out</span>
                    @else
                        <span x-text="$store.ui.lang==='en' ? 'Clock in' : 'Clock in'">Clock in</span>
                    @endif
                </a>
            </div>

            @if (! empty($qaSpecial))
                <div class="uj-sb-hide" style="display:flex;align-items:center;gap:6px;font-size:12px;line-height:1.3;color:color-mix(in srgb, var(--amber) 45%, #fff);">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><rect x="3" y="5" width="18" height="16" rx="2"></rect><path d="M3 10h18M8 3v4M16 3v4"></path></svg>
                    <span><span x-text="$store.ui.lang==='en' ? @js($qaSpecial['en']) : @js($qaSpecial['ms'])">{{ $qaSpecial['en'] }}</span> · <span style="font-family:var(--font-mono);font-variant-numeric:tabular-nums;">{{ $qaSpecial['hours'] }}</span></span>
                </div>
            @endif

            {{-- Rail: the clock only. Everything else in the dock is a nav row. --}}
            <div class="uj-rail-only" style="flex-direction:column;align-items:center;gap:3px;padding:3px 0;">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="{{ $qci && ! $qco ? 'var(--success)' : ($qco ? 'var(--sidebar-dim)' : 'var(--red)') }}" stroke-width="1.9" stroke-linecap="round"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path></svg>
                @if ($qco || $qci)
                    <span style="font-size:9px;line-height:1;color:var(--sidebar-dim);" x-text="$store.ui.lang==='en' ? '{{ $qco ? 'Out' : 'In' }}' : '{{ $qco ? 'Keluar' : 'Masuk' }}'">{{ $qco ? 'Out' : 'In' }}</span>
                    <span style="font-family:var(--font-mono);font-size:var(--t-micro);font-weight:600;color:#fff;">{{ $qco ?: $qci }}</span>
                @else
                    <span style="font-size:9px;line-height:1;color:var(--sidebar-dim);" x-text="$store.ui.lang==='en' ? 'Now' : 'Sekarang'">Now</span>
                    <span style="font-family:var(--font-mono);font-size:var(--t-micro);font-weight:600;color:#fff;" x-data="ujNowClock(@js(config('app.timezone')))" x-text="t">{{ now()->format('H:i') }}</span>
                @endif
            </div>
        </div>
    @endif

    {{-- First visit only. Says how a section opens, then never returns.
         Sat outside <nav> on purpose: that column scrolls, so it clips anything wider
         than 248px and the bubble is 340px. $side puts it to the right of the column
         rather than under a row, where it would cover the very rows it is naming.

         Dashboard only: the sidebar renders on every screen and some screens carry their own
         coachmark, so shown everywhere this one lands on top of them. The key changed with
         the copy (the old bubble taught hovering), so everyone sees the new one once. --}}
    @if ((request()->route('screen') ?? 'dash') === 'dash')
    <div>
        @include('partials.coachmark', [
            'key'  => 'sidebar-click-open',
            'side' => true,
            'en'  => [
                'title' => 'Click a section to open it',
                'body'  => 'The section you are in stays open. Press Ctrl+B to shrink the menu to icons; click an icon to open its pages.',
            ],
            'ms'  => [
                'title' => 'Klik bahagian untuk membukanya',
                'body'  => 'Bahagian yang anda sedang berada kekal terbuka. Tekan Ctrl+B untuk mengecilkan menu kepada ikon; klik ikon untuk membuka halamannya.',
            ],
        ])
    </div>
    @endif

    <nav class="uj-sb-nav" :aria-label="$store.ui.lang==='en' ? 'Main menu' : 'Menu utama'">
        {{-- ── One menu, opened by click. ────────────────────────────────────────────
             Sections down the column; a section opens in place (the tree) or, when the sidebar
             is collapsed to the rail, beside its icon (the flyout). Nothing here opens or
             closes on hover: hover only tints a row. Click, tap, Enter and Space open; one
             section is open at a time; the section of the current page is open on every load
             and lit, else the last one the person opened; closed sections are `inert` so Tab
             goes from section to section instead of through invisible rows.

             The tree and the rail are both in the HTML and CSS shows one (.uj-sb-collapsed);
             there is no second layout to swap to. --}}
        @php
            $navSections = collect($nav)->groupBy('section')->map(function ($items, $section) {
                $leaves = $items->flatMap(fn ($i) => $i['hasChildren'] ? collect($i['children']) : collect([$i]));

                return [
                    'name' => $section,
                    'ms' => $items->first()['section_ms'] ?? $section,
                    'slug' => \Illuminate\Support\Str::slug($section),
                    'icon' => \App\Support\Amanahku::sectionIcon($section),
                    'items' => $items,
                    'solo' => $items->count() === 1 && ! $items->first()['hasChildren'],
                    'on' => $items->contains(fn ($i) => $i['active'] || collect($i['children'] ?? [])->contains(fn ($c) => $c['active'] ?? false)),
                    'wait' => (int) $leaves->sum(fn ($i) => (int) ($i['attention'] ?? 0)),
                    'due' => $leaves->contains(fn ($i) => $i['due'] ?? false),
                    'screens' => $items->flatMap(fn ($i) => array_merge([$i['id']], array_column($i['children'] ?? [], 'id')))->values()->all(),
                ];
            })->values();
            $curSlug = optional($navSections->first(fn ($s) => $s['on'] && ! $s['solo']))['slug'] ?? '';
            $chev = '<svg class="uj-nav-chev uj-sb-hide" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"></path></svg>';
            $ico = fn (string $d, int $size = 20) => '<svg width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.e($d).'"></path></svg>';
        @endphp

        {{-- ── Expanded: the tree ── --}}
        <div class="uj-nav-tree" x-data="sbTree(@js($curSlug))">
            @foreach ($navSections as $sec)
                @if ($sec['solo'])
                    @php $only = $sec['items']->first(); @endphp
                    <a href="{{ route('app.screen', ['screen' => $only['id']]) }}" class="uj-nav-row"
                       :class="$store.guide.on(@js($sec['screens'])) ? 'uj-sb-guide' : ''"
                       @if ($sec['on']) data-on aria-current="page" @endif>
                        {!! $ico($sec['icon']) !!}
                        <span class="uj-nav-lbl" x-text="$store.ui.lang==='en' ? @js($only['label']) : @js($only['label_ms'] ?? $only['label'])">{{ $only['label'] }}</span>
                        @include('partials.nav-badge', ['id' => $only['id'], 'mark' => 'sec:'.$sec['slug'], 'n' => $sec['wait'], 'due' => $sec['due'], 'kind' => 'sec'])
                    </a>
                @else
                    @php $isCur = $curSlug === $sec['slug']; @endphp
                    <div>
                        <button type="button" class="uj-nav-row" data-sec="{{ $sec['slug'] }}"
                                :class="$store.guide.on(@js($sec['screens'])) ? 'uj-sb-guide' : ''"
                                @click="toggle(@js($sec['slug']))"
                                aria-controls="uj-k-{{ $sec['slug'] }}"
                                aria-expanded="{{ $isCur ? 'true' : 'false' }}"
                                :aria-expanded="open === @js($sec['slug']) ? 'true' : 'false'"
                                @if ($sec['on']) data-here @endif>
                            {!! $ico($sec['icon']) !!}
                            <span class="uj-nav-lbl" x-text="$store.ui.lang==='en' ? @js($sec['name']) : @js($sec['ms'])">{{ $sec['name'] }}</span>
                            {{-- Open with nothing to act on: the mark would only repeat the row. --}}
                            <span style="display:contents;" x-show="open !== @js($sec['slug']) || {{ $sec['wait'] > 0 ? 'true' : 'false' }}">
                                @include('partials.nav-badge', ['id' => 'sec', 'mark' => 'sec:'.$sec['slug'], 'n' => $sec['wait'], 'due' => $sec['due'], 'kind' => 'sec'])
                            </span>
                            {!! $chev !!}
                        </button>

                        {{-- Closed boxes are collapsed to height 0 AND `inert`, so none of their
                             rows is a Tab stop. --}}
                        <div class="uj-tree-kids {{ $isCur ? 'is-open' : '' }}" id="uj-k-{{ $sec['slug'] }}"
                             :class="{ 'is-open': open === @js($sec['slug']) }"
                             @unless ($isCur) inert @endunless :inert="open !== @js($sec['slug'])">
                          <div class="uj-tree-kids-in">
                            @if ($sec['wait'] > 0)
                                <div class="uj-nav-key" data-nav-badge="key:{{ $sec['slug'] }}" x-text="$store.ui.lang==='en' ? 'Red number = waiting for you' : 'Merah = menunggu anda'">Red number = waiting for you</div>
                            @endif
                            @foreach ($sec['items'] as $item)
                                @php $itemOn = $item['active'] || collect($item['children'] ?? [])->contains(fn ($c) => $c['active'] ?? false); @endphp
                                @if ($item['hasChildren'])
                                    {{-- A group (Performance, Offboarding: modules that are off today) is a
                                         button that opens its own rows underneath; the same click rule. --}}
                                    <div>
                                        <button type="button" class="uj-tree-lnk" @click="toggleKid(@js($item['id']))"
                                                aria-controls="uj-kk-{{ $item['id'] }}" aria-expanded="false"
                                                :aria-expanded="openKid === @js($item['id']) ? 'true' : 'false'"
                                                @if ($itemOn) data-here @endif>
                                            {!! $ico($item['icon'], 16) !!}
                                            <span x-text="$store.ui.lang==='en' ? @js($item['label']) : @js($item['label_ms'] ?? $item['label'])">{{ $item['label'] }}</span>
                                            <svg class="uj-tree-chev" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"
                                                 :style="openKid === @js($item['id']) ? 'transform:rotate(90deg);' : ''"><path d="M9 6l6 6-6 6"></path></svg>
                                        </button>
                                        <div class="uj-tree-kids" id="uj-kk-{{ $item['id'] }}" :class="{ 'is-open': openKid === @js($item['id']) }" inert :inert="openKid !== @js($item['id'])">
                                          <div class="uj-tree-kids-in">
                                            @foreach ($item['children'] as $child)
                                                <a href="{{ route('app.screen', array_merge(['screen' => $child['id']], $child['query'] ?? [])) }}"
                                                   class="uj-tree-lnk uj-tree-deep" @if ($child['active'] ?? false) data-on aria-current="page" @endif>
                                                    {!! $ico($child['icon'] ?? $item['icon'], 16) !!}
                                                    <span x-text="$store.ui.lang==='en' ? @js($child['label']) : @js($child['label_ms'] ?? $child['label'])">{{ $child['label'] }}</span>
                                                    @include('partials.nav-badge', ['id' => $child['id'], 'n' => (int) ($child['attention'] ?? 0), 'due' => false])
                                                </a>
                                            @endforeach
                                          </div>
                                        </div>
                                    </div>
                                @else
                                    <a href="{{ route('app.screen', ['screen' => $item['id']]) }}" class="uj-tree-lnk"
                                       :class="$store.guide.on(['{{ $item['id'] }}']) ? 'uj-sb-guide' : ''"
                                       @if ($itemOn) data-on aria-current="page" @endif>
                                        {!! $ico($item['icon'], 16) !!}
                                        <span class="uj-nav-lbl" x-text="$store.ui.lang==='en' ? @js($item['label']) : @js($item['label_ms'] ?? $item['label'])">{{ $item['label'] }}</span>
                                        @include('partials.nav-badge', ['id' => $item['id'], 'n' => (int) ($item['attention'] ?? 0), 'due' => (bool) ($item['due'] ?? false)])
                                    </a>
                                @endif
                            @endforeach
                          </div>
                        </div>
                    </div>
                @endif
            @endforeach
        </div>

        {{-- ── Collapsed: the rail. One icon per section; a click opens its pages in a flyout
             beside it, until a click outside, Esc or another icon. Every icon has a name:
             aria-label for a screen reader, a tip on hover AND keyboard focus. ── --}}
        <div class="uj-nav-sections">
            @foreach ($navSections as $sec)
                @php
                    $railName = $sec['solo'] ? ($sec['items']->first()['label']) : $sec['name'];
                    $railNameMs = $sec['solo'] ? ($sec['items']->first()['label_ms'] ?? $railName) : $sec['ms'];
                @endphp
                @if ($sec['solo'])
                    @php $only = $sec['items']->first(); @endphp
                    <a href="{{ route('app.screen', ['screen' => $only['id']]) }}" class="uj-nav-row uj-rail-row"
                       :class="$store.guide.on(@js($sec['screens'])) ? 'uj-sb-guide' : ''"
                       :aria-label="$store.ui.lang==='en' ? @js($railName) : @js($railNameMs)"
                       @if ($sec['on']) data-on aria-current="page" @endif>
                        {!! $ico($sec['icon'], 22) !!}
                        @include('partials.nav-badge', ['id' => $only['id'], 'mark' => 'rail:'.$sec['slug'], 'n' => $sec['wait'], 'due' => $sec['due'], 'kind' => 'sec'])
                        <span class="uj-rail-tip" aria-hidden="true" x-text="$store.ui.lang==='en' ? @js($railName) : @js($railNameMs)">{{ $railName }}</span>
                    </a>
                @else
                    <div x-data="sbSec" @keydown.escape.window="close(true)" @click.outside="close()" style="position:relative;">
                        <button type="button" class="uj-nav-row uj-rail-row" @click="toggle($event)" x-ref="btn"
                                :class="$store.guide.on(@js($sec['screens'])) ? 'uj-sb-guide' : ''"
                                aria-haspopup="true" :aria-expanded="fly ? 'true' : 'false'"
                                :aria-label="($store.ui.lang==='en' ? @js($sec['name']) : @js($sec['ms'])) @if ($sec['wait'] > 0) + ', ' + ($store.ui.lang==='en' ? @js($sec['wait'].' waiting for you') : @js($sec['wait'].' menunggu anda')) @endif"
                                @if ($sec['on']) data-on @endif>
                            {!! $ico($sec['icon'], 22) !!}
                            @include('partials.nav-badge', ['id' => 'sec', 'mark' => 'rail:'.$sec['slug'], 'n' => $sec['wait'], 'due' => $sec['due'], 'kind' => 'sec'])
                            <span class="uj-rail-tip" aria-hidden="true" x-text="($store.ui.lang==='en' ? @js($sec['name']) : @js($sec['ms'])) @if ($sec['wait'] > 0) + ' · ' + ($store.ui.lang==='en' ? @js($sec['wait'].' waiting') : @js($sec['wait'].' menunggu')) @endif">{{ $sec['name'] }}</span>
                        </button>

                        {{-- position:fixed because the nav scrolls; mounted only while open. --}}
                        <template x-if="fly">
                            <div class="uj-fly uj-fly-grid" x-ref="fly" data-open role="group" @click="pick($event)"
                                 :aria-label="$store.ui.lang==='en' ? @js($sec['name']) : @js($sec['ms'])">
                                <div class="uj-fly-h" x-text="$store.ui.lang==='en' ? @js($sec['name']) : @js($sec['ms'])">{{ $sec['name'] }}</div>
                                <div class="uj-fly-cols">
                                    @foreach ($sec['items'] as $item)
                                        @php $itemOn = $item['active'] || collect($item['children'] ?? [])->contains(fn ($c) => $c['active'] ?? false); @endphp
                                        @if ($item['hasChildren'])
                                            @foreach ($item['children'] as $child)
                                                <a href="{{ route('app.screen', array_merge(['screen' => $child['id']], $child['query'] ?? [])) }}"
                                                   class="uj-fly-lnk" @if ($child['active'] ?? false) data-on aria-current="page" @endif>
                                                    {!! $ico($child['icon'] ?? $item['icon'], 16) !!}
                                                    <span x-text="$store.ui.lang==='en' ? @js($child['label']) : @js($child['label_ms'] ?? $child['label'])">{{ $child['label'] }}</span>
                                                    @include('partials.nav-badge', ['id' => $child['id'], 'n' => (int) ($child['attention'] ?? 0), 'due' => false])
                                                </a>
                                            @endforeach
                                        @else
                                            <a href="{{ route('app.screen', ['screen' => $item['id']]) }}" class="uj-fly-lnk"
                                               :class="$store.guide.on(['{{ $item['id'] }}']) ? 'uj-sb-guide' : ''"
                                               @if ($itemOn) data-on aria-current="page" @endif>
                                                {!! $ico($item['icon'], 16) !!}
                                                <span x-text="$store.ui.lang==='en' ? @js($item['label']) : @js($item['label_ms'] ?? $item['label'])">{{ $item['label'] }}</span>
                                                @include('partials.nav-badge', ['id' => $item['id'], 'n' => (int) ($item['attention'] ?? 0), 'due' => (bool) ($item['due'] ?? false)])
                                            </a>
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                        </template>
                    </div>
                @endif
            @endforeach
        </div>
    </nav>

    <div class="uj-sb-foot">
        {{-- Raise a ticket — opens the shared ticket-raise modal pre-filled to category Bug.
             Hidden when module.helpdesk is off: the modal it opens doesn't render and its
             submit route 404s, so the button would otherwise dangle. Same $helpdeskEnabled
             the ticket-raise partial itself checks — both come from the shared composer. --}}
        {{-- Two small buttons on one row (rail: stacked icons). Raise a ticket opens the shared
             ticket-raise modal pre-filled to category Bug; hidden when module.helpdesk is off:
             the modal it opens does not render and its submit route 404s. --}}
        <div class="uj-sb-foot-row">
        @if ($helpdeskEnabled ?? true)
        <button type="button" @click="$dispatch('ticket-raise-open', { category: 'Bug' })" class="uj-feedback-btn uj-sb-ghost"
                :aria-label="$store.ui.lang==='en' ? 'Raise a ticket' : 'Buka tiket'"
                :title="$store.ui.lang==='en' ? 'Raise a ticket' : 'Buka tiket'">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;color:#ee7b80;" aria-hidden="true"><path d="M4 8a2 2 0 0 0 0 8v2a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-2a2 2 0 0 1 0-8V6a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1z"></path></svg>
            <span class="uj-nav-lbl uj-sb-hide" x-text="$store.ui.lang==='en' ? 'New ticket' : 'Tiket baharu'">New ticket</span>
        </button>
        @endif

        <a href="{{ route('app.screen', 'changelog') }}" class="uj-feedback-btn uj-sb-ghost" style="text-decoration:none;"
           :aria-label="$store.ui.lang==='en' ? 'Changelog' : 'Log Perubahan'"
           :title="$store.ui.lang==='en' ? 'Changelog' : 'Log Perubahan'">
            <svg class="uj-ico-rail" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;color:var(--sidebar-dim);" aria-hidden="true"><path d="M3 6h.01M3 12h.01M3 18h.01M8 6h13M8 12h13M8 18h13"></path></svg>
            <span class="uj-nav-lbl uj-sb-hide" x-text="$store.ui.lang==='en' ? 'Changelog' : 'Log Perubahan'">Changelog</span>
        </a>
        </div>

        <a href="{{ route('tenant.select') }}" class="uj-sb-ws"
           :title="$store.ui.lang==='en' ? 'Switch workspace' : 'Tukar ruang kerja'">
            <div style="width:28px;height:28px;border-radius:8px;background:{{ $tenant['color'] }};color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:var(--t-sm);flex-shrink:0;">{{ $tenant['initials'] }}</div>
            <div class="uj-sb-hide" style="flex:1;min-width:0;text-align:left;">
                <div style="font-size:var(--t-sm);font-weight:600;color:#fff;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $tenant['name'] }}</div>
                <div style="font-size:var(--t-micro);color:var(--muted-soft);">{{ $tenant['plan'] }} · <span x-text="$store.ui.lang==='en' ? 'switch' : 'tukar'">switch</span></div>
            </div>
            <svg class="uj-sb-hide" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--sidebar-dim)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><path d="M17 1l4 4-4 4M3 11V9a4 4 0 0 1 4-4h14M7 23l-4-4 4-4M21 13v2a4 4 0 0 1-4 4H3"></path></svg>
        </a>
    </div>
</aside>
