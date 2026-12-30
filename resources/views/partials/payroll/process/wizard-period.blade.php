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

    <div x-show="kind === 'final'" style="margin-bottom:18px;">
        <label class="pw-label" for="pw-leaver" x-text="t('Leaver', 'Pekerja Berhenti')">Leaver</label>
        <select id="pw-leaver" name="employee_id" x-model="employeeId" :disabled="kind !== 'final'" @change="pickLeaver()" class="pw-input uj-field">
            <option value="" x-text="t('Choose an employee', 'Pilih pekerja')">Choose an employee</option>
            <template x-for="l in leavers" :key="l.id">
                <option :value="String(l.id)" :selected="String(l.id) === employeeId" x-text="l.name + (l.last_working_day ? ' · ' + l.last_working_day : '')"></option>
            </template>
        </select>
        <div class="pw-err" x-show="errs.employee_id" x-text="errs.employee_id && t(...errs.employee_id)"></div>
        @error('employee_id')<div class="pw-err">{{ $message }}</div>@enderror
        <div style="margin-top:8px;">
            @include('partials.hint', ['en' => 'Only staff with a last working day recorded and no final pay yet. The last month is paid by calendar days up to that date (EA s.18A) and the pay date defaults to the last working day (EA s.20).', 'ms' => 'Hanya staf yang ada tarikh kerja terakhir dan belum menerima gaji akhir. Bulan terakhir dibayar mengikut hari kalendar sehingga tarikh itu (AK s.18A) dan tarikh bayaran lalai ialah hari kerja terakhir (AK s.20).'])
        </div>
    </div>

    <div style="margin-bottom:18px;">
        <label class="pw-label" for="pw-paydate" x-text="t('Payment Date', 'Tarikh Bayaran')">Payment Date</label>
        <input id="pw-paydate" name="payment_date" type="date" x-model="paymentDate" class="pw-input uj-field" />
        @error('payment_date')<div class="pw-err">{{ $message }}</div>@enderror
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
