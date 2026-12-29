@php
    // A message given on purpose (abort(422, '…')) is the whole answer: show it. abort(422) alone has none.
    $ms = app()->isLocale('ms');
    $reason = isset($exception) ? trim((string) $exception->getMessage()) : '';
    $back = url()->previous() !== url()->current() ? url()->previous() : url('/');
@endphp
<!DOCTYPE html>
<html lang="{{ $ms ? 'ms' : 'en' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $ms ? 'Tidak dapat diteruskan' : 'Could not go ahead' }} · Amanahku</title>
    {{-- Self-hosted Poppins + JetBrains Mono. Vite emits the @font-face rules as a
         non-entry chunk, so @vite never links them: without this line every page
         silently falls back to the system UI font. See the `fonts` block in
         vite.config.js and public/build/fonts-manifest.json. --}}
    {{ Vite::fonts() }}
    @vite(['resources/css/app.css', 'resources/js/app.js'])
@include('partials.pwa-head')
</head>
<body>
<div style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:var(--canvas);padding:24px;">
    <div style="max-width:480px;width:100%;background:#fff;border:1px solid var(--hairline,#e6e6ec);border-radius:16px;padding:36px;text-align:center;">
        <div style="width:54px;height:54px;border-radius:14px;background:#fff7e6;color:var(--amber,#b45309);display:flex;align-items:center;justify-content:center;margin:0 auto 18px;">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        </div>
        <h1 style="font-weight:500;font-size:22px;color:var(--ink);margin:0 0 10px;letter-spacing:-0.3px;">{{ $ms ? 'Tidak dapat diteruskan' : 'Could not go ahead' }}</h1>
        @if ($reason !== '')
            <p style="font-size:14px;color:var(--ink);line-height:1.6;margin:0 0 10px;">{{ $reason }}</p>
            <p style="font-size:13px;color:var(--muted);line-height:1.6;margin:0 0 22px;">{{ $ms ? 'Tiada apa-apa ditukar.' : 'Nothing was changed.' }}</p>
        @else
            <p style="font-size:14px;color:var(--muted);line-height:1.6;margin:0 0 22px;">{{ $ms ? 'Tindakan ini tidak boleh dibuat sekarang. Tiada apa-apa ditukar. Kembali dan muat semula halaman.' : 'This action cannot be done right now. Nothing was changed. Go back and reload the page.' }}</p>
        @endif

        <a href="{{ $back }}" style="display:inline-block;text-decoration:none;padding:11px 18px;border-radius:10px;font-size:13.5px;font-weight:600;color:#fff;background:var(--red);">{{ $ms ? 'Kembali' : 'Go back' }}</a>
    </div>
</div>
</body>
</html>
