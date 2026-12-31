@extends('layouts.app')

{{-- An Approvals page opened by someone who is not an approver for it (a typed address: the
     menu row is simply not shown to them). Still refused with a 403 (AppController::screen),
     with words and a calm way out. --}}
@section('screen')
<div class="uj-card" data-approvals-denied>
    <div style="padding:32px 20px;">
        <b style="display:block;font-size:16px;color:var(--ink);margin-bottom:6px;" x-text="$store.ui.lang==='en' ? 'You do not have access to this page' : 'Anda tiada akses ke halaman ini'">You do not have access to this page</b>
        <p style="margin:0;font-size:13px;color:var(--muted);line-height:1.55;" x-text="$store.ui.lang==='en' ? 'Approvals are for people who verify or approve requests.' : 'Kelulusan untuk orang yang mengesahkan atau meluluskan permohonan.'">Approvals are for people who verify or approve requests.</p>
        <div style="margin-top:16px;">
            <a href="{{ route('app.screen', 'dash') }}" class="uj-btn-ghost" style="height:40px;padding:0 16px;font-size:13px;display:inline-flex;align-items:center;text-decoration:none;" x-text="$store.ui.lang==='en' ? 'Back to Dashboard' : 'Kembali ke Papan Pemuka'">Back to Dashboard</a>
        </div>
    </div>
</div>
@endsection
