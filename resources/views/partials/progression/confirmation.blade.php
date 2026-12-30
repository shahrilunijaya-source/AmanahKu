@if ($selected->confirmed_at && in_array($selected->status, ['active', 'probation', 'on_leave'], true) && ! $selected->resigned_at)
    @php
        $date = $selected->confirmed_at->format('d/m/Y');
        $payChanged = app(\App\Services\EmploymentRecordService::class)->confirmationChangedPay($selected);
        $toProbation = $selected->status === 'active';
        $ask = [
            'en' => ['title' => 'Undo this confirmation?', 'ok' => 'Undo confirmation', 'body' => ($toProbation ? 'Status goes back to Probation. ' : '').'The confirmation date '.$date.' is removed. The history is kept and the Confirmed record is shown as taken back.'.($payChanged ? ' Pay is not changed.' : '')],
            'ms' => ['title' => 'Batalkan pengesahan ini?', 'ok' => 'Batalkan pengesahan', 'body' => ($toProbation ? 'Status kembali kepada Percubaan. ' : '').'Tarikh pengesahan '.$date.' dibuang. Sejarah disimpan dan rekod Disahkan ditunjukkan sebagai dibatalkan.'.($payChanged ? ' Gaji tidak diubah.' : '')],
        ];
    @endphp
    <form method="post" action="{{ route('progression.undo-confirmation', $selected) }}" onsubmit="const ms = Alpine.store('ui').lang === 'ms'; ujAsk(this, @js($ask)[ms ? 'ms' : 'en']); Alpine.store('ask').cancel = ms ? 'Kembali' : 'Go back'; return false;" style="display:flex;flex-direction:column;gap:10px;max-width:760px;margin-bottom:20px;">
        @csrf
        @if ($selected->status === 'probation')<p style="font-size:12.5px;color:var(--body);margin:0;">{!! $L('On probation, but a confirmation date is still recorded', 'Dalam percubaan, tetapi tarikh pengesahan masih direkodkan') !!}: {{ $date }}</p>@endif
        @if ($errors->has('undo'))<div style="background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12px;border-radius:8px;padding:8px 11px;">{{ $errors->first('undo') }}</div>@endif
        <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;">{!! $L('Reason (optional)', 'Sebab (pilihan)') !!}</label><textarea name="remark" rows="2" maxlength="2000" style="{{ $fs }}height:auto;padding:8px 11px;">{{ old('remark') }}</textarea></div>
        @if ($payChanged)<p style="font-size:12px;color:var(--muted);margin:0;">{!! $L('Pay is not changed: the basic salary set in that confirmation stays.', 'Gaji tidak diubah: gaji pokok yang ditetapkan dalam pengesahan itu kekal.') !!}</p>@endif
        <button type="submit" style="height:40px;font-size:13px;font-weight:600;align-self:flex-start;padding:0 24px;background:#fff;color:var(--red);border:1px solid var(--red);border-radius:8px;cursor:pointer;">{!! $L('Undo confirmation', 'Batalkan pengesahan') !!}</button>
    </form>
@endif
@if ($selected->status !== 'probation')
    <p style="font-size:12.5px;color:var(--muted);margin:0;">{!! $L('Only staff on probation can be confirmed.', 'Hanya pekerja dalam percubaan boleh disahkan.') !!}{{ $selected->confirmed_at ? ' · '.$selected->confirmed_at->format('d/m/Y') : '' }}</p>
@else
<form method="post" action="{{ route('progression.confirm', $selected) }}" style="display:flex;flex-direction:column;gap:16px;">
    @csrf
    @if ($errors->any())<div style="background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12px;border-radius:8px;padding:8px 11px;">{{ $errors->first() }}</div>@endif
    <div style="max-width:320px;"><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;">{!! $L('Date Confirmed', 'Tarikh Disahkan') !!} *</label><input type="date" name="confirmed_on" required value="{{ old('confirmed_on', now()->toDateString()) }}" style="{{ $fs }}" /></div>
    @include('partials.progression.current-vs-new')
    <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;">{!! $L('Remark', 'Catatan') !!}</label><textarea name="remark" rows="2" maxlength="2000" style="{{ $fs }}height:auto;padding:8px 11px;">{{ old('remark') }}</textarea></div>
    <button type="submit" class="uj-btn-primary" style="height:40px;font-size:13px;align-self:flex-start;padding:0 24px;">{!! $L('Confirm', 'Sahkan') !!}</button>
</form>
@endif
@include('partials.progression.history', ['type' => ['confirmed', 'unconfirmed']])
