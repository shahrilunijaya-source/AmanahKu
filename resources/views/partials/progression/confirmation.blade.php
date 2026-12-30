@php
    $records = app(\App\Services\EmploymentRecordService::class);
    $oldRecord = $selected->resigned_at ? null : $records->oldConfirmationRecord($selected);
    $hasUndo = ($selected->confirmed_at || $oldRecord) && in_array($selected->status, ['active', 'probation', 'on_leave'], true) && ! $selected->resigned_at;
@endphp
@if ($hasUndo)
    @php
        $date = ($selected->confirmed_at ?? \Carbon\CarbonImmutable::parse($oldRecord->effective_on))->format('d/m/Y');
        $payChanged = $records->confirmationChangedPay($selected);
        $onProbation = $selected->status === 'probation';
        $row = 'display:flex;justify-content:space-between;gap:12px;font-size:13px;padding:8px 0;border-bottom:1px solid var(--hairline);';
    @endphp
    {{-- One card: the date on record and the way to take it back. The reason is asked in the dialog. --}}
    <div x-data="{ open: false, sending: false }" x-init="$watch('open', v => v || $nextTick(() => $refs.opener.focus()))" data-undo-card style="display:flex;flex-wrap:wrap;align-items:center;gap:12px 20px;padding:16px 18px;border-radius:10px;margin-bottom:2px;{{ $onProbation ? 'background:var(--amber-tint);border:1px solid var(--amber-line);' : 'background:#fff;border:1px solid var(--hairline);' }}">
        <div style="flex:999 1 280px;min-width:0;">
            <div style="font-size:11.5px;color:var(--muted);">{!! $oldRecord ? $L('Old confirmation record', 'Rekod pengesahan lama') : $L('Confirmation date on record', 'Tarikh pengesahan direkodkan') !!}</div>
            <div style="font-size:19px;font-weight:600;color:var(--ink);margin:2px 0 3px;">{{ $date }}</div>
            <div style="font-size:12.5px;color:{{ $onProbation ? 'var(--amber-ink)' : 'var(--muted)' }};">{!! $oldRecord ? $L('Still on probation. The Timeline still shows this as Confirmed. Take it back if it was a mistake.', 'Masih dalam percubaan. Garis Masa masih menunjukkan ini sebagai Disahkan. Batalkan jika tersilap.') : ($onProbation ? $L('Still on probation. Remove this date if it was a mistake.', 'Masih dalam percubaan. Buang tarikh ini jika tersilap.') : $L('Confirmed by mistake? You can undo it.', 'Tersilap sahkan? Pengesahan boleh dibatalkan.')) !!}</div>
            @if ($errors->has('undo'))<div role="alert" style="background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12px;border-radius:8px;padding:8px 11px;margin-top:8px;">{{ $errors->first('undo') }}</div>@endif
        </div>
        <button type="button" x-ref="opener" @click="open = true" data-undo-open style="flex:1 0 auto;max-width:100%;height:40px;font-size:13px;font-weight:600;padding:0 22px;background:#fff;color:var(--red);border:1px solid var(--red);border-radius:8px;cursor:pointer;">{!! $L('Undo confirmation', 'Batalkan pengesahan') !!}</button>

        <template x-teleport="body">
        <div x-show="open" x-cloak class="uj-dialog-overlay" role="dialog" aria-modal="true" aria-labelledby="uj-undo-title" data-undo-dialog
             @keydown.escape.window="open = false"
             x-effect="if (open) requestAnimationFrame(() => requestAnimationFrame(() => $refs.reason.focus()))"
             style="position:fixed;inset:0;z-index:250;padding:20px;background:rgba(31,30,26,.55);backdrop-filter:blur(2px);">
            <form method="post" action="{{ route('progression.undo-confirmation', $selected) }}" @click.outside="open = false" @submit="sending ? $event.preventDefault() : (sending = true)"
                  style="width:100%;max-width:440px;margin:auto;padding:24px;background:#fff;border-radius:16px;box-shadow:0 24px 70px rgba(31,30,26,.30);display:flex;flex-direction:column;gap:12px;">
                @csrf
                <h2 id="uj-undo-title" style="font-size:16px;font-weight:600;color:var(--ink);margin:0;">{!! $L('Undo this confirmation?', 'Batalkan pengesahan ini?') !!}</h2>
                <div>
                    @if ($selected->status === 'active')
                        <div data-undo-status style="{{ $row }}"><span style="color:var(--muted);">Status</span><span style="color:var(--ink);font-weight:500;">{!! $L('Active', 'Aktif') !!} → {!! $L('Probation', 'Percubaan') !!}</span></div>
                    @endif
                    <div style="{{ $row }}"><span style="color:var(--muted);">{!! $oldRecord ? $L('Old confirmation record', 'Rekod pengesahan lama') : $L('Confirmation date', 'Tarikh pengesahan') !!}</span><span style="color:var(--ink);font-weight:500;">{{ $date }} → {!! $oldRecord ? $L('Taken back', 'Dibatalkan') : $L('Removed', 'Dibuang') !!}</span></div>
                    @if ($payChanged)
                        <div data-undo-pay style="{{ $row }}"><span style="color:var(--muted);">{!! $L('Pay', 'Gaji') !!}</span><span style="color:var(--ink);font-weight:500;">{!! $L('Not changed', 'Tidak diubah') !!}</span></div>
                    @endif
                </div>
                <p style="font-size:12.5px;color:var(--muted);margin:0;">{!! $L('History is kept.', 'Sejarah disimpan.') !!}</p>
                <div><label for="uj-undo-reason" style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;">{!! $L('Reason (optional)', 'Sebab (pilihan)') !!}</label><textarea id="uj-undo-reason" x-ref="reason" name="remark" rows="2" maxlength="2000" style="{{ $fs }}height:auto;padding:8px 11px;">{{ old('remark') }}</textarea></div>
                <div style="display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;margin-top:4px;">
                    <button type="button" @click="open = false" class="uj-btn-ghost" style="height:38px;padding:0 16px;font-size:13px;">{!! $L('Go back', 'Kembali') !!}</button>
                    <button type="submit" class="uj-btn-primary" :disabled="sending" data-undo-submit style="height:38px;padding:0 16px;font-size:13px;">{!! $L('Undo confirmation', 'Batalkan pengesahan') !!}</button>
                </div>
            </form>
        </div>
        </template>
    </div>
@endif
@if ($selected->status !== 'probation')
    @unless ($hasUndo)
    <p style="font-size:12.5px;color:var(--muted);margin:0;">{!! $L('Only staff on probation can be confirmed.', 'Hanya pekerja dalam percubaan boleh disahkan.') !!}{{ $selected->confirmed_at ? ' · '.$selected->confirmed_at->format('d/m/Y') : '' }}</p>
    @endunless
@else
<form method="post" action="{{ route('progression.confirm', $selected) }}" style="display:flex;flex-direction:column;gap:16px;">
    @csrf
    @if ($hasUndo)<div style="font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:0.6px;">{!! $L('Confirm this person', 'Sahkan pekerja') !!}</div>@endif
    @if ($errors->any())<div style="background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12px;border-radius:8px;padding:8px 11px;">{{ $errors->first() }}</div>@endif
    <div style="max-width:320px;"><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;">{!! $L('Date Confirmed', 'Tarikh Disahkan') !!} *</label><input type="date" name="confirmed_on" required value="{{ old('confirmed_on', now()->toDateString()) }}" style="{{ $fs }}" /></div>
    @include('partials.progression.current-vs-new')
    <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;">{!! $L('Remark', 'Catatan') !!}</label><textarea name="remark" rows="2" maxlength="2000" style="{{ $fs }}height:auto;padding:8px 11px;">{{ old('remark') }}</textarea></div>
    <button type="submit" class="uj-btn-primary" style="height:40px;font-size:13px;align-self:flex-start;padding:0 24px;">{!! $L('Confirm', 'Sahkan') !!}</button>
</form>
@endif
@include('partials.progression.history', ['type' => ['confirmed', 'unconfirmed']])
