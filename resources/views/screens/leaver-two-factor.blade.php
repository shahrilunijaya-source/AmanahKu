@extends('layouts.wizard')

{{-- A leaver whose workspace requires two-factor sets it up here (LeaverPayslipController::twoFactor):
     the enrolment steps only, on the same plain page as their payslips. --}}
@section('screen')
<div x-data>
<div style="margin-bottom:20px;">
    <h1 style="font-size:23px;font-weight:600;color:var(--ink);margin:0 0 6px;">@include('partials.t', ['en' => 'Two-factor sign-in', 'ms' => 'Log masuk dua faktor'])</h1>
    <p style="font-size:13.5px;color:var(--muted);margin:0;">@include('partials.t', [
        'en' => $currentTenant->name.' requires a 6-digit code from an app on your phone at sign-in. Set it up once to open your payslips.',
        'ms' => $currentTenant->name.' mewajibkan kod 6 digit dari app pada telefon anda semasa log masuk. Sediakan sekali untuk membuka slip gaji anda.',
    ])</p>
</div>

<div class="uj-card" style="padding:20px 22px;">
    @if (! $enabled)
        <p style="font-size:13.5px;color:var(--ink);margin:0 0 16px;">@include('partials.t', [
            'en' => 'You need an authenticator app, such as Google Authenticator, 1Password or Authy. It takes about a minute.',
            'ms' => 'Anda perlukan authenticator app, seperti Google Authenticator, 1Password atau Authy. Ia mengambil masa kira-kira seminit.',
        ])</p>
        <form method="post" action="{{ route('two-factor.enable') }}">@csrf
            <button type="submit" class="uj-btn-primary" style="padding:10px 20px;">@include('partials.t', ['en' => 'Set up two-factor', 'ms' => 'Sediakan dua faktor'])</button>
        </form>
    @elseif (! $confirmed)
        <div x-data="{ qr: '', secret: '', async init() {
                this.qr = (await (await fetch('{{ route('two-factor.qr-code') }}', { headers: { Accept: 'application/json' } })).json()).svg;
                this.secret = (await (await fetch('{{ route('two-factor.secret-key') }}', { headers: { Accept: 'application/json' } })).json()).secretKey;
            } }" style="display:flex;flex-wrap:wrap;gap:20px;align-items:flex-start;">
            <div x-html="qr" aria-label="QR code" style="width:180px;height:180px;background:#fff;"></div>
            <form method="post" action="{{ route('two-factor.confirm') }}" style="flex:1;min-width:240px;">@csrf
                <p style="font-size:13.5px;color:var(--ink);margin:0 0 6px;">@include('partials.t', ['en' => '1. Scan the code with your authenticator app, or type this setup key:', 'ms' => '1. Imbas kod dengan authenticator app anda, atau taip kunci persediaan ini:'])</p>
                <code x-text="secret" style="display:block;font-size:13px;margin:0 0 14px;word-break:break-all;"></code>
                <label for="tfa-code" style="display:block;font-size:13.5px;color:var(--ink);margin:0 0 6px;">@include('partials.t', ['en' => '2. Enter the 6-digit code the app shows now.', 'ms' => '2. Masukkan kod 6 digit yang dipaparkan app sekarang.'])</label>
                <input id="tfa-code" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="000000" required class="uj-field" style="width:100%;max-width:220px;padding:9px 12px;border:1px solid var(--hairline);border-radius:8px;font-size:15px;letter-spacing:3px;">
                @if ($errors->confirmTwoFactorAuthentication->has('code'))
                    <p style="font-size:12.5px;color:var(--red);margin:6px 0 0;">{{ $errors->confirmTwoFactorAuthentication->first('code') }}</p>
                @endif
                <div style="margin-top:16px;">
                    <button type="submit" class="uj-btn-primary" style="padding:10px 20px;">@include('partials.t', ['en' => 'Confirm and turn on', 'ms' => 'Sahkan dan hidupkan'])</button>
                </div>
            </form>
        </div>
    @else
        <p style="font-size:13.5px;color:var(--ink);margin:0 0 10px;">@include('partials.t', [
            'en' => 'Two-factor is on. Keep these recovery codes somewhere safe: each one lets you in once if you lose your phone.',
            'ms' => 'Dua faktor sudah hidup. Simpan kod pemulihan ini di tempat selamat: setiap satu membenarkan anda masuk sekali jika telefon anda hilang.',
        ])</p>
        <div x-data="{ codes: [], async init() { this.codes = await (await fetch('{{ route('two-factor.recovery-codes') }}', { headers: { Accept: 'application/json' } })).json(); } }"
             style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:6px;font-family:var(--font-mono, monospace);font-size:13px;margin:0 0 18px;">
            <template x-for="code in codes" :key="code"><span x-text="code"></span></template>
        </div>
        <a href="{{ $continueTo }}" class="uj-btn-primary" style="display:inline-block;padding:10px 20px;text-decoration:none;">@include('partials.t', ['en' => 'Continue to your payslips', 'ms' => 'Teruskan ke slip gaji anda'])</a>
    @endif
</div>
</div>
@endsection
