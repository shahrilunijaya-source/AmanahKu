{{-- All claims, management / hr: every claim across the company for one month by claim
     date, with search, filters, totals and a CSV built in the browser. This is the list
     production has had since 8ec5f9eb, kept while the HR view by payroll
     (partials.claims-hr-ledger) is switched off (config amanahku.claims_hr_ledger).
     The one change: an approved claim names its payroll from ClaimPayroll, the same answer
     as My claims, instead of "pays next run", which is wrong for a claim moved to a later
     payroll or for a leaver's claim outside payroll.

     Reads $allClaims, $claimsMonth, $claimPayroll and $payrollAllowed from screens.claims. --}}
@php
    $payLine = function ($c) use ($claimPayroll, $payrollAllowed): ?array {
        $entry = $claimPayroll[$c->id] ?? null;
        if (! $payrollAllowed || $entry === null) {
            return null;
        }
        if ($state = \App\Support\ClaimPayroll::stateText($entry)) {
            return $state;
        }
        $month = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $entry['period']);

        return [$month->format('M Y').' payroll', 'Gaji '.$month->locale('ms')->translatedFormat('M Y')];
    };
@endphp
{{-- Its one style the HR view no longer carries in screens.claims. --}}
<style>.uj-ct { padding:16px 20px; }</style>
    <div role="tabpanel" x-show="tab === 'all'" x-cloak x-data="{
            rows: @js($allClaims->map(fn ($c) => [
                'name' => $c->employee?->display_name ?? '—',
                'type' => $c->type,
                'status' => $c->status,
                'amount' => (float) $c->amount,
                'currency' => $c->currency,
                'date' => $c->date?->toDateString(),
                'changed' => optional($c->updated_at)->toIso8601String(),
                'form' => $c->employee ? route('claims.form', ['employee' => $c->employee, 'month' => $c->date?->format('Y-m')]) : null,
                'pay' => $payLine($c),
            ])->values()),
            q: '', fstatus: 'all', ftype: 'all', month: @js($claimsMonth),
            {{-- The month is loaded server-side (one whole month), the other filters run here. --}}
            goMonth() { const u = new URL(location.href); u.searchParams.set('tab', 'all'); u.searchParams.set('claims_month', this.month); location.assign(u); },
            isCounted(r) { return !['rejected', 'cancelled'].includes(r.status); },
            sum(rows) { return rows.reduce((t, r) => t + r.amount, 0); },
            get total() { return this.sum(this.list.filter(r => this.isCounted(r))); },
            get waitingTotal() { return this.sum(this.list.filter(r => ['submitted', 'verified'].includes(r.status))); },
            byKey(k) {
                const m = {};
                this.list.filter(r => this.isCounted(r)).forEach(r => { m[r[k]] = (m[r[k]] || 0) + r.amount; });
                return Object.entries(m).map(([key, v]) => ({ key, v })).sort((a, b) => b.v - a.v);
            },
            daysAgo(iso) { return iso ? Math.floor((Date.now() - new Date(iso)) / 864e5) : null; },
            isStuck(r) { return ['submitted', 'verified'].includes(r.status) && this.daysAgo(r.changed) >= 5; },
            get list() {
                return this.rows.filter(r => {
                    const hay = (r.name + ' ' + r.type).toLowerCase();
                    const mq = !this.q || hay.includes(this.q.toLowerCase());
                    const ms = this.fstatus === 'all'
                        || (this.fstatus === 'waiting' ? ['submitted', 'verified'].includes(r.status) : r.status === this.fstatus);
                    const mt = this.ftype === 'all' || r.type === this.ftype;
                    return mq && ms && mt;
                }).sort((a, b) => (this.isStuck(b) ? 1 : 0) - (this.isStuck(a) ? 1 : 0));
            },
            get stuckCount() { return this.rows.filter(r => this.isStuck(r)).length; },
            money(v) { return 'RM ' + v.toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
            fmtDate(d) { return d ? new Date(d + 'T00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : ''; },
            cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); },
            exportCsv() {
                const head = ['Date', 'Employee', 'Type', 'Amount', 'Status'];
                const Q = String.fromCharCode(34);
                {{-- A cell starting with = + - @ or a tab would run as a formula in Excel: lead it with an apostrophe, as App\Support\Csv does. --}}
                const esc = v => { let s = String(v); if (/^[=+\-@\t\r]/.test(s)) s = String.fromCharCode(39) + s; return Q + s.split(Q).join(Q + Q) + Q; };
                const body = this.list.map(r => [esc(r.date), esc(r.name), esc(r.type), r.amount.toFixed(2), esc(r.status)].join(','));
                {{-- Declined and cancelled claims are listed but not added in, same as the Total on screen. --}}
                const foot = ['TOTAL', '', '', this.total.toFixed(2), 'excludes rejected and cancelled'].join(',');
                const blob = new Blob([[head.join(','), ...body, foot].join('\n')], { type: 'text/csv;charset=utf-8' });
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'company-claims-' + this.month + '.csv';
                a.click(); URL.revokeObjectURL(a.href);
            },
        }" class="uj-lv-panel">
        {{-- Search · filter · export, over the loaded ledger. --}}
        <div style="display:flex;gap:9px;align-items:center;flex-wrap:wrap;">
            <label style="position:relative;flex:1;min-width:200px;">
                <svg style="position:absolute;left:12px;top:50%;transform:translateY(-50%);width:15px;height:15px;color:var(--muted-soft,#8b887e);" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3" stroke-linecap="round"/></svg>
                <input type="text" x-model="q" :placeholder="$store.ui.lang==='en' ? 'Search employee or type…' : 'Cari pekerja atau jenis…'" style="width:100%;height:38px;padding:0 12px 0 34px;border:1px solid var(--hairline);border-radius:10px;font-size:13px;color:var(--ink);outline:none;background:#fff;" />
            </label>
            <select x-model="month" @change="goMonth()" class="uj-tr-sel" style="height:38px;" :aria-label="$store.ui.lang==='en' ? 'Month' : 'Bulan'">
                @foreach (collect(range(0, 11))->map(fn ($i) => now()->startOfMonth()->subMonths($i)->format('Y-m'))->push($claimsMonth)->unique()->sortDesc() as $ym)
                    @php $d = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $ym.'-01'); @endphp
                    <option value="{{ $ym }}" x-text="$store.ui.lang==='en' ? @js($d->format('F Y')) : @js($d->locale('ms')->translatedFormat('F Y'))">{{ $d->format('F Y') }}</option>
                @endforeach
            </select>
            <select x-model="fstatus" class="uj-tr-sel" style="height:38px;">
                <option value="all" x-text="$store.ui.lang==='en' ? 'All status' : 'Semua status'">All status</option>
                <option value="waiting" x-text="$store.ui.lang==='en' ? 'Waiting' : 'Menunggu'">Waiting</option>
                <option value="approved" x-text="$store.ui.lang==='en' ? 'Approved' : 'Diluluskan'">Approved</option>
                <option value="paid" x-text="$store.ui.lang==='en' ? 'Paid' : 'Dibayar'">Paid</option>
            </select>
            <select x-model="ftype" class="uj-tr-sel" style="height:38px;">
                <option value="all" x-text="$store.ui.lang==='en' ? 'All types' : 'Semua jenis'">All types</option>
                <option value="expense">Expense</option>
                <option value="mileage">Mileage</option>
                <option value="medical">Medical</option>
                <option value="travel">Travel</option>
                <option value="other">Other</option>
            </select>
            <button type="button" @click="exportCsv()" class="uj-btn-ghost" style="height:38px;padding:0 14px;font-size:12.5px;display:inline-flex;align-items:center;gap:7px;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
                <span x-text="$store.ui.lang==='en' ? 'Export CSV' : 'Eksport CSV'">Export CSV</span>
            </button>
        </div>

        <p style="font-size:var(--t-sm);color:var(--muted);margin:0 0 -10px;">
            <span x-text="$store.ui.lang==='en'
                ? 'Every claim across the company for the month, newest first. Rows waiting more than five days are flagged.'
                : 'Setiap tuntutan seluruh syarikat untuk bulan ini, terbaharu dahulu. Baris yang menunggu lebih lima hari ditandakan.'"></span>
        </p>
        {{-- Totals over whatever the filters show. Declined and cancelled claims are not added in. --}}
        <div class="uj-card uj-ct" x-show="list.length > 0" x-cloak>
            <div class="uj-ct-chips">
                <div class="uj-ct-chip"><span class="l" x-text="$store.ui.lang==='en' ? 'Total' : 'Jumlah'">Total</span><span class="v" x-text="money(total)"></span></div>
                <div class="uj-ct-chip"><span class="l" x-text="$store.ui.lang==='en' ? 'Claims' : 'Tuntutan'">Claims</span><span class="v" x-text="list.filter(r => isCounted(r)).length"></span></div>
                <div class="uj-ct-chip"><span class="l" x-text="$store.ui.lang==='en' ? 'Still waiting' : 'Masih menunggu'">Still waiting</span><span class="v" x-text="money(waitingTotal)"></span></div>
            </div>
            <div class="uj-ct-split">
                @foreach (['type' => ['By type', 'Mengikut jenis'], 'name' => ['By person', 'Mengikut orang']] as $key => [$en, $ms])
                    <div>
                        <h4 x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</h4>
                        <template x-for="t in byKey(@js($key)).slice(0, 8)" :key="t.key">
                            <div class="uj-ct-bar">
                                <span class="k" x-text="@js($key) === 'type' ? cap(t.key) : t.key"></span>
                                <span class="v" x-text="money(t.v)"></span>
                                <span class="trk"><i :style="'width:' + (t.v / byKey(@js($key))[0].v * 100) + '%'"></i></span>
                            </div>
                        </template>
                        <div x-show="byKey(@js($key)).length > 8" style="font-size:12px;color:var(--muted);padding-top:6px;" x-text="($store.ui.lang==='en' ? 'and ' : 'dan ') + (byKey(@js($key)).length - 8) + ($store.ui.lang==='en' ? ' more in the CSV' : ' lagi dalam CSV')"></div>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="uj-card">
            <div class="uj-card-head" style="justify-content:space-between;">
                <h3 class="uj-card-title" x-text="$store.ui.lang==='en' ? 'Company claims' : 'Tuntutan syarikat'">Company claims</h3>
                <span x-show="stuckCount > 0" x-cloak style="font-size:11.5px;font-weight:600;color:var(--red-active,#b01b22);background:var(--red-tint);padding:4px 10px;border-radius:8px;display:inline-flex;align-items:center;gap:6px;">
                    <span style="width:6px;height:6px;border-radius:50%;background:var(--red);"></span>
                    <span x-text="stuckCount + ($store.ui.lang==='en' ? ' stuck > 5 days' : ' tersekat > 5 hari')"></span>
                </span>
            </div>
            <div style="display:flex;gap:14px;padding:9px 20px;font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.03em;border-top:1px solid var(--hairline);">
                <div style="width:78px;" x-text="$store.ui.lang==='en' ? 'Date' : 'Tarikh'">Date</div>
                <div style="flex:1;min-width:0;" x-text="$store.ui.lang==='en' ? 'Employee' : 'Pekerja'">Employee</div>
                <div style="width:15px;flex:none;"></div>
                <div style="width:84px;" x-text="$store.ui.lang==='en' ? 'Type' : 'Jenis'">Type</div>
                <div style="width:96px;text-align:right;" x-text="$store.ui.lang==='en' ? 'Amount' : 'Jumlah'">Amount</div>
                <div style="width:150px;" x-text="$store.ui.lang==='en' ? 'Where it is' : 'Di mana'">Where it is</div>
            </div>
            <template x-for="(r, i) in list" :key="i">
                <div style="display:flex;align-items:center;gap:14px;padding:11px 20px;border-bottom:1px solid var(--hairline-soft);"
                     :style="isStuck(r) ? { background: 'linear-gradient(90deg,rgba(214,35,43,.045),transparent 55%)' } : {}">
                    <div style="width:78px;font-size:12px;color:var(--muted);" x-text="fmtDate(r.date)"></div>
                    <div style="flex:1;min-width:0;font-size:13px;color:var(--ink);font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" x-text="r.name"></div>
                    {{-- That person's claim form for the claim's month. --}}
                    <a x-show="r.form" :href="r.form" style="flex:none;color:var(--muted);display:inline-flex;"
                       :title="$store.ui.lang==='en' ? 'Claim form for this month' : 'Borang tuntutan bulan ini'"
                       :aria-label="$store.ui.lang==='en' ? 'Claim form for this month' : 'Borang tuntutan bulan ini'">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
                    </a>
                    <div style="width:84px;font-size:12px;color:var(--muted);" x-text="cap(r.type)"></div>
                    <div style="width:96px;text-align:right;font-size:13px;font-weight:600;color:var(--ink);font-family:var(--font-mono);" x-text="r.currency + ' ' + r.amount.toFixed(2)"></div>
                    <div style="width:150px;font-size:11.5px;line-height:1.35;display:flex;flex-direction:column;">
                        <template x-if="r.status === 'submitted'"><span><span style="font-weight:500;" :style="isStuck(r) ? 'color:var(--red-active,#b01b22)' : 'color:var(--ink)'" x-text="$store.ui.lang==='en' ? 'With manager' : 'Dengan pengurus'"></span><span :style="isStuck(r) ? 'color:var(--red-active,#b01b22)' : 'color:var(--muted)'" x-text="($store.ui.lang==='en' ? ' · to verify · ' : ' · sahkan · ') + daysAgo(r.changed) + ($store.ui.lang==='en' ? 'd' : 'h') + (isStuck(r) ? ' ⚠' : '')"></span></span></template>
                        <template x-if="r.status === 'verified'"><span><span style="font-weight:500;" :style="isStuck(r) ? 'color:var(--red-active,#b01b22)' : 'color:var(--ink)'" x-text="$store.ui.lang==='en' ? 'With management' : 'Dengan pengurusan'"></span><span :style="isStuck(r) ? 'color:var(--red-active,#b01b22)' : 'color:var(--muted)'" x-text="($store.ui.lang==='en' ? ' · to approve · ' : ' · lulus · ') + daysAgo(r.changed) + ($store.ui.lang==='en' ? 'd' : 'h') + (isStuck(r) ? ' ⚠' : '')"></span></span></template>
                        <template x-if="r.status === 'approved'"><span><span style="font-weight:500;color:var(--success-ink,#14614a);" x-text="$store.ui.lang==='en' ? 'Approved' : 'Diluluskan'"></span><span x-show="r.pay" style="color:var(--muted);" x-text="r.pay ? ' · ' + ($store.ui.lang==='en' ? r.pay[0] : r.pay[1]) : ''"></span></span></template>
                        <template x-if="r.status === 'paid'"><span style="color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Paid' : 'Dibayar'"></span></template>
<template x-if="r.status === 'cancelled'"><span style="color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Cancelled' : 'Dibatalkan'"></span></template>
                                                    <template x-if="r.status === 'rejected'"><span style="color:var(--error,#cf2d56);font-weight:500;" x-text="$store.ui.lang==='en' ? 'Rejected' : 'Ditolak'"></span></template>
                    </div>
                </div>
            </template>
            <div x-show="list.length === 0" x-cloak style="padding:32px 20px;text-align:center;">
                <div style="font-size:13px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'No claims match those filters.' : 'Tiada tuntutan padan dengan penapis itu.'">No claims match those filters.</div>
            </div>
        </div>
    </div>
