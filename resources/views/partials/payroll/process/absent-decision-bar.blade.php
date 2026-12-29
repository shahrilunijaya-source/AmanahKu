{{-- The Unpaid / Paid bar for the chosen absent days (SPEC-20261229-absent-remark). Saved at once through
     payroll.absent-days.decide; the same remark goes on every chosen day. Expects the absentLeave() scope. --}}
<div x-cloak role="region" :aria-label="t('Decide the chosen days', 'Putuskan hari dipilih')"
     x-show.important="absentChosen().length && {{ ($inPopup ?? false) ? 'popup.open' : '! popup.open' }}" style="{{ ($inPopup ?? false) ? 'margin:10px 0;' : 'position:sticky;bottom:12px;z-index:5;margin-top:12px;' }}background:var(--ink);color:#fff;border-radius:12px;padding:12px 14px;box-shadow:0 10px 30px rgba(31,30,26,.25);display:flex;flex-direction:column;gap:10px;">
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <span style="font-weight:600;font-size:13.5px;" x-text="t(absentChosen().length + ' days chosen', absentChosen().length + ' hari dipilih')"></span>
        <span style="flex:1;"></span>
        <button type="button" class="uj-btn" style="height:34px;padding:0 14px;border-radius:9999px;background:var(--red);color:#fff;border:0;" :disabled="bar.saving || absentChosenHasPending()"
                :style="absentChosenHasPending() ? { opacity: .5, cursor: 'not-allowed' } : {}"
                :title="absentChosenHasPending() ? t('A chosen day has leave waiting for approval: it cannot be Unpaid.', 'Hari dipilih ada cuti menunggu kelulusan: tidak boleh Tanpa gaji.') : ''"
                @click="absentDecide('unpaid')" x-text="'✕ ' + t('Unpaid', 'Tanpa gaji')"></button>
        <button type="button" class="uj-btn" style="height:34px;padding:0 14px;border-radius:9999px;background:#1f7a4d;color:#fff;border:0;" :disabled="bar.saving"
                @click="bar.paidOpen = true; $nextTick(() => $refs.paidRemark?.focus())" x-text="'✓ ' + t('Paid', 'Bergaji')"></button>
        <button type="button" style="background:none;color:#fff;text-decoration:underline;font-size:12.5px;padding:0 4px;" :disabled="bar.saving" @click="absentDecide('clear')" x-text="t('Clear decision', 'Kosongkan')"></button>
        <button type="button" style="background:none;color:#fff;opacity:.75;font-size:12.5px;padding:0 4px;" @click="absentChosen().forEach(c => { absentOn[absentKey(c.p, c.d)] = false; }); bar.paidOpen = false" x-text="t('Cancel', 'Batal')"></button>
    </div>
    <div x-show="absentChosenHasPending()" style="font-size:12px;opacity:.85;" x-text="t('Leave waiting for approval: approve or reject it on the Leave screen, or mark the day Paid.', 'Cuti menunggu kelulusan: luluskan atau tolak di skrin Cuti, atau tanda hari itu Bergaji.')"></div>
    <div x-show="bar.paidOpen" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
        <template x-for="q in [['Forgot to clock in', 'Terlupa clock in'], ['Working outside the office', 'Kerja luar pejabat'], ['System problem', 'Masalah sistem']]" :key="q[1]">
            <button type="button" @click="bar.remark = t(q[0], q[1])" :aria-pressed="bar.remark === t(q[0], q[1])"
                    style="height:32px;padding:0 12px;border-radius:9999px;font-size:12px;flex-shrink:0;color:#fff;" :style="{ background: bar.remark === t(q[0], q[1]) ? '#1f7a4d' : 'rgba(255,255,255,.14)' }" x-text="t(q[0], q[1])"></button>
        </template>
        <div style="flex:1 1 200px;min-width:0;position:relative;">
            <input type="text" x-ref="paidRemark" x-model="bar.remark" maxlength="200" @keydown.enter.prevent="absentDecide('paid')" :placeholder="t('Remark (needed for Paid)', 'Catatan (wajib untuk Bergaji)')"
                   :aria-label="t('Remark', 'Catatan')" style="width:100%;height:32px;font-size:13px;color:var(--ink);background:#fff;border:0;border-radius:8px;padding:0 52px 0 10px;">
            <span style="position:absolute;right:10px;top:8px;font-size:11px;color:var(--muted);" x-text="bar.remark.length + '/200'"></span>
        </div>
        <button type="button" style="height:32px;padding:0 16px;border-radius:9999px;background:#1f7a4d;color:#fff;border:0;font-size:13px;font-weight:600;flex-shrink:0;" :disabled="bar.saving || ! bar.remark.trim()"
                :style="bar.remark.trim() ? {} : { opacity: .5, cursor: 'not-allowed' }" @click="absentDecide('paid')" x-text="t('Save', 'Simpan')"></button>
    </div>
    <div x-show="bar.error" style="font-size:12px;color:#ffd2d2;" x-text="bar.error"></div>
</div>
