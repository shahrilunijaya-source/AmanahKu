{{-- Wizard Review step (step 3 internally), Selected Employees. Posts include_employee_ids[] (switched-on rows plus
     Additional Selections) and carries the readiness gate that used to be its own panel.
     Final Pay posts leavers[i][employee_id] and leavers[i][payment_date] for every ticked leaver to payroll.runs.final:
     one draft final pay run per person. --}}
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
    <template x-if="kind === 'final'">
        <div>
            <template x-for="(l, i) in pickedLeavers()" :key="'fl' + l.id">
                <span><input type="hidden" :name="'leavers[' + i + '][employee_id]'" :value="l.id"><input type="hidden" :name="'leavers[' + i + '][payment_date]'" :value="finalDates[l.id] || ''"></span>
            </template>
            <input type="hidden" name="confirm_earlier" :value="confirmEarlier ? '1' : '0'">
        </div>
    </template>

    {{-- Spec A0: a box left unticked with something waiting this month. Warns only; the boxes stay unticked by default. --}}
    <div x-show="untickedWaiting().length" x-cloak class="pw-out" role="status" data-unticked style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;font-size:12.5px;padding:10px 16px;">
        <span x-text="untickedLine()"></span>
        <span style="display:flex;align-items:center;gap:12px;">
            <button type="button" class="pw-fixlink" style="background:none;border:0;padding:0;cursor:pointer;" @click="step = 1" x-text="t('Back to Month', 'Kembali ke Bulan')">Back to Month</button>
            <button type="button" class="pw-pillbtn" @click="tickWaiting()" x-text="t('Include all', 'Masukkan semua')">Include all</button>
        </span>
    </div>
    <div class="pw-sumbar">
        <button type="button" class="pw-pillbtn" style="padding:0 26px;" @click="step = 1" x-text="t('Back', 'Kembali')">Back</button>
        <div style="text-align:center;">
            <div style="font-size:14px;font-weight:600;color:var(--ink);margin-bottom:12px;" x-text="t('Your Selection Summary', 'Ringkasan Pilihan Anda')">Your Selection Summary</div>
            <div class="pw-row" style="justify-content:center;">
                <div class="pw-summary"><div style="font-size:15px;font-weight:600;color:var(--red);" x-text="t(...methodLabel())"></div><div style="font-size:12px;color:var(--muted);" x-text="t('Method', 'Kaedah')">Method</div></div>
                <div class="pw-summary"><div style="font-size:15px;font-weight:600;color:var(--red);font-family:var(--font-mono);" x-text="kind === 'final' ? leaverIds.length : selection.length"></div><div style="font-size:12px;color:var(--muted);" x-text="t('Your Selection', 'Pilihan Anda')">Your Selection</div></div>
                <div class="pw-summary"><div style="font-size:15px;font-weight:600;color:var(--red);font-family:var(--font-mono);" x-text="additional.length"></div><div style="font-size:12px;color:var(--muted);" x-text="t('Additional Selection', 'Pilihan Tambahan')">Additional Selection</div></div>
            </div>
        </div>
        <button type="submit" class="uj-btn-primary" style="height:34px;padding:0 22px;font-size:13px;border-radius:9999px;" :disabled="! canProcess() || sending || $store.absentGate?.left > 0" :style="canProcess() && ! sending && ! ($store.absentGate?.left > 0) ? {} : { opacity: .5, cursor: 'not-allowed' }"
                :title="canProcess() ? '' : t('Switch someone on, and fix or switch off everyone with a red gap below.', 'Hidupkan sekurang-kurangnya seorang, dan betulkan atau matikan setiap orang yang ada jurang merah di bawah.')"
                x-text="kind === 'final' && leaverIds.length > 1 ? t('Create ' + leaverIds.length + ' final pays', 'Cipta ' + leaverIds.length + ' gaji akhir') : t('Process Payroll', 'Proses Gaji')">Process Payroll</button>
        <div x-show="$store.absentGate?.left > 0" x-cloak style="flex-basis:100%;text-align:right;font-size:12px;font-weight:600;color:var(--ink);margin-top:-4px;"
             x-text="t($store.absentGate?.left + ' days still to decide', 'Tinggal ' + $store.absentGate?.left + ' hari belum diputuskan')"></div>
    </div>

    <div x-show="reviewNotesLost" x-cloak role="status" style="margin-bottom:12px;font-size:12.5px;color:var(--ink);background:var(--canvas);border-radius:8px;padding:8px 12px;"
         x-text="t('Notes typed before are not kept in the browser: type them again if you need them.', 'Catatan yang ditaip sebelum ini tidak disimpan dalam pelayar: taip semula jika perlu.')"></div>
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
    <section x-show="(kind === 'monthly' || kind === 'mid_month') && outside.length" x-data="{ allOutside: false, openOutside: false }" class="pw-out" style="padding:8px 14px;" aria-labelledby="pw-out-title">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
            <div id="pw-out-title" style="font-size:13px;font-weight:600;" x-text="outside.length + ' ' + t('staff will not be paid in this run (no pay details)', 'kakitangan tidak akan dibayar dalam run ini (tiada butiran gaji)')"></div>
            <button type="button" class="pw-fixlink" style="background:none;border:0;padding:0;cursor:pointer;" @click="openOutside = ! openOutside" :aria-expanded="openOutside" x-text="openOutside ? t('Hide', 'Sembunyi') : t('See', 'Lihat')"></button>
        </div>
        {{-- Nobody can be added to a run once it is made: only deleting the draft and processing again takes them in. --}}
        <p style="margin:3px 0 0;font-size:12.5px;font-weight:500;" x-text="t('They cannot be added after payroll is processed. Complete their details first.', 'Mereka tidak boleh ditambah selepas gaji diproses. Lengkapkan butiran dahulu.')"></p>
        <div x-show="openOutside">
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
        </div>
    </section>
    {{-- PCB reminder (PcbMissingPay): earlier pay this year is missing, so PCB may be too low. A warning only, never blocks. --}}
    <section x-show="kind === 'monthly' && pcbList().length" x-cloak x-data="{ allPcb: false, openPcb: false }" class="pw-out" style="padding:8px 14px;" role="status" aria-labelledby="pw-pcb-title">
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;"><path d="M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/></svg>
            <div id="pw-pcb-title" style="font-size:13.5px;font-weight:600;" x-text="t('PCB for ' + pcbList().length + ' staff may be too low.', 'PCB ' + pcbList().length + ' staf mungkin terlalu rendah.')"></div>
            <span style="flex:1;"></span>
            <button type="button" class="pw-fixlink" style="background:none;border:0;padding:0;cursor:pointer;" @click="openPcb = ! openPcb" :aria-expanded="openPcb" x-text="openPcb ? t('Hide', 'Sembunyi') : t('See', 'Lihat')"></button>
        </div>
        <div x-show="openPcb">
        <p style="margin:3px 0 0;font-size:12.5px;line-height:1.5;max-width:75ch;" x-text="t('Their earlier pay this year is not in AmanahKu, so the year to date is too small. You can still process; fix it first if you can (opens in a new tab).', 'Gaji awal tahun mereka tiada dalam AmanahKu, jadi jumlah terkumpul terlalu kecil. Anda masih boleh proses; betulkan dahulu jika boleh (dibuka dalam tab baharu).')"></p>
        <ul>
            <template x-for="(o, i) in pcbList()" :key="'pcb' + o.id">
                <li x-show="allPcb || i < 6" style="align-items:flex-start;">
                    <div style="min-width:0;">
                        <div style="font-size:12.5px;font-weight:500;color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" :title="o.name" x-text="o.name"></div>
                        <div style="font-size:11.5px;color:var(--muted);line-height:1.45;" x-text="t(o.en, o.ms)"></div>
                        <div style="display:flex;gap:4px 16px;flex-wrap:wrap;margin-top:6px;">
                            <a class="pw-fixlink" x-show="o.joined" target="_blank" rel="noopener" :href="o.profile_url" x-text="t('Fill in TP3', 'Isi TP3')"></a>
                            <a class="pw-fixlink" x-show="! o.joined || o.own_missing" target="_blank" rel="noopener" :href="o.takeon_url" x-text="t('Fill in Take On', 'Isi Angka Pembukaan Gaji')"></a>
                        </div>
                    </div>
                </li>
            </template>
        </ul>
        <button type="button" x-show="pcbList().length > 6" @click="allPcb = ! allPcb" class="pw-fixlink" style="margin-top:10px;background:none;border:0;padding:0;cursor:pointer;"
                :aria-expanded="allPcb" x-text="allPcb ? t('Show fewer', 'Tunjuk kurang') : t('and ' + (pcbList().length - 6) + ' more', 'lagi ' + (pcbList().length - 6))"></button>
        </div>
    </section>
    <div x-show="blockers().length" style="margin-bottom:12px;background:var(--red-tint);border:1px solid var(--red);color:var(--error);font-size:12.5px;border-radius:8px;padding:9px 12px;"
         x-text="blockers().length + ' ' + t('switched-on employees have a red gap. Fix their profile, or switch them off to leave them out of this run.', 'pekerja yang dihidupkan ada jurang merah. Betulkan profil mereka, atau matikan untuk mengecualikan daripada run ini.')"></div>
    {{-- Switched off on this list: not paid in this run, and nobody can be added once it is processed. Text only. --}}
    <div x-show="kind !== 'final' && selection.filter(id => ! on[id]).length" x-cloak class="pw-out" role="status" data-switched-off style="font-size:12.5px;padding:10px 16px;"
         x-text="selection.filter(id => ! on[id]).length + ' ' + t('staff switched off. They are not paid in this run and cannot be added after payroll is processed.', 'staf dimatikan. Mereka tidak dibayar dalam run ini dan tidak boleh ditambah selepas gaji diproses.')"></div>

    {{-- Pull Absent As Unpaid: days with no clock in, minus leave and holidays. Only ticked days are cut; the server checks each again on submit. --}}
    <section x-show="absentWanted()" x-data="absentLeave(@js(route('payroll.absent-days.leave', ['employee' => '__ID__'])), @js(route('payroll.absent-days.decide')), @js(route('payroll.attendance')), @js(url('/app/attendance-report')))" :style="absentChosen().length ? { paddingBottom: '140px' } : {}" style="border:1px solid var(--hairline);border-radius:12px;padding:18px 20px;margin-bottom:16px;min-width:0;" aria-labelledby="pw-absent-title">
        @include('partials.payroll.process.absent-leave-popup')
        <template x-for="p in absent.people" :key="'a' + p.id">
            <div><template x-for="d in p.days" :key="d.date"><template x-if="absentDecision(p, d)?.decision === 'unpaid' && ! d.pending && includedIds().includes(p.id)"><input type="hidden" :name="'absent_days[' + p.id + '][]'" :value="d.date"></template></template></div>
        </template>
        {{-- One heading row: progress with a thin bar, what will be cut, search, one filter menu, Select all for everyone. --}}
        <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:10px 16px;flex-wrap:wrap;margin-bottom:10px;">
            <div style="min-width:220px;flex:1 1 320px;">
                <div style="display:flex;align-items:center;gap:6px;">
                    <h3 id="pw-absent-title" style="font-size:16px;font-weight:600;color:var(--ink);margin:0;" x-text="t('Attendance review', 'Semakan kehadiran')">Attendance review</h3>
                    <button type="button" class="pw-absent-help" @click="absentHelp = ! absentHelp" :aria-expanded="absentHelp" :aria-label="t('How this works', 'Cara ia berfungsi')">?</button>
                    <a :href="attReportUrl()" target="_blank" rel="noopener" class="pw-fixlink" style="margin-left:auto;font-size:12.5px;white-space:nowrap;" x-text="t('Open Attendance Report', 'Buka Laporan Kehadiran') + ' ↗'"></a>
                </div>
                <p x-show="absentHelp" style="font-size:12.5px;color:var(--muted);margin:4px 0 0;max-width:75ch;line-height:1.5;"
                   x-text="t('Working days with no clock in, after leave and public holidays, need a decision: tick days, then choose Unpaid or Paid; only Unpaid days are cut. Every such day needs a decision before Process Payroll. Late, short hours, no clock-out and remarks come from the attendance report and are for reading only. Select all for everyone skips people with no clock in at all this month.', 'Hari bekerja tanpa clock in, selepas cuti dan cuti umum, perlu keputusan: tanda hari, kemudian pilih Tanpa gaji atau Bergaji; hanya hari Tanpa gaji dipotong. Setiap hari itu perlu keputusan sebelum Proses Gaji. Lewat, kurang jam, tiada clock-out dan catatan datang dari laporan kehadiran dan untuk dibaca sahaja. Pilih semua untuk semua orang tidak termasuk orang yang tiada clock in langsung bulan ini.')"></p>
                <div x-show="! absent.loading && absent.people.length" style="display:flex;align-items:center;gap:6px 10px;margin-top:6px;font-size:12.5px;flex-wrap:wrap;">
                    <span class="pw-absent-progress" aria-hidden="true"><span :style="{ width: (reviewProgress().total ? reviewProgress().decided / reviewProgress().total * 100 : 0) + '%' }"></span></span>
                    <span style="font-weight:600;color:var(--ink);" x-text="t(reviewProgress().decided + ' of ' + reviewProgress().total + ' decided', reviewProgress().decided + ' daripada ' + reviewProgress().total + ' diputuskan')"></span>
                    <span role="status" :style="{ color: bar.error ? 'var(--error)' : 'var(--muted)' }"
                          x-text="'· ' + (bar.error ? t('Not saved: ', 'Tidak disimpan: ') + bar.error : (bar.saving ? t('Saving...', 'Menyimpan...') : t('Saved automatically', 'Disimpan automatik')))"></span>
                </div>
            </div>
            <div x-show="! absent.loading && ! absent.error && (absent.people.length || att.people.length)" class="pw-absent-tools">
                <input type="search" x-model="absentQ" :placeholder="t('Search...', 'Cari...')" :aria-label="t('Search people', 'Cari orang')" class="pw-input uj-field pw-absent-search" />
                <select x-model="absentFilter" class="pw-input uj-field pw-absent-filter" :aria-label="t('Filter', 'Tapis')">
                    <template x-for="f in [['all', 'All', 'Semua'], ['undecided', 'To decide', 'Perlu diputuskan'], ['late', 'Late', 'Lewat'], ['short', 'Short hours', 'Kurang jam'], ['miss', 'No clock-out', 'Tiada clock-out'], ['remark', 'With remark', 'Ada catatan']]" :key="f[0]">
                        <option :value="f[0]" :selected="absentFilter === f[0]" x-text="t(f[1], f[2]) + ' (' + absentFilterCount(f[0]) + ')'"></option>
                    </template>
                </select>
                <label x-show="absentTickCount(absentEveryone())" class="pw-absent-all">
                    <input type="checkbox" :checked="absentAllOn(absentEveryone())" @change="absentTickAll(absentEveryone(), $event.target.checked)" :disabled="! absentEveryone().length" style="accent-color:var(--red);width:16px;height:16px;margin:0;">
                    <span x-text="t('Select all for everyone', 'Pilih semua untuk semua orang') + ' (' + absentTickCount(absentEveryone()) + ')'"></span>
                </label>
            </div>
        </div>
        @include('partials.payroll.process.absent-skipped')
        {{-- Final Pay for several leavers: days are decided one month at a time; the server names anyone still undecided. --}}
        <div x-show="kind === 'final' && pickedLeavers().some(l => l.month !== period)" x-cloak data-absent-other-months style="font-size:12.5px;color:var(--body);background:var(--canvas);border-radius:8px;padding:8px 12px;margin-bottom:8px;"
             x-text="t('Listed: leavers whose last day is in ' + monthName(period) + '. To decide days for ' + pickedLeavers().filter(l => l.month !== period).map(l => l.name).join(', ') + ', choose their month on Month; the ticks stay.', 'Disenaraikan: pekerja yang hari akhirnya dalam ' + monthName(period) + '. Untuk memutuskan hari bagi ' + pickedLeavers().filter(l => l.month !== period).map(l => l.name).join(', ') + ', pilih bulan mereka di Bulan; tanda kekal.')"></div>
        <div x-show="absent.until" style="font-size:12px;color:var(--muted);margin-bottom:8px;" x-text="t('Days after ' + absentUntil() + ' are not included yet.', 'Hari selepas ' + absentUntil() + ' belum termasuk.')"></div>
        <div x-show="absent.loading" style="font-size:12.5px;color:var(--muted);" x-text="t('Checking attendance...', 'Menyemak kehadiran...')"></div>
        <div x-show="absent.error" style="font-size:12.5px;color:var(--error);" x-text="t('Could not check attendance. Nothing will be cut; go back and try again.', 'Kehadiran tidak dapat disemak. Tiada apa akan dipotong; kembali dan cuba lagi.')"></div>
        <div x-show="! absent.loading && ! absent.error && (absent.people.length || att.people.length)" style="border:1px solid var(--hairline);border-radius:10px;overflow:hidden;">
            {{-- One short row per person, closed at first; the first unfinished person is open. Finished people fold into one line. --}}
            <template x-for="p in absentShown().filter(x => ! absentDone(x))" :key="'ar' + p.id">
                @include('partials.payroll.process.absent-person')
            </template>
            {{-- No day to decide, but a day in a report lens: closed, for reading only (SPEC-20261229-decided-days 27). --}}
            <div x-show="absentRefPeople().length">
                <button type="button" class="pw-absent-row" @click="absentShowRef = ! absentShowRef" :aria-expanded="absentShowRef" style="color:var(--muted);">
                    <svg class="pw-absent-chev" :data-open="absentShowRef ? '' : null" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                    <span style="font-weight:600;" x-text="t('For reference', 'Untuk rujukan') + ' (' + absentRefPeople().length + ')'"></span>
                    <span style="font-size:12px;" x-text="t('no decision needed', 'tiada keputusan diperlukan')"></span>
                </button>
                <template x-if="absentShowRef">
                    <div><template x-for="p in absentRefPeople()" :key="'rf' + p.id">
                        @include('partials.payroll.process.absent-person')
                    </template></div>
                </template>
            </div>
            <div x-show="absentShown().some(x => absentDone(x))">
                <button type="button" class="pw-absent-row" @click="absentShowDone = ! absentShowDone" :aria-expanded="absentShowDone" style="color:var(--muted);">
                    <svg class="pw-absent-chev" :data-open="absentShowDone ? '' : null" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                    <span style="font-weight:600;" x-text="'✓ ' + t('Done', 'Selesai') + ' (' + absentShown().filter(x => absentDone(x)).length + ')'"></span>
                </button>
                <template x-if="absentShowDone">
                    <div><template x-for="p in absentShown().filter(x => absentDone(x))" :key="'ad' + p.id">
                        @include('partials.payroll.process.absent-person')
                    </template></div>
                </template>
            </div>
            <div x-show="! absentShown().length && ! absentRefPeople().length" style="color:var(--muted);text-align:center;padding:14px;font-size:12.5px;" x-text="t('No records show.', 'Tiada rekod.')"></div>
        </div>
        {{-- One legend for the whole list, in the cells' own looks, only the keys that occur in the months opened; colour is never the only sign. --}}
        <div x-show="absentLegend().length" class="pw-cal-legend" aria-hidden="true">
            <span x-show="absentLegend().includes('open')"><i class="pw-cal-key" data-k="open"></i><span x-text="t('to decide', 'belum')"></span></span>
            <span x-show="absentLegend().includes('paid')"><i class="pw-cal-key" data-k="paid">✓</i><span x-text="t('paid', 'bergaji')"></span></span>
            <span x-show="absentLegend().includes('unpaid')"><i class="pw-cal-key" data-k="unpaid">✕</i><span x-text="t('unpaid', 'tanpa gaji')"></span></span>
            <span x-show="absentLegend().includes('present')"><i class="pw-cal-key">•</i><span x-text="t('present', 'hadir')"></span></span>
            <span x-show="absentLegend().includes('late')"><i class="pw-cal-key" data-k="late">45m</i><span x-text="t('late', 'lewat')"></span></span>
            <span x-show="absentLegend().includes('short')"><i class="pw-cal-key" data-k="late">◔</i><span x-text="t('short hours', 'kurang jam')"></span></span>
            <span x-show="absentLegend().includes('miss')"><i class="pw-cal-key" data-k="late">⊘</i><span x-text="t('no clock-out', 'tiada clock-out')"></span></span>
            <span x-show="absentLegend().includes('remark')"><i class="pw-cal-key" data-k="late">✎</i><span x-text="t('remark', 'catatan')"></span></span>
            <span x-show="absentLegend().includes('leave')"><i class="pw-cal-key" x-text="t('L', 'C')"></i><span x-text="t('leave', 'cuti')"></span></span>
            <span x-show="absentLegend().includes('holiday')"><i class="pw-cal-key" x-text="t('PH', 'CU')"></i><span x-text="t('public holiday', 'cuti umum')"></span></span>
            <span x-show="absentLegend().includes('off')"><i class="pw-cal-key" data-k="off"></i><span x-text="t('day off', 'hari rehat')"></span></span>
        </div>
        <div x-show="! absent.loading && ! absent.error && ! absent.people.length && ! att.people.length" style="font-size:12.5px;color:var(--muted);" x-text="t('No days without clock in for the people in this run.', 'Tiada hari tanpa clock in bagi orang dalam run ini.')"></div>
        @include('partials.payroll.process.absent-decision-bar')
    </section>

    {{-- Final Pay: the ticked leavers, each with their own pay date and anything the server found wrong. --}}
    <div x-show="kind === 'final'" data-final-review style="border:1px solid var(--hairline);border-radius:12px;padding:18px 20px;margin-bottom:16px;">
        <div style="font-size:16px;font-weight:600;color:var(--ink);margin-bottom:4px;"><span x-text="t('Final pay for', 'Gaji akhir untuk')">Final pay for</span> (<span x-text="leaverIds.length"></span>)</div>
        <div style="font-size:12.5px;color:var(--muted);margin-bottom:10px;" x-text="t('One draft final pay run is made for each person. Nothing is made unless every person below is ready.', 'Satu draf run gaji akhir dibuat bagi setiap orang. Tiada apa dibuat melainkan setiap orang di bawah sudah sedia.')"></div>
        <div x-show="earlierPicked().length && ! confirmEarlier" class="pw-lv-earlier" style="margin:0 0 10px;" x-text="t('Leavers from an earlier month are ticked. Go back to Month and confirm the double pay check.', 'Pekerja dari bulan lebih awal ditanda. Kembali ke Bulan dan sahkan semakan bayaran berganda.')"></div>
        <input x-show="leaverIds.length > 8" type="search" x-model="q" :placeholder="t('Search...', 'Cari...')" :aria-label="t('Search leavers', 'Cari pekerja berhenti')" class="pw-input uj-field" style="height:38px;font-size:13px;margin-bottom:8px;" />
        <ul class="pw-lv-list" style="max-height:none;border:1px solid var(--hairline);border-radius:10px;">
            <template x-for="p in pickedLeavers().filter(x => ! q || [x.name, x.staff_id, x.department].join(' ').toLowerCase().includes(q.toLowerCase()))" :key="'fr' + p.id">
                <li :data-problem="problemsFor(p.id).length || p.blocking.length ? '' : null">
                    <div class="pw-lv-row" style="cursor:default;flex-wrap:wrap;">
                        <span class="pw-lv-who" style="flex:1 1 220px;">
                            <span class="pw-lv-name" :title="p.name" x-text="p.name"></span>
                            <span class="pw-lv-sub" x-text="[p.staff_id, p.department].filter(Boolean).join(' · ')"></span>
                            <span>{!! $gapPills !!}</span>
                            <template x-for="(pair, i) in problemsFor(p.id)" :key="i"><span class="pw-lv-reason" style="font-weight:500;" x-text="t(pair[0], pair[1])"></span></template>
                            {{-- The fix for what the server found: same button as on the tick list. --}}
                            <template x-if="p.flag"><span class="pw-lv-act"><a class="pw-fixlink" target="_blank" rel="noopener" data-leaver-flag-link :data-state="p.flag.state" :href="p.flag.link"
                                :aria-label="t(p.flag.label[0], p.flag.label[1]) + ': ' + p.name + ' ' + t('(opens in a new tab)', '(dibuka dalam tab baharu)')" x-text="t(p.flag.label[0], p.flag.label[1])"></a></span></template>
                        </span>
                        <span class="pw-lv-sub" style="flex:0 0 auto;display:flex;flex-direction:column;gap:3px;min-width:120px;">
                            <span x-text="t('Last day ', 'Hari akhir ') + dayName(p.last_working_day)"></span>
                            <span><span class="pw-lv-month" :data-earlier="period && p.month < period ? '' : null" x-text="monthName(p.month)"></span></span>
                        </span>
                        <label style="flex:0 0 auto;display:flex;flex-direction:column;gap:2px;font-size:11.5px;color:var(--muted);">
                            <span x-text="t('Pay date', 'Tarikh bayaran')"></span>
                            <input type="date" x-model="finalDates[p.id]" class="pw-input uj-field pw-fp-date" :aria-label="t('Pay date for', 'Tarikh bayaran untuk') + ' ' + p.name">
                        </label>
                        <button type="button" class="pw-pillbtn" style="align-self:center;" @click="untickLeaver(p.id)" :aria-label="t('Untick', 'Nyahtanda') + ' ' + p.name" x-text="t('Untick', 'Nyahtanda')"></button>
                    </div>
                </li>
            </template>
            <li x-show="! leaverIds.length" class="pw-lv-empty" x-text="t('Nobody is ticked. Go back to Month to tick leavers.', 'Tiada sesiapa ditanda. Kembali ke Bulan untuk menanda pekerja berhenti.')"></li>
        </ul>
    </div>

    {{-- Your Selections --}}
    <div x-show="kind !== 'final'" style="border:1px solid var(--hairline);border-radius:12px;padding:18px 20px;margin-bottom:16px;">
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
