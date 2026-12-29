{{--
    CR-17 "Late today": the counts that tally (late + not clocked in + on time + leave
    or not working = total staff in scope), the late list (most minutes first) and the
    not-clocked-in people as compact chips. Rendered inside partials.dash.management-panels,
    whose x-data supplies lateAll, inAll and hit(). Same people and minutes as the
    attendance report for today (ManagementExceptions::lateness()).

    $mgmt     DashboardBands::managementSlot()
    $compact  bool  dashboard band (folds long lists, links to the exceptions page)
--}}
@php
    $lateness = $mgmt['lateness'];
    $late = $lateness['late'];
    $notIn = $lateness['not_in'];
    $counts = $lateness['counts'];
    $peekLate = 6;
    $peekIn = 12;
    // "45 min", "3 h 00 min" / "3 j 00 min": the unit stays in the words, not only in the colour.
    $duration = fn (?int $m, string $hour) => $m === null ? null : ($m < 60 ? $m.' min' : sprintf('%d %s %02d min', intdiv($m, 60), $hour, $m % 60));
    $tone = fn (?int $m) => $m === null || $m < 30 ? 'low' : ($m < 60 ? 'mid' : 'high');
    $tiles = [
        ['late', $counts['late'], 'Late', 'Lewat'],
        ['in', $counts['not_in'], 'Not clocked in', 'Belum clock-in'],
        ['ok', $counts['on_time'], 'On time', 'Tepat masa'],
        ['short', $counts['short'], 'Short day', 'Kurang jam'],
        ['off', $counts['off'], 'On leave or not working', 'Cuti atau tidak bekerja'],
    ];
    // A short day only shows when somebody had one; the strip still adds up either way.
    $tiles = array_values(array_filter($tiles, fn (array $t) => $t[0] !== 'short' || $t[1] > 0));
@endphp
<div class="uj-lt" data-panel="lateness">
    <div class="uj-lt-head">
        <h3 class="uj-lt-title">
            <span x-text="$store.ui.lang==='en' ? @js($mgmt['title']['en']) : @js($mgmt['title']['ms'])">{{ $mgmt['title']['en'] }}</span>
            <span class="uj-lt-date" x-text="$store.ui.lang==='en' ? @js($mgmt['date']['en']) : @js($mgmt['date']['ms'])">{{ $mgmt['date']['en'] }}</span>
        </h3>
        <div class="uj-lt-links">
            <a href="{{ $mgmt['reportUrl'] }}" data-report-link x-text="$store.ui.lang==='en' ? 'Open attendance report' : 'Buka laporan kehadiran'">Open attendance report</a>
            @if ($compact)
                <a href="{{ route('management.exceptions') }}" x-text="$store.ui.lang==='en' ? 'Exceptions page' : 'Halaman pengecualian'">Exceptions page</a>
            @endif
        </div>
    </div>

    <div class="uj-lt-counts" data-tally>
        @foreach ($tiles as [$key, $n, $en, $ms])
            <div class="uj-lt-count" data-t="{{ $key }}" @if ($key === 'late') data-late-count @endif data-count-{{ $key }}="{{ $n }}">
                <b>{{ $n }}</b>
                <span x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</span>
            </div>
        @endforeach
        <div class="uj-lt-count" data-t="total" data-count-total="{{ $counts['total'] }}">
            <b>{{ $counts['total'] }}</b>
            <span x-text="$store.ui.lang==='en' ? 'staff in total' : 'jumlah staf'">staff in total</span>
        </div>
    </div>
    <p class="uj-lt-rule" x-text="$store.ui.lang==='en' ? @js($mgmt['sub']['en']) : @js($mgmt['sub']['ms'])">{{ $mgmt['sub']['en'] }}</p>

    <div class="uj-lt-cols">
        <section class="uj-lt-sec" data-late-list>
            <h4 class="uj-lt-h"><span x-text="$store.ui.lang==='en' ? 'Late' : 'Lewat'">Late</span> <span class="uj-lt-n">{{ count($late) }}</span></h4>
            @forelse ($late as $i => $row)
                <div class="uj-lt-row" data-late-row="{{ $row['employee_id'] }}" x-show="{{ $i >= $peekLate ? 'lateAll && ' : '' }}hit(@js($row['name']))">
                    <span class="uj-ar-av" style="background:{{ $row['color'] }}" aria-hidden="true">{{ $row['initials'] }}</span>
                    <span class="uj-lt-nm">
                        <b title="{{ $row['name'] }}">{{ $row['name'] }}</b>
                        <span>{{ $row['dept'] ?? '—' }}</span>
                        @if ($row['unverified'] !== null)
                            <span class="uj-lt-unv" title="{{ $row['unverified'] }}" data-unverified><span x-text="$store.ui.lang==='en' ? 'Unverified' : 'Belum disahkan'">Unverified</span>: {{ $row['unverified'] }}</span>
                        @endif
                    </span>
                    <span class="uj-lt-in" title="Clock-in">{{ $row['in'] }}</span>
                    @if ($row['minutes'] !== null)
                        <span class="uj-lt-pill" data-tone="{{ $tone($row['minutes']) }}" x-text="$store.ui.lang==='en' ? @js($duration($row['minutes'], 'h')) : @js($duration($row['minutes'], 'j'))">{{ $duration($row['minutes'], 'h') }}</span>
                    @else
                        <span class="uj-lt-pill" data-tone="low" x-text="$store.ui.lang==='en' ? 'Late' : 'Lewat'">Late</span>
                    @endif
                </div>
            @empty
                <div class="uj-lt-empty" data-nobody-late>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                    <span x-text="$store.ui.lang==='en' ? 'Nobody is late today.' : 'Tiada yang lewat hari ini.'">Nobody is late today.</span>
                </div>
            @endforelse
            @if (count($late) > $peekLate)
                <button type="button" class="uj-lt-more" @click="lateAll = ! lateAll"
                        x-text="lateAll ? ($store.ui.lang==='en' ? 'Show fewer' : 'Tunjuk kurang') : ($store.ui.lang==='en' ? @js('Show all '.count($late)) : @js('Tunjuk semua '.count($late)))">Show all {{ count($late) }}</button>
            @endif
        </section>

        <section class="uj-lt-sec" data-not-in>
            <h4 class="uj-lt-h"><span x-text="$store.ui.lang==='en' ? 'Not clocked in' : 'Belum clock-in'">Not clocked in</span> <span class="uj-lt-n" data-not-in-count>{{ count($notIn) }}</span></h4>
            @if ($notIn === [])
                <div class="uj-lt-empty" x-text="$store.ui.lang==='en' ? 'Everyone expected has clocked in.' : 'Semua yang dijangka sudah clock-in.'">Everyone expected has clocked in.</div>
            @else
                <div class="uj-lt-chips">
                    @foreach ($notIn as $i => $row)
                        <span class="uj-lt-chip" data-not-in-row="{{ $row['employee_id'] }}" title="{{ $row['name'] }}{{ $row['dept'] ? ' · '.$row['dept'] : '' }}" x-show="{{ $i >= $peekIn ? 'inAll && ' : '' }}hit(@js($row['name']))">
                            <span class="uj-ar-av" style="background:{{ $row['color'] }}" aria-hidden="true">{{ $row['initials'] }}</span>
                            <span class="uj-lt-chip-nm">{{ $row['name'] }}</span>
                        </span>
                    @endforeach
                </div>
                @if (count($notIn) > $peekIn)
                    <button type="button" class="uj-lt-more" @click="inAll = ! inAll"
                            x-text="inAll ? ($store.ui.lang==='en' ? 'Show fewer' : 'Tunjuk kurang') : ($store.ui.lang==='en' ? @js('Show all '.count($notIn)) : @js('Tunjuk semua '.count($notIn)))">Show all {{ count($notIn) }}</button>
                @endif
            @endif
        </section>
    </div>
</div>
