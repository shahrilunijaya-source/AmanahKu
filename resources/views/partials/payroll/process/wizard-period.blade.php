{{-- Wizard step 1, Month. Inside the payrollWizard component and #create-run-form. --}}
<div x-show="step === 1" style="max-width:860px;margin:0 auto;">
    {{-- An unfinished review saved in this browser: straight back to Review with the same month and pulls. --}}
    <template x-if="reviewOpen()">
        <div x-data="{ v: reviewOpen() }" style="margin-bottom:18px;display:flex;gap:10px 14px;align-items:center;justify-content:space-between;flex-wrap:wrap;border:1px solid var(--hairline);border-radius:10px;padding:12px 14px;">
            <div style="font-size:13px;color:var(--ink);" x-text="t('Decisions are saved automatically. Pick up where you left off.', 'Keputusan disimpan automatik. Sambung dari tempat anda berhenti.')"></div>
            <button type="button" class="uj-btn-primary" style="height:36px;padding:0 18px;font-size:13px;border-radius:9999px;" @click="reviewContinue(v)"
                    x-text="t('Continue review ' + reviewMonth(v.period) + ' (' + v.decided + ' of ' + v.total + ' days)', 'Sambung semakan ' + reviewMonth(v.period) + ' (' + v.decided + ' daripada ' + v.total + ' hari)')"></button>
        </div>
    </template>
    <div style="margin-bottom:18px;">
        <label class="pw-label" for="pw-period" x-text="t('Payroll Period', 'Tempoh Gaji')">Payroll Period</label>
        <input id="pw-period" name="period" type="month" x-model="period" required class="pw-input uj-field" />
        <div class="pw-err" x-show="errs.period" x-text="errs.period && t(...errs.period)"></div>
        @error('period')<div class="pw-err">{{ $message }}</div>@enderror
        {{-- PcbRules::REVIEWED_THROUGH: the run's year is newer than the statutory rules in the code. Never blocks. --}}
        <div role="status" data-test="tax-rules-stale" x-show="period && Number(period.slice(0, 4)) > {{ \App\Services\Payroll\PcbRules::REVIEWED_THROUGH }}" x-cloak style="margin-top:8px;background:var(--amber-tint,#fff7e6);border:1px solid var(--amber);color:var(--ink);font-size:12.5px;border-radius:8px;padding:9px 12px;"
             x-text="t('The tax and statutory rules in AmanahKu were last checked for {{ \App\Services\Payroll\PcbRules::REVIEWED_THROUGH }}. PCB for ' + period.slice(0, 4) + ' will use the {{ \App\Services\Payroll\PcbRules::REVIEWED_THROUGH }} LHDN rules until they are updated. Ask your system administrator to check before you finalize.', 'Peraturan cukai dan berkanun dalam AmanahKu kali terakhir disemak untuk tahun {{ \App\Services\Payroll\PcbRules::REVIEWED_THROUGH }}. PCB bagi tahun ' + period.slice(0, 4) + ' akan menggunakan peraturan LHDN {{ \App\Services\Payroll\PcbRules::REVIEWED_THROUGH }} sehingga dikemas kini. Minta pentadbir sistem menyemak sebelum anda memuktamadkan.')"></div>
    </div>

    <div style="margin-bottom:18px;">
        <label class="pw-label" for="pw-kind" x-text="t('Payroll Cycle', 'Kitaran Gaji')">Payroll Cycle</label>
        <select id="pw-kind" name="kind" x-model="kind" class="pw-input uj-field" :style="kind === '' ? { color: 'var(--muted-soft)' } : {}">
            <option value="" disabled x-text="t('Select Payroll Cycle', 'Pilih Kitaran Gaji')">Select Payroll Cycle</option>
            <option value="bonus">Bonus (Bonus)</option>
            <option value="mid_month" x-text="t('Mid Month (MM)', 'Pertengahan Bulan (MM)')">Mid Month (MM)</option>
            <option value="monthly" x-text="t('Month End (ME)', 'Akhir Bulan (ME)')">Month End (ME)</option>
            <option value="final" x-text="t('Final Pay', 'Gaji Akhir')">Final Pay</option>
        </select>
        <div class="pw-err" x-show="errs.kind" x-text="errs.kind && t(...errs.kind)"></div>
        @error('kind')<div class="pw-err">{{ $message }}</div>@enderror
        <div x-show="kind === 'bonus'" style="margin-top:8px;">
            @include('partials.hint', ['en' => 'A bonus run pays only the individual transactions ticked "pay in the bonus run" for that month. It carries no salary, no allowances and no SOCSO/EIS, and its tax is worked out as additional remuneration on top of the monthly pay.', 'ms' => 'Run bonus hanya membayar transaksi individu yang ditanda "bayar dalam run bonus" bagi bulan itu. Tiada gaji, tiada elaun dan tiada PERKESO/SIP, dan cukainya dikira sebagai saraan tambahan di atas gaji bulanan.'])
        </div>
    </div>

    {{-- Mid Month: how the advance is worked out. Disabled (so not posted) for every other cycle. --}}
    <div x-show="kind === 'mid_month'" style="margin-bottom:18px;">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">
            <div>
                <label class="pw-label" for="pw-mm-basis" x-text="t('Mid Month Salary Calculation Based On', 'Pengiraan Gaji Pertengahan Bulan Berdasarkan')">Mid Month Salary Calculation Based On</label>
                <select id="pw-mm-basis" name="mid_month_basis" x-model="mmBasis" :disabled="kind !== 'mid_month'" @change="mmValue = mmBasis === 'cutoff' ? '15' : '50'" class="pw-input uj-field">
                    <option value="cutoff" x-text="t('Cutoff', 'Tarikh Potong')">Cutoff</option>
                    <option value="percentage" x-text="t('Percentage of Full Salary', 'Peratus Gaji Penuh')">Percentage of Full Salary</option>
                </select>
                @error('mid_month_basis')<div class="pw-err">{{ $message }}</div>@enderror
            </div>
            <div>
                <label class="pw-label" for="pw-mm-value" x-text="mmBasis === 'cutoff' ? t('Cutoff day of the month', 'Hari potong dalam bulan') : t('Percentage of full salary (%)', 'Peratus gaji penuh (%)')">Cutoff day of the month</label>
                <input id="pw-mm-value" name="mid_month_value" type="number" x-model="mmValue" :disabled="kind !== 'mid_month'" :min="1" :max="mmBasis === 'cutoff' ? 28 : 100" class="pw-input uj-field" />
                @error('mid_month_value')<div class="pw-err">{{ $message }}</div>@enderror
            </div>
        </div>
        @include('partials.hint', ['en' => 'Pays basic salary only as an advance: by calendar days up to the cutoff day, or a fixed percentage. No statutory deductions; the Month End run takes the advance back from net pay.', 'ms' => 'Membayar gaji pokok sahaja sebagai pendahuluan: mengikut hari kalendar sehingga hari potong, atau peratus tetap. Tiada potongan berkanun; run Akhir Bulan menolak semula pendahuluan daripada gaji bersih.'])
    </div>

    {{-- Final Pay: tick one or more leavers. One draft final pay run per person; select all takes the chosen month only. --}}
    <div x-show="kind === 'final'" style="margin-bottom:18px;" data-leaver-list>
        <div class="pw-label" id="pw-leavers-title" x-text="t('Leavers', 'Pekerja Berhenti')">Leavers</div>
        <div class="pw-lv" role="group" aria-labelledby="pw-leavers-title">
            <div class="pw-lv-head">
                <label class="pw-lv-all" :style="monthLeavers().length ? {} : { opacity: .55 }">
                    <input type="checkbox" :checked="allMonthOn()" :disabled="! monthLeavers().length" @change="toggleMonth($event.target.checked)" data-select-month>
                    <span x-text="t('Select all leaving in ' + monthName(period), 'Pilih semua yang berhenti dalam ' + monthName(period)) + ' (' + monthLeavers().length + ')'"></span>
                </label>
                <span class="pw-lv-count" role="status" data-leaver-count x-text="t(leaverIds.length + ' selected', leaverIds.length + ' dipilih')"></span>
            </div>
            <div x-show="leavers.length > 8" class="pw-lv-search">
                <input type="search" x-model="leaverQ" :placeholder="t('Search leavers...', 'Cari pekerja berhenti...')" :aria-label="t('Search leavers', 'Cari pekerja berhenti')" class="pw-input uj-field" style="height:36px;font-size:13px;">
            </div>
            <ul class="pw-lv-list">
                <template x-for="l in leaverRows()" :key="'lv' + l.id">
                    <li :data-reason="l.reason ? '' : null">
                        <label class="pw-lv-row">
                            <input type="checkbox" :checked="leaverPicked(l.id)" :disabled="!! l.reason" @change="toggleLeaver(l, $event.target.checked)" :aria-label="t('Pay final pay for', 'Bayar gaji akhir untuk') + ' ' + l.name">
                            <span class="pw-lv-who">
                                <span class="pw-lv-name" :title="l.name" x-text="l.name"></span>
                                <span class="pw-lv-sub" x-text="[l.staff_id, l.department].filter(Boolean).join(' · ')"></span>
                                @include('partials.payroll.process.leaver-flag', ['v' => 'l'])
                            </span>
                            <span class="pw-lv-when">
                                <span x-text="t('Last day ', 'Hari akhir ') + dayName(l.last_working_day)"></span>
                                <span class="pw-lv-month" :data-earlier="period && l.month < period ? '' : null" x-text="monthName(l.month) + (period && l.month < period ? t(' · earlier', ' · lebih awal') : '')"></span>
                            </span>
                        </label>
                    </li>
                </template>
                <li x-show="! leaverRows().length" class="pw-lv-empty" x-text="leavers.length ? (leaverQ || ! leaverRows(true).length ? t('No leaver matches.', 'Tiada pekerja berhenti yang sepadan.') : t('Everyone left is already in monthly payroll (below).', 'Semua yang berhenti sudah dalam gaji bulanan (di bawah).')) : t('No leavers with a last working day and no final pay yet.', 'Tiada pekerja berhenti yang ada hari kerja terakhir dan belum menerima gaji akhir.')"></li>
            </ul>
            {{-- Paid, or being paid, in the monthly run of their last month: not a fault and never a final pay
                 (the same days twice). Closed by default; a search that matches someone here opens it. --}}
            <div x-show="leavers.some(l => inMonthly(l))" x-data="{ openMonthly: false }" class="pw-lv-group" data-monthly-group>
                <button type="button" @click="openMonthly = ! openMonthly" :aria-expanded="(openMonthly || (!! leaverQ && leaverRows(true).length > 0)).toString()" aria-controls="pw-lv-monthly">
                    <span x-text="t('Already in monthly payroll', 'Sudah dalam gaji bulanan') + ' (' + leaverRows(true).length + ')'"></span>
                    <span aria-hidden="true" x-text="openMonthly || (leaverQ && leaverRows(true).length) ? '▴' : '▾'"></span>
                </button>
                <ul id="pw-lv-monthly" class="pw-lv-list" x-show="openMonthly || (leaverQ && leaverRows(true).length)" x-cloak style="border-top:1px solid var(--hairline);">
                    <template x-for="l in leaverRows(true)" :key="'lm' + l.id">
                        <li data-reason>
                            <div class="pw-lv-row" style="cursor:default;">
                                <span class="pw-lv-who">
                                    <span class="pw-lv-name" :title="l.name" x-text="l.name"></span>
                                    <span class="pw-lv-sub" x-text="[l.staff_id, l.department].filter(Boolean).join(' · ')"></span>
                                    @include('partials.payroll.process.leaver-flag', ['v' => 'l'])
                                </span>
                                <span class="pw-lv-when">
                                    <span x-text="t('Last day ', 'Hari akhir ') + dayName(l.last_working_day)"></span>
                                    <span class="pw-lv-month" x-text="monthName(l.month)"></span>
                                </span>
                            </div>
                        </li>
                    </template>
                </ul>
            </div>
        </div>
        {{-- Earlier months are ticked by hand and need a clear yes: that month may already be paid. --}}
        <div x-show="earlierPicked().length" x-cloak class="pw-lv-earlier" role="alert" data-earlier>
            <div style="font-weight:600;" x-text="t('Double pay risk', 'Risiko bayaran berganda')"></div>
            <div x-text="t(earlierPicked().map(l => l.name + ' (' + monthName(l.month) + ')').join(', ') + ' left before ' + monthName(period) + '. That month may already be paid, in a monthly run or by hand. A final pay now would pay it twice.', earlierPicked().map(l => l.name + ' (' + monthName(l.month) + ')').join(', ') + ' berhenti sebelum ' + monthName(period) + '. Bulan itu mungkin sudah dibayar, dalam run bulanan atau secara manual. Gaji akhir sekarang akan membayarnya dua kali.')"></div>
            <label style="display:flex;gap:8px;align-items:flex-start;margin-top:6px;font-weight:600;">
                <input type="checkbox" x-model="confirmEarlier" style="accent-color:var(--red);width:16px;height:16px;margin-top:1px;flex-shrink:0;" data-confirm-earlier>
                <span x-text="t('I have checked: they were not paid for that month yet.', 'Saya sudah semak: mereka belum dibayar bagi bulan itu.')"></span>
            </label>
        </div>
        <div class="pw-err" x-show="errs.leavers" x-text="errs.leavers && t(...errs.leavers)"></div>
        <div style="margin-top:8px;">
            @include('partials.hint', ['en' => 'One draft final pay run is made for each person ticked. The last month is paid by calendar days up to the last working day (EA s.18A). Each run is reviewed and finalised on its own.', 'ms' => 'Satu draf run gaji akhir dibuat bagi setiap orang yang ditanda. Bulan terakhir dibayar mengikut hari kalendar sehingga hari kerja terakhir (AK s.18A). Setiap run disemak dan dimuktamadkan sendiri.'])
        </div>
    </div>

    <div x-show="kind !== 'final'" style="margin-bottom:18px;">
        <label class="pw-label" for="pw-paydate" x-text="t('Payment Date', 'Tarikh Bayaran')">Payment Date</label>
        <input id="pw-paydate" name="payment_date" type="date" x-model="paymentDate" :disabled="kind === 'final'" class="pw-input uj-field" />
        @error('payment_date')<div class="pw-err">{{ $message }}</div>@enderror
        {{-- ITA s.25(1) (LHDN MTD spec 2027 p.17): pay is taxed in the year it is received, but
             PCB here follows the payroll month's year (PayrollController::pcbInputsFor). Never blocks. --}}
        <div role="status" data-test="pay-date-next-year" x-show="period && paymentDate && paymentDate.slice(0, 4) > period.slice(0, 4)" x-cloak style="margin-top:8px;background:var(--amber-tint,#fff7e6);border:1px solid var(--amber);color:var(--ink);font-size:12.5px;border-radius:8px;padding:9px 12px;"
             x-text="t('The pay date is in ' + (paymentDate || '').slice(0, 4) + ', after the ' + (period || '').slice(0, 4) + ' payroll month. LHDN taxes pay in the year it is received (Income Tax Act s.25(1)), but AmanahKu works out PCB as ' + (period || '').slice(0, 4) + ' pay. If you can, pay by 31 December; otherwise check the PCB with LHDN before you finalize.', 'Tarikh bayaran dalam tahun ' + (paymentDate || '').slice(0, 4) + ', selepas bulan gaji ' + (period || '').slice(0, 4) + '. LHDN mengenakan cukai ke atas gaji dalam tahun ia diterima (Akta Cukai Pendapatan s.25(1)), tetapi AmanahKu mengira PCB sebagai gaji ' + (period || '').slice(0, 4) + '. Jika boleh, bayar sebelum 31 Disember; jika tidak, semak PCB dengan LHDN sebelum anda memuktamadkan.')"></div>
    </div>
    {{-- Final Pay date: each person's last working day (EA s.20) or today; one date for all, or per person on Review. --}}
    <div x-show="kind === 'final'" style="margin-bottom:18px;" data-final-dates>
        <div class="pw-label" x-text="t('Payment Date', 'Tarikh Bayaran')">Payment Date</div>
        <div role="radiogroup" :aria-label="t('Payment Date', 'Tarikh Bayaran')" style="display:flex;gap:8px 18px;flex-wrap:wrap;font-size:13px;color:var(--ink);">
            <label style="display:inline-flex;gap:6px;align-items:center;"><input type="radio" value="last" :checked="payMode === 'last'" @change="setPayMode('last')" style="accent-color:var(--red);"><span x-text="t('Each person\'s last working day', 'Hari kerja terakhir setiap orang')"></span></label>
            <label style="display:inline-flex;gap:6px;align-items:center;"><input type="radio" value="today" :checked="payMode === 'today'" @change="setPayMode('today')" style="accent-color:var(--red);"><span x-text="t('Today', 'Hari ini')"></span></label>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">
            <input type="date" x-model="oneDate" class="pw-input uj-field" style="flex:1 1 180px;max-width:240px;" :aria-label="t('One date for everyone', 'Satu tarikh untuk semua')">
            <button type="button" class="pw-pillbtn" :disabled="! oneDate || ! leaverIds.length" @click="applyOneDate()" x-text="t('Use for everyone ticked', 'Guna untuk semua yang ditanda')"></button>
        </div>
        <div style="font-size:12px;color:var(--muted);margin-top:6px;" x-text="t('You can still change one person\'s date on Review.', 'Anda masih boleh menukar tarikh seseorang di Semak.')"></div>
    </div>

    {{-- What to include. Bonus and Mid Month pull nothing, so this is hidden for them. The master
         attendance tick is a screen control only: the posted pull_* fields are the same as before. --}}
    <div x-show="kind !== 'bonus' && kind !== 'mid_month'" style="margin-bottom:18px;">
        <div class="pw-label" x-text="t('What to include', 'Apa yang dimasukkan')">What to include</div>
        <div style="display:grid;gap:10px;">
            <div class="pw-card">
                <div class="pw-pull">
                    <label class="pw-pull-name">
                        <input type="checkbox" :checked="attendanceAll()" x-effect="$el.indeterminate = attendanceSome()" :aria-checked="attendanceSome() ? 'mixed' : String(attendanceAll())" @change="setAttendance($event.target.checked)" style="accent-color:var(--red);width:16px;height:16px;">
                        <span x-text="t('Pull Attendance Data', 'Tarik Data Kehadiran')">Pull Attendance Data</span>
                    </label>
                </div>
                <div style="font-size:12px;color:var(--muted);margin:2px 0 6px 24px;" x-text="t('Switches on the three below together. Untick one to leave it out.', 'Menghidupkan ketiga-tiga di bawah serentak. Nyahtanda satu untuk mengecualikannya.')"></div>
                <div style="display:grid;gap:4px;margin-left:24px;">
                    @foreach ([['overtime', 'Monthly Overtime Allowance', 'Elaun Kerja Lebih Masa Bulanan'], ['unpaid', 'Unpaid Leave', 'Cuti Tanpa Gaji'], ['absent', 'Days without clock in as unpaid', 'Hari tanpa clock in sebagai tanpa gaji']] as [$key, $en, $ms])
                        @include('partials.payroll.process.wizard-pull', compact('key', 'en', 'ms'))
                    @endforeach
                </div>
            </div>
            @foreach ([['fixed', 'Pull Monthly Allowance/Deduction', 'Tarik Elaun/Potongan Bulanan'], ['claims', 'Pull Claim Data', 'Tarik Data Tuntutan']] as [$key, $en, $ms])
                <div class="pw-card">@include('partials.payroll.process.wizard-pull', compact('key', 'en', 'ms'))</div>
            @endforeach
        </div>
        <div style="margin-top:8px;">
            @include('partials.hint', ['en' => 'Preview shows what would be pulled for this month, ticked or not. Anything left unticked stays waiting for the next run.', 'ms' => 'Lihat menunjukkan apa yang akan ditarik bagi bulan ini, ditanda atau tidak. Apa yang tidak ditanda kekal menunggu run seterusnya.'])
        </div>
    </div>

    <div style="margin-bottom:18px;">
        <label class="pw-label" for="pw-remarks" x-text="t('Remarks', 'Catatan')">Remarks</label>
        <textarea id="pw-remarks" name="remarks" x-model="remarks" maxlength="1000" rows="4" class="uj-field" style="width:100%;padding:10px 12px;border:1px solid var(--hairline);border-radius:8px;font-size:14px;outline:none;resize:vertical;"></textarea>
        @error('remarks')<div class="pw-err">{{ $message }}</div>@enderror
    </div>

    <div style="text-align:right;">
        <button type="button" class="uj-btn-primary" style="height:38px;padding:0 28px;font-size:13.5px;" @click="nextFromPeriod()" x-text="t('Next', 'Seterusnya')">Next</button>
    </div>
</div>
