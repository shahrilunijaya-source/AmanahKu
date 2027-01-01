@extends('layouts.app')

{{-- An Approvals page opened by someone who is not an approver for it (a typed address: the
     menu row is simply not shown to them). Still refused with a 403 (AppController::screen),
     with words and a calm way out. --}}
@section('screen')
<div data-approvals-denied class="uj-card" style="width:100%;text-align:center;padding:48px 24px;">
    <div aria-hidden="true" style="width:48px;height:48px;border-radius:50%;background:var(--red-tint);color:var(--red);display:flex;align-items:center;justify-content:center;margin:0 auto 14px;">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="11" width="14" height="9" rx="2"></rect><path d="M8 11V8a4 4 0 0 1 8 0v3"></path></svg>
    </div>
    <p style="color:var(--muted);margin:0 0 18px;" x-text="$store.ui.lang==='en' ? 'This page is for people who verify or approve requests.' : 'Halaman ini untuk orang yang mengesahkan atau meluluskan permohonan.'">This page is for people who verify or approve requests.</p>
    <a href="{{ route('app.screen', 'dash') }}" class="uj-btn-ghost" style="height:40px;padding:0 16px;font-size:13px;display:inline-flex;align-items:center;text-decoration:none;" x-text="$store.ui.lang==='en' ? 'Back to Dashboard' : 'Kembali ke Papan Pemuka'">Back to Dashboard</a>
</div>
@endsection
