{{-- Account actions menu (HR and management): login, password, payroll only and archive, each shown only when it applies.
     Expects $p, $isOwn, $payRoleLocked, $canSetPayrollOnly, $fs. Separate forms, so none nests inside another. --}}
<div x-data="{ open: {{ $errors->has('email') ? 'true' : 'false' }} }" @keydown.escape.window="open = false" data-account-actions style="position:relative;">
    <button type="button" class="uj-btn-ghost" @click="open = ! open" aria-haspopup="menu" :aria-expanded="open ? 'true' : 'false'" style="height:38px;padding:0 16px;font-size:13px;display:inline-flex;align-items:center;gap:8px;"><span x-text="$store.ui.lang==='en' ? 'Account actions' : 'Tindakan akaun'">Account actions</span><svg viewBox="0 0 24 24" aria-hidden="true" class="pf-ico chev" style="width:16px;height:16px;" :class="open ? 'flip' : ''"><path d="M6 9l6 6 6-6"/></svg></button>
    <div x-show="open" x-cloak @click.outside="open = false" role="menu" style="position:absolute;right:0;top:44px;width:min(360px,86vw);z-index:60;background:#fff;border:1px solid var(--hairline);border-radius:12px;padding:14px;box-shadow:0 10px 30px rgba(18,18,30,.14);max-height:70vh;overflow-y:auto;">
                <form method="post" action="{{ route('employees.update', $p) }}" data-login-email-form>
                    @csrf
                    <input type="hidden" name="name" value="{{ $p->name }}" />
                    <input type="hidden" name="status" value="{{ $p->status }}" />
                    <label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Login e-mail' : 'E-mel log masuk'">Login e-mail</span></label>
                    <input name="email" type="email" value="{{ old('email', $p->email) }}" maxlength="160" style="{{ $fs }}" @readonly($payRoleLocked ?? false) />
                    @if ($payRoleLocked ?? false)<p data-pay-role-locked style="font-size:11px;color:var(--muted);margin:4px 0 0;" x-text="$store.ui.lang==='en' ? 'This is the login of an HR or director: only HR or a director can change it.' : 'Ini login HR atau pengarah: hanya HR atau pengarah boleh mengubahnya.'">This is the login of an HR or director: only HR or a director can change it.</p>
                    @else<button type="submit" class="uj-btn-ghost" style="height:34px;font-size:12.5px;width:100%;margin-top:8px;"><span x-text="$store.ui.lang==='en' ? 'Save e-mail' : 'Simpan e-mel'">Save e-mail</span></button>@endif
                    @error('email')<p style="font-size:11.5px;color:var(--red);margin:4px 0 0;">{{ $message }}</p>@enderror
                </form>
                    @if ($p->email && ! $p->user_id)
                <form method="post" action="{{ route('members.create-login', $p) }}" style="margin-top:8px;">
                    @csrf
                    <button type="submit" class="uj-btn-ghost" style="height:38px;font-size:12.5px;width:100%;"><span x-text="$store.ui.lang==='en' ? 'Create login' : 'Cipta login'">Create login</span></button>
                    <p style="font-size:11px;color:var(--muted);margin:6px 0 0;"><span x-text="$store.ui.lang==='en' ? 'Sends an email invite to this address to activate the account and set a password.' : 'Menghantar jemputan emel ke alamat ini untuk mengaktifkan akaun dan menetapkan kata laluan.'"></span></p>
                </form>
            @elseif ($p->user_id)
                <p style="font-size:11px;color:var(--muted);margin-top:8px;"><span x-text="$store.ui.lang==='en' ? 'This person already has a login.' : 'Orang ini sudah ada login.'">This person already has a login.</span></p>
                @if ($payRoleLocked ?? false)
                <p data-pay-role-locked style="font-size:11px;color:var(--muted);margin-top:8px;"><span x-text="$store.ui.lang==='en' ? 'Password reset and invites for an HR or director are done by HR or a director only, because the role gives access to everyone\'s pay.' : 'Set semula kata laluan dan jemputan untuk HR atau pengarah hanya dilakukan oleh HR atau pengarah, kerana peranan itu memberi akses kepada gaji semua orang.'">Password reset and invites for an HR or director are done by HR or a director only.</span></p>
                @else
                {{-- Never activated: the invite is queued mail and can be lost without a trace, so HR needs a way to send it again (see MemberController::resendInvite). --}}
                @if ($p->user?->password_change_required)
                    <form method="post" action="{{ route('members.resend-invite', $p) }}" style="margin-top:8px;">
                        @csrf
                        <button type="submit" class="uj-btn-ghost" style="height:38px;font-size:12.5px;width:100%;"><span x-text="$store.ui.lang==='en' ? 'Resend invite' : 'Hantar semula jemputan'">Resend invite</span></button>
                        <p style="font-size:11px;color:var(--muted);margin:6px 0 0;"><span x-text="$store.ui.lang==='en' ? 'This person has not activated their account yet. Sends a fresh invite email; any earlier invite stops working.' : 'Orang ini belum mengaktifkan akaun mereka. Menghantar emel jemputan baharu; jemputan terdahulu berhenti berfungsi.'"></span></p>
                    </form>
                @endif
                {{-- Reset password: mints a fresh one-time password shown to HR once (see MemberController::resetPassword). The employee must change it on next sign-in. --}}
                <form method="post" action="{{ route('members.reset-password', $p) }}"
                      @submit.prevent="$store.ask.form($el, { title: $store.ui.lang==='en' ? @js('Reset the password for '.$p->name.'? A new one-time password will be shown to you and they must change it on next sign-in.') : @js('Set semula kata laluan '.$p->name.'? Kata laluan sekali guna baharu akan dipaparkan kepada anda dan mereka mesti menukarnya semasa log masuk seterusnya.') })"
                      style="margin-top:8px;">
                    @csrf
                    <button type="submit" class="uj-btn-ghost" style="height:38px;font-size:12.5px;width:100%;"><span x-text="$store.ui.lang==='en' ? 'Reset password' : 'Set semula kata laluan'">Reset password</span></button>
                    <p style="font-size:11px;color:var(--muted);margin:6px 0 0;"><span x-text="$store.ui.lang==='en' ? 'Generates a new one-time password shown to you once. The employee must set their own password on next sign-in.' : 'Menjana kata laluan sekali guna baharu yang dipaparkan kepada anda sekali sahaja. Pekerja mesti menetapkan kata laluan sendiri semasa log masuk seterusnya.'"></span></p>
                </form>
                @endif
            @endif
            {{-- Payroll only (HR/director): still paid, hidden from attendance, timesheets and reports. See EmployeeController::payrollOnly. --}}
            @if ($canSetPayrollOnly ?? false)
                <form method="post" action="{{ route('employees.payroll-only', $p) }}" x-data="{ on: {{ $p->payroll_only ? 'true' : 'false' }} }" style="margin-top:8px;padding:12px;border:1px solid var(--hairline);border-radius:8px;">
                    @csrf
                    <input type="hidden" name="payroll_only" :value="on ? 1 : 0" />
                    <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;">
                        <input type="checkbox" x-model="on" style="margin-top:3px;" />
                        <span>
                            <b style="display:block;font-size:13px;color:var(--ink);" x-text="$store.ui.lang==='en' ? 'Payroll only' : 'Gaji sahaja'">Payroll only</b>
                            <small style="font-size:11.5px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Still paid every month, but hidden from attendance, timesheets and reports. No clock-in reminders, never late or absent.' : 'Masih dibayar setiap bulan, tetapi disembunyikan daripada kehadiran, lembaran masa dan laporan. Tiada peringatan clock-in, tidak dikira lewat atau tidak hadir.'">Still paid every month, but hidden from attendance, timesheets and reports.</small>
                        </span>
                    </label>
                    <div x-show="on && {{ $p->payroll_only ? 'false' : 'true' }}" x-cloak style="margin-top:8px;">
                        <label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Reason (goes into the audit log)' : 'Sebab (direkod dalam log audit)'">Reason (goes into the audit log)</span></label>
                        <input name="reason" type="text" maxlength="255" :required="on && {{ $p->payroll_only ? 'false' : 'true' }}" style="{{ $fs }}" />
                    </div>
                    <button type="submit" x-show="on !== {{ $p->payroll_only ? 'true' : 'false' }}" x-cloak class="uj-btn-ghost" style="height:34px;font-size:12.5px;width:100%;margin-top:8px;"><span x-text="$store.ui.lang==='en' ? 'Save' : 'Simpan'">Save</span></button>
                </form>
            @endif
                    {{-- Archive (soft-delete). Never on one's own profile; EmployeeController::destroy refuses it too. --}}
        @unless ($isOwn)
        <div style="border-top:1px solid var(--hairline);margin-top:12px;"></div>
        <form method="post" action="{{ route('employees.destroy', $p) }}" data-archive-form
              @submit.prevent="$store.ask.form($el, { title: $store.ui.lang==='en' ? @js('Archive '.$p->name.'?') : @js('Arkibkan '.$p->name.'?'), body: $store.ui.lang==='en' ? 'What happens: they leave the directory, search, org chart and manager lists. Their login is not disabled, but every company page shows access removed. Their direct reports and open tasks move to their manager, pending requests are rejected and assigned assets are freed. Normal payroll skips them. No record is deleted. Restoring is in Directory > Archived and does not undo those moves.' : 'Apa yang berlaku: mereka keluar daripada direktori, carian, carta organisasi dan senarai pengurus. Log masuk mereka tidak dimatikan, tetapi setiap halaman syarikat menunjukkan akses dibuang. Laporan terus dan tugas terbuka berpindah kepada pengurus mereka, permohonan tertunggak ditolak dan aset yang diberi dibebaskan. Gaji biasa melangkau mereka. Tiada rekod dipadam. Pemulihan di Direktori > Diarkibkan dan tidak membatalkan perubahan itu.', ok: $store.ui.lang==='en' ? 'Archive' : 'Arkibkan' })"
              style="margin-top:12px;">
            @csrf
            <button type="submit" class="uj-btn-ghost" style="height:38px;font-size:12.5px;width:100%;color:var(--red);border-color:var(--red);"><span x-text="$store.ui.lang==='en' ? 'Archive staff' : 'Arkib staf'">Archive staff</span></button>
        </form>
        @endunless
    </div>
</div>
