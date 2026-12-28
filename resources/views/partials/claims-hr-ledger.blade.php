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

    $cards = [
        ['key' => 'this', 'href' => $lurl(['pm' => $sum['this']['period'], 'cst' => null, 'ctype' => null, 'cq' => null]),
            'on' => $f['pm'] === $sum['this']['period'] && ! $filtered, 'data' => $sum['this'],
            'label' => $payrollAllowed ? ['This payroll', 'Gaji bulan ini'] : ['This month', 'Bulan ini']],
        ['key' => 'next', 'href' => $lurl(['pm' => $sum['next']['period'], 'cst' => null, 'ctype' => null, 'cq' => null]),
            'on' => $f['pm'] === $sum['next']['period'] && ! $filtered, 'data' => $sum['next'],
            'label' => $payrollAllowed ? ['Next payroll', 'Gaji bulan depan'] : ['Next month', 'Bulan depan']],
    ];
@endphp

<div class="uj-ch" data-claims-hr>
    {{-- ── Summary, by payroll. Each card filters the list below. ── --}}
    <div class="uj-ch-sum">
        @foreach ($cards as $card)
            @php $d = $card['data']; $deadlinePassed = $d['deadline']->isPast(); @endphp
            <a href="{{ $card['href'] }}" class="uj-card uj-ch-card" @if ($card['on']) data-on @endif data-card="{{ $card['key'] }}">
                <span class="l">{{ $tx($card['label'][0].' · '.$monthPair($d['period'])[0], $card['label'][1].' · '.$monthPair($d['period'])[1]) }}</span>
                <span class="v">{{ $rm($d['amount']) }}</span>
                <span class="s">{{ $tx($n($d['count'])[0], $n($d['count'])[1]) }}@if ($d['waiting'] > 0) · {{ $tx($d['waiting'].' still waiting', $d['waiting'].' masih menunggu') }}@endif</span>
                <span class="s">
                    {{ $tx(($deadlinePassed ? 'Closed ' : 'Closes ').$d['deadline']->format('j M Y'), ($deadlinePassed ? 'Ditutup ' : 'Tutup pada ').$d['deadline']->locale('ms')->translatedFormat('j M Y')) }}
                    @if ($payrollAllowed)
                        · @if ($d['run'] === null){{ $tx('not run yet', 'belum diproses') }}@elseif ($d['run'] === 'finalized'){{ $tx('paid out', 'sudah dibayar') }}@else{{ $tx('run in progress', 'sedang diproses') }}@endif
                    @endif
                </span>
            </a>
        @endforeach

        @php $w = $sum['waiting']; @endphp
        <a href="{{ $lurl(['pm' => 'all', 'cst' => 'waiting', 'ctype' => null, 'cq' => null]) }}" class="uj-card uj-ch-card" @if ($f['pm'] === 'all' && $f['status'] === 'waiting') data-on @endif data-card="waiting">
            <span class="l">{{ $tx('Waiting for approval', 'Menunggu kelulusan') }}</span>
            <span class="v">{{ $rm($w['amount']) }}</span>
            <span class="s">{{ $tx($n($w['count'])[0].', any month', $n($w['count'])[1].', semua bulan') }}</span>
            @if ($w['stuck'] > 0)
                <span class="s uj-ch-stuck"><i></i>{{ $tx($w['stuck'].' waiting '.\App\Support\ClaimLedger::STUCK_DAYS.' days or more', $w['stuck'].' menunggu '.\App\Support\ClaimLedger::STUCK_DAYS.' hari atau lebih') }}</span>
            @else
                <span class="s">{{ $tx('Nothing waiting '.\App\Support\ClaimLedger::STUCK_DAYS.' days or more', 'Tiada yang menunggu '.\App\Support\ClaimLedger::STUCK_DAYS.' hari atau lebih') }}</span>
            @endif
        </a>

        @php $p = $sum['paid']; @endphp
        <a href="{{ $lurl(['pm' => $p['period'], 'cst' => 'paid', 'ctype' => null, 'cq' => null]) }}" class="uj-card uj-ch-card" @if ($f['pm'] === $p['period'] && $f['status'] === 'paid') data-on @endif data-card="paid">
            <span class="l">{{ $tx('Paid · '.$monthPair($p['period'])[0], 'Dibayar · '.$monthPair($p['period'])[1]) }}</span>
            <span class="v">{{ $rm($p['amount']) }}</span>
            <span class="s">{{ $tx($n($p['count'])[0], $n($p['count'])[1]) }}</span>
            <span class="s">{{ $tx('Paid in the '.$monthPair($p['period'])[0].' '.$payWord[0], 'Dibayar dalam '.$payWord[1].' '.$monthPair($p['period'])[1]) }}</span>
        </a>
    </div>

    {{-- ── Filters. Plain GET, so the export, a bookmark and a page reload all agree. ── --}}
    <form method="get" action="{{ route('app.screen', 'claims') }}" class="uj-ch-filters" x-ref="ledgerFilters">
        <input type="hidden" name="tab" value="all">
        <label class="uj-ch-search">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3" stroke-linecap="round"/></svg>
            <input type="search" name="cq" value="{{ $f['q'] }}" class="uj-lv-in"
                   :placeholder="$store.ui.lang==='en' ? 'Search name, staff ID, department or claim' : 'Cari nama, ID staf, jabatan atau tuntutan'"
                   :aria-label="$store.ui.lang==='en' ? 'Search' : 'Cari'" placeholder="Search name, staff ID, department or claim">
        </label>
        <select name="pm" class="uj-tr-sel" @change="$refs.ledgerFilters.requestSubmit()" :aria-label="$store.ui.lang==='en' ? 'Payroll month' : 'Bulan gaji'">
            @foreach ($L['months'] as $m)
                @php $mp = $monthPair($m); $tag = $m === $L['thisPeriod'] ? [' (this payroll)', ' (gaji bulan ini)'] : ($m === $L['nextPeriod'] ? [' (next payroll)', ' (gaji bulan depan)'] : ['', '']); @endphp
                <option value="{{ $m }}" @selected($f['pm'] === $m) x-text="$store.ui.lang==='en' ? @js($mp[0].$tag[0]) : @js($mp[1].$tag[1])">{{ $mp[0].$tag[0] }}</option>
            @endforeach
            <option value="all" @selected($f['pm'] === 'all') x-text="$store.ui.lang==='en' ? 'All months' : 'Semua bulan'">All months</option>
        </select>
        <select name="cst" class="uj-tr-sel" @change="$refs.ledgerFilters.requestSubmit()" :aria-label="$store.ui.lang==='en' ? 'Status' : 'Status'">
            <option value="" x-text="$store.ui.lang==='en' ? 'All status' : 'Semua status'">All status</option>
            <option value="waiting" @selected($f['status'] === 'waiting') x-text="$store.ui.lang==='en' ? 'Waiting, both steps' : 'Menunggu, semua langkah'">Waiting, both steps</option>
            @foreach ($names as $stage => [$en, $ms])
                @continue(! $payrollAllowed && in_array($stage, ['in_payroll', 'unpaid'], true))
                <option value="{{ $stage }}" @selected($f['status'] === $stage) x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</option>
            @endforeach
        </select>
        <select name="ctype" class="uj-tr-sel" @change="$refs.ledgerFilters.requestSubmit()" :aria-label="$store.ui.lang==='en' ? 'Type' : 'Jenis'">
            <option value="" x-text="$store.ui.lang==='en' ? 'All types' : 'Semua jenis'">All types</option>
            @foreach ($typeName as $slug => [$en, $ms])
                <option value="{{ $slug }}" @selected($f['type'] === $slug) x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</option>
            @endforeach
        </select>
        <button type="submit" class="uj-btn-ghost uj-ch-btn">{{ $tx('Search', 'Cari') }}</button>
        <a href="{{ $exportUrl }}" class="uj-btn-ghost uj-ch-btn" data-claims-export>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
            {{ $tx('Export CSV', 'Eksport CSV') }}
        </a>
    </form>

    {{-- ── Leavers' claims no payroll will take as it stands (ClaimPayroll outside / rebuild). ── --}}
    @if ($payrollAllowed && $sum['unpaid']['count'] > 0)
        @php $u = $sum['unpaid']; @endphp
        <div class="uj-ch-alert" role="status" data-unpaid-alert>
            <i></i>
            <span>{{ $tx(($u['count'] === 1 ? '1 claim from someone who left is' : $u['count'].' claims from staff who left are').' not in any payroll ('.$rm($u['amount']).'). HR has to pay or redo it.', $u['count'].' tuntutan daripada staf yang telah berhenti tiada dalam mana-mana gaji ('.$rm($u['amount']).'). HR perlu bayar atau buat semula.') }}</span>
            @if ($f['status'] !== 'unpaid')
                <a href="{{ $lurl(['pm' => 'all', 'cst' => 'unpaid', 'ctype' => null, 'cq' => null]) }}">{{ $tx('Show them', 'Tunjukkan') }}</a>
            @endif
        </div>
    @endif

    {{-- ── The list ── --}}
    <div class="uj-card uj-ch-list">
        <div class="uj-ch-head">
            <div>
                <h3 class="uj-card-title">{{ $tx('Company claims', 'Tuntutan syarikat') }}</h3>
                <p>
                    @if ($f['pm'] === 'all')
                        {{ $tx('All months', 'Semua bulan') }}
                    @else
                        {{ $tx($pmLabel[0].' '.$payWord[0], ucfirst($payWord[1]).' '.$pmLabel[1]) }}
                    @endif
                    @if (in_array($f['status'], ['unpaid', 'rejected', 'cancelled'], true))
                        {{-- Claims no payroll pays: their own count and sum, which no payroll total includes. --}}
                        · {{ $tx($n($L['totals']['listCount'])[0].' · '.$rm($L['totals']['listAmount']).', in no payroll total', $n($L['totals']['listCount'])[1].' · '.$rm($L['totals']['listAmount']).', tiada dalam jumlah gaji') }}
                    @else
                        · {{ $tx($n($L['totals']['count'])[0].' · '.$rm($L['totals']['amount']), $n($L['totals']['count'])[1].' · '.$rm($L['totals']['amount'])) }}
                    @endif
                    @if ($L['totals']['excluded'] > 0 && ! in_array($f['status'], ['unpaid', 'rejected', 'cancelled'], true))
                        @if ($f['pm'] === 'all')
                            · {{ $tx($L['totals']['excluded'].' rejected or cancelled not counted', $L['totals']['excluded'].' ditolak atau dibatalkan tidak dikira') }}
                        @else
                            · {{ $tx($L['totals']['excluded'].' not counted (rejected, cancelled or not in any payroll)', $L['totals']['excluded'].' tidak dikira (ditolak, dibatalkan atau tiada dalam gaji)') }}
                        @endif
                    @endif
                </p>
            </div>
            @if ($filtered)
                <a href="{{ $lurl(['cst' => null, 'ctype' => null, 'cq' => null]) }}" class="uj-ch-clear">{{ $tx('Clear filters', 'Kosongkan penapis') }}</a>
            @endif
        </div>

        @if ($page->total() > 0)
            <div class="uj-ch-grid uj-ch-cols" aria-hidden="true">
                <span>{{ $tx('Claim date', 'Tarikh') }}</span>
                <span>{{ $tx('Employee', 'Pekerja') }}</span>
                <span>{{ $tx('Type', 'Jenis') }}</span>
                <span class="r">{{ $tx('Amount', 'Jumlah') }}</span>
                <span>{{ $tx('Approved by', 'Diluluskan oleh') }}</span>
                <span>{{ $payrollAllowed ? $tx('Payroll', 'Gaji') : '' }}</span>
                <span>{{ $tx('Status', 'Status') }}</span>
                <span></span>
            </div>
        @endif

        @foreach ($page->items() as $c)
            @php
                $m = $L['meta'][$c->id];
                $stage = $m['stage'];
                $who = \App\Support\ClaimLedger::approvedBy($c, $m);
                $st = \App\Support\ClaimLedger::statusLine($c, $m);
                $emp = $c->employee;
                $empSub = collect([$emp?->department?->name, $emp?->staff_id])->filter()->implode(' · ');
                $tm = $typeMeta[$c->type] ?? $typeMeta['other'];
                $date = $dayPair($c->date);
            @endphp
            <div class="uj-lv-rw uj-ch-rw" x-data="{ open: false }" :data-open="open ? '' : null" data-ledger-row="{{ $c->id }}" @if ($m['stuck']) data-stuck @endif>
                <div class="uj-ch-grid uj-ch-row" role="button" tabindex="0" :aria-expanded="open" @click="open = !open" @keydown.enter.prevent="open = !open" @keydown.space.prevent="open = !open">
                    <span class="c-date" x-text="$store.ui.lang==='en' ? @js($date[0]) : @js($date[1])">{{ $date[0] }}</span>
                    <span class="c-emp">
                        <b>{{ $emp?->display_name ?? '—' }}</b>
                        @if ($emp && $emp->display_name !== $emp->name)<small>{{ $emp->name }}</small>@endif
                        @if ($empSub !== '')<small>{{ $empSub }}</small>@endif
                    </span>
                    <span class="c-type">
                        <span class="t"><i style="background:{{ $tm['tint'] }};"></i>{{ $tx($typeName[$c->type][0] ?? ucfirst($c->type), $typeName[$c->type][1] ?? ucfirst($c->type)) }}
                            @if ($c->receipt_path)
                                <a href="{{ route('claims.receipt', $c) }}" @click.stop class="uj-ch-rc" :title="$store.ui.lang==='en' ? 'Open receipt' : 'Buka resit'" :aria-label="$store.ui.lang==='en' ? 'Open receipt' : 'Buka resit'">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.4 11.1l-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/></svg>
                                </a>
                            @else
                                <small class="uj-ch-norc">{{ $tx('no receipt', 'tiada resit') }}</small>
                            @endif
                        </span>
                        <small>{{ $c->title }}</small>
                    </span>
                    <span class="c-amt">{{ $rm($c->amount) }}</span>
                    <span class="c-who">
                        @if ($who['main'][0] !== '')<span>{{ $tx($who['main'][0], $who['main'][1]) }}</span>@elseif ($who['sub'][0] === '')<span class="uj-ch-dim">—</span>@endif
                        @if ($who['sub'][0] !== '')<small>{{ $tx($who['sub'][0], $who['sub'][1]) }}</small>@endif
                    </span>
                    <span class="c-pm">
                        @if ($payrollAllowed && $m['hasPayroll'] && ! $m['unpaid'])
                            @php $pmp = $monthPair($m['month'], 'M Y'); @endphp
                            {{ $tx($pmp[0], $pmp[1]) }}
                            @if ($m['payNote'])<small class="why-in" data-pay-note>{{ $tx($m['payNote'][0], $m['payNote'][1]) }}</small>@endif
                        @elseif ($payrollAllowed)
                            <span class="uj-ch-dim">—</span>
                        @endif
                    </span>
                    <span class="c-st"><span class="uj-stamp" data-tone="{{ $m['unpaid'] && $st['reason'][0] === '' ? 'error' : ($stageTone[$stage] ?? 'muted') }}" @if ($m['unpaid']) data-pay-state="{{ $L['payroll'][$c->id]['state'] }}" @endif>{{ $tx($st['chip'][0], $st['chip'][1]) }}</span>
                        @php
                            // The long "why" lines (no payroll takes it, leaver, moved): in their
                            // cell on a wide screen, on their own full-width line on a phone.
                            $noteIsWhy = $m['unpaid'] && $st['reason'][0] === '';
                            $why = array_values(array_filter([$m['payNote'], $noteIsWhy ? $st['note'] : null, $st['reason'][0] !== '' ? $st['reason'] : null]));
                        @endphp
                        @if ($st['note'][0] !== '')<small class="@if ($m['stuck'] || $m['unpaid']) uj-ch-late @endif {{ $noteIsWhy ? 'why-in' : '' }}">{{ $tx($st['note'][0], $st['note'][1]) }}</small>@endif
                        @if ($st['reason'][0] !== '')<small class="uj-ch-late why-in" data-unpaid-reason>{{ $tx($st['reason'][0], $st['reason'][1]) }}</small>@endif
                    </span>
                    @if ($why !== [])
                        <span class="c-why" aria-hidden="true">
                            @foreach ($why as $line)<small class="{{ $m['unpaid'] ? 'uj-ch-late' : '' }}">{{ $tx($line[0], $line[1]) }}</small>@endforeach
                        </span>
                    @endif
                    <svg class="uj-lv-chev" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </div>
                <div class="uj-lv-fold" :style="open ? 'grid-template-rows:1fr' : 'grid-template-rows:0fr'">
                    <div><div class="uj-ch-in">
                        <div class="uj-ch-in-tl">
                            @include('partials.claims-timeline', ['c' => $c])
                        </div>
                        <div class="uj-ch-in-side">
                            @if ($c->reason)
                                <div class="uj-lv-quote">“{{ $c->reason }}”</div>
                            @endif
                            @if ($c->receipt_path)
                                <a href="{{ route('claims.receipt', $c) }}" class="uj-ch-link">{{ $tx('Open receipt', 'Buka resit') }}@if ($c->receipt_name) — {{ $c->receipt_name }}@endif</a>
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
                @if ($f['pm'] !== $L['nextPeriod'] && $sum['next']['count'] > 0)
                    @php $np = $monthPair($L['nextPeriod']); @endphp
                    <a href="{{ $lurl(['pm' => $L['nextPeriod'], 'cst' => null, 'ctype' => null, 'cq' => null]) }}" class="uj-ch-link" data-next-payroll-link>{{ $tx('See the '.$np[0].' '.$payWord[0].': '.$n($sum['next']['count'])[0].', '.$rm($sum['next']['amount']), 'Lihat '.$payWord[1].' '.$np[1].': '.$n($sum['next']['count'])[1].', '.$rm($sum['next']['amount'])) }}</a>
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
