@extends('layouts.app')

@section('screen')
{{-- Claims Settings: the cut-off day, the medical cap and the mileage rates, on one page with
     one Save. Management and HR only (AppController); saved by ClaimController::updateSettings. --}}
@php
    $cs = $claimSettings;
    $old = fn (string $key) => old(str_replace('.', '_', $key), $cs[$key]['value']);
    $rm = fn ($v) => number_format((float) $v, 2, '.', '');
    $field = fn (string $key) => str_replace('.', '_', $key);
@endphp

<style>
    .ucs-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:14px; }
    .ucs-row { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
    .ucs-label { display:block; font-size:12.5px; font-weight:500; color:var(--ink); margin-bottom:5px; }
    .ucs-help { font-size:12.5px; color:var(--muted); margin:6px 0 0; line-height:1.5; }
    .ucs-err { display:block; font-size:12px; color:var(--error); margin-top:5px; }
    .ucs-lock { font-size:11px; font-weight:600; color:var(--muted); background:var(--canvas); border:1px solid var(--hairline); padding:2px 9px; border-radius:9999px; }
    .ucs-note { font-size:12.5px; line-height:1.5; border-radius:10px; padding:10px 12px; margin-top:10px; }
    .ucs-note.ex { background:var(--canvas); color:var(--ink); }
    .ucs-note.warn { background:color-mix(in srgb, var(--amber) 12%, transparent); color:var(--ink); }
    .ucs-input { width:140px; height:38px; padding:0 12px; border:1px solid var(--hairline); border-radius:8px; background:var(--surface, #fff); color:var(--ink); font-family:var(--font-mono); font-size:13px; }
    .ucs-input[readonly] { background:var(--canvas); color:var(--muted); cursor:not-allowed; }
    @media (max-width: 760px) { .ucs-grid { grid-template-columns:1fr; } .ucs-input { width:100%; } }
</style>

<form method="post" action="{{ route('claims.settings.update') }}" x-data="{
        cutoff: @js((int) $old('claims.cutoff_day')),
        savedCutoff: @js((int) $cs['claims.cutoff_day']['value']),
        {{-- A plain example in real dates: the last day in this month's payroll, and the first day in next month's. --}}
        example() {
            const lang = $store.ui.lang === 'en' ? 'en-GB' : 'ms-MY';
            const d = Math.min(28, Math.max(1, parseInt(this.cutoff) || 1));
            const now = new Date();
            const last = new Date(now.getFullYear(), now.getMonth(), d);
            const next = new Date(now.getFullYear(), now.getMonth(), d + 1);
            const day = (x) => x.toLocaleDateString(lang, { day: 'numeric', month: 'short', year: 'numeric' });
            const month = (x) => x.toLocaleDateString(lang, { month: 'long', year: 'numeric' });
            const nextMonth = new Date(now.getFullYear(), now.getMonth() + 1, 1);
            return $store.ui.lang === 'en'
                ? 'A claim sent by 11:59pm on ' + day(last) + ' goes into the ' + month(last) + ' payroll. One sent on ' + day(next) + ' goes into the ' + month(nextMonth) + ' payroll.'
                : 'Tuntutan yang dihantar sebelum 11:59 malam ' + day(last) + ' masuk gaji ' + month(last) + '. Yang dihantar pada ' + day(next) + ' masuk gaji ' + month(nextMonth) + '.';
        },
    }">
    @csrf

    <div class="ucs-grid">
        {{-- Cut-off day --}}
        <div class="uj-card" style="padding:18px 20px;">
            <div class="ucs-row" style="justify-content:space-between;">
                <h3 style="font-size:13.5px;color:var(--ink);font-weight:600;margin:0;" x-text="$store.ui.lang==='en' ? 'Cut-off day' : 'Hari tutup tuntutan'">Cut-off day</h3>
                @if ($cs['claims.cutoff_day']['locked'])<span class="ucs-lock" x-text="$store.ui.lang==='en' ? 'Locked by platform' : 'Dikunci oleh platform'">Locked by platform</span>@endif
            </div>
            <label for="ucs-cutoff" class="ucs-label" style="margin-top:12px;" x-text="$store.ui.lang==='en' ? 'Day of the month (1 to 28)' : 'Hari dalam bulan (1 hingga 28)'">Day of the month (1 to 28)</label>
            <input id="ucs-cutoff" name="{{ $field('claims.cutoff_day') }}" type="number" inputmode="numeric" class="uj-field ucs-input" required
                   min="{{ $cs['claims.cutoff_day']['min'] }}" max="{{ $cs['claims.cutoff_day']['max'] }}" step="1"
                   x-model="cutoff" value="{{ $old('claims.cutoff_day') }}" @readonly($cs['claims.cutoff_day']['locked'])>
            @error($field('claims.cutoff_day'))<span class="ucs-err">{{ $message }}</span>@enderror
            <div class="ucs-note ex" x-text="example()"></div>
            <div class="ucs-note warn" x-show="parseInt(cutoff) !== savedCutoff" x-cloak
                 x-text="$store.ui.lang==='en' ? 'Claims still waiting for approval follow the new day, not the day they were sent under.' : 'Tuntutan yang masih menunggu kelulusan ikut hari baharu, bukan hari semasa ia dihantar.'"></div>
            <p class="ucs-help" x-show="parseInt(cutoff) === savedCutoff"
               x-text="$store.ui.lang==='en' ? 'If you change it, claims still waiting for approval follow the new day.' : 'Jika diubah, tuntutan yang masih menunggu kelulusan ikut hari baharu.'">If you change it, claims still waiting for approval follow the new day.</p>
        </div>

        {{-- Medical cap --}}
        <div class="uj-card" style="padding:18px 20px;">
            <div class="ucs-row" style="justify-content:space-between;">
                <h3 style="font-size:13.5px;color:var(--ink);font-weight:600;margin:0;" x-text="$store.ui.lang==='en' ? 'Medical cap per year' : 'Had perubatan setahun'">Medical cap per year</h3>
                @if ($cs['claims.medical_cap']['locked'])<span class="ucs-lock" x-text="$store.ui.lang==='en' ? 'Locked by platform' : 'Dikunci oleh platform'">Locked by platform</span>@endif
            </div>
            <label for="ucs-medical" class="ucs-label" style="margin-top:12px;">RM</label>
            <input id="ucs-medical" name="{{ $field('claims.medical_cap') }}" type="number" inputmode="decimal" class="uj-field ucs-input" required
                   min="{{ $cs['claims.medical_cap']['min'] }}" max="{{ $cs['claims.medical_cap']['max'] }}" step="0.01"
                   value="{{ $rm($old('claims.medical_cap')) }}" @readonly($cs['claims.medical_cap']['locked'])>
            @error($field('claims.medical_cap'))<span class="ucs-err">{{ $message }}</span>@enderror
            <p class="ucs-help" x-text="$store.ui.lang==='en' ? 'The most one person can be paid back for medical claims in a calendar year.' : 'Jumlah paling tinggi seorang boleh dibayar balik untuk tuntutan perubatan dalam satu tahun kalendar.'">The most one person can be paid back for medical claims in a calendar year.</p>

            <label for="ucs-medical-last" class="ucs-label" style="margin-top:14px;">
                <span x-text="$store.ui.lang==='en' ? 'Last receipt date for medical claims' : 'Tarikh akhir resit perubatan'">Last receipt date for medical claims</span>
                @if ($cs['claims.medical_last_date']['locked'])<span class="ucs-lock" x-text="$store.ui.lang==='en' ? 'Locked' : 'Dikunci'">Locked</span>@endif
            </label>
            <input id="ucs-medical-last" name="{{ $field('claims.medical_last_date') }}" type="date" class="uj-field ucs-input" style="width:180px;"
                   value="{{ $old('claims.medical_last_date') }}" @readonly($cs['claims.medical_last_date']['locked'])>
            @error($field('claims.medical_last_date'))<span class="ucs-err">{{ $message }}</span>@enderror
            <p class="ucs-help" x-text="$store.ui.lang==='en' ? 'Leave empty for no end. From the next day staff use the medical panel, and medical claims are not accepted here. Goes by the receipt date: a receipt dated up to this day can still be sent later.' : 'Biarkan kosong jika tiada tarikh akhir. Mulai hari berikutnya staf guna panel perubatan, dan tuntutan perubatan tidak diterima di sini. Ikut tarikh resit: resit bertarikh sehingga hari ini masih boleh dihantar kemudian.'">Leave empty for no end. From the next day staff use the medical panel, and medical claims are not accepted here. Goes by the receipt date: a receipt dated up to this day can still be sent later.</p>
        </div>

        {{-- Mileage rates --}}
        <div class="uj-card" style="padding:18px 20px;grid-column:1 / -1;">
            <h3 style="font-size:13.5px;color:var(--ink);font-weight:600;margin:0;" x-text="$store.ui.lang==='en' ? 'Mileage rate per km' : 'Kadar mileage setiap km'">Mileage rate per km</h3>
            <div class="ucs-row" style="margin-top:12px;gap:24px;align-items:flex-start;">
                @foreach (['car' => ['Car', 'Kereta'], 'motorcycle' => ['Motorcycle', 'Motosikal']] as $vehicle => [$en, $ms])
                    @php($key = \App\Models\Claim::MILEAGE_RATE_SETTINGS[$vehicle])
                    <div>
                        <label for="ucs-{{ $vehicle }}" class="ucs-label">
                            <span x-text="$store.ui.lang==='en' ? @js($en.' (RM)') : @js($ms.' (RM)')">{{ $en }} (RM)</span>
                            @if ($cs[$key]['locked'])<span class="ucs-lock" x-text="$store.ui.lang==='en' ? 'Locked' : 'Dikunci'">Locked</span>@endif
                        </label>
                        <input id="ucs-{{ $vehicle }}" name="{{ $field($key) }}" type="number" inputmode="decimal" class="uj-field ucs-input" required
                               min="{{ $cs[$key]['min'] }}" max="{{ $cs[$key]['max'] }}" step="0.01"
                               value="{{ $rm($old($key)) }}" @readonly($cs[$key]['locked'])>
                        @error($field($key))<span class="ucs-err">{{ $message }}</span>@enderror
                    </div>
                @endforeach
            </div>
            <p class="ucs-help" x-text="$store.ui.lang==='en' ? 'Between RM 0.05 and RM 5.00. A new rate applies only to claims sent after you save. Claims already sent keep the amount and rate they were sent with.' : 'Antara RM 0.05 dan RM 5.00. Kadar baharu hanya untuk tuntutan yang dihantar selepas disimpan. Tuntutan yang sudah dihantar kekal dengan jumlah dan kadar asalnya.'">Between RM 0.05 and RM 5.00. A new rate applies only to claims sent after you save. Claims already sent keep the amount and rate they were sent with.</p>
        </div>
    </div>

    <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <button type="submit" class="uj-btn-primary" style="height:40px;padding:0 20px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Save' : 'Simpan'">Save</span></button>
    </div>
</form>
@endsection
