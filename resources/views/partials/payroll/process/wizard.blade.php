{{-- Process Payroll wizard (spec docs/superpowers/specs/2026-09-24-payroll-process-wizard-design.md).
     Worksy's four steps, Period → Condition → Selected Employees → Results, on one page.
     Steps 1 to 3 are one Alpine component around one form; "Process Payroll" posts it to
     payroll.runs.create. Step 4 is server-rendered from ?step=results&run= after the redirect.
     Expects $payrollWizard (BuildsWorkData::payrollWizardData), $wizardResultRun, the readiness
     vars and $errors. --}}
@php
    $wizardSeed = [
        ...$payrollWizard,
        'employerGaps' => $readinessEmployer,
        'absentUrl' => route('payroll.absent-days'),
        'previewUrl' => route('payroll.pull-preview'),
        'results' => $wizardResultRun !== null || ($wizardResultRuns ?? collect())->isNotEmpty(),
        'today' => now()->toDateString(),
        // Final Pay for several leavers: what the server found wrong, per person, [EN, BM] (PayrollController::storeFinalRuns).
        'finalProblems' => session('final_problems'),
        // Review progress in this browser, per company and user (the month is added in the script).
        'reviewStoreKey' => 'amanahku-payroll-review:'.($currentTenant?->id ?? 0).':'.auth()->id(),
        'old' => [
            'period' => old('period', $payrollWizard['defaultPeriod']),
            'kind' => old('kind', ''),
            'payment_date' => old('payment_date', now()->toDateString()),
            'leaver_ids' => collect((array) old('leavers', []))->pluck('employee_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
            'leaver_dates' => (object) collect((array) old('leavers', []))->filter(fn ($l) => is_array($l) && filled($l['employee_id'] ?? null))->mapWithKeys(fn (array $l) => [(int) $l['employee_id'] => (string) ($l['payment_date'] ?? '')])->all(),
            'confirm_earlier' => old('confirm_earlier') === '1',
            'remarks' => old('remarks', ''),
            'mid_month_basis' => old('mid_month_basis', 'cutoff'),
            'mid_month_value' => (string) old('mid_month_value', old('mid_month_basis') === 'percentage' ? 50 : 15),
            // A fresh form starts with every pull unticked, as before.
            'pulls' => collect(['fixed', 'overtime', 'claims', 'unpaid', 'absent'])->mapWithKeys(fn (string $s) => [$s => old('pull_'.$s) === '1'])->all(),
            'pull_remarks' => (array) old('pull_remarks', []),
        ],
    ];
    // [step value, en, ms]: the old Condition step (2) is folded into Review; 4 was never used.
    $wizardSteps = [[1, 'Month', 'Bulan'], [3, 'Review', 'Semak'], [5, 'Results', 'Selesai']];
@endphp
<style>
    .pw-label { display:block;font-size:13px;font-weight:500;color:var(--ink);margin:0 0 6px; }
    .pw-input { width:100%;height:42px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:14px;outline:none;background:#fff;color:var(--ink); }
    .pw-err { font-size:12px;color:var(--error);margin-top:6px; }
    .pw-soon { font-size:10.5px;color:var(--muted-soft);font-weight:400;margin-left:4px; }
    .pw-row { display:flex;gap:12px;align-items:center;flex-wrap:wrap; }
    .pw-tile { width:150px;height:78px;border-radius:10px;border:1px solid var(--hairline);background:#fff;color:var(--ink);font-size:12.5px;font-weight:500;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;cursor:pointer;transition:border-color .15s,background .15s; }
    .pw-tile:hover:not(:disabled) { border-color:var(--red); }
    .pw-tile[aria-pressed="true"] { background:var(--red);border-color:var(--red);color:#fff; }
    .pw-tile:disabled { cursor:not-allowed;color:var(--muted-soft);background:var(--canvas); }
    .pw-fbtn { width:100%;height:36px;border:1px solid var(--hairline);border-radius:8px;background:#fff;color:var(--ink);font-size:12.5px;font-weight:500;cursor:pointer;margin-bottom:7px; }
    .pw-fbtn:hover:not(:disabled) { border-color:var(--red);color:var(--red); }
    .pw-fbtn[aria-pressed="true"] { background:var(--red-tint);border-color:var(--red);color:var(--red); }
    .pw-fbtn:disabled { cursor:not-allowed;color:var(--muted-soft);background:var(--canvas); }
    .pw-box { border:1px solid var(--hairline);border-radius:8px;min-height:180px;max-height:240px;overflow-y:auto;padding:6px; }
    .pw-opt { display:flex;align-items:center;gap:9px;padding:7px 8px;border-radius:6px;font-size:13px;color:var(--ink);cursor:pointer;background:var(--canvas);margin-bottom:5px; }
    .pw-opt-off { cursor:not-allowed;color:var(--muted-soft); }
    .pw-arrow { width:34px;height:34px;border:1px solid var(--hairline);border-radius:8px;background:#fff;color:var(--ink);cursor:pointer;font-size:14px; }
    .pw-arrow:hover { border-color:var(--red);color:var(--red); }
    .pw-pillbtn { height:32px;padding:0 16px;border-radius:9999px;border:1px solid var(--hairline);background:#fff;color:var(--ink);font-size:12.5px;font-weight:500;cursor:pointer; }
    .pw-pillbtn:hover { border-color:var(--red);color:var(--red); }
    .pw-card { border:1px solid var(--hairline);border-radius:10px;padding:10px 14px; }
    .pw-pull { display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;min-height:32px; }
    .pw-pull-name { display:flex;align-items:center;gap:8px;font-size:13px;font-weight:500;color:var(--ink);cursor:pointer; }
    .pw-out { margin-bottom:12px;background:color-mix(in srgb, var(--amber) 8%, #fff);border:1px solid color-mix(in srgb, var(--amber) 40%, var(--hairline));border-radius:10px;padding:14px 16px;color:var(--amber-ink); }
    .pw-out ul { list-style:none;margin:12px 0 0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(min(270px,100%),1fr));gap:6px; }
    .pw-out li { display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 10px;background:#fff;border:1px solid color-mix(in srgb, var(--amber) 22%, var(--hairline));border-radius:8px; }
    .pw-fixlink { color:var(--red);font-size:12.5px;font-weight:500;text-decoration:none;white-space:nowrap; }
    .pw-fixlink:hover { text-decoration:underline;text-underline-offset:3px; }
    .pw-summary { min-width:150px;padding:12px 16px;border-radius:10px;background:var(--canvas);text-align:center; }
    .pw-sumbar { border:1px solid var(--hairline);border-radius:12px;padding:18px 20px;margin-bottom:16px;display:grid;grid-template-columns:auto 1fr auto;gap:14px;align-items:center; }
    /* Phone: Back and Process Payroll share the top row, the summary goes under them. */
    @media (max-width: 720px) {
        .pw-sumbar { grid-template-columns:1fr auto; }
        .pw-sumbar > div { grid-column:1 / -1;order:3; }
        .pw-sumbar .pw-summary { min-width:0;flex:1 1 90px; }
    }
    .pw-av { width:34px;height:34px;border-radius:50%;background:var(--info);color:#fff;font-size:12px;font-weight:600;display:flex;align-items:center;justify-content:center;flex-shrink:0; }
    .pw-switch { position:relative;display:inline-block;width:38px;height:22px;flex-shrink:0; }
    .pw-switch input { position:absolute;opacity:0;width:0;height:0; }
    .pw-switch span { position:absolute;inset:0;background:var(--hairline);border-radius:9999px;cursor:pointer;transition:background .15s; }
    .pw-switch span::after { content:'';position:absolute;top:3px;left:3px;width:16px;height:16px;border-radius:50%;background:#fff;transition:transform .15s var(--ease); }
    .pw-switch input:checked + span { background:var(--red); }
    .pw-switch input:checked + span::after { transform:translateX(16px); }
    .pw-switch input:focus-visible + span { outline:2px solid var(--red);outline-offset:2px; }
    .pw-table { width:100%;border-collapse:collapse;font-size:12.5px; }
    .pw-table th { text-align:left;padding:8px 10px;color:var(--muted);font-size:11px;font-weight:500;text-transform:uppercase;letter-spacing:.5px; }
    .pw-table td { padding:9px 10px;border-top:1px solid var(--hairline-soft);vertical-align:middle; }
    .pw-pager button { width:28px;height:28px;border:1px solid var(--hairline);border-radius:6px;background:#fff;cursor:pointer;color:var(--ink); }
    .pw-pager button:disabled { color:var(--muted-soft);cursor:not-allowed; }
    /* Final Pay tick list (SPEC-20261230 part B). */
    .pw-lv { border:1px solid var(--hairline);border-radius:10px;overflow:hidden; }
    .pw-lv-head { display:flex;align-items:center;justify-content:space-between;gap:8px 14px;flex-wrap:wrap;padding:10px 14px;background:var(--canvas);border-bottom:1px solid var(--hairline); }
    .pw-lv-all { display:inline-flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:var(--ink);cursor:pointer; }
    .pw-lv-all input[type=checkbox], .pw-lv-row input[type=checkbox] { accent-color:var(--red);width:16px;height:16px;margin:0;flex-shrink:0; }
    .pw-lv-count { font-size:12.5px;font-weight:600;color:var(--red);font-family:var(--font-mono); }
    .pw-lv-search { padding:8px 14px;border-bottom:1px solid var(--hairline); }
    .pw-lv-list { list-style:none;margin:0;padding:0;max-height:380px;overflow-y:auto; }
    .pw-lv-list > li + li { border-top:1px solid var(--hairline); }
    .pw-lv-row { display:flex;align-items:flex-start;gap:10px 12px;padding:10px 14px;cursor:pointer; }
    .pw-lv-list > li[data-reason] .pw-lv-row { cursor:not-allowed;background:color-mix(in srgb, var(--canvas) 60%, #fff); }
    .pw-lv-list > li[data-reason] .pw-lv-name { color:var(--muted); }
    .pw-lv-who { flex:1 1 auto;min-width:0;display:flex;flex-direction:column;gap:1px; }
    .pw-lv-name { font-size:13px;font-weight:500;color:var(--ink);overflow-wrap:anywhere; }
    .pw-lv-sub { font-size:11.5px;color:var(--muted);overflow-wrap:anywhere; }
    .pw-lv-reason { font-size:11.5px;color:var(--error);overflow-wrap:anywhere; }
    .pw-lv-reason[data-tone=monthly_draft] { color:var(--amber-ink); }
    .pw-lv-reason[data-tone=monthly_final] { color:var(--body); }
    .pw-lv-reason[data-tone=monthly_paid] { color:var(--success); }
    .pw-lv-act { display:flex;flex-wrap:wrap;align-items:center;gap:4px 10px;margin-top:3px; }
    .pw-lv-hint { font-size:11.5px;color:var(--muted); }
    .pw-lv-group { border-top:1px solid var(--hairline); }
    .pw-lv-group > button { width:100%;display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 14px;background:none;border:0;cursor:pointer;font-size:12.5px;font-weight:600;color:var(--body);text-align:left; }
    .pw-lv-when { flex:0 0 auto;display:flex;flex-direction:column;align-items:flex-end;gap:3px;font-size:12px;color:var(--body);white-space:nowrap; }
    .pw-lv-month { font-size:11px;font-weight:600;padding:1px 8px;border-radius:9999px;background:var(--canvas);color:var(--muted); }
    .pw-lv-month[data-earlier] { background:color-mix(in srgb, var(--amber) 14%, #fff);color:var(--amber-ink); }
    .pw-lv-empty { padding:14px;text-align:center;font-size:12.5px;color:var(--muted); }
    .pw-lv-earlier { margin-top:10px;font-size:12.5px;line-height:1.5;background:color-mix(in srgb, var(--amber) 8%, #fff);border:1px solid color-mix(in srgb, var(--amber) 40%, var(--hairline));border-radius:10px;padding:10px 14px;color:var(--amber-ink); }
    .pw-fp-table td { vertical-align:top; }
    .pw-fp-date { height:34px;font-size:13px;width:150px; }
    @media (max-width: 560px) {
        .pw-lv-row { flex-wrap:wrap; }
        .pw-lv-when { flex-basis:100%;flex-direction:row;align-items:center;justify-content:flex-start;gap:8px;padding-left:26px;white-space:normal; }
    }
</style>
<script>
/**
 * The Process Payroll wizard. seed = BuildsWorkData::payrollWizardData() plus old input.
 * Filters, selection and the include toggles live here; only the form fields are posted.
 */
function payrollWizard(seed) {
    const FILTERS = [
        ['gender', 'Gender', 'Jantina', 'list', 'gender'],
        ['marital_status', 'Marital Status', 'Status Perkahwinan', 'list', 'marital_status'],
        ['children', 'No of Children', 'Bilangan Anak', 'off'],
        ['service_year', 'Service Year', 'Tahun Perkhidmatan', 'range', 'joined_at'],
        ['age', 'Age', 'Umur', 'range', 'date_of_birth'],
        ['date_offered', 'Date Offered', 'Tarikh Tawaran', 'off'],
        ['date_hired', 'Date Hired', 'Tarikh Diambil Bekerja', 'date', 'joined_at'],
        ['date_confirmed', 'Date Confirmed', 'Tarikh Disahkan', 'date', 'confirmed_at'],
        ['date_resigned', 'Date Resigned', 'Tarikh Berhenti', 'date', 'resigned_at'],
        ['salary', 'Basic Salary Range Criteria', 'Julat Gaji Pokok', 'range', 'salary'],
        ['pay_mode', 'Pay Mode', 'Mod Gaji', 'list', 'pay_mode'],
        ['payment_method', 'Payment Method', 'Kaedah Bayaran', 'list', 'payment_method'],
        ['employment_type', 'Employment Type', 'Jenis Pekerjaan', 'list', 'employment_type'],
        ['status', 'Employee Status', 'Status Pekerja', 'list', 'status'],
        ['department', 'Department', 'Jabatan', 'list', 'department'],
        ['job_grade', 'Grade', 'Gred', 'list', 'job_grade'],
        ['position', 'Position', 'Jawatan', 'list', 'position'],
        ['direct_report', 'Direct Report', 'Pelapor Terus', 'list', 'direct_report'],
        ['custom', 'Custom Fields', 'Medan Tersuai', 'off'],
        ['company', 'Company', 'Syarikat', 'off'],
        ['location', 'Location', 'Lokasi', 'list', 'location'],
        ['primary_location', 'Primary Location', 'Lokasi Utama', 'off'],
        ['branch', 'Branches', 'Cawangan', 'list', 'branch'],
        ['category', 'Categories', 'Kategori', 'list', 'category'],
        ['cost_centre', 'Cost Centres', 'Pusat Kos', 'off'],
        ['division', 'Divisions', 'Bahagian', 'list', 'division'],
        ['schedule', 'Schedules', 'Jadual', 'off'],
        ['nationality', 'Nationalities', 'Kewarganegaraan', 'list', 'nationality'],
        ['race', 'Races', 'Bangsa', 'list', 'race'],
        ['religion', 'Religions', 'Agama', 'list', 'religion'],
        ['line', 'Lines', 'Barisan', 'list', 'line'],
        ['section', 'Sections', 'Seksyen', 'list', 'section'],
    ].map(([key, en, ms, type, field]) => ({ key, en, ms, type, field }));
    const PER_PAGE = 50;
    const byId = Object.fromEntries([...seed.people, ...seed.leavers].map(p => [p.id, p]));

    return {
        filterDefs: FILTERS,
        people: seed.people,
        leavers: seed.leavers,
        outside: seed.outside,
        // PCB reminder for the chosen period (PcbMissingPay). Never blocks the run.
        pcbByPeriod: seed.pcbByPeriod,
        pcbList() { return this.pcbByPeriod[this.period] || []; },
        company: seed.company,
        employerGaps: seed.employerGaps,
        step: seed.results ? 5 : 1,
        period: seed.old.period,
        kind: seed.old.kind,
        paymentDate: seed.old.payment_date,
        // Final Pay: the ticked leavers, each one's pay date, and the double pay check for earlier months.
        leaverIds: seed.old.leaver_ids,
        leaverQ: '',
        finalDates: { ...seed.old.leaver_dates },
        payMode: 'last',
        oneDate: '',
        confirmEarlier: seed.old.confirm_earlier,
        finalProblems: seed.finalProblems || null,
        remarks: seed.old.remarks,
        mmBasis: seed.old.mid_month_basis,
        mmValue: seed.old.mid_month_value,
        errs: {},
        someOpen: false,
        method: 'all',
        filterQ: '',
        filters: [],
        selection: [],
        on: {},
        additional: [],
        addPick: '',
        q: '',
        page: 1,
        // The posted pull_* ticks. Pull Attendance Data is only a screen control over overtime, unpaid and absent.
        pulls: seed.old.pulls,
        // Days without clock in: candidate days come from the server for the chosen period; every day starts unticked.
        absent: { people: [], until: null, loading: false, error: false },
        absentOn: {},
        absentQ: '',
        absentFor: null,
        // Step 1 "Lihat": what each pull would take (PayrollController::pullPreview), and HR's note per person per source.
        pv: { key: null, loading: false, error: false, sources: {} },
        pvOpen: null,
        pvQ: '',
        pvOpener: null,
        remarksBy: Object.fromEntries(['fixed', 'overtime', 'claims', 'unpaid'].map(s => [s, { ...((seed.old.pull_remarks || {})[s] || {}) }])),

        t(en, ms) { return this.$store.ui.lang === 'en' ? en : ms; },
        initials(name) { return (name || '?').trim().split(/\s+/).slice(0, 2).map(w => w[0]).join('').toUpperCase(); },
        person(id) { return byId[id]; },

        init() {
            // "Only some staff": a filter change updates the Review list at once.
            this.$watch('filters', () => { if (this.step === 3 && this.method === 'all') this.refilter(); });
            this.loadPreview();
            ['period', 'kind', 'leaverIds'].forEach(k => this.$watch(k, () => this.loadPreview()));
            // A Final Pay the server refused comes back on Review, with each problem beside the person.
            if (this.finalProblems && this.kind === 'final' && this.leaverIds.length && ! seed.results) this.$nextTick(() => this.nextFromPeriod());
            // Review needs the Lihat counts for its "not ticked" line: load them if they are not in yet.
            this.$watch('step', s => { if (s === 3) this.loadPreview(); });
            this.reviewPrune();
            this.$watch(() => JSON.stringify(this.reviewState()), () => this.reviewSave());
        },

        // ── Save and continue the review (SPEC-20261229-decided-days 6 to 8) ──
        // Decisions are saved on the server at once; what this browser keeps is the rest of the same review: month, payment date,
        // pull switches, who is switched off, and boxes ticked but not decided yet. Ids, dates and switches only, never typed text,
        // per company, user and month. An entry goes when every day is decided, when the month has a Month End run, or after 60 days.
        reviewTicks: null,
        reviewNotesLost: false,
        reviewKey(period) { return seed.reviewStoreKey + ':' + period; },
        /** Decided and total absent days for the people in the run, from the decisions the server sent. */
        reviewProgress() {
            const inRun = this.includedIds(), people = this.absent.people.filter(p => inRun.includes(p.id));
            return { decided: people.reduce((n, p) => n + p.days.filter(d => (p.decisions || {})[d.date]).length, 0), total: people.reduce((n, p) => n + p.days.length, 0) };
        },
        reviewHasNotes() { return !! (this.remarks || '').trim() || Object.values(this.remarksBy).some(byId => Object.values(byId).some(t => t && String(t).trim())); },
        reviewState() {
            if (this.step !== 3 || this.kind !== 'monthly' || ! this.absentWanted() || this.absent.loading || this.absent.error || this.reviewTicks !== null) return null;
            const undecided = new Set(this.absent.people.flatMap(p => p.days.filter(d => ! (p.decisions || {})[d.date]).map(d => this.absentKey(p, d))));
            return { period: this.period, kind: this.kind, paymentDate: this.paymentDate || null, pulls: { ...this.pulls }, hadNotes: this.reviewHasNotes(),
                method: this.method, selection: [...this.selection], off: this.selection.filter(id => ! this.on[id]), additional: [...this.additional],
                ticks: Object.keys(this.absentOn).filter(k => this.absentOn[k] && undecided.has(k)), ...this.reviewProgress() };
        },
        reviewSave() {
            const st = this.reviewState();
            if (! st) return;
            try {
                // Every day decided: nothing is left to continue.
                if (st.decided >= st.total) localStorage.removeItem(this.reviewKey(st.period));
                else localStorage.setItem(this.reviewKey(st.period), JSON.stringify({ ...st, savedAt: Date.now() }));
            } catch (e) {}
        },
        /** One saved entry checked field by field, or null. Typed text from older entries is never carried on, only whether there was some. */
        reviewValid(v, period) {
            const ints = a => Array.isArray(a) && a.every(x => Number.isInteger(x));
            if (! v || typeof v !== 'object' || Array.isArray(v) || v.period !== period || ! /^\d{4}-(0[1-9]|1[0-2])$/.test(period) || v.kind !== 'monthly') return null;
            if (! v.pulls || typeof v.pulls !== 'object' || Array.isArray(v.pulls) || ! ints(v.selection) || ! ints(v.off) || ! ints(v.additional)) return null;
            if (! Array.isArray(v.ticks) || ! v.ticks.every(k => typeof k === 'string' && /^\d+\|\d{4}-\d{2}-\d{2}$/.test(k))) return null;
            if (! Number.isInteger(v.decided) || ! Number.isInteger(v.total) || v.decided < 0 || v.total < 0 || typeof v.savedAt !== 'number') return null;
            if (v.paymentDate != null && ! (typeof v.paymentDate === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v.paymentDate))) return null;
            const pulls = Object.fromEntries(['fixed', 'overtime', 'claims', 'unpaid', 'absent'].filter(k => typeof v.pulls[k] === 'boolean').map(k => [k, v.pulls[k]]));
            const legacyNotes = (typeof v.remarks === 'string' && !! v.remarks.trim())
                || (!! v.remarksBy && typeof v.remarksBy === 'object' && Object.values(v.remarksBy).some(by => !! by && typeof by === 'object' && Object.values(by).some(t => typeof t === 'string' && !! t.trim())));
            return { period, kind: 'monthly', paymentDate: v.paymentDate || null, pulls, hadNotes: v.hadNotes === true || legacyNotes,
                method: ['all', 'manual'].includes(v.method) ? v.method : 'all', selection: v.selection, off: v.off, additional: v.additional, ticks: v.ticks,
                decided: v.decided, total: v.total, savedAt: v.savedAt };
        },
        /** This company and user's saved reviews, each read on its own: a damaged, finished, processed or old one is removed, the others still work. */
        reviewSaved() {
            const out = [], prefix = seed.reviewStoreKey + ':', maxAge = 60 * 86400000;
            let keys = [];
            try { keys = Array.from({ length: localStorage.length }, (_, i) => localStorage.key(i)).filter(k => k && k.startsWith(prefix)); } catch (e) { return out; }
            keys.forEach(k => {
                try {
                    const raw = JSON.parse(localStorage.getItem(k));
                    const v = this.reviewValid(raw, k.slice(prefix.length));
                    if (! v || v.decided >= v.total || seed.monthlyRunPeriods.includes(v.period) || Date.now() - v.savedAt > maxAge) { localStorage.removeItem(k); return; }
                    // Older entries kept typed notes: rewrite them without.
                    if ('remarks' in raw || 'remarksBy' in raw) localStorage.setItem(k, JSON.stringify(v));
                    out.push(v);
                } catch (e) { try { localStorage.removeItem(k); } catch (e2) {} }
            });
            return out;
        },
        reviewPrune() { this.reviewSaved(); },
        /** The newest unfinished review, offered on step 1 as "Continue". */
        reviewOpen() { return this.reviewSaved().sort((a, b) => b.savedAt - a.savedAt)[0] || null; },
        reviewMonth(period) { return new Date(period + '-01T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { month: 'long', year: 'numeric' }); },
        /** Everything is worked out first and set at once, so a bad entry can never leave the wizard half changed. */
        reviewContinue(entry) {
            const v = this.reviewValid(entry, entry && entry.period);
            if (! v) return;
            const pool = this.people.map(p => p.id);
            const selection = v.selection.filter(id => pool.includes(id));
            const next = {
                period: v.period, kind: 'monthly', paymentDate: v.paymentDate || this.paymentDate, errs: {},
                pulls: { ...this.pulls, ...v.pulls }, method: v.method, selection,
                on: Object.fromEntries(selection.map(id => [id, ! v.off.includes(id)])),
                additional: v.additional.filter(id => pool.includes(id) && ! selection.includes(id)),
                remarksBy: Object.fromEntries(Object.keys(this.remarksBy).map(src => [src, {}])),
                addPick: '', q: '', page: 1, reviewTicks: [...v.ticks], reviewNotesLost: v.hadNotes,
            };
            Object.assign(this, next);
            this.loadAbsent();
            // Step 1 may have loaded this month already; then the ticks come back now, else when the list arrives.
            if (! this.absent.loading && ! this.absent.error) this.reviewApplyTicks();
            this.step = 3;
        },
        /** Boxes ticked before leaving come back, only on days still listed and undecided. */
        reviewApplyTicks() {
            if (! this.reviewTicks) return;
            const open = new Set(this.absent.people.flatMap(p => p.days.filter(x => ! (p.decisions || {})[x.date]).map(x => this.absentKey(p, x))));
            this.reviewTicks.filter(k => open.has(k)).forEach(k => { this.absentOn[k] = true; });
            this.reviewTicks = null;
        },

        // ── Step 1, Month ──
        attendanceAll() { return this.pulls.overtime && this.pulls.unpaid && this.pulls.absent; },
        attendanceSome() { return ! this.attendanceAll() && (this.pulls.overtime || this.pulls.unpaid || this.pulls.absent); },
        setAttendance(on) { this.pulls.overtime = on; this.pulls.unpaid = on; this.pulls.absent = on; },
        // Review: a source left unticked that has something waiting this month (the Lihat counts; unknown counts show nothing).
        untickedWaiting() {
            if (this.kind !== 'monthly') return [];
            return [['fixed', 'Monthly allowance/deduction', 'Elaun/Potongan bulanan'], ['claims', 'Claims', 'Tuntutan'], ['overtime', 'Overtime', 'Lebih masa'],
                ['unpaid', 'Unpaid leave', 'Cuti tanpa gaji'], ['absent', 'Days without clock in', 'Hari tanpa clock in']]
                .filter(([src]) => ! this.pulls[src] && this.pvCount(src) > 0)
                .map(([src, en, ms]) => ({ src, en, ms, n: this.pvCount(src) }));
        },
        untickedLine() {
            const month = this.period ? new Date(this.period + '-01T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { month: 'long' }) : '';
            const list = this.untickedWaiting().map(w => this.t(w.en, w.ms) + ' (' + w.n + ' ' + this.t('staff', 'staf') + ')').join(', ');
            return this.t('Not ticked: ' + list + '. This will not go into ' + month + ' pay.', 'Tidak ditanda: ' + list + '. Ini tidak akan masuk gaji ' + month + '.');
        },
        // The same pulls.* the step 1 boxes are bound to, so the posted pull_* fields are what ticking by hand gives.
        tickWaiting() { this.untickedWaiting().forEach(w => { this.pulls[w.src] = true; }); },
        // ── Final Pay tick list (SPEC-20261230 part B) ──
        leaverPicked(id) { return this.leaverIds.includes(id); },
        pickedLeavers() { return this.leavers.filter(l => this.leaverIds.includes(l.id)); },
        /** Leavers already in their last month's monthly payroll sit in their own closed group (leaverRows(true)). */
        inMonthly(l) { return !! (l.flag && l.flag.state.startsWith('monthly')); },
        leaverRows(monthly = false) {
            const q = this.leaverQ.toLowerCase();
            return this.leavers.filter(l => this.inMonthly(l) === monthly && (! q || [l.name, l.staff_id, l.department].join(' ').toLowerCase().includes(q)));
        },
        /** "Select all" takes only the chosen month's leavers who can be picked; earlier months are ticked by hand. */
        monthLeavers() { return this.leavers.filter(l => ! l.reason && l.month === this.period); },
        allMonthOn() { const m = this.monthLeavers(); return m.length > 0 && m.every(l => this.leaverPicked(l.id)); },
        toggleMonth(on) {
            const ids = this.monthLeavers().map(l => l.id);
            this.leaverIds = on ? [...new Set([...this.leaverIds, ...ids])] : this.leaverIds.filter(id => ! ids.includes(id));
            if (on) ids.forEach(id => this.defaultDate(id));
        },
        toggleLeaver(l, on) {
            if (l.reason) return;
            this.leaverIds = on ? [...new Set([...this.leaverIds, l.id])] : this.leaverIds.filter(id => id !== l.id);
            if (on) this.defaultDate(l.id);
        },
        untickLeaver(id) { this.leaverIds = this.leaverIds.filter(x => x !== id); this.selection = this.selection.filter(x => x !== id); },
        earlierPicked() { return this.pickedLeavers().filter(l => this.period && l.month < this.period); },
        // Pay date: each person's last working day (EA s.20) or today, one date for all, or changed per person on Review.
        defaultDate(id) { if (! this.finalDates[id]) { const l = this.person(id); this.finalDates[id] = this.payMode === 'today' ? seed.today : (l && l.last_working_day) || seed.today; } },
        setPayMode(mode) { this.payMode = mode; this.pickedLeavers().forEach(l => { this.finalDates[l.id] = mode === 'today' ? seed.today : l.last_working_day; }); },
        applyOneDate() { if (this.oneDate) this.pickedLeavers().forEach(l => { this.finalDates[l.id] = this.oneDate; }); },
        problemsFor(id) { return ((this.finalProblems || {}).people || {})[id] || []; },
        monthName(period) { return period ? new Date(period + '-01T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { month: 'short', year: 'numeric' }) : ''; },
        dayName(date) { return date ? new Date(date + 'T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { day: 'numeric', month: 'short', year: 'numeric' }) : ''; },
        nextFromPeriod() {
            const e = {};
            if (! this.period) e.period = ['Choose the payroll period.', 'Pilih tempoh gaji.'];
            if (! this.kind) e.kind = ['Choose the payroll cycle.', 'Pilih kitaran gaji.'];
            if (this.kind === 'final' && ! this.leaverIds.length) e.leavers = ['Tick at least one leaver.', 'Tanda sekurang-kurangnya seorang pekerja yang berhenti.'];
            if (this.kind === 'final' && this.earlierPicked().length && ! this.confirmEarlier) e.leavers = ['Confirm the check for leavers from an earlier month first.', 'Sahkan semakan bagi pekerja dari bulan lebih awal dahulu.'];
            this.errs = e;
            if (Object.keys(e).length) return;
            // Straight to Review with everyone available selected; Final Pay is one named leaver.
            if (this.kind === 'monthly') { const v = this.reviewSaved().find(x => x.period === this.period); if (v) this.reviewTicks = v.ticks || []; }
            if (this.absentWanted()) { this.loadAbsent(); if (! this.absent.loading && ! this.absent.error) this.reviewApplyTicks(); }
            this.select(this.kind === 'final' ? 'final' : 'all');
        },

        // ── Who is in the run ──
        eligible() {
            if (this.kind === 'final') return this.pickedLeavers();
            if (this.kind === 'bonus') {
                const ids = seed.bonusByPeriod[this.period] || [];
                return this.people.filter(p => ids.includes(p.id));
            }
            return this.people;
        },
        options(f) {
            return [...new Set(this.eligible().map(p => p[f.field]).filter(v => v !== null && v !== ''))].sort();
        },
        addFilter(def) {
            if (def.type === 'off') return;
            const open = this.filters.find(f => f.key === def.key);
            if (open) { open.open = true; return; }
            this.filters.push({ key: def.key, def, open: true, included: [], qa: '', qi: '', pa: [], pi: [], min: '', max: '', from: '', to: '' });
        },
        hasFilter(key) { return this.filters.some(f => f.key === key); },
        removeFilter(key) { this.filters = this.filters.filter(f => f.key !== key); },
        avail(f) { return this.options(f.def).filter(o => ! f.included.includes(o) && String(o).toLowerCase().includes(f.qa.toLowerCase())); },
        incl(f) { return f.included.filter(o => String(o).toLowerCase().includes(f.qi.toLowerCase())); },
        moveFilter(f, toIncluded) {
            if (toIncluded) { f.included = [...new Set([...f.included, ...f.pa])]; f.pa = []; }
            else { f.included = f.included.filter(o => ! f.pi.includes(o)); f.pi = []; }
        },
        years(d) { return d ? Math.floor((Date.now() - new Date(d)) / 31557600000) : null; },
        matches(p) {
            return this.filters.every(f => {
                const d = f.def;
                if (d.type === 'list') return ! f.included.length || f.included.includes(p[d.field]);
                if (d.type === 'range') {
                    const v = d.key === 'salary' ? p.salary : this.years(p[d.field]);
                    return (f.min === '' || (v !== null && v >= +f.min)) && (f.max === '' || (v !== null && v <= +f.max));
                }
                const v = p[d.field];
                return (! f.from || (v && v >= f.from)) && (! f.to || (v && v <= f.to));
            });
        },
        select(method) {
            this.method = method;
            const ids = method === 'manual' ? [] : this.eligible().filter(p => method === 'final' || this.matches(p)).map(p => p.id);
            this.selection = ids;
            this.on = Object.fromEntries(ids.map(id => [id, true]));
            this.additional = [];
            this.addPick = '';
            this.q = '';
            this.page = 1;
            this.step = 3;
        },

        refilter() {
            const ids = this.eligible().filter(p => this.matches(p)).map(p => p.id);
            this.on = Object.fromEntries(ids.map(id => [id, this.on[id] ?? true]));
            this.selection = ids;
            this.page = 1;
        },

        // ── Step 3, Review ──
        methodLabel() {
            return { all: ['All Available Users', 'Semua Pengguna Tersedia'], manual: ['Manual Selections', 'Pilihan Manual'], final: ['Final Pay', 'Gaji Akhir'] }[this.method];
        },
        rows() {
            const q = this.q.toLowerCase();
            return this.selection.map(id => byId[id]).filter(p => ! q || [p.name, p.position, p.staff_id, p.department].join(' ').toLowerCase().includes(q));
        },
        pages() { return Math.max(1, Math.ceil(this.rows().length / PER_PAGE)); },
        pageRows() { return this.rows().slice((this.page - 1) * PER_PAGE, this.page * PER_PAGE); },
        allOn() { return this.selection.length > 0 && this.selection.every(id => this.on[id]); },
        toggleAll(value) { this.selection.forEach(id => { this.on[id] = value; }); },
        addable() { return this.eligible().filter(p => ! this.selection.includes(p.id) && ! this.additional.includes(p.id)); },
        addEmployee() {
            if (! this.addPick) return;
            this.additional.push(+this.addPick);
            this.addPick = '';
        },
        includedIds() { return this.kind === 'final' ? [...this.leaverIds] : [...this.selection.filter(id => this.on[id]), ...this.additional]; },
        blockers() { return this.includedIds().map(id => byId[id]).filter(p => p && p.blocking.length); },
        pvKind() { return this.kind === 'final' ? 'final' : 'monthly'; },
        pvKey() { return [this.period, this.pvKind(), this.pvKind() === 'final' ? [...this.leaverIds].sort((a, b) => a - b).join(',') : ''].join('|'); },
        pvReady() { return !! this.period && this.kind !== 'bonus' && this.kind !== 'mid_month' && (this.pvKind() !== 'final' || this.leaverIds.length > 0); },
        /** Query for the preview, absent and attendance reads: Final Pay sends every ticked leaver. */
        pvParams(extra = {}) {
            const params = new URLSearchParams({ period: this.period, kind: this.pvKind(), ...extra });
            if (this.pvKind() === 'final') this.leaverIds.forEach(id => params.append('employee_ids[]', id));
            return params;
        },
        loadPreview(force = false) {
            if (! this.pvReady()) return;
            this.loadAbsent(force);
            const key = this.pvKey();
            if (! force && this.pv.key === key && ! this.pv.error) return;
            this.pv = { key, loading: true, error: false, sources: this.pv.key === key ? this.pv.sources : {} };
            const params = this.pvParams();
            fetch(seed.previewUrl + '?' + params, { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject(r))
                .then(d => { if (this.pv.key === key) this.pv = { key, loading: false, error: false, sources: d.sources }; })
                .catch(() => { if (this.pv.key === key) this.pv = { key, loading: false, error: true, sources: {} }; });
        },
        pvCount(src) {
            if (src === 'absent') return this.absent.loading || this.absent.error || this.absentFor !== this.pvKey() ? null : this.absent.people.length;
            return this.pv.loading || this.pv.error || this.pv.key !== this.pvKey() ? null : (this.pv.sources[src] || []).length;
        },
        pvLoading() { return this.pvOpen === 'absent' ? this.absent.loading : this.pv.loading; },
        pvError() { return this.pvOpen === 'absent' ? this.absent.error : this.pv.error; },
        pvMatch(p) { const q = this.pvQ.toLowerCase(); return ! q || [p.name, p.staff_id, p.department].join(' ').toLowerCase().includes(q); },
        // Before Review nobody is picked yet, so the preview shows everyone the cycle pays.
        pvAll() { return this.pvOpen === 'absent' ? this.absent.people : (this.pv.sources[this.pvOpen] || []); },
        pvRows() { return this.pvAll().filter(p => this.pvMatch(p)); },
        pvSum(p) { return p.items.reduce((n, i) => n + i.qty, 0); },
        pvTotal() { return this.pvOpen === 'absent' ? this.pvAll().reduce((n, p) => n + p.days.length, 0) : this.pvAll().reduce((n, p) => n + this.pvSum(p), 0); },
        pvUnit(src) { return { fixed: 'rm', claims: 'rm', overtime: 'hours', unpaid: 'days', absent: 'days' }[src]; },
        pvFmt(n, unit) {
            if (unit === 'rm') return 'RM ' + n.toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            return (Math.round(n * 100) / 100) + ' ' + (unit === 'hours' ? this.t('hours', 'jam') : this.t('days', 'hari'));
        },
        pvDate(d) { return d ? new Date(d + 'T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { day: 'numeric', month: 'short' }) : ''; },
        pvPeriod() { return this.period ? new Date(this.period + '-01T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { month: 'short', year: 'numeric' }) : ''; },
        pvShow(src, ev) { this.pvOpener = ev.currentTarget; this.pvQ = ''; this.pvOpen = src; this.loadPreview(); this.$nextTick(() => this.$refs.pvClose && this.$refs.pvClose.focus()); },
        pvClose() { this.pvOpen = null; this.$nextTick(() => this.pvOpener && this.pvOpener.focus()); },
        // Absent preview → the Review list, where each day is decided. Opening it means HR wants absent days pulled.
        pvToAbsent() {
            this.pvOpen = null;
            this.pulls.absent = true;
            this.nextFromPeriod();
            this.$nextTick(() => { const el = document.getElementById('pw-absent-title'); if (this.step === 3 && el) { el.scrollIntoView({ block: 'start' }); } });
        },
        // A note goes with the run only for someone still in it.
        remarkFields() {
            const inRun = this.includedIds().map(String);
            return Object.entries(this.remarksBy).flatMap(([src, byId]) => Object.entries(byId)
                .filter(([id, text]) => text && text.trim() && inRun.includes(String(id))).map(([id, text]) => ({ name: 'pull_remarks[' + src + '][' + id + ']', text })));
        },
        absentWanted() { return this.pulls.absent && (this.kind === 'monthly' || this.kind === 'final'); },
        // Keyed by period, cycle and leaver: the step 1 preview and Review tick the same absentOn, so a reload for the same key keeps the ticks.
        loadAbsent(force = false) {
            const key = this.pvKey();
            if (! force && this.absentFor === key && ! this.absent.error) return;
            if (this.absentFor !== key) this.absentOn = {};
            this.absentFor = key;
            this.absent = { people: force ? this.absent.people : [], until: this.absent.until, loading: true, error: false };
            const params = this.pvParams();
            fetch(seed.absentUrl + '?' + params, { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject(r))
                .then(d => {
                    if (this.absentFor !== key) return;
                    this.absent = { ...d, loading: false, error: false };
                    this.reviewApplyTicks();
                })
                .catch(() => { if (this.absentFor === key) { this.absent = { people: [], until: null, loading: false, error: true }; this.reviewTicks = null; } });
        },
        absentKey(p, d) { return p.id + '|' + d.date; },
        absentPeople() {
            const inRun = this.includedIds(), q = this.absentQ.toLowerCase();
            return this.absent.people.filter(p => inRun.includes(p.id) && (! q || [p.name, p.staff_id, p.department].join(' ').toLowerCase().includes(q)));
        },
        absentCount(p) { return p.days.filter(d => this.absentOn[this.absentKey(p, d)]).length; },
        absentTotal() { return this.absentPeople().reduce((n, p) => n + this.absentCount(p), 0); },
        absentTickable(p) { return p.days.filter(d => ! d.pending); },
        // "Everyone" skips people with no clock in all month: they may not use the clock at all, so HR ticks them one by one.
        absentEveryone() { return this.absentPeople().filter(p => ! p.no_clock); },
        absentTickAll(people, value) { people.forEach(p => this.absentTickable(p).forEach(d => { this.absentOn[this.absentKey(p, d)] = value; })); },
        absentAllOn(people) { const days = people.flatMap(p => this.absentTickable(p).map(d => this.absentKey(p, d))); return days.length > 0 && days.every(k => this.absentOn[k]); },
        absentDay(date) { return new Date(date + 'T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { weekday: 'short', day: 'numeric', month: 'short' }); },
        absentUntil() { return this.absent.until ? new Date(this.absent.until + 'T00:00:00').toLocaleDateString(this.$store.ui.lang === 'en' ? 'en-GB' : 'ms-MY', { day: 'numeric', month: 'short', year: 'numeric' }) : ''; },
        /** Enter never submits the run form from a field or a submit button; it still adds a line in a textarea and presses an ordinary (type="button") button. */
        enterGuard(e) {
            const el = e.target;
            if (el.tagName === 'TEXTAREA' || (el.tagName === 'BUTTON' && el.type === 'button')) return;
            e.preventDefault();
        },
        canProcess() { return this.includedIds().length > 0 && this.blockers().length === 0 && this.employerGaps.length === 0 && (this.kind !== 'final' || ! this.earlierPicked().length || this.confirmEarlier); },
        // One press, one post: a double click never sends the form twice (the server lock still decides).
        sending: false,
    };
}
</script>

<div class="uj-card" style="padding:24px 24px 28px;margin-bottom:16px;" x-data="payrollWizard(@js($wizardSeed))">
    {{-- Stepper --}}
    <ol style="display:flex;justify-content:center;list-style:none;margin:0 auto 26px;padding:0;max-width:720px;">
        @foreach ($wizardSteps as $i => [$n, $en, $ms])
            <li style="flex:1;position:relative;text-align:center;">
                @if ($i > 0)
                    <span aria-hidden="true" style="position:absolute;top:15px;right:50%;width:100%;height:2px;" :style="{ background: step >= {{ $n }} ? 'var(--red)' : 'var(--hairline)' }"></span>
                @endif
                <span style="position:relative;z-index:1;width:32px;height:32px;border-radius:50%;margin:0 auto 7px;font-size:13px;font-weight:600;display:flex;align-items:center;justify-content:center;"
                      :style="step > {{ $n }} ? { background: 'var(--red)', color: '#fff' } : (step === {{ $n }} ? { background: 'var(--red)', color: '#fff', boxShadow: '0 0 0 4px var(--red-tint)' } : { background: 'var(--canvas)', color: 'var(--muted)' })">
                    <template x-if="step > {{ $n }}"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></template>
                    <template x-if="step <= {{ $n }}"><span>{{ $i + 1 }}</span></template>
                </span>
                <span style="font-size:12.5px;" :style="{ color: step === {{ $n }} ? 'var(--ink)' : 'var(--muted)', fontWeight: step === {{ $n }} ? 600 : 400 }" x-text="t(@js($en), @js($ms))">{{ $en }}</span>
            </li>
        @endforeach
    </ol>

    @if ($wizardResultRun)
        @include('partials.payroll.process.wizard-results', ['run' => $wizardResultRun])
    @elseif (($wizardResultRuns ?? collect())->isNotEmpty())
        @include('partials.payroll.process.wizard-results-final', ['runs' => $wizardResultRuns])
    @else
        @if (session('final_problems'))
            {{-- Final Pay for several leavers: every problem by name, in the language on screen. --}}
            <div role="alert" data-final-problems style="max-width:860px;margin:0 auto 16px;background:var(--red-tint);border:1px solid var(--red);color:var(--error);font-size:12.5px;border-radius:8px;padding:9px 12px;">
                <b x-text="t('Nothing was created. Fix these, or untick the person:', 'Tiada apa dicipta. Betulkan perkara ini, atau nyahtanda orang itu:')">Nothing was created. Fix these, or untick the person:</b>
                <ul style="margin:4px 0 0;padding-left:18px;">
                    <template x-for="(pair, i) in [...Object.values(finalProblems.people || {}).flat(), ...(finalProblems.general || [])]" :key="i"><li x-text="t(pair[0], pair[1])"></li></template>
                </ul>
            </div>
        @elseif ($errors->any())
            <div role="alert" style="max-width:860px;margin:0 auto 16px;background:var(--red-tint);border:1px solid var(--red);color:var(--error);font-size:12.5px;border-radius:8px;padding:9px 12px;">
                <b x-text="t('The run was not created.', 'Run tidak dicipta.')">The run was not created.</b>
                @foreach ($errors->all() as $message)<div>{{ $message }}</div>@endforeach
            </div>
        @endif
        <form method="post" action="{{ route('payroll.runs.create') }}" id="create-run-form"
              :action="kind === 'final' ? @js(route('payroll.runs.final')) : @js(route('payroll.runs.create'))"
              @submit="if (sending) { $event.preventDefault(); return; } sending = true"
              @keydown.enter="enterGuard($event)">
            @csrf
            @include('partials.payroll.process.wizard-period')
            @include('partials.payroll.process.wizard-selected')
            <template x-for="f in remarkFields()" :key="f.name"><input type="hidden" :name="f.name" :value="f.text"></template>
            @include('partials.payroll.process.wizard-preview')
        </form>
    @endif
</div>
