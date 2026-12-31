@extends('layouts.app')

{{-- An Approvals page opened by someone who is not an approver for it (a typed address: the
     menu row is simply not shown to them). Still refused with a 403 (AppController::screen),
     with words and a calm way out. --}}
@section('screen')
<div data-approvals-denied>
    <a href="{{ route('app.screen', 'dash') }}" class="uj-btn-ghost" style="height:40px;padding:0 16px;font-size:13px;display:inline-flex;align-items:center;text-decoration:none;" x-text="$store.ui.lang==='en' ? 'Back to Dashboard' : 'Kembali ke Papan Pemuka'">Back to Dashboard</a>
</div>
@endsection
