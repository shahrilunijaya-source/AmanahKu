{{-- Wizard Review step (step 3 internally), Selected Employees. Posts include_employee_ids[] (switched-on rows plus
     Additional Selections) and carries the readiness gate that used to be its own panel.
     A Final Pay run is that one leaver, so it posts employee_id and no include list. --}}
@php
    $gapPills = <<<'HTML'
        <template x-for="g in p.blocking" :key="'b' + g"><span class="uj-pill" style="background:var(--red-tint);color:var(--error);margin:2px 4px 0 0;display:inline-block;" x-text="g"></span></template>
        <template x-for="g in p.warnings" :key="'w' + g"><span class="uj-pill" style="background:#fff7e6;color:var(--amber);margin:2px 4px 0 0;display:inline-block;" x-text="g + ' · ' + t('warning', 'amaran')"></span></template>
    HTML;
@endphp
<div x-show="step === 3">
    <template x-if="kind !== 'final'">
        <div><template x-for="id in includedIds()" :key="id"><input type="hidden" name="include_employee_ids[]" :value="id"></template></div>
    </template>

    <div class="pw-sumbar">
        <button type="button" class="pw-pillbtn" style="padding:0 26px;" @click="step = 1" x-text="t('Back', 'Kembali')">Back</button>
        <div style="text-align:center;">
            <div style="font-size:14px;font-weight:600;color:var(--ink);margin-bottom:12px;" x-text="t('Your Selection Summary', 'Ringkasan Pilihan Anda')">Your Selection Summary</div>
            <div class="pw-row" style="justify-content:center;">
                <div class="pw-summary"><div style="font-size:15px;font-weight:600;color:var(--red);" x-text="t(...methodLabel())"></div><div style="font-size:12px;color:var(--muted);" x-text="t('Method', 'Kaedah')">Method</div></div>
                <div class="pw-summary"><div style="font-size:15px;font-weight:600;color:var(--red);font-family:var(--font-mono);" x-text="selection.length"></div><div style="font-size:12px;color:var(--muted);" x-text="t('Your Selection', 'Pilihan Anda')">Your Selection</div></div>
                <div class="pw-summary"><div style="font-size:15px;font-weight:600;color:var(--red);font-family:var(--font-mono);" x-text="additional.length"></div><div style="font-size:12px;color:var(--muted);" x-text="t('Additional Selection', 'Pilihan Tambahan')">Additional Selection</div></div>
            </div>
        </div>
        <button type="submit" class="uj-btn-primary" style="height:34px;padding:0 22px;font-size:13px;border-radius:9999px;" :disabled="! canProcess() || $store.absentGate?.left > 0" :style="canProcess() && ! ($store.absentGate?.left > 0) ? {} : { opacity: .5, cursor: 'not-allowed' }"
                :title="canProcess() ? '' : t('Switch someone on, and fix or switch off everyone with a red gap below.', 'Hidupkan sekurang-kurangnya seorang, dan betulkan atau matikan setiap orang yang ada jurang merah di bawah.')"
                x-text="t('Process Payroll', 'Proses Gaji')">Process Payroll</button>
    </div>

    @include('partials.payroll.process.wizard-condition')

    {{-- Readiness (spec F2): what still blocks a run. The server gate still decides. --}}
    @error('readiness')<div role="alert" style="margin-bottom:12px;background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12.5px;border-radius:8px;padding:9px 12px;">{{ $message }}</div>@enderror
    @if ($readinessEmployer)
        <div style="margin-bottom:12px;background:var(--red-tint);border:1px solid var(--red);font-size:12.5px;border-radius:8px;padding:9px 12px;"><b x-text="t('Company', 'Syarikat')">Company</b>: <span style="color:var(--error);">{{ implode(', ', $readinessEmployer) }}</span> · <a href="{{ route('app.screen', ['screen' => 'settings']) }}" style="color:var(--red);" x-text="t('Fix in Settings', 'Betulkan di Tetapan')">Fix in Settings</a></div>
    @endif
    @foreach ($readinessCompanyWarnings as $w)
        @php preg_match('/\d+/', $w, $m); $n = $m[0] ?? '0'; @endphp
        <div class="pw-out" style="font-size:12.5px;padding:10px 16px;"
             x-text="t(@js($w), @js('Levi HRD Corp dimatikan tetapi syarikat mempunyai '.$n.' pekerja warganegara Malaysia; pendaftaran adalah wajib pada 10.'))">{{ $w }}</div>
    @endforeach
    {{-- Staff still employed but with no salary structure: they can't be paid, so each one links
         straight to their pay setup (new tab, so this run isn't lost). --}}
    <section x-show="(kind === 'monthly' || kind === 'mid_month') && outside.length" x-data="{ allOutside: false }" class="pw-out" aria-labelledby="pw-out-title">
        <div id="pw-out-title" style="font-size:13.5px;font-weight:600;" x-text="outside.length + ' ' + t('staff will not be paid in this run', 'kakitangan tidak akan dibayar dalam run ini')"></div>
        <p style="margin:3px 0 0;font-size:12.5px;line-height:1.5;max-width:75ch;" x-text="t('They still work here but have no pay details yet. Set up each one (it opens in a new tab), then reload this page to add them. If someone should not be paid, you can leave them.', 'Mereka masih bekerja di sini tetapi belum ada butiran gaji. Tetapkan setiap seorang (dibuka dalam tab baharu), kemudian muat semula halaman ini untuk memasukkan mereka. Jika seseorang tidak patut dibayar, biarkan sahaja.')"></p>
        <ul>
            <template x-for="(o, i) in outside" :key="o.id">
                <li x-show="allOutside || i < 6">
                    <div style="min-width:0;">
                        <div style="font-size:12.5px;font-weight:500;color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" :title="o.name" x-text="o.name"></div>
                        <div style="font-size:11.5px;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" x-text="[o.staff_id, o.department].filter(Boolean).join(' · ') || t('No staff ID', 'Tiada ID staf')"></div>
                    </div>
                    <a class="pw-fixlink" target="_blank" rel="noopener" :href="@js(route('app.screen', 'profile')) + '?emp=' + o.id + '&tab=bank&edit=bank'"
                       :aria-label="t('Set up pay for', 'Tetapkan gaji untuk') + ' ' + o.name + ' ' + t('(opens in a new tab)', '(dibuka dalam tab baharu)')" x-text="t('Set up pay', 'Tetapkan gaji')"></a>
                </li>
            </template>
        </ul>
        <button type="button" x-show="outside.length > 6" @click="allOutside = ! allOutside" class="pw-fixlink" style="margin-top:10px;background:none;border:0;padding:0;cursor:pointer;"
                :aria-expanded="allOutside" x-text="allOutside ? t('Show fewer', 'Tunjuk kurang') : t('Show all', 'Tunjuk semua') + ' ' + outside.length"></button>
    </section>
    {{-- PCB reminder (PcbMissingPay): earlier pay this year is missing, so PCB may be too low. A warning only, never blocks. --}}
    <section x-show="kind === 'monthly' && pcbList().length" x-cloak x-data="{ allPcb: false }" class="pw-out" role="status" aria-labelledby="pw-pcb-title">
        <div style="display:flex;gap:8px;align-items:center;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;"><path d="M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/></svg>
            <div id="pw-pcb-title" style="font-size:13.5px;font-weight:600;" x-text="t('PCB for ' + pcbList().length + ' staff may be too low.', 'PCB ' + pcbList().length + ' staf mungkin terlalu rendah.')"></div>
        </div>
        <p style="margin:3px 0 0;font-size:12.5px;line-height:1.5;max-width:75ch;" x-text="t('Their earlier pay this year is not in AmanahKu, so the year to date is too small. You can still process; fix it first if you can (opens in a new tab).', 'Gaji awal tahun mereka tiada dalam AmanahKu, jadi jumlah terkumpul terlalu kecil. Anda masih boleh proses; betulkan dahulu jika boleh (dibuka dalam tab baharu).')"></p>
        <ul>
            <template x-for="(o, i) in pcbList()" :key="'pcb' + o.id">
                <li x-show="allPcb || i < 6" style="align-items:flex-start;">
                    <div style="min-width:0;">
                        <div style="font-size:12.5px;font-weight:500;color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" :title="o.name" x-text="o.name"></div>
                        <div style="font-size:11.5px;color:var(--muted);line-height:1.45;" x-text="t(o.en, o.ms)"></div>
                        <div x-show="! o.tp3_gap" style="display:flex;gap:4px 16px;flex-wrap:wrap;margin-top:6px;">
                            <a class="pw-fixlink" x-show="o.joined" target="_blank" rel="noopener" :href="o.profile_url" x-text="t('Fill in TP3', 'Isi TP3')"></a>
                            <a class="pw-fixlink" x-show="! o.joined || o.own_missing" target="_blank" rel="noopener" :href="o.takeon_url" x-text="t('Fill in Take On', 'Isi Angka Pembukaan Gaji')"></a>
                        </div>
                    </div>
                </li>
            </template>
        </ul>
        <button type="button" x-show="pcbList().length > 6" @click="allPcb = ! allPcb" class="pw-fixlink" style="margin-top:10px;background:none;border:0;padding:0;cursor:pointer;"
                :aria-expanded="allPcb" x-text="allPcb ? t('Show fewer', 'Tunjuk kurang') : t('and ' + (pcbList().length - 6) + ' more', 'lagi ' + (pcbList().length - 6))"></button>
    </section>
    <div x-show="blockers().length" style="margin-bottom:12px;background:var(--red-tint);border:1px solid var(--red);color:var(--error);font-size:12.5px;border-radius:8px;padding:9px 12px;"
         x-text="blockers().length + ' ' + t('switched-on employees have a red gap. Fix their profile, or switch them off to leave them out of this run.', 'pekerja yang dihidupkan ada jurang merah. Betulkan profil mereka, atau matikan untuk mengecualikan daripada run ini.')"></div>

    {{-- Pull Absent As Unpaid: days with no clock in, minus leave and holidays. Only ticked days are cut; the server checks each again on submit. --}}
    <section x-show="absentWanted()" x-data="absentLeave(@js(route('payroll.absent-days.leave', ['employee' => '__ID__'])), @js(route('payroll.absent-days.decide')), @js(route('payroll.attendance')), @js(url('/app/attendance-report')))" :style="absentChosen().length && attTab === 'absent' ? { paddingBottom: '140px' } : {}" style="border:1px solid var(--hairline);border-radius:12px;padding:18px 20px;margin-bottom:16px;min-width:0;" aria-labelledby="pw-absent-title">
        @include('partials.payroll.process.absent-leave-popup')
        <template x-for="p in absent.people" :key="'a' + p.id">
            <div><template x-for="d in p.days" :key="d.date"><template x-if="absentDecision(p, d)?.decision === 'unpaid' && ! d.pending && includedIds().includes(p.id)"><input type="hidden" :name="'absent_days[' + p.id + '][]'" :value="d.date"></template></template></div>
        </template>
        @include('partials.payroll.process.attendance-tabs')
        <div x-show="attTab === 'absent'">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:10px;">
            <div>
                <div id="pw-absent-title" style="font-size:16px;font-weight:600;color:var(--ink);"><span x-text="t('Days without clock in', 'Hari tanpa clock in')">Days without clock in</span> (<span x-text="absentPeople().length"></span>)</div>
                <div style="font-size:12.5px;color:var(--muted);margin-top:3px;" x-text="t('Working days with no clock in, after leave and public holidays.', 'Hari bekerja tanpa clock in, selepas cuti dan cuti umum.')"></div>
            </div>
            <div class="pw-summary" style="padding:8px 14px;"><div style="font-size:15px;font-weight:600;color:var(--red);font-family:var(--font-mono);" x-text="absentTotal()"></div><div style="font-size:12px;color:var(--muted);" x-text="t('days to cut', 'hari dipotong')">days to cut</div></div>
        </div>
        <div class="pw-out" style="font-size:13px;font-weight:600;padding:10px 14px;" x-text="t('Tick days, then choose Unpaid or Paid. Only Unpaid days are cut from pay. Every day needs a decision before Process Payroll.', 'Tanda hari, kemudian pilih Tanpa gaji atau Bergaji. Hanya hari Tanpa gaji dipotong daripada gaji. Setiap hari perlu keputusan sebelum Proses Gaji.')"></div>
        <div x-show="! absent.loading && absent.people.length" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px;font-size:12.5px;">
            <span class="uj-stamp" x-text="'○ ' + absentByDecision(absentPeople(), 'none') + ' ' + t('not decided', 'belum diputuskan')"></span>
            <span class="uj-stamp" data-tone="red" x-text="'✕ ' + absentByDecision(absentPeople(), 'unpaid') + ' ' + t('unpaid', 'tanpa gaji')"></span>
            <span class="uj-stamp" data-tone="success" x-text="'✓ ' + absentByDecision(absentPeople(), 'paid') + ' ' + t('paid', 'bergaji')"></span>
            <button type="button" x-show="absentLeft() > 0" @click="absentJumpFirst()" style="background:none;padding:0;font-weight:600;color:var(--red);text-decoration:underline;font-size:12.5px;"
                    x-text="t(absentLeft() + ' days still to decide', 'Tinggal ' + absentLeft() + ' hari belum diputuskan')"></button>
        </div>
        <div x-show="absent.until" style="font-size:12.5px;color:var(--muted);margin-bottom:10px;" x-text="t('Days after ' + absentUntil() + ' are not included yet.', 'Hari selepas ' + absentUntil() + ' belum termasuk.')"></div>
        <div x-show="absent.loading" style="font-size:12.5px;color:var(--muted);" x-text="t('Checking attendance...', 'Menyemak kehadiran...')"></div>
        <div x-show="absent.error" style="font-size:12.5px;color:var(--error);" x-text="t('Could not check attendance. Nothing will be cut; go back and try again.', 'Kehadiran tidak dapat disemak. Tiada apa akan dipotong; kembali dan cuba lagi.')"></div>
        <div x-show="! absent.loading && ! absent.error && absent.people.length">
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:8px;">
                <input type="search" x-model="absentQ" :placeholder="t('Search...', 'Cari...')" class="pw-input uj-field" style="height:36px;font-size:13px;flex:1;min-width:180px;" />
                <label style="display:inline-flex;align-items:center;gap:8px;font-size:12.5px;font-weight:500;cursor:pointer;">
                    <input type="checkbox" :checked="absentAllOn(absentEveryone())" @change="absentTickAll(absentEveryone(), $event.target.checked)" :disabled="! absentEveryone().length" style="accent-color:var(--red);width:16px;height:16px;">
                    <span x-text="t('Select all for everyone', 'Pilih semua untuk semua orang')"></span>
                </label>
            </div>
            <div role="group" :aria-label="t('Filter by leave request', 'Tapis ikut permohonan cuti')" style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px;">
                <template x-for="f in [['all', 'All', 'Semua'], ['undecided', 'Not decided', 'Belum diputuskan'], ['none', 'No request', 'Tiada permohonan'], ['decided', 'Rejected or cancelled', 'Ditolak atau dibatalkan'], ['waiting', 'Waiting', 'Menunggu']]" :key="f[0]">
                    <button type="button" class="pw-fbtn" style="width:auto;height:32px;margin:0;padding:0 12px;font-size:12.5px;" :aria-pressed="absentFilter === f[0]" @click="absentFilter = f[0]"
                            x-text="t(f[1], f[2]) + ' (' + absentFilterCount(f[0]) + ')'"></button>
                </template>
            </div>
            <div x-show="absentPeople().some(p => p.no_clock)" style="font-size:12px;color:var(--muted);margin-bottom:8px;" x-text="t('Select all for everyone skips people with no clock in at all this month; tick them one person at a time.', 'Pilih semua untuk semua orang tidak termasuk orang yang tiada clock in langsung bulan ini; tanda mereka seorang demi seorang.')"></div>
            <div>
                <template x-for="p in absentShown()" :key="'ar' + p.id">
                    <div style="display:flex;flex-wrap:wrap;gap:8px 16px;padding:10px 2px;border-top:1px solid var(--hairline-soft);">
                        <div style="flex:0 0 230px;max-width:100%;">
                            <button type="button" class="pw-absent-name" @click="openLeave(p, $el)" :title="t('See leave', 'Lihat cuti')" style="display:block;text-align:left;background:none;padding:0;font-weight:500;color:var(--ink);font-size:13px;cursor:pointer;">
                                <span x-text="p.name"></span>
                                <span style="display:inline-flex;align-items:center;gap:3px;font-size:11px;color:var(--muted);margin-left:4px;white-space:nowrap;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg><span x-text="t('See leave', 'Lihat cuti')"></span></span>
                            </button>
                            <div style="font-size:11.5px;color:var(--muted);" x-text="[p.staff_id, p.department].filter(Boolean).join(' · ')"></div>
                            <span x-show="p.no_clock" class="uj-stamp" data-tone="amber" style="margin-top:4px;" x-text="t('No clock in at all this month', 'Tiada clock in langsung bulan ini')"></span>
                            <span x-show="p.has_roster" class="uj-stamp" data-tone="amber" style="margin-top:4px;" :title="t('Days are listed by the company work week, not the roster: check the roster before ticking.', 'Hari disenaraikan mengikut minggu kerja syarikat, bukan jadual syif: semak jadual sebelum menanda.')" x-text="t('Has a shift roster', 'Ada jadual syif')"></span>
                            <div style="font-size:11.5px;color:var(--muted);margin-top:4px;" x-text="absentByDecision([p], 'none') + ' ' + t('not decided', 'belum') + ' · ' + absentByDecision([p], 'unpaid') + ' ' + t('unpaid', 'tanpa gaji') + ' · ' + absentByDecision([p], 'paid') + ' ' + t('paid', 'bergaji')"></div>
                            <div style="display:flex;align-items:center;gap:10px;margin-top:6px;font-size:12px;color:var(--muted);">
                                <span style="font-family:var(--font-mono);font-weight:600;color:var(--ink);" x-text="absentCount(p) + ' / ' + absentTickable(p).length + ' ' + t('days', 'hari')"></span>
                                <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;">
                                    <input type="checkbox" :checked="absentAllOn([p])" @change="absentTickAll([p], $event.target.checked)" :disabled="! absentShownTickable(p).length" style="accent-color:var(--red);">
                                    <span x-text="t('Select all', 'Pilih semua')"></span>
                                </label>
                            </div>
                        </div>
                        <div style="flex:1 1 280px;display:flex;flex-wrap:wrap;gap:6px;align-content:flex-start;">
                            <template x-for="d in absentShownDays(p)" :key="d.date">
                                <label class="pw-fbtn" style="width:auto;height:auto;min-height:32px;margin:0;padding:4px 10px;display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;cursor:pointer;"
                                       :aria-pressed="!! absentOn[absentKey(p, d)]" :data-undecided="absentDecision(p, d) ? null : ''">
                                    <input type="checkbox" x-model="absentOn[absentKey(p, d)]" style="accent-color:var(--red);">
                                    <span x-text="absentDay(d.date)"></span>
                                    <span class="uj-stamp" :data-tone="absentDecisionTone(p, d)" style="font-size:10.5px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" :title="absentDecisionLabel(p, d)" x-text="absentDecisionIcon(p, d) + ' ' + absentDecisionLabel(p, d)"></span>
                                    <span class="uj-stamp" :data-tone="absentLeaveTone(p, d)" style="font-size:10.5px;" x-text="absentLeaveLabel(p, d)"></span>
                                </label>
                            </template>
                        </div>
                    </div>
                </template>
                <div x-show="! absentShown().length" style="color:var(--muted);text-align:center;padding:14px;font-size:12.5px;" x-text="t('No records show.', 'Tiada rekod.')"></div>
            </div>
        </div>
        <div x-show="! absent.loading && ! absent.error && ! absent.people.length" style="font-size:12.5px;color:var(--muted);" x-text="t('No days without clock in for the people in this run.', 'Tiada hari tanpa clock in bagi orang dalam run ini.')"></div>
        @include('partials.payroll.process.absent-decision-bar')
        </div>
    </section>

    {{-- Your Selections --}}
    <div style="border:1px solid var(--hairline);border-radius:12px;padding:18px 20px;margin-bottom:16px;">
        <div style="font-size:16px;font-weight:600;color:var(--ink);margin-bottom:12px;"><span x-text="t('Your Selections', 'Pilihan Anda')">Your Selections</span> (<span x-text="selection.length"></span>)</div>
        <div style="overflow-x:auto;">
            <table class="pw-table">
                <thead><tr>
                    <th x-text="t('Employee', 'Pekerja')">Employee</th>
                    <th x-text="t('Employee Number', 'No. Pekerja')">Employee Number</th>
                    <th x-text="t('Company', 'Syarikat')">Company</th>
                    <th x-text="t('Department', 'Jabatan')">Department</th>
                    <th style="text-align:right;">
                        <label style="display:inline-flex;align-items:center;gap:8px;text-transform:none;letter-spacing:0;font-size:12px;">
                            <span x-text="t('Exclude/Include', 'Kecuali/Masuk')">Exclude/Include</span>
                            <span class="pw-switch"><input type="checkbox" :checked="allOn()" @change="toggleAll($event.target.checked)" :disabled="! selection.length"><span></span></span>
                        </label>
                    </th>
                </tr></thead>
                <tbody>
                    <tr><td colspan="5" style="border-top:0;padding:4px 0 8px;"><input type="search" x-model="q" @input="page = 1" :placeholder="t('Search...', 'Cari...')" class="pw-input uj-field" style="height:38px;font-size:13px;" /></td></tr>
                    <template x-for="p in pageRows()" :key="p.id">
                        <tr :style="on[p.id] ? {} : { opacity: .55 }">
                            <td>
                                <div style="display:flex;gap:10px;align-items:center;">
                                    <template x-if="p.photo"><img :src="p.photo" alt="" width="34" height="34" style="width:34px;height:34px;border-radius:50%;object-fit:cover;flex-shrink:0;"></template><template x-if="! p.photo"><span class="pw-av" x-text="initials(p.name)"></span></template>
                                    <div>
                                        <div style="font-weight:500;color:var(--ink);"><span x-text="p.name"></span> <span x-show="p.payroll_only" class="uj-stamp" data-tone="amber" :title="t('Hidden from attendance, timesheets and reports', 'Disembunyikan daripada kehadiran, lembaran masa dan laporan')" x-text="t('Payroll only', 'Gaji sahaja')"></span></div>
                                        <div style="font-size:11.5px;color:var(--muted);" x-text="p.position || ''"></div>
                                        <div>{!! $gapPills !!}</div>
                                    </div>
                                </div>
                            </td>
                            <td style="font-family:var(--font-mono);" x-text="p.staff_id || ''"></td>
                            <td x-text="company"></td>
                            <td x-text="p.department || ''"></td>
                            <td style="text-align:right;"><label class="pw-switch" :aria-label="t('Include', 'Masukkan') + ' ' + p.name"><input type="checkbox" x-model="on[p.id]"><span></span></label></td>
                        </tr>
                    </template>
                    <tr x-show="! rows().length"><td colspan="5" style="color:var(--muted);text-align:center;padding:18px;" x-text="t('No records show.', 'Tiada rekod.')"></td></tr>
                </tbody>
            </table>
        </div>
        <div class="pw-pager" style="display:flex;justify-content:flex-end;align-items:center;gap:6px;margin-top:10px;font-size:12.5px;color:var(--muted);">
            <span style="margin-right:6px;" x-text="Math.min(page * 50, rows().length) + ' ' + t('of', 'daripada') + ' ' + rows().length"></span>
            <button type="button" @click="page = 1" :disabled="page === 1" :aria-label="t('First page', 'Halaman pertama')">&laquo;</button>
            <button type="button" @click="page--" :disabled="page === 1" :aria-label="t('Previous page', 'Halaman sebelum')">&lsaquo;</button>
            <span x-text="t('Page', 'Halaman') + ' ' + page + ' ' + t('of', 'daripada') + ' ' + pages()"></span>
            <button type="button" @click="page++" :disabled="page >= pages()" :aria-label="t('Next page', 'Halaman seterusnya')">&rsaquo;</button>
            <button type="button" @click="page = pages()" :disabled="page >= pages()" :aria-label="t('Last page', 'Halaman terakhir')">&raquo;</button>
        </div>
    </div>

    {{-- Additional Selections: add anyone eligible for this cycle who is not selected yet. --}}
    <div x-show="kind !== 'final'" style="border:1px solid var(--hairline);border-radius:12px;padding:18px 20px;">
        <div style="font-size:16px;font-weight:600;color:var(--ink);margin-bottom:12px;"><span x-text="t('Additional Selections', 'Pilihan Tambahan')">Additional Selections</span> (<span x-text="additional.length"></span>)</div>
        <div style="display:flex;gap:10px;">
            <select x-model="addPick" class="pw-input uj-field" style="flex:1;" :aria-label="t('Select Employee', 'Pilih Pekerja')">
                <option value="" x-text="t('Select Employee', 'Pilih Pekerja')">Select Employee</option>
                <template x-for="p in addable()" :key="p.id"><option :value="p.id" x-text="p.name + (p.staff_id ? ' · ' + p.staff_id : '')"></option></template>
            </select>
            <button type="button" class="uj-btn-primary" style="height:42px;padding:0 18px;font-size:13px;white-space:nowrap;" :disabled="! addPick" @click="addEmployee()" x-text="t('Add Employee', 'Tambah Pekerja')">Add Employee</button>
        </div>
        <table class="pw-table" x-show="additional.length" style="margin-top:10px;">
            <tbody>
                <template x-for="p in additional.map(id => person(id))" :key="p.id">
                    <tr>
                        <td>
                            <div style="display:flex;gap:10px;align-items:center;">
                                <template x-if="p.photo"><img :src="p.photo" alt="" width="34" height="34" style="width:34px;height:34px;border-radius:50%;object-fit:cover;flex-shrink:0;"></template><template x-if="! p.photo"><span class="pw-av" x-text="initials(p.name)"></span></template>
                                <div>
                                    <div style="font-weight:500;color:var(--ink);"><span x-text="p.name"></span> <span x-show="p.payroll_only" class="uj-stamp" data-tone="amber" :title="t('Hidden from attendance, timesheets and reports', 'Disembunyikan daripada kehadiran, lembaran masa dan laporan')" x-text="t('Payroll only', 'Gaji sahaja')"></span></div>
                                    <div style="font-size:11.5px;color:var(--muted);" x-text="p.position || ''"></div>
                                    <div>{!! $gapPills !!}</div>
                                </div>
                            </div>
                        </td>
                        <td style="font-family:var(--font-mono);" x-text="p.staff_id || ''"></td>
                        <td x-text="company"></td>
                        <td x-text="p.department || ''"></td>
                        <td style="text-align:right;"><button type="button" class="pw-pillbtn" @click="additional = additional.filter(id => id !== p.id)" x-text="t('Remove', 'Buang')">Remove</button></td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
</div>
