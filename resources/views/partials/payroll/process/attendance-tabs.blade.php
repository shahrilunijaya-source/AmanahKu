{{-- Reading tabs beside the absent list (SPEC-20261229-payroll-attendance-tabs): the attendance report's lenses for the
     run's people and month. Read only: nothing here cuts pay or blocks the run. Runs inside absentLeave(). --}}
<div class="uj-seg" role="tablist" :aria-label="t('Attendance', 'Kehadiran')" style="flex-wrap:wrap;width:fit-content;max-width:100%;margin-bottom:14px;">
    @foreach ([['absent', 'Absent', 'Tak hadir'], ['late', 'Late', 'Lewat'], ['short', 'Short hours', 'Kurang jam'], ['miss', 'No clock-out', 'Tiada clock-out'], ['remark', 'With remark', 'Ada catatan']] as [$lens, $en, $ms])
        <button type="button" role="tab" :aria-selected="attTab === '{{ $lens }}' ? 'true' : 'false'" :data-on="attTab === '{{ $lens }}' ? '' : null" @click="attOpen('{{ $lens }}')">
            <span x-text="t(@js($en), @js($ms))">{{ $en }}</span>&nbsp;<span style="font-family:var(--font-mono);" x-text="'(' + (attCount('{{ $lens }}') ?? '…') + ')'"></span>
        </button>
    @endforeach
</div>
<div x-show="attTab !== 'absent'" role="tabpanel">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
        <div style="font-size:12.5px;color:var(--muted);" x-text="t('To read only: nothing here cuts pay or holds up the run. Only undecided absent days do.', 'Untuk dibaca sahaja: tiada apa di sini memotong gaji atau menahan run. Hanya hari tak hadir yang belum diputuskan.')"></div>
        <a :href="attReportUrl(attTab)" target="_blank" rel="noopener" class="pw-fixlink" x-text="t('Open Attendance Report', 'Buka Laporan Kehadiran') + ' ↗'"></a>
    </div>
    <input type="search" x-model="attQ" @input="attPage = 1" :placeholder="t('Search...', 'Cari...')" :aria-label="t('Search staff', 'Cari staf')" class="pw-input uj-field" style="height:36px;font-size:13px;margin-bottom:8px;" />
    <div x-show="att.loading && ! att.rows[attTab]" role="status" style="font-size:12.5px;color:var(--muted);padding:10px 0;" x-text="t('Checking attendance...', 'Menyemak kehadiran...')"></div>
    <div x-show="att.error" role="alert" style="font-size:12.5px;color:var(--error);padding:10px 0;" x-text="t('Could not load attendance. Open the tab again to retry.', 'Kehadiran tidak dapat dimuatkan. Buka tab sekali lagi untuk cuba semula.')"></div>
    <div x-show="att.rows[attTab]">
        <template x-for="r in attPageRows()" :key="r.id + r.date">
            <div style="display:flex;flex-wrap:wrap;gap:4px 16px;padding:9px 2px;border-top:1px solid var(--hairline-soft);font-size:12.5px;">
                <div style="flex:0 0 230px;max-width:100%;">
                    <button type="button" class="pw-absent-name" @click="openLeave(r, $el)" :title="t('See leave', 'Lihat cuti')" style="display:block;text-align:left;background:none;padding:0;font-weight:500;color:var(--ink);font-size:13px;cursor:pointer;"><span x-text="r.name"></span></button>
                    <div style="font-size:11.5px;color:var(--muted);" x-text="[r.staff_id, r.department].filter(Boolean).join(' · ')"></div>
                </div>
                <div style="flex:1 1 300px;display:flex;flex-wrap:wrap;gap:4px 14px;align-items:baseline;color:var(--ink);">
                    <span style="font-weight:500;min-width:96px;" x-text="absentDay(r.date)"></span>
                    <span style="font-family:var(--font-mono);" x-text="t('In', 'Masuk') + ' ' + (r.in || '–') + ' · ' + t('Out', 'Keluar') + ' ' + (r.out || '–')"></span>
                    <span x-show="r.hours !== null" style="font-family:var(--font-mono);" x-text="r.hours + ' ' + t('h', 'j')"></span>
                    <span x-show="r.late_minutes !== null" class="uj-stamp" data-tone="amber" style="font-size:10.5px;" x-text="t('Late ' + r.late_minutes + ' min', 'Lewat ' + r.late_minutes + ' min')"></span>
                    <span x-show="r.flags.includes('short')" class="uj-stamp" data-tone="amber" style="font-size:10.5px;" x-text="t('Short hours', 'Kurang jam')"></span>
                    <span x-show="r.out === null" class="uj-stamp" data-tone="red" style="font-size:10.5px;" x-text="t('No clock-out', 'Tiada clock-out')"></span>
                    <div x-show="r.note_in || r.note_out" style="flex:1 1 100%;color:var(--muted);overflow-wrap:anywhere;">
                        <span x-show="r.note_in" x-text="t('Reason in', 'Sebab masuk') + ': ' + r.note_in"></span><span x-show="r.note_in && r.note_out"> · </span><span x-show="r.note_out" x-text="t('Reason out', 'Sebab keluar') + ': ' + r.note_out"></span>
                    </div>
                </div>
            </div>
        </template>
        <div x-show="! attRows().length" style="color:var(--muted);text-align:center;padding:14px;font-size:12.5px;" x-text="t('No records show.', 'Tiada rekod.')"></div>
        <div x-show="attPages() > 1" class="pw-pager" style="display:flex;justify-content:flex-end;align-items:center;gap:6px;margin-top:10px;font-size:12.5px;color:var(--muted);">
            <span style="margin-right:6px;" x-text="Math.min(attPage * 50, attRows().length) + ' ' + t('of', 'daripada') + ' ' + attRows().length"></span>
            <button type="button" @click="attPage--" :disabled="attPage === 1" :aria-label="t('Previous page', 'Halaman sebelum')">&lsaquo;</button>
            <span x-text="t('Page', 'Halaman') + ' ' + attPage + ' ' + t('of', 'daripada') + ' ' + attPages()"></span>
            <button type="button" @click="attPage++" :disabled="attPage >= attPages()" :aria-label="t('Next page', 'Halaman seterusnya')">&rsaquo;</button>
        </div>
    </div>
</div>
