{{-- Apply tab — one application, asked as three questions.

     Replaces the single long form that used to open this screen. Every rule the
     server enforces is now stated at the step it applies to, against the balance
     it spends, so a request is either sendable or it says why it is not — instead
     of four permanently-open hint paragraphs and a POST that comes back red.

     Params: $leaveTypes, $balances, $leaveMeta (see screens/leave.blade.php),
     $teamLeave, $approvalChain. --}}
@php
    $balByType = $balances->keyBy('leave_type_id');

    // Only the types that apply to this person. HR ticks those on Leave Setup and the tick
    // is stored as a balance row, so a type with a real quota and no row for you is one you
    // are not entitled to — an intern with no annual leave should not be offered it at all,
    // rather than shown a balance that reads "Not set up". Quota-less types (Unpaid) carry
    // no row by design and stay open to everyone. A type that spends another type's quota
    // (Emergency off Annual) stays open too: probation staff and interns hold no Annual
    // row, and their emergency is approved as unpaid rather than refused.
    // LeaveController::store() re-checks this.
    $leaveTypes = $leaveTypes->reject(function ($t) use ($leaveTypes, $balByType) {
        if ($t->deducts_from_leave_type_id) {
            return false;
        }

        // A granted type (Replacement) has no yearly entitlement — its quota is whatever
        // HR granted — so "no balance row" is what "no quota granted to you" looks like.
        return ($t->entitlement > 0 || $t->is_hr_granted_only) && ! $balByType->has($t->id);
    });

    /**
     * Per-type facts the form reasons about client-side: the notice rule, whether a
     * document is required, and which balance the days actually come off (Emergency
     * spends Annual, so it must show Annual's numbers, not its own).
     *
     * @var array<int, array{notice:int, unplanned:bool, doc:bool, name:string, balName:string, balLeft:float|null, balQuota:float|null, unpaidOnly:bool, calendar:bool}>
     */
    $applyYears ??= [];
    $bareName = fn (string $name): string => preg_replace('/\s+leave$/i', '', $name) ?: $name;
    $applyMeta = $leaveTypes->mapWithKeys(function ($t) use ($balByType, $leaveTypes, $applyYears, $bareName) {
        $balTypeId = $t->deducts_from_leave_type_id ?: $t->id;
        $balType = $t->deducts_from_leave_type_id ? $leaveTypes->firstWhere('id', $balTypeId) : $t;
        $bal = $balByType->get($balTypeId);

        // Spends a quota this person does not hold (Emergency for someone with no Annual
        // row): there is no balance to count down, every day is approved as unpaid. The
        // balance copy and the usage bar are nulled out so the form stops promising a
        // deduction from a balance that does not exist.
        $unpaidOnly = (bool) $t->deducts_from_leave_type_id && ! $bal;

        return [$t->id => [
            'notice' => (int) $t->min_notice_days,
            'unplanned' => (bool) $t->is_unplanned,
            'doc' => (bool) $t->requires_attachment,
            'name' => $t->name,
            'deducts' => $t->deducts_from_leave_type_id && ! $unpaidOnly ? ($balType?->name) : null,
            'balName' => $balType?->name ?? $t->name,
            'balLeft' => $bal ? (float) $bal->balance : null,
            'balQuota' => ! $unpaidOnly && $bal && $bal->effectiveEntitlement() > 0 ? $bal->effectiveEntitlement() : null,
            'unpaidOnly' => $unpaidOnly,
            // The screen adds "leave" after the name; a type already called "Annual Leave"
            // must not read "Annual Leave leave".
            'n' => $bareName($t->name),
            'calendar' => (bool) $t->counts_calendar_days,
            // Year => quota / left / free (pending counted) of the balance the days come off.
            // quota: the days are charged per year and may split onto unpaid (see
            // LeaveLedger::plan); false for a type with no balance at all (Unpaid).
            'years' => (object) ($applyYears[$balTypeId] ?? []),
            'quota' => ! $t->is_hr_granted_only && (isset($applyYears[$balTypeId]) || $t->deducts_from_leave_type_id),
            // Malay names in their natural order ("Cuti kecemasan"), and the balance's own
            // short names for the day list ("Annual 2026").
            'ms' => \App\Models\LeaveType::malayName($t->name),
            'balN' => $bareName($balType?->name ?? $t->name),
            'balMs' => \App\Models\LeaveType::malayName($balType?->name ?? $t->name),
            // The day tiles' names: short on a tile ("Tahunan 2026"), full on the balance line.
            'tileName' => \App\Models\LeaveType::tileNames($balType?->name ?? $t->name),
            'isUnpaid' => (bool) $t->is_unpaid,
        ]];
    })->toArray();

    // Approved leave already on the books, so overlapping dates are flagged while the
    // dates can still be changed rather than in a panel read after submitting.
    // The person applying is left out: their own leave is refused as an overlap, not
    // listed as someone else being away.
    $teamRanges = $teamLeave->when(isset($applyFor) && $applyFor, fn ($c) => $c->where('employee_id', '!=', $applyFor->id))->map(fn ($l) => [
        'name' => $l->employee?->display_name,
        'from' => $l->date_from->toDateString(),
        'to' => $l->date_to->toDateString(),
    ])->filter(fn ($r) => $r['name'])->values()->all();

    // What a whole day of leave costs on each date (work days 1, special half days 0.5; days
    // off and public holidays absent), from the same code as countDays(), so the preview can
    // never disagree with the server.
    $dayFractions = \App\Models\LeaveRequest::dayFractions(now()->subYear()->startOfDay(), now()->addYears(2)->startOfDay());
    // Public holiday names over the same window, for the grey day tiles.
    $holidayNames = \App\Models\PublicHoliday::whereBetween('date', [now()->subYear()->toDateString(), now()->addYears(2)->toDateString()])
        ->get(['date', 'name'])->mapWithKeys(fn ($h) => [$h->date->toDateString() => $h->name])->all();

    // The four types an employee actually reaches for. The other six are a click away
    // rather than in a ten-row dropdown that buries the common case. Matched without a
    // trailing "leave": a company that calls it "Annual Leave" must still see it up front.
    $primarySlugs = ['annual', 'medical', 'emergency', 'replacement'];
    $primary = $leaveTypes->filter(fn ($t) => in_array(\App\Models\LeaveType::slug($t->name), $primarySlugs, true));
    $primary = $primary->isEmpty() ? $leaveTypes->take(4) : $primary;
    $rest = $leaveTypes->reject(fn ($t) => $primary->contains('id', $t->id));

    $selInit = old('leave_type_id', '');
    $verifierName = collect($approvalChain['verifiers'] ?? [])->first()?->name;

    // Where the request actually goes. HR and the directors skip the verify step entirely,
    // so promising them a manager review would be a lie the timeline then contradicts.
    $forOther = isset($applyFor) && $applyFor && $applyFor->user_id !== auth()->id();
    $sendsTo = ($leaveSkipsVerification ?? false)
        ? ($forOther
            ? ['en' => 'Goes straight to management for approval — their role skips the verify step.',
                'ms' => 'Dihantar terus kepada pengurusan untuk kelulusan — peranan mereka melangkau langkah pengesahan.']
            : ['en' => 'Goes straight to management for approval — your role skips the verify step.',
                'ms' => 'Dihantar terus kepada pengurusan untuk kelulusan — peranan anda melangkau langkah pengesahan.'])
        : ($verifierName
            ? ['en' => "Goes to {$verifierName} to verify, then management to approve.",
                'ms' => "Dihantar kepada {$verifierName} untuk sahkan, kemudian pengurusan untuk lulus."]
            : ['en' => 'Goes to your manager to verify, then management to approve.',
                'ms' => 'Dihantar kepada pengurus anda untuk sahkan, kemudian pengurusan untuk lulus.']);
@endphp

@include('partials.on-behalf-picker', ['screen' => 'leave'])

<form id="apply-leave" method="post" action="{{ route('leave.store') }}" enctype="multipart/form-data" x-data="{
        meta: @js($applyMeta),
        team: @js($teamRanges),
        mine: @js($applyOwnLeave ?? []),
        frac: @js((object) $dayFractions),
        hol: @js((object) $holidayNames),
        nowYear: @js(now()->year),
        // Kept up to date by x-effect on the tiles (see dayModel()).
        dm: null,
        sel: @js($selInit ? (int) $selInit : null),
        step: @js($selInit ? 2 : 1),
        showAll: @js($rest->isNotEmpty() && $selInit && $rest->contains('id', (int) $selInit)),
        dateFrom: @js(old('date_from', '')),
        dateTo: @js(old('date_to', '')),
        half: @js(old('half_day_period', '')),
        reason: @js(old('reason', '')),
        fileName: '',

        t() { return this.sel ? this.meta[this.sel] : null; },
        open(n) { if (this.reachable(n)) this.step = n; },
        reachable(n) { return n === 1 || (n === 2 && this.sel) || (n === 3 && this.sel && this.days() > 0); },

        /**
         * Local YYYY-MM-DD. toISOString() converts to UTC first, which in UTC+8 hands
         * back yesterday — the client would then offer a start date the server's notice
         * rule rejects, which is exactly the round trip this form exists to avoid.
         */
        ymd(d) {
            return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        },
        /** Earliest legal start date for the chosen type — mirrors the server's notice rule. */
        minFrom() {
            const m = this.t();
            if (!m || m.unplanned || !m.notice) return '';
            const d = new Date(); d.setHours(0, 0, 0, 0);
            d.setDate(d.getDate() + m.notice);
            return this.ymd(d);
        },
        pick(id) {
            this.sel = id;
            const mf = this.minFrom();
            if (!this.dateFrom || (mf && this.dateFrom < mf)) { this.dateFrom = mf || this.ymd(new Date()); }
            if (!this.dateTo || this.dateTo < this.dateFrom) { this.dateTo = this.dateFrom; }
            this.clamp();
            this.step = 2;
        },
        clamp() {
            const mf = this.minFrom();
            if (mf && this.dateFrom && this.dateFrom < mf) this.dateFrom = mf;
            if (this.dateTo && this.dateFrom && this.dateTo < this.dateFrom) this.dateTo = this.dateFrom;
            // A half day cannot span a range; drop the marker so a multi-day request
            // always posts whole days, the same combination the server rejects.
            if (!this.single() || this.dayCost() !== 1) this.half = '';
        },
        /** What a whole day of leave costs on the first picked date: 1, 0.5, or 0 for a day off. */
        dayCost() { return this.frac[this.dateFrom] || 0; },
        single() { return !!this.dateFrom && this.dateFrom === this.dateTo; },

        /**
         * Working days inclusive, or 0.5 for a half day, summed from the server's per-date
         * map (see LeaveRequest::dayFractions()). A calendar-day type (maternity) counts
         * every day in the range.
         */
        days() {
            if (!this.dateFrom || !this.dateTo) return 0;
            if (this.half) return 0.5;
            if (this.t()?.calendar) return Math.round((new Date(this.dateTo + 'T00:00') - new Date(this.dateFrom + 'T00:00')) / 86400000) + 1;
            let total = 0;
            for (let d = new Date(this.dateFrom + 'T00:00'); d <= new Date(this.dateTo + 'T00:00'); d.setDate(d.getDate() + 1)) {
                total += this.frac[this.ymd(d)] || 0;
            }
            return total;
        },
        /** The year the first day falls in; the bar and the would-remain line read that year. */
        yr() { return (this.dateFrom || this.ymd(new Date())).slice(0, 4); },
        yrData() { const m = this.t(); return m && m.years[this.yr()] ? m.years[this.yr()] : null; },
        /** Each chargeable date and its cost, the same map days() sums. */
        costs() {
            if (!this.dateFrom || !this.dateTo) return [];
            if (this.half) return [[this.dateFrom, 0.5]];
            const out = [];
            for (let d = new Date(this.dateFrom + 'T00:00'); d <= new Date(this.dateTo + 'T00:00'); d.setDate(d.getDate() + 1)) {
                const k = this.ymd(d), f = this.t()?.calendar ? 1 : (this.frac[k] || 0);
                if (f > 0) out.push([k, f]);
            }
            return out;
        },
        /**
         * Mirrors LeaveLedger::split(): each day comes off its own year's free balance
         * (pending requests counted), and once a year runs short the rest of that year is
         * unpaid. null for a type with no yearly balance.
         */
        /**
         * Each chargeable date, paid off its own year's free balance or unpaid: the one walk
         * that split(), the day tiles and the warnings all read (mirrors LeaveLedger::split()).
         */
        walk() {
            const m = this.t();
            if (!m || !m.quota) return null;
            const out = [], free = {}, short = {};
            for (const [k, f] of this.costs()) {
                const y = k.slice(0, 4);
                if (free[y] === undefined) free[y] = m.years[y] ? m.years[y].free : 0;
                const paid = !short[y] && free[y] + 1e-9 >= f;
                if (paid) free[y] -= f; else short[y] = true;
                out.push({ d: k, f, y, paid });
            }
            return out;
        },
        split() {
            const w = this.walk();
            if (!w) return null;
            const res = { paid: {}, unpaid: 0, unpaidYr: {} };
            for (const { f, y, paid } of w) {
                if (paid) res.paid[y] = (res.paid[y] || 0) + f;
                else { res.unpaid += f; res.unpaidYr[y] = (res.unpaidYr[y] || 0) + f; }
            }
            return res;
        },
        /** The picture of the request for partials.leave-day-tiles: a tile per calendar day. */
        dayModel() {
            const m = this.t();
            if (!m || !this.dateFrom || !this.dateTo || !this.days()) return null;
            const w = this.walk(), s = this.split(), byDate = {};
            for (const c of (w || [])) byDate[c.d] = c;
            const charge = Object.fromEntries(this.costs());
            const tiles = [];
            let unpaid = 0;
            for (let d = new Date(this.dateFrom + 'T00:00'); d <= new Date(this.dateTo + 'T00:00'); d.setDate(d.getDate() + 1)) {
                const k = this.ymd(d), y = k.slice(0, 4), f = charge[k] || 0;
                if (!f) { tiles.push({ d: k, k: 'off', y, f: 0, h: this.hol[k] || null }); continue; }
                const c = byDate[k];
                const kind = c ? (c.paid ? (+y > this.nowYear ? 'b' : 'a') : 'u') : (m.isUnpaid ? 'u' : 'p');
                if (kind === 'u') unpaid += f;
                tiles.push({ d: k, k: kind, y, f, h: null });
            }
            const bal = s
                ? [...new Set(tiles.filter(t => t.k !== 'off').map(t => t.y))].filter(y => m.years[y]).sort()
                    .map(y => ({ y, before: m.years[y].free, after: m.years[y].free - (s.paid[y] || 0) }))
                : (m.balLeft !== null && !m.isUnpaid ? [{ y: '', before: m.balLeft, after: m.balLeft - this.days() }] : []);
            return { tiles, name: m.tileName, bal, unpaid };
        },
        /** 4 Jan, 4–5 Jan or 30 Dec – 2 Jan, like the server's LeaveLedger::rangeText(). */
        range(a, b) {
            if (a === b) return this.fmt(a);
            if (a.slice(0, 7) === b.slice(0, 7)) return String(+a.slice(8)) + '–' + this.fmt(b);
            return this.fmt(a) + ' – ' + this.fmt(b);
        },
        /** Per year, the days the year's own balance does not cover: [year, short, asked]. */
        shortYears() {
            const s = this.split();
            if (!s) return [];
            return Object.keys(s.unpaidYr).sort().map(y => [y, s.unpaidYr[y], (s.paid[y] || 0) + s.unpaidYr[y]]);
        },
        shortText(en, sendable) {
            const m = this.t();
            if (!m) return '';
            const n = v => Math.round(v * 10) / 10;
            const d = v => n(v) + (en ? (v === 1 ? ' day' : ' days') : ' hari');
            const each = this.shortYears().map(([y, short, asked]) => {
                const covered = n(asked - short);
                return en
                    ? 'Your ' + m.balN + ' ' + y + ' balance covers ' + (covered ? covered + ' of the ' + d(asked) + ' in ' + y : 'none of the ' + d(asked) + ' in ' + y) + '.'
                    : 'Baki ' + m.balMs.toLowerCase() + ' ' + y + ' anda ' + (covered ? 'hanya cukup untuk ' + covered + ' daripada ' + d(asked) + ' pada ' + y : 'tidak cukup untuk ' + d(asked) + ' pada ' + y) + '.';
            }).join(' ');
            const total = this.shortYears().reduce((a, r) => a + r[1], 0);
            if (!sendable) {
                return each + (en ? ' Shorten the dates, or apply for Unpaid leave instead.' : ' Pendekkan tarikh, atau mohon cuti tanpa gaji.');
            }
            return each + (en
                ? ' You can still send it: ' + d(total) + ' will count as Unpaid leave, so those days are not paid.'
                : ' Anda masih boleh hantar. ' + d(total) + ' akan dikira sebagai cuti tanpa gaji, jadi gaji tidak dibayar untuk hari itu.');
        },
        /** The person's own leave that overlaps these dates. A morning and an afternoon of the same day can sit together. */
        ownClash() {
            if (!this.dateFrom || !this.dateTo) return [];
            return this.mine.filter(r => r.from <= this.dateTo && r.to >= this.dateFrom)
                .filter(r => !(this.single() && r.from === r.to && r.half && this.half && r.half !== this.half))
                .map(r => [r.from < this.dateFrom ? this.dateFrom : r.from, r.to > this.dateTo ? this.dateTo : r.to]);
        },
        ownClashText(en) {
            const c = this.ownClash();
            if (!c.length) return '';
            const list = c.map(([a, b]) => this.range(a, b)).join(', ');
            const other = @js($forOther ?? false);
            return en
                ? (other ? @js(($applyFor->display_name ?? '').' already has leave on ') : 'You already have leave on ') + list + '. Change the dates, or cancel that leave first.'
                : (other ? @js(($applyFor->display_name ?? '').' sudah ada cuti pada ') : 'Anda sudah ada cuti pada ') + list + '. Tukar tarikh, atau batalkan cuti itu dahulu.';
        },
        left() { const y = this.yrData(), m = this.t(); return y ? y.free : (m && m.balLeft !== null ? m.balLeft : null); },
        overBy() {
            const s = this.split();
            if (s) return s.unpaid;
            const l = this.left();
            return l === null ? 0 : Math.max(0, this.days() - l);
        },
        /**
         * Unplanned leave (Emergency) is never refused for being over balance, whether it
         * spends another type's quota (off Annual) or its own: the days past it are
         * approved as Unpaid leave, which carries no quota. LeaveController::store() never
         * blocks this server-side either — see the comment above its balance check.
         */
        overflows() { const m = this.t(); return !!(m && m.unplanned); },

        clashes() {
            if (!this.dateFrom || !this.dateTo) return [];
            // One name per person: an approval split into paid and unpaid rows is still one absence.
            return [...new Set(this.team.filter(r => r.from <= this.dateTo && r.to >= this.dateFrom).map(r => r.name))];
        },
        clashText(en) {
            const n = this.clashes();
            if (!n.length) return '';
            const list = n.length < 2 ? n[0] : n.slice(0, -1).join(', ') + (en ? ' and ' : ' dan ') + n[n.length - 1];
            return en
                ? list + (n.length > 1 ? ' are' : ' is') + ' already away on those days. Your manager sees this too.'
                : list + ' sudah bercuti pada tarikh itu. Pengurus anda juga nampak ini.';
        },

        fmt(d) {
            if (!d) return '—';
            return new Date(d + 'T00:00').toLocaleDateString($store.ui.lang === 'ms' ? 'ms-MY' : 'en-GB', { day: 'numeric', month: 'short' });
        },
        span() {
            if (!this.dateFrom) return '—';
            if (this.single()) {
                const en = $store.ui.lang === 'en';
                const h = this.half === 'am' ? (en ? ', morning' : ', pagi') : this.half === 'pm' ? (en ? ', afternoon' : ', petang') : '';
                return this.fmt(this.dateFrom) + h;
            }
            return this.fmt(this.dateFrom) + ' – ' + this.fmt(this.dateTo);
        },
        dayWord() {
            const en = $store.ui.lang === 'en';
            if (!en) return 'hari';
            return this.days() === 1 ? 'day' : 'days';
        },

        /** Why Send is refused, or '' when the request is sendable. */
        blocker() {
            const m = this.t();
            if (!m) return 'type';
            if (!this.days()) return 'dates';
            if (this.ownClash().length) return 'mine';
            if (this.overBy() > 0 && !this.overflows()) return 'over';
            if (this.reason.trim().length < 3) return 'reason';
            if (m.doc && !this.fileName) return 'doc';
            return '';
        },
    }" x-init="clamp()">
    @csrf
    <input type="hidden" name="leave_type_id" :value="sel">

    @foreach (['date_from', 'date_to', 'half_day_period', 'reason', 'attachment', 'leave_type_id'] as $field)
        @error($field)
            <div class="uj-lv-note" data-tone="bad" style="margin:0 0 14px;">{{ $message }}</div>
        @enderror
    @endforeach

    <div class="uj-lv-steps">
        {{-- 1 · which type. Balance rides on the row you are choosing. --}}
        <div class="uj-lv-step" :data-open="step === 1 ? '' : null" :data-done="sel ? '' : null">
            <button type="button" class="uj-lv-step-head" @click="open(1)">
                <span class="uj-lv-step-n">1</span>
                <span style="flex:1;min-width:0;">
                    <span class="uj-lv-step-q" x-text="$store.ui.lang==='en' ? 'What kind of leave?' : 'Cuti jenis apa?'">What kind of leave?</span>
                    <span class="uj-lv-step-a" x-show="step !== 1" x-cloak
                          x-text="sel ? ($store.ui.lang==='en' ? t().n + ' leave' : t().ms) : ($store.ui.lang==='en' ? 'Not chosen yet' : 'Belum dipilih')"></span>
                </span>
                <span class="uj-lv-step-edit" x-show="step !== 1 && sel" x-cloak
                      x-text="$store.ui.lang==='en' ? 'Change' : 'Tukar'">Change</span>
            </button>
            <div class="uj-lv-fold"><div><div class="uj-lv-fold-in">
                @php
                    // Column years: this year's balance and, while it matters (December, or leave
                    // booked into next year), next year's beside it, headed once above the list.
                    $colYear = $balByType->first(fn ($b) => $b->year)?->year ?? now()->year;
                    $twoCols = ($showNextYear ?? false) && collect($applyYears)->contains(fn ($y) => isset($y[$colYear + 1]));
                    $colYears = $twoCols ? [$colYear, $colYear + 1] : [$colYear];
                    $fmtDays = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
                @endphp
                <div class="uj-lv-types uj-lv-types-yr" style="--cols:{{ count($colYears) }};">
                    <div class="uj-lv-yr-head" aria-hidden="true">
                        <span style="flex:1;"></span>
                        <span class="uj-lv-yr-cols">
                            @foreach ($colYears as $i => $y)
                                <span @if ($i) data-next @endif x-text="$store.ui.lang==='en' ? '{{ $y }} balance' : 'Baki {{ $y }}'">{{ $y }} balance</span>
                            @endforeach
                        </span>
                        <span class="uj-lv-yr-tick"></span>
                    </div>
                    @foreach ($primary->concat($rest) as $t)
                        @php
                            $slug = \App\Models\LeaveType::slug($t->name);
                            $m = $leaveMeta[$slug] ?? [null, '#8a8f98', '#eef0f2', 'Company leave type.', 'Jenis cuti syarikat.'];
                            $isRest = $rest->contains('id', $t->id);
                            $balTypeId = $t->deducts_from_leave_type_id ?: $t->id;
                            $bal = $balByType->get($balTypeId);
                            // Resolved from the loaded collection, not $t->deductsFrom: that
                            // relation is lazy and would fire a query per row.
                            $deductsName = $t->deducts_from_leave_type_id
                                ? ($leaveTypes->firstWhere('id', $t->deducts_from_leave_type_id)?->name ?? 'Annual')
                                : null;
                            // One cell per year with a quota: [year, left, quota].
                            $cells = [];
                            if ($bal && ! $t->deducts_from_leave_type_id && ! $t->is_hr_granted_only) {
                                $cells[] = [$bal->year ?: $colYear, (float) $bal->balance, $bal->effectiveEntitlement()];
                                $next = $twoCols && $bal->year ? ($applyYears[$balTypeId][$bal->year + 1] ?? null) : null;
                                if ($next) {
                                    $cells[] = [$bal->year + 1, (float) $next['left'], $next['quota']];
                                }
                            }
                        @endphp
                        <button type="button" class="uj-lv-type" :aria-pressed="sel === {{ $t->id }}"
                                @click="pick({{ $t->id }})"
                                @if ($isRest) x-show="showAll" x-cloak @endif>
                            <span class="uj-lv-type-ico" style="background:{{ $m[2] }};">
                                @include('partials.leave-type-icon', ['slug' => $slug, 'accent' => $m[1]])
                            </span>
                            <span style="flex:1;min-width:0;">
                                <span class="uj-lv-type-n" x-text="$store.ui.lang==='en' ? @js($bareName($t->name).' leave') : @js(\App\Models\LeaveType::malayName($t->name))">{{ $bareName($t->name) }} leave</span>
                                <span class="uj-lv-type-d" x-text="$store.ui.lang==='en' ? @js($m[3]) : @js($m[4])">{{ $m[3] }}</span>
                            </span>
                            <span class="uj-lv-yr-cols">
                                @if ($t->deducts_from_leave_type_id && ! $bal)
                                    {{-- No row for the quota it spends: the days are unpaid, so say that
                                         rather than pointing at a balance this person does not have. --}}
                                    <span class="uj-lv-yr-txt" x-text="$store.ui.lang==='en' ? 'As needed, unpaid' : 'Ikut perlu, tanpa gaji'">As needed, unpaid</span>
                                @elseif ($t->deducts_from_leave_type_id)
                                    <span class="uj-lv-yr-txt" x-text="$store.ui.lang==='en' ? @js('Uses '.$deductsName) : @js('Ikut '.mb_strtolower(\App\Models\LeaveType::malayName($deductsName)))">Uses {{ $deductsName }}</span>
                                @elseif ($t->is_hr_granted_only && $bal)
                                    {{-- Ad-hoc HR-granted quota (Replacement): entitlement is 0 by
                                         design, so "of X" would read as "of 0". The balance is the only number. --}}
                                    <span class="uj-lv-yr-txt" x-text="$store.ui.lang==='en' ? '{{ $fmtDays($bal->balance) }} days granted' : '{{ $fmtDays($bal->balance) }} hari diberi'">{{ $fmtDays($bal->balance) }} days granted</span>
                                @elseif ($cells)
                                    @foreach ($cells as $i => [$y, $left, $quota])
                                        <span class="uj-lv-yr-cell" @if ($i) data-next @endif @if ($left <= 0) data-zero @elseif ($left <= 3) data-low @endif>
                                            <i x-text="$store.ui.lang==='en' ? '{{ $y }} balance' : 'Baki {{ $y }}'">{{ $y }} balance</i>
                                            <b>{{ $fmtDays($left) }}</b>
                                            <small x-text="$store.ui.lang==='en' ? 'of {{ $fmtDays($quota) }} days' : 'daripada {{ $fmtDays($quota) }} hari'">of {{ $fmtDays($quota) }} days</small>
                                            @if ($left <= 0)
                                                <small class="uj-lv-yr-none" x-text="$store.ui.lang==='en' ? 'None left' : 'Tiada baki'">None left</small>
                                            @endif
                                            @if (! $i && $bal->carriedDays() > 0)
                                                {{-- One pool: the split says where the total came from, not which days go first. --}}
                                                <small class="uj-lv-type-carry"
                                                       x-text="$store.ui.lang==='en' ? '{{ $fmtDays($bal->yearEntitlement()) }} for {{ $bal->year }} + {{ $fmtDays($bal->carriedDays()) }} carried from {{ $bal->year - 1 }}' : '{{ $fmtDays($bal->yearEntitlement()) }} untuk {{ $bal->year }} + {{ $fmtDays($bal->carriedDays()) }} dibawa dari {{ $bal->year - 1 }}'"></small>
                                            @endif
                                        </span>
                                    @endforeach
                                @else
                                    <span class="uj-lv-yr-txt" x-text="$store.ui.lang==='en' ? 'No quota' : 'Tiada kuota'">No quota</span>
                                @endif
                            </span>
                            <svg class="uj-lv-tick" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 13l4 4L19 7"/></svg>
                        </button>
                    @endforeach
                </div>
                @if ($rest->isNotEmpty())
                    <button type="button" class="uj-lv-more" x-show="!showAll" x-cloak @click="showAll = true"
                            x-text="$store.ui.lang==='en' ? 'Show the other {{ $rest->count() }} types' : 'Tunjuk {{ $rest->count() }} jenis lain'"></button>
                @endif

                {{-- Only the rule that applies to the chosen type is rendered. --}}
                <div class="uj-lv-note" data-tone="warn" x-show="t() && t().unplanned && t().deducts" x-cloak
                     x-text="$store.ui.lang==='en'
                        ? 'Emergency leave is not extra entitlement. Every day comes off your ' + (t() ? t().deducts : '') + ' balance, and frequent use is reported to management. If you knew about this in advance, use Annual leave.'
                        : 'Cuti kecemasan bukan kelayakan tambahan. Setiap hari ditolak daripada baki ' + (t() ? t().balMs.toLowerCase() : '') + ' anda, dan penggunaan kerap dilaporkan kepada pengurusan. Jika anda sudah tahu lebih awal, guna cuti tahunan.'"></div>
                <div class="uj-lv-note" data-tone="warn" x-show="t() && t().unpaidOnly" x-cloak
                     x-text="$store.ui.lang==='en'
                        ? 'You have no paid leave balance for this, so every day approved here is unpaid — it is deducted from your salary. Use it only for a real emergency.'
                        : 'Anda tiada baki cuti berbayar untuk ini, jadi setiap hari yang diluluskan adalah tanpa gaji — ia ditolak daripada gaji anda. Guna hanya untuk kecemasan sebenar.'"></div>
                <div class="uj-lv-note" data-tone="info" x-show="t() && !t().unplanned && t().notice > 0" x-cloak
                     x-text="$store.ui.lang==='en'
                        ? 'Apply at least ' + (t() ? t().notice : 0) + ' days ahead — the earliest date you can pick is ' + fmt(minFrom()) + '. Need time off sooner than that? Use Emergency leave.'
                        : 'Mohon sekurang-kurangnya ' + (t() ? t().notice : 0) + ' hari lebih awal — tarikh terawal yang boleh dipilih ialah ' + fmt(minFrom()) + '. Perlu cuti lebih cepat? Guna cuti kecemasan.'"></div>
            </div></div></div>
        </div>

        {{-- 2 · which days, and what it costs. --}}
        <div class="uj-lv-step" :data-open="step === 2 ? '' : null" :data-locked="reachable(2) ? null : ''"
             :data-done="days() > 0 ? '' : null">
            <button type="button" class="uj-lv-step-head" @click="open(2)">
                <span class="uj-lv-step-n">2</span>
                <span style="flex:1;min-width:0;">
                    <span class="uj-lv-step-q" x-text="$store.ui.lang==='en' ? 'Which days?' : 'Hari yang mana?'">Which days?</span>
                    <span class="uj-lv-step-a" x-show="step !== 2" x-cloak
                          x-text="days() ? (days() + ' ' + dayWord() + ' · ' + span()) : '—'"></span>
                </span>
                <span class="uj-lv-step-edit" x-show="step !== 2 && days() > 0" x-cloak
                      x-text="$store.ui.lang==='en' ? 'Change' : 'Tukar'">Change</span>
            </button>
            <div class="uj-lv-fold"><div><div class="uj-lv-fold-in">
                <div class="uj-lv-row2">
                    <div>
                        <label class="uj-lv-field" for="lv-from" x-text="$store.ui.lang==='en' ? 'First day' : 'Hari pertama'">First day</label>
                        <input class="uj-lv-in" id="lv-from" name="date_from" type="date" required
                               x-model="dateFrom" :min="minFrom()" @change="clamp()">
                    </div>
                    <div>
                        <label class="uj-lv-field" for="lv-to" x-text="$store.ui.lang==='en' ? 'Last day' : 'Hari terakhir'">Last day</label>
                        <input class="uj-lv-in" id="lv-to" name="date_to" type="date" required
                               x-model="dateTo" :min="dateFrom" @change="clamp()">
                    </div>
                </div>

                {{-- Morning/afternoon only on a full working day: the server refuses a half of a
                     half day or of a day off, so the form does not offer it. --}}
                <div x-show="single() && (dayCost() === 1 || half)" x-cloak style="margin-top:14px;">
                    <span class="uj-lv-field" x-text="$store.ui.lang==='en' ? 'How much of that day?' : 'Berapa banyak hari itu?'">How much of that day?</span>
                    <div class="uj-lv-half">
                        <button type="button" :data-on="half === '' ? '' : null" @click="half = ''"
                                x-text="$store.ui.lang==='en' ? 'Whole day' : 'Sepanjang hari'">Whole day</button>
                        {{-- The trailing "only" drops on phones (.uj-lv-half-x) so the three fit on one line. --}}
                        <button type="button" :data-on="half === 'am' ? '' : null" @click="half = 'am'"><span
                                x-text="$store.ui.lang==='en' ? 'Morning' : 'Pagi'">Morning</span><span class="uj-lv-half-x"
                                x-text="$store.ui.lang==='en' ? ' only' : ' sahaja'"> only</span></button>
                        <button type="button" :data-on="half === 'pm' ? '' : null" @click="half = 'pm'"><span
                                x-text="$store.ui.lang==='en' ? 'Afternoon' : 'Petang'">Afternoon</span><span class="uj-lv-half-x"
                                x-text="$store.ui.lang==='en' ? ' only' : ' sahaja'"> only</span></button>
                    </div>
                    <input type="hidden" name="half_day_period" :value="half">
                </div>

                <div class="uj-lv-note" data-tone="info" x-show="single() && dayCost() === 0.5 && !(t() && t().calendar)" x-cloak style="margin-top:14px;"
                     x-text="$store.ui.lang==='en'
                        ? 'This is a half working day already, so a whole day of leave here costs 0.5.'
                        : 'Hari ini sudah separuh hari bekerja, jadi cuti sepanjang hari di sini ditolak 0.5.'"></div>
                <div class="uj-lv-note" data-tone="warn" x-show="dateFrom && dateTo && !days() && !(t() && t().calendar)" x-cloak style="margin-top:14px;"
                     x-text="$store.ui.lang==='en'
                        ? (single() ? 'That is not a working day (a day off or public holiday), so no leave is needed.' : 'None of these days are working days, so no leave is needed.')
                        : (single() ? 'Itu bukan hari bekerja (hari cuti atau cuti umum), jadi tiada cuti diperlukan.' : 'Tiada satu pun hari ini hari bekerja, jadi tiada cuti diperlukan.')"></div>

                {{-- What it costs, against what is left. --}}
                <div class="uj-lv-reckon" x-show="days() > 0" x-cloak>
                    <div class="uj-lv-reckon-top">
                        <span class="uj-lv-reckon-n" x-text="days()">0</span>
                        <span class="uj-lv-reckon-w"
                              x-text="dayWord() + ($store.ui.lang==='en' ? ' of ' + (t() ? t().n.toLowerCase() : '') + ' leave' : ' ' + (t() ? t().ms.toLowerCase() : ''))"></span>
                        <span class="uj-lv-reckon-d" x-text="span()"></span>
                    </div>
                    {{-- The days as a picture: what pays for each one, each year's balance before
                         and after, and the unpaid days. Every fact once, here. --}}
                    <div style="padding:0 14px 12px;" x-effect="dm = dayModel()">@include('partials.leave-day-tiles')</div>
                    <div class="uj-lv-note" data-tone="bad" x-show="ownClash().length" x-cloak style="margin:0 14px 12px;"
                         x-text="ownClashText($store.ui.lang === 'en')"></div>
                    <div class="uj-lv-clash" x-show="clashes().length" x-cloak
                         x-text="clashText($store.ui.lang === 'en')"></div>
                </div>

                {{-- Each year is compared with its own balance only. --}}
                <div class="uj-lv-note" data-tone="bad" x-show="overBy() > 0 && !overflows()" x-cloak
                     x-text="split()
                        ? shortText($store.ui.lang==='en', false)
                        : ($store.ui.lang==='en'
                            ? 'That is ' + overBy() + (overBy() === 1 ? ' day' : ' days') + ' more than your ' + (t() ? t().balN : '') + ' balance. Shorten the dates, or apply for Unpaid leave instead.'
                            : 'Itu ' + overBy() + ' hari lebih daripada baki ' + (t() ? t().balMs.toLowerCase() : '') + ' anda. Pendekkan tarikh, atau mohon cuti tanpa gaji.')"></div>

                <div style="margin-top:14px;">
                    <button type="button" class="uj-btn-ghost" style="height:36px;padding:0 15px;font-size:var(--t-sm);"
                            :disabled="!days()" @click="open(3)"
                            x-text="$store.ui.lang==='en' ? 'Next' : 'Seterusnya'">Next</button>
                </div>
            </div></div></div>
        </div>

        {{-- 3 · reason and document. --}}
        <div class="uj-lv-step" :data-open="step === 3 ? '' : null" :data-locked="reachable(3) ? null : ''">
            <button type="button" class="uj-lv-step-head" @click="open(3)">
                <span class="uj-lv-step-n">3</span>
                <span style="flex:1;min-width:0;">
                    <span class="uj-lv-step-q" x-text="$store.ui.lang==='en' ? 'Why do you need it?' : 'Kenapa anda perlukannya?'">Why do you need it?</span>
                    <span class="uj-lv-step-a" x-show="step !== 3" x-cloak
                          x-text="reason.trim().length < 3
                            ? ($store.ui.lang==='en' ? 'Reason still needed' : 'Sebab masih diperlukan')
                            : (t() && t().doc && !fileName ? ($store.ui.lang==='en' ? 'Document still needed' : 'Dokumen masih diperlukan') : (fileName || reason.trim()))"></span>
                </span>
            </button>
            <div class="uj-lv-fold"><div><div class="uj-lv-fold-in">
                <label class="uj-lv-field" for="lv-reason">
                    <span x-text="$store.ui.lang==='en' ? 'Reason' : 'Sebab'">Reason</span>
                    <span class="uj-lv-req" x-text="$store.ui.lang==='en' ? 'Required' : 'Wajib'">Required</span>
                </label>
                <textarea class="uj-lv-in" id="lv-reason" name="reason" rows="2" maxlength="500" required
                          x-model="reason"
                          :placeholder="$store.ui.lang==='en' ? 'Your manager reads this. One line is enough.' : 'Pengurus anda akan baca ini. Satu baris sudah cukup.'"></textarea>

                <div style="margin-top:16px;">
                    <label class="uj-lv-field" for="lv-doc">
                        <span x-text="$store.ui.lang==='en' ? 'Supporting document' : 'Dokumen sokongan'">Supporting document</span>
                        <span class="uj-lv-req" x-show="t() && t().doc" x-cloak x-text="$store.ui.lang==='en' ? 'Required' : 'Wajib'"></span>
                        <span class="uj-lv-opt" x-show="t() && !t().doc" x-cloak x-text="$store.ui.lang==='en' ? '— optional' : '— pilihan'"></span>
                    </label>
                    <div class="uj-lv-file">
                        <input type="file" id="lv-doc" name="attachment" accept=".pdf,.jpg,.jpeg,.png"
                               :required="t() && t().doc"
                               @change="fileName = $event.target.files.length ? $event.target.files[0].name : ''">
                    </div>
                    <div class="uj-lv-note" data-tone="info" x-show="t() && t().doc" x-cloak
                         x-text="$store.ui.lang==='en'
                            ? (t() ? t().n : '') + ' leave needs a document by law — a medical certificate, hospital letter or equivalent. Only you, your manager and HR can open it.'
                            : (t() ? t().ms : 'Cuti ini') + ' perlu dokumen mengikut undang-undang — sijil sakit, surat hospital atau setara. Hanya anda, pengurus anda dan HR boleh membukanya.'"></div>
                    <p style="font-size:var(--t-sm);color:var(--muted);margin:8px 0 0;line-height:1.5;"
                       x-show="!t() || !t().doc" x-cloak
                       x-text="$store.ui.lang==='en' ? 'PDF or photo, up to 8 MB.' : 'PDF atau gambar, sehingga 8 MB.'"></p>
                </div>
            </div></div></div>
        </div>
    </div>

    {{-- The partial carries its own heading, so this must not add a second one. --}}
    @include('partials.approval-chain')

    {{-- The whole request as one sentence, and the only place it can be sent from. --}}
    {{-- Opaque: text scrolling under the sticky bar must not show through it. --}}
    <div class="uj-lv-commit" style="background:#fff;backdrop-filter:none;-webkit-backdrop-filter:none;">
        <span class="uj-lv-commit-t">
            <b x-text="days() && t()
                ? (days() + ' ' + dayWord() + ($store.ui.lang==='en' ? ' of ' + t().n.toLowerCase() + ' leave, ' : ' ' + t().ms.toLowerCase() + ', ') + span())
                : ($store.ui.lang==='en' ? 'Choose a leave type to start' : 'Pilih jenis cuti untuk mula')"></b>
            <span x-text="{
                    type: $store.ui.lang==='en' ? 'Nothing is sent until you press Send.' : 'Tiada apa dihantar sehingga anda tekan Hantar.',
                    dates: $store.ui.lang==='en' ? 'Choose the days first.' : 'Pilih hari dahulu.',
                    mine: $store.ui.lang==='en' ? 'These dates overlap leave already booked.' : 'Tarikh ini bertindih dengan cuti yang sudah ada.',
                    over: $store.ui.lang==='en' ? 'Over your balance — shorten the dates.' : 'Melebihi baki — pendekkan tarikh.',
                    reason: $store.ui.lang==='en' ? 'Say why you need this leave to send it.' : 'Nyatakan sebab cuti ini untuk hantar.',
                    doc: $store.ui.lang==='en' ? 'Attach the required document to send this.' : 'Lampirkan dokumen wajib untuk hantar.',
                    '': $store.ui.lang==='en' ? @js($sendsTo['en']) : @js($sendsTo['ms']),
                }[blocker()]"></span>
        </span>
        <button type="submit" class="uj-btn-primary" style="height:44px;padding:0 22px;" :disabled="!!blocker()">
            <span x-text="$store.ui.lang==='en' ? 'Send application' : 'Hantar permohonan'">Send application</span>
        </button>
    </div>
</form>
