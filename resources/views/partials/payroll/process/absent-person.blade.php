{{-- One person in the absent list: a short row (name, department, days left or ✓ Done, See leave), and their days when open.
     Inside the absentLeave() scope, with p from the x-for. --}}
<div style="border-top:1px solid var(--hairline-soft);" class="pw-absent-person">
    <div style="display:flex;align-items:center;gap:6px;padding-right:10px;">
        <button type="button" class="pw-absent-row" @click="absentToggle(p)" :aria-expanded="absentExpanded(p)" :aria-controls="'pw-days-' + p.id">
            <svg class="pw-absent-chev" :data-open="absentExpanded(p) ? '' : null" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
            <span class="pw-absent-who">
                <span style="font-weight:500;color:var(--ink);" x-text="p.name"></span>
                <span style="font-size:12px;color:var(--muted);" x-text="[p.staff_id, p.department].filter(Boolean).join(' · ')"></span>
                <span x-show="p.no_clock" style="font-size:12px;color:var(--muted);" x-text="'· ' + t('No clock in at all this month', 'Tiada clock in langsung bulan ini')"></span>
                <span x-show="p.has_roster" style="font-size:12px;color:var(--muted);" :title="t('Days are listed by the company work week, not the roster: check the roster before ticking.', 'Hari disenaraikan mengikut minggu kerja syarikat, bukan jadual syif: semak jadual sebelum menanda.')" x-text="'· ' + t('Has a shift roster', 'Ada jadual syif')"></span>
            </span>
            <span x-show="absentLateCount(p)" style="font-size:12px;color:var(--muted);white-space:nowrap;" x-text="t(absentLateCount(p) + ' late', absentLateCount(p) + ' lewat')"></span>
            <span x-show="! absentDone(p)" class="pw-absent-state" style="color:var(--ink);" x-text="t(absentOpenDays(p).length + ' days left', absentOpenDays(p).length + ' hari belum')"></span>
            <span x-show="absentDone(p)" class="pw-absent-state" style="color:#1f7a4d;" x-text="'✓ ' + t('Done', 'Selesai')"></span>
        </button>
        <button type="button" class="pw-absent-leave" @click="openLeave(p, $el)" :title="t('See leave', 'Lihat cuti')" :aria-label="t('See leave for ', 'Lihat cuti ') + p.name">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>
        </button>
    </div>
    {{-- The person's payroll month as a calendar (SPEC-20261229-decided-days 16 to 22), loaded when the row opens. Days without
         clock in take a tick; every other day is quiet context from the attendance report. A short summary sits beside it. --}}
    <div x-show="absentExpanded(p)" x-effect="absentExpanded(p) && absentCalLoad(p)" :id="'pw-days-' + p.id" class="pw-absent-days" style="padding:0 14px 12px 34px;">
        <div class="pw-cal-wrap">
            <div class="pw-cal" role="grid" :aria-label="t('Days of ', 'Hari dalam ') + reviewMonth(period) + ', ' + p.name">
                <div class="pw-cal-row" role="row">
                    <template x-for="w in absentWeekdays()" :key="w"><span class="pw-cal-wd" role="columnheader" x-text="w"></span></template>
                </div>
                <template x-for="(week, wi) in absentWeeks()" :key="'w' + wi">
                    <div class="pw-cal-row" role="row">
                        <template x-for="(date, di) in week" :key="'c' + wi + di">
                            <div role="gridcell" class="pw-cal-slot">
                                <template x-if="date && absentListed(p, date)">
                                    @include('partials.payroll.process.absent-cal-day')
                                </template>
                                <template x-if="date && ! absentListed(p, date)">
                                    <div class="pw-cal-day" data-quiet :data-s="absentCalDay(p, date).s" :title="absentQuietText(p, date)" :data-picked="absentPick[p.id] === date ? '' : null"
                                         :tabindex="absentQuietWord(p, date) ? 0 : null" @click="absentQuietWord(p, date) && (absentPick[p.id] = date)" @focus="absentPick[p.id] = date">
                                        <span class="pw-cal-num" x-text="+date.slice(8)"></span>
                                        <span class="pw-cal-word" x-text="absentQuietWord(p, date)"></span>
                                        <span class="pw-cal-sym" aria-hidden="true" x-text="absentQuietSym(p, date)"></span>
                                        <span class="pw-sr" x-text="absentQuietText(p, date)"></span>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
            <div class="pw-cal-side">
                <div x-show="absentShownTickable(p).length"><label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-size:12.5px;line-height:1;font-weight:500;">
                    <input type="checkbox" :checked="absentAllOn([p])" @change="absentTickAll([p], $event.target.checked)" style="accent-color:var(--red);margin:0;">
                    <span x-text="t('Select all days to decide', 'Pilih semua hari belum diputuskan') + ' (' + absentShownTickable(p).length + ')'"></span>
                </label></div>
                <div style="display:flex;gap:4px 14px;flex-wrap:wrap;font-size:12.5px;">
                    <span><b style="color:var(--red);">✕</b> <span x-text="absentCountOf(p, 'unpaid') + ' ' + t('unpaid', 'tanpa gaji')"></span></span>
                    <span><b style="color:#1f7a4d;">✓</b> <span x-text="absentCountOf(p, 'paid') + ' ' + t('paid', 'bergaji')"></span></span>
                </div>
                <template x-for="r in absentRemarks(p)" :key="r[0]">
                    <div style="font-size:12px;color:var(--muted);overflow-wrap:anywhere;" x-text="'“' + r[0] + '” × ' + r[1]"></div>
                </template>
                {{-- The chosen day in words: what a phone cell has no room for, and Change for a decided day. --}}
                <div x-show="absentPick[p.id]" role="status" class="pw-cal-detail">
                    <span x-text="absentPick[p.id] ? (absentPicked(p) ? absentDayName(p, absentPicked(p)) : absentQuietText(p, absentPick[p.id])) : ''"></span>
                    <template x-if="absentPicked(p) && ! absentIsOpen(p, absentPicked(p))">
                        <button type="button" class="pw-absent-change" style="opacity:1;margin-left:6px;" @click.prevent="absentChange(p, absentPicked(p), $el)" @keydown.enter.prevent.stop="absentChange(p, absentPicked(p), $el)"
                                :aria-label="t('Change the decision for ' + absentDay(absentPicked(p).date), 'Ubah keputusan untuk ' + absentDay(absentPicked(p).date))" x-text="t('Change', 'Ubah')"></button>
                    </template>
                </div>
                <div x-show="absentCal[p.id]?.error" style="font-size:12px;color:var(--error);" x-text="t('Could not load the other days of the month.', 'Hari lain dalam bulan ini tidak dapat dimuatkan.')"></div>
            </div>
        </div>
        {{-- The legend in the cells' own looks; colour is never the only sign. --}}
        <div class="pw-cal-legend" aria-hidden="true">
            <span><i class="pw-cal-key" data-k="open"></i><span x-text="t('to decide', 'belum')"></span></span>
            <span><i class="pw-cal-key" data-k="paid">✓</i><span x-text="t('paid', 'bergaji')"></span></span>
            <span><i class="pw-cal-key" data-k="unpaid">✕</i><span x-text="t('unpaid', 'tanpa gaji')"></span></span>
            <span><i class="pw-cal-key">•</i><span x-text="t('present', 'hadir')"></span></span>
            <span><i class="pw-cal-key" data-k="late">45m</i><span x-text="t('late (no decision needed)', 'lewat (tiada keputusan)')"></span></span>
            <span><i class="pw-cal-key" x-text="t('L', 'C')"></i><span x-text="t('leave', 'cuti')"></span></span>
            <span><i class="pw-cal-key" x-text="t('PH', 'CU')"></i><span x-text="t('public holiday', 'cuti umum')"></span></span>
            <span><i class="pw-cal-key" data-k="off"></i><span x-text="t('day off', 'hari rehat')"></span></span>
        </div>
    </div>
</div>
