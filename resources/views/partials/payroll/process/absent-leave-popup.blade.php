{{-- Absent list, leave cross-check (spec SPEC-20261229-absent-leave-popup) and the Unpaid / Paid decision per day
     (SPEC-20261229-absent-remark): a tick only chooses days, the bar saves the decision at once. Runs as a nested Alpine scope on the
     absent section of wizard-selected, so it reads the wizard's absent, absentOn, period and t(). Read only: the
     filter and popup never change which days are listed or cuttable (AbsentDays decides that). --}}
<script>
function absentLeave(leaveUrl, decideUrl, attUrl, reportUrl) {
    return {
        absentFilter: 'all',
        // Reading tabs beside the absent list (PayrollAbsentController::attendance): counts once, a tab's rows when opened.
        attTab: 'absent',
        att: { key: null, counts: {}, rows: {}, from: null, to: null, loading: false, error: false },
        attQ: '',
        attPage: 1,
        attLoad(lens = null) {
            const key = this.pvKey();
            if (this.att.key !== key) this.att = { key, counts: {}, rows: {}, from: null, to: null, loading: false, error: false };
            if (this.att.loading || (lens ? this.att.rows[lens] : this.att.from)) return;
            this.att.loading = true; this.att.error = false;
            const params = new URLSearchParams({ period: this.period, kind: this.pvKind(), employee_id: this.pvKind() === 'final' ? this.employeeId : '', lens: lens || '' });
            fetch(attUrl + '?' + params, { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject(r))
                .then(d => { if (this.att.key !== key) return; Object.assign(this.att, { counts: d.counts, from: d.from, to: d.to, loading: false }); if (lens) this.att.rows[lens] = d.rows; })
                .catch(() => { if (this.att.key === key) Object.assign(this.att, { loading: false, error: true }); });
        },
        attOpen(lens) { this.attTab = lens; this.attPage = 1; if (lens !== 'absent') this.attLoad(lens); },
        attCount(lens) {
            if (lens === 'absent') return this.absentPeople().reduce((n, p) => n + p.days.length, 0);
            const by = this.att.counts[lens]; if (! by) return null;
            return this.includedIds().reduce((n, id) => n + (by[id] || 0), 0);
        },
        attRows() {
            const inRun = this.includedIds(), q = this.attQ.toLowerCase();
            return (this.att.rows[this.attTab] || []).filter(r => inRun.includes(r.id) && (! q || [r.name, r.staff_id, r.department].join(' ').toLowerCase().includes(q)));
        },
        attPages() { return Math.max(1, Math.ceil(this.attRows().length / 50)); },
        attPageRows() { return this.attRows().slice((this.attPage - 1) * 50, this.attPage * 50); },
        attReportUrl(lens) { return reportUrl + '?' + new URLSearchParams({ gran: 'custom', from: this.att.from || '', to: this.att.to || '', lens }); },
        bar: { remark: '', paidOpen: false, saving: false, error: '' },
        /** Days the server skipped on the last save because someone else had decided them meanwhile: never a silent skip. */
        absentSkipped: 0,
        /** One posted day: a day opened with Change says so and sends the decision HR saw, so the server can refuse a stale one. */
        absentPostDay(p, d) {
            const seen = this.absentReopen[this.absentKey(p, d)] ? this.absentDecision(p, d) : null;
            return seen ? { employee_id: p.id, date: d.date, change: true, seen: { decision: seen.decision, remark: seen.remark ?? null } } : { employee_id: p.id, date: d.date };
        },
        init() {
            if (! Alpine.store('absentGate')) Alpine.store('absentGate', { left: 0 });
            const attKey = () => this.step === 3 && this.absentWanted() ? this.pvKey() : null;
            const attSync = () => { if (attKey()) { this.attLoad(); if (this.attTab !== 'absent') this.attLoad(this.attTab); } };
            this.$watch(attKey, attSync); attSync();
            this.$watch(() => this.absentLeft(), n => { Alpine.store('absentGate').left = n; });
            this.$watch(() => this.absentFor, () => { this.absentReopen = {}; });
            this.$watch(() => this.absentChosen().length > 0, on => { this.guideFold(on); this.placeBar(); });
            window.addEventListener('resize', () => this.placeBar());
        },
        barRect: { left: 0, width: 0 },
        /** The fixed bar spans the absent section's width. */
        placeBar() { const r = this.$root.getBoundingClientRect(); this.barRect = { left: Math.max(8, r.left), width: Math.min(r.width, window.innerWidth - 16) }; },
        guideWas: null,
        /** While days are chosen the setup guide folds to its pill, so the bar sits at the bottom of the window (as !183 does). */
        guideFold(fold) {
            const dock = document.querySelector('[data-guide-dock]');
            const g = dock && window.Alpine ? Alpine.$data(dock) : null;
            if (g && 'collapsed' in g) {
                if (fold && this.guideWas === null) { this.guideWas = g.collapsed; g.collapsed = true; }
                if (! fold && this.guideWas !== null) { g.collapsed = this.guideWas; this.guideWas = null; }
            }
            this.$nextTick(() => g?.reserve?.());
        },
        /** HR's saved decision on a day (unpaid / paid + remark), or null while undecided. */
        absentDecision(p, d) { return (p && p.decisions || {})[d.date] || null; },
        /** Days still without a decision, for people in the run, only when absent days are pulled. */
        absentLeft() { return this.absentWanted() && ! this.absent.loading ? this.absentPeople().reduce((n, p) => n + p.days.filter(d => ! this.absentDecision(p, d)).length, 0) : 0; },
        /** "days to cut" is now the Unpaid decisions, not the ticks (shadows the wizard's own). */
        absentCount(p) { return p.days.filter(d => this.absentDecision(p, d)?.decision === 'unpaid' && ! d.pending).length; },
        /** Days opened with Change: a decided day shows a box again only while it is in here. */
        absentReopen: {},
        /** A day takes a tick only while undecided or opened with Change, so no bulk action can overwrite an earlier decision. */
        absentIsOpen(p, d) { return ! this.absentDecision(p, d) || !! this.absentReopen[this.absentKey(p, d)]; },
        absentOpenDays(p) { return (p.days || []).filter(d => this.absentIsOpen(p, d)); },
        /** Change: the decided day comes back ticked for a new decision through the same bar; Cancel puts the old one back. */
        absentChange(p, d, el) {
            const k = this.absentKey(p, d);
            this.absentReopen[k] = true; this.absentOn[k] = true;
            // The cell may be drawn again (the person moves out of Done), so find its box by key, the visible one, a turn later.
            this.$nextTick(() => setTimeout(() => [...document.querySelectorAll('[data-day-key="' + k + '"] input[type=checkbox]')].find(i => i.offsetParent)?.focus()));
        },
        absentCloseReopen(keys) { keys.forEach(k => { delete this.absentReopen[k]; this.absentOn[k] = false; }); },
        /** The bar's Cancel: untick the chosen days and put every reopened day back to its saved decision. */
        absentCancel() { this.absentCloseReopen([...this.absentChosen().map(c => this.absentKey(c.p, c.d)), ...Object.keys(this.absentReopen)]); this.bar.paidOpen = false; },
        /** Every day decided and none opened again: the person shows ✓ Done and no Select all. */
        absentDone(p) { return this.absentOpenDays(p).length === 0; },
        absentChosen() { return this.absentPeople().flatMap(p => p.days.filter(d => this.absentOn[this.absentKey(p, d)] && this.absentIsOpen(p, d)).map(d => ({ p, d }))); },
        absentChosenHasPending() { return this.absentChosen().some(c => c.d.pending); },
        absentHelp: false,
        absentShowDone: false,
        /** Which person rows are open; unset means the default: only the first unfinished person is open. */
        absentOpenP: {},
        absentExpanded(p) {
            if (p.id in this.absentOpenP) return this.absentOpenP[p.id];
            return this.absentShown().find(x => ! this.absentDone(x))?.id === p.id;
        },
        absentToggle(p) { this.absentOpenP[p.id] = ! this.absentExpanded(p); },
        /** A day's small second line: the Paid remark and the leave request, only when there is one. */
        absentDayNote(p, d) {
            const x = this.absentDecision(p, d);
            return [x && x.decision === 'paid' ? x.remark : '', this.absentDayLeave(p, d) ? this.absentLeaveLabel(p, d) : ''].filter(Boolean).join(' · ');
        },
        absentDecide(decision) {
            const chosen = this.absentChosen();
            if (! chosen.length || this.bar.saving) return;
            if (decision === 'paid' && ! this.bar.remark.trim()) { this.bar.error = this.t('Paid needs a remark.', 'Bergaji perlu catatan.'); return; }
            this.bar.saving = true; this.bar.error = ''; this.absentSkipped = 0;
            fetch(decideUrl, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                body: JSON.stringify({ period: this.period, decision, remark: decision === 'paid' ? this.bar.remark.trim() : null, days: chosen.map(c => this.absentPostDay(c.p, c.d)) }) })
                .then(r => r.json().then(j => r.ok ? j : Promise.reject(j)))
                .then(j => {
                    this.absent.people.forEach(p => { if (chosen.some(c => c.p.id === p.id)) p.decisions = j.decisions[p.id] || {}; });
                    // A skipped day shows the decision it really has now (also when it sits outside this month's list).
                    (j.skipped || []).forEach(x => { const p = this.absent.people.find(q => q.id === x.employee_id); if (p) p.decisions = { ...p.decisions, [x.date]: { decision: x.decision, remark: x.remark } }; });
                    this.absentSkipped = (j.skipped || []).length;
                    this.absentCloseReopen(chosen.map(c => this.absentKey(c.p, c.d)));
                    this.bar = { remark: '', paidOpen: false, saving: false, error: '' };
                })
                .catch(j => { this.bar.saving = false; this.bar.error = (j && j.message) || this.t('Could not save. Try again.', 'Tidak dapat disimpan. Cuba lagi.'); });
        },
        absentDecisionLabel(p, d) {
            const x = this.absentDecision(p, d);
            if (! x) return this.t('Not decided', 'Belum diputuskan');
            return x.decision === 'unpaid' ? this.t('Unpaid', 'Tanpa gaji') : this.t('Paid', 'Bergaji') + ': ' + (x.remark || '');
        },
        absentDecisionTone(p, d) { const x = this.absentDecision(p, d); return ! x ? null : (x.decision === 'unpaid' ? 'red' : 'success'); },
        absentDecisionIcon(p, d) { const x = this.absentDecision(p, d); return ! x ? '○' : (x.decision === 'unpaid' ? '✕' : '✓'); },
        popup: { open: false, person: null, loading: false, error: false, month: [], year: [], approvalsUrl: '', showYear: false, opener: null },
        /** none = no request; decided = rejected or cancelled; waiting = still waiting for a decision. */
        absentDayLeave(p, d) { return (p.leave || {})[d.date] || null; },
        absentDayGroup(p, d) { const l = this.absentDayLeave(p, d); return ! l ? 'none' : (l.status === 'waiting' ? 'waiting' : 'decided'); },
        absentShownDays(p) { return this.absentFilter === 'all' ? p.days : p.days.filter(d => this.absentMatches(p, d, this.absentFilter)); },
        absentMatches(p, d, f) { return f === 'undecided' ? ! this.absentDecision(p, d) : this.absentDayGroup(p, d) === f; },
        absentShown() { return this.absentPeople().filter(p => this.absentShownDays(p).length); },
        absentFilterCount(f) { return this.absentPeople().reduce((n, p) => n + (f === 'all' ? p.days.length : p.days.filter(d => this.absentMatches(p, d, f)).length), 0); },
        /** Select all acts only on open days the filter shows (popup: all open days): these shadow the wizard's own for this section. */
        absentShownTickable(p) { return this.absentShownDays(p).filter(d => this.absentIsOpen(p, d)); },
        absentEveryone() { return this.absentShown().filter(p => ! p.no_clock && this.absentShownTickable(p).length); },
        absentTickAll(people, value, days = p => this.absentShownTickable(p)) { people.forEach(p => days(p).forEach(d => { this.absentOn[this.absentKey(p, d)] = value; })); },
        absentAllOn(people, days = p => this.absentShownTickable(p)) { const keys = people.flatMap(p => days(p).map(d => this.absentKey(p, d))); return keys.length > 0 && keys.every(k => this.absentOn[k]); },
        absentTickCount(people, days = p => this.absentShownTickable(p)) { return people.reduce((n, p) => n + days(p).length, 0); },
        absentLeaveLabel(p, d) {
            const l = this.absentDayLeave(p, d);
            if (! l) return this.t('No request', 'Tiada permohonan');
            const word = { waiting: ['waiting', 'menunggu'], rejected: ['rejected', 'ditolak'], cancelled: ['cancelled', 'dibatalkan'] }[l.status] || [l.status, l.status];
            return this.t(l.type.en + ' ' + word[0], l.type.ms + ' ' + word[1]);
        },
        leaveStatusLabel(s) { return { approved: this.t('Approved', 'Diluluskan'), waiting: this.t('Waiting', 'Menunggu'), rejected: this.t('Rejected', 'Ditolak'), cancelled: this.t('Cancelled', 'Dibatalkan') }[s] || s; },
        leaveStatusTone(s) { return ({ approved: 'success', waiting: 'amber', rejected: 'red' })[s] || null; },
        leaveDate(date) { return new Date(date + 'T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { day: 'numeric', month: 'short', year: 'numeric' }); },
        leaveRange(r) { return r.from === r.to ? this.leaveDate(r.from) : this.leaveDate(r.from) + ' – ' + this.leaveDate(r.to); },
        periodLabel() { return this.period ? new Date(this.period + '-01T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { month: 'short', year: 'numeric' }) : ''; },
        popupPerson() { return this.absent.people.find(p => p.id === this.popup.person) || Object.values(this.att.rows).flat().find(r => r.id === this.popup.person) || null; },
        openLeave(p, el) {
            this.popup = { open: true, person: p.id, loading: true, error: false, month: [], year: [], approvalsUrl: '', showYear: false, opener: el };
            this.$nextTick(() => this.$refs.leaveClose?.focus());
            fetch(leaveUrl.replace('__ID__', p.id) + '?' + new URLSearchParams({ period: this.period }), { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject(r))
                .then(d => { if (this.popup.person === p.id) Object.assign(this.popup, { loading: false, month: d.month, year: d.year, approvalsUrl: d.approvals_url }); })
                .catch(() => { if (this.popup.person === p.id) Object.assign(this.popup, { loading: false, error: true }); });
        },
        closeLeave() { const el = this.popup.opener; this.popup.open = false; this.popup.person = null; el?.focus(); },
    };
}
</script>
<style>.pw-absent-name:hover > span:first-child, .pw-absent-name:focus-visible > span:first-child { text-decoration: underline; }
.pw-absent-help { width: 18px; height: 18px; border-radius: 50%; border: 1px solid var(--hairline); background: #fff; color: var(--muted); font-size: 11px; font-weight: 600; line-height: 1; }
.pw-absent-progress { display: inline-block; width: 120px; height: 4px; border-radius: 9999px; background: var(--hairline); overflow: hidden; }
.pw-absent-progress > span { display: block; height: 100%; background: #1f7a4d; transition: width .2s; }
.pw-absent-row { flex: 1; min-width: 0; display: flex; align-items: center; gap: 10px; padding: 10px 6px 10px 14px; background: none; text-align: left; font-size: 13px; cursor: pointer; }
.pw-absent-row:hover { background: var(--canvas); }
.pw-absent-chev { flex-shrink: 0; color: var(--muted); transition: transform .15s; }
.pw-absent-chev[data-open] { transform: rotate(90deg); }
.pw-absent-leave { width: 30px; height: 30px; border-radius: 8px; background: none; color: var(--muted); display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
.pw-absent-leave:hover, .pw-absent-leave:focus-visible { background: var(--canvas); color: var(--ink); }
.pw-absent-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 6px; }
.pw-absent-day { display: flex; flex-direction: column; justify-content: center; gap: 2px; min-height: 48px; padding: 6px 10px; border: 1px solid var(--hairline); border-radius: 8px; background: #fff; font-size: 12.5px; color: var(--ink); cursor: pointer; min-width: 0; }
.pw-absent-day[data-on] { border-color: var(--ink); box-shadow: inset 0 0 0 1px var(--ink); }
.pw-absent-day[data-closed] { cursor: default; background: var(--canvas); }
.pw-absent-note { font-size: 11px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pw-absent-day:hover .pw-absent-note, .pw-absent-day:focus-within .pw-absent-note, .pw-absent-day[data-full] .pw-absent-note { white-space: normal; overflow-wrap: anywhere; }
.pw-absent-who { min-width: 0; flex: 1; display: flex; align-items: baseline; gap: 2px 10px; flex-wrap: wrap; }
.pw-absent-state { font-size: 12.5px; font-weight: 600; white-space: nowrap; }
.pw-absent-tools { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; flex: 0 1 auto; justify-content: flex-end; }
.pw-absent-search, .pw-absent-filter, .pw-absent-all { height: 34px !important; font-size: 13px; margin: 0; }
.pw-absent-search { width: 200px; }
.pw-absent-filter { width: auto; }
.pw-absent-all { display: inline-flex; align-items: center; gap: 6px; padding: 0 12px; border: 1px solid var(--hairline); border-radius: 8px; background: #fff; font-size: 12.5px; font-weight: 500; cursor: pointer; white-space: nowrap; }
.pw-absent-change { margin-left: auto; background: none; padding: 2px 4px; font-size: 11.5px; font-weight: 600; color: var(--ink); text-decoration: underline; cursor: pointer; opacity: 0; }
.pw-absent-day:hover .pw-absent-change, .pw-absent-change:focus-visible { opacity: 1; }
@media (hover: none) { .pw-absent-change { opacity: 1; } }
@media (max-width: 640px) { .pw-absent-tools { flex: 1 1 100%; } .pw-absent-search { flex: 1 1 100%; width: auto; } .pw-absent-filter { flex: 1 1 auto; } .pw-absent-all { flex: 1 1 auto; justify-content: center; }
    .pw-absent-row { flex-wrap: wrap; } .pw-absent-who { flex-basis: calc(100% - 30px); } .pw-absent-state { flex-basis: 100%; padding-left: 22px; } }
@media (max-width: 640px) { .pw-absent-grid { grid-template-columns: repeat(auto-fill, minmax(108px, 1fr)); } .pw-absent-days { padding-left: 10px !important; padding-right: 10px !important; } .pw-absent-day { padding: 6px 8px; } }</style>

<template x-teleport="body">
    <div x-show="popup.open" x-cloak class="uj-dialog-overlay" @keydown.escape.window="popup.open && closeLeave()"
         style="position:fixed;inset:0;z-index:200;padding:20px;background:rgba(31,30,26,.55);backdrop-filter:blur(2px);">
        <div @click.outside="closeLeave()" class="uj-slide" role="dialog" aria-modal="true" aria-labelledby="pw-leave-title"
             style="width:100%;max-width:620px;margin:auto;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 24px 70px rgba(31,30,26,.30);display:flex;flex-direction:column;max-height:88vh;">
            <div style="padding:18px 22px;border-bottom:1px solid var(--hairline);display:flex;align-items:flex-start;justify-content:space-between;gap:12px;">
                <div style="min-width:0;">
                    <h2 id="pw-leave-title" style="font-size:17px;font-weight:600;color:var(--ink);margin:0;" x-text="(popupPerson()?.name || '') + ' · ' + t('Leave', 'Cuti')"></h2>
                    <div style="font-size:12px;color:var(--muted);margin-top:2px;" x-text="[popupPerson()?.staff_id, popupPerson()?.department].filter(Boolean).join(' · ')"></div>
                </div>
                <button type="button" x-ref="leaveClose" @click="closeLeave()" :aria-label="t('Close', 'Tutup')"
                        style="width:30px;height:30px;border-radius:8px;flex-shrink:0;color:var(--muted);background:var(--canvas);font-size:17px;line-height:1;">×</button>
            </div>
            <div style="padding:16px 22px;overflow-y:auto;display:flex;flex-direction:column;gap:14px;">
                <div x-show="popup.loading" style="font-size:12.5px;color:var(--muted);" x-text="t('Loading leave...', 'Memuatkan cuti...')"></div>
                <div x-show="popup.error" style="font-size:12.5px;color:var(--error);" x-text="t('Could not load leave. Try again.', 'Cuti tidak dapat dimuatkan. Cuba lagi.')"></div>
                <div x-show="! popup.loading && ! popup.error">
                    <div style="font-size:12px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;margin-bottom:6px;" x-text="t('Leave requests in ', 'Permohonan cuti dalam ') + periodLabel()"></div>
                    <div x-show="! popup.month.length" style="font-size:13px;color:var(--muted);padding:6px 0;" x-text="t('No leave requests in ', 'Tiada permohonan cuti dalam ') + periodLabel()"></div>
                    <template x-for="r in popup.month" :key="'m' + r.id">
                        @include('partials.payroll.process.absent-leave-row')
                    </template>
                    <div x-show="popup.year.length" style="margin-top:10px;">
                        <button type="button" @click="popup.showYear = ! popup.showYear" :aria-expanded="popup.showYear" style="font-size:12.5px;font-weight:600;color:var(--accent, var(--ink));background:none;"
                                x-text="(popup.showYear ? '▾ ' : '▸ ') + t('Rest of the year', 'Selebihnya tahun ini') + ' (' + popup.year.length + ')'"></button>
                        <div x-show="popup.showYear">
                            <template x-for="r in popup.year" :key="'y' + r.id">
                                @include('partials.payroll.process.absent-leave-row')
                            </template>
                        </div>
                    </div>
                </div>
                <div x-show="popupPerson()" style="border-top:1px solid var(--hairline);padding-top:12px;">
                    <div style="font-size:12px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;margin-bottom:6px;" x-text="t('Days without clock in, ', 'Hari tanpa clock in, ') + periodLabel()"></div>
                    <div x-show="popupPerson()?.days?.length" style="display:flex;align-items:center;gap:10px;margin-bottom:8px;font-size:12px;">
                        <span x-show="absentDone(popupPerson() || {})" style="font-weight:600;color:#1f7a4d;" x-text="'✓ ' + t('Done', 'Selesai')"></span>
                        <label x-show="! absentDone(popupPerson() || {})" style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-weight:500;">
                            <input type="checkbox" :checked="popupPerson() && absentAllOn([popupPerson()], p => absentOpenDays(p))" @change="absentTickAll([popupPerson()], $event.target.checked, p => absentOpenDays(p))" style="accent-color:var(--red);">
                            <span x-text="t('Select all', 'Pilih semua') + ' (' + absentOpenDays(popupPerson() || {}).length + ')'"></span>
                        </label>
                    </div>
                    <div class="pw-absent-grid">
                        <template x-for="d in (popupPerson()?.days || [])" :key="'pd' + d.date">
                            @include('partials.payroll.process.absent-day', ['person' => 'popupPerson()'])
                        </template>
                    </div>
                </div>
            </div>
            <div style="padding:0 22px;">@include('partials.payroll.process.absent-decision-bar', ['inPopup' => true])</div>
            <div style="padding:0 22px;">@include('partials.payroll.process.absent-skipped', ['inPopup' => true])</div>
            <div style="padding:12px 22px;border-top:1px solid var(--hairline);display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
                <a x-show="popup.approvalsUrl" :href="popup.approvalsUrl" target="_blank" rel="noopener" style="font-size:13px;font-weight:500;color:var(--ink);text-decoration:underline;"
                   x-text="t('Open in Leave › Approvals ↗', 'Buka di Cuti › Kelulusan ↗')"></a>
                <button type="button" class="uj-btn" @click="closeLeave()" x-text="t('Done', 'Selesai')"></button>
            </div>
        </div>
    </div>
</template>
