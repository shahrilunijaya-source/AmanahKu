{{-- One leave request in the absent-list popup (absent-leave-popup). Expects r in Alpine scope. --}}
<div style="display:flex;justify-content:space-between;gap:10px;padding:8px 0;border-top:1px solid var(--hairline-soft);">
    <div style="min-width:0;">
        <div style="font-size:13px;font-weight:600;color:var(--ink);" x-text="t(r.type.enFull, r.type.msFull)"></div>
        <div style="font-size:12px;color:var(--muted);" x-text="leaveRange(r) + ' · ' + r.days + ' ' + t('days', 'hari')"></div>
        <div x-show="r.reason" style="font-size:12px;color:var(--ink);margin-top:2px;font-style:italic;" x-text="'“' + (r.reason || '') + '”'"></div>
        <div x-show="r.decided_by" style="font-size:11.5px;color:var(--muted);margin-top:2px;" x-text="t('By ', 'Oleh ') + (r.decided_by || '') + (r.decided_at ? ', ' + leaveDate(r.decided_at) : '')"></div>
    </div>
    <span class="uj-stamp" :data-tone="leaveStatusTone(r.status)" style="flex-shrink:0;align-self:flex-start;" x-text="leaveStatusLabel(r.status)"></span>
</div>
