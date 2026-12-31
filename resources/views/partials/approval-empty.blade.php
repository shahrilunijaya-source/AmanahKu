{{-- Nothing waiting on the Approvals pages (leave, claims, timesheet). Lives inside the
     panel that holds `st`, so the button can take the person to what they decided before.
     $kind: leave | claims | timesheet; $decidedKey: the `st` value of the Decided tab (default approved) --}}
@php
    $what = [
        'leave' => ['New leave requests from your team show up here.', 'Permohonan cuti baharu daripada pasukan anda muncul di sini.'],
        'claims' => ['New claims from your team show up here.', 'Tuntutan baharu daripada pasukan anda muncul di sini.'],
        'timesheet' => ['Timesheets waiting for your approval show up here.', 'Lembaran masa yang menunggu kelulusan anda muncul di sini.'],
    ][$kind];
@endphp
<div class="uj-card uj-lv-empty" data-approval-empty style="text-align:center;padding:44px 20px;">
    <div style="width:52px;height:52px;border-radius:50%;background:#e4f2ec;color:var(--success);margin:0 auto 14px;display:flex;align-items:center;justify-content:center;">
        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg>
    </div>
    <h2 style="margin:0 0 6px;font-size:18px;font-weight:600;color:var(--ink);" x-text="$store.ui.lang==='en' ? 'Nothing waiting for you' : 'Tiada yang menunggu anda'">Nothing waiting for you</h2>
    <p style="margin:0 auto 16px;max-width:420px;color:var(--body);font-size:14px;line-height:1.5;">
        <span x-text="$store.ui.lang==='en' ? @js($what[0]) : @js($what[1])">{{ $what[0] }}</span>
        <span x-text="$store.ui.lang==='en' ? 'A red number appears in the menu when one is waiting.' : 'Nombor merah muncul di menu apabila ada.'">A red number appears in the menu when one is waiting.</span>
    </p>
    <button type="button" class="uj-btn-ghost" style="height:36px;padding:0 16px;font-size:13px;" @click="st = @js($decidedKey ?? 'approved')"
            x-text="$store.ui.lang==='en' ? 'See what you decided before' : 'Lihat keputusan anda sebelum ini'">See what you decided before</button>
</div>
