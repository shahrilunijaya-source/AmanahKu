{{-- The way back to Settings on a screen opened from a Settings row (?from_settings=<row>):
     "‹ Settings · group" above the page title. HR and management only, as Settings is. --}}
@php
    $settingsRow = \App\Support\SettingsHome::row(request()->query(\App\Support\SettingsHome::FROM));
@endphp
@if (($screen ?? null) === 'setup' && ($setupMode ?? null) === 'guide')
    {{-- The setup guide opened again from Settings: one way back. --}}
    <a href="{{ route('app.screen', 'setup') }}" class="uj-set-back" data-settings-back>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
        <span x-text="$store.ui.lang==='en' ? 'Back to Settings' : 'Kembali ke Tetapan'">Back to Settings</span>
    </a>
@endif
{{-- The role comes from the request, not $role: a screen's own loop variable can shadow it. --}}
@if ($settingsRow && in_array(\App\Support\Permissions::effectiveRole((string) request()->attributes->get('tenantRole', 'employee')), ['hr', 'management'], true))
    @php
        [$settingsGroupEn, $settingsGroupMs] = \App\Support\SettingsHome::GROUPS[$settingsRow['group']];
    @endphp
    {{-- data-full-nav: the in-app navigation fetches the page and drops the #set-<row> spot. --}}
    <a href="{{ \App\Support\SettingsHome::homeUrl($settingsRow['id']) }}" class="uj-set-back" data-settings-back data-full-nav>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
        <span x-text="$store.ui.lang==='en' ? @js('Settings · '.$settingsGroupEn) : @js('Tetapan · '.$settingsGroupMs)">Settings · {{ $settingsGroupEn }}</span>
    </a>
@endif
@if ($settingsRow || (($screen ?? null) === 'setup' && ($setupMode ?? null) === 'guide'))
    <style>
        .uj-set-back{display:inline-flex;align-items:center;gap:6px;min-height:32px;margin-bottom:4px;font-size:12.5px;color:var(--muted);text-decoration:none;border-radius:6px}
        .uj-set-back:hover{color:var(--ink)}
        .uj-set-back:focus-visible{outline:2px solid var(--ink);outline-offset:2px}
        .uj-set-back svg{width:14px;height:14px;fill:none;stroke:currentColor;stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round}
        @media (max-width:760px){.uj-set-back{min-height:44px}}
        /* The spot a row links to (#sign-in-security, #payroll-controls, #payroll-journal,
           #special-days): clear of the header, one short highlight, then it settles. */
        :target{scroll-margin-top:84px;animation:uj-set-flash 1.8s ease-out 1}
        @keyframes uj-set-flash{0%,35%{box-shadow:0 0 0 2px var(--ink);background-color:color-mix(in srgb,var(--amber) 10%,#fff)}100%{box-shadow:0 0 0 2px transparent}}
        @media (prefers-reduced-motion:reduce){:target{animation:none;box-shadow:0 0 0 2px var(--ink)}}
    </style>
@endif
