{{-- Shared add/edit form for a leave type, asked as four questions with a live example
     beside it. Expects $type (or null for a new one), $allLeaveTypes (for "taken from"),
     $action. Posts exactly the fields LeaveSetupController::validateType has always read,
     so a type opened and saved untouched saves the same values back. --}}
@php
    $lt = $type ?? null;
    $cfg = \App\Support\LeaveTypeForm::state($lt, $allLeaveTypes, $errors->any());
    $formKey = $cfg['key'];
    $mine = old('_form') === $formKey;
    $uid = 'lt'.$formKey;
    $inp = 'height:38px;padding:0 11px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;background:#fff;color:var(--ink);';
    $num6 = $inp.'width:72px;font-family:var(--font-mono);text-align:right;';
@endphp

@once
<style>
    .lts-wrap { display: grid; grid-template-columns: minmax(0, 1fr) minmax(240px, 320px); grid-template-areas: "main ex" "save ex"; gap: 0 22px; align-items: start; }
    .lts-main { grid-area: main; min-width: 0; }
    .lts-save { grid-area: save; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
    .lts-nowrap { display: inline-flex; align-items: center; gap: 8px; white-space: nowrap; }
    .lts-ex { grid-area: ex; position: sticky; top: 12px; background: var(--canvas); border: 1px solid var(--hairline-soft); border-radius: 10px; padding: 14px 16px; }
    .lts-q { border: 0; padding: 0; margin: 0 0 20px; min-width: 0; }
    .lts-q > legend { padding: 0; margin-bottom: 9px; font-size: 13.5px; font-weight: 600; color: var(--ink); }
    .lts-step { display: grid; grid-template-columns: auto auto 1fr auto; align-items: center; gap: 6px 10px; padding: 8px 0; border-top: 1px solid var(--hairline-soft); }
    .lts-step:first-of-type { border-top: 0; }
    .lts-step .lts-range { grid-column: 3; font-size: 12px; color: var(--muted); }
    .lts-err { display: block; grid-column: 1 / -1; font-size: 12px; color: var(--error); margin-top: 2px; }
    .lts-choice { display: flex; gap: 9px; align-items: flex-start; font-size: 13px; color: var(--ink); cursor: pointer; padding: 6px 0; }
    .lts-choice input[type=radio], .lts-choice input[type=checkbox] { width: 16px; height: 16px; margin-top: 1px; accent-color: var(--red); flex-shrink: 0; }
    .lts-link { background: none; border: 0; padding: 0; font-size: 12.5px; color: var(--red); cursor: pointer; font-weight: 500; }
    .lts-link:hover { text-decoration: underline; }
    .lts-x { width: 30px; height: 30px; border: 1px solid var(--hairline); border-radius: 7px; background: #fff; color: var(--muted); cursor: pointer; display: flex; align-items: center; justify-content: center; }
    .lts-x:hover { color: var(--error); border-color: var(--error); }
    .lts-adv-btn { display: flex; align-items: center; gap: 8px; width: 100%; background: none; border: 0; padding: 10px 0; cursor: pointer; text-align: left; font-size: 13.5px; font-weight: 600; color: var(--ink); }
    @media (max-width: 900px) {
        .lts-wrap { grid-template-columns: minmax(0, 1fr); grid-template-areas: "main" "ex" "save"; }
        .lts-ex { position: static; margin-bottom: 16px; }
    }
    @media (max-width: 480px) {
        .lts-step { grid-template-columns: auto auto 1fr auto; }
        .lts-step .lts-range { grid-column: 1 / -1; grid-row: 2; }
    }
</style>
<script>
    /**
     * Leave type form: plain questions over the same posted fields. The example and the
     * errors are worked out here, in the browser; the server checks everything again.
     */
    (() => {
        const register = () => Alpine.data('leaveTypeForm', (cfg) => ({
            ...cfg,
            mode: cfg.tiers.length ? 'steps' : 'flat',
            adv: false, affected: null, affectedYear: null, kept: 0, initial: null, dirty: false, timer: null,
            t(en, ms) { return this.$store.ui.lang === 'en' ? en : ms; },
            n(v) { return v === '' || v === null || isNaN(Number(v)) ? '' : String(Number(Number(v).toFixed(2))); },
            init() {
                this.$nextTick(() => {
                    this.initial = this.serial();
                    // Any edit, typed or by a button, re-reads the form after the DOM catches up.
                    Alpine.effect(() => {
                        JSON.stringify([this.name, this.ent, this.tiers, this.carry, this.cf, this.notice, this.accrual, this.from, this.attach, this.unplanned, this.hr, this.cal, this.mode]);
                        this.$nextTick(() => this.changed());
                    });
                });
            },
            serial() { return new URLSearchParams(new FormData(this.$refs.form)).toString(); },
            changed() {
                this.dirty = this.serial() !== this.initial;
                if (! this.previewUrl) return;
                clearTimeout(this.timer);
                if (! this.dirty) { this.affected = null; return; }
                this.timer = setTimeout(() => this.preview(), 400);
            },
            /** The affected count is a nicety: any failure just hides it, and Save never waits for it. */
            async preview() {
                try {
                    const res = await fetch(this.previewUrl, { method: 'POST', body: new FormData(this.$refs.form), headers: { Accept: 'application/json' } });
                    if (! res.ok) { this.affected = null; return; }
                    const json = await res.json();
                    this.affected = this.dirty ? json.staff : null;
                    this.kept = this.dirty ? (json.kept ?? 0) : 0;
                    this.affectedYear = json.year;
                } catch (e) { this.affected = null; }
            },
            get ownsDays() { return ! this.unpaid && ! this.hr && this.from === ''; },
            get sourceName() { const s = this.types.find(x => x.id === this.from); return s ? this.t(s.en, s.ms) : ''; },
            get cfPost() { return this.carry === 'carry' ? this.cf : (this.cfZero ? '0' : ''); },
            addStep() {
                if (this.mode === 'flat') {
                    this.mode = 'steps';
                    this.tiers = [{ years: '0', days: this.ent }, { years: '5', days: '' }];
                } else {
                    const last = Number(this.tiers[this.tiers.length - 1].years) || 0;
                    this.tiers.push({ years: String(last + 5), days: '' });
                }
                this.$nextTick(() => this.$root.querySelector(`[data-step-years="${this.tiers.length - 1}"]`)?.focus());
            },
            /**
             * The first row (from 0 years) always stays, with its own days: it is the rule from
             * the rules year on. The "only for this year" figure never takes its place, so the
             * two stay apart however rows are added and removed.
             */
            removeStep(i) {
                if (i === 0) return;
                // Taken now: the clicked row, and the magics bound to it, are gone after the splice.
                const root = this.$root;
                this.tiers.splice(i, 1);
                this.$nextTick(() => root.querySelector('[data-add-step]')?.focus());
            },
            /** A row with something wrong in it, or next to a wrong row, has no range hint. */
            rowBad(i) { return this.rowErrors[i] !== undefined; },
            range(i) {
                if (this.rowBad(i) || this.rowBad(i + 1)) return '';
                const from = Number(this.tiers[i].years), next = this.tiers[i + 1];
                if (! next) return this.t(`${from} years and over`, `${from} tahun ke atas`);
                return this.t(`${from} to ${Number(next.years)} years`, `${from} hingga ${Number(next.years)} tahun`);
            },
            /** Row problems, found as soon as they exist, keyed by row: a blank box in a row is
             *  marked straight away, so the example never reads a blank as 0 days. */
            get rowErrors() {
                const bad = {};
                if (! this.ownsDays || this.mode !== 'steps') return bad;
                this.tiers.forEach((s, i) => {
                    if (i > 0) {
                        const y = s.years === '' ? null : Number(s.years);
                        const before = this.tiers.slice(0, i).map(p => Number(p.years));
                        if (y === null) bad[i] = { ...bad[i], y: this.t('Enter the years of service.', 'Isi tahun khidmat.') };
                        else if (! Number.isInteger(y) || y < 1 || y > 60) bad[i] = { ...bad[i], y: this.t('Use whole years from 1 to 60.', 'Guna tahun penuh dari 1 hingga 60.') };
                        else if (before.includes(y)) bad[i] = { ...bad[i], y: this.t(`${y} years is already a row above.`, `${y} tahun sudah ada di baris atas.`) };
                        else if (y < before[before.length - 1]) bad[i] = { ...bad[i], y: this.t(`Must be more than ${before[before.length - 1]} years, the row above.`, `Mesti lebih daripada ${before[before.length - 1]} tahun, baris di atas.`) };
                    }
                    if (s.days === '') bad[i] = { ...bad[i], d: this.t('Enter the days.', 'Isi bilangan hari.') };
                    else if (Number(s.days) < 0 || Number(s.days) > 366 || (Number(s.days) * 2) % 1 !== 0) bad[i] = { ...bad[i], d: this.t('Use 0 to 366, in half days.', 'Guna 0 hingga 366, dalam setengah hari.') };
                });
                return bad;
            },
            /** Errors keyed by field: shown beside it, in plain words, in both languages. */
            get errors() {
                const e = {}, show = this.tried;
                if (show && this.name.trim() === '') e.name = this.t('Give the leave type a name.', 'Beri nama jenis cuti ini.');
                if (this.ownsDays && this.mode === 'flat' && show && this.ent === '') e.ent = this.t('Enter the number of days, 0 or more.', 'Isi bilangan hari, 0 atau lebih.');
                Object.entries(this.rowErrors).forEach(([i, r]) => {
                    if (r.y) e['y' + i] = r.y;
                    if (r.d) e['d' + i] = r.d;
                });
                if (this.ownsDays && this.carry === 'carry' && (this.cf === '' || Number(this.cf) <= 0)) { if (show || this.cf !== '') e.cf = this.t('Enter how many days may carry, more than 0.', 'Isi berapa hari boleh dibawa, lebih daripada 0.'); }
                if (this.notice !== '' && (! Number.isInteger(Number(this.notice)) || Number(this.notice) < 0 || Number(this.notice) > 365)) e.notice = this.t('Use whole days from 0 to 365.', 'Guna hari penuh dari 0 hingga 365.');
                return e;
            },
            submit(ev) {
                this.tried = true;
                this.$nextTick(() => {
                    const first = Object.keys(this.errors)[0];
                    if (! first) { this.$refs.form.submit(); return; }
                    if (['accrual'].includes(first)) this.adv = true;
                    this.$nextTick(() => {
                        const el = this.$root.querySelector(`[data-err="${first}"]`);
                        if (! el) return;
                        // Centred, so the message under the field is on screen too, phone included.
                        el.scrollIntoView({ block: 'center', behavior: 'instant' });
                        el.focus({ preventScroll: true });
                    });
                });
            },
            /** Worked examples in sentences, from what is on the form right now. */
            get example() {
                const out = [], d = (v) => this.n(v), next = this.year + 1;
                if (Object.keys(this.rowErrors).length) return [this.t('Fix the marked rows first.', 'Betulkan baris yang bertanda dahulu.')];
                // A blank box is not 0 days: say so rather than show a number.
                if (this.ownsDays && this.mode === 'flat' && this.ent === '') return [this.t('Fill in the days a year first.', 'Isi bilangan hari setahun dahulu.')];
                if (this.unpaid) {
                    out.push(this.t('Days taken are not paid. There is no quota to run out.', 'Hari yang diambil tidak dibayar gaji. Tiada kuota untuk habis.'));
                } else if (this.hr) {
                    out.push(this.t('Staff have no days until HR grants some on the Replacement tab, for example 1 day for a Saturday worked.', 'Staf tiada hari sehingga HR memberi di tab Cuti ganti, contohnya 1 hari kerana bekerja hari Sabtu.'));
                } else if (this.from !== '') {
                    out.push(this.t(`Staff take 2 days: 2 days come off their ${this.sourceName} balance.`, `Staf ambil 2 hari: 2 hari dikurangkan daripada baki ${this.sourceName}.`));
                    if (this.unplanned) out.push(this.t(`With 1 day of ${this.sourceName} left, the second day is unpaid.`, `Jika baki ${this.sourceName} tinggal 1 hari, hari kedua tanpa gaji.`));
                } else {
                    if (this.mode === 'flat') {
                        out.push(this.t(`Every staff member: ${d(this.ent) || 0} days a year.`, `Semua staf: ${d(this.ent) || 0} hari setahun.`));
                    } else {
                        const yr = Math.max(next, this.rulesFrom);
                        const lines = this.tiers.map((s, i) => {
                            const from = Number(s.years) || 0, nx = this.tiers[i + 1];
                            const ex = nx ? from + Math.ceil((Number(nx.years) - from) / 2) : from + 1;
                            return this.t(`Staff with ${ex} ${ex === 1 ? 'year\'s' : 'years\''} service: ${d(s.days) || 0} days.`, `Staf ${ex} tahun: ${d(s.days) || 0} hari.`);
                        });
                        // One row from 0 is one number for everyone from that year.
                        out.push(this.tiers.length === 1
                            ? this.t(`In ${yr}: everyone ${d(this.tiers[0].days) || 0} days.`, `Pada ${yr}: semua staf ${d(this.tiers[0].days) || 0} hari.`)
                            : this.t(`In ${yr}: `, `Pada ${yr}: `) + lines.join(' '));
                        if (this.year < this.rulesFrom) out.push(this.t(`In ${this.year}: everyone ${d(this.ent) || 0} days.`, `Pada ${this.year}: semua staf ${d(this.ent) || 0} hari.`));
                    }
                    if (Number(this.accrual) > 0) out.push(this.t(`Days are earned ${d(this.accrual)} a month: ${d(this.accrual * 3)} after 3 months.`, `Hari diperoleh ${d(this.accrual)} sebulan: ${d(this.accrual * 3)} selepas 3 bulan.`));
                    const cf = Number(this.cf);
                    if (this.carry === 'carry' && cf > 0) {
                        const left = cf < 10 ? 10 : cf + 3;
                        out.push(this.t(`${d(left)} days left on 31 Dec: ${d(cf)} carry to ${next}, ${d(left - cf)} lapse.`, `Baki ${d(left)} hari pada 31 Dis: ${d(cf)} dibawa ke ${next}, ${d(left - cf)} hangus.`));
                    } else {
                        out.push(this.t(`10 days left on 31 Dec: all 10 lapse on 1 Jan ${next}.`, `Baki 10 hari pada 31 Dis: semua 10 hangus pada 1 Jan ${next}.`));
                    }
                }
                if (this.unplanned) {
                    out.push(this.t('Can be applied for on the day itself.', 'Boleh dimohon pada hari itu juga.'));
                } else if (Number(this.notice) > 0) {
                    out.push(this.t(`Apply at least ${Number(this.notice)} ${Number(this.notice) === 1 ? 'day' : 'days'} before.`, `Mohon sekurang-kurangnya ${Number(this.notice)} hari lebih awal.`));
                }
                if (this.attach) out.push(this.t('A certificate or proof is attached when applying.', 'Sijil atau bukti dilampirkan semasa memohon.'));
                if (this.cal) out.push(this.t('Fri to Mon counts as 4 days, the weekend included.', 'Jumaat hingga Isnin dikira 4 hari, termasuk hujung minggu.'));

                return out;
            },
            /** One line under the closed Advanced section, only when something there is not the default. */
            get advSummary() {
                const out = [];
                if (Number(this.accrual) > 0) out.push(this.t(`earned ${this.n(this.accrual)} a month`, `diperoleh ${this.n(this.accrual)} sebulan`));
                if (this.hr) out.push(this.t('quota given by HR', 'kuota diberi HR'));
                if (this.cal) out.push(this.t('counts every calendar day', 'kira setiap hari kalendar'));
                if (this.ownsDays && this.mode === 'steps' && this.year < this.rulesFrom) out.push(this.t(`${this.year}: ${this.n(this.ent) || 0} days`, `${this.year}: ${this.n(this.ent) || 0} hari`));
                return out.join(' · ');
            },
        }));
        window.Alpine ? register() : document.addEventListener('alpine:init', register);
    })();
</script>
@endonce

<div x-data="leaveTypeForm(@js($cfg))">
<form method="post" action="{{ $action }}" x-ref="form" @submit.prevent="submit($event)" novalidate>
    @csrf
    <input type="hidden" name="_form" value="{{ $formKey }}" />
    <input type="hidden" name="entitlement" :value="ent" value="{{ $cfg['ent'] }}" />
    <input type="hidden" name="max_carry_forward" :value="cfPost" />

    <div class="lts-wrap">
        <div class="lts-main">
            <div style="margin-bottom:18px;max-width:420px;">
                <label for="{{ $uid }}-name" style="display:block;font-size:12.5px;font-weight:500;color:var(--ink);margin-bottom:5px;" x-text="t('Name', 'Nama')">Name</label>
                <input id="{{ $uid }}-name" name="name" required maxlength="80" x-model="name" data-err="name" class="uj-field" placeholder="Annual"
                       :aria-invalid="!! errors.name" aria-describedby="{{ $uid }}-name-err" style="{{ $inp }}width:100%;" />
                <span id="{{ $uid }}-name-err" class="lts-err" x-show="errors.name" x-text="errors.name"></span>
                @if ($mine) @error('name')<span class="lts-err" x-show="! errors.name">{{ $message }}</span>@enderror @endif
            </div>

            {{-- 1. How many days a year? --}}
            <fieldset class="lts-q">
                <legend x-text="t('How many days a year?', 'Berapa hari setahun?')">How many days a year?</legend>
                <template x-if="unpaid">
                    <p style="margin:0;font-size:13px;color:var(--muted);" x-text="t('Unpaid leave has no quota: staff can take it whenever it is approved.', 'Cuti tanpa gaji tiada kuota: staf boleh mengambilnya bila diluluskan.')"></p>
                </template>
                <template x-if="! unpaid && hr">
                    <p style="margin:0;font-size:13px;color:var(--muted);" x-text="t('None of its own: HR grants the days on the Replacement tab.', 'Tiada hari sendiri: HR memberi hari di tab Cuti ganti.')"></p>
                </template>
                <template x-if="! unpaid && ! hr && from !== ''">
                    <p style="margin:0;font-size:13px;color:var(--muted);" x-text="t('None of its own: it is taken from the ' + sourceName + ' balance (see How staff apply).', 'Tiada hari sendiri: diambil daripada baki ' + sourceName + ' (lihat Cara mohon).')"></p>
                </template>

                <div x-show="ownsDays">
                    <div x-show="mode === 'flat'">
                        <label style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:13px;color:var(--ink);">
                            <span x-text="t('Every staff member gets', 'Semua staf dapat')">Every staff member gets</span>
                            <input type="number" min="0" max="9999" step="0.5" x-model="ent" data-err="ent" class="uj-field" inputmode="decimal"
                                   :aria-invalid="!! errors.ent" aria-describedby="{{ $uid }}-ent-err" style="{{ $num6 }}" />
                            <span x-text="t('days a year', 'hari setahun')">days a year</span>
                        </label>
                        <span id="{{ $uid }}-ent-err" class="lts-err" x-show="errors.ent" x-text="errors.ent"></span>
                    </div>

                    <div x-show="mode === 'steps'" x-cloak>
                        <p style="margin:0 0 4px;font-size:12.5px;color:var(--muted);" x-text="t('By completed years of service, from ' + rulesFrom + '.', 'Ikut tahun khidmat yang lengkap, mula ' + rulesFrom + '.')"></p>
                        <div role="list">
                            <template x-for="(s, i) in (mode === 'steps' ? tiers : [])" :key="i">
                                <div class="lts-step" role="listitem">
                                    <input type="hidden" :name="'service_tiers[' + i + '][years]'" :value="i === 0 ? '0' : s.years" />
                                    <label style="display:flex;align-items:center;gap:6px;font-size:13px;color:var(--ink);white-space:nowrap;">
                                        <span x-text="t('From', 'Dari')"></span>
                                        <template x-if="i === 0"><span style="font-family:var(--font-mono);font-weight:600;width:38px;text-align:right;">0</span></template>
                                        <template x-if="i > 0">
                                            <input type="number" min="1" max="60" step="1" x-model="s.years" :data-step-years="i" :data-err="'y' + i" class="uj-field" inputmode="numeric"
                                                   :aria-label="t('Row ' + (i + 1) + ': from how many years of service', 'Baris ' + (i + 1) + ': dari berapa tahun khidmat')"
                                                   :aria-invalid="!! errors['y' + i]" :aria-describedby="'{{ $uid }}-y' + i" style="{{ $inp }}width:58px;font-family:var(--font-mono);text-align:right;" />
                                        </template>
                                        <span x-text="t('years', 'tahun')"></span>
                                    </label>
                                    <label style="display:flex;align-items:center;gap:6px;font-size:13px;color:var(--ink);white-space:nowrap;">
                                        <input type="number" min="0" max="366" step="0.5" x-model="s.days" :name="'service_tiers[' + i + '][days]'" :data-err="'d' + i" class="uj-field" inputmode="decimal"
                                               :aria-label="t('Row ' + (i + 1) + ': days a year', 'Baris ' + (i + 1) + ': hari setahun')"
                                               :aria-invalid="!! errors['d' + i]" :aria-describedby="'{{ $uid }}-d' + i" style="{{ $num6 }}" />
                                        <span x-text="t('days', 'hari')"></span>
                                    </label>
                                    <span class="lts-range" x-text="range(i)"></span>
                                    <span>
                                        <button type="button" class="lts-x" x-show="i > 0" @click="removeStep(i)"
                                                :aria-label="t('Remove the row from ' + s.years + ' years', 'Buang baris dari ' + s.years + ' tahun')">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                                        </button>
                                    </span>
                                    <span class="lts-err" :id="'{{ $uid }}-y' + i" x-show="errors['y' + i]" x-text="errors['y' + i]"></span>
                                    <span class="lts-err" :id="'{{ $uid }}-d' + i" x-show="errors['d' + i]" x-text="errors['d' + i]"></span>
                                </div>
                            </template>
                        </div>
                    </div>
                    @if ($mine)
                        @foreach (array_merge($errors->get('service_tiers'), ...array_values($errors->get('service_tiers.*'))) as $message)
                            <span class="lts-err">{{ $message }}</span>
                        @endforeach
                    @endif

                    <div style="display:flex;gap:16px;flex-wrap:wrap;margin-top:10px;">
                        <button type="button" class="lts-link" data-add-step @click="addStep()" x-show="mode === 'flat' || tiers.length < 6"
                                x-text="mode === 'flat' ? t('+ Give more days by years of service', '+ Beri lebih hari ikut tahun khidmat') : t('+ Add a row', '+ Tambah baris')">+ Give more days by years of service</button>
                    </div>
                    <p style="margin:10px 0 0;font-size:12px;color:var(--muted);line-height:1.45;">
                        <span x-text="t('Someone who joins mid-year gets the full number, not a share of it. Set their own total on the', 'Staf yang mula bekerja pertengahan tahun dapat jumlah penuh, bukan pro rata. Tetapkan jumlah mereka di tab')"></span>
                        <a href="?tab=balances" @click.prevent="go('balances')" style="color:var(--red);font-weight:500;" x-text="t('Balances tab', 'Baki')">Balances tab</a>.
                    </p>
                </div>
            </fieldset>

            {{-- 2. Unused days? --}}
            <fieldset class="lts-q" x-show="ownsDays">
                <legend x-text="t('Unused days?', 'Baki yang tidak habis?')">Unused days?</legend>
                <label class="lts-choice">
                    <input type="radio" value="lapse" x-model="carry" name="{{ $uid }}-carry" />
                    <span x-text="t('They lapse on 1 January', 'Hangus pada 1 Januari')">They lapse on 1 January</span>
                </label>
                <div class="lts-choice" style="flex-wrap:wrap;align-items:center;">
                    <label style="display:flex;gap:9px;align-items:center;cursor:pointer;">
                        <input type="radio" value="carry" x-model="carry" name="{{ $uid }}-carry" style="width:16px;height:16px;accent-color:var(--red);" />
                        <span x-text="t('Carried to next year, at most', 'Dibawa ke tahun depan, maksimum')">Carried to next year, at most</span>
                    </label>
                    <span class="lts-nowrap">
                    <input type="number" min="0.5" max="9999" step="0.5" x-model="cf" @focus="carry = 'carry'" data-err="cf" class="uj-field" inputmode="decimal"
                           :aria-label="t('Most days carried to next year', 'Maksimum hari dibawa ke tahun depan')"
                           :aria-invalid="!! errors.cf" aria-describedby="{{ $uid }}-cf-err" style="{{ $num6 }}" :style="{ opacity: carry === 'lapse' ? .55 : 1 }" />
                    <span x-text="t('days', 'hari')">days</span>
                    </span>
                    <span id="{{ $uid }}-cf-err" class="lts-err" style="flex-basis:100%;" x-show="errors.cf" x-text="errors.cf"></span>
                </div>
                @if ($mine) @error('max_carry_forward')<span class="lts-err">{{ $message }}</span>@enderror @endif
            </fieldset>

            {{-- 3. How staff apply --}}
            <fieldset class="lts-q">
                <legend x-text="t('How staff apply', 'Cara mohon')">How staff apply</legend>
                {{-- Hidden, not removed, for an emergency type: the saved figure still goes back. --}}
                <label x-show="! unplanned" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:13px;color:var(--ink);padding:4px 0 6px;">
                    <span x-text="t('Apply at least', 'Mohon sekurang-kurangnya')">Apply at least</span>
                    <span class="lts-nowrap">
                    <input type="number" name="min_notice_days" min="0" max="365" step="1" x-model="notice" data-err="notice" class="uj-field" inputmode="numeric"
                           :aria-invalid="!! errors.notice" aria-describedby="{{ $uid }}-notice-err" style="{{ $num6 }}" />
                    <span x-text="t('days before', 'hari lebih awal')">days before</span>
                    </span>
                </label>
                <span id="{{ $uid }}-notice-err" class="lts-err" x-show="errors.notice" x-text="errors.notice"></span>
                @if ($mine) @error('min_notice_days')<span class="lts-err">{{ $message }}</span>@enderror @endif
                <label class="lts-choice">
                    <input type="checkbox" name="requires_attachment" value="1" x-model="attach" />
                    <span x-text="t('Needs a certificate or proof', 'Perlu sijil atau bukti')">Needs a certificate or proof</span>
                </label>
                <label class="lts-choice">
                    <input type="checkbox" name="is_unplanned" value="1" x-model="unplanned" />
                    <span>
                        <span x-text="t('Emergency: may be applied for without notice', 'Kecemasan: boleh dimohon tanpa notis')">Emergency: may be applied for without notice</span>
                    </span>
                </label>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:13px;color:var(--ink);padding:6px 0 0;">
                    <label for="{{ $uid }}-from" x-text="t('Days are taken from', 'Hari diambil daripada')">Days are taken from</label>
                    <select id="{{ $uid }}-from" name="deducts_from_leave_type_id" x-model="from" class="uj-field" style="{{ $inp }}min-width:180px;max-width:100%;">
                        <option value="" x-text="t('this leave\'s own balance', 'baki cuti ini sendiri')">this leave's own balance</option>
                        <template x-for="o in types" :key="o.id">
                            <option :value="o.id" :selected="o.id === from" x-text="t('the ' + o.en + ' balance', 'baki ' + o.ms)"></option>
                        </template>
                    </select>
                </div>
                <p x-show="from !== ''" style="margin:6px 0 0;font-size:12.5px;color:var(--muted);"
                   x-text="unplanned ? t('Taken from ' + sourceName + '; when that runs out, the rest is unpaid.', 'Diambil daripada ' + sourceName + '; bila habis, selebihnya tanpa gaji.') : t('Taken from ' + sourceName + '; staff cannot apply for more than they have left.', 'Diambil daripada ' + sourceName + '; staf tidak boleh memohon lebih daripada baki.')"></p>
            </fieldset>

            {{-- 4. Advanced: closed at first, one line says what is set inside. --}}
            <div style="border-top:1px solid var(--hairline-soft);margin-bottom:14px;">
                <button type="button" class="lts-adv-btn" @click="adv = ! adv" :aria-expanded="adv" aria-controls="{{ $uid }}-adv">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="2" stroke-linecap="round" aria-hidden="true" :style="adv ? 'transform:rotate(90deg);transition:.15s' : 'transition:.15s'"><path d="M9 6l6 6-6 6"/></svg>
                    <span x-text="t('Advanced', 'Tetapan lanjutan')">Advanced</span>
                    <span x-show="! adv && advSummary" style="font-weight:400;font-size:12px;color:var(--muted);" x-text="advSummary"></span>
                </button>
                <div id="{{ $uid }}-adv" x-show="adv" x-cloak style="padding:2px 0 6px 22px;">
                    <label style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:13px;color:var(--ink);padding:4px 0;">
                        <span x-text="t('Earned month by month:', 'Diperoleh setiap bulan:')">Earned month by month:</span>
                        <input type="number" name="monthly_accrual_days" min="0" max="31" step="0.01" x-model="accrual" data-err="accrual" class="uj-field" inputmode="decimal" style="{{ $num6 }}" />
                        <span x-text="t('days a month (0 = all on 1 January)', 'hari sebulan (0 = semua pada 1 Januari)')">days a month</span>
                    </label>
                    @if ($mine) @error('monthly_accrual_days')<span class="lts-err">{{ $message }}</span>@enderror @endif
                    <label class="lts-choice">
                        <input type="checkbox" name="is_hr_granted_only" value="1" x-model="hr" />
                        <span x-text="t('Quota given by HR, no yearly days (like Replacement)', 'Kuota diberi HR, tiada hari tahunan (seperti Cuti ganti)')">Quota given by HR</span>
                    </label>
                    <label class="lts-choice">
                        <input type="checkbox" name="counts_calendar_days" value="1" x-model="cal" />
                        <span x-text="t('Count every calendar day, weekends and holidays too', 'Kira setiap hari kalendar, termasuk hujung minggu dan cuti umum')">Count every calendar day</span>
                    </label>
                    <label x-show="ownsDays && mode === 'steps'" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:13px;color:var(--ink);padding:4px 0;">
                        <span x-text="t('Days a year for ' + year + ' only:', 'Hari setahun hanya untuk ' + year + ':')">Days a year for 2026 only:</span>
                        <input type="number" min="0" max="9999" step="0.5" x-model="ent" class="uj-field" inputmode="decimal" style="{{ $num6 }}" />
                        <span style="font-size:12px;color:var(--muted);" x-text="t('The rows above start in ' + rulesFrom + '.', 'Baris di atas bermula ' + rulesFrom + '.')"></span>
                    </label>
                    @if ($mine) @error('entitlement')<span class="lts-err">{{ $message }}</span>@enderror @endif
                </div>
            </div>

        </div>

        <div class="lts-save">
                <button type="submit" class="uj-btn-primary" style="height:38px;padding:0 18px;font-size:13px;"
                        x-text="{{ $lt ? "t('Save changes', 'Simpan perubahan')" : "t('Add leave type', 'Tambah jenis cuti')" }}">{{ $lt ? 'Save changes' : 'Add leave type' }}</button>
                <span aria-live="polite" style="font-size:12.5px;color:var(--ink);">
                    <span x-show="affected !== null && affected > 0" x-cloak x-text="t('This changes the ' + affectedYear + ' balance for ' + affected + (affected === 1 ? ' person.' : ' staff.'), 'Ini mengubah baki ' + affectedYear + ' untuk ' + affected + ' staf.')"></span>
                    <span x-show="affected === 0 && ! kept" x-cloak style="color:var(--muted);" x-text="t('No one\'s ' + affectedYear + ' balance changes.', 'Tiada baki ' + affectedYear + ' staf berubah.')"></span>
                    {{-- Balances already open for that year keep their figure when monthly earning is
                         switched (the save does not move them): said in words, not counted as "no change". --}}
                    <span x-show="affected !== null && kept > 0" x-cloak style="color:var(--muted);" x-text="t(' ' + kept + (kept === 1 ? ' person whose ' : ' staff whose ') + affectedYear + ' balance is already open keep their figure; it does not follow this change.', ' ' + kept + ' staf yang baki ' + affectedYear + ' mereka sudah dibuka kekal dengan angka sedia ada; ia tidak ikut perubahan ini.')"></span>
                </span>
        </div>

        <aside class="lts-ex" aria-live="polite" :aria-label="t('Example', 'Contoh')">
            <div style="font-size:11.5px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:8px;" x-text="t('For example', 'Contohnya')">For example</div>
            <template x-for="(line, i) in example" :key="i">
                <p style="margin:0 0 7px;font-size:13px;line-height:1.5;color:var(--ink);" x-text="line"></p>
            </template>
        </aside>
    </div>
</form>
</div>
