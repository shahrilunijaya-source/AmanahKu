@extends('layouts.app')

{{-- /app/setup. Setup finished: Settings (partials/settings-home). Not finished: the guided
     steps, with a switch to All settings. "Open setup guide" on Settings shows the steps
     again as a reference (mode guide). SetupController::mode() picks the mode. --}}
@php
    $setupDomains ??= [];
    $firstOpen = collect($setupDomains)->firstWhere('complete', false)['key'] ?? ($setupDomains[0]['key'] ?? '');
    $guide = $setupMode === 'guide';
    $criticalLeft = collect($setupBlocking ?? []);
    $chevRight = '<svg class="uj-sh-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>';
    $checkIcon = '<svg class="uj-sh-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12l5 5 9-10"/></svg>';
    $infoIcon = '<svg class="uj-sh-ico" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8v.01"/></svg>';
@endphp

@section('screen')
@if ($setupMode === 'settings')
    @include('partials.settings-home')
@else
@include('partials.settings-home-css')
@include('partials.guide', [
    'key' => 'setup',
    'en'  => [
        'title' => 'Company Setup',
        'body'  => 'Get your workspace ready, grouped by area. Steps tied to data tick automatically as you configure each part; the rest you confirm yourself. Staff stay locked out until the launch-critical steps (marked "Required to launch") are done.',
    ],
    'ms'  => [
        'title' => 'Persediaan Syarikat',
        'body'  => 'Sediakan ruang kerja anda mengikut bidang. Langkah berkaitan data ditanda automatik apabila anda konfigur setiap bahagian; selebihnya anda sahkan sendiri. Staf kekal terkunci sehingga langkah kritikal (bertanda "Wajib untuk lancar") selesai.',
    ],
])

{{-- Top card: progress counted as the guide dock counts it (steps done of all steps). --}}
<div class="uj-card" data-setup-head>
    <div class="uj-sh-prog">
        @unless ($guide)
            <nav class="uj-sh-seg" :aria-label="$store.ui.lang==='en' ? 'Setup or all settings' : 'Persediaan atau semua tetapan'">
                <a href="{{ route('app.screen', 'setup') }}" aria-current="page" data-on x-text="$store.ui.lang==='en' ? 'Setup steps' : 'Langkah persediaan'">Setup steps</a>
                <a href="{{ route('app.screen', ['screen' => 'setup', 'view' => 'settings']) }}" x-text="$store.ui.lang==='en' ? 'All settings' : 'Semua tetapan'">All settings</a>
            </nav>
        @endunless
        <div class="uj-sh-progtxt">
            @php
                $criticalDoneCount = ($setupCriticalTotal ?? 6) - $criticalLeft->count();
                // The guide again: say when setup was finished and that optional steps may still be open,
                // so "finished" never clashes with steps that read "Not done".
                // Companies stamped finished by the 30 Sep 2026 migration may still have a required
                // step open, so required and optional are counted apart.
                $finishedOn = $setupCompletedAt ? \Illuminate\Support\Carbon::parse($setupCompletedAt) : null;
                $requiredOpen = $criticalLeft->count();
                $optionalOpen = $setupTotal - $setupDone - $requiredOpen;
                $openEn = collect([
                    $optionalOpen > 0 ? $optionalOpen.' optional '.($optionalOpen === 1 ? 'step' : 'steps') : null,
                    $requiredOpen > 0 ? $requiredOpen.' required '.($requiredOpen === 1 ? 'step' : 'steps') : null,
                ])->filter()->implode(' and ');
                $openMs = collect([
                    $optionalOpen > 0 ? $optionalOpen.' langkah pilihan' : null,
                    $requiredOpen > 0 ? $requiredOpen.' langkah wajib' : null,
                ])->filter()->implode(' dan ');
                $progEn = $setupDone.' of '.$setupTotal.' steps done · '.($guide
                    ? ($finishedOn ? 'setup finished on '.$finishedOn->format('j M Y') : 'setup finished').($openEn !== '' ? ', '.$openEn.' still open' : '')
                    : $criticalDoneCount.' of '.$setupCriticalTotal.' required to launch');
                $progMs = $setupDone.' daripada '.$setupTotal.' langkah siap · '.($guide
                    ? ($finishedOn ? 'persediaan selesai pada '.$finishedOn->locale('ms')->translatedFormat('j M Y') : 'persediaan selesai').($openMs !== '' ? ', '.$openMs.' masih terbuka' : '')
                    : $criticalDoneCount.' daripada '.$setupCriticalTotal.' wajib untuk lancar');
            @endphp
            <div class="l" x-text="$store.ui.lang==='en' ? @js($progEn) : @js($progMs)">{{ $progEn }}</div>
            <div class="uj-sh-bar" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $setupTotal }}" aria-valuenow="{{ $setupDone }}"><i style="width:{{ $setupPct }}%"></i></div>
        </div>
        @if (! $guide && $setupCriticalDone)
            <form method="post" action="{{ route('setup.finish') }}">
                @csrf
                <button type="submit" class="uj-btn-primary uj-sh-btn" style="height:40px;padding:0 16px;font-size:13px;" data-finish x-text="$store.ui.lang==='en' ? 'Finish setup' : 'Selesai persediaan'">Finish setup</button>
            </form>
        @endif
    </div>
    <div style="padding:0 20px 16px;">
        <div class="uj-sh-note">
            {!! $infoIcon !!}
            @if ($guide)
                <div x-text="$store.ui.lang==='en' ? 'This is the setup guide again. Steps marked Not done are still open: do them any time, and tick optional ones with Mark done. Settings stays as it is. Every Set up or Edit opens the same screen as in Settings.' : 'Ini panduan persediaan semula. Langkah bertanda Belum siap masih terbuka: buat bila-bila masa, dan tandakan langkah pilihan dengan Tanda siap. Tetapan kekal seperti biasa. Setiap Sedia atau Sunting membuka skrin yang sama seperti dalam Tetapan.'">This is the setup guide again.</div>
            @else
                <div x-html="$store.ui.lang==='en' ? @js('<b>When this page changes:</b> after the 6 required steps are done and you press <b>Finish setup</b>, this page becomes <b>Settings</b>. Optional steps can be done later: the guide opens again from Settings. Until then, <b>All settings</b> is always one click away.') : @js('<b>Bila halaman ini berubah:</b> selepas 6 langkah wajib siap dan anda tekan <b>Selesai persediaan</b>, halaman ini menjadi <b>Tetapan</b>. Langkah pilihan boleh disiapkan kemudian: panduan dibuka semula dari Tetapan. Sebelum itu, <b>Semua tetapan</b> sentiasa satu klik sahaja.')"><b>When this page changes:</b> after the 6 required steps are done and you press <b>Finish setup</b>, this page becomes <b>Settings</b>.</div>
            @endif
        </div>
    </div>
</div>

{{-- Areas (accordion). The first area with something left opens by default. --}}
<div x-data="{ open: @js($firstOpen) }">
    @foreach ($setupDomains as $domain)
        <section class="uj-card uj-sh-dom">
            <button type="button" class="uj-sh-dh" @click="open = (open === @js($domain['key']) ? '' : @js($domain['key']))" :aria-expanded="open === @js($domain['key']) ? 'true' : 'false'">
                <span class="chev" :class="open === @js($domain['key']) ? 'on' : ''">{!! $chevRight !!}</span>
                <h3 x-text="$store.ui.lang==='en' ? @js($domain['label']) : @js($domain['label_ms'])">{{ $domain['label'] }}</h3>
                <span class="n">{{ $domain['done'] }} / {{ $domain['total'] }}</span>
            </button>
            <div x-show="open === @js($domain['key'])" x-cloak>
                @foreach ($domain['rows'] as $step)
                    @php
                        // Settings-backed steps share one screen; pass ?section= so the inline
                        // frame shows only that step's card. Everything else embeds its own screen.
                        $sectionMap = ['modules' => 'features', 'profile' => 'profile', 'branches' => 'branches', 'departments' => 'departments', 'staff_levels' => 'staff-levels', 'employment_types' => 'employment-types', 'greetings' => 'greetings', 'eggs' => 'eggs', 'reactions' => 'reactions'];
                        $stepQ = array_merge($step['query'] ?? [], ['embed' => 1]);
                        if (isset($sectionMap[$step['key']])) {
                            $stepQ['section'] = $sectionMap[$step['key']];
                        }
                        // The review step IS this page: no frame to embed.
                        $embedUrl = $step['screen'] !== 'setup'
                            ? route('app.screen', array_merge(['screen' => $step['screen']], $stepQ))
                            : null;
                    @endphp
                    <div class="uj-sh-step" x-data="{ o: false, ld: false }" data-step="{{ $step['key'] }}">
                        <div>
                            <div class="t1" x-text="$store.ui.lang==='en' ? @js($step['label']) : @js($step['label_ms'])">{{ $step['label'] }}</div>
                            <div class="t2" x-text="$store.ui.lang==='en' ? @js($step['desc']) : @js($step['desc_ms'])">{{ $step['desc'] }}</div>
                        </div>
                        <div class="acts">
                            @if ($step['done'])
                                <span class="uj-sh-st done">{!! $checkIcon !!}<span x-text="$store.ui.lang==='en' ? 'Done' : 'Siap'">Done</span></span>
                            @else
                                <span class="uj-sh-st" x-text="$store.ui.lang==='en' ? 'Not done' : 'Belum siap'">Not done</span>
                                @if ($step['critical'])<span class="uj-sh-st req" x-text="$store.ui.lang==='en' ? 'Required to launch' : 'Wajib untuk lancar'">Required to launch</span>@endif
                            @endif
                            @if ($embedUrl)
                                {{-- Opens the real screen (embed mode) in a centred modal; the page stays put. --}}
                                <button type="button" @click="o = true; ld = true" class="uj-btn-ghost uj-sh-btn"
                                        x-text="$store.ui.lang==='en' ? @js($step['done'] ? 'Edit' : 'Set up') : @js($step['done'] ? 'Sunting' : 'Sedia')">{{ $step['done'] ? 'Edit' : 'Set up' }}</button>
                            @endif
                            {{-- The reopened guide keeps Mark done / Undo for the optional steps (same server rule). --}}
                            @unless ($step['auto'] || ($guide && $step['critical']))
                                <form method="post" action="{{ route('setup.step') }}" style="margin:0;">
                                    @csrf
                                    <input type="hidden" name="step" value="{{ $step['key'] }}">
                                    <button type="submit" class="uj-btn-ghost uj-sh-btn"
                                            x-text="$store.ui.lang==='en' ? @js($step['done'] ? 'Undo' : 'Mark done') : @js($step['done'] ? 'Buat asal' : 'Tanda siap')">{{ $step['done'] ? 'Undo' : 'Mark done' }}</button>
                                </form>
                            @endunless
                        </div>
                        @if ($embedUrl)
                            {{-- Centred modal, teleported to body so it escapes the page scroll
                                 container. Fixed height; the frame scrolls inside. --}}
                            <template x-teleport="body">
                                <div x-show="o" x-cloak @keydown.escape.window="o = false" @click.self="o = false"
                                     style="position:fixed;inset:0;z-index:70;display:flex;padding:24px;background:rgba(20,18,16,.55);overflow-y:auto;">
                                    <div role="dialog" aria-modal="true" style="width:100%;max-width:1000px;margin:auto;height:84vh;background:#fff;border-radius:16px;box-shadow:0 24px 60px rgba(0,0,0,.28);display:flex;flex-direction:column;overflow:hidden;">
                                        <div style="display:flex;align-items:center;gap:10px;padding:14px 20px;border-bottom:1px solid var(--hairline);flex-shrink:0;">
                                            <span style="font-size:14.5px;font-weight:600;color:var(--ink);" x-text="$store.ui.lang==='en' ? @js($step['label']) : @js($step['label_ms'])">{{ $step['label'] }}</span>
                                            @if ($step['critical'] && ! $step['done'])<span class="uj-sh-st req" x-text="$store.ui.lang==='en' ? 'Required to launch' : 'Wajib untuk lancar'">Required to launch</span>@endif
                                            <button type="button" @click="o = false" :aria-label="$store.ui.lang==='en' ? 'Close' : 'Tutup'" style="margin-left:auto;width:44px;height:44px;border-radius:8px;display:flex;align-items:center;justify-content:center;color:var(--muted);background:var(--canvas);font-size:15px;">✕</button>
                                        </div>
                                        <div style="flex:1;min-height:0;background:var(--canvas);">
                                            <template x-if="ld">
                                                <iframe src="{{ $embedUrl }}" data-embed style="width:100%;height:100%;border:0;display:block;"></iframe>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </template>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endforeach
</div>

@unless ($guide)
    {{-- Finish: allowed once the 6 required steps are done (Adri, 30 Dec 2026). --}}
    <div class="uj-card uj-sh-dom" data-finish-card>
        <div class="uj-sh-fin">
            @if ($setupCriticalDone)
                <span x-text="$store.ui.lang==='en' ? 'All 6 required steps are done. You can finish setup now. Optional steps can wait: the guide opens again from Settings.' : 'Semua 6 langkah wajib sudah siap. Anda boleh selesaikan persediaan sekarang. Langkah pilihan boleh menunggu: panduan dibuka semula dari Tetapan.'">All 6 required steps are done. You can finish setup now.</span>
                <form method="post" action="{{ route('setup.finish') }}" style="margin:0;">
                    @csrf
                    <button type="submit" class="uj-btn-primary uj-sh-btn" style="height:40px;padding:0 16px;font-size:13px;" x-text="$store.ui.lang==='en' ? 'Finish setup' : 'Selesai persediaan'">Finish setup</button>
                </form>
            @else
                @php
                    $leftEn = $criticalLeft->count().' required '.($criticalLeft->count() === 1 ? 'step' : 'steps').' left: '.$criticalLeft->pluck('label')->implode(', ').'. Finish setup works when the 6 required steps are done.';
                    $leftMs = $criticalLeft->count().' langkah wajib lagi: '.$criticalLeft->pluck('label_ms')->implode(', ').'. Selesai persediaan berfungsi apabila 6 langkah wajib siap.';
                @endphp
                <span x-text="$store.ui.lang==='en' ? @js($leftEn) : @js($leftMs)">{{ $leftEn }}</span>
                <button type="button" class="uj-btn-primary uj-sh-btn" style="height:40px;padding:0 16px;font-size:13px;" disabled aria-disabled="true" x-text="$store.ui.lang==='en' ? 'Finish setup' : 'Selesai persediaan'">Finish setup</button>
            @endif
        </div>
    </div>
@endunless
@endif
@endsection
