{{-- Wizard Results after Final Pay for several leavers (?step=results&runs=): every new draft, each linked to its own
     review. Finalising stays one draft at a time, on the review page. Server-rendered. --}}
@php
    $money = fn ($v) => 'RM '.number_format((float) $v, 2);
@endphp
<div style="max-width:860px;margin:0 auto;" data-final-results>
    @if (session('ok'))
        <div role="status" style="margin-bottom:16px;background:#eef9f1;border:1px solid var(--success);color:var(--success);font-size:12.5px;border-radius:8px;padding:9px 12px;">{{ session('ok') }}</div>
    @endif
    <div style="text-align:center;margin-bottom:18px;">
        <div style="font-size:18px;font-weight:600;color:var(--ink);" x-text="t(@js($runs->count().' draft final pay runs'), @js($runs->count().' draf run gaji akhir'))">{{ $runs->count() }} draft final pay runs</div>
        <div style="font-size:13px;color:var(--muted);" x-text="t('Review and finalise each one on its own.', 'Semak dan muktamadkan setiap satu secara berasingan.')">Review and finalise each one on its own.</div>
    </div>
    <ul class="pw-lv-list" style="max-height:none;border:1px solid var(--hairline);border-radius:10px;margin-bottom:16px;">
        @foreach ($runs as $run)
            @php $slip = $run->payslips->first(); @endphp
            <li>
                <div class="pw-lv-row" style="cursor:default;flex-wrap:wrap;align-items:center;">
                    <span class="pw-lv-who" style="flex:1 1 220px;">
                        <span class="pw-lv-name">{{ $run->employee?->name }}</span>
                        <span class="pw-lv-sub">{{ collect([$run->employee?->staff_id, $run->label])->filter()->implode(' · ') }}</span>
                    </span>
                    <span class="pw-lv-sub" style="flex:1 1 200px;min-width:0;display:flex;gap:4px 14px;flex-wrap:wrap;font-family:var(--font-mono);">
                        <span><span x-text="t('Net', 'Bersih')">Net</span> {{ $money($slip?->net_pay ?? 0) }}</span>
                        <span><span x-text="t('Pay date', 'Tarikh bayaran')">Pay date</span> {{ $run->payment_date?->format('j M Y') }}</span>
                    </span>
                    <a href="{{ route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $run->id]) }}" class="uj-btn-ghost" data-final-review-link style="height:34px;padding:0 16px;font-size:12.5px;display:inline-flex;align-items:center;text-decoration:none;white-space:nowrap;"
                       :aria-label="t('Review', 'Semak') + ' ' + @js($run->employee?->name)" x-text="t('Review', 'Semak')">Review</a>
                </div>
            </li>
        @endforeach
    </ul>
    <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
        <a href="{{ route('app.screen', ['screen' => 'payroll-process', 'tab' => 'monthly']) }}" class="uj-btn-ghost" style="height:38px;padding:0 22px;font-size:13px;display:inline-flex;align-items:center;text-decoration:none;" x-text="t('Process another', 'Proses lagi')">Process another</a>
    </div>
</div>
