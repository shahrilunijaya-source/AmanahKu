{{-- Claim back tab — one claim, asked as three questions.

     The Leave screen's stepped form, ported to claims. Replaces the slide-over
     drawer: every rule the server enforces is stated at the step it applies to
     (mileage rate at the amount, medical cap against what is left, which types
     need a receipt), so a claim is either sendable or it says why it is not.

     Field names (type, amount, title, date, reason, receipt) are unchanged, so
     ClaimController@store is untouched.

     Params: $typeMeta, $medicalCap, $medicalRemaining, $approvalChain, $claimCutoff (null when payroll is off),
             $claimAgain (a declined claim of the viewer's own to start from, or null). --}}
@php
    // Per-type facts the form reasons about client-side. Every type needs a
    // receipt now, so only `capped` (medical, which spends the cap) varies.
    $applyMeta = [
        'expense' => ['capped' => false, 'mileage' => false],
        'mileage' => ['capped' => false, 'mileage' => true],
        'medical' => ['capped' => true,  'mileage' => false],
        'travel'  => ['capped' => false, 'mileage' => false],
        'other'   => ['capped' => false, 'mileage' => false],
    ];
    $typeLabels = [
        'expense' => ['Expense', 'Perbelanjaan', 'A receipted work expense — supplies, meals, parking.', 'Perbelanjaan kerja yang ada resit — bekalan, makan, letak kereta.'],
        'mileage' => ['Mileage', 'Mileage', 'Driving your own car or motorcycle for work. Enter the distance.', 'Memandu kereta atau motosikal sendiri untuk kerja. Masukkan jarak.'],
        'medical' => ['Medical', 'Perubatan', 'Clinic or pharmacy, against your yearly cap.', 'Klinik atau farmasi, dikira daripada had tahunan.'],
        'travel'  => ['Travel', 'Perjalanan', 'Flights, hotels and fares for a work trip.', 'Tiket, hotel dan tambang untuk perjalanan kerja.'],
        'other'   => ['Other', 'Lain-lain', 'Anything else. Add a note so finance can code it.', 'Apa-apa lagi. Tambah nota supaya finance boleh kod.'],
    ];
    // "Claim again" from a declined claim (claims.blade.php): its details fill the form.
    $again = $claimAgain ?? null;
    $verifierName = collect($approvalChain['verifiers'] ?? [])->first()?->name;
    $sendsTo = ($applySkipsVerification ?? false)
        ? ['en' => 'Goes straight to management for approval — no verify step for this role.',
            'ms' => 'Dihantar terus kepada pengurusan untuk kelulusan — tiada langkah pengesahan untuk peranan ini.']
        : ($verifierName
        ? ['en' => "Goes to {$verifierName} to verify, then management to approve.",
            'ms' => "Dihantar kepada {$verifierName} untuk sahkan, kemudian pengurusan untuk lulus."]
        : ['en' => 'Goes to your manager to verify, then management to approve.',
            'ms' => 'Dihantar kepada pengurus anda untuk sahkan, kemudian pengurusan untuk lulus.']);
@endphp

@php
    $medicalLast = \App\Models\Claim::medicalLastDate(app(\App\Tenancy\CurrentTenant::class)->get());
    $medicalLastMsg = $medicalLast ? [
        'en' => 'Medical receipts after '.\Illuminate\Support\Carbon::parse($medicalLast)->format('d/m/Y').' go to the medical panel.',
        'ms' => 'Resit perubatan selepas '.\Illuminate\Support\Carbon::parse($medicalLast)->format('d/m/Y').' ke panel perubatan.',
    ] : ['en' => '', 'ms' => ''];
    // Medical waits for confirmation (Employee::medicalClaimRefusal), for the person the claim is for.
    $medShut = $applyFor?->medicalClaimRefusal();
    $medFrom = $applyFor?->confirmed_at?->toDateString();
    $medFromMsg = $medFrom ? $applyFor->medicalClaimRefusal(\Illuminate\Support\Carbon::parse($medFrom)->subDay()->toDateString()) : null;
@endphp

@include('partials.on-behalf-picker', ['screen' => 'claims'])

<form id="apply-claims" method="post" action="{{ route('claims.store') }}" enctype="multipart/form-data" x-data="{
        meta: @js($applyMeta),
        cap: @js((float) $medicalCap),
        capLeft: @js((float) $medicalRemaining),
        rates: @js(\App\Models\Claim::currentMileageRates(app(\App\Tenancy\CurrentTenant::class)->get())),
        {{-- Medical receipts after this date (Y-m-d) go to the medical panel; null = no end. --}}
        medLast: @js($medicalLast),
        {{-- On probation medical is shut; once confirmed, receipts from this date (Y-m-d) only. --}}
        medShut: @js($medShut !== null),
        medFrom: @js($medShut ? null : $medFrom),
        date: @js(old('date', $again?->date?->toDateString() ?? now()->toDateString())),
        vehicle: @js(old('vehicle', $again?->vehicle ?? 'car')),
        sel: @js(old('type', $again?->type)),
        {{-- A missing receipt (or a claim filed again) opens on step 3, where the receipt goes. --}}
        step: @js($errors->has('receipt') || $again ? 3 : (old('type') ? 2 : 1)),
        amt: @js(old('amount') ? (float) old('amount') : (float) ($again?->amount ?? 0)),
        km: @js((string) old('distance_km', $again?->distance_km ?? '')),
        toll: @js((string) old('toll', $again?->toll ?? '')),
        parking: @js((string) old('parking', $again?->parking ?? '')),
        title: @js(old('title', $again?->title ?? '')),
        fileName: '',
        {{-- The receipt box turns red only once a send was refused for it; before that it just says what is needed. --}}
        receiptRefused: @js($errors->has('receipt')),

        t() { return this.sel ? this.meta[this.sel] : null; },
        open(n) { if (this.reachable(n)) this.step = n; },
        reachable(n) { return n === 1 || (n === 2 && this.sel) || (n === 3 && this.sel && this.amt > 0); },

        pick(id) { this.sel = id; this.amt = 0; this.km = ''; this.toll = ''; this.parking = ''; this.vehicle = 'car'; this.step = 2; },
        rate() { return this.rates[this.vehicle]; },
        /** km is kept to 1 decimal, as the server stores it, so both work out the same amount. */
        mileage() { return +((Math.round((parseFloat(this.km) || 0) * 10) / 10) * this.rate()).toFixed(2); },
        /** Mileage total: distance × the vehicle's rate, plus toll and parking. The server works it out the same way. */
        recalc() { const m = this.mileage(); this.amt = m ? +(m + (parseFloat(this.toll) || 0) + (parseFloat(this.parking) || 0)).toFixed(2) : 0; },
        setVehicle(v) { this.vehicle = v; this.recalc(); },
        setAmt(v) { this.amt = parseFloat(v) || 0; },

        money(v) { return 'RM ' + Number(v || 0).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
        overCap() { const m = this.t(); return m && m.capped ? Math.max(0, this.amt - this.capLeft) : 0; },
        capRemains() { return Math.max(0, this.capLeft - this.amt); },
        pct(v) { return this.cap ? Math.min(100, (v / this.cap) * 100) : 0; },
        capUsed() { return this.cap - this.capLeft; },

        /** Why Submit is refused, or '' when the claim is sendable. */
        blocker() {
            const m = this.t();
            if (!m) return 'type';
            if (!(this.amt > 0)) return 'amount';
            if (this.overCap() > 0) return 'over';
            if (this.sel === 'medical' && this.medShut) return 'medshut';
            if (this.sel === 'medical' && this.medFrom && this.date < this.medFrom) return 'medfrom';
            if (this.sel === 'medical' && this.medLast && this.date > this.medLast) return 'medlast';
            if (!this.title.trim()) return 'title';
            if (!this.fileName) return 'doc';
            return '';
        },
    }">
    @csrf
    <input type="hidden" name="type" :value="sel">

    {{-- A missing receipt alone is already said in step 3, next to the field, so not twice here. --}}
    @if ($errors->any() && ! ($errors->has('receipt') && $errors->count() === 1))
        <div class="uj-lv-note" data-tone="bad" style="margin:0 0 14px;">{{ $errors->first() }}</div>
    @endif

    {{-- Claims cut-off: which payroll this claim enters, before it is sent. --}}
    @if ($claimCutoff ?? null)
        @php
            $cut = $claimCutoff;
            $target = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $cut['period']);
            $dueMonth = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $cut['deadlinePeriod']);
            $alreadyRun = $cut['period'] !== $cut['deadlinePeriod'];
            $msFmt = fn ($d, string $f) => $d->copy()->locale('ms')->translatedFormat($f);
            $dayEn = \Illuminate\Support\Carbon::create(2000, 1, $cut['day'])->format('jS');
            $now = now()->setTimezone(\App\Support\ClaimPayroll::TIMEZONE);
            // Past this calendar month's cut-off: the next one is next month's.
            $pastCutoff = $cut['deadlinePeriod'] !== $now->format('Y-m');
            $lastCutoff = $now->copy()->startOfMonth()->addDays($cut['day'] - 1);
            $openEn = 'Claims close on the '.$dayEn.' of each month at 11:59pm. ';
            $openMs = 'Tuntutan ditutup pada '.$cut['day'].'hb setiap bulan, jam 11:59 malam. ';
            [$cutEn, $cutMs] = match (true) {
                $alreadyRun => [
                    'HR has already run the '.$dueMonth->format('F Y').' payroll, so this claim goes into the <b>'.$target->format('F Y').' payroll</b> once it is approved.',
                    'HR sudah memproses gaji '.$msFmt($dueMonth, 'F Y').', jadi tuntutan ini akan masuk <b>gaji '.$msFmt($target, 'F Y').'</b> selepas diluluskan.',
                ],
                $pastCutoff => [
                    $openEn.'Today is after '.$lastCutoff->format('j M').', so this claim goes into the <b>'.$target->format('F Y').' payroll</b> once it is approved. Next cut-off: '.$cut['deadline']->format('j M Y').'.',
                    $openMs.'Hari ini sudah lepas '.$msFmt($lastCutoff, 'j M').', jadi tuntutan ini akan masuk <b>gaji '.$msFmt($target, 'F Y').'</b> selepas diluluskan. Tarikh tutup seterusnya: '.$msFmt($cut['deadline'], 'j M Y').'.',
                ],
                default => [
                    $openEn.'Submit by '.$cut['deadline']->format('j M Y').', 11:59pm, and this claim goes into the <b>'.$target->format('F Y').' payroll</b> once it is approved.',
                    $openMs.'Hantar sebelum '.$msFmt($cut['deadline'], 'j M Y').', 11:59 malam, dan tuntutan ini akan masuk <b>gaji '.$msFmt($target, 'F Y').'</b> selepas diluluskan.',
                ],
            };
        @endphp
        <div class="uj-lv-note" data-tone="info" data-claim-cutoff style="margin:0 0 14px;display:flex;gap:10px;align-items:flex-start;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;margin-top:2px;" aria-hidden="true"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
            <span x-html="$store.ui.lang==='en' ? @js($cutEn) : @js($cutMs)">{!! $cutEn !!}</span>
        </div>
    @endif

    <div class="uj-lv-steps">
        {{-- 1 · which type. Medical carries its cap on the row. --}}
        <div class="uj-lv-step" :data-open="step === 1 ? '' : null" :data-done="sel ? '' : null">
            <button type="button" class="uj-lv-step-head" @click="open(1)">
                <span class="uj-lv-step-n">1</span>
                <span style="flex:1;min-width:0;">
                    <span class="uj-lv-step-q" x-text="$store.ui.lang==='en' ? 'What are you claiming for?' : 'Anda tuntut untuk apa?'">What are you claiming for?</span>
                    <span class="uj-lv-step-a" x-show="step !== 1" x-cloak
                          x-text="sel ? ({@foreach ($typeLabels as $k => $l) '{{ $k }}': ($store.ui.lang==='en' ? @js($l[0]) : @js($l[1])), @endforeach }[sel]) : ($store.ui.lang==='en' ? 'Not chosen yet' : 'Belum dipilih')"></span>
                </span>
                <span class="uj-lv-step-edit" x-show="step !== 1 && sel" x-cloak
                      x-text="$store.ui.lang==='en' ? 'Change' : 'Tukar'">Change</span>
            </button>
            <div class="uj-lv-fold"><div><div class="uj-lv-fold-in">
                <div class="uj-lv-types">
                    @foreach ($typeLabels as $slug => $l)
                        @php $tm = $typeMeta[$slug]; @endphp
                        @php $shut = $slug === 'medical' && $medShut; @endphp
                        <button type="button" class="uj-lv-type" :aria-pressed="sel === '{{ $slug }}'" @click="pick('{{ $slug }}')" @disabled($shut) @if ($shut) data-medical-shut style="opacity:.75;cursor:not-allowed;" @endif>
                            <span class="uj-lv-type-ico" style="background:{{ $tm['bg'] }};color:{{ $tm['tint'] }};">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $tm['icon'] }}"/></svg>
                            </span>
                            <span style="flex:1;min-width:0;">
                                <span class="uj-lv-type-n">{{ $l[0] }}</span>
                                <span class="uj-lv-type-d" x-text="$store.ui.lang==='en' ? @js($l[2]) : @js($l[3])">{{ $l[2] }}</span>
                                @if ($shut)
                                    <span class="uj-lv-type-d" style="display:block;margin-top:3px;color:var(--red);font-weight:500;" x-text="$store.ui.lang==='en' ? @js($medShut['en']) : @js($medShut['ms'])">{{ $medShut['en'] }}</span>
                                @elseif ($slug === 'medical' && $medicalLast)
                                    @php $lastDay = \Illuminate\Support\Carbon::parse($medicalLast); @endphp
                                    <span class="uj-lv-type-d" style="display:block;margin-top:3px;color:var(--ink);" x-text="$store.ui.lang==='en' ? @js('Receipts up to '.$lastDay->format('d/m/Y').' only. From '.$lastDay->copy()->addDay()->format('d/m/Y').', use the medical panel.') : @js('Resit sehingga '.$lastDay->format('d/m/Y').' sahaja. Mulai '.$lastDay->copy()->addDay()->format('d/m/Y').', guna panel perubatan.')">Receipts up to {{ $lastDay->format('d/m/Y') }} only. From {{ $lastDay->copy()->addDay()->format('d/m/Y') }}, use the medical panel.</span>
                                @endif
                            </span>
                            @if ($slug === 'medical' && ! $shut)
                                <span class="uj-lv-type-bal" @if ($medicalRemaining <= $medicalCap * 0.2) data-low @endif>
                                    <b>{{ number_format($medicalRemaining, 0) }}</b>
                                    <span x-text="$store.ui.lang==='en' ? 'RM left of cap' : 'RM baki had'">RM left of cap</span>
                                </span>
                            @endif
                            <svg class="uj-lv-tick" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 13l4 4L19 7"/></svg>
                        </button>
                    @endforeach
                </div>
            </div></div></div>
        </div>

        {{-- 2 · how much. Mileage is worked out; medical shows the cap. --}}
        <div class="uj-lv-step" :data-open="step === 2 ? '' : null" :data-locked="reachable(2) ? null : ''"
             :data-done="amt > 0 ? '' : null">
            <button type="button" class="uj-lv-step-head" @click="open(2)">
                <span class="uj-lv-step-n">2</span>
                <span style="flex:1;min-width:0;">
                    <span class="uj-lv-step-q" x-text="$store.ui.lang==='en' ? 'How much?' : 'Berapa?'">How much?</span>
                    <span class="uj-lv-step-a" x-show="step !== 2" x-cloak
                          x-text="amt > 0 ? (money(amt) + (t() && t().mileage && km ? ' · ' + (parseFloat(km)||0) + ' km' : '')) : '—'"></span>
                </span>
                <span class="uj-lv-step-edit" x-show="step !== 2 && amt > 0" x-cloak
                      x-text="$store.ui.lang==='en' ? 'Change' : 'Tukar'">Change</span>
            </button>
            <div class="uj-lv-fold"><div><div class="uj-lv-fold-in">
                {{-- Mileage helper — enter distance, the amount is worked out. --}}
                <div x-show="t() && t().mileage" x-cloak style="margin-bottom:14px;">
                    {{-- Unijaya pays RM 0.60/km for a car, RM 0.30/km for a motorcycle. --}}
                    <span class="uj-lv-field" x-text="$store.ui.lang==='en' ? 'Vehicle' : 'Kenderaan'">Vehicle</span>
                    <div class="uj-lv-half" style="margin-bottom:14px;">
                        <button type="button" :data-on="vehicle === 'car' ? '' : null" @click="setVehicle('car')"
                                x-text="$store.ui.lang==='en' ? 'Car' : 'Kereta'">Car</button>
                        <button type="button" :data-on="vehicle === 'motorcycle' ? '' : null" @click="setVehicle('motorcycle')"
                                x-text="$store.ui.lang==='en' ? 'Motorcycle' : 'Motosikal'">Motorcycle</button>
                    </div>
                    <input type="hidden" name="vehicle" :value="vehicle">

                    <div class="uj-lv-row2" style="margin-bottom:14px;">
                        <div>
                            <label class="uj-lv-field" for="cl-from" x-text="$store.ui.lang==='en' ? 'From' : 'Dari'">From</label>
                            <input class="uj-lv-in" id="cl-from" name="trip_from" maxlength="120" value="{{ old('trip_from', $again?->trip_from) }}"
                                   :required="t() && t().mileage" :placeholder="$store.ui.lang==='en' ? 'e.g. Office, Shah Alam' : 'cth. Pejabat, Shah Alam'">
                        </div>
                        <div>
                            <label class="uj-lv-field" for="cl-to" x-text="$store.ui.lang==='en' ? 'To' : 'Ke'">To</label>
                            <input class="uj-lv-in" id="cl-to" name="trip_to" maxlength="120" value="{{ old('trip_to', $again?->trip_to) }}"
                                   :required="t() && t().mileage" :placeholder="$store.ui.lang==='en' ? 'e.g. Client site, Klang' : 'cth. Tapak client, Klang'">
                        </div>
                    </div>
                    <label class="uj-lv-field">
                        <span x-text="$store.ui.lang==='en' ? 'Distance' : 'Jarak'">Distance</span>
                        <span class="uj-lv-opt" x-text="$store.ui.lang==='en' ? '— we work out the amount' : '— kami kira jumlahnya'"></span>
                    </label>
                    <div class="uj-cl-km">
                        <div class="uj-cl-km-in">
                            <input type="text" inputmode="decimal" name="distance_km" x-model="km" @input="recalc()" :required="t() && t().mileage" placeholder="0">
                            <span class="u">km</span>
                        </div>
                        <span class="uj-cl-km-rate" x-text="'× RM\u00a0' + rate().toFixed(2) + ' / km'">× RM&nbsp;0.60 / km</span>
                    </div>

                    <div class="uj-lv-row2" style="margin-top:14px;">
                        <div>
                            <label class="uj-lv-field" for="cl-toll">
                                <span x-text="$store.ui.lang==='en' ? 'Toll (RM)' : 'Tol (RM)'">Toll (RM)</span>
                                <span class="uj-lv-opt" x-text="$store.ui.lang==='en' ? '— optional' : '— pilihan'"></span>
                            </label>
                            <input class="uj-lv-in" id="cl-toll" name="toll" type="number" step="0.01" min="0" x-model="toll" @input="recalc()" placeholder="0.00">
                        </div>
                        <div>
                            <label class="uj-lv-field" for="cl-parking">
                                <span x-text="$store.ui.lang==='en' ? 'Parking (RM)' : 'Parking (RM)'">Parking (RM)</span>
                                <span class="uj-lv-opt" x-text="$store.ui.lang==='en' ? '— optional' : '— pilihan'"></span>
                            </label>
                            <input class="uj-lv-in" id="cl-parking" name="parking" type="number" step="0.01" min="0" x-model="parking" @input="recalc()" placeholder="0.00">
                        </div>
                    </div>
                </div>

                <label class="uj-lv-field">
                    <span x-show="!t() || !t().mileage" x-text="$store.ui.lang==='en' ? 'Amount on the receipt' : 'Jumlah pada resit'">Amount on the receipt</span>
                    <span x-show="t() && t().mileage" x-cloak x-text="$store.ui.lang==='en' ? 'Amount — worked out for you' : 'Jumlah — dikira untuk anda'"></span>
                </label>
                <div class="uj-cl-amount">
                    <span class="cur">RM</span>
                    <input name="amount" type="number" step="0.01" min="0.01" x-model="amt" @input="setAmt($event.target.value)"
                           :readonly="t() && t().mileage" required placeholder="0.00">
                </div>

                {{-- Medical cap reckoning, in the same idiom as the leave balance bar. --}}
                <div class="uj-lv-reckon" x-show="t() && t().capped" x-cloak>
                    <div class="uj-lv-reckon-top">
                        <span class="uj-lv-reckon-n" x-text="money(amt)">RM 0.00</span>
                        <span class="uj-lv-reckon-w" x-text="$store.ui.lang==='en' ? 'of your medical cap' : 'daripada had perubatan'"></span>
                    </div>
                    <div class="uj-lv-bar">
                        <i data-k="used" :style="'width:' + pct(capUsed()) + '%'"></i>
                        <i data-k="want" :style="'width:' + pct(Math.min(amt, capLeft)) + '%'"></i>
                    </div>
                    <div class="uj-lv-legend">
                        <span><s style="background:#c6c2b6;"></s><b x-text="money(capUsed())"></b> <span x-text="$store.ui.lang==='en' ? 'used' : 'guna'">used</span></span>
                        <span><s style="background:var(--red);"></s><b x-text="money(amt)"></b> <span x-text="$store.ui.lang==='en' ? 'this claim' : 'tuntutan ini'">this claim</span></span>
                        <span><s style="background:var(--shelf);"></s><b x-text="money(capRemains())"></b> <span x-text="$store.ui.lang==='en' ? 'would remain' : 'akan berbaki'">would remain</span></span>
                    </div>
                </div>

                {{-- Mileage breakdown, and the one hard error we can call — over cap. --}}
                <div class="uj-lv-note" data-tone="info" x-show="t() && t().mileage && amt > 0" x-cloak
                     x-text="(parseFloat(km)||0) + ' km × RM ' + rate().toFixed(2) + ' = ' + money(mileage()) + ((parseFloat(toll)||0) + (parseFloat(parking)||0) > 0 ? ' + ' + money((parseFloat(toll)||0) + (parseFloat(parking)||0)) + ($store.ui.lang==='en' ? ' toll and parking = ' : ' tol dan parking = ') + money(amt) : '') + ($store.ui.lang==='en' ? '. Keep any toll or parking receipts.' : '. Simpan resit tol atau letak kereta.')"></div>
                <div class="uj-lv-note" data-tone="bad" x-show="overCap() > 0" x-cloak
                     x-text="$store.ui.lang==='en'
                        ? 'That is ' + money(overCap()) + ' over your medical cap for the year. The excess is not reimbursed.'
                        : 'Itu ' + money(overCap()) + ' melebihi had perubatan tahun ini. Lebihan tidak dibayar balik.'"></div>

                <div style="margin-top:14px;">
                    <button type="button" class="uj-btn-ghost" style="height:36px;padding:0 15px;font-size:var(--t-sm);"
                            :disabled="!(amt > 0) || overCap() > 0" @click="open(3)"
                            x-text="$store.ui.lang==='en' ? 'Next' : 'Seterusnya'">Next</button>
                </div>
            </div></div></div>
        </div>

        {{-- 3 · the details and receipt. --}}
        <div class="uj-lv-step" :data-open="step === 3 ? '' : null" :data-locked="reachable(3) ? null : ''">
            <button type="button" class="uj-lv-step-head" @click="open(3)">
                <span class="uj-lv-step-n">3</span>
                <span style="flex:1;min-width:0;">
                    <span class="uj-lv-step-q" x-text="$store.ui.lang==='en' ? 'The details' : 'Butiran'">The details</span>
                    <span class="uj-lv-step-a" x-show="step !== 3" x-cloak
                          x-text="title.trim() ? title : ($store.ui.lang==='en' ? 'Receipt still needed' : 'Resit masih diperlukan')"></span>
                </span>
            </button>
            <div class="uj-lv-fold"><div><div class="uj-lv-fold-in">
                <label class="uj-lv-field" for="cl-title" x-text="$store.ui.lang==='en' ? 'What was it for?' : 'Untuk apa?'">What was it for?</label>
                <input class="uj-lv-in" id="cl-title" name="title" x-model="title" required maxlength="255"
                       :placeholder="$store.ui.lang==='en' ? 'e.g. Client visit — mileage to Klang' : 'cth. Lawatan client — mileage ke Klang'">

                <div class="uj-lv-row2" style="margin-top:14px;">
                    <div>
                        <label class="uj-lv-field" for="cl-date" x-text="$store.ui.lang==='en' ? 'Date' : 'Tarikh'">Date</label>
                        <input class="uj-lv-in" id="cl-date" name="date" type="date" required x-model="date" :max="sel === 'medical' && medLast ? medLast : null" :min="sel === 'medical' && medFrom ? medFrom : null" value="{{ old('date', $again?->date?->toDateString() ?? now()->toDateString()) }}">
                    </div>
                    <div>
                        <label class="uj-lv-field" for="cl-reason">
                            <span x-text="$store.ui.lang==='en' ? 'Notes' : 'Nota'">Notes</span>
                            <span class="uj-lv-opt" x-text="$store.ui.lang==='en' ? '— optional' : '— pilihan'"></span>
                        </label>
                        <input class="uj-lv-in" id="cl-reason" name="reason" value="{{ old('reason', $again?->reason) }}"
                               :placeholder="$store.ui.lang==='en' ? 'Anything finance should know' : 'Apa-apa untuk finance'">
                    </div>
                </div>

                @if ($medFromMsg && ! $medShut)
                    <div class="uj-lv-note" data-tone="bad" data-medical-from x-show="blocker() === 'medfrom'" x-cloak style="margin-top:10px;"
                         x-text="$store.ui.lang==='en' ? @js($medFromMsg['en']) : @js($medFromMsg['ms'])">{{ $medFromMsg['en'] }}</div>
                @endif

                <div style="margin-top:16px;">
                    <label class="uj-lv-field">
                        <span x-text="$store.ui.lang==='en' ? 'Receipt' : 'Resit'">Receipt</span>
                        <span class="uj-lv-req" x-text="$store.ui.lang==='en' ? 'Required' : 'Wajib'">Required</span>
                    </label>
                    <div class="uj-lv-file">
                        <input type="file" name="receipt" accept=".pdf,.jpg,.jpeg,.png" required
                               @change="fileName = $event.target.files.length ? $event.target.files[0].name : ''">
                    </div>
                    <div class="uj-lv-note" data-tone="bad" data-receipt-note="refused" x-show="!fileName && receiptRefused" x-cloak
                         x-text="$store.ui.lang==='en'
                            ? 'A receipt is required — you cannot submit this claim without one.'
                            : 'Resit diperlukan — tuntutan ini tidak boleh dihantar tanpanya.'"></div>
                    <div class="uj-lv-note" data-receipt-note="needed" x-show="!fileName && !receiptRefused" x-cloak
                         style="background:var(--canvas);border-color:var(--hairline-soft);color:var(--body);"
                         x-text="$store.ui.lang==='en'
                            ? 'Attach the receipt or supporting document for this claim.'
                            : 'Lampirkan resit atau dokumen sokongan untuk tuntutan ini.'"></div>
                    <div class="uj-lv-note" data-tone="info" x-show="fileName" x-cloak
                         x-text="$store.ui.lang==='en'
                            ? 'Only you, your manager and finance can open it.'
                            : 'Hanya anda, pengurus anda dan finance boleh membukanya.'"></div>
                    <p style="font-size:var(--t-sm);color:var(--muted);margin:8px 0 0;line-height:1.5;"
                       x-text="$store.ui.lang==='en' ? 'PDF or photo, up to 8 MB.' : 'PDF atau gambar, sehingga 8 MB.'"></p>
                </div>
            </div></div></div>
        </div>
    </div>

    {{-- Who signs this off — the two-step chain, shown up front so the claimant knows
         who verifies and who approves before submitting. Compact strip, no tall heading. --}}
    <div style="margin-top:22px;padding:14px 16px;border:1px solid var(--hairline-soft);border-radius:12px;background:var(--canvas);">
        <div style="font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.03em;margin-bottom:11px;">
            <span x-text="$store.ui.lang==='en' ? 'Who approves this claim' : 'Siapa luluskan tuntutan ini'">Who approves this claim</span>
        </div>
        @include('partials.approval-chain', ['compact' => true])
    </div>

    {{-- The whole claim as one sentence, and the only place it can be sent from. --}}
    <div class="uj-lv-commit">
        <span class="uj-lv-commit-t">
            <b x-text="amt > 0 && t()
                ? (money(amt) + ($store.ui.lang==='en' ? ' claim' : ' tuntutan'))
                : ($store.ui.lang==='en' ? 'Pick what you are claiming for' : 'Pilih apa yang anda tuntut')"></b>
            <span x-text="{
                    type: $store.ui.lang==='en' ? 'Nothing is sent until you press Submit.' : 'Tiada apa dihantar sehingga anda tekan Hantar.',
                    amount: $store.ui.lang==='en' ? 'Enter how much you are claiming.' : 'Masukkan jumlah tuntutan anda.',
                    over: $store.ui.lang==='en' ? 'Over your medical cap.' : 'Melebihi had perubatan.',
                    medlast: $store.ui.lang==='en' ? @js($medicalLastMsg['en']) : @js($medicalLastMsg['ms']),
                    medshut: $store.ui.lang==='en' ? @js($medShut['en'] ?? '') : @js($medShut['ms'] ?? ''),
                    medfrom: $store.ui.lang==='en' ? @js($medFromMsg['en'] ?? '') : @js($medFromMsg['ms'] ?? ''),
                    title: $store.ui.lang==='en' ? 'Add what it was for in step 3.' : 'Nyatakan untuk apa di langkah 3.',
                    doc: $store.ui.lang==='en' ? 'Attach the receipt to send this.' : 'Lampirkan resit untuk hantar.',
                    '': $store.ui.lang==='en' ? @js($sendsTo['en']) : @js($sendsTo['ms']),
                }[blocker()]"></span>
        </span>
        <button type="submit" class="uj-btn-primary" style="height:44px;padding:0 22px;" :disabled="!!blocker()">
            <span x-text="$store.ui.lang==='en' ? 'Submit claim' : 'Hantar tuntutan'">Submit claim</span>
        </button>
    </div>
</form>
