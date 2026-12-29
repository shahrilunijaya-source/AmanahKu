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
            <span x-show="! absentDone(p)" class="pw-absent-state" style="color:var(--ink);" x-text="t(absentOpenDays(p).length + ' days left', absentOpenDays(p).length + ' hari belum')"></span>
            <span x-show="absentDone(p)" class="pw-absent-state" style="color:#1f7a4d;" x-text="'✓ ' + t('Done', 'Selesai')"></span>
        </button>
        <button type="button" class="pw-absent-leave" @click="openLeave(p, $el)" :title="t('See leave', 'Lihat cuti')" :aria-label="t('See leave for ', 'Lihat cuti ') + p.name">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>
        </button>
    </div>
    <div x-show="absentExpanded(p)" :id="'pw-days-' + p.id" class="pw-absent-days" style="padding:0 14px 12px 34px;">
        <div x-show="absentShownTickable(p).length" style="margin-bottom:8px;"><label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-size:12.5px;line-height:1;">
            <input type="checkbox" :checked="absentAllOn([p])" @change="absentTickAll([p], $event.target.checked)" style="accent-color:var(--red);margin:0;">
            <span x-text="t('Select all', 'Pilih semua') + ' (' + absentShownTickable(p).length + ')'"></span>
        </label></div>
        <div class="pw-absent-grid">
            <template x-for="d in absentShownDays(p)" :key="d.date">
                @include('partials.payroll.process.absent-day', ['person' => 'p'])
            </template>
        </div>
    </div>
</div>
