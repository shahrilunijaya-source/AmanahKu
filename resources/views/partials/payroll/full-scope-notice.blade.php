{{-- Shown instead of payroll actions to a member whose data scope does not cover all staff (EnsurePayrollFullScope). --}}
<div class="uj-card" role="note" style="border-left:4px solid var(--warning, #d97706);padding:16px 20px;margin-bottom:16px;">
    <div style="font-weight:600;margin-bottom:6px;" x-text="$store.ui.lang==='en' ? 'Payroll needs access to all staff' : 'Gaji perlu akses kepada semua staf'">Payroll needs access to all staff</div>
    <p style="margin:0;font-size:13.5px;line-height:1.5;" x-text="$store.ui.lang==='en'
        ? 'Payroll covers all staff, so only someone who can see all staff may process it. Your data scope is limited to part of the company, so you can read payroll here but not create, change or pay a run. HR or management with full access can change your data scope in Administration, Roles & Permissions.'
        : 'Gaji meliputi semua staf, jadi hanya orang yang boleh melihat semua staf boleh memprosesnya. Skop data anda terhad kepada sebahagian syarikat, jadi anda boleh membaca gaji di sini tetapi tidak boleh membuat, mengubah atau membayar run. HR atau pengurusan dengan akses penuh boleh mengubah skop data anda di Pentadbiran, Peranan & Kebenaran.'">Payroll covers all staff, so only someone who can see all staff may process it.</p>
</div>
