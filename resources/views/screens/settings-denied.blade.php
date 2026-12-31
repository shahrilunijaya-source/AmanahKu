@extends('layouts.app')

{{-- Settings opened by someone outside HR and management: the request is still refused
     (403, AppController::screen), with words and a way out. --}}
@section('screen')
@include('partials.settings-home-css')
<div class="uj-card" data-settings-denied>
    <div style="padding:32px 20px;">
        <b style="display:block;font-size:16px;color:var(--ink);margin-bottom:6px;" x-text="$store.ui.lang==='en' ? 'You do not have permission to open Settings' : 'Anda tiada kebenaran membuka Tetapan'">You do not have permission to open Settings</b>
        <p style="margin:0;font-size:13px;color:var(--muted);line-height:1.55;" x-text="$store.ui.lang==='en' ? 'Company settings can only be opened by HR and management. If you need access, ask HR to give you permission.' : 'Tetapan syarikat hanya boleh dibuka oleh HR dan pengurusan. Jika anda perlu akses, minta HR memberi kebenaran.'">Company settings can only be opened by HR and management. If you need access, ask HR to give you permission.</p>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:16px;">
            <a href="{{ route('app.screen', 'dash') }}" class="uj-btn-ghost uj-sh-btn" style="height:40px;padding:0 16px;font-size:13px;" x-text="$store.ui.lang==='en' ? 'Back to Dashboard' : 'Kembali ke Papan Pemuka'">Back to Dashboard</a>
            <a href="{{ route('app.screen', 'directory') }}" class="uj-btn-ghost uj-sh-btn" style="height:40px;padding:0 16px;font-size:13px;" x-text="$store.ui.lang==='en' ? 'Contact HR' : 'Hubungi HR'">Contact HR</a>
        </div>
    </div>
</div>
@endsection
