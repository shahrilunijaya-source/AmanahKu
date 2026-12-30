{{-- Step 1 "Lihat": what one pull would take, per person (PayrollController::pullPreview; absent days read-only
     from the same candidates as the Review list, which is where HR decides them). Money is changed only at its source
     (Ubah opens it in a new tab); the note per person (not for absent days) goes with the run as pull_remarks. Same .wd drawer
     as the ticket drawer. Inside payrollWizard. --}}
@php
    $previewTitles = [
        'fixed' => ['Monthly Allowance/Deduction', 'Elaun/Potongan Bulanan'],
        'overtime' => ['Monthly Overtime Allowance', 'Elaun Kerja Lebih Masa Bulanan'],
        'claims' => ['Claim Data', 'Data Tuntutan'],
        'unpaid' => ['Unpaid Leave', 'Cuti Tanpa Gaji'],
        'absent' => ['Days without clock in as unpaid', 'Hari tanpa clock in sebagai tanpa gaji'],
    ];
@endphp
<template x-teleport="body">
    <div x-show="pvOpen" x-cloak @keydown.escape.window="pvOpen && pvClose()">
        <div class="wd-scrim" :data-open="pvOpen ? '' : null" @click="pvClose()"></div>
        <aside class="wd" :data-open="pvOpen ? '' : null" role="dialog" aria-modal="true" aria-labelledby="pv-title" style="width:760px;max-width:100vw;">
            <div class="wd-head">
                <div style="min-width:0;">
                    <h2 id="pv-title" style="margin:0;font-size:16px;font-weight:600;color:var(--ink);"
                        x-text="pvOpen && t(...({{ Js::from($previewTitles) }})[pvOpen])"></h2>
                    <div style="font-size:12px;color:var(--muted);margin-top:2px;" x-text="pvPeriod()"></div>
                </div>
                <button type="button" class="pw-pillbtn" style="margin-left:auto;" @click="loadPreview(true)" :disabled="pvLoading()" x-text="t('Refresh', 'Muat semula')">Refresh</button>
                <button type="button" class="wd-ico" x-ref="pvClose" @click="pvClose()" :aria-label="t('Close', 'Tutup')">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="wd-body">
                <div class="pw-row" style="margin-bottom:12px;">
                    <div class="pw-summary" style="padding:8px 14px;min-width:120px;"><div style="font-size:15px;font-weight:600;color:var(--red);font-family:var(--font-mono);" x-text="pvAll().length"></div><div style="font-size:12px;color:var(--muted);" x-text="t('staff', 'staf')">staff</div></div>
                    <div class="pw-summary" style="padding:8px 14px;min-width:120px;"><div style="font-size:15px;font-weight:600;color:var(--red);font-family:var(--font-mono);" x-text="pvOpen && pvFmt(pvTotal(), pvUnit(pvOpen))"></div><div style="font-size:12px;color:var(--muted);" x-text="t('total', 'jumlah')">total</div></div>
                </div>
                <div x-show="pvOpen === 'absent'" class="pw-out" style="font-size:12.5px;padding:10px 14px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
                    <span x-text="t('A list to look at only. Nothing is cut here: decide each day in the Review step, where Late, Short hours, No clock-out and With remark sit in tabs beside it.', 'Senarai untuk dilihat sahaja. Tiada potongan di sini: putuskan setiap hari dalam langkah Semak, di mana Lewat, Kurang jam, Tiada clock-out dan Ada catatan ada dalam tab di sebelahnya.')"></span>
                    <button type="button" class="uj-btn-primary" style="height:32px;padding:0 14px;font-size:12.5px;white-space:nowrap;" @click="pvToAbsent()" x-text="t('Go to the Review list', 'Pergi ke senarai Semak')">Go to the Review list</button>
                </div>
                <div x-show="pvOpen !== 'absent'" style="font-size:12.5px;color:var(--muted);margin-bottom:10px;" x-text="t('Change a figure at its source (Edit opens it in a new tab), then Refresh. A note is for HR only and is never on the payslip.', 'Ubah angka di sumbernya (Ubah dibuka dalam tab baharu), kemudian Muat semula. Catatan untuk HR sahaja dan tidak dicetak pada slip gaji.')"></div>

                <input type="search" x-model="pvQ" :placeholder="t('Search...', 'Cari...')" :aria-label="t('Search staff', 'Cari staf')" class="pw-input uj-field" style="height:36px;font-size:13px;margin-bottom:8px;" />
                <div x-show="pvLoading()" role="status" style="font-size:12.5px;color:var(--muted);padding:14px 0;" x-text="t('Loading...', 'Memuatkan...')"></div>
                <div x-show="! pvLoading() && pvError()" role="alert" style="font-size:12.5px;color:var(--error);padding:14px 0;" x-text="t('Could not load the preview. Try Refresh.', 'Pratonton tidak dapat dimuatkan. Cuba Muat semula.')"></div>
                <div x-show="! pvLoading() && ! pvError() && ! pvAll().length" style="font-size:12.5px;color:var(--muted);text-align:center;padding:24px 0;" x-text="t('No data for ' + pvPeriod(), 'Tiada data untuk ' + pvPeriod())"></div>

                <div x-show="! pvError()">
                    <template x-if="pvOpen === 'absent'">
                        <div>
                            <template x-for="p in pvRows()" :key="'pa' + p.id">
                                <div style="padding:10px 2px 8px;border-top:1px solid var(--hairline-soft);">
                                    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;">
                                        <div style="min-width:0;">
                                            <div style="font-weight:500;color:var(--ink);font-size:13px;" x-text="p.name"></div>
                                            <div style="font-size:11.5px;color:var(--muted);" x-text="[p.staff_id, p.department].filter(Boolean).join(' · ')"></div>
                                            <span x-show="p.no_clock" class="uj-stamp" data-tone="amber" style="margin-top:4px;" x-text="t('No clock in at all this month', 'Tiada clock in langsung bulan ini')"></span>
                                        </div>
                                        <span style="font-family:var(--font-mono);font-weight:600;font-size:12.5px;color:var(--ink);flex-shrink:0;" x-text="pvFmt(p.days.length, 'days')"></span>
                                    </div>
                                    <div style="font-size:12px;color:var(--muted);margin-top:6px;line-height:1.6;">
                                        <template x-for="(d, i) in p.days" :key="d.date"><span><span x-text="(i ? ', ' : '') + absentDay(d.date)"></span><span x-show="d.pending" style="color:var(--amber);" x-text="' (' + t('leave not decided yet', 'cuti belum diputuskan') + ')'"></span></span></template>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </template>
                    <template x-if="pvOpen && pvOpen !== 'absent'">
                        <div>
                            <template x-for="p in pvRows()" :key="'pv' + p.id">
                                <div style="padding:10px 2px;border-top:1px solid var(--hairline-soft);">
                                    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;">
                                        <div style="min-width:0;">
                                            <div style="font-weight:500;color:var(--ink);font-size:13px;" x-text="p.name"></div>
                                            {{-- Final Pay for several leavers: each person is read for their own last month. --}}
                                            <div style="font-size:11.5px;color:var(--muted);" x-text="[p.staff_id, p.department, p.period ? monthName(p.period) : null].filter(Boolean).join(' · ')"></div>
                                        </div>
                                        <div style="display:flex;align-items:center;gap:12px;flex-shrink:0;">
                                            <span style="font-family:var(--font-mono);font-weight:600;font-size:12.5px;color:var(--ink);" x-text="pvFmt(pvSum(p), pvUnit(pvOpen))"></span>
                                            <a class="pw-fixlink" :href="p.edit_url" target="_blank" rel="noopener" :aria-label="t('Edit', 'Ubah') + ' ' + p.name" x-text="t('Edit', 'Ubah')"></a>
                                        </div>
                                    </div>
                                    <table class="pw-table" style="margin-top:4px;">
                                        <tbody>
                                            <template x-for="i in p.items" :key="i.id">
                                                <tr>
                                                    <td style="width:90px;color:var(--muted);padding:5px 10px 5px 0;border-top:0;" x-text="pvDate(i.date)"></td>
                                                    <td style="padding:5px 10px 5px 0;border-top:0;word-break:break-word;" x-text="i.label"></td>
                                                    <td style="text-align:right;font-family:var(--font-mono);padding:5px 0;border-top:0;white-space:nowrap;" x-text="pvFmt(i.qty, i.unit)"></td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                    <input type="text" maxlength="200" x-model="remarksBy[pvOpen][p.id]" :placeholder="t('Note for HR (optional)', 'Catatan untuk HR (pilihan)')" :aria-label="t('Note for', 'Catatan untuk') + ' ' + p.name" class="pw-input uj-field" style="height:32px;font-size:12.5px;margin-top:4px;">
                                </div>
                            </template>
                        </div>
                    </template>
                </div>
            </div>
        </aside>
    </div>
</template>
