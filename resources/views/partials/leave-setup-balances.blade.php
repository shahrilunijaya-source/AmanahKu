{{--
    Leave Setup → Balances. Two views over the same cells and the same form post:
    "By staff" (one person, every type) and "By leave type" (one type, every person).

    Every editable cell lives in one Alpine object (on = offered to them, bal = days left,
    ent = their own yearly total, null = the type's default). Nothing is rendered as a
    named input: on Save, one hidden input is written per field that differs from the
    page as loaded, with the same names and values the old grid posted. An untouched page
    therefore posts nothing but the token, and switching view, search or filter can never
    drop an edit because the views only read the object.

    Params: $leaveTypes, $setupStaff, $balanceMatrix, $entitlementMatrix, $unpaidUsed.
--}}
@php
    $year = now()->year;
    $days = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
    // Same accents as $leaveMeta in screens/leave.blade.php, keyed by LeaveType::slug().
    $accent = ['annual' => '#2f8f5b', 'medical' => '#2d6fb3', 'hospitalization' => '#2d6fb3', 'maternity' => '#8e5bd6', 'paternity' => '#8e5bd6',
        'replacement' => '#1f8a8a', 'emergency' => '#c0392b', 'compassionate' => '#5b708a', 'marriage' => '#5b708a', 'unpaid' => '#8a8f98'];

    $editable = fn ($t) => ! $t->is_hr_granted_only && ! $t->is_unpaid && ! $t->deducts_from_leave_type_id;
    $typeData = $leaveTypes->map(function ($t) use ($leaveTypes, $accent, $days, $year) {
        $kind = $t->is_hr_granted_only ? 'granted' : ($t->is_unpaid ? 'unpaid' : ($t->deducts_from_leave_type_id ? 'deducts' : 'edit'));
        $src = $leaveTypes->firstWhere('id', $t->deducts_from_leave_type_id);
        // The type's default as a sentence: "Usual entitlement: 15 days; 18 days after 5 years".
        $tiers = $t->serviceTiers();
        $base = $tiers !== [] ? $tiers[0]['days'] : (float) $t->entitlement;
        $later = collect($tiers)->slice(1);

        return [
            'id' => $t->id,
            'n' => $t->name,
            'ms' => \App\Models\LeaveType::malayName($t->name),
            'c' => $accent[\App\Models\LeaveType::slug($t->name)] ?? '#8a8f98',
            'kind' => $kind,
            'src' => $src?->id,
            'srcN' => $src?->name ?? 'Annual',
            'srcMs' => \App\Models\LeaveType::malayName($src?->name ?? 'Annual'),
            'rule' => $kind !== 'edit' ? null : (function () use ($t, $tiers, $base, $later, $days, $year) {
                $en = $days($base).' '.($base == 1 ? 'day' : 'days').$later->map(fn ($x) => '; '.$days($x['days']).' days after '.$x['years'].' '.($x['years'] === 1 ? 'year' : 'years'))->implode('');
                $ms = $days($base).' hari'.$later->map(fn ($x) => '; '.$days($x['days']).' hari selepas '.$x['years'].' tahun')->implode('');
                // Before the rules year everyone keeps the flat figure (LeaveLedger::ruleEntitlement).
                if ($tiers !== [] && $year < \App\Services\LeaveLedger::RULES_FROM) {
                    $flat = $days($t->entitlement);

                    return ['en' => "Usual entitlement: {$flat} days. From ".\App\Services\LeaveLedger::RULES_FROM.": {$en}", 'ms' => "Kelayakan biasa: {$flat} hari. Dari ".\App\Services\LeaveLedger::RULES_FROM.": {$ms}"];
                }

                return ['en' => 'Usual entitlement: '.$en, 'ms' => 'Kelayakan biasa: '.$ms];
            })(),
        ];
    })->values();

    $cells = [];
    $granted = [];
    foreach ($setupStaff as $e) {
        $row = $balanceMatrix->get($e->id);
        $entRow = $entitlementMatrix->get($e->id);
        foreach ($leaveTypes as $t) {
            $bal = $row?->get($t->id);
            if ($editable($t)) {
                // def: what the rules give this person this year (length-of-service tier or flat).
                // cf: days carried in from last year, part of the total but never typed here.
                $cells[$e->id.'_'.$t->id] = ['on' => $bal !== null, 'bal' => $bal, 'ent' => $entRow?->get($t->id),
                    'def' => \App\Services\LeaveLedger::ruleEntitlement($e, $t, $year),
                    'cf' => (float) ($e->leaveBalances->firstWhere('leave_type_id', $t->id)?->carriedDays() ?? 0)];
            } elseif ($t->is_hr_granted_only && $bal !== null) {
                $granted[$e->id.'_'.$t->id] = $bal;
            }
        }
    }
    $staffData = $setupStaff->map(fn ($e) => [
        'id' => $e->id,
        'n' => $e->display_name,
        'sub' => trim(($e->position ?? '').($e->display_name !== $e->name ? ' · '.$e->name : ''), ' ·'),
        'd' => $e->department?->name ?? '',
        'h' => mb_strtolower(trim($e->display_name.' '.$e->name.' '.$e->position)),
    ])->values();
    $departments = $staffData->pluck('d')->filter()->unique()->sort()->values();
    $firstEditable = $typeData->firstWhere('kind', 'edit');
    // Shown beside every name in the list, so HR can scan everyone without clicking.
    $glance = collect(['annual', 'medical'])
        ->map(fn ($slug) => $leaveTypes->first(fn ($t) => $editable($t) && \App\Models\LeaveType::slug($t->name) === $slug))
        ->filter()->map(fn ($t) => $typeData->firstWhere('id', $t->id))->values();
@endphp
<style>
    .lbv { --lbv-pane-h: 640px; }
    .lbv-seg { display: inline-flex; gap: 2px; background: var(--canvas); border: 1px solid var(--hairline-soft); padding: 2px; border-radius: 8px; }
    .lbv-seg button { border: 0; background: transparent; height: 30px; padding: 0 12px; font-size: 12.5px; color: var(--muted); border-radius: 6px; cursor: pointer; white-space: nowrap; }
    .lbv-seg button[aria-pressed=true], .lbv-seg button[aria-selected=true] { background: var(--surface, #fff); color: var(--ink); box-shadow: 0 0 0 1px var(--hairline); font-weight: 600; }
    .lbv-in { height: 34px; padding: 0 10px; border: 1px solid var(--hairline); border-radius: 8px; font-size: 13px; outline: none; background: var(--surface, #fff); color: var(--ink); }
    .lbv-num { font-family: var(--font-mono); }
    .lbv-split { display: grid; grid-template-columns: minmax(260px, 320px) minmax(0, 1fr); gap: 14px; align-items: start; }
    .lbv-pane { height: var(--lbv-pane-h); display: flex; flex-direction: column; min-height: 0; }
    .lbv-scroll { overflow: auto; overscroll-behavior: contain; min-height: 0; flex: 1; }
    .lbv-person { display: flex; align-items: center; gap: 10px; width: 100%; text-align: left; padding: 9px 14px; border: 0; background: none; cursor: pointer; border-bottom: 1px solid var(--hairline-soft); }
    @media (hover: hover) and (pointer: fine) { .lbv-person:hover { background: var(--canvas); } .lbv-trow:hover { background: var(--canvas); } }
    .lbv-person[aria-selected=true] { background: var(--canvas); box-shadow: inset 3px 0 0 var(--red); }
    .lbv-person:focus-visible, .lbv-trow:focus-visible, .lbv-tbtn:focus-visible { outline: 2px solid var(--red); outline-offset: -2px; }
    .lbv-types { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 8px; }
    .lbv-type { border: 1px solid var(--hairline); border-radius: 10px; background: var(--surface, #fff); padding: 10px 12px; }
    .lbv-type.is-open { box-shadow: 0 0 0 1.5px var(--acc); border-color: transparent; }
    .lbv-edit { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto; gap: 6px; align-items: end; }
    .lbv-edit .lbv-in { height: 30px; padding: 0 6px; font-size: 12.5px; width: 100%; }
    .lbv-tbtn { all: unset; display: block; width: 100%; cursor: pointer; box-sizing: border-box; border-radius: 6px; }
    .lbv-bar { display: block; height: 5px; border-radius: 3px; background: var(--hairline-soft); overflow: hidden; margin-top: 6px; }
    .lbv-bar i { display: block; height: 100%; border-radius: 3px; background: var(--acc); transform-origin: left; transition: transform 240ms cubic-bezier(0.23, 1, 0.32, 1); }
    .lbv-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--acc); flex-shrink: 0; }
    .lbv-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 13px; }
    .lbv-table th { position: sticky; top: 0; z-index: 1; background: var(--surface, #fff); box-shadow: inset 0 -1px 0 var(--hairline); text-align: left; padding: 10px 12px; font-size: 12px; font-weight: 600; color: var(--muted); white-space: nowrap; }
    .lbv-table td { padding: 8px 12px; border-bottom: 1px solid var(--hairline-soft); vertical-align: middle; }
    .lbv-sort { all: unset; cursor: pointer; display: inline-flex; gap: 4px; align-items: center; }
    .lbv-sort:focus-visible { outline: 2px solid var(--red); outline-offset: 2px; border-radius: 3px; }
    .lbv-unsaved { width: 6px; height: 6px; border-radius: 50%; background: #a8670b; display: inline-block; flex-shrink: 0; }
    .lbv-back { display: none; }
    .lbv-phone-only { display: none; }
    .lbv-savebar { position: sticky; bottom: 0; z-index: 3; margin-top: 12px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 10px 14px; background: var(--surface, #fff); border: 1px solid var(--hairline); border-radius: 12px; box-shadow: 0 6px 24px rgba(31, 30, 26, .10); }
    @media (max-width: 760px) {
        .lbv-split { grid-template-columns: minmax(0, 1fr); }
        .lbv-pane { height: auto; }
        .lbv-pane .lbv-scroll { max-height: none; overflow: visible; }
        .lbv[data-step=person] .lbv-list { display: none; }
        .lbv[data-step=list] .lbv-detail { display: none; }
        .lbv-back { display: inline-flex; }
        .lbv-who { flex: 1 1 100% !important; order: -1; }
        .lbv-head .lbv-back { order: -2; }
        .lbv-hide-phone { display: none; }
        .lbv-types { grid-template-columns: minmax(0, 1fr); }
        .lbv-table th, .lbv-table td { padding: 8px 6px; }
        .lbv-table th:first-child, .lbv-table td:first-child { padding-left: 14px; }
        .lbv-table .lbv-in { width: 68px !important; padding: 0 4px; }
        .lbv-phone-only { display: inline; }
    }
    @media (prefers-reduced-motion: reduce) { .lbv-bar i { transition: none; } }
</style>

<form method="post" action="{{ route('leave.setup.save') }}" class="lbv" :data-step="step"
      @submit="if (invalid) { $event.preventDefault(); return; } post($el)"
      @resize.window.debounce.150ms="fit()"
      x-init="$nextTick(() => fit()); $watch('view', () => $nextTick(() => fit())); $watch('dirtyCount', (n, was) => { if ((n > 0) !== (was > 0)) guideFold(n > 0); }); window.addEventListener('beforeunload', e => { if (dirtyCount > 0 && ! saving) { e.preventDefault(); e.returnValue = ''; } })"
      x-data="{
          staff: @js($staffData), types: @js($typeData), glance: @js($glance),
          cells: @js((object) $cells), orig: @js((object) $cells), granted: @js((object) $granted), unpaid: @js((object) ($unpaidUsed ?? [])),
          view: 'staff', step: 'list', q: '', dept: '', f: 'all', saving: false,
          cur: @js($staffData->first()['id'] ?? null), open: null, showOff: false,
          tsel: @js($firstEditable['id'] ?? null), sort: 'name', dir: 1, bulk: '', guideWas: null,
          en() { return this.$store.ui.lang === 'en'; },
          fmt(v) { return v === null || v === '' || isNaN(v) ? '0' : String(Number(Number(v).toFixed(1))); },
          tname(t) { return this.en() ? t.n : t.ms; },
          key(e, t) { return e + '_' + t; },
          own(k) { const c = this.cells[k]; return c.ent !== null ? c.ent : c.def; },
          tot(k) { return this.own(k) + (this.cells[k].cf || 0); },
          used(k) { return Math.max(0, this.tot(k) - (this.cells[k].bal || 0)); },
          pct(k) { const t = this.tot(k); return t > 0 ? Math.max(0, Math.min(1, (this.cells[k].bal || 0) / t)) : 0; },
          low(k) { const c = this.cells[k], t = this.tot(k); return c.on && t > 0 && (c.bal || 0) / t <= 0.25; },
          custom(k) { const c = this.cells[k]; return c.on && c.ent !== null && c.ent !== c.def; },
          changed(k, f) { return this.cells[k][f] !== this.orig[k][f]; },
          dirty(k) { return this.changed(k, 'on') || this.changed(k, 'bal') || this.changed(k, 'ent'); },
          personKeys(id) { return this.types.filter(t => t.kind === 'edit').map(t => this.key(id, t.id)); },
          personDirty(id) { return this.personKeys(id).some(k => this.dirty(k)); },
          get invalid() { return Object.values(this.cells).some(c => c.on && (c.bal === null || c.bal < 0 || (c.ent !== null && c.ent < 0))); },
          get dirtyCount() { return Object.keys(this.cells).filter(k => this.dirty(k)).length; },
          {{-- Who the search, department and quick filters leave in view (both views share them). --}}
          get list() {
              const q = this.q.trim().toLowerCase();
              return this.staff.filter(s => (q === '' || s.h.includes(q)) && (this.dept === '' || s.d === this.dept)
                  && (this.f !== 'low' || this.personKeys(s.id).some(k => this.low(k)))
                  && (this.f !== 'custom' || this.personKeys(s.id).some(k => this.custom(k))));
          },
          get person() { return this.staff.find(s => s.id === this.cur) ?? null; },
          offered(t) { return t.kind !== 'edit' || this.cells[this.key(this.cur, t.id)].on; },
          get onTypes() { return this.types.filter(t => this.offered(t)).sort((a, b) => (a.kind !== 'edit') - (b.kind !== 'edit')); },
          get offTypes() { return this.types.filter(t => ! this.offered(t)); },
          choose(id, focusDetail = false) {
              this.cur = id; this.open = null; this.showOff = false; this.step = 'person';
              this.$nextTick(() => { this.root()?.querySelector('.lbv-person[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }); if (focusDetail) this.$refs?.who?.focus(); });
          },
          step1(d) {
              const l = this.list, i = l.findIndex(s => s.id === this.cur);
              const n = l[i === -1 ? 0 : Math.max(0, Math.min(l.length - 1, i + d))];
              if (n) { this.choose(n.id); this.$nextTick(() => this.root()?.querySelector('.lbv-person[aria-selected=true]')?.focus()); }
          },
          get pos() { return this.list.findIndex(s => s.id === this.cur); },
          toggle(t) { this.open = this.open === t.id ? null : t.id; if (this.open) this.$nextTick(() => this.root()?.querySelector('[data-edit=\'' + t.id + '\'] input[type=number]')?.focus()); },
          setOn(k, on) { const c = this.cells[k]; c.on = on; if (on && c.bal === null) c.bal = this.tot(k); },
          num(v) { return v === '' ? null : Number(v); },
          ro(t, id) {
              if (t.kind === 'unpaid') return this.unpaid[id] ?? 0;
              if (t.kind === 'granted') return this.granted[this.key(id, t.id)] ?? null;
              const k = this.key(id, t.src);
              return this.cells[k] ? (this.cells[k].on ? this.cells[k].bal : null) : null;
          },
          roNote(t) {
              if (t.kind === 'unpaid') return this.en() ? 'No quota: days taken without pay in {{ $year }}' : 'Tiada kuota: hari diambil tanpa gaji pada {{ $year }}';
              if (t.kind === 'granted') return this.en() ? 'Given on the Replacement tab, one grant at a time' : 'Diberi di tab Cuti ganti, satu pemberian setiap kali';
              return this.en() ? 'Uses the ' + t.srcN + ' balance, nothing of its own' : 'Guna baki ' + t.srcMs.toLowerCase() + ', tiada baki sendiri';
          },
          get type() { return this.types.find(t => t.id === this.tsel) ?? null; },
          get typeRows() {
              const rows = this.list.map(s => ({ s, k: this.key(s.id, this.tsel) }));
              const by = this.sort === 'name' ? (r => r.s.n.toLowerCase()) : (r => this.cells[r.k].on ? (this.cells[r.k].bal ?? 0) : -1);
              return rows.sort((a, b) => (by(a) < by(b) ? -1 : by(a) > by(b) ? 1 : 0) * this.dir);
          },
          sortBy(s) { this.dir = this.sort === s ? -this.dir : 1; this.sort = s; },
          async fillShown() {
              const v = this.bulk;
              if (v === '' || isNaN(v) || Number(v) < 0) return;
              const keys = this.typeRows.map(r => r.k).filter(k => this.cells[k].on);
              if (keys.length === 0) return;
              const t = this.type, n = keys.length;
              const ok = await this.$store.ask.ask({
                  title: this.en() ? 'Set ' + t.n + ' to ' + this.fmt(v) + ' days for ' + n + ' staff?' : 'Tetapkan ' + t.ms.toLowerCase() + ' kepada ' + this.fmt(v) + ' hari untuk ' + n + ' staf?',
                  body: this.en() ? 'Only the ' + n + ' staff shown and offered this leave change. Nothing is stored until you press Save.' : 'Hanya ' + n + ' staf yang dipaparkan dan layak cuti ini berubah. Tiada apa disimpan sehingga anda tekan Simpan.',
                  ok: this.en() ? 'Set' : 'Tetapkan',
              });
              if (ok) { keys.forEach(k => this.cells[k].bal = Number(v)); this.bulk = ''; }
          },
          {{-- One JSON field with the inputs the old grid enabled (one per changed field): a single
               field cannot be cut short by PHP's max_input_vars, so any number of changes saves. --}}
          post(form) {
              const changes = { applies: {}, balances: {}, entitlements: {} };
              const put = (bag, e, t, v) => { (changes[bag][e] ??= {})[t] = v; };
              for (const k of Object.keys(this.cells)) {
                  const [e, t] = k.split('_'), c = this.cells[k];
                  if (this.changed(k, 'on')) put('applies', e, t, c.on ? 1 : 0);
                  if (this.changed(k, 'bal')) put('balances', e, t, c.bal ?? '');
                  if (this.changed(k, 'ent')) put('entitlements', e, t, c.ent ?? '');
              }
              form.querySelector('input[name=changes]').value = JSON.stringify(changes);
              this.saving = true;
          },
          {{-- While there are unsaved changes the setup guide (bottom right, when setup is unfinished)
               folds to its pill, so the room it reserves below the page shrinks and the save bar and
               panes sit at the bottom instead of mid-screen. Not stored: it comes back afterwards. --}}
          guideFold(fold) {
              const dock = document.querySelector('[data-guide-dock]');
              const g = dock && window.Alpine ? Alpine.$data(dock) : null;
              if (g && 'collapsed' in g) {
                  if (fold && this.guideWas === null) { this.guideWas = g.collapsed; g.collapsed = true; }
                  if (! fold && this.guideWas !== null) { g.collapsed = this.guideWas; this.guideWas = null; }
              }
              this.$nextTick(() => { g?.reserve?.(); this.fit(); });
          },
          {{-- Focus and scroll helpers run in $nextTick, after a re-render: find the form fresh. --}}
          root() { return document.querySelector('form.lbv'); },
          discard() { this.cells = JSON.parse(JSON.stringify(this.orig)); },
          {{-- Desktop: the panes fill the window above the save bar, which then never sits over a row. --}}
          fit() {
              const box = this.$refs.panes; if (! box) return;
              const scroller = box.closest('main') ?? document.scrollingElement;
              const origin = scroller === document.scrollingElement ? 0 : scroller.getBoundingClientRect().top;
              const top = box.getBoundingClientRect().top - origin + scroller.scrollTop;
              const pad = parseFloat(getComputedStyle(scroller).paddingBottom) || 0;
              const bar = this.dirtyCount > 0 ? this.$refs.bar.offsetHeight + 12 : 0;
              box.style.setProperty('--lbv-pane-h', Math.max(260, scroller.clientHeight - top - pad - bar - 4) + 'px');
          },
      }">
    @csrf
    <input type="hidden" name="changes" value="" />

    {{-- Toolbar: view, then the filters both views share. --}}
    <div style="display:flex;align-items:center;gap:10px;margin:0 0 12px;flex-wrap:wrap;">
        <div class="lbv-seg" role="group" :aria-label="en() ? 'View' : 'Paparan'">
            <button type="button" :aria-pressed="view === 'staff'" @click="view = 'staff'"><span x-text="en() ? 'By staff' : 'Ikut staf'">Ikut staf</span></button>
            <button type="button" :aria-pressed="view === 'type'" @click="view = 'type'; step = 'list'"><span x-text="en() ? 'By leave type' : 'Ikut jenis cuti'">Ikut jenis cuti</span></button>
        </div>
        <div class="lbv-seg" role="group" :aria-label="en() ? 'Show' : 'Tunjuk'">
            <button type="button" :aria-pressed="f === 'all'" @click="f = 'all'" x-text="en() ? 'All' : 'Semua'">Semua</button>
            <button type="button" :aria-pressed="f === 'low'" @click="f = 'low'" x-text="en() ? 'Running low' : 'Hampir habis'">Hampir habis</button>
            <button type="button" :aria-pressed="f === 'custom'" @click="f = 'custom'" x-text="en() ? 'Custom total' : 'Jumlah khas'">Jumlah khas</button>
        </div>
        <span style="font-size:12px;color:var(--muted);" x-text="list.length + ' / ' + staff.length + (en() ? ' staff' : ' staf')"></span>
    </div>

    <div x-ref="panes">
    {{-- ======================= BY STAFF ======================= --}}
    <div x-show="view === 'staff'" class="lbv-split">
        <div class="uj-card lbv-pane lbv-list" style="padding:0;">
            <div style="padding:12px;display:flex;flex-direction:column;gap:8px;border-bottom:1px solid var(--hairline);">
                <input type="search" x-model="q" @keydown.escape="q = ''" @keydown.down.prevent="step1(1)" class="lbv-in" style="width:100%;"
                       :placeholder="en() ? 'Search name or nickname' : 'Cari nama atau gelaran'" :aria-label="en() ? 'Search staff' : 'Cari staf'" />
                <select x-model="dept" class="lbv-in" style="width:100%;" :aria-label="en() ? 'Department' : 'Jabatan'">
                    <option value="" x-text="en() ? 'All departments' : 'Semua jabatan'">Semua jabatan</option>
                    @foreach ($departments as $d)
                        <option value="{{ $d }}">{{ $d }}</option>
                    @endforeach
                </select>
            </div>
            @if ($glance->isNotEmpty())
                {{-- Legend for the two figures at the right of each name. --}}
                <div aria-hidden="true" style="display:flex;justify-content:flex-end;gap:10px;padding:6px 14px;font-size:11px;color:var(--muted);border-bottom:1px solid var(--hairline-soft);">
                    <span x-text="en() ? 'Days left:' : 'Baki:'"></span>
                    <template x-for="g in glance" :key="g.id"><span style="display:inline-flex;align-items:center;gap:4px;"><span class="lbv-dot" :style="'width:6px;height:6px;background:' + g.c"></span><span x-text="tname(g).replace(/^Cuti /, '')"></span></span></template>
                </div>
            @endif
            <div class="lbv-scroll" role="listbox" :aria-label="en() ? 'Staff' : 'Staf'" @keydown.down.prevent="step1(1)" @keydown.up.prevent="step1(-1)">
                <template x-for="s in list" :key="s.id">
                    <button type="button" role="option" class="lbv-person" :aria-selected="s.id === cur" :tabindex="s.id === cur ? 0 : -1" @click="choose(s.id, true)">
                        <span style="min-width:0;flex:1;">
                            <span style="display:block;font-size:13px;font-weight:600;color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" x-text="s.n"></span>
                            <span style="display:block;font-size:11.5px;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" x-text="[s.sub, s.d].filter(Boolean).join(' · ') || '—'"></span>
                        </span>
                        <template x-for="g in glance" :key="g.id">
                            <span class="lbv-num" style="display:inline-flex;align-items:center;gap:3px;font-size:11.5px;color:var(--ink);min-width:34px;justify-content:flex-end;">
                                <span class="lbv-dot" :style="'width:6px;height:6px;background:' + g.c" aria-hidden="true"></span>
                                <span x-text="cells[key(s.id, g.id)].on ? fmt(cells[key(s.id, g.id)].bal) : '—'"></span>
                                <span class="uj-sr-only" x-text="' ' + tname(g)"></span>
                            </span>
                        </template>
                        <span x-show="personDirty(s.id)" class="lbv-unsaved" :title="en() ? 'Not saved yet' : 'Belum disimpan'"><span class="uj-sr-only" x-text="en() ? 'not saved yet' : 'belum disimpan'"></span></span>
                    </button>
                </template>
                <p x-show="list.length === 0" style="padding:22px;text-align:center;color:var(--muted);font-size:13px;margin:0;" x-text="en() ? 'Nobody matches that.' : 'Tiada yang sepadan.'"></p>
            </div>
        </div>

        <div class="uj-card lbv-pane lbv-detail" style="padding:0;">
            <template x-if="person">
                <div style="display:flex;flex-direction:column;min-height:0;flex:1;">
                    <div class="lbv-head" style="display:flex;align-items:center;gap:10px;padding:12px 16px;border-bottom:1px solid var(--hairline);flex-wrap:wrap;">
                        <button type="button" class="uj-btn-ghost lbv-back" style="height:32px;padding:0 10px;font-size:12.5px;align-items:center;gap:4px;" @click="step = 'list'">
                            <span aria-hidden="true">‹</span><span x-text="en() ? 'Staff list' : 'Senarai staf'">Senarai staf</span>
                        </button>
                        <div class="lbv-who" style="min-width:0;flex:1;" tabindex="-1" x-ref="who">
                            <h3 style="margin:0;font-size:15px;font-weight:600;color:var(--ink);" x-text="person.n"></h3>
                            <div style="font-size:12px;color:var(--muted);" x-text="[person.sub, person.d].filter(Boolean).join(' · ') || '—'"></div>
                        </div>
                        <span style="font-size:12px;color:var(--muted);" x-show="pos >= 0" x-text="(pos + 1) + ' / ' + list.length"></span>
                        <button type="button" class="uj-btn-ghost" style="height:32px;padding:0 12px;font-size:12.5px;" @click="step1(-1)" :disabled="pos <= 0"><span aria-hidden="true">‹ </span><span x-text="en() ? 'Previous' : 'Sebelum'">Sebelum</span></button>
                        <button type="button" class="uj-btn-ghost" style="height:32px;padding:0 12px;font-size:12.5px;" @click="step1(1)" :disabled="pos === -1 || pos >= list.length - 1"><span x-text="en() ? 'Next' : 'Seterusnya'">Seterusnya</span><span aria-hidden="true"> ›</span></button>
                    </div>
                    <div class="lbv-scroll" style="padding:14px 16px;">
                        <div class="lbv-types">
                            <template x-for="t in onTypes" :key="t.id">
                                <div class="lbv-type" :style="'--acc:' + t.c" :class="open === t.id && 'is-open'">
                                    {{-- Editable type: the whole card is the button that opens its editor. --}}
                                    <template x-if="t.kind === 'edit'">
                                        <div x-data="{ get k() { return key(cur, t.id); } }">
                                            <button type="button" class="lbv-tbtn" @click="toggle(t)" :aria-expanded="open === t.id"
                                                    :aria-label="tname(t) + ': ' + fmt(cells[k].bal) + (en() ? ' days left of ' : ' hari baki daripada ') + fmt(tot(k)) + (en() ? '. Change' : '. Ubah')">
                                                <span style="display:flex;align-items:center;gap:8px;">
                                                    <span class="lbv-dot"></span>
                                                    <span style="font-size:13px;font-weight:600;color:var(--ink);flex:1;min-width:0;" x-text="tname(t)"></span>
                                                    <span x-show="custom(k)" style="font-size:10.5px;color:var(--red);" x-text="en() ? 'custom total' : 'jumlah khas'"></span>
                                                    <span x-show="dirty(k)" class="lbv-unsaved" :title="en() ? 'Not saved yet' : 'Belum disimpan'"></span>
                                                </span>
                                                <span style="display:flex;align-items:baseline;gap:6px;margin-top:4px;">
                                                    <span class="lbv-num" style="font-size:19px;font-weight:600;color:var(--ink);" x-text="fmt(cells[k].bal)"></span>
                                                    <span style="font-size:12px;color:var(--muted);" x-text="en() ? 'days left' : 'hari baki'"></span>
                                                </span>
                                                <span class="lbv-bar"><i :style="'transform:scaleX(' + pct(k) + ')'"></i></span>
                                                <span style="display:block;font-size:11.5px;color:var(--muted);margin-top:6px;"
                                                      x-text="(en() ? 'Entitled ' : 'Kelayakan ') + fmt(own(k)) + (cells[k].cf > 0 ? (en() ? ' · carried ' : ' · dibawa ') + fmt(cells[k].cf) : '') + (en() ? ' · used ' : ' · digunakan ') + fmt(used(k))"></span>
                                            </button>
                                            <div x-show="open === t.id" :data-edit="t.id" style="margin-top:10px;padding-top:10px;border-top:1px solid var(--hairline-soft);">
                                                <div class="lbv-edit">
                                                    <label style="display:block;min-width:0;">
                                                        <span style="display:block;font-size:11px;color:var(--muted);margin-bottom:3px;" x-text="en() ? 'Days left' : 'Baki'"></span>
                                                        <input type="number" step="0.5" min="0" max="9999" class="lbv-in lbv-num" :value="cells[k].bal ?? ''" @input="if ($event.target.value !== '') cells[k].bal = num($event.target.value)" @keydown.enter.prevent
                                                               :aria-label="(en() ? 'Days left, ' : 'Baki hari, ') + tname(t)" />
                                                    </label>
                                                    <label style="display:block;min-width:0;">
                                                        <span style="display:block;font-size:11px;color:var(--muted);margin-bottom:3px;" x-text="en() ? 'Entitled' : 'Kelayakan'"></span>
                                                        <input type="number" step="0.5" min="0" max="9999" class="lbv-in lbv-num" :value="cells[k].ent ?? ''" :placeholder="fmt(cells[k].def)" @input="cells[k].ent = num($event.target.value)" @keydown.enter.prevent
                                                               :aria-label="(en() ? 'Entitled this year, ' : 'Kelayakan tahun ini, ') + tname(t)" />
                                                    </label>
                                                    <label style="display:flex;flex-direction:column;align-items:center;gap:5px;font-size:11px;color:var(--muted);cursor:pointer;">
                                                        <span x-text="en() ? 'Offered' : 'Layak'"></span>
                                                        <input type="checkbox" :checked="cells[k].on" @change="setOn(k, $event.target.checked); if (! $event.target.checked) open = null" style="width:16px;height:16px;margin:0 0 7px;accent-color:var(--red);" />
                                                    </label>
                                                </div>
                                                <span style="display:block;font-size:11px;color:var(--muted);margin-top:5px;line-height:1.35;">
                                                    <span x-show="! custom(k)" x-text="(en() ? 'Usual total ' : 'Kelayakan biasa ') + fmt(cells[k].def) + (cells[k].cf > 0 ? (en() ? ', days left include ' + fmt(cells[k].cf) + ' carried' : ', baki termasuk ' + fmt(cells[k].cf) + ' dibawa') : '')"></span>
                                                    <span x-show="custom(k)"><span x-text="(en() ? 'Usual is ' : 'Biasa ') + fmt(cells[k].def) + ' · '"></span><a href="#" @click.prevent="cells[k].ent = null" style="color:var(--red);" x-text="en() ? 'Reset' : 'Set semula'"></a></span>
                                                </span>
                                                <p x-show="cells[k].bal === null || cells[k].bal < 0 || (cells[k].ent !== null && cells[k].ent < 0)" style="margin:4px 0 0;font-size:11.5px;color:var(--red);" x-text="en() ? 'Enter a number of 0 or more.' : 'Masukkan nombor 0 atau lebih.'"></p>
                                            </div>
                                        </div>
                                    </template>
                                    {{-- Read-only types: what the figure means, in words. --}}
                                    <template x-if="t.kind !== 'edit'">
                                        <div>
                                            <span style="display:flex;align-items:center;gap:8px;">
                                                <span class="lbv-dot"></span>
                                                <span style="font-size:13px;font-weight:600;color:var(--ink);" x-text="tname(t)"></span>
                                            </span>
                                            <span style="display:flex;align-items:baseline;gap:6px;margin-top:4px;">
                                                <span class="lbv-num" style="font-size:19px;font-weight:600;color:var(--ink);" x-text="ro(t, cur) === null ? '—' : fmt(ro(t, cur))"></span>
                                                <span style="font-size:12px;color:var(--muted);" x-text="t.kind === 'unpaid' ? (en() ? 'days used' : 'hari digunakan') : (en() ? 'days left' : 'hari baki')"></span>
                                            </span>
                                            <span style="display:block;font-size:11.5px;color:var(--muted);margin-top:6px;line-height:1.35;" x-text="roNote(t)"></span>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>
                        {{-- Types this person is not offered, folded so the ones that matter stay in view. --}}
                        <div x-show="offTypes.length > 0" style="margin-top:14px;">
                            <button type="button" class="lbv-sort" style="font-size:12.5px;color:var(--muted);" @click="showOff = ! showOff" :aria-expanded="showOff">
                                <span aria-hidden="true" x-text="showOff ? '▾' : '▸'"></span>
                                <span x-text="(en() ? 'Not offered (' : 'Tidak layak (') + offTypes.length + ')'"></span>
                            </button>
                            <div x-show="showOff" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">
                                <template x-for="t in offTypes" :key="t.id">
                                    <span :style="'--acc:' + t.c" style="display:inline-flex;align-items:center;gap:8px;border:1px dashed var(--hairline);border-radius:9999px;padding:4px 6px 4px 12px;font-size:12.5px;color:var(--ink);">
                                        <span class="lbv-dot"></span><span x-text="tname(t)"></span>
                                        <span x-show="dirty(key(cur, t.id))" class="lbv-unsaved"></span>
                                        <button type="button" class="uj-btn-ghost" style="height:26px;padding:0 10px;font-size:11.5px;" @click="setOn(key(cur, t.id), true); showOff = false; $nextTick(() => toggle(t))"
                                                :aria-label="(en() ? 'Offer ' : 'Jadikan layak: ') + tname(t)" x-text="en() ? 'Offer' : 'Jadikan layak'"></button>
                                    </span>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
            <p x-show="! person" style="padding:22px;color:var(--muted);font-size:13px;margin:0;" x-text="en() ? 'Pick someone from the list.' : 'Pilih seorang daripada senarai.'"></p>
        </div>
    </div>

    {{-- ======================= BY LEAVE TYPE ======================= --}}
    <div x-show="view === 'type'" x-cloak class="uj-card lbv-pane" style="padding:0;">
        <div style="padding:12px 16px;border-bottom:1px solid var(--hairline);display:flex;flex-direction:column;gap:10px;">
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;color:var(--muted);">
                    <span x-text="en() ? 'Leave type' : 'Jenis cuti'">Jenis cuti</span>
                    <select class="lbv-in" x-model.number="tsel" style="min-width:200px;">
                        @foreach ($typeData->where('kind', 'edit') as $t)
                            <option value="{{ $t['id'] }}" x-text="en() ? @js($t['n']) : @js($t['ms'])">{{ $t['ms'] }}</option>
                        @endforeach
                    </select>
                </label>
                <input type="search" x-model="q" @keydown.escape="q = ''" class="lbv-in" style="width:220px;" :placeholder="en() ? 'Search name or nickname' : 'Cari nama atau gelaran'" :aria-label="en() ? 'Search staff' : 'Cari staf'" />
                <select x-model="dept" class="lbv-in" :aria-label="en() ? 'Department' : 'Jabatan'">
                    <option value="" x-text="en() ? 'All departments' : 'Semua jabatan'">Semua jabatan</option>
                    @foreach ($departments as $d)
                        <option value="{{ $d }}">{{ $d }}</option>
                    @endforeach
                </select>
            </div>
            <template x-if="type">
                <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between;">
                    <span style="display:flex;align-items:center;gap:8px;font-size:12.5px;color:var(--ink);" :style="'--acc:' + type.c"><span class="lbv-dot"></span><span x-text="en() ? type.rule.en : type.rule.ms"></span></span>
                    {{-- The bulk action, in words, for exactly the rows on screen. --}}
                    <span style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:12.5px;color:var(--ink);">
                        <label for="lbv-bulk" x-text="en() ? 'Set days left for all staff shown to' : 'Tetapkan baki semua staf yang dipaparkan kepada'"></label>
                        <input id="lbv-bulk" type="number" step="0.5" min="0" max="9999" x-model="bulk" class="lbv-in lbv-num" style="width:80px;" @keydown.enter.prevent="fillShown()" />
                        <span x-text="en() ? 'days' : 'hari'"></span>
                        <button type="button" class="uj-btn-ghost" style="height:34px;padding:0 12px;font-size:12.5px;" :disabled="bulk === ''" @click="fillShown()" x-text="en() ? 'Set' : 'Tetapkan'"></button>
                    </span>
                </div>
            </template>
        </div>
        <div class="lbv-scroll">
            <table class="lbv-table" :aria-label="type ? tname(type) : ''">
                <thead>
                    <tr>
                        <th scope="col" :aria-sort="sort === 'name' ? (dir > 0 ? 'ascending' : 'descending') : 'none'"><button type="button" class="lbv-sort" @click="sortBy('name')"><span x-text="en() ? 'Staff' : 'Staf'">Staf</span><span aria-hidden="true" x-text="sort === 'name' ? (dir > 0 ? '↑' : '↓') : ''"></span></button></th>
                        <th scope="col" class="lbv-hide-phone" x-text="en() ? 'Department' : 'Jabatan'">Jabatan</th>
                        <th scope="col" :aria-sort="sort === 'left' ? (dir > 0 ? 'ascending' : 'descending') : 'none'"><button type="button" class="lbv-sort" @click="sortBy('left')"><span x-text="en() ? 'Days left' : 'Baki'">Baki</span><span aria-hidden="true" x-text="sort === 'left' ? (dir > 0 ? '↑' : '↓') : ''"></span></button></th>
                        <th scope="col"><span class="lbv-hide-phone" x-text="en() ? 'Entitled this year' : 'Kelayakan tahun ini'">Kelayakan tahun ini</span><span class="lbv-phone-only" x-text="en() ? 'Entitled' : 'Kelayakan'"></span></th>
                        <th scope="col" class="lbv-hide-phone" x-text="en() ? 'Carried' : 'Dibawa'">Dibawa</th>
                        <th scope="col" class="lbv-hide-phone" x-text="en() ? 'Used' : 'Digunakan'">Digunakan</th>
                        <th scope="col" x-text="en() ? 'Offered' : 'Layak'">Layak</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="r in typeRows" :key="r.k">
                        <tr class="lbv-trow" :style="type ? '--acc:' + type.c : ''">
                            <td>
                                <span style="display:flex;align-items:center;gap:6px;">
                                    <span style="font-weight:600;color:var(--ink);" x-text="r.s.n"></span>
                                    <span x-show="dirty(r.k)" class="lbv-unsaved" :title="en() ? 'Not saved yet' : 'Belum disimpan'"><span class="uj-sr-only" x-text="en() ? 'not saved yet' : 'belum disimpan'"></span></span>
                                    <span x-show="custom(r.k)" style="font-size:10.5px;color:var(--red);" x-text="en() ? 'custom' : 'khas'"></span>
                                </span>
                            </td>
                            <td class="lbv-hide-phone" style="color:var(--muted);font-size:12px;" x-text="r.s.d || '—'"></td>
                            <td>
                                <input x-show="cells[r.k].on" type="number" step="0.5" min="0" max="9999" class="lbv-in lbv-num" style="width:84px;height:30px;"
                                       :value="cells[r.k].bal ?? ''" @input="if ($event.target.value !== '') cells[r.k].bal = num($event.target.value)" @keydown.enter.prevent
                                       :aria-label="(en() ? 'Days left, ' : 'Baki hari, ') + r.s.n" />
                                <span x-show="! cells[r.k].on" style="font-size:12px;color:var(--muted);" x-text="en() ? 'Not offered' : 'Tidak layak'"></span>
                            </td>
                            <td>
                                <input x-show="cells[r.k].on" type="number" step="0.5" min="0" max="9999" class="lbv-in lbv-num" style="width:84px;height:30px;"
                                       :value="cells[r.k].ent ?? ''" :placeholder="fmt(cells[r.k].def)" @input="cells[r.k].ent = num($event.target.value)" @keydown.enter.prevent
                                       :aria-label="(en() ? 'Entitled this year, ' : 'Kelayakan tahun ini, ') + r.s.n" />
                            </td>
                            <td class="lbv-hide-phone lbv-num" style="color:var(--muted);" x-text="cells[r.k].on && cells[r.k].cf > 0 ? fmt(cells[r.k].cf) : '—'"></td>
                            <td class="lbv-hide-phone lbv-num" style="color:var(--muted);" x-text="cells[r.k].on ? fmt(used(r.k)) : '—'"></td>
                            <td><input type="checkbox" :checked="cells[r.k].on" @change="setOn(r.k, $event.target.checked)" style="width:16px;height:16px;accent-color:var(--red);" :aria-label="(en() ? 'Offered, ' : 'Layak, ') + r.s.n" /></td>
                        </tr>
                    </template>
                </tbody>
            </table>
            <p x-show="list.length === 0" style="padding:22px;text-align:center;color:var(--muted);font-size:13px;margin:0;" x-text="en() ? 'Nobody matches that.' : 'Tiada yang sepadan.'"></p>
        </div>
    </div>
    </div>

    {{-- Save bar: only with unsaved changes, below the panes (never over a row). --}}
    <div x-show="dirtyCount > 0" x-cloak x-ref="bar" role="region" :aria-label="en() ? 'Unsaved changes' : 'Perubahan belum disimpan'"
         class="lbv-savebar">
        <span class="lbv-unsaved"></span>
        <span style="font-size:13px;color:var(--ink);" aria-live="polite" x-text="dirtyCount + (en() ? (dirtyCount === 1 ? ' unsaved change' : ' unsaved changes') : ' perubahan belum disimpan')"></span>
        <span x-show="invalid" style="font-size:12px;color:var(--red);" x-text="en() ? 'Fix the boxes marked in red first.' : 'Betulkan kotak bertanda merah dahulu.'"></span>
        <span style="flex:1;"></span>
        <button type="button" @click="discard()" class="uj-btn-ghost" style="height:38px;padding:0 14px;font-size:13px;"><span x-text="en() ? 'Discard' : 'Buang'">Buang</span></button>
        <button type="submit" class="uj-btn-primary" style="height:38px;padding:0 20px;font-size:13px;" :disabled="invalid"><span x-text="en() ? 'Save changes' : 'Simpan perubahan'">Simpan perubahan</span></button>
    </div>
</form>
