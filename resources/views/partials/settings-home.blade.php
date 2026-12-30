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
<div id="uj-sh-root" data-settings-home>
    <div class="uj-card">
        <div class="uj-sh-top">
            <div class="uj-sh-meta">
                <span>
                    <b>{{ $settingsCount }}</b>
                    <span x-text="$store.ui.lang==='en' ? @js('settings in '.$settingsGroupCount.' groups') : @js('tetapan dalam '.$settingsGroupCount.' kumpulan')">settings in {{ $settingsGroupCount }} groups</span>
                    @if ($setupCompletedAt)
                        · <span x-text="$store.ui.lang==='en' ? @js('Setup finished on '.$setupCompletedAt->format('j M Y')) : @js('Persediaan selesai pada '.$setupCompletedAt->locale('ms')->translatedFormat('j M Y'))">Setup finished on {{ $setupCompletedAt->format('j M Y') }}</span>
                    @endif
                </span>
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
             person must act (next year's holidays missing from 1 October). --}}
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
                        <a href="{{ \App\Support\SettingsHome::url($card['row']) }}" class="{{ $card['act'] ? 'uj-btn-primary' : 'uj-btn-ghost' }} uj-sh-btn" x-text="$store.ui.lang==='en' ? @js($card['button'][0]) : @js($card['button'][1])">{{ $card['button'][0] }}</a>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <div class="uj-sh-pairs">
        @foreach ($settingsGroups as $pair)
            @foreach ($pair as $group)
                <section class="uj-card uj-sh-grp" id="g-{{ $group['key'] }}" aria-labelledby="gh-{{ $group['key'] }}">
                    <div class="uj-sh-gh">
                        <h3 id="gh-{{ $group['key'] }}" x-text="$store.ui.lang==='en' ? @js($group['en']) : @js($group['ms'])">{{ $group['en'] }}</h3>
                        <span class="n">{{ count($group['rows']) }}</span>
                    </div>
                    @foreach ($group['rows'] as $row)
                        @php
                            $value = $settingsValues[$row['id']] ?? null;
                            $warn = (bool) ($value['warn'] ?? false);
                        @endphp
                        <a class="uj-sh-row" id="set-{{ $row['id'] }}" href="{{ $row['url'] }}" title="{{ parse_url($row['url'], PHP_URL_PATH) }}" data-row="{{ $row['id'] }}" data-k="{{ $row['search'] }} {{ mb_strtolower(($value['en'] ?? '').' '.($value['ms'] ?? '')) }}">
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
                        <div class="uj-sh-gnote" x-text="$store.ui.lang==='en' ? 'EPF, SOCSO, EIS and PCB rates follow the official schedules. HR does not change them here.' : 'Kadar KWSP, PERKESO, SIP dan PCB mengikut jadual rasmi. HR tidak mengubahnya di sini.'">EPF, SOCSO, EIS and PCB rates follow the official schedules. HR does not change them here.</div>
                    @endif
                </section>
            @endforeach
        @endforeach
    </div>
</div>
