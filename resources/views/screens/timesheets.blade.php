@extends('layouts.app')

@php
    $sc = [
        'draft' => 'var(--muted)',
        'submitted' => 'var(--amber)',
        'approved' => 'var(--success)',
        'rejected' => 'var(--error)',
    ];

    $weekStatus = $weekStatus ?? null;
    $weekLocked = $weekStatus && $weekStatus !== 'draft';

    // Week-header nav for the day-first capture card: $weekStart arrives as a plain ISO
    // string (TimesheetController returns ->toDateString(), not a Carbon instance), so it
    // is parsed here rather than formatted directly.
    $weekStartC = \Illuminate\Support\Carbon::parse($weekStart);
    $prevWeekStart = $weekStartC->copy()->subWeek()->toDateString();
    $nextWeekStart = $weekStartC->copy()->addWeek()->toDateString();
    $prevWeekDisabled = $prevWeekStart < $tsEarliestWeek;
@endphp

@section('screen')
@include('partials.see-all-btn', ['target' => 'timesheet-reports', 'label' => 'See all staff timesheets', 'labelMs' => 'Lihat lembaran masa semua staf'])
@include('partials.guide', [
    'key' => 'timesheets',
    'en'  => [
        'title' => 'Weekly timesheets',
        'body'  => 'Pick the week, then work through it one day at a time. Each day already lists the board cards you had In Progress or In Review, so all you set is how much of the day each one took — every working day must reach 100% before the week can be submitted. Turn off "Fill from board" to add what you worked on by hand instead, one question at a time.',
        'who'   => 'Staff fill & submit · Managers & HR approve',
        'steps' => [
            'Pick the week using the arrows at the top — the strip shows each weekday with a fill bar for how much of that day is planned.',
            'Tap a day in the strip to open it. The cards you have In Progress or In Review are already listed. Set each line\'s percentage until the day reads 100%, and remove anything you did not actually work on.',
            'Locked days (approved leave, public holidays) are filled in for you and can\'t be edited.',
            'Touch a line to show its own amount buttons: 100%, 50%, 25%, or "Give it the rest". A line left without a percentage stays on screen and blocks the week until you fill it in or remove it.',
            'Use "Same as <day>" to copy the previous day. Save a draft any time; press "Submit day" as each day is done, and "Submit week" takes its place at the end of the week for whatever is left.',
            'Turn off "Fill from board" and use "+ Add what you worked on" to add a line by hand: category, then project and sub-pillar if asked, then the percentage and notes.',
        ],
    ],
    'ms'  => [
        'title' => 'Timesheet mingguan',
        'body'  => 'Pilih minggu, kemudian kerjakan satu hari pada satu masa. Setiap hari sudah menyenaraikan kad papan anda yang berada dalam In Progress atau In Review, jadi anda hanya tetapkan berapa banyak hari itu digunakan — setiap hari bekerja mesti mencapai 100% sebelum minggu boleh dihantar. Matikan "Isi dari papan" untuk menambah apa yang anda kerjakan secara manual pula, satu soalan pada satu masa.',
        'who'   => 'Staf isi & hantar · Pengurus & HR luluskan',
        'steps' => [
            'Pilih minggu menggunakan anak panah di atas — jalur memaparkan setiap hari minggu dengan bar pengisian menunjukkan berapa banyak hari itu telah dirancang.',
            'Ketik satu hari dalam jalur untuk membukanya. Kad anda yang In Progress atau In Review sudah tersenarai. Tetapkan peratus setiap baris sehingga hari itu membaca 100%, dan buang apa yang anda tidak kerjakan.',
            'Hari yang dikunci (cuti diluluskan, cuti umum) sudah diisi untuk anda dan tidak boleh disunting.',
            'Sentuh satu baris untuk memaparkan butang amaunnya sendiri: 100%, 50%, 25%, atau "Beri baki". Baris tanpa peratus kekal di skrin dan menghalang minggu itu sehingga anda mengisinya atau membuangnya.',
            'Guna "Sama seperti <hari>" untuk menyalin hari sebelumnya. Simpan draf pada bila-bila masa; tekan "Hantar hari" sebaik sahaja hari itu selesai, dan "Hantar minggu" menggantikannya pada hujung minggu untuk hari yang berbaki.',
            'Matikan "Isi dari papan" dan guna "+ Tambah apa yang anda kerjakan" untuk menambah baris secara manual: kategori, kemudian projek dan sub-pillar jika ditanya, kemudian peratus dan nota.',
        ],
    ],
])

@if (($positionMissing ?? false))
    <div class="uj-card" style="margin-bottom:16px;padding:12px 18px;display:flex;align-items:flex-start;gap:11px;font-size:12.5px;color:var(--ink);line-height:1.5;">
        <span class="uj-stamp" data-tone="amber" style="margin-top:1px;" x-text="$store.ui.lang==='en' ? 'Needs setup' : 'Perlu tetapan'">Needs setup</span>
        <span x-text="$store.ui.lang==='en' ? 'You have no position band assigned, so your timesheet cost can\'t be computed. Set it in Administration → Position & Manday Rates.' : 'Anda belum ada band jawatan, jadi kos timesheet anda tidak dapat dikira. Tetapkan di Pentadbiran → Jawatan & Kadar Manday.'">You have no position band assigned, so your timesheet cost can't be computed.</span>
    </div>
@endif

@php $tab = request()->query('tab') === 'review' ? 'review' : 'record'; @endphp
{{-- Review is drawn by the server at page load. After a save or Submit day (which post in
     the background, firing ts-saved) it is out of date, so opening it reloads on that tab. --}}
<div x-data="{
    tab: @js($tab),
    stale: false,
    setTab(t) {
        const url = new URL(location)
        url.searchParams.set('tab', t)
        if (t === 'review' && this.stale) {
            location.assign(url)

            return
        }
        this.tab = t
        history.replaceState(null, '', url)
    },
}" @ts-saved.window="stale = true">
    {{-- Two tabs: Record writes the week, Review reads it back. An underline bar mirroring
         the all-staff report screen. Record opens by default — the nav names this screen
         "Timesheet" and the daily job is filling it in. --}}
    <div class="uj-tr-tabs" role="tablist" x-show="!$store.tsReview.open">
        <button type="button" class="uj-tr-tab" role="tab" :data-on="tab==='record'"
            :aria-selected="tab==='record'" @click="setTab('record')">
            <span x-text="$store.ui.lang==='en' ? 'Record' : 'Rekod'">Record</span>
        </button>
        <button type="button" class="uj-tr-tab" role="tab" :data-on="tab==='review'"
            :aria-selected="tab==='review'" @click="setTab('review')">
            <span x-text="$store.ui.lang==='en' ? 'Review' : 'Semak'">Review</span>
        </button>

        {{-- The staffer's own switch for the board prefill, behind a cog on the tab row: it
             is set once and left, so it earns no space on the face of the day. Its own
             small component, since the tab row sits outside timesheetCapture(). Hidden once
             the week is locked — flipping it would change nothing a locked week can act on. --}}
        @unless ($weekLocked)
        <div x-data="timesheetPrefs({ fillFromBoard: @js($tsFillFromBoard), url: @js(route('timesheets.preferences')) })"
             @click.outside="open = false" @keydown.escape.window="open = false"
             style="position:relative;margin-left:auto;align-self:center;padding-bottom:11px;">
            <button type="button" class="uj-dw-gear" @click="open = !open"
                :aria-expanded="open ? 'true' : 'false'" aria-haspopup="true"
                style="width:30px;height:30px;border-radius:8px;box-shadow:none;"
                :aria-label="$store.ui.lang==='en' ? 'Timesheet settings' : 'Tetapan timesheet'">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;">
                    <circle cx="12" cy="12" r="3"/>
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6 1.65 1.65 0 0 0 10 3.09V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9c.2.6.76 1 1.4 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>
                </svg>
            </button>
            <div x-show="open" x-cloak role="menu"
                 x-transition:enter="uj-overlay-enter" x-transition:enter-start="uj-overlay-from" x-transition:enter-end="uj-overlay-to"
                 style="position:absolute;right:0;top:36px;z-index:30;width:min(300px,calc(100vw - 48px));background:#fff;border:1px solid var(--hairline);border-radius:12px;box-shadow:0 12px 36px rgba(31,30,26,.16);padding:12px;">
                <div style="font-size:12.5px;font-weight:600;color:var(--ink);" x-text="$store.ui.lang==='en' ? 'Fill from board' : 'Isi dari papan'"></div>
                <div style="font-size:11px;color:var(--muted);margin:2px 0 10px;line-height:1.4;"
                    x-text="$store.ui.lang==='en'
                        ? 'On: cards you worked appear by themselves. Off: you add what you worked on yourself.'
                        : 'Hidup: kad yang anda kerjakan muncul sendiri. Mati: anda tambah apa yang anda kerjakan sendiri.'"></div>
                <div style="display:flex;flex-direction:column;gap:6px;">
                    <template x-for="opt in [true, false]" :key="String(opt)">
                        <button type="button" role="menuitemradio" :aria-checked="fillFromBoard === opt ? 'true' : 'false'"
                            @click="open = false; set(opt)"
                            class="uj-ts-pill" style="display:flex;align-items:center;gap:10px;width:100%;min-height:36px;padding:0 12px;border-radius:9px;font-size:12.5px;cursor:pointer;text-align:left;"
                            :style="fillFromBoard === opt
                                ? { border:'1px solid var(--success)', background:'color-mix(in srgb, var(--success) 8%, #fff)', color:'var(--success-ink)' }
                                : { border:'1px solid var(--hairline)', background:'#fff', color:'var(--body)' }">
                            <span style="width:8px;height:8px;border-radius:999px;flex:none;" :style="{ background: fillFromBoard === opt ? 'var(--success)' : 'var(--hairline)' }"></span>
                            <span x-text="opt ? ($store.ui.lang==='en' ? 'On' : 'Hidup') : ($store.ui.lang==='en' ? 'Off' : 'Mati')"></span>
                        </button>
                    </template>
                </div>
            </div>
        </div>
        @endunless
    </div>

    <div x-show="tab==='record'" x-cloak role="tabpanel">
{{-- ===================== CAPTURE (per-day cards) ===================== --}}
    <div class="uj-card uj-ts-card" style="width:100%;position:relative;"
         x-data="timesheetCapture({
            weekStart: @js($weekStart),
            workDays: @js($tsWorkDays),
            specialDays: @js((object) $tsSpecialDays),
            today: @js($tsToday),
            earliestWeek: @js($tsEarliestWeek),
            locked: @js($tsLocked),
            categories: @js($tsCategories),
            projects: @js($tsProjects),
            subPillars: @js($tsSubPillars),
            suggested: @js($tsSuggested),
            dismissed: @js($tsDismissed),
            existing: @js($existingGrid),
            readonly: false,
            dayStatuses: @js($tsDays ?? []),
            earliestEditable: @js($tsEarliestEditable),
            weekLabel: @js($weekLabel ?? null),
            editEntryId: @js(request()->query('edit')),
            focusDay: @js(request()->query('day')),
            fillFromBoard: @js($tsFillFromBoard),
         })"
         @popstate.window="if ($store.tsReview.open) closeReview()"
         @keydown.escape.window="if ($store.tsReview.open) history.back()">

        <div x-show="!$store.tsReview.open">
        {{-- ---- Today header: the date opens the jump sheet; total + progress on the right ---- --}}
        <div class="uj-ts-day-head" style="display:flex;align-items:flex-start;gap:12px;">
            <div class="uj-ts-day-nav-col" style="display:flex;flex-direction:column;min-width:0;">
                <span x-show="selected === today" x-cloak style="font-size:11px;font-weight:600;color:var(--red);background:var(--red-tint);padding:3px 10px;border-radius:999px;margin-bottom:9px;"><span x-text="$store.ui.lang==='en' ? 'Today' : 'Hari ini'">Today</span></span>
                <div style="display:flex;align-items:center;gap:8px;">
                    <button type="button" @click="stepDay(-1)" :disabled="dayDates().indexOf(selected) <= 0"
                        :style="dayDates().indexOf(selected) <= 0 ? { opacity:.3, cursor:'not-allowed' } : {}"
                        class="uj-btn-ghost" style="height:30px;width:30px;padding:0;font-size:13px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;"
                        :aria-label="$store.ui.lang==='en' ? 'Previous day' : 'Hari sebelumnya'">&larr;</button>
                    <button type="button" @click="sheetOpen = true" style="display:inline-flex;align-items:center;gap:7px;border:0;background:none;padding:0;cursor:pointer;color:var(--ink);text-align:left;min-width:0;">
                        <strong class="uj-ts-day-name" style="font-weight:600;white-space:nowrap;" x-text="dayLong(selected)"></strong>
                        <span style="font-size:15px;color:var(--muted);flex-shrink:0;">&#9662;</span>
                    </button>
                    <button type="button" @click="stepDay(1)" :disabled="dayDates().indexOf(selected) >= lastSelectableIndex()"
                        :style="dayDates().indexOf(selected) >= lastSelectableIndex() ? { opacity:.3, cursor:'not-allowed' } : {}"
                        class="uj-btn-ghost" style="height:30px;width:30px;padding:0;font-size:13px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;"
                        :aria-label="$store.ui.lang==='en' ? 'Next day' : 'Hari seterusnya'">&rarr;</button>
                </div>
                <div style="font-size:12px;color:var(--muted);margin-top:3px;">{{ $weekStartC->format('j M') }} &ndash; {{ $weekStartC->copy()->addDays(4)->format('j M') }} · <span style="color:{{ $sc[$weekStatus ?? 'draft'] }};">{{ ucfirst($weekStatus ?? 'draft') }}</span> · <span x-text="$store.ui.lang==='en' ? 'tap the date to jump' : 'ketik tarikh untuk lompat'"></span></div>

                {{-- Per-day CR-03 status: submitted/approved/returned badge, plus late,
                     resubmitted, lock and zero-hour-reason notes for the selected day. --}}
                <div style="margin-top:6px;display:flex;flex-direction:column;gap:3px;">
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <span x-show="dayStatus(selected) === 'submitted'" x-cloak
                            style="font-size:10.5px;font-weight:600;color:var(--amber-ink);background:#f8ecd8;padding:2px 8px;border-radius:999px;"
                            x-text="$store.ui.lang==='en' ? 'Submitted' : 'Dihantar'"></span>
                        <span x-show="dayStatus(selected) === 'approved'" x-cloak
                            style="font-size:10.5px;font-weight:600;color:var(--success-ink);background:color-mix(in srgb, var(--success) 12%, #fff);padding:2px 8px;border-radius:999px;"
                            x-text="$store.ui.lang==='en' ? 'Approved' : 'Diluluskan'"></span>
                        <span x-show="dayStatus(selected) === 'returned'" x-cloak
                            style="font-size:10.5px;font-weight:600;color:var(--error);background:var(--red-tint);padding:2px 8px;border-radius:999px;"
                            x-text="$store.ui.lang==='en' ? 'Returned' : 'Dikembalikan'"></span>
                        <span x-show="dayInfo(selected)?.late" x-cloak
                            style="font-size:10.5px;font-weight:600;color:var(--error);"
                            x-text="$store.ui.lang==='en' ? 'Late' : 'Lewat'"></span>
                        <span x-show="dayInfo(selected)?.resubmitted" x-cloak
                            style="font-size:10.5px;color:var(--muted);"
                            x-text="$store.ui.lang==='en' ? 'Resubmitted' : 'Dihantar semula'"></span>
                    </div>
                    <div x-show="dayStatus(selected) === 'returned' && dayInfo(selected)?.return_reason" x-cloak
                        style="font-size:11px;color:var(--muted);" x-text="dayInfo(selected)?.return_reason"></div>
                    <div x-show="isFrozen(selected) && dayStatus(selected) !== 'submitted' && dayStatus(selected) !== 'approved'" x-cloak
                        style="font-size:11px;color:var(--muted);"
                        x-text="$store.ui.lang==='en' ? 'Locked. Ask your manager to unlock it.' : 'Dikunci. Minta pengurus buka.'"></div>
                    <div x-show="dayStatus(selected) === 'submitted' && dayInfo(selected)?.zero_reason" x-cloak
                        style="font-size:11px;color:var(--muted);"
                        x-text="($store.ui.lang==='en' ? 'No lines: ' : 'Tiada baris: ') + dayInfo(selected)?.zero_reason"></div>
                </div>
            </div>
            {{-- One number for the day, with its unit, and one word for what that number
                 means. It used to read "100 / 100" with no unit, forty pixels from the
                 week's "20% of the week allocated" — two bare numbers measuring different
                 things. ---- --}}
            <div class="uj-ts-day-total">
                <div style="font-size:22px;font-weight:600;font-family:var(--font-mono);white-space:nowrap;line-height:1;font-variant-numeric:tabular-nums;"
                    :style="{ color: { empty:'var(--muted)', partial:'var(--ink)', done:'var(--success-ink)', over:'var(--error)', locked:'var(--muted)', future:'var(--muted)' }[dayState(selected)] }"
                    x-text="dayPercentOfCapacity(selected) + '%'"></div>
                <div style="font-size:11px;margin-top:5px;white-space:nowrap;"
                    :style="{ color: dayState(selected) === 'over' ? 'var(--error)'
                        : hasBlankRows(selected) ? 'var(--amber-ink)'
                        : dayState(selected) === 'done' ? 'var(--success-ink)' : 'var(--muted)' }"
                    x-text="dayState(selected) === 'over'
                        ? ($store.ui.lang==='en' ? 'over by ' : 'lebih ') + Math.round((dayTotal(selected) - capacityFor(selected)) * 100) / 100 + '%'
                        : hasBlankRows(selected)
                            ? ($store.ui.lang==='en' ? 'a line has no percentage' : 'satu baris tiada peratus')
                            : dayState(selected) === 'done'
                                ? ($store.ui.lang==='en' ? 'this day is done' : 'hari ini selesai')
                                : ($store.ui.lang==='en' ? 'of this day' : 'daripada hari ini')"></div>
            </div>
        </div>

        {{-- The bar is segmented, one piece per line in the day, so it shows the split and
             not only the total. Segment colours match the dot on each row below. ---- --}}
        <div style="display:flex;gap:2px;height:7px;background:var(--hairline-soft);border-radius:999px;overflow:hidden;margin:14px 0 4px;">
            <template x-if="isFullyLocked(selected)">
                <div style="height:100%;width:100%;background:var(--muted);"></div>
            </template>
            <template x-if="!isFullyLocked(selected) && lockedPct(selected) > 0">
                <div style="height:100%;background:var(--muted);"
                    :style="{ width: (lockedPct(selected) / Math.max(capacityFor(selected), dayTotal(selected)) * 100) + '%' }"></div>
            </template>
            <template x-for="(r, i) in (isFullyLocked(selected) ? [] : (rows[selected] || []))" :key="i">
                <div style="height:100%;transition:width .3s var(--ease);"
                    :style="{
                        width: ((parseFloat(r.percentage) || 0) / Math.max(capacityFor(selected), dayTotal(selected)) * 100) + '%',
                        background: dayState(selected) === 'over' ? 'var(--error)' : rowColour(i),
                    }"></div>
            </template>
        </div>

        @if ($weekStatus === 'submitted' && $weekTimesheet)
            <div style="margin-top:6px;font-size:11.5px;color:var(--muted);text-align:center;">
                <span x-text="$store.ui.lang==='en' ? 'This week is submitted. Reopen it to make changes.' : 'Minggu ini telah dihantar. Buka semula untuk membuat perubahan.'"></span>
                <form method="post" action="{{ route('timesheets.recall', $weekTimesheet) }}" style="margin-top:8px;">
                    @csrf
                    <button type="submit" class="uj-btn-ghost" style="height:32px;padding:0 14px;font-size:12px;">
                        <span x-text="$store.ui.lang==='en' ? 'Reopen this week' : 'Buka semula minggu ini'"></span>
                    </button>
                </form>
            </div>
        @endif

        {{-- ---- Day: locked banners + editable rows (date/total/bar hoisted into the header above) ---- --}}
        <div style="border:1px solid var(--hairline);border-radius:12px;padding:16px;margin-top:16px;">

            {{-- Fully locked: an approved whole-day leave. Read-only. A public holiday is
                 never fully locked — see the partly-locked banner below. --}}
            <template x-if="isFullyLocked(selected)">
                <div style="display:flex;align-items:center;gap:10px;padding:12px;border-radius:8px;background:var(--canvas);">
                    <span>&#128274;</span>
                    <div style="flex:1;">
                        <div style="font-size:12.5px;" x-text="locked[selected].label"></div>
                        <div style="font-size:11px;color:var(--muted);"
                            x-text="$store.ui.lang==='en' ? 'Nothing to do here.' : 'Tiada apa-apa untuk dibuat.'"></div>
                    </div>
                    <span style="font-family:var(--font-mono);font-size:13px;" x-text="capacityFor(selected) + '%'">100%</span>
                </div>
            </template>

            {{-- Half-day leave: 50% is locked to "On Leave", the staffer fills the rest below.
                 A public holiday lands here too: its row shrinks live as rows are added, so
                 it reads as "partly locked" for as long as any capacity is left unclaimed. --}}
            <template x-if="isPartlyLocked(selected)">
                <div style="display:flex;align-items:center;gap:10px;padding:12px;border-radius:8px;background:var(--canvas);margin-bottom:8px;">
                    <span x-text="locked[selected].source === 'holiday' ? '🔒' : '½'"></span>
                    <div style="flex:1;">
                        <div style="font-size:12.5px;">
                            <span x-text="locked[selected].label"></span>
                            <span style="color:var(--muted);" x-show="locked[selected].period"
                                x-text="'(' + (locked[selected].period === 'am' ? ($store.ui.lang==='en' ? 'morning' : 'pagi') : ($store.ui.lang==='en' ? 'afternoon' : 'petang')) + ')'"></span>
                        </div>
                        <div style="font-size:11px;color:var(--muted);"
                            x-text="locked[selected].source === 'holiday'
                                ? ($store.ui.lang==='en' ? 'Worked on this holiday? Add a line below.' : 'Bekerja pada cuti umum ini? Tambah baris di bawah.')
                                : ($store.ui.lang==='en' ? 'Fill the other half of the day below.' : 'Isi separuh hari yang lagi satu di bawah.')"></div>
                    </div>
                    <span style="font-family:var(--font-mono);font-size:13px;" x-text="lockedPct(selected) + '%'"></span>
                </div>
            </template>

            {{-- Future day: reachable for viewing (a shown weekend, or arrowing forward) but
                 not yet fillable — the server rejects entries for days that haven't happened. --}}
            <template x-if="isFuture(selected) && !isOffDay(selected)">
                <div style="padding:12px;border-radius:8px;background:var(--canvas);font-size:12px;color:var(--muted);">
                    <span x-text="$store.ui.lang==='en' ? 'This day hasn\'t happened yet — you can fill it in on the day or after.' : 'Hari ini belum berlaku — anda boleh mengisinya pada hari itu atau selepasnya.'"></span>
                </div>
            </template>

            {{-- Sunday rest day (Unijaya six-day week): not a recordable work day. --}}
            <template x-if="isOffDay(selected)">
                <div style="padding:12px;border-radius:8px;background:var(--canvas);font-size:12px;color:var(--muted);">
                    <span x-text="$store.ui.lang==='en' ? 'Sunday is a rest day — nothing to record.' : 'Ahad ialah hari rehat — tiada apa untuk direkod.'"></span>
                </div>
            </template>

            <template x-if="!isFullyLocked(selected) && !isFuture(selected) && !isOffDay(selected)">
                <div>
                    {{-- A day with nothing on it used to have the Add button standing there as
                         the obvious next move. Without it, an empty day has to say where its
                         lines come from, or it just reads as broken. --}}
                    <template x-if="!(rows[selected] || []).length && !dismissedFor(selected).length">
                        <div style="padding:16px 0 4px;font-size:12.5px;color:var(--muted);line-height:1.5;">
                            {{-- A day past the edit window drops its board cards (the staffer can't
                                 edit it), so say that instead of "move a card on the board". --}}
                            <span x-text="isFrozen(selected) && dayStatus(selected) !== 'submitted' && dayStatus(selected) !== 'approved'
                                ? ($store.ui.lang==='en'
                                    ? 'This day is more than {{ (int) config('manday.edit_window_working_days', 3) }} working days back, so it is locked and your board cards are hidden. To fill it in, ask your manager to unlock it and your board cards will show up here.'
                                    : 'Hari ini lebih {{ (int) config('manday.edit_window_working_days', 3) }} hari bekerja yang lalu, jadi ia dikunci dan kad papan anda disembunyikan. Untuk mengisinya, minta pengurus membuka kunci dan kad papan anda akan muncul di sini.')
                                : fillFromBoard
                                ? ($store.ui.lang==='en'
                                    ? 'Nothing from your board for this day. A line appears here for each card you had In Progress or In Review — move a card on the board and it shows up.'
                                    : 'Tiada apa-apa dari papan anda untuk hari ini. Satu baris muncul di sini bagi setiap kad anda yang In Progress atau In Review — gerakkan kad di papan dan ia akan muncul.')
                                : ($store.ui.lang==='en' ? 'No lines yet for this day.' : 'Belum ada baris untuk hari ini.')"></span>
                        </div>
                    </template>
                    <template x-for="(r, i) in (rows[selected] || [])" :key="i">
                        <div class="uj-ts-row" :class="{ 'uj-ts-row--suggested': r.suggested }" :data-blank="isBlank(r) ? '1' : '0'"
                            style="padding:10px 0 8px;border-top:1px solid var(--hairline-soft);">
                            <div class="uj-ts-row-head" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                                {{-- The card's own title names the line; its classification
                                     (category · project · what-you-were-doing) sits under it in
                                     the muted size. It used to be the other way round — the line
                                     was labelled only by its classification, so a card with no
                                     category and no project rendered as an empty row. --}}
                                <span class="uj-ts-row-label" style="min-width:0;display:flex;align-items:flex-start;gap:10px;">
                                    <span style="width:8px;height:8px;border-radius:999px;flex:none;margin-top:5px;"
                                        :style="{ background: rowColour(i) }"></span>
                                    <span style="min-width:0;">
                                        <span style="display:block;font-size:12.5px;color:var(--ink);line-height:1.35;" x-text="rowTitle(r)"></span>
                                        <span x-show="rowLabel(r) && rowLabel(r) !== rowTitle(r)" x-cloak
                                            style="display:block;margin-top:2px;font-size:11px;color:var(--muted);line-height:1.35;"
                                            x-text="rowLabel(r)"></span>
                                    </span>
                                </span>
                                {{-- The unit lives IN the box. A bare number field next to a bare
                                     "100 / 100" left testers unsure whether it wanted percent or
                                     hours, and the aria-label names the line it belongs to. --}}
                                <span style="position:relative;flex:none;">
                                    <input type="text" inputmode="decimal"
                                        x-model="r.percentage" @input="clampPct(r)" @blur="save()" :disabled="!isEditable(selected)"
                                        :aria-label="($store.ui.lang==='en' ? 'Percent of the day for ' : 'Peratus hari untuk ') + rowTitle(r)"
                                        style="width:86px;height:36px;padding:0 26px 0 10px;text-align:right;border:1px solid var(--hairline);border-radius:8px;font-family:var(--font-mono);font-size:12.5px;font-variant-numeric:tabular-nums;color:var(--ink);background:#fff;outline:none;"
                                        :style="isBlank(r) && isEditable(selected) ? { borderColor:'var(--amber)', background:'#fffaf0' } : {}" />
                                    <span style="position:absolute;right:10px;top:50%;transform:translateY(-50%);font-family:var(--font-mono);font-size:12.5px;color:var(--muted);pointer-events:none;">%</span>
                                </span>
                                <button type="button" @click="openEditRow(i)" :disabled="!isEditable(selected)"
                                    class="uj-btn-ghost" style="height:36px;padding:0 10px;"
                                    :aria-label="($store.ui.lang==='en' ? 'Edit ' : 'Sunting ') + rowTitle(r)">&#9998;</button>
                                <button type="button" @click="removeRow(i); save()" :disabled="!isEditable(selected)"
                                    class="uj-btn-ghost" style="height:36px;padding:0 10px;color:var(--error);"
                                    :aria-label="($store.ui.lang==='en' ? 'Remove ' : 'Buang ') + rowTitle(r)">&times;</button>
                            </div>
                            {{-- The note this line carries is rich HTML written through the
                                 popup's Quill editor (see openEditRow()/confirmEntry()) — shown
                                 read-only here so its own list/bold markup renders instead of
                                 raw tags leaking into a plain input. Tap "Edit" to change it. --}}
                            <div class="uj-markdown" x-show="r.description" x-cloak x-html="r.description"
                                style="margin-top:8px;font-size:12px;padding:8px 10px;background:var(--canvas);border-radius:7px;"></div>

                            {{-- A line with no percentage says so, and blocks the week, instead of
                                 being dropped on the next save with nothing said. --}}
                            <div x-show="isBlank(r) && !needsCategory(r) && isEditable(selected)" x-cloak
                                style="margin-top:8px;font-size:11px;color:var(--amber-ink);"
                                x-text="$store.ui.lang==='en' ? 'Needs a percentage — how much of this day went here?' : 'Perlukan peratus — berapa banyak hari ini pergi ke sini?'"></div>

                            {{-- A card that arrived with nothing to cost it against. Answering it
                                 here only fixes this week's lines — the board is still where a
                                 card gets a permanent category — but it unblocks the week without
                                 leaving the screen. A manual row always has a category by the
                                 time it exists (openAddPicker()'s own category step asks it
                                 first), so this can only ever fire for a card. --}}
                            <div x-show="needsCategory(r) && isEditable(selected)" x-cloak
                                style="margin-top:8px;font-size:11px;color:var(--amber-ink);"
                                x-text="$store.ui.lang==='en'
                                    ? 'This card has no category — tap ✎ and pick one. Until then this line is not saved.'
                                    : 'Kad ini tiada kategori — ketik ✎ dan pilih satu. Sehingga itu baris ini tidak disimpan.'"></div>

                            {{-- The amount controls sit INSIDE the line they change, revealed by
                                 hovering or focusing that line. They used to be one strip pinned
                                 under the last row: it looked like it belonged to whichever row it
                                 sat under, and always acted on the last one. --}}
                            <div class="uj-ts-tools" x-show="isEditable(selected)" x-cloak
                                style="display:flex;align-items:center;gap:6px;margin-top:8px;flex-wrap:wrap;">
                                <span style="font-size:11px;color:var(--muted);margin-right:2px;"
                                    x-text="$store.ui.lang==='en' ? 'Set to' : 'Tetapkan'"></span>
                                <template x-for="pct in [100, 50, 25]" :key="pct">
                                    <button type="button" @click="r.percentage = pct; r.suggested = false; save()" class="uj-ts-pill"
                                        style="min-height:30px;padding:0 12px;border-radius:999px;border:1px solid var(--hairline);background:#fff;color:var(--body);font-family:var(--font-mono);font-size:11px;cursor:pointer;"
                                        x-text="pct + '%'"></button>
                                </template>
                                {{-- Names the amount and the line it lands on, and is absent when
                                     there is nothing left — the old day-level version set the last
                                     line to 0 whenever the day had already gone over 100%. --}}
                                <button type="button" x-show="remainder(selected) > 0" @click="giveRemainder(r)" class="uj-ts-pill"
                                    style="min-height:30px;padding:0 12px;border-radius:999px;border:1px solid var(--success);background:color-mix(in srgb, var(--success) 8%, #fff);color:var(--success-ink);font-size:11px;cursor:pointer;"
                                    x-text="($store.ui.lang==='en' ? 'Give it the ' : 'Beri baki ') + remainder(selected) + ($store.ui.lang==='en' ? '% left' : '%')"></button>
                            </div>
                        </div>
                    </template>

                    {{-- Manual mode's own way of starting a line — the board prefill's
                         equivalent of a card landing In Progress, except the staffer starts
                         it themselves. Absent in board mode: there, a line only ever arrives
                         from a card. --}}
                    <div x-show="isEditable(selected) && !fillFromBoard" x-cloak style="margin-top:12px;">
                        <button type="button" @click="openAddPicker()" class="uj-ts-add">
                            <span x-text="$store.ui.lang==='en' ? '+ Add what you worked on' : '+ Tambah apa yang anda kerjakan'"></span>
                        </button>
                    </div>

                    {{-- Cards struck off this day. Removing one sticks (it is saved with the
                         day), so a mis-tapped × needs a way back that is not a trip to the
                         board — this is it. --}}
                    <template x-if="dismissedFor(selected).length && isEditable(selected)">
                        <div style="margin-top:12px;padding-top:10px;border-top:1px dashed var(--hairline-soft);display:flex;flex-direction:column;gap:6px;">
                            <template x-for="d in dismissedFor(selected)" :key="d.work_item_id">
                                <div style="display:flex;align-items:center;gap:8px;font-size:11.5px;color:var(--muted);">
                                    <span style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"
                                        x-text="($store.ui.lang==='en' ? 'Removed: ' : 'Dibuang: ') + d.title"></span>
                                    <button type="button" @click="restoreRow(selected, d.work_item_id)" class="uj-btn-ghost"
                                        style="height:26px;padding:0 10px;font-size:11px;flex-shrink:0;">
                                        <span x-text="$store.ui.lang==='en' ? 'Restore' : 'Kembalikan'"></span>
                                    </button>
                                </div>
                            </template>
                        </div>
                    </template>

                    <div style="display:flex;gap:10px;margin-top:12px;flex-wrap:wrap;">
                        <button type="button" @click="copyPreviousDay()" x-show="previousWorkday(selected)"
                            :disabled="!isEditable(selected)" class="uj-btn-ghost" style="height:32px;padding:0 12px;font-size:12px;">
                            <span x-text="($store.ui.lang==='en' ? 'Same as ' : 'Sama seperti ') + dayName(previousWorkday(selected) || selected)"></span>
                        </button>
                    </div>
                </div>
            </template>
        </div>

        {{-- ---- Row overlay: what you were doing, how much of the day, and any notes.
             Project is shown, not asked — it rides in from the board card, and the card is
             where it is corrected. Category is the same, EXCEPT when the card never set one:
             then it is asked here, because otherwise the line can never be saved. Same shell
             (fixed backdrop, centred card) as partials/ticket-raise.blade.php, so every popup
             in the app opens the same way. ---- --}}
        <div x-show="picker.open" x-cloak class="uj-dialog-overlay"
             @click.self="closePicker()"
             @keydown.escape.window="if (picker.open) closePicker()"
             style="position:fixed;inset:0;z-index:200;padding:16px;background:rgba(31,30,26,.55);backdrop-filter:blur(2px);">
            <div role="dialog" aria-modal="true" aria-labelledby="ts-picker-title"
                 x-transition:enter="uj-overlay-enter" x-transition:enter-start="uj-overlay-from" x-transition:enter-end="uj-overlay-to"
                 x-transition:leave="uj-overlay-leave" x-transition:leave-start="uj-overlay-to" x-transition:leave-end="uj-overlay-from"
                 style="width:100%;max-width:clamp(420px,55vw,900px);margin:auto;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 24px 70px rgba(31,30,26,.30);display:flex;flex-direction:column;max-height:min(720px,88vh);">

                {{-- Header: back arrow (× on the first step, since Back closes the overlay
                     from there — see pickerAtFirstStep()), the question this step asks, and
                     the trail of what is already chosen so the staffer knows where they are. --}}
                <div style="display:flex;align-items:center;gap:8px;padding:16px 18px;border-bottom:1px solid var(--hairline);flex-shrink:0;">
                    <button type="button" x-ref="pickerCloseBtn" @click="pickerBack()" class="uj-btn-ghost"
                        :aria-label="pickerAtFirstStep() ? ($store.ui.lang==='en' ? 'Cancel' : 'Batal') : ($store.ui.lang==='en' ? 'Back a step' : 'Undur satu langkah')"
                        style="height:30px;width:30px;padding:0;flex-shrink:0;font-size:15px;line-height:1;"
                        x-text="pickerAtFirstStep() ? '×' : '←'"></button>
                    <div style="flex:1;min-width:0;">
                        {{-- tabindex=-1 + outline:none: a script-focus target only, so a screen
                             reader/keyboard user's position moves with each step instead of
                             silently dropping to <body> when x-if swaps out the focused option
                             row — see openEditRow()/pickerBack() in timesheet-capture.js,
                             which focus this whenever the overlay opens. --}}
                        <strong id="ts-picker-title" tabindex="-1" style="display:block;outline:none;font-size:10.5px;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:.04em;"
                            x-text="pickerStepTitle()"></strong>
                        <span class="uj-pill" x-show="pickerHeaderLabel()" x-cloak
                            style="display:inline-block;margin-top:2px;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;background:var(--hairline-soft);color:var(--muted);"
                            x-text="pickerHeaderLabel()"></span>
                    </div>
                </div>

                <div style="flex:1;min-height:0;overflow-y:auto;padding:14px 18px 18px;display:flex;flex-direction:column;gap:5px;">

                    {{-- Manual flow step 1: what kind of work was this. Every category is
                         offered — a category that requires a project goes to that step next,
                         a standalone one goes straight to the optional "what were you doing"
                         step (or details, when there is none). ---- --}}
                    <template x-if="picker.step === 'category'">
                        <div x-transition:enter="uj-ts-step-enter" x-transition:enter-start="uj-ts-step-enter-start" x-transition:enter-end="uj-ts-step-enter-end"
                            style="display:flex;flex-direction:column;gap:5px;">
                            <template x-for="c in categories" :key="c.id">
                                <div @click="pickCategory(c.id)" role="button" tabindex="0"
                                    @keydown.enter="pickCategory(c.id)" @keydown.space.prevent="pickCategory(c.id)"
                                    class="uj-ts-opt"
                                    style="display:flex;align-items:center;gap:8px;padding:11px 10px;border-radius:8px;border:1px solid var(--hairline-soft);">
                                    <span style="width:8px;height:8px;border-radius:999px;flex:none;" :style="{ background: categoryColour(c.id) }"></span>
                                    <span style="flex:1;font-size:12.5px;min-width:0;" x-text="categoryName(c)"></span>
                                    <span style="font-size:13px;color:var(--muted);flex-shrink:0;line-height:1;">&rsaquo;</span>
                                </div>
                            </template>
                        </div>
                    </template>

                    {{-- Manual flow step 2, only for a category that requires one. ---- --}}
                    <template x-if="picker.step === 'project'">
                        <div x-transition:enter="uj-ts-step-enter" x-transition:enter-start="uj-ts-step-enter-start" x-transition:enter-end="uj-ts-step-enter-end"
                            style="display:flex;flex-direction:column;gap:5px;">
                            <template x-for="p in pickerProjects()" :key="p.id">
                                <div @click="pickProject(p.id)" role="button" tabindex="0"
                                    @keydown.enter="pickProject(p.id)" @keydown.space.prevent="pickProject(p.id)"
                                    class="uj-ts-opt"
                                    style="display:flex;align-items:center;gap:8px;padding:11px 10px;border-radius:8px;border:1px solid var(--hairline-soft);">
                                    <span style="flex:1;font-size:12.5px;min-width:0;" x-text="p.name"></span>
                                    <span style="font-size:13px;color:var(--muted);flex-shrink:0;line-height:1;">&rsaquo;</span>
                                </div>
                            </template>
                        </div>
                    </template>

                    {{-- Manual flow step 3, optional — skipped entirely (see openAddPicker()/
                         pickCategory()/pickProject()) when there is no sub-pillar list at all.
                         The Skip row sits first: most lines don't need this tag, and putting
                         it at the top means it's never something to scroll past. ---- --}}
                    <template x-if="picker.step === 'sub'">
                        <div x-transition:enter="uj-ts-step-enter" x-transition:enter-start="uj-ts-step-enter-start" x-transition:enter-end="uj-ts-step-enter-end"
                            style="display:flex;flex-direction:column;gap:5px;">
                            <div @click="pickSub('')" role="button" tabindex="0"
                                @keydown.enter="pickSub('')" @keydown.space.prevent="pickSub('')"
                                class="uj-ts-opt"
                                style="display:flex;align-items:center;gap:8px;padding:11px 10px;border-radius:8px;border:1px dashed var(--hairline-soft);color:var(--muted);">
                                <span style="flex:1;font-size:12.5px;" x-text="$store.ui.lang==='en' ? 'Skip' : 'Langkau'"></span>
                            </div>
                            <template x-for="sp in subPillars" :key="sp.id">
                                <div @click="pickSub(sp.id)" role="button" tabindex="0"
                                    @keydown.enter="pickSub(sp.id)" @keydown.space.prevent="pickSub(sp.id)"
                                    class="uj-ts-opt"
                                    style="display:flex;align-items:center;gap:8px;padding:11px 10px;border-radius:8px;border:1px solid var(--hairline-soft);">
                                    <span style="flex:1;font-size:12.5px;min-width:0;" x-text="sp.name"></span>
                                </div>
                            </template>
                        </div>
                    </template>

                    {{-- What the staffer was doing, how much of the day it took, and any
                         notes — the three things a board card cannot answer for them. ---- --}}
                    <template x-if="picker.step === 'details'">
                        <div x-transition:enter="uj-ts-step-enter" x-transition:enter-start="uj-ts-step-enter-start" x-transition:enter-end="uj-ts-step-enter-end"
                            style="display:flex;flex-direction:column;gap:14px;">
                            {{-- The percentage is this step's one figure — the same 26px tabular
                                 mono weight the rest of the app reserves for "the one number a
                                 screen exists to report" (docs/DESIGN.md), not the small 13px
                                 row-editing size, so it reads as the decision this step asks for
                                 rather than a form field lost among buttons. --}}
                            {{-- Only for a card that reached the timesheet without a category.
                                 Required, not optional: the line cannot be saved without it.
                                 Picking it here also fills every other uncategorised line of the
                                 same card this week (applyCategory), so a card that ran Monday
                                 to Friday is answered once. --}}
                            <div x-show="picker.askCat" x-cloak>
                                <label style="display:block;font-size:12px;font-weight:600;color:var(--ink);margin-bottom:7px;"
                                    x-text="$store.ui.lang==='en' ? 'What kind of work was this? (this card has no category)' : 'Kerja jenis apa ini? (kad ini tiada kategori)'"></label>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <template x-for="c in categories" :key="c.id">
                                        <button type="button" @click="pickManualCategory(c.id)" class="uj-ts-pill"
                                            style="min-height:32px;padding:0 13px;border-radius:999px;font-size:12px;cursor:pointer;display:inline-flex;align-items:center;gap:7px;"
                                            :style="String(picker.pendingCat) === String(c.id)
                                                ? { border:'1px solid var(--success)', background:'color-mix(in srgb, var(--success) 8%, #fff)', color:'var(--success-ink)' }
                                                : { border:'1px solid var(--hairline)', background:'#fff', color:'var(--body)' }"
                                            :aria-pressed="String(picker.pendingCat) === String(c.id) ? 'true' : 'false'">
                                            <span style="width:8px;height:8px;border-radius:2px;flex:none;"
                                                :style="{ background: categoryColour(c.id) }"></span>
                                            <span x-text="categoryName(c)"></span>
                                        </button>
                                    </template>
                                </div>
                                <div x-show="!picker.pendingCat" x-cloak
                                    style="margin-top:7px;font-size:11px;color:var(--amber-ink);"
                                    x-text="$store.ui.lang==='en' ? 'Pick one, or this line is not saved.' : 'Pilih satu, atau baris ini tidak disimpan.'"></div>
                            </div>

                            {{-- The quick "what kind of work was this" tag, for a card row
                                 only — a manual row's sub-pillar is chosen in its own step
                                 before this one is ever reached (pickSub()), and edited by
                                 walking back to it (pickerBack()), not by a second control
                                 here. --}}
                            <div x-show="!picker.isManual && subPillars.length" x-cloak>
                                <label style="display:block;font-size:12px;font-weight:600;color:var(--ink);margin-bottom:7px;"
                                    x-text="$store.ui.lang==='en' ? 'What were you doing?' : 'Anda buat apa?'"></label>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <template x-for="sp in subPillars" :key="sp.id">
                                        <button type="button" @click="picker.pendingSub = (String(picker.pendingSub) === String(sp.id) ? '' : sp.id)"
                                            class="uj-ts-pill"
                                            style="min-height:32px;padding:0 13px;border-radius:999px;font-size:12px;cursor:pointer;"
                                            :style="String(picker.pendingSub) === String(sp.id)
                                                ? { border:'1px solid var(--success)', background:'color-mix(in srgb, var(--success) 8%, #fff)', color:'var(--success-ink)' }
                                                : { border:'1px solid var(--hairline)', background:'#fff', color:'var(--body)' }"
                                            :aria-pressed="String(picker.pendingSub) === String(sp.id) ? 'true' : 'false'"
                                            x-text="sp.name"></button>
                                    </template>
                                </div>
                            </div>

                            <div style="background:var(--canvas);border-radius:10px;padding:14px 16px;">
                                <label style="display:block;font-size:12px;font-weight:600;color:var(--ink);margin-bottom:9px;"
                                    x-text="$store.ui.lang==='en' ? 'Percentage of the day' : 'Peratus hari'"></label>
                                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                                    <span style="position:relative;display:inline-block;flex-shrink:0;">
                                        <input type="text" inputmode="decimal" x-model="picker.pendingPct" @input="clampPickerPct()"
                                            :aria-label="$store.ui.lang==='en' ? 'Percentage of the day' : 'Peratus hari'"
                                            style="width:118px;height:52px;padding:0 32px 0 14px;text-align:right;border:1px solid var(--hairline);border-radius:10px;font:600 26px/1 var(--font-mono);font-variant-numeric:tabular-nums;color:var(--ink);background:#fff;outline:none;" />
                                        <span style="position:absolute;right:14px;top:50%;transform:translateY(-50%);font:600 18px/1 var(--font-mono);color:var(--muted);pointer-events:none;">%</span>
                                    </span>
                                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                        <template x-for="pct in [100, 50, 25]" :key="pct">
                                            <button type="button" @click="picker.pendingPct = pct" class="uj-ts-pill"
                                                style="min-height:30px;padding:0 12px;border-radius:999px;font-family:var(--font-mono);font-size:11px;cursor:pointer;"
                                                :style="picker.pendingPct == pct
                                                    ? { border:'1px solid var(--success)', background:'color-mix(in srgb, var(--success) 8%, #fff)', color:'var(--success-ink)' }
                                                    : { border:'1px solid var(--hairline)', background:'#fff', color:'var(--body)' }"
                                                x-text="pct + '%'"></button>
                                        </template>
                                        <button type="button" x-show="remainder(selected) > 0" @click="picker.pendingPct = remainder(selected)" class="uj-ts-pill"
                                            style="min-height:30px;padding:0 12px;border-radius:999px;font-size:11px;cursor:pointer;"
                                            :style="picker.pendingPct == remainder(selected)
                                                ? { border:'1px solid var(--success)', background:'color-mix(in srgb, var(--success) 8%, #fff)', color:'var(--success-ink)' }
                                                : { border:'1px solid var(--hairline)', background:'#fff', color:'var(--body)' }"
                                            x-text="($store.ui.lang==='en' ? 'Give it the ' : 'Beri baki ') + remainder(selected) + ($store.ui.lang==='en' ? '% left' : '%')"></button>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <label style="display:block;font-size:12px;font-weight:600;color:var(--ink);margin-bottom:7px;"
                                    x-text="$store.ui.lang==='en' ? 'Notes (optional)' : 'Nota (pilihan)'"></label>
                                <div class="uj-ql" x-init="mountQuillEditor($el)"></div>
                            </div>

                            <button type="button" @click="confirmEntry()" class="uj-btn-primary" style="height:42px;font-size:13px;">
                                <span x-text="picker.editingIndex != null
                                    ? ($store.ui.lang==='en' ? 'Save changes' : 'Simpan perubahan')
                                    : ($store.ui.lang==='en' ? 'Add entry' : 'Tambah entri')"></span>
                            </button>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        {{-- ---- Week at a glance: dots + weekend toggle. Day-to-day nav lives in the date sheet. ---- --}}
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:18px;padding-top:14px;border-top:1px solid var(--hairline-soft);">
            <div style="display:flex;gap:14px;align-items:flex-end;">
                <template x-for="d in dayDates()" :key="d">
                    <button type="button" @click="select(d)" :disabled="isOffDay(d)"
                        style="background:none;border:0;padding:0;text-align:center;min-width:20px;"
                        :style="isOffDay(d) ? { cursor:'default', opacity:.3 } : (isFuture(d) ? { cursor:'pointer', opacity:.5 } : { cursor:'pointer' })">
                        <div style="height:14px;display:flex;align-items:center;justify-content:center;">
                            <template x-if="isFullyLocked(d)"><span style="font-size:12px;color:var(--muted);">&#128274;</span></template>
                            {{-- Submitted/approved/returned days show a small glyph instead of the
                                 state dot, so the strip reads submit status at a glance. --}}
                            <template x-if="!isFullyLocked(d) && dayStatus(d) === 'submitted'"><span style="font-size:12px;color:var(--amber-ink);">&#10003;</span></template>
                            <template x-if="!isFullyLocked(d) && dayStatus(d) === 'approved'"><span style="font-size:12px;color:var(--success-ink);">&#10003;</span></template>
                            <template x-if="!isFullyLocked(d) && dayStatus(d) === 'returned'"><span style="font-size:12px;color:var(--error);">&#10003;</span></template>
                            <template x-if="!isFullyLocked(d) && !['submitted','approved','returned'].includes(dayStatus(d))">
                                <span :style="{
                                    width: d === selected ? '13px' : '11px', height: d === selected ? '13px' : '11px',
                                    borderRadius:'50%', display:'inline-block',
                                    background: { empty:'var(--hairline)', partial:'var(--amber)', done:'var(--success)', over:'var(--error)', locked:'var(--muted)', future:'var(--hairline-soft)' }[dayState(d)],
                                    boxShadow: d === selected ? '0 0 0 3px var(--red-tint)' : 'none',
                                }"></span>
                            </template>
                        </div>
                        <div style="font-size:11px;margin-top:5px;" :style="d === selected ? { color:'var(--ink)', fontWeight:600 } : { color:'var(--muted)' }">
                            <span x-show="isPartlyLocked(d) && locked[d].source !== 'holiday'" x-cloak style="font-size:9px;">&#189;</span><span x-text="dayName(d)"></span>
                        </div>
                    </button>
                </template>
            </div>
            {{-- Base runs Monday through the last working day of the company's week (6 on a
                 TOT week or for a Saturday-working company); the toggle reaches Sunday and back. --}}
            <button type="button" @click="days = (days === 7 ? baseDays() : 7)" class="uj-btn-ghost" style="height:30px;padding:0 11px;font-size:12px;">
                <span x-text="days !== 7 ? ($store.ui.lang==='en' ? 'Show weekend' : 'Papar hujung minggu') : ($store.ui.lang==='en' ? 'Hide weekend' : 'Sembunyi hujung minggu')"></span>
            </button>
        </div>
        <div style="display:flex;gap:14px;align-items:center;margin-top:11px;font-size:11px;color:var(--muted);flex-wrap:wrap;">
            <span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:var(--success);"></span> <span x-text="$store.ui.lang==='en' ? '100% done' : '100% siap'">100% done</span></span>
            <span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:var(--amber);"></span> <span x-text="$store.ui.lang==='en' ? 'in progress' : 'sedang jalan'">in progress</span></span>
            <span>&#128274; <span x-text="$store.ui.lang==='en' ? 'on leave / holiday' : 'cuti / kelepasan'">on leave / holiday</span></span>
        </div>

        {{-- ---- Footer: save / submit ---- --}}
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:18px;flex-wrap:wrap;">
            <div style="font-size:12px;flex:1;min-width:200px;">
                {{-- blockingMessage() picks its own sentence: a day over 100% is told it went
                     over, a day holding an uncosted line is told that, and only a genuinely
                     unfinished day reads "not at 100% yet". The one message used to say
                     "not at 100% yet" for all three, including a day sitting at 140%. --}}
                <span x-show="!weekComplete()"
                    :style="{ color: overDays().length ? 'var(--error)' : 'var(--amber-ink)' }"
                    x-text="blockingMessage()"></span>
                <span x-show="weekComplete() && savedAt" style="color:var(--muted);" x-text="($store.ui.lang==='en' ? 'Saved ' : 'Disimpan ') + savedAt"></span>
            </div>
            <div style="display:flex;gap:8px;">
                <button type="button" @click="save(false, true)" :disabled="readonly || saving" class="uj-btn-ghost" style="height:40px;padding:0 18px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Save draft' : 'Simpan draf'">Save draft</span></button>
                {{-- One primary button at a time: Submit day through the week, Submit week once the
                     week's cutoff has passed. A day with no lines still needs its own reason, and a
                     returned day its own resubmit, so those keep Submit day even at week end. --}}
                <button type="button" id="ts-submit-day-btn" x-show="!weekEndReached() || dayState(selected) === 'empty' || dayStatus(selected) === 'returned'" @click="submitDay(selected)" :disabled="!canSubmitDay(selected) || readonly || saving || submittingDay"
                    :style="(!canSubmitDay(selected) || readonly) ? { opacity:'.5', cursor:'not-allowed' } : {}"
                    class="uj-btn-primary" style="height:40px;padding:0 18px;font-size:13px;"><span x-text="submitDayLabel()">Submit day</span></button>
                <button type="button" id="ts-submit-btn" x-show="weekEndReached() && dayState(selected) !== 'empty' && dayStatus(selected) !== 'returned'" @click="openReview()" :disabled="!weekComplete() || readonly || saving"
                    :style="(!weekComplete() || readonly) ? { opacity:'.5', cursor:'not-allowed' } : {}"
                    class="uj-btn-primary" style="height:40px;padding:0 18px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Submit week' : 'Hantar minggu'">Submit week</span></button>
            </div>
        </div>

        {{-- Inline zero-hour reason box, opened by Submit day on a day with no lines. ---- --}}
        <div x-show="dayReasonOpen" x-cloak style="margin-top:10px;padding:12px;border:1px solid var(--hairline);border-radius:10px;background:var(--canvas);">
            <label style="display:block;font-size:11.5px;font-weight:600;color:var(--ink);margin-bottom:6px;"
                x-text="$store.ui.lang==='en' ? 'Why no lines today?' : 'Kenapa tiada baris hari ini?'"></label>
            <textarea x-model="dayReason" rows="2"
                :placeholder="$store.ui.lang==='en' ? 'No allocation, training, offsite…' : 'Tiada peruntukan, latihan, luar pejabat…'"
                style="width:100%;padding:8px 10px;border:1px solid var(--hairline);border-radius:8px;font-size:12.5px;font-family:inherit;resize:vertical;outline:none;"></textarea>
            <div style="display:flex;gap:8px;margin-top:8px;">
                <button type="button" @click="submitDay(selected)" :disabled="!dayReason.trim() || submittingDay" class="uj-btn-primary" style="height:34px;padding:0 14px;font-size:12.5px;">
                    <span x-text="$store.ui.lang==='en' ? 'Confirm' : 'Sahkan'">Confirm</span>
                </button>
                <button type="button" @click="dayReasonOpen = false; dayReason = ''" class="uj-btn-ghost" style="height:34px;padding:0 14px;font-size:12.5px;">
                    <span x-text="$store.ui.lang==='en' ? 'Cancel' : 'Batal'">Cancel</span>
                </button>
            </div>
        </div>
        <div x-show="error" x-cloak style="margin-top:8px;font-size:12px;color:var(--error);white-space:pre-line;" x-text="error"></div>

        {{-- ---- Date sheet: jump to any day in the week, or to another week ---- --}}
        <div x-show="sheetOpen" x-cloak @click.self="sheetOpen = false"
             style="position:absolute;inset:0;z-index:60;background:transparent;display:flex;align-items:center;justify-content:center;padding:16px;">
            <div style="background:#fff;border:1px solid var(--hairline);border-radius:14px;width:100%;max-width:420px;padding:18px;box-shadow:0 14px 40px rgba(0,0,0,.18);">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;">
                    <strong style="font-size:14px;"><span x-text="$store.ui.lang==='en' ? 'Go to a day' : 'Pergi ke hari'">Go to a day</span></strong>
                    <button type="button" @click="sheetOpen = false" class="uj-btn-ghost" style="height:28px;width:28px;padding:0;font-size:15px;" :aria-label="$store.ui.lang==='en' ? 'Close' : 'Tutup'">&times;</button>
                </div>

                <div style="display:flex;gap:7px;flex-wrap:wrap;">
                    <template x-for="d in dayDates()" :key="d">
                        <button type="button" @click="if (! isOffDay(d)) { select(d); sheetOpen = false; }" :disabled="isOffDay(d)"
                            style="flex:1;min-width:52px;border-radius:9px;padding:8px 4px;text-align:center;background:#fff;"
                            :style="{
                                border: d === selected ? '2px solid var(--red)' : '1px solid var(--hairline)',
                                color: d === selected ? 'var(--red)' : (isOffDay(d) ? 'var(--muted)' : (isFuture(d) ? 'var(--muted)' : 'var(--ink)')),
                                cursor: isOffDay(d) ? 'default' : 'pointer',
                                opacity: isOffDay(d) ? .4 : (isFuture(d) ? .7 : 1),
                            }">
                            <div style="font-size:11px;color:var(--muted);" x-text="dayName(d)"></div>
                            <template x-if="isFullyLocked(d)"><span style="font-size:12px;">&#128274;</span></template>
                            <template x-if="!isFullyLocked(d)"><span style="font-size:13px;font-family:var(--font-mono);" x-text="Number(d.slice(8, 10))"></span></template>
                        </button>
                    </template>
                </div>

                <div style="border-top:1px solid var(--hairline);margin:16px 0 12px;"></div>

                <div style="font-size:12px;color:var(--muted);margin-bottom:8px;"><span x-text="$store.ui.lang==='en' ? 'Or jump to a whole week' : 'Atau lompat ke satu minggu'">Or jump to a whole week</span></div>
                <div style="display:flex;gap:8px;align-items:center;">
                    @if ($prevWeekDisabled)
                        <span aria-disabled="true" class="uj-btn-ghost" style="height:38px;width:38px;padding:0;display:inline-flex;align-items:center;justify-content:center;opacity:.4;cursor:not-allowed;">&larr;</span>
                    @else
                        <a href="{{ route('app.screen', ['screen' => 'timesheets', 'week' => $prevWeekStart]) }}" class="uj-btn-ghost" style="height:38px;width:38px;padding:0;display:inline-flex;align-items:center;justify-content:center;">&larr;</a>
                    @endif
                    <form method="get" action="{{ route('app.screen', 'timesheets') }}" style="flex:1;">
                        <input type="date" name="week" value="{{ $weekStart }}" onchange="this.form.submit()" style="width:100%;height:38px;padding:0 10px;border:1px solid var(--hairline);border-radius:9px;font-size:13px;outline:none;" />
                    </form>
                    <a href="{{ route('app.screen', ['screen' => 'timesheets', 'week' => $nextWeekStart]) }}" class="uj-btn-ghost" style="height:38px;width:38px;padding:0;display:inline-flex;align-items:center;justify-content:center;">&rarr;</a>
                </div>

                <div style="margin-top:14px;font-size:11.5px;color:var(--muted);line-height:1.5;">
                    <span x-text="$store.ui.lang==='en' ? 'Locked days (on leave, public holiday) are filled in for you and can\'t be edited.' : 'Hari dikunci (cuti, hari kelepasan) sudah diisi untuk anda dan tidak boleh disunting.'"></span>
                </div>
            </div>
        </div>
        </div>

        {{-- ===================== REVIEW: full-page pre-submit check =====================
             Not a dialog: no backdrop, no aria-modal, no focus trap. Replaces the whole
             Record pane (tab bar and old Submit button included) so there is only ever one
             submit path on screen. ---- --}}
        <div x-show="$store.tsReview.open" x-cloak
             x-transition:enter="uj-overlay-enter" x-transition:enter-start="uj-overlay-from" x-transition:enter-end="uj-overlay-to"
             x-transition:leave="uj-overlay-leave" x-transition:leave-start="uj-overlay-to" x-transition:leave-end="uj-overlay-from">
            <button type="button" @click="history.back()" class="uj-btn-ghost" style="height:32px;padding:0 10px;font-size:13px;margin-bottom:10px;">
                <span x-text="$store.ui.lang==='en' ? '← Back to editing' : '← Kembali sunting'">&larr; Back to editing</span>
            </button>
            <h2 id="ts-review-title" tabindex="-1" style="outline:none;font-size:18px;font-weight:600;margin:0 0 3px;">
                <span x-text="$store.ui.lang==='en' ? 'Review before you submit' : 'Semak sebelum hantar'">Review before you submit</span>
            </h2>
            <div style="font-size:12.5px;color:var(--muted);margin-bottom:18px;">{{ $weekStartC->format('j M') }} &ndash; {{ $weekStartC->copy()->addDays(4)->format('j M Y') }} &middot; <span x-text="$store.ui.lang==='en' ? 'every working day filled' : 'setiap hari bekerja penuh'"></span></div>

            <div id="ts-review-summary" style="background:var(--shelf,#ece9e1);border:1px solid var(--shelf-line,#ddd9cf);border-radius:14px;padding:16px;margin-bottom:20px;">
                <div style="display:flex;align-items:baseline;justify-content:space-between;margin-bottom:10px;">
                    <span style="font-size:20px;font-weight:600;font-family:var(--font-mono);"
                        x-text="Math.round(reviewDays().reduce((s,d)=>s+Math.min(dayTotal(d),capacityFor(d)),0) / Math.max(1, reviewDays().reduce((s,d)=>s+capacityFor(d),0)) * 100) + '%'">0%</span>
                    <span style="font-size:12px;color:var(--body);" x-text="$store.ui.lang==='en' ? 'of the week allocated' : 'daripada minggu diperuntukkan'"></span>
                </div>
                <div aria-hidden="true" style="display:flex;height:9px;border-radius:999px;overflow:hidden;gap:2px;margin-bottom:10px;">
                    <template x-for="b in categoryTotals()" :key="b.key">
                        <div :style="{ width: b.pct + '%', background: b.colour }"></div>
                    </template>
                </div>
                <div style="display:flex;gap:14px;flex-wrap:wrap;">
                    <template x-for="b in categoryTotals()" :key="b.key">
                        <div style="display:flex;align-items:center;gap:6px;font-size:11px;color:var(--body);">
                            <span style="width:8px;height:8px;border-radius:2px;flex-shrink:0;" :style="{ background: b.colour }"></span>
                            <span x-text="b.label + ' · ' + b.pct + '%'"></span>
                        </div>
                    </template>
                </div>
            </div>
            <div id="ts-review-days" style="display:flex;flex-direction:column;gap:14px;">
                <template x-for="d in reviewDays()" :key="d">
                    <div style="border:1px solid var(--hairline);border-radius:12px;padding:12px 15px;">
                        <div style="display:flex;align-items:baseline;justify-content:space-between;margin-bottom:6px;">
                            <span style="font-size:13px;font-weight:700;" x-text="dayLong(d)"></span>
                            <span style="font-size:12.5px;font-family:var(--font-mono);font-weight:600;color:var(--success-ink,#1f8a65);" x-text="dayPercentOfCapacity(d) + '%'"></span>
                        </div>
                        <template x-if="locked[d]">
                            <div style="display:flex;align-items:flex-start;gap:10px;padding:8px 0;border-top:1px solid var(--hairline-soft);">
                                <span aria-hidden="true" style="font-size:11px;color:var(--muted);margin-top:2px;">&#128274;</span>
                                <div style="flex:1;font-size:12.5px;font-weight:600;" x-text="locked[d].label"></div>
                                <div style="font-size:13px;font-family:var(--font-mono);font-weight:600;" x-text="lockedPct(d) + '%'"></div>
                            </div>
                        </template>
                        <template x-for="(r, i) in (isFullyLocked(d) ? [] : (rows[d] || []))" :key="i">
                            <div style="display:flex;align-items:flex-start;gap:10px;padding:8px 0;border-top:1px solid var(--hairline-soft);">
                                <span :style="{ background: categoryColour(r.category_id) }" style="width:8px;height:8px;border-radius:2px;margin-top:4px;flex-shrink:0;"></span>
                                <div style="flex:1;min-width:0;">
                                    <div style="font-size:12.5px;font-weight:600;" x-text="rowLabel(r)"></div>
                                    <div class="uj-markdown" x-show="r.description" style="font-size:11.5px;margin-top:2px;" x-html="r.description"></div>
                                </div>
                                <div style="font-size:13px;font-family:var(--font-mono);font-weight:600;" x-text="(parseFloat(r.percentage)||0) + '%'"></div>
                            </div>
                        </template>
                    </div>
                </template>
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:22px;padding-top:16px;border-top:1px solid var(--hairline);flex-wrap:wrap;">
                <div style="font-size:12px;flex:1;min-width:200px;">
                    <span x-show="!weekComplete()" :style="{ color: overDays().length ? 'var(--error)' : 'var(--amber-ink)' }" x-text="blockingMessage()"></span>
                </div>
                <div style="display:flex;gap:8px;">
                    <button type="button" @click="history.back()" :disabled="saving" class="uj-btn-ghost" style="height:40px;padding:0 18px;font-size:13px;">
                        <span x-text="$store.ui.lang==='en' ? 'Back to editing' : 'Kembali sunting'">Back to editing</span>
                    </button>
                    <button type="button" id="ts-confirm-submit-btn" @click="save(true)" :disabled="!weekComplete() || readonly || saving"
                        :style="(!weekComplete() || readonly || saving) ? { opacity:'.5', cursor:'not-allowed' } : {}"
                        class="uj-btn-primary" style="height:40px;padding:0 18px;font-size:13px;">
                        <span x-text="saving ? ($store.ui.lang==='en' ? 'Submitting…' : 'Menghantar…') : ($store.ui.lang==='en' ? 'Confirm & submit' : 'Sahkan & hantar')">Confirm &amp; submit</span>
                    </button>
                </div>
            </div>
            <div x-show="error" x-cloak style="margin-top:8px;font-size:12px;color:var(--error);white-space:pre-line;" x-text="error"></div>
        </div>
    </div>
    </div>

    <div x-show="tab==='review'" x-cloak role="tabpanel">
        @include('partials.timesheet-weeks', [
            'weeks' => $myWeeks,
            'baseUrl' => route('app.screen', ['screen' => 'timesheets']),
        ])
    </div>{{-- /tab=review panel --}}
</div>{{-- /tab root --}}
@endsection
