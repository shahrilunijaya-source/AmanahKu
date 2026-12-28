{{-- The days of one leave request as a picture: a tile per calendar day (or, past 14 days,
     a block per stretch) saying what pays for it, then each year's balance before and after
     and the unpaid days. The same partial on the apply form, above Verify/Approve, and in an
     opened request on My leave.

     Reads `dm` from the surrounding Alpine scope: built in the browser on the apply form
     (dayModel() there), by LeaveLedger::dayModel() for a request already sent (pass it as
     $model too, so the words are in the page before Alpine runs). Language-neutral:
       tiles: [{ d: 'Y-m-d', k: 'a'|'b'|'u'|'p'|'off', y: 'YYYY', f: days, h: holiday name|null }]
         a = paid off this year's (or an earlier) balance, b = off a later year's,
         u = unpaid, p = a type without a yearly balance (Replacement, maternity …),
         off = a weekend or public holiday, not counted
       name: { en, ms, enFull, msFull }: short on a tile ('Annual' / 'Tahunan'), full on the
         balance line ('Annual leave' / 'Cuti tahunan'), see LeaveType::tileNames()
       bal: [{ y, before, after }]  (empty where no balance applies)
       unpaid: days unpaid
       sr, unpaidText (server only): { en, ms } the same facts as words
     Styles and helpers are inline (no CSS build); see window.UjDays below. --}}
@once
    <style>
        .ujd { margin-top: 12px; }
        .ujd-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(76px, 1fr)); gap: 6px; }
        .ujd-t { border: 1.5px solid; border-radius: 9px; padding: 6px 7px 7px; min-width: 0; line-height: 1.25; }
        .ujd-t .ujd-wd { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; }
        .ujd-t b { display: block; font-size: 14px; font-weight: 600; }
        .ujd-t .ujd-l { display: block; font-size: 11.5px; font-weight: 500; margin-top: 2px; overflow-wrap: anywhere; }
        .ujd-t[data-k="a"] { background: #e7f4ec; border-color: #2f8f5b; color: #17552f; }
        .ujd-t[data-k="b"] { background: #ebeafb; border-color: #5650c8; color: #2e2a85; }
        .ujd-t[data-k="u"] { background: #fbeae8; border-color: var(--red, #d71f26); color: #8f1914; }
        .ujd-t[data-k="p"] { background: #e3f4f4; border-color: #1f8a8a; color: #135858; }
        .ujd-t[data-k="off"] { background: #f2f1ed; border-color: #c9c7bf; border-style: dashed; color: #5f636b; }
        .ujd-blocks { display: grid; gap: 6px; }
        .ujd-blocks .ujd-t { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; }
        .ujd-blocks .ujd-t b { font-size: 13.5px; }
        .ujd-bal { margin-top: 10px; display: grid; gap: 5px; font-size: var(--t-sm, 13px); color: var(--ink, #1f2328); }
        .ujd-bal-row { display: flex; align-items: center; gap: 10px; }
        .ujd-bal-row > span:last-child { min-width: 0; }
        .ujd-bar { flex: 0 0 44px; height: 6px; border-radius: 3px; background: #e6e4dd; overflow: hidden; display: flex; }
        .ujd-bar i { display: block; height: 100%; }
        .ujd-unpaid { margin-top: 6px; font-size: var(--t-sm, 13px); font-weight: 600; color: #8f1914; }
    </style>
    <script>
        window.UjDays = {
            ms: ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'],
            wdMs: ['Ahd', 'Isn', 'Sel', 'Rab', 'Kha', 'Jum', 'Sab'],
            wdEn: ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
            date(d) { return new Date(d + 'T00:00'); },
            wd(d, en) { const x = this.date(d).getDay(); return en ? this.wdEn[x] : this.wdMs[x]; },
            day(d, en) { const x = this.date(d); return x.getDate() + ' ' + (en ? x.toLocaleDateString('en-GB', { month: 'short' }) : this.ms[x.getMonth()]); },
            range(a, b, en) {
                if (a === b) return this.day(a, en);
                if (a.slice(0, 7) === b.slice(0, 7)) return (+a.slice(8)) + '–' + this.day(b, en);
                return this.day(a, en) + ' – ' + this.day(b, en);
            },
            n(v) { return String(Math.round(v * 10) / 10); },
            days(v, en) { return this.n(v) + (en ? (v === 1 ? ' day' : ' days') : ' hari'); },
            /** What a tile says pays for the day. */
            label(t, dm, en) {
                if (t.k === 'off') return t.h || (en ? 'Weekend' : 'Hujung minggu');
                const half = t.f === 0.5 ? (en ? '½ day · ' : '½ hari · ') : '';
                if (t.k === 'u') return half + (en ? 'Unpaid' : 'Tanpa gaji');
                return half + (en ? dm.name.en : dm.name.ms) + (t.y && t.k !== 'p' ? ' ' + t.y : '');
            },
            /** Consecutive days with the same look and label as one stretch (for long requests and screen readers). */
            blocks(dm, en) {
                const out = [];
                for (const t of dm.tiles) {
                    const l = this.label({ ...t, f: 1 }, dm, en), last = out[out.length - 1];
                    if (last && last.k === t.k && last.l === l) { last.to = t.d; last.f += t.k === 'off' ? 0 : t.f; }
                    else out.push({ k: t.k, l, from: t.d, to: t.d, f: t.k === 'off' ? 0 : t.f });
                }
                return out;
            },
            sr(dm, en) {
                return this.blocks(dm, en).map(b => this.range(b.from, b.to, en) + ': ' + b.l + (b.k === 'off' ? (en ? ', not counted' : ', tidak dikira') : '')).join('. ') + '.';
            },
            /** 'Baki cuti tahunan 2026: 1 → 0 hari' / 'Annual leave balance 2026: 1 → 0 days'. */
            balLine(b, dm, en) {
                const y = b.y ? ' ' + b.y : '';
                return en ? dm.name.enFull + ' balance' + y + ': ' + this.n(b.before) + ' → ' + this.days(b.after, true)
                          : 'Baki ' + dm.name.msFull.toLowerCase() + y + ': ' + this.n(b.before) + ' → ' + this.n(b.after) + ' hari';
            },
            unpaidLine(dm, en) {
                return en ? this.days(dm.unpaid, true) + ' unpaid: no pay for ' + (dm.unpaid === 1 ? 'that day.' : 'those days.')
                          : this.n(dm.unpaid) + ' hari tanpa gaji: gaji tidak dibayar untuk hari itu.';
            },
        };
    </script>
@endonce
<div class="ujd" x-show="dm && dm.tiles.length" x-cloak>
    {{-- Screen readers get the whole picture as one sentence; the tiles repeat it visually. --}}
    <p class="uj-sr-only" x-text="!dm ? '' : (dm.sr ? dm.sr[$store.ui.lang === 'en' ? 'en' : 'ms'] : UjDays.sr(dm, $store.ui.lang === 'en'))">{{ $model['sr']['en'] ?? '' }}</p>
    <template x-if="dm && dm.tiles.length <= 14">
        <div class="ujd-tiles" aria-hidden="true">
            <template x-for="t in dm.tiles" :key="t.d">
                <div class="ujd-t" :data-k="t.k">
                    <span class="ujd-wd" x-text="UjDays.wd(t.d, $store.ui.lang === 'en')"></span>
                    <b x-text="UjDays.day(t.d, $store.ui.lang === 'en')"></b>
                    <span class="ujd-l" x-text="UjDays.label(t, dm, $store.ui.lang === 'en')"></span>
                </div>
            </template>
        </div>
    </template>
    <template x-if="dm && dm.tiles.length > 14">
        <div class="ujd-blocks" aria-hidden="true">
            <template x-for="b in UjDays.blocks(dm, $store.ui.lang === 'en')" :key="b.from">
                <div class="ujd-t" :data-k="b.k">
                    <b x-text="UjDays.range(b.from, b.to, $store.ui.lang === 'en')"></b>
                    <span class="ujd-l" x-text="b.l"></span>
                    <span class="ujd-wd" x-text="b.k === 'off' ? ($store.ui.lang === 'en' ? 'not counted' : 'tidak dikira') : UjDays.days(b.f, $store.ui.lang === 'en')"></span>
                </div>
            </template>
        </div>
    </template>
    <div class="ujd-bal" x-show="dm && dm.bal.length">
        <template x-for="b in (dm ? dm.bal : [])" :key="b.y">
            <div class="ujd-bal-row">
                {{-- Left of the words, so a phone wraps the words and not the bar. --}}
                <span class="ujd-bar" aria-hidden="true" :style="b.before > 0 ? '' : 'visibility:hidden'">
                    <i :style="'background:' + (+b.y > {{ now()->year }} ? '#5650c8' : '#2f8f5b') + ';width:' + (b.before > 0 ? Math.max(0, b.after) / b.before * 100 : 0) + '%'"></i>
                    <i :style="'background:#c9c7bf;width:' + (b.before > 0 ? Math.min(b.before, b.before - b.after) / b.before * 100 : 0) + '%'"></i>
                </span>
                <span x-text="UjDays.balLine(b, dm, $store.ui.lang === 'en')"></span>
            </div>
        </template>
    </div>
    <div class="ujd-unpaid" x-show="dm && dm.unpaid > 0" x-text="!dm ? '' : (dm.unpaidText ? dm.unpaidText[$store.ui.lang === 'en' ? 'en' : 'ms'] : UjDays.unpaidLine(dm, $store.ui.lang === 'en'))">{{ $model['unpaidText']['en'] ?? '' }}</div>
</div>
