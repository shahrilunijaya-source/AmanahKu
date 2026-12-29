{{-- Absent list, leave cross-check (spec SPEC-20261229-absent-leave-popup) and the Unpaid / Paid decision per day
     (SPEC-20261229-absent-remark): a tick only chooses days, the bar saves the decision at once. Runs as a nested Alpine scope on the
     absent section of wizard-selected, so it reads the wizard's absent, absentOn, period and t(). Read only: the
     filter and popup never change which days are listed or cuttable (AbsentDays decides that). --}}
<script>
function absentLeave(leaveUrl, decideUrl, attUrl, reportUrl) {
    return {
        /** all, undecided (days to decide), or a report lens: late, short, miss, remark (SPEC-20261229-decided-days 26). */
        absentFilter: 'all',
        // The report lenses for the list (PayrollAbsentController::attendance): counts per person and the people in any lens, in one call.
        att: { key: null, counts: {}, people: [], from: null, to: null, loading: false, error: false },
        attLoad() {
            const key = this.pvKey();
            if (this.att.key !== key) this.att = { key, counts: {}, people: [], from: null, to: null, loading: false, error: false };
            if (this.att.loading || this.att.from) return;
            this.att.loading = true; this.att.error = false;
            const params = new URLSearchParams({ period: this.period, kind: this.pvKind(), employee_id: this.pvKind() === 'final' ? this.employeeId : '' });
            fetch(attUrl + '?' + params, { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject(r))
                .then(d => { if (this.att.key !== key) return; Object.assign(this.att, { counts: d.counts, people: d.people.map(x => ({ ...x, days: [], decisions: {}, leave: {}, ref: true })), from: d.from, to: d.to, loading: false }); })
                .catch(() => { if (this.att.key === key) Object.assign(this.att, { loading: false, error: true }); });
        },
        attLenses: ['late', 'short', 'miss', 'remark'],
        /** A lens's days for the people in the run, or null while loading. */
        attCount(lens) {
            const by = this.att.counts[lens]; if (! by) return null;
            return this.includedIds().reduce((n, id) => n + (by[id] || 0), 0);
        },
        absentLensCount(p, lens) { return (this.att.counts[lens] || {})[p.id] || 0; },
        /** The closed row's quiet words, e.g. "2 lewat · 1 kurang jam". Nothing here needs a decision. */
        absentLensWords(p) {
            const w = { late: ['late', 'lewat'], short: ['short hours', 'kurang jam'], miss: ['no clock-out', 'tiada clock-out'], remark: ['with remark', 'ada catatan'] };
            return this.attLenses.filter(l => this.absentLensCount(p, l)).map(l => this.absentLensCount(p, l) + ' ' + this.t(w[l][0], w[l][1])).join(' · ');
        },
        attReportUrl() { return reportUrl + '?' + new URLSearchParams({ gran: 'custom', from: this.att.from || '', to: this.att.to || '', ...(this.attLenses.includes(this.absentFilter) ? { lens: this.absentFilter } : {}) }); },
        /** People in the run with no day to decide but with a day in a lens: "for reference", closed, never counted in progress or the lock. */
        absentRefPeople() {
            if (this.absentFilter === 'undecided') return [];
            const inRun = this.includedIds(), q = this.absentQ.toLowerCase(), listed = this.absent.people.map(p => p.id);
            const lenses = this.attLenses.includes(this.absentFilter) ? [this.absentFilter] : this.attLenses;
            return this.att.people.filter(p => inRun.includes(p.id) && ! listed.includes(p.id) && lenses.some(l => this.absentLensCount(p, l))
                && (! q || [p.name, p.staff_id, p.department].join(' ').toLowerCase().includes(q)));
        },
        absentShowRef: false,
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
            const attSync = () => { if (attKey()) this.attLoad(); };
            this.$watch(attKey, attSync); attSync();
            this.$watch(() => this.absentLeft(), n => { Alpine.store('absentGate').left = n; });
            this.$watch(() => this.absentFor, () => { this.absentReopen = {}; this.absentCal = {}; this.absentPick = {}; });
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
        absentCancel() { this.absentCloseReopen([...this.absentChosen().map(c => this.absentKey(c.p, c.d)), ...Object.keys(this.absentReopen)]); this.bar.paidOpen = false; this.bar.error = ''; },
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
        // ── The calendar in an open person (SPEC-20261229-decided-days 16 to 22) ──
        /** Per person: the month day by day from the attendance report (PayrollAbsentController::leave), loaded once when the row opens. */
        absentCal: {},
        /** Per person: the day chosen in the calendar, shown in words beside it. */
        absentPick: {},
        absentCalLoad(p) {
            if (this.absentCal[p.id]) return;
            this.absentCal[p.id] = { loading: true, error: false, days: {} };
            fetch(leaveUrl.replace('__ID__', p.id) + '?' + new URLSearchParams({ period: this.period }), { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject(r))
                .then(d => { this.absentCal[p.id] = { loading: false, error: false, days: Object.fromEntries((d.calendar || []).map(x => [x.date, x])) }; })
                .catch(() => { this.absentCal[p.id] = { loading: false, error: true, days: {} }; });
        },
        absentWeekdays() { return this.$store.ui.lang === 'en' ? ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] : ['Isn', 'Sel', 'Rab', 'Kha', 'Jum', 'Sab', 'Ahd']; },
        /** The period's month, Monday first, one week per row; blanks before the 1st and after the last day. */
        absentWeeks() {
            const [y, m] = this.period.split('-').map(Number), count = new Date(y, m, 0).getDate(), lead = (new Date(y, m - 1, 1).getDay() + 6) % 7;
            const cells = [...Array(lead).fill(null), ...Array.from({ length: count }, (_, i) => this.period + '-' + String(i + 1).padStart(2, '0'))];
            while (cells.length % 7) cells.push(null);
            return Array.from({ length: cells.length / 7 }, (_, i) => cells.slice(i * 7, i * 7 + 7));
        },
        absentListed(p, date) { return p.days.find(d => d.date === date) || null; },
        absentCalDay(p, date) { return (this.absentCal[p.id]?.days || {})[date] || { s: 'none', t: null }; },
        absentLongDate(date) { return new Date(date + 'T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { weekday: 'long', day: 'numeric', month: 'long' }).replace(',', ''); },
        /** A quiet day in words: present, late, short hours, missing clock-out, reasons, half day, the leave type, the holiday, day off, not counted yet. */
        absentQuietState(p, date) {
            const c = this.absentCalDay(p, date), k = c.k || [];
            if (k.length) {
                return [this.t('present', 'hadir') + (c.in ? ', ' + this.t('in at ', 'masuk ') + c.in : ''),
                    // No minutes in the report (no site start time): just "late", never a made-up number.
                    k.includes('late') ? (c.m == null ? this.t('late', 'lewat') : this.t(c.m + ' minutes late', 'lewat ' + c.m + ' minit')) : '',
                    k.includes('short') ? this.t('short hours', 'kurang jam') + (c.h != null ? ' (' + c.h + ' ' + this.t('h', 'j') + ')' : '') : '',
                    k.includes('miss') ? this.t('no clock-out', 'tiada clock-out') : ''].filter(Boolean).join(', ')
                    + (c.note ? ' · ' + this.t('reason: ', 'sebab: ') + c.note : '') + (c.note_out ? ' · ' + this.t('reason out: ', 'sebab keluar: ') + c.note_out : '');
            }
            return { ontime: this.t('present', 'hadir'), miss: this.t('present, no clock-out', 'hadir, tiada clock-out'), half: this.t('present, half day', 'hadir, separuh hari'),
                leave: c.t || this.t('leave', 'cuti'), holiday: c.t || this.t('public holiday', 'cuti umum'), off: this.t('day off', 'hari rehat'), future: this.t('not counted yet', 'belum dikira') }[c.s] || '';
        },
        absentQuietText(p, date) { const st = this.absentQuietState(p, date); return this.absentLongDate(date) + (st ? ', ' + st : ''); },
        /** Minutes late as a cell mark: "45m", "3j" (or "3h"). */
        absentLateMark(m) { return m == null ? this.t('late', 'lewat') : (m < 60 ? m + 'm' : Math.floor(m / 60) + this.t('h', 'j')); },
        /** A day's lens marks, one each, at most two in a cell (late minutes, ◔ short hours, ⊘ no clock-out, ✎ remark); the rest are in the words when picked. */
        absentMarks(p, date) {
            const c = this.absentCalDay(p, date);
            return (c.k || []).map(l => l === 'late' ? this.absentLateMark(c.m) : { short: '◔', miss: '⊘', remark: '✎' }[l]).slice(0, 2).join(' ');
        },
        /** The legend keys that occur in the calendars opened so far: days to decide, decisions, marks and quiet days. */
        absentLegend() {
            const k = new Set();
            this.absent.people.filter(p => this.absentCal[p.id]?.days).forEach(p => p.days.forEach(d => { const x = this.absentDecision(p, d); k.add(this.absentIsOpen(p, d) ? 'open' : x.decision); }));
            Object.values(this.absentCal).forEach(c => Object.values(c.days || {}).forEach(d => {
                if (d.k?.length) d.k.forEach(l => k.add(l));
                else if (['ontime', 'miss', 'half'].includes(d.s)) k.add('present');
                else if (['leave', 'holiday', 'off'].includes(d.s)) k.add(d.s);
            }));
            return [...k];
        },
        absentQuietWord(p, date) { const c = this.absentCalDay(p, date); return this.absentMarks(p, date) || (['ontime', 'miss', 'half'].includes(c.s) ? '•' : (c.s === 'leave' || c.s === 'holiday' ? (c.t || '') : '')); },
        absentQuietSym(p, date) { const c = this.absentCalDay(p, date); return this.absentMarks(p, date) || (['ontime', 'miss', 'half'].includes(c.s) ? '•' : ({ leave: this.t('L', 'C'), holiday: this.t('PH', 'CU') }[c.s] || '')); },
        /** The short word in a day without clock in: its leave request, or the Paid remark. */
        absentCellWord(p, d) {
            const l = this.absentDayLeave(p, d), x = this.absentDecision(p, d);
            if (l) return { waiting: this.t('waiting', 'menunggu'), rejected: this.t('rejected', 'ditolak'), cancelled: this.t('cancelled', 'dibatal') }[l.status] || l.status;
            return x && x.decision === 'paid' ? (x.remark || '') : '';
        },
        /** The screen-reader name and the words under the calendar, e.g. "Selasa 8 Disember, belum diputuskan". */
        absentDayName(p, d) {
            const x = this.absentDecision(p, d);
            return this.absentLongDate(d.date) + ', ' + (x ? this.absentDecisionLabel(p, d) : this.t('not decided', 'belum diputuskan')) + (this.absentDayLeave(p, d) ? ', ' + this.absentLeaveLabel(p, d) : '');
        },
        absentPicked(p) { return this.absentPick[p.id] ? this.absentListed(p, this.absentPick[p.id]) : null; },
        absentCountOf(p, kind) { return p.days.filter(d => this.absentDecision(p, d)?.decision === kind).length; },
        absentRemarks(p) {
            const n = {};
            p.days.forEach(d => { const x = this.absentDecision(p, d); if (x && x.decision === 'paid' && x.remark) n[x.remark] = (n[x.remark] || 0) + 1; });
            return Object.entries(n);
        },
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
        absentDayLeave(p, d) { return (p.leave || {})[d.date] || null; },
        absentShownDays(p) { return this.absentFilter === 'undecided' ? p.days.filter(d => ! this.absentDecision(p, d)) : p.days; },
        /** People with days to decide that the filter shows: a lens shows those with a day in it. */
        absentShown() { return this.absentPeople().filter(p => this.attLenses.includes(this.absentFilter) ? this.absentLensCount(p, this.absentFilter) : this.absentShownDays(p).length); },
        absentFilterCount(f) {
            if (this.attLenses.includes(f)) return this.attCount(f) ?? '…';
            return this.absentPeople().reduce((n, p) => n + (f === 'all' ? p.days.length : p.days.filter(d => ! this.absentDecision(p, d)).length), 0);
        },
        /** Select all acts only on open days the filter shows (popup: all open days): these shadow the wizard's own for this section. */
        absentShownTickable(p) { return this.absentShownDays(p).filter(d => this.absentIsOpen(p, d)); },
        /** Under a lens filter (late, short, ...) there is no Select all for everyone: it would tick absent days, not the days the filter names. */
        absentEveryone() { return this.attLenses.includes(this.absentFilter) ? [] : this.absentShown().filter(p => ! p.no_clock && this.absentShownTickable(p).length); },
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
        popupPerson() { return this.absent.people.find(p => p.id === this.popup.person) || this.att.people.find(p => p.id === this.popup.person) || null; },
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
.pw-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
.pw-cal-wrap { display: flex; gap: 14px 24px; flex-wrap: wrap; align-items: flex-start; }
.pw-cal { flex: 0 1 500px; min-width: 0; display: flex; flex-direction: column; gap: 3px; }
.pw-cal-row { display: grid; grid-template-columns: repeat(7, minmax(40px, 1fr)); gap: 3px; }
.pw-cal-wd { font-size: 11px; color: var(--muted); text-align: center; }
.pw-cal-slot { min-width: 0; }
.pw-cal-day { position: relative; display: flex; flex-direction: column; justify-content: space-between; width: 100%; height: 40px; padding: 3px 5px; border-radius: 6px; border: 1px solid transparent; background: none; color: var(--muted); font-size: 11px; text-align: left; min-width: 0; }
.pw-cal-day[data-quiet][data-s="off"] { background: var(--canvas); }
.pw-cal-day[data-quiet][data-s="future"] { opacity: .5; }
.pw-cal-day[data-quiet][data-s="holiday"], .pw-cal-day[data-quiet][data-s="leave"] { color: var(--ink); }
label.pw-cal-day { border-color: var(--ink); background: #fff; color: var(--ink); cursor: pointer; }
label.pw-cal-day[data-on] { box-shadow: inset 0 0 0 2px var(--ink); background: var(--canvas); }
label.pw-cal-day:focus-within, button.pw-cal-day:focus-visible { outline: 2px solid var(--red); outline-offset: 1px; }
.pw-cal-box { position: absolute; top: 4px; right: 4px; width: 13px; height: 13px; margin: 0; accent-color: var(--red); }
button.pw-cal-day[data-closed] { border-color: var(--hairline); cursor: pointer; }
button.pw-cal-day[data-tone="unpaid"] { background: #fdecec; color: var(--red); }
button.pw-cal-day[data-tone="paid"] { background: #e8f4ed; color: #1f7a4d; }
button.pw-cal-day[data-picked] { box-shadow: inset 0 0 0 2px var(--ink); }
.pw-cal-mark { position: absolute; top: 3px; right: 6px; font-weight: 700; font-size: 12px; }
.pw-cal-num { font-weight: 600; font-size: 12px; line-height: 1; }
.pw-cal-word { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 10px; line-height: 1.2; }
.pw-cal-sym { display: none; }
.pw-cal-day[data-dim] { opacity: .4; }
.pw-cal-side { flex: 1 1 220px; min-width: 200px; display: flex; flex-direction: column; gap: 8px; }
.pw-cal-detail { font-size: 12.5px; color: var(--ink); background: var(--canvas); border-radius: 8px; padding: 8px 10px; line-height: 1.45; }
.pw-cal-legend { display: flex; flex-wrap: wrap; gap: 4px 12px; font-size: 11.5px; color: var(--muted); margin-top: 8px; }
.pw-cal-legend > span { display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; }
.pw-cal-key { display: inline-flex; align-items: center; justify-content: center; width: 16px; height: 14px; border-radius: 3px; border: 1px solid transparent; font-style: normal; font-size: 9px; font-weight: 700; color: var(--ink); }
.pw-cal-key[data-k="open"] { border-color: var(--ink); background: #fff; }
.pw-cal-key[data-k="paid"] { background: #e8f4ed; color: #1f7a4d; border-color: var(--hairline); }
.pw-cal-key[data-k="unpaid"] { background: #fdecec; color: var(--red); border-color: var(--hairline); }
.pw-cal-key[data-k="off"] { background: var(--canvas); }
.pw-cal-day[data-quiet][tabindex] { cursor: pointer; }
.pw-cal-day[data-quiet][data-marked] .pw-cal-word, .pw-cal-day[data-quiet][data-marked] .pw-cal-sym, .pw-cal-key[data-k="late"] { color: #a15c00; font-weight: 700; }
.pw-cal-key[data-k="late"] { width: auto; padding: 0 2px; background: #fff4e0; font-size: 10px; }
.pw-cal-day[data-quiet][data-marked] .pw-cal-word, .pw-cal-day[data-quiet][data-marked] .pw-cal-sym { font-size: 11px; }
.pw-cal-day[data-quiet][data-picked], .pw-cal-day[data-quiet]:focus-visible { box-shadow: inset 0 0 0 2px var(--ink); outline: none; }
@media (max-width: 640px) { section[aria-labelledby="pw-absent-title"] { padding: 14px 5px !important; } .pw-absent-days { padding: 0 0 10px !important; } .pw-cal-row { grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 2px; } .pw-cal { flex-basis: 100%; } .pw-cal-word { display: none; } .pw-cal-sym { display: block; font-size: 10px; line-height: 1; text-align: center; font-weight: 600; } .pw-cal-side { min-width: 0; flex-basis: 100%; } .pw-cal-day { padding: 3px; } }
@media (max-width: 640px) { .pw-absent-tools { flex: 1 1 100%; } .pw-absent-search { flex: 1 1 100%; width: auto; } .pw-absent-filter { flex: 1 1 auto; } .pw-absent-all { flex: 1 1 auto; justify-content: center; }
    .pw-absent-row { flex-wrap: wrap; } .pw-absent-who { flex-basis: calc(100% - 30px); } .pw-absent-state { flex-basis: 100%; padding-left: 22px; } }
@media (max-width: 640px) { .pw-absent-grid { grid-template-columns: repeat(auto-fill, minmax(108px, 1fr)); } .pw-absent-day { padding: 6px 8px; } }</style>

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
                <div x-show="popupPerson()?.days?.length" style="border-top:1px solid var(--hairline);padding-top:12px;">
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
