{{-- After a save: days someone else decided meanwhile were not changed (PayrollAbsentController::decide skips them and the list
     already shows their real decision). Expects the absentLeave() scope. x-show drops an inline display, so the flex is inside. --}}
<div x-show="absentSkipped > 0 && {{ ($inPopup ?? false) ? 'popup.open' : '! popup.open' }}" x-cloak role="status" style="margin-bottom:10px;">
    <div style="display:flex;gap:10px;align-items:center;font-size:12.5px;font-weight:600;color:var(--ink);background:#fff4d6;border:1px solid #f0d58a;border-radius:8px;padding:8px 12px;">
        <span style="flex:1;" x-text="t(absentSkipped === 1 ? '1 day was already decided by someone else and was not changed.' : absentSkipped + ' days were already decided by someone else and were not changed.', absentSkipped + ' hari sudah diputuskan oleh orang lain dan tidak diubah.')"></span>
        <button type="button" @click="absentSkipped = 0" :aria-label="t('Dismiss', 'Tutup')" style="background:none;padding:0 4px;font-size:14px;color:var(--muted);">✕</button>
    </div>
</div>
