{{-- HR's Correct / Cancel for one approved claim, inside its folded detail (Approvals settled
     rows and the All claims ledger), so the row itself never shifts. HR only, never on their
     own claim. A claim in a finalised or paid payroll shows the way out instead of buttons.
     ClaimCorrectionController checks all of it again. Anyone else who opens an approved claim
     sees one quiet line saying who can change it (item 1304: only HR, rights unchanged).

     Params: $c (Claim). Shared: $hrCorrects, $hrRole, $claimPayroll, $claimOverrides. --}}
@php
    $ownClaim = request()->attributes->get('employee')?->id === $c->employee_id;
    $mayAct = ($hrCorrects ?? false) && in_array($c->status, ['approved', 'paid'], true) && ! $ownClaim;
    $whoMay = match (true) {
        $mayAct || $c->status !== 'approved' => null,
        ! ($hrRole ?? false) => ['Only HR can correct or cancel this claim.', 'Hanya HR boleh betulkan atau batalkan tuntutan ini.'],
        $ownClaim => ['Another HR person must change your own claim.', 'HR lain perlu mengubah tuntutan anda sendiri.'],
        default => ['You need access to all staff to change this claim.', 'Anda perlu akses kepada semua staf untuk mengubah tuntutan ini.'],
    };
    if ($mayAct) {
        $hrRun = (($claimPayroll ?? [])[$c->id] ?? [])['run'] ?? null;
        $runMs = $hrRun ? (($m = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $hrRun->period))->format('F Y') === $hrRun->label ? $m->locale('ms')->translatedFormat('F Y') : $hrRun->label) : null;
        $wayOut = match (true) {
            $hrRun?->paid_at !== null || ($c->status === 'paid' && $hrRun === null) => $hrRun
                ? ['Paid in the '.$hrRun->label.' payroll. It cannot be changed here.', 'Dibayar dalam gaji '.$runMs.'. Ia tidak boleh diubah di sini.']
                : ['Already paid. It cannot be changed here.', 'Sudah dibayar. Ia tidak boleh diubah di sini.'],
            $hrRun !== null && ! $hrRun->isEditable() => ['In the finalised '.$hrRun->label.' payroll. Unlock '.$hrRun->label.' in Payroll > Payment first, then correct it here.', 'Dalam gaji '.$runMs.' yang sudah dimuktamadkan. Buka kunci gaji itu di Gaji > Bayaran dahulu, kemudian betulkan di sini.'],
            default => null,
        };
        $effect = $hrRun
            ? ['cancel' => ['Comes off the '.$hrRun->label.' payroll (draft); that payslip is recalculated.', 'Keluar daripada gaji '.$runMs.' (draf); slip gaji itu dikira semula.'],
               'correct' => ['The '.$hrRun->label.' payroll (draft) is recalculated with the new amount.', 'Gaji '.$runMs.' (draf) dikira semula dengan jumlah baharu.']]
            : ['cancel' => ['Not in a payroll yet.', 'Belum masuk gaji.'], 'correct' => ['Not in a payroll yet.', 'Belum masuk gaji.']];
        $override = ($claimOverrides ?? [])[$c->id] ?? null;
    }
@endphp
@if ($mayAct)
    <div class="uj-hrc" data-hr-correct="{{ $c->id }}" x-data="{ mode: 'cancel', ask(m) { this.mode = m; this.$refs.dlg.showModal() } }">
        @if ($wayOut)
            <p class="uj-hrc-out" data-hr-wayout x-text="$store.ui.lang==='en' ? @js($wayOut[0]) : @js($wayOut[1])">{{ $wayOut[0] }}</p>
        @else
            <div class="uj-hrc-acts">
                @if ($c->type !== 'mileage')
                    <button type="button" class="uj-btn-ghost uj-ap-btn" data-hr-action="correct" @click="ask('correct')"><span x-text="$store.ui.lang==='en' ? 'Correct' : 'Betulkan'">Correct</span></button>
                @endif
                <button type="button" class="uj-btn-ghost uj-ap-btn" data-hr-action="cancel" @click="ask('cancel')"><span x-text="$store.ui.lang==='en' ? 'Cancel claim' : 'Batalkan'">Cancel claim</span></button>
            </div>
            <dialog x-ref="dlg" class="uj-hrc-dlg" aria-labelledby="hrc-t-{{ $c->id }}">
                <form method="post" :action="mode === 'correct' ? @js(route('claims.hr.correct', $c)) : @js(route('claims.hr.cancel', $c))">
                    @csrf
                    <h2 id="hrc-t-{{ $c->id }}" x-text="mode === 'correct' ? ($store.ui.lang==='en' ? 'Correct this claim' : 'Betulkan tuntutan ini') : ($store.ui.lang==='en' ? 'Cancel this claim' : 'Batalkan tuntutan ini')">Cancel this claim</h2>
                    <p class="uj-hrc-now">{{ $c->employee?->display_name }} · {{ $c->title }}<br>
                        <span x-text="$store.ui.lang==='en' ? 'Now' : 'Sekarang'">Now</span>: <b>RM {{ number_format((float) $c->amount, 2) }}</b> · {{ $c->date->format('d/m/Y') }}</p>
                    <template x-if="mode === 'correct'">
                        <div class="uj-hrc-grid">
                            <label><span x-text="$store.ui.lang==='en' ? 'New amount (RM)' : 'Jumlah baharu (RM)'">New amount (RM)</span>
                                <input type="number" name="amount" step="0.01" min="0.01" max="{{ number_format((float) $c->amount, 2, '.', '') }}" value="{{ number_format((float) $c->amount, 2, '.', '') }}" required class="uj-lv-in" aria-describedby="hrc-amt-{{ $c->id }}">
                                <small id="hrc-amt-{{ $c->id }}" class="uj-hrc-hint" x-text="$store.ui.lang==='en' ? 'Can only go down' : 'Boleh dikurangkan sahaja'">Can only go down</small></label>
                            <label><span x-text="$store.ui.lang==='en' ? 'Receipt date' : 'Tarikh resit'">Receipt date</span>
                                <input type="date" name="date" value="{{ $c->date->toDateString() }}" required class="uj-lv-in"></label>
                        </div>
                    </template>
                    <label class="uj-hrc-reason"><span x-text="$store.ui.lang==='en' ? 'Reason (the claimant sees it)' : 'Sebab (dilihat oleh penuntut)'">Reason (the claimant sees it)</span>
                        <textarea name="hr_reason" rows="2" maxlength="500" required class="uj-lv-in"></textarea></label>
                    <p class="uj-hrc-eff" data-hr-effect x-text="mode === 'correct' ? ($store.ui.lang==='en' ? @js($effect['correct'][0]) : @js($effect['correct'][1])) : ($store.ui.lang==='en' ? @js($effect['cancel'][0]) : @js($effect['cancel'][1]))">{{ $effect['cancel'][0] }}</p>
                    @if ($override !== null && $override == 0.0)
                        <p class="uj-hrc-eff" data-hr-override-zero x-text="$store.ui.lang==='en' ? 'HR set claims on that payslip to RM 0.00; it stays at 0.' : 'HR tetapkan tuntutan pada slip gaji itu RM 0.00; ia kekal 0.'"></p>
                    @elseif ($override !== null)
                        <p class="uj-hrc-eff" data-hr-override x-text="$store.ui.lang==='en' ? @js('The claims figure HR typed on that payslip (RM '.number_format($override, 2).') is cleared.') : @js('Angka tuntutan yang HR taip pada slip gaji itu (RM '.number_format($override, 2).') dikosongkan.')"></p>
                    @endif
                    <div class="uj-hrc-btns">
                        <button type="button" class="uj-btn-ghost" @click="$refs.dlg.close()"><span x-text="$store.ui.lang==='en' ? 'Back' : 'Kembali'">Back</span></button>
                        <button type="submit" class="uj-btn-primary" @click="$el.form.checkValidity() && $nextTick(() => $el.disabled = true)"><span x-text="mode === 'correct' ? ($store.ui.lang==='en' ? 'Save correction' : 'Simpan pembetulan') : ($store.ui.lang==='en' ? 'Cancel claim' : 'Batalkan tuntutan')">Cancel claim</span></button>
                    </div>
                </form>
            </dialog>
        @endif
    </div>
@elseif ($whoMay)
    <div class="uj-hrc" data-hr-who-may><p class="uj-hrc-out" x-text="$store.ui.lang==='en' ? @js($whoMay[0]) : @js($whoMay[1])">{{ $whoMay[0] }}</p></div>
@endif
@if ($mayAct || $whoMay)
    @once
        <style>
            .uj-hrc { margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--hairline-soft); }
            .uj-hrc-acts { display: flex; gap: 8px; flex-wrap: wrap; }
            .uj-hrc-out { margin: 0; font-size: 12.5px; color: var(--muted); line-height: 1.45; }
            .uj-hrc-dlg { margin: auto; width: calc(100% - 40px); max-width: 440px; padding: 22px; border: 0; border-radius: 16px; box-shadow: 0 24px 70px rgba(31,30,26,.30); }
            .uj-hrc-dlg::backdrop { background: rgba(31,30,26,.55); backdrop-filter: blur(2px); }
            .uj-hrc-dlg form { display: flex; flex-direction: column; gap: 12px; margin: 0; }
            .uj-hrc-dlg h2 { font-size: 16px; font-weight: 600; color: var(--ink); margin: 0; }
            .uj-hrc-dlg label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted); }
            .uj-hrc-now { margin: 0; font-size: 13px; color: var(--ink); line-height: 1.5; }
            .uj-hrc-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; align-items: start; }
            .uj-hrc-hint { font-size: 11.5px; color: var(--muted); line-height: 1.35; }
            .uj-hrc-eff { margin: 0; font-size: 12.5px; color: var(--info); line-height: 1.45; }
            .uj-hrc-btns { display: flex; justify-content: flex-end; gap: 8px; margin-top: 4px; }
            .uj-hrc-btns button { height: 38px; padding: 0 18px; font-size: 13px; }
            @media (max-width: 480px) { .uj-hrc-grid { grid-template-columns: 1fr; } }
        </style>
    @endonce
@endif
