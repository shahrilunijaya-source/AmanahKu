{{-- All claims, the HR view (management / hr). Answers three questions in one look:
     what goes into this payroll and the next, what is stuck and with whom, and for any
     claim who approved it, which payroll pays it and whether it is paid.

     Everything comes from ClaimLedger::build() ($claimLedger): the summary cards, the
     filtered and paged rows, and each row's stage and payroll month, which ClaimLedger reads
     from ClaimPayroll::forClaims(). A row opens the shared claims-timeline partial.

     Shared from claims.blade.php's scope: $typeMeta, $typeName, $payrollAllowed, $claimPayroll. --}}
@php
    $L = $claimLedger;
    $f = $L['filters'];
    $sum = $L['summary'];
    $tx = fn (string $en, string $ms) => new \Illuminate\Support\HtmlString(
        '<span x-text="$store.ui.lang===\'en\' ? '.\Illuminate\Support\Js::from($en).' : '.\Illuminate\Support\Js::from($ms).'">'.e($en).'</span>'
    );
    $ym = fn (string $period) => \Illuminate\Support\Carbon::createFromFormat('!Y-m', $period);
    $monthPair = fn (string $period, string $fmt = 'F Y') => [$ym($period)->format($fmt), $ym($period)->locale('ms')->translatedFormat($fmt)];
    $dayPair = fn ($d) => [$d->format('j M Y'), $d->locale('ms')->translatedFormat('j M Y')];
    $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
    $n = fn (int $count) => [$count.' '.($count === 1 ? 'claim' : 'claims'), $count.' tuntutan'];

    // Links keep the other filters; a new filter always starts again on page 1.
    $current = ['pm' => $f['pm'], 'cst' => $f['status'], 'ctype' => $f['type'], 'cq' => $f['q']];
    $lurl = fn (array $over = []) => route('app.screen', array_filter(['screen' => 'claims', 'tab' => 'all', ...$current, ...$over], fn ($v) => $v !== null && $v !== ''));
    $exportUrl = route('claims.export', array_filter($current, fn ($v) => $v !== ''));

    $stageTone = ['submitted' => 'amber', 'verified' => 'amber', 'approved' => 'success', 'in_payroll' => 'info', 'paid' => 'success', 'rejected' => 'error', 'cancelled' => 'muted'];
    $names = \App\Support\ClaimLedger::STAGE_NAMES;
    $page = $L['page'];
    $filtered = $f['status'] !== '' || $f['type'] !== '' || $f['q'] !== '';
    $pmLabel = $f['pm'] === 'all' ? ['All months', 'Semua bulan'] : $monthPair($f['pm']);
    $payWord = $payrollAllowed ? ['payroll', 'gaji'] : ['month', 'bulan'];

    $flow = $L['flow'];
    $fp = $flow['period'];
    $fpName = $fp === 'all' ? ['All months', 'Semua bulan'] : $monthPair($fp);
    $stepUrl = fn (string $step) => $lurl(['cst' => $f['status'] === $step ? null : $step, 'claims_page' => null]);
    // Each step's last line: one short fact. At most two names, then "+N more".
    $holders = collect($flow['steps']['waiting']['holders']);
    $who = fn (int $i) => $holders->take(2)->map(fn ($h) => $h['name'][$i].' ('.$h['count'].')')->implode(', ')
        .($holders->count() > 2 ? ' '.($i === 0 ? '+'.($holders->count() - 2).' more' : '+'.($holders->count() - 2).' lagi') : '');
    $fpShort = $fp === 'all' ? null : $monthPair($fp, 'F');
    $monthPairF = fn (string $period) => $monthPair($period, 'F');
    $stepDone = [
        'waiting' => $holders->isEmpty() ? ['Nothing waiting', 'Tiada yang menunggu'] : ['Waiting for: '.$who(0), 'Tunggu: '.$who(1)],
        'ready' => (function () use ($flow, $payrollAllowed, $fpShort, $dayPair): ?array {
            $base = match (true) {
                // Empty because everything already went into the pay, or because nothing is approved yet.
                $flow['steps']['ready']['count'] === 0 && $flow['steps']['paid']['count'] > 0 => ['All included in payroll', 'Semua sudah masuk gaji'],
                $flow['steps']['ready']['count'] === 0 => ['Nothing approved yet', 'Belum ada yang lulus'],
                ! $payrollAllowed || $fpShort === null => ['Waiting to be paid', 'Menunggu bayaran'],
                // Only claims this month's pay takes are in this step (ClaimPayroll moves the rest on).
                $flow['run'] === 'finalized' && $flow['payDate'] !== null => ['Goes into '.$fpShort[0].' pay, to be paid '.$dayPair($flow['payDate'])[0], 'Masuk gaji '.$fpShort[1].', akan dibayar '.$dayPair($flow['payDate'])[1]],
                $flow['run'] === 'finalized' => [$fpShort[0].' pay finalised, no pay date', 'Gaji '.$fpShort[1].' dimuktamadkan, tiada tarikh bayaran'],
                $flow['run'] === 'open' => ['In the '.$fpShort[0].' pay draft', 'Dalam draf gaji '.$fpShort[1]],
                default => ['Goes into '.$fpShort[0].' pay', 'Masuk gaji '.$fpShort[1]],
            };
            // Claims in step 2 that this month's pay does not take: those a leaver's final pay
            // run holds, and those waiting for a final pay run HR has not made yet.
            $fin = $flow['steps']['ready']['finalPay'];
            $inFinal = $flow['steps']['ready']['finalRun'];
            $list = fn (array $names) => collect($names)->take(2)->implode(', ').(count($names) > 2 ? ' +'.(count($names) - 2) : '');
            $monthly = $flow['steps']['ready']['count'] - $fin['count'] - $inFinal['count'];
            $parts = array_values(array_filter([
                $inFinal['count'] > 0 ? ($monthly === 0 && $fin['count'] === 0
                    ? (count($inFinal['names']) === 1 ? ['In '.$inFinal['names'][0]."'s final pay", 'Dalam gaji akhir '.$inFinal['names'][0]] : ['In final pay: '.$list($inFinal['names']), 'Dalam gaji akhir: '.$list($inFinal['names'])])
                    : [$inFinal['count'].' in a final pay', $inFinal['count'].' dalam gaji akhir']) : null,
                $fin['count'] > 0 ? ($monthly === 0 && $inFinal['count'] === 0
                    ? (count($fin['names']) === 1 ? ['Waiting for '.$fin['names'][0]."'s final pay", 'Tunggu gaji akhir '.$fin['names'][0]] : ['Waiting for final pay: '.$list($fin['names']), 'Tunggu gaji akhir: '.$list($fin['names'])])
                    : [$fin['count'].' '.($fin['count'] === 1 ? 'waits' : 'wait').' for a final pay', $fin['count'].' tunggu gaji akhir']) : null,
            ]));
            if (! $payrollAllowed || $parts === [] || $base === null) {
                return $base;
            }
            // The month's own line only when some claims are this month's pay's.
            $all = $monthly > 0 ? array_merge([$base], $parts) : $parts;

            return [implode('. ', array_column($all, 0)).($monthly > 0 || count($parts) > 1 ? '.' : ''), implode('. ', array_column($all, 1)).($monthly > 0 || count($parts) > 1 ? '.' : '')];
        })(),
        'paid' => (function () use ($flow, $fpShort, $dayPair, $monthPairF) {
            $p = $flow['steps']['paid'];
            $runs = collect($p['runs']);
            $one = $runs->first();

            return match (true) {
                $p['count'] === 0 && $fpShort !== null => ['Waiting for '.$fpShort[0].' pay', 'Tunggu gaji '.$fpShort[1]],
                $p['count'] === 0 => ['Nothing paid yet', 'Belum ada yang dibayar'],
                $runs->isEmpty() => null,
                $runs->count() === 1 && $one['kind'] === 'final' && $one['date'] => [$one['name']."'s final pay, paid ".$dayPair($one['date'])[0], 'Gaji akhir '.$one['name'].', dibayar '.$dayPair($one['date'])[1]],
                $runs->count() === 1 && $one['date'] => [$monthPairF($one['period'])[0].' pay, paid '.$dayPair($one['date'])[0], 'Gaji '.$monthPairF($one['period'])[1].', dibayar '.$dayPair($one['date'])[1]],
                $runs->count() === 1 => null,
                $p['monthly'] > 0 => [($fpShort[0] ?? 'Monthly').' pay and '.$p['finals'].' final '.($p['finals'] === 1 ? 'pay' : 'pays'), 'Gaji '.($fpShort[1] ?? 'bulanan').' dan '.$p['finals'].' gaji akhir'],
                default => [$p['finals'].' final pays', $p['finals'].' gaji akhir'],
            };
        })(),
    ];
    $groupNames = \App\Support\ClaimLedger::GROUP_NAMES;
    $toneOf = ['amber' => 'amber', 'error' => 'error', 'info' => 'info', 'success' => 'success', 'muted' => 'muted'];
@endphp

<div class="uj-ch" data-claims-hr>
    {{-- ── 1. The payroll month first, with previous and next. ── --}}
    <div class="uj-ch-month" data-flow-month="{{ $fp }}">
        <div class="uj-ch-month-nav">
            @if ($flow['prev'])
                <a href="{{ $lurl(['pm' => $flow['prev'], 'cst' => null, 'claims_page' => null]) }}" class="uj-ch-arrow" rel="prev" :aria-label="$store.ui.lang==='en' ? @js('Previous month, '.$monthPair($flow['prev'])[0]) : @js('Bulan sebelum, '.$monthPair($flow['prev'])[1])">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
                </a>
            @endif
            <h2 class="uj-ch-month-t">{{ $fp === 'all' ? $tx('All months', 'Semua bulan') : ($payrollAllowed ? $tx($fpName[0].' payroll', 'Gaji '.$fpName[1]) : $tx($fpName[0], $fpName[1])) }}</h2>
            @if ($flow['next'])
                <a href="{{ $lurl(['pm' => $flow['next'], 'cst' => null, 'claims_page' => null]) }}" class="uj-ch-arrow" rel="next" :aria-label="$store.ui.lang==='en' ? @js('Next month, '.$monthPair($flow['next'])[0]) : @js('Bulan seterusnya, '.$monthPair($flow['next'])[1])">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </a>
            @endif
        </div>
        @if ($flow['deadline'])
            @php $dl = $dayPair($flow['deadline']); @endphp
            <p class="uj-ch-month-s">
                {{ $tx('Claims up to '.$dl[0].'.', 'Tuntutan hingga '.$dl[1].'.') }}
                @if ($payrollAllowed)
                    @if ($flow['run'] === null)
                        {{ $tx('Payroll not made yet.', 'Gaji belum dibuat.') }}
                    @elseif ($flow['run'] === 'open')
                        {{ $tx('Payroll in draft.', 'Gaji dalam draf.') }}
                    @elseif ($flow['paidOut'])
                        {{ $tx('Paid on '.$dayPair($flow['payDate'])[0].'.', 'Dibayar pada '.$dayPair($flow['payDate'])[1].'.') }}
                    @elseif ($flow['payDate'])
                        {{ $tx('Payroll finalised, to be paid on '.$dayPair($flow['payDate'])[0].'.', 'Gaji dimuktamadkan, akan dibayar pada '.$dayPair($flow['payDate'])[1].'.') }}
                    @else
                        {{ $tx('Payroll finalised, no pay date.', 'Gaji dimuktamadkan, tiada tarikh bayaran.') }}
                    @endif
                @endif
            </p>
        @endif
    </div>

    {{-- ── 2. Three steps, left to right. Each claim of the month is in exactly one. ── --}}
    <div class="uj-ch-flow" role="list" :aria-label="$store.ui.lang==='en' ? 'Steps for this month' : 'Langkah bulan ini'">
        @foreach (\App\Support\ClaimLedger::STEPS as $i => $step)
            @php $sd = $flow['steps'][$step]; $on = $f['status'] === $step; @endphp
            @if ($i > 0)
                <span class="uj-ch-flow-arrow" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
            @endif
            <a href="{{ $stepUrl($step) }}" role="listitem" class="uj-card uj-ch-step" data-step="{{ $step }}" @if ($on) data-on aria-current="true" @endif>
                <span class="n">{{ $i + 1 }}</span>
                <span class="l">{{ $tx($groupNames[$step][0], $groupNames[$step][1]) }}</span>
                <span class="v">{{ $rm($sd['amount']) }}</span>
                <span class="s">{{ $tx($n($sd['count'])[0], $n($sd['count'])[1]) }}</span>
                @if ($stepDone[$step] !== null)<span class="d">{{ $tx($stepDone[$step][0], $stepDone[$step][1]) }}</span>@endif
            </a>
        @endforeach
    </div>
    <p class="uj-ch-total" data-flow-total>{{ $tx('Total: '.$rm($flow['total']['amount']).' ('.$n($flow['total']['count'])[0].')', 'Jumlah: '.$rm($flow['total']['amount']).' ('.$n($flow['total']['count'])[1].')') }}@if ($f['status'] !== '') · <a href="{{ $lurl(['cst' => null, 'claims_page' => null]) }}">{{ $tx('Show all', 'Tunjuk semua') }}</a>@endif</p>

    {{-- ── Search stays in view; status, type and all months sit behind one Filter button.
         Plain GET, so the export, a bookmark and a reload all agree. ── --}}
    @php
        $filterCount = ($f['status'] !== '' ? 1 : 0) + ($f['type'] !== '' ? 1 : 0) + ($f['pm'] === 'all' ? 1 : 0);
        $exportWhat = $fp === 'all' ? ['all months', 'semua bulan'] : ($payrollAllowed ? ['the '.$fpName[0].' payroll', 'gaji '.$fpName[1]] : [$fpName[0], $fpName[1]]);
    @endphp
    <form method="get" action="{{ route('app.screen', 'claims') }}" class="uj-ch-filters" x-ref="ledgerFilters" x-data="{ more: false }">
        <input type="hidden" name="tab" value="all">
        <label class="uj-ch-search">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3" stroke-linecap="round"/></svg>
            <input type="search" name="cq" value="{{ $f['q'] }}" class="uj-lv-in"
                   :placeholder="$store.ui.lang==='en' ? 'Search name, staff ID, department or claim' : 'Cari nama, ID staf, jabatan atau tuntutan'"
                   :aria-label="$store.ui.lang==='en' ? 'Search' : 'Cari'" placeholder="Search name, staff ID, department or claim">
        </label>
        <button type="button" class="uj-btn-ghost uj-ch-btn" @click="more = !more" :aria-expanded="more" aria-controls="uj-ch-more-f" data-filter-toggle>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4"/></svg>
            {{ $tx('Filter', 'Tapis') }}@if ($filterCount > 0) <span class="uj-ch-count" data-filter-count>{{ $filterCount }}</span>@endif
        </button>
        <a href="{{ $exportUrl }}" class="uj-btn-ghost uj-ch-btn" data-claims-export
           :title="$store.ui.lang==='en' ? @js('Export '.$n($L['list']->count())[0].' ('.$exportWhat[0].') to CSV') : @js('Eksport '.$n($L['list']->count())[1].' ('.$exportWhat[1].') ke CSV')"
           :aria-label="$store.ui.lang==='en' ? @js('Export '.$n($L['list']->count())[0].' ('.$exportWhat[0].') to CSV') : @js('Eksport '.$n($L['list']->count())[1].' ('.$exportWhat[1].') ke CSV')">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
            {{ $tx('Export CSV ('.$L['list']->count().')', 'Eksport CSV ('.$L['list']->count().')') }}
        </a>
        <div class="uj-ch-more-f" id="uj-ch-more-f" x-show="more" x-cloak>
            <label><span>{{ $tx('Status', 'Status') }}</span>
                <select name="cst" class="uj-tr-sel">
                    <option value="" x-text="$store.ui.lang==='en' ? 'Any status' : 'Semua status'">Any status</option>
                    @foreach (['waiting', 'ready', 'paid'] as $step)
                        <option value="{{ $step }}" @selected($f['status'] === $step) x-text="$store.ui.lang==='en' ? @js($groupNames[$step][0]) : @js($groupNames[$step][1])">{{ $groupNames[$step][0] }}</option>
                    @endforeach
                    @foreach (['submitted' => ['Waiting for the manager', 'Menunggu pengurus'], 'verified' => ['Waiting for management', 'Menunggu pengurusan'], 'unpaid' => $groupNames['unpaid'], 'rejected' => $names['rejected'], 'cancelled' => $names['cancelled']] as $stage => [$en, $ms])
                        @continue(! $payrollAllowed && $stage === 'unpaid')
                        <option value="{{ $stage }}" @selected($f['status'] === $stage) x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</option>
                    @endforeach
                </select>
            </label>
            <label><span>{{ $tx('Type', 'Jenis') }}</span>
                <select name="ctype" class="uj-tr-sel">
                    <option value="" x-text="$store.ui.lang==='en' ? 'Any type' : 'Semua jenis'">Any type</option>
                    @foreach ($typeName as $slug => [$en, $ms])
                        <option value="{{ $slug }}" @selected($f['type'] === $slug) x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</option>
                    @endforeach
                </select>
            </label>
            {{-- The month comes from the heading; ticking "All months" sends pm=all after it, which wins. --}}
            <input type="hidden" name="pm" value="{{ $fp === 'all' ? $L['focusPeriod'] : $fp }}">
            <label class="uj-ch-check"><input type="checkbox" name="pm" value="all" @checked($fp === 'all')> <span>{{ $tx('All months', 'Semua bulan') }}</span></label>
            <button type="submit" class="uj-btn-primary uj-ch-btn">{{ $tx('Apply', 'Guna') }}</button>
            @if ($filterCount > 0 || $f['q'] !== '')
                <a href="{{ $lurl(['pm' => $fp === 'all' ? null : $fp, 'cst' => null, 'ctype' => null, 'cq' => null, 'claims_page' => null]) }}" class="uj-ch-clear">{{ $tx('Clear filters', 'Kosongkan penapis') }}</a>
            @endif
        </div>
    </form>


    {{-- ── 3. Needs attention, only when there is something, whatever month is open. ── --}}
    @php
        $u = $sum['unpaid'];
        $ow = $sum['otherWaiting'];
        $attention = [];
        // One short line per person who has left, and one per other month still waiting.
        foreach ($payrollAllowed ? $u['people'] : [] as $person) {
            $do = match (true) {
                // Redoing the pay takes approved claims only: with none yet, approval comes first.
                $person['redo'] !== null && ! $person['approved'] => ['Approve first, then redo the '.$monthPair($person['redo'], 'F')[0].' pay.', 'Luluskan dahulu, kemudian buat semula gaji '.$monthPair($person['redo'], 'F')[1].'.'],
                $person['redo'] !== null => ['Redo the '.$monthPair($person['redo'], 'F')[0].' pay.', 'Buat semula gaji '.$monthPair($person['redo'], 'F')[1].'.'],
                default => ['HR to check.', 'HR perlu semak.'],
            };
            $attention[] = ['key' => 'unpaid', 'href' => $lurl(['pm' => 'all', 'cst' => 'unpaid', 'ctype' => null, 'cq' => $person['name'], 'claims_page' => null]),
                'on' => $f['pm'] === 'all' && $f['status'] === 'unpaid' && $f['q'] === $person['name'],
                'text' => [$person['name'].' (has left): '.$rm($person['amount']).' not in pay yet. '.$do[0],
                    $person['name'].' (sudah berhenti): '.$rm($person['amount']).' belum masuk gaji. '.$do[1]]];
        }
        foreach ($payrollAllowed ? $sum['finalPay'] : [] as $person) {
            $attention[] = ['key' => 'final-pay', 'href' => $lurl(['pm' => $person['month'], 'cst' => 'ready', 'ctype' => null, 'cq' => $person['name'], 'claims_page' => null]),
                'on' => $f['pm'] === $person['month'] && $f['status'] === 'ready' && $f['q'] === $person['name'],
                'text' => [$person['name'].' (has left): '.$rm($person['amount']).' waits for the final pay. Make '.$person['first']."'s final pay.",
                    $person['name'].' (sudah berhenti): '.$rm($person['amount']).' tunggu gaji akhir. Buat gaji akhir '.$person['first'].'.']];
        }
        foreach ($ow['months'] as $period => $o) {
            $mp = $monthPair($period);
            $attention[] = ['key' => 'other-waiting', 'href' => $lurl(['pm' => $period, 'cst' => 'waiting', 'ctype' => null, 'cq' => null, 'claims_page' => null]),
                'on' => false,
                'text' => [$mp[0].': '.$n($o['count'])[0].' not approved yet, '.$rm($o['amount']).'.', $mp[1].': '.$n($o['count'])[1].' belum lulus, '.$rm($o['amount']).'.']];
        }
    @endphp
    @if ($attention !== [])
        <section class="uj-ch-att" data-attention aria-labelledby="uj-ch-att-t">
            <h3 id="uj-ch-att-t">{{ $tx('Needs attention', 'Perlu perhatian') }}</h3>
            <ul>
                @foreach ($attention as $line)
                    <li data-attention-line="{{ $line['key'] }}" @if ($line['key'] === 'unpaid') data-unpaid-alert @endif>
                        <span>{{ $tx($line['text'][0], $line['text'][1]) }}</span>
                        @unless ($line['on'])
                            <a href="{{ $line['href'] }}" class="uj-btn-ghost uj-ch-btn">{{ $tx('Show them', 'Tunjukkan') }}</a>
                        @endunless
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- ── The list: four things per row, grouped by step. ── --}}
    <div class="uj-card uj-ch-list">
        @if ($page->total() > 0)
            <div class="uj-ch-grid uj-ch-cols" aria-hidden="true">
                <span>{{ $tx('Who', 'Siapa') }}</span>
                <span>{{ $tx('What for', 'Untuk apa') }}</span>
                <span class="r">{{ $tx('Amount', 'Jumlah') }}</span>
                <span>{{ $tx('Now', 'Sekarang') }}</span>
                <span></span>
            </div>
        @endif

        @php $group = null; @endphp
        @foreach ($page->items() as $c)
            @php
                $m = $L['meta'][$c->id];
                $now = \App\Support\ClaimLedger::nowLine($c, $m, $payrollAllowed, $L['shortNames']);
                $emp = $c->employee;
                $tm = $typeMeta[$c->type] ?? $typeMeta['other'];
                $newGroup = $m['step'] !== $group;
            @endphp
            @if ($newGroup)
                @if ($group === 'excluded')</details>@endif
                @php $group = $m['step']; $g = $L['groups'][$group]; $gHead = $tx($groupNames[$group][0].', '.$n($g['count'])[0].', '.$rm($g['amount']), $groupNames[$group][1].', '.$n($g['count'])[1].', '.$rm($g['amount'])); @endphp
                @if ($group === 'excluded')
                    <details class="uj-ch-grp-x" data-group="excluded"><summary class="uj-ch-grp">{{ $gHead }} <small>{{ $tx('not added up', 'tidak dijumlahkan') }}</small></summary>
                @else
                    <h4 class="uj-ch-grp" data-group="{{ $group }}">{{ $gHead }}@if ($group === 'unpaid') <small>{{ $tx('not added up', 'tidak dijumlahkan') }}</small>@endif</h4>
                @endif
            @endif
            <div class="uj-lv-rw uj-ch-rw" x-data="{ open: false }" :data-open="open ? '' : null" data-ledger-row="{{ $c->id }}" @if ($m['stuck']) data-stuck @endif>
                <div class="uj-ch-grid uj-ch-row" role="button" tabindex="0" :aria-expanded="open" @click="open = !open" @keydown.enter.prevent="open = !open" @keydown.space.prevent="open = !open">
                    <span class="c-emp">
                        <b>{{ $emp?->display_name ?? $emp?->name }}</b>
                        @if ($emp?->department?->name)<small>{{ $emp->department->name }}</small>@endif
                    </span>
                    <span class="c-what">
                        <b>{{ $c->title }}</b>
                        <small><i style="background:{{ $tm['tint'] }};"></i>{{ $tx($typeName[$c->type][0] ?? ucfirst($c->type), $typeName[$c->type][1] ?? ucfirst($c->type)) }}</small>
                    </span>
                    <span class="c-amt">{{ $rm($c->amount) }}</span>
                    <span class="c-now" data-tone="{{ $toneOf[$now['tone']] ?? 'muted' }}" @if ($m['unpaid']) data-pay-state="{{ $L['payroll'][$c->id]['state'] }}" @endif>
                        <span class="t">{{ $tx($now['text'][0], $now['text'][1]) }}@if ($m['fromMonth'] && $payrollAllowed) <small class="uj-ch-from" data-from-month>{{ $tx('from '.$monthPair($m['fromMonth'], 'F')[0], 'dari '.$monthPair($m['fromMonth'], 'F')[1]) }}</small>@endif</span>
                        @if ($now['note'])<small class="uj-ch-late" data-unpaid-reason>{{ $tx($now['note'][0], $now['note'][1]) }}</small>@endif
                    </span>
                    <svg class="uj-lv-chev" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </div>
                <div class="uj-lv-fold" :style="open ? 'grid-template-rows:1fr' : 'grid-template-rows:0fr'">
                    <div><div class="uj-ch-in">
                        <div class="uj-ch-in-tl">
                            <dl class="uj-ch-facts">
                                @foreach (\App\Support\ClaimLedger::details($c, $m, $payrollAllowed) as $line)
                                    <div data-fact="{{ $line['key'] }}"><dt>{{ $tx($line['label'][0], $line['label'][1]) }}</dt><dd>
                                        @if ($line['key'] === 'receipt' && $c->receipt_path)
                                            <a href="{{ route('claims.receipt', $c) }}" class="uj-ch-link">{{ $tx($line['value'][0], $line['value'][1]) }}</a>
                                        @else
                                            {{ $tx($line['value'][0], $line['value'][1]) }}
                                        @endif
                                    </dd></div>
                                @endforeach
                            </dl>
                            @include('partials.claims-timeline', ['c' => $c, 'finalPayAware' => true])
                            @include('partials.claims-hr-correct', ['c' => $c])
                        </div>
                        <div class="uj-ch-in-side">
                            @if ($c->reason)
                                <div class="uj-lv-quote">“{{ $c->reason }}”</div>
                            @endif
                            @if ($emp)
                                <a href="{{ route('claims.form', ['employee' => $emp, 'month' => $c->date->format('Y-m')]) }}" class="uj-ch-dl">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
                                    {{ $tx('Download claim form ('.$c->date->format('F Y').')', 'Muat turun borang tuntutan ('.$c->date->locale('ms')->translatedFormat('F Y').')') }}
                                </a>
                            @endif
                        </div>
                    </div></div>
                </div>
            </div>
        @endforeach
        @if ($group === 'excluded')</details>@endif

        @if ($page->total() === 0)
            <div class="uj-lv-empty">
                @if ($filtered)
                    <b>{{ $tx('No claims match those filters', 'Tiada tuntutan padan dengan penapis itu') }}</b>
                    <span>{{ $tx('Try another status or type, or clear the search.', 'Cuba status atau jenis lain, atau kosongkan carian.') }}</span>
                @elseif ($f['pm'] === 'all')
                    <b>{{ $tx('No claims yet', 'Belum ada tuntutan') }}</b>
                    <span>{{ $tx('Claims your staff submit appear here with the payroll that pays them.', 'Tuntutan yang dihantar staf akan muncul di sini bersama gaji yang membayarnya.') }}</span>
                @else
                    <b>{{ $tx('No claims for the '.$pmLabel[0].' '.$payWord[0], 'Tiada tuntutan untuk '.$payWord[1].' '.$pmLabel[1]) }}</b>
                    <span>{{ $tx('Claims submitted up to the cut-off day appear here, then move on to the payroll that pays them.', 'Tuntutan yang dihantar sebelum hari tutup muncul di sini, kemudian masuk ke gaji yang membayarnya.') }}</span>
                @endif
                @if ($flow['next'] && $f['status'] === '')
                    @php $np = $monthPair($flow['next']); @endphp
                    <a href="{{ $lurl(['pm' => $flow['next'], 'cst' => null, 'ctype' => null, 'cq' => null]) }}" class="uj-ch-link" data-next-payroll-link>{{ $tx('See the '.$np[0].' '.$payWord[0], 'Lihat '.$payWord[1].' '.$np[1]) }}</a>
                @endif
            </div>
        @endif

        @if ($page->total() > 0)
            <div class="uj-ch-foot">
                <span>{{ $tx('Showing '.$page->firstItem().'–'.$page->lastItem().' of '.$page->total(), 'Menunjukkan '.$page->firstItem().'–'.$page->lastItem().' daripada '.$page->total()) }}</span>
                @if ($page->hasPages())
                    <span class="uj-ch-pager">
                        @if ($page->onFirstPage())
                            <span class="uj-btn-ghost uj-ch-btn" aria-disabled="true">{{ $tx('Previous', 'Sebelum') }}</span>
                        @else
                            <a class="uj-btn-ghost uj-ch-btn" href="{{ $page->previousPageUrl() }}" rel="prev">{{ $tx('Previous', 'Sebelum') }}</a>
                        @endif
                        <span class="uj-ch-pg">{{ $page->currentPage() }} / {{ $page->lastPage() }}</span>
                        @if ($page->hasMorePages())
                            <a class="uj-btn-ghost uj-ch-btn" href="{{ $page->nextPageUrl() }}" rel="next">{{ $tx('Next', 'Seterusnya') }}</a>
                        @else
                            <span class="uj-btn-ghost uj-ch-btn" aria-disabled="true">{{ $tx('Next', 'Seterusnya') }}</span>
                        @endif
                    </span>
                @endif
            </div>
        @endif
    </div>

    {{-- ── By type and by person, over the same filtered claims. Closed until asked for. ── --}}
    @if ($L['totals']['count'] > 0)
        <details class="uj-card uj-ch-split">
            <summary>{{ $tx('Totals by type and by person', 'Jumlah mengikut jenis dan orang') }}</summary>
            <div class="uj-ct-split">
                @foreach (['type' => [$L['byType'], 'By type', 'Mengikut jenis'], 'person' => [$L['byPerson'], 'By person', 'Mengikut orang']] as $key => [$rows, $en, $ms])
                    @php $top = max(array_values($rows) ?: [0]); @endphp
                    <div>
                        <h4>{{ $tx($en, $ms) }}</h4>
                        @foreach (array_slice($rows, 0, 10, true) as $label => $v)
                            <div class="uj-ct-bar">
                                <span class="k">@if ($key === 'type'){{ $tx($typeName[$label][0] ?? ucfirst((string) $label), $typeName[$label][1] ?? ucfirst((string) $label)) }}@else{{ $label }}@endif</span>
                                <span class="v">{{ $rm($v) }}</span>
                                <span class="trk"><i style="width:{{ $top > 0 ? round($v / $top * 100, 1) : 0 }}%"></i></span>
                            </div>
                        @endforeach
                        @if (count($rows) > 10)
                            <div class="uj-ch-more">{{ $tx('and '.(count($rows) - 10).' more in the CSV', 'dan '.(count($rows) - 10).' lagi dalam CSV') }}</div>
                        @endif
                    </div>
                @endforeach
            </div>
        </details>
    @endif
</div>
