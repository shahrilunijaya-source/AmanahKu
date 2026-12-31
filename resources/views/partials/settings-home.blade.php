{{-- Settings: every company setting as one row, grouped the way HR thinks. Each row opens
     the screen that holds the setting today (App\Support\SettingsHome). No setting lives
     here; values are read, never written. --}}
@include('partials.settings-home-css')
@php
    $settingsCount = collect($settingsGroups)->flatten(1)->sum(fn ($g) => count($g['rows']));
    $settingsGroupCount = collect($settingsGroups)->flatten(1)->count();
    $settingsValues = $settingsValues ?? [];
    $chev = '<svg class="uj-sh-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>';
    $warnIcon = '<svg class="uj-sh-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l10 18H2L12 3z"/><path d="M12 10v5M12 18v.01"/></svg>';
@endphp
<div id="uj-sh-root" data-settings-home
     x-data="{
        q: '',
        found: {{ $settingsCount }},
        {{-- Every word must appear in the row: its names and sub-lines in both languages,
             its current value and extra words (old names such as Special days). Any case. --}}
        run() {
            const words = this.q.trim().toLowerCase().split(/\s+/).filter(Boolean);
            let n = 0;
            this.$root.querySelectorAll('.uj-sh-row').forEach((r) => {
                const ok = words.every((w) => r.dataset.k.includes(w));
                r.classList.toggle('uj-sh-hide', ! ok);
                if (ok) n++;
            });
            this.$root.querySelectorAll('.uj-sh-grp').forEach((g) => {
                const shown = g.querySelectorAll('.uj-sh-row:not(.uj-sh-hide)').length;
                g.classList.toggle('uj-sh-hide', shown === 0);
                g.querySelector('.uj-sh-gh .n').textContent = words.length ? shown : g.dataset.n;
            });
            this.found = n;
        },
        clear() { this.q = ''; this.run(); this.$refs.q.focus(); },
        ask(word) { this.q = word; this.run(); this.$refs.q.focus(); },
        {{-- Words about one person's pay, which lives on the profile, not in Settings. --}}
        salary() { return /(^|\s)(gaji|salary|salaries|basic|pokok|wage|wages|upah|elaun|allowance)(\s|$)/.test(this.q.trim().toLowerCase()); },
     }"
     :class="{ 'uj-sh-q': q.trim() !== '', 'uj-sh-none': q.trim() !== '' && found === 0 }">
    <div class="uj-card">
        <div class="uj-sh-top">
            @unless ($setupComplete)
                <nav class="uj-sh-seg" :aria-label="$store.ui.lang==='en' ? 'Setup or all settings' : 'Persediaan atau semua tetapan'">
                    <a href="{{ route('app.screen', 'setup') }}" x-text="$store.ui.lang==='en' ? 'Setup steps' : 'Langkah persediaan'">Setup steps</a>
                    <a href="{{ route('app.screen', ['screen' => 'setup', 'view' => 'settings']) }}" aria-current="page" data-on x-text="$store.ui.lang==='en' ? 'All settings' : 'Semua tetapan'">All settings</a>
                </nav>
            @endunless
            <label class="uj-sh-search">
                <svg class="uj-sh-ico" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <input type="search" x-ref="q" x-model="q" @input="run()" @keydown.escape="clear()" autocomplete="off" data-settings-search
                       :aria-label="$store.ui.lang==='en' ? 'Search settings' : 'Cari tetapan'"
                       :placeholder="$store.ui.lang==='en' ? 'Search a setting, for example holiday, late or claim' : 'Cari tetapan, contohnya cuti umum, lewat atau tuntutan'"
                       placeholder="Search a setting, for example holiday, late or claim">
                <button type="button" class="uj-sh-clear" x-show="q !== ''" x-cloak @click="clear()" :aria-label="$store.ui.lang==='en' ? 'Clear search' : 'Kosongkan carian'">
                    <svg class="uj-sh-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                </button>
            </label>
            <div class="uj-sh-meta">
                <span x-show="q.trim() === ''">
                    <b>{{ $settingsCount }}</b>
                    <span x-text="$store.ui.lang==='en' ? @js('settings in '.$settingsGroupCount.' groups') : @js('tetapan dalam '.$settingsGroupCount.' kumpulan')">settings in {{ $settingsGroupCount }} groups</span>
                    @if ($setupCompletedAt)
                        · <span x-text="$store.ui.lang==='en' ? @js('Setup finished on '.$setupCompletedAt->format('j M Y')) : @js('Persediaan selesai pada '.$setupCompletedAt->locale('ms')->translatedFormat('j M Y'))">Setup finished on {{ $setupCompletedAt->format('j M Y') }}</span>
                    @elseif ($setupTotal)
                        · <span x-text="$store.ui.lang==='en' ? @js('Setup not finished: '.$setupDone.' of '.$setupTotal.' steps done') : @js('Persediaan belum selesai: '.$setupDone.' daripada '.$setupTotal.' langkah siap')">Setup not finished: {{ $setupDone }} of {{ $setupTotal }} steps done</span>
                    @endif
                </span>
                <span x-show="q.trim() !== ''" x-cloak role="status" aria-live="polite">
                    <b x-text="found"></b>
                    <span x-text="$store.ui.lang==='en' ? 'settings found for' : 'tetapan dijumpai bagi'"></span>
                    “<span x-text="q.trim()"></span>”
                </span>
                @if ($setupComplete)
                    <a href="{{ route('app.screen', ['screen' => 'setup', 'view' => 'steps']) }}" class="uj-btn-ghost uj-sh-btn" data-open-guide x-text="$store.ui.lang==='en' ? 'Open setup guide' : 'Buka panduan persediaan'">Open setup guide</a>
                @endif
            </div>
            <nav class="uj-sh-jump" :aria-label="$store.ui.lang==='en' ? 'Go to a group' : 'Pergi ke kumpulan'">
                <span class="l" x-text="$store.ui.lang==='en' ? 'Go to' : 'Pergi ke'">Go to</span>
                @foreach (collect($settingsGroups)->flatten(1) as $group)
                    <a class="uj-sh-chip" href="#g-{{ $group['key'] }}" x-text="$store.ui.lang==='en' ? @js($group['en']) : @js($group['ms'])">{{ $group['en'] }}</a>
                @endforeach
            </nav>
        </div>
    </div>

    @if (! empty($settingsYearly))
        {{-- Every year: the jobs HR does once a year, first under the search. Amber only when a
             person must act (next year's holidays missing from 1 November). --}}
        <section class="uj-card uj-sh-yr" id="yearly" aria-labelledby="yearly-h" data-yearly>
            <div class="uj-sh-yrhead">
                <h3 id="yearly-h" x-text="$store.ui.lang==='en' ? 'Every year' : 'Setiap tahun'">Every year</h3>
                <p x-text="$store.ui.lang==='en' ? @js('Check these before the new year starts. Today is '.now()->format('j M Y').'.') : @js('Semak sebelum tahun baharu bermula. Hari ini '.now()->locale('ms')->translatedFormat('j M Y').'.')">Check these before the new year starts. Today is {{ now()->format('j M Y') }}.</p>
            </div>
            <div class="uj-sh-yrgrid">
                @foreach ($settingsYearly as $card)
                    <div class="uj-sh-yc {{ $card['act'] ? 'act' : '' }}" data-yearly-card="{{ $card['key'] }}">
                        <span class="k" x-text="$store.ui.lang==='en' ? @js($card['label'][0]) : @js($card['label'][1])">{{ $card['label'][0] }}</span>
                        <span class="t1" x-text="$store.ui.lang==='en' ? @js($card['title'][0]) : @js($card['title'][1])">{{ $card['title'][0] }}</span>
                        @if ($card['act'])<span class="st">{!! $warnIcon !!}<span x-text="$store.ui.lang==='en' ? 'Needs action' : 'Perlu tindakan'">Needs action</span></span>@endif
                        <span class="t2" x-text="$store.ui.lang==='en' ? @js($card['text'][0]) : @js($card['text'][1])">{{ $card['text'][0] }}</span>
                        <a href="{{ \App\Support\SettingsHome::url($card['row']) }}" @if (str_contains(\App\Support\SettingsHome::url($card['row']), '#')) data-full-nav @endif class="{{ $card['act'] ? 'uj-btn-primary' : 'uj-btn-ghost' }} uj-sh-btn" x-text="$store.ui.lang==='en' ? @js($card['button'][0]) : @js($card['button'][1])">{{ $card['button'][0] }}</a>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <div class="uj-sh-pairs">
        @foreach ($settingsGroups as $pair)
            @foreach ($pair as $group)
                <section class="uj-card uj-sh-grp" id="g-{{ $group['key'] }}" data-n="{{ count($group['rows']) }}" aria-labelledby="gh-{{ $group['key'] }}">
                    <div class="uj-sh-gh">
                        <h3 id="gh-{{ $group['key'] }}" x-text="$store.ui.lang==='en' ? @js($group['en']) : @js($group['ms'])">{{ $group['en'] }}</h3>
                        <span class="n">{{ count($group['rows']) }}</span>
                    </div>
                    @foreach ($group['rows'] as $row)
                        @php
                            $value = $settingsValues[$row['id']] ?? null;
                            $warn = (bool) ($value['warn'] ?? false);
                        @endphp
                        <a class="uj-sh-row" id="set-{{ $row['id'] }}" href="{{ $row['url'] }}" title="{{ parse_url($row['url'], PHP_URL_PATH) }}" data-row="{{ $row['id'] }}" @if (str_contains($row['url'], '#')) data-full-nav @endif data-k="{{ $row['search'] }} {{ mb_strtolower(($value['en'] ?? '').' '.($value['ms'] ?? '')) }}">
                            <div>
                                <div class="t1"><span x-text="$store.ui.lang==='en' ? @js($row['en']) : @js($row['ms'])">{{ $row['en'] }}</span>@if (! empty($row['yearly']))<span class="uj-sh-yearly" x-text="$store.ui.lang==='en' ? 'Yearly' : 'Tahunan'">Yearly</span>@endif</div>
                                <div class="t2" x-text="$store.ui.lang==='en' ? @js($row['den']) : @js($row['dms'])">{{ $row['den'] }}</div>
                            </div>
                            <span class="v {{ $warn ? 'warn' : '' }}" data-value>
                                @if ($value !== null)
                                    @if ($warn){!! $warnIcon !!}@endif
                                    <span>
                                        <span x-text="$store.ui.lang==='en' ? @js($value['en']) : @js($value['ms'])">{{ $value['en'] }}</span>
                                        @if (! empty($value['en2']))<small x-text="$store.ui.lang==='en' ? @js($value['en2']) : @js($value['ms2'])">{{ $value['en2'] }}</small>@endif
                                    </span>
                                @endif
                            </span>
                            <span class="go">{!! $chev !!}</span>
                        </a>
                    @endforeach
                    @if ($group['payNote'])
                        <div class="uj-sh-gnote" x-show="q.trim() === ''" x-text="$store.ui.lang==='en' ? 'EPF, SOCSO, EIS and PCB rates follow the official schedules. HR does not change them here.' : 'Kadar KWSP, PERKESO, SIP dan PCB mengikut jadual rasmi. HR tidak mengubahnya di sini.'">EPF, SOCSO, EIS and PCB rates follow the official schedules. HR does not change them here.</div>
                    @endif
                </section>
            @endforeach
        @endforeach
    </div>

    {{-- Search found nothing: say where a person's own data lives, offer words that work. --}}
    <div class="uj-card uj-sh-empty" x-show="q.trim() !== '' && found === 0" x-cloak data-no-result>
        <div class="uj-sh-nores">
            <b><span x-text="$store.ui.lang==='en' ? 'No setting matches' : 'Tiada tetapan yang sepadan'"></span> “<span x-text="q.trim()"></span>”</b>
            {{-- The salary hint only when the words are about one person's pay. --}}
            <p x-show="salary()" data-salary-hint
               x-text="$store.ui.lang==='en' ? 'Salary of one person is not a company setting. You find it on that person’s profile, tab Money. Try another word, or open all company settings.' : 'Gaji seorang staf bukan tetapan syarikat. Anda boleh melihatnya pada profil staf itu, tab Wang. Cuba perkataan lain atau buka semua tetapan syarikat.'"></p>
            <p x-show="! salary()" data-general-hint
               x-text="$store.ui.lang==='en' ? 'Try another word, or open all company settings.' : 'Cuba perkataan lain atau buka semua tetapan syarikat.'"></p>
            <div class="uj-sh-sug">
                <button type="button" class="uj-sh-chip" @click="ask($store.ui.lang==='en' ? 'leave' : 'cuti')" x-text="$store.ui.lang==='en' ? 'leave' : 'cuti'">leave</button>
                <button type="button" class="uj-sh-chip" @click="ask($store.ui.lang==='en' ? 'late' : 'lewat')" x-text="$store.ui.lang==='en' ? 'late' : 'lewat'">late</button>
                <button type="button" class="uj-sh-chip" @click="ask($store.ui.lang==='en' ? 'claim' : 'tuntutan')" x-text="$store.ui.lang==='en' ? 'claim' : 'tuntutan'">claim</button>
                <button type="button" class="uj-sh-chip" @click="ask($store.ui.lang==='en' ? 'payroll' : 'gaji')" x-text="$store.ui.lang==='en' ? 'payroll' : 'gaji'">payroll</button>
                <a href="{{ route('app.screen', 'settings') }}" class="uj-btn-ghost uj-sh-btn" x-text="$store.ui.lang==='en' ? 'Open all company settings' : 'Buka semua tetapan syarikat'">Open all company settings</a>
                <button type="button" class="uj-btn-ghost uj-sh-btn" @click="clear()" x-text="$store.ui.lang==='en' ? 'Clear search' : 'Kosongkan carian'">Clear search</button>
            </div>
        </div>
    </div>
</div>
