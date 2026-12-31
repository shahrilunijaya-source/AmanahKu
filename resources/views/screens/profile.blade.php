@extends('layouts.app')

@php use App\Support\Amanahku; $p = $profile; $pers = $p?->personality ?? []; @endphp

@if ($p?->cover_path)
    @section('hero')
        @include('partials.profile-cover-hero', ['employee' => $p])
    @endsection
    @section('hero-tone', $p->coverIsDark() ? 'dark' : 'light')
@endif

@section('screen')
@include('partials.guide', [
    'key' => 'profile',
    'en'  => [
        'title' => 'Employee profile',
        'body'  => 'One person\'s full record in one place — their role and employment details, leave balance, KPI progress, skills, career timeline and more. HR and management can edit the core details using the "Edit" button on the identity card.',
    ],
    'ms'  => [
        'title' => 'Profil pekerja',
        'body'  => 'Rekod penuh seseorang dalam satu tempat — jawatan dan butiran pekerjaan, baki cuti, progres KPI, kemahiran, garis masa kerjaya dan banyak lagi. HR dan pengurusan boleh sunting butiran teras guna butang "Edit" pada kad identiti.',
    ],
])
@if (! $p)
    @include('partials.empty-state', ['variantNote' => 'Profile'])
@elseif (! ($canViewFull ?? false))
    {{-- Slim public card: a blocked viewer never gets a 403 (header search and directory
         clicks must not dead-end) but also never gets tabs, stats, salary or attendance. --}}
    <div class="uj-card" style="max-width:360px;padding:24px;text-align:center;">
        <div style="width:88px;height:88px;border-radius:50%;background:{{ $p->avatar_color }};color:#fff;font-size:30px;font-weight:600;display:flex;align-items:center;justify-content:center;margin:0 auto 14px;">{{ $p->initials }}</div>
        <h3 style="font-size:18px;font-weight:600;color:var(--ink);margin:0;">{{ $p->display_name }}</h3>
        <p style="font-size:13px;color:var(--muted);margin:4px 0 12px;">{{ $p->positionBand?->title ?? '—' }}</p>
        @php
            $stOpts = ['active' => 'Active', 'probation' => 'Probation', 'on_leave' => 'On Leave', 'resigned' => 'Resigned'];
            $stColor = ['active' => 'var(--success)', 'probation' => 'var(--amber)', 'on_leave' => 'var(--muted)', 'resigned' => 'var(--error)'][$p->status] ?? 'var(--success)';
        @endphp
        <span style="display:inline-block;font-size:11px;font-weight:600;color:{{ $stColor }};background:var(--canvas);padding:4px 11px;border-radius:9999px;">{{ $stOpts[$p->status] ?? ucfirst($p->status) }}</span>
        @include('partials.awards.badges', ['awardBadges' => $awardBadges ?? collect()])
        @include('partials.awards.side-quest-badges', ['questBadges' => $questBadges ?? collect()])
        <div style="margin-top:14px;font-size:12.5px;color:var(--muted);display:flex;flex-direction:column;gap:6px;">
            <div>{{ $p->department?->name }}@if ($p->branch) · {{ $p->branch->name }}@endif</div>
            <div><span x-text="$store.ui.lang==='en' ? 'Reports to' : 'Melapor kepada'">Reports to</span>: {{ $p->reportsTo?->name ?? '—' }}</div>
        </div>
        <div style="margin-top:18px;display:flex;gap:8px;">
            @if ($msgEnabled ?? false)
                <a href="{{ route('app.screen', 'messages') }}?to={{ $p->id }}" class="uj-btn-primary" style="flex:1;height:38px;font-size:13px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;"><span x-text="$store.ui.lang==='en' ? 'Message' : 'Mesej'">Message</span></a>
            @endif
            <a href="{{ route('app.screen', 'orgchart') }}" class="uj-btn-ghost" style="flex:1;height:38px;font-size:13px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;"><span x-text="$store.ui.lang==='en' ? 'Org chart' : 'Carta organisasi'">Org chart</span></a>
        </div>
    </div>
@else
    @php
        // The signed-in user is looking at their own record — offer self-service editing.
        $isOwn = isset($employee) && $employee && $p && $employee->id === $p->id;
        $stOpts = ['active' => 'Active', 'probation' => 'Probation', 'on_leave' => 'On Leave', 'resigned' => 'Resigned'];
        $stColor = ['active' => 'var(--success)', 'probation' => 'var(--amber)', 'on_leave' => 'var(--muted)', 'resigned' => 'var(--error)'][$p->status] ?? 'var(--success)';
        $fs = 'height:38px;padding:0 11px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;background:#fff;color:var(--ink);outline:none;width:100%;';
    @endphp
    <div x-data="{ edit: {{ ($errors->any() && ! $errors->has('effective_on') && ! in_array(session('form'), ['personal', 'family', 'bank', 'work', 'asset'], true) && ! str_starts_with((string) session('form'), 'experience:')) ? 'true' : 'false' }}, editEmployment: {{ $errors->has('effective_on') ? 'true' : 'false' }}, editPersonal: {{ ($errors->any() && session('form') === 'personal') ? 'true' : 'false' }}, editBank: {{ ($errors->any() && session('form') === 'bank') ? 'true' : 'false' }} || (new URLSearchParams(location.search).get('edit') === 'bank' && (history.replaceState(null, '', location.href.replace('&edit=bank', '')), true)), editWork: {{ ($errors->any() && session('form') === 'work') ? 'true' : 'false' }} }" style="display:flex;flex-direction:column;gap:16px;">

        {{-- Cover controls. The cover picture itself is the full-width hero yielded in
             the layout (see @section('hero') above); this band only carries the pills. --}}
        @if ($isOwn)
            <div x-data="{ pick: {{ ($p->cover_path && ! $errors->has('photo') && ! $errors->has('preset')) ? 'false' : 'true' }} }" @cover-pick.window="pick = !pick">
                <div x-show="pick" x-transition.opacity.duration.150ms>@include('partials.profile-cover-picker', ['employee' => $p])</div>
                @if ($p->cover_path)
                    @include('partials.profile-cover-actions', ['employee' => $p, 'isOwn' => true])
                @endif
            </div>
        @elseif ($p->cover_path && $canEdit)
            @include('partials.profile-cover-actions', ['employee' => $p, 'isOwn' => false])
        @endif
        <div class="uj-card" style="padding:24px;display:flex;align-items:center;gap:20px;flex-wrap:wrap;">
            <div style="width:76px;height:76px;flex-shrink:0;border-radius:50%;background:{{ $p->avatar_color }};color:#fff;font-size:26px;font-weight:600;display:flex;align-items:center;justify-content:center;">{{ $p->initials }}</div>
            <div style="flex:1;min-width:220px;">
                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                    <h3 style="font-size:19px;font-weight:600;color:var(--ink);margin:0;">{{ $p->display_name }}</h3>
                    <span style="display:inline-block;font-size:11px;font-weight:600;color:{{ $stColor }};background:var(--canvas);padding:3px 11px;border-radius:9999px;">{{ $stOpts[$p->status] ?? ucfirst($p->status) }}</span>
                    @if ($p->payroll_only && ($canSetPayrollOnly ?? false))<span class="uj-stamp" data-tone="amber" :title="$store.ui.lang==='en'?'Paid every month, hidden from attendance, timesheets and reports':'Dibayar setiap bulan, disembunyikan daripada kehadiran, lembaran masa dan laporan'" x-text="$store.ui.lang==='en'?'Payroll only':'Gaji sahaja'">Payroll only</span>@endif
                </div>
                <p style="font-size:13.5px;color:var(--muted);margin:5px 0 0;">{{ $p->positionBand?->title ?? '—' }}</p>
                <p style="font-size:12.5px;color:var(--muted);margin:3px 0 0;">{{ $p->department?->name }}@if ($p->branch) · {{ $p->branch->name }}@endif</p>
                @include('partials.awards.badges', ['awardBadges' => $awardBadges ?? collect()])
                @include('partials.awards.side-quest-badges', ['questBadges' => $questBadges ?? collect()])
                <div style="display:flex;gap:16px;flex-wrap:wrap;margin-top:8px;font-size:12px;color:var(--muted);">
                    <span><span x-text="$store.ui.lang==='en' ? 'Staff ID' : 'ID Staf'">Staff ID</span>: <span style="font-family:var(--font-mono);color:var(--ink);">{{ $p->staff_id ?? '—' }}</span></span>
                    <span><span x-text="$store.ui.lang==='en' ? 'Joined' : 'Menyertai'">Joined</span>: <span style="font-family:var(--font-mono);color:var(--ink);">{{ $p->joined_at?->format('d M Y') ?? '—' }}</span></span>
                </div>
            </div>
            <div style="display:flex;gap:8px;flex-shrink:0;">
                @if (($msgEnabled ?? false) && ! $isOwn)
                    <a href="{{ route('app.screen', 'messages') }}?to={{ $p->id }}" class="uj-btn-primary" style="height:38px;padding:0 16px;font-size:13px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;"><span x-text="$store.ui.lang==='en' ? 'Message' : 'Mesej'">Message</span></a>
                @endif
                @if ($canGiveFlower ?? false)
                    @include('partials.flower-give', ['employee' => $p, 'flowersLeft' => $flowersLeft ?? 0, 'alreadyGaveThisMonth' => $alreadyGaveThisMonth ?? false])
                @endif
                @if ($canEdit)<button type="button" @click="edit = true" class="uj-btn-ghost" style="height:38px;padding:0 16px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Edit' : 'Sunting'">Edit</span></button>@endif
                <a href="{{ route('app.screen', 'orgchart') }}" class="uj-btn-ghost" style="height:38px;padding:0 16px;font-size:13px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;"><span x-text="$store.ui.lang==='en' ? 'Org chart' : 'Carta organisasi'">Org chart</span></a>
            </div>
            @if ($isOwn)
                <a href="{{ route('welcome.show') }}" class="uj-btn-ghost" style="display:inline-flex;align-items:center;justify-content:center;height:32px;font-size:12px;padding:0 12px;text-decoration:none;">
                    <span x-text="$store.ui.lang==='en' ? 'Edit my personal details' : 'Sunting butiran peribadi saya'">Edit my personal details</span>
                </a>
            @endif
        </div>

        @if ($isOwn)
        {{-- CR-31 "Keep it plain": same prefs key as the dashboard picker
             (App\Support\DashboardPrefs), posts to the same route. --}}
        <div x-data="{ plain: {{ ($keepItPlain ?? false) ? 'true' : 'false' }} }" style="padding:12px 4px 0;">
            <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;">
                <input type="checkbox" x-model="plain" style="margin-top:3px;"
                       @change="fetch('/app/dashboard/prefs', {
                           method: 'POST',
                           headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                           body: JSON.stringify({ plain: plain }),
                       }).catch(() => {})">
                <span>
                    <b style="display:block;font-size:13px;color:var(--ink);" x-text="$store.ui.lang==='en' ? 'Keep it plain' : 'Biar ringkas'">Keep it plain</b>
                    <small style="font-size:12px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'No animations, no cheeky messages, anywhere.' : 'Tiada animasi, tiada mesej nakal, di mana-mana.'">No animations, no cheeky messages, anywhere.</small>
                </span>
            </label>
        </div>
        @endif

        {{-- Edit modal — teleported to body + centered. Route/method/field names unchanged. --}}
        @if ($canEdit)
            @php $bandsByDept = $allPositions->groupBy(fn ($pos) => $pos->department?->name ?? '—'); @endphp
            <template x-teleport="body">
            <div x-show="edit" x-cloak @click.self="edit = false"
                 style="position:fixed;inset:0;z-index:120;display:flex;padding:40px 16px;background:rgba(18,18,30,.42);overflow-y:auto;"
                 @keydown.escape.window="edit = false">
                <div class="uj-card" style="width:100%;max-width:560px;margin:auto;padding:0;overflow:hidden;max-height:calc(100vh - 80px);display:flex;flex-direction:column;">
                <form method="post" action="{{ route('employees.update', $p) }}"
                      x-data="{ pid: '{{ old('position_id', $p->position_id) }}', max: @js($allPositions->mapWithKeys(fn ($pos) => [$pos->id => (float) $pos->max_salary])) }"
                      style="display:contents;">
                    @csrf
                    <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid var(--hairline);flex-shrink:0;">
                        <span style="font-size:13px;font-weight:600;color:var(--ink);">
                            <span x-text="$store.ui.lang==='en' ? 'Edit' : 'Sunting'">Edit</span> {{ $p->name }}
                        </span>
                        <button type="button" @click="edit = false" style="font-size:20px;line-height:1;color:var(--muted);background:transparent;cursor:pointer;">×</button>
                    </div>
                    <div style="padding:20px;overflow-y:auto;flex:1;min-height:0;display:flex;flex-direction:column;gap:10px;">
                        @if ($errors->any())<div style="background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12px;border-radius:8px;padding:8px 11px;">{{ $errors->first() }}</div>@endif
                        <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Full name' : 'Nama penuh'">Full name</span></label><input name="name" type="text" value="{{ old('name', $p->name) }}" required maxlength="120" style="{{ $fs }}" /></div>
                        <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Nickname' : 'Nama panggilan'">Nickname</span></label><input name="nickname" type="text" value="{{ old('nickname', $p->nickname) }}" maxlength="60" style="{{ $fs }}" />@include('partials.hint', ['en' => 'The short name colleagues use, such as "Hakime". Used instead of the full name in every list and picker.', 'ms' => 'Nama pendek yang digunakan rakan sekerja, contohnya "Hakime". Digunakan sebagai ganti nama penuh dalam setiap senarai dan pemilih.'])</div>
                        <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Email' : 'Emel'">Email</span></label><input name="email" type="email" value="{{ old('email', $p->email) }}" maxlength="160" style="{{ $fs }}" @readonly($payRoleLocked ?? false) />@if ($payRoleLocked ?? false)<p data-pay-role-locked style="font-size:11px;color:var(--muted);margin:4px 0 0;" x-text="$store.ui.lang==='en' ? 'This is the login of an HR or director: only HR or a director can change it.' : 'Ini login HR atau pengarah: hanya HR atau pengarah boleh mengubahnya.'">This is the login of an HR or director: only HR or a director can change it.</p>@endif</div>
                        <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Staff ID' : 'ID Staf'">Staff ID</span></label><input name="staff_id" type="text" value="{{ old('staff_id', $p->staff_id) }}" placeholder="Auto if blank" style="{{ $fs }}font-family:var(--font-mono);" /></div>
                        <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Joined date' : 'Tarikh menyertai'">Joined date</span></label><input name="joined_at" type="date" value="{{ old('joined_at', $p->joined_at?->format('Y-m-d')) }}" max="{{ now()->toDateString() }}" style="{{ $fs }}" />@include('partials.hint', ['en' => 'The first day of work. Payroll proration, monthly leave accrual, the probation due date and years of service count from this date. Past payslips and leave balances are not recalculated.', 'ms' => 'Hari pertama bekerja. Prorata gaji, akruan cuti bulanan, tarikh tamat percubaan dan tempoh perkhidmatan dikira dari tarikh ini. Slip gaji dan baki cuti yang lalu tidak dikira semula.'])</div>
                        @if ($p->status === 'probation')
                            <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Confirmation date' : 'Tarikh pengesahan'">Confirmation date</span></label><input type="date" disabled value="{{ $p->confirmed_at?->format('Y-m-d') }}" style="{{ $fs }}opacity:.6;" /><p style="font-size:11.5px;color:var(--muted);margin:4px 0 0;"><span x-text="$store.ui.lang==='en' ? 'On probation: confirm through' : 'Dalam percubaan: sahkan melalui'">On probation: confirm through</span> <a href="{{ route('app.screen', 'progression') }}?emp={{ $p->id }}&action=confirmation" style="color:var(--red);" x-text="$store.ui.lang==='en' ? 'Progression > Confirmation' : 'Kemajuan Kerjaya > Pengesahan'">Progression &gt; Confirmation</a>.</p></div>
                        @else
                            <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Confirmation date' : 'Tarikh pengesahan'">Confirmation date</span></label><input name="confirmed_at" type="date" value="{{ old('confirmed_at', $p->confirmed_at?->format('Y-m-d')) }}" style="{{ $fs }}" />@include('partials.hint', ['en' => 'The day this person was confirmed in the job. Changing it only corrects the record and the Confirmed row on the Timeline: status, salary, leave and past payslips stay as they are. To take back a confirmation made by mistake, use Undo confirmation under Progression > Confirmation.', 'ms' => 'Hari orang ini disahkan dalam jawatan. Mengubahnya hanya membetulkan rekod dan baris Disahkan pada Garis Masa: status, gaji, cuti dan slip gaji lalu kekal seperti sedia ada. Untuk membatalkan pengesahan yang tersilap, guna Batalkan pengesahan di Kemajuan Kerjaya > Pengesahan.'])</div>
                        @endif
                        <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Date of birth' : 'Tarikh lahir'">Date of birth</span></label><input name="date_of_birth" type="date" value="{{ old('date_of_birth', $p->date_of_birth?->format('Y-m-d')) }}" style="{{ $fs }}" /></div>
                        @php $waOpts = ['office' => 'Office', 'client' => 'Client site', 'wfh' => 'Work from home', 'hybrid' => 'Hybrid']; @endphp
                        <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Work arrangement' : 'Pengaturan kerja'">Work arrangement</span></label><select name="work_arrangement" style="{{ $fs }}">@foreach ($waOpts as $v => $l)<option value="{{ $v }}" @selected(old('work_arrangement', $p->work_arrangement ?? 'office') === $v)>{{ $l }}</option>@endforeach</select>@include('partials.hint', ['en' => 'Where this person clocks in. Client site location and hybrid office days are set on the Attendance Setup screen.', 'ms' => 'Di mana orang ini merekod kehadiran. Lokasi tapak klien dan hari pejabat hibrid ditetapkan pada skrin Persediaan Kehadiran.'])</div>
                        @if ($p->status === 'resigned')
                            {{-- Resigned is left only through Rehire; the server keeps it whatever is posted. --}}
                            <div><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Status' : 'Status'">Status</span></label><input type="hidden" name="status" value="resigned" /><p style="font-size:13px;color:var(--ink);margin:0;"><span x-text="$store.ui.lang==='en' ? 'Resigned' : 'Berhenti'">Resigned</span></p><p style="font-size:11.5px;color:var(--muted);margin:4px 0 0;"><span x-text="$store.ui.lang==='en' ? 'To bring them back, use' : 'Untuk mengambil semula, guna'">To bring them back, use</span> <a href="{{ route('app.screen', 'progression') }}?emp={{ $p->id }}&action=rehire" style="color:var(--red);" x-text="$store.ui.lang==='en' ? 'Progression > Rehire' : 'Kemajuan Kerjaya > Ambil Semula'">Progression &gt; Rehire</a>.</p></div>
                        @else
                            <div x-data="{ st: @js(old('status', $p->status)) }"><label style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Status' : 'Status'">Status</span></label><select name="status" x-model="st" style="{{ $fs }}">@foreach (array_diff_key($stOpts, ['resigned' => 1]) as $v => $l)<option value="{{ $v }}" @selected(old('status', $p->status) === $v)>{{ $l }}</option>@endforeach</select>@if ($p->status !== 'probation' && $p->confirmed_at)<p x-show="st === 'probation'" x-cloak data-undo-note style="font-size:11.5px;line-height:1.45;color:var(--amber-ink);background:var(--amber-tint);border:1px solid var(--amber-line);border-radius:8px;padding:8px 10px;margin:8px 0 0;"><span style="display:flex;gap:8px;align-items:flex-start;"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;margin-top:2px;"><circle cx="12" cy="12" r="10"></circle><path d="M12 16v-4M12 8h.01"></path></svg><span x-text="$store.ui.lang==='en' ? {{ json_encode('Saving as Probation removes the confirmation date '.$p->confirmed_at->format('d/m/Y').'. The Timeline keeps the record, shown as taken back.') }} : {{ json_encode('Menyimpan sebagai Percubaan membuang tarikh pengesahan '.$p->confirmed_at->format('d/m/Y').'. Garis Masa menyimpan rekod itu, ditunjukkan sebagai dibatalkan.') }}">Saving as Probation removes the confirmation date {{ $p->confirmed_at->format('d/m/Y') }}. The Timeline keeps the record, shown as taken back.</span></span></p>@endif</div>
                        @endif
                        <button type="submit" class="uj-btn-primary" style="height:40px;font-size:13px;width:100%;padding:0 16px;display:flex;align-items:center;justify-content:center;margin-top:2px;flex-shrink:0;"><span x-text="$store.ui.lang==='en' ? 'Save changes' : 'Simpan perubahan'">Save changes</span></button>
                    </div>
                </form>

                {{-- Login/password/archive actions — separate forms so they never nest inside the edit form above. --}}
                <div style="padding:16px 20px 20px;border-top:1px solid var(--hairline);flex-shrink:0;">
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
                    {{-- Archive (soft-delete): hides the person from the directory; history kept, restorable. Separate form so it never nests inside the edit form. --}}
                    <form method="post" action="{{ route('employees.destroy', $p) }}"
                          @submit.prevent="$store.ask.form($el, { title: $store.ui.lang==='en' ? @js('Archive '.$p->name.'?') : @js('Arkib '.$p->name.'?'), body: $store.ui.lang==='en' ? 'They will be removed from the directory. Their history is kept and they can be restored.' : 'Mereka akan dikeluarkan dari direktori. Sejarah dikekalkan dan boleh dipulihkan.', ok: $store.ui.lang==='en' ? 'Archive' : 'Arkib' })"
                          style="margin-top:8px;">
                        @csrf
                        <button type="submit" class="uj-btn-ghost" style="height:38px;font-size:12.5px;width:100%;color:var(--red);border-color:var(--red);"><span x-text="$store.ui.lang==='en' ? 'Archive staff' : 'Arkib staf'">Archive staff</span></button>
                    </form>
                </div>
                </div>
            </div>
            </template>
        @endif

        {{-- Stat row --}}
        <div style="display:flex;gap:16px;flex-wrap:wrap;">
            <div class="uj-card" style="flex:1;min-width:120px;padding:16px;"><div class="uj-stat-label"><span x-text="$store.ui.lang==='en' ? 'Annual leave' : 'Cuti tahunan'">Annual leave</span></div>@php $annualRow = $p->annualLeaveRow(); $trimDays = fn (float $d) => rtrim(rtrim(number_format($d, 1), '0'), '.'); @endphp<div class="uj-stat-value" style="font-size:22px;">{{ $trimDays($p->annualLeaveBalance()) }}@if ($annualRow && $annualRow->effectiveEntitlement() > 0)<span style="font-size:13px;color:var(--muted);font-weight:400;"> / {{ $trimDays($annualRow->effectiveEntitlement()) }}</span>@endif <span style="font-size:12px;color:var(--muted);font-weight:400;"><span x-text="$store.ui.lang==='en' ? 'days' : 'hari'">days</span></span></div></div>
            @if ($kpiGate ?? false)
            <div class="uj-card" style="flex:1;min-width:120px;padding:16px;"><div class="uj-stat-label"><span x-text="$store.ui.lang==='en' ? 'KPI · H1' : 'KPI · H1'">KPI · H1</span></div><div class="uj-stat-value" style="font-size:22px;color:var(--success);">{{ $p->kpi_pct }}%</div></div>
            @endif
            <div class="uj-card" style="flex:1;min-width:120px;padding:16px;"><div class="uj-stat-label"><span x-text="$store.ui.lang==='en' ? 'Workload' : 'Beban kerja'">Workload</span></div><div style="font-size:15px;font-weight:600;color:{{ Amanahku::SWATCH[$p->workload] }};margin-top:5px;">● {{ $p->workload_label }}</div></div>
            <div class="uj-card" style="flex:1;min-width:120px;padding:16px;"><div class="uj-stat-label"><span x-text="$store.ui.lang==='en' ? 'Open tasks' : 'Tugas terbuka'">Open tasks</span></div><div class="uj-stat-value" style="font-size:22px;">{{ $p->workItems->whereIn('status', ['todo','prog','review'])->count() }}</div></div>
        </div>

        {{-- Wall (CR-13 wishes + CR-23 flowers): everything this person has received,
             newest first. Always included (the give-a-flower button above targets it
             by id); the partial itself hides when there is nothing on it yet. --}}
        @include('partials.wall', ['employee' => $p, 'wall' => $wall ?? collect(), 'canHideFlowers' => $canHideFlowers ?? false])

        @php
            // Read-only lookup maps for the profile tabs (mirrors the standalone screens).
            $wTag    = ['assignment' => ['Assignment', 'var(--red)'], 'task' => ['Task', 'var(--info)'], 'adhoc' => ['Adhoc', 'var(--amber)']];
            $wStatus = ['todo' => ['To Do', 'var(--muted)'], 'prog' => ['In Progress', 'var(--info)'], 'review' => ['In Review', 'var(--amber)'], 'done' => ['Done', 'var(--success)']];
            $wPri    = ['high' => 'var(--error)', 'medium' => 'var(--amber)', 'low' => 'var(--muted)'];
            $wItems  = $p->workItems->where('status', 'prog')->values();
            $aIcon   = ['laptop' => '💻', 'phone' => '📱', 'vehicle' => '🚗', 'furniture' => '🪑', 'other' => '📦'];
            $aSc     = ['assigned' => 'var(--info)', 'available' => 'var(--success)', 'maintenance' => 'var(--amber)', 'retired' => 'var(--muted)'];
            $tSc     = ['completed' => 'var(--success)', 'in_progress' => 'var(--info)', 'not_started' => 'var(--muted)'];
            $tSl     = ['completed' => 'Completed', 'in_progress' => 'In progress', 'not_started' => 'Not started'];
            $leaveSt = ['approved' => ['var(--success)', 'Approved', 'Diluluskan'], 'verified' => ['var(--amber)', 'With management', 'Dengan pengurusan'], 'submitted' => ['var(--amber)', 'With your manager', 'Dengan pengurus'], 'rejected' => ['var(--error)', 'Declined', 'Ditolak'], 'cancelled' => ['var(--muted)', 'Cancelled', 'Dibatalkan'], 'draft' => ['var(--muted)', 'Draft', 'Draf']];
            $claimSt = ['approved' => 'var(--success)', 'pending' => 'var(--amber)', 'verified' => 'var(--amber)', 'submitted' => 'var(--amber)', 'rejected' => 'var(--error)'];
            $loanSt  = ['approved' => 'var(--success)', 'submitted' => 'var(--amber)', 'rejected' => 'var(--error)'];
            $otSt    = ['approved' => 'var(--success)', 'submitted' => 'var(--amber)', 'verified' => 'var(--amber)', 'rejected' => 'var(--error)'];
            $probSt  = ['confirmed' => 'var(--success)', 'active' => 'var(--info)', 'extended' => 'var(--amber)', 'terminated' => 'var(--error)'];

            $money = fn ($v) => 'RM ' . number_format((float) $v, 2);

            $perfShow = ($goalsGate ?? false) || ($reviewsGate ?? false) || ($probationGate ?? false) || ($skillsGate ?? false);
            $moneyShow = ($canSeeMoney ?? false) && (($payrollGate ?? false) || ($claimsGate ?? false) || ($loansGate ?? false) || ($overtimeGate ?? false));

            $tabs = [['overview', 'Overview', 'Gambaran']];
            if ($employmentGate ?? false) {
                $tabs[] = ['employment', 'Employment', 'Pekerjaan'];
                $tabs[] = ['timeline', 'Timeline', 'Garis Masa'];
            }
            if ($personalGate ?? false) {
                $tabs[] = ['personal', 'Personal', 'Peribadi'];
                $tabs[] = ['family', 'Family', 'Keluarga'];
            }
            if ($bankGate ?? false) {
                $tabs[] = ['bank', 'Bank & Statutory', 'Bank & Statutori'];
            }
            if ($experienceGate ?? false) {
                $tabs[] = ['experience', 'Experience', 'Pengalaman'];
            }
            if ($workGate ?? false) {
                $tabs[] = ['workinfo', 'Work', 'Kerja'];
            }
            $tabs[] = ['work', 'Tasks', 'Tugas'];
            if ($leaveGate ?? false) {
                $tabs[] = ['leave', 'Leave & Attendance', 'Cuti & Kehadiran'];
            }
            if ($attachmentGate ?? false) {
                $tabs[] = ['attachment', 'Documents', 'Dokumen'];
            }
            if ($kpiGate ?? false) {
                $tabs[] = ['kpi', 'KPI History', 'Sejarah KPI'];
            }
            if ($perfShow) {
                $tabs[] = ['performance', 'Performance', 'Prestasi'];
            }
            if ($moneyShow) {
                $tabs[] = ['money', 'Money', 'Wang'];
            }
        @endphp
        @php
            $visibleGroups = \App\Support\ProfileGroups::visible(array_column($tabs, 0));
            $resolved = \App\Support\ProfileGroups::resolve(request()->query('tab'), $visibleGroups);
            $multiSections = collect($visibleGroups)->filter(fn ($panels) => count($panels) > 1)->flatten()->all();
        @endphp
        <style>
            .uj-pg-select { display: none; }
            @media (max-width: 720px) { .uj-pg-bar { display: none !important; } .uj-pg-select { display: block; } }
            .uj-pg-btn:focus-visible, .uj-pg-select:focus-visible { outline: 2px solid var(--ink); outline-offset: 2px; }
        </style>
        <div class="uj-card" data-profile-groups data-active-group="{{ $resolved['group'] }}" data-active-section="{{ $resolved['section'] }}" x-data="{
                group: @js($resolved['group']),
                section: @js($resolved['section']),
                map: @js($visibleGroups),
                has(k) { return (this.map[this.group] || []).includes(k); },
                go(g) { this.group = g; this.section = null; const u = new URL(location.href); u.searchParams.set('tab', g); u.searchParams.delete('edit'); history.replaceState(null, '', u); },
                move(e, step) { const b = [...this.$refs.bar.querySelectorAll('[data-group]')]; const i = b.indexOf(document.activeElement); if (i < 0) { return; } const n = b[(i + step + b.length) % b.length]; n.focus(); this.go(n.dataset.group); },
                init() { if (this.section) { this.$nextTick(() => document.getElementById('sec-' + this.section)?.scrollIntoView({ block: 'start' })); } },
            }">
            @if ($resolved['notice'])
                <div role="status" data-tab-notice style="margin:10px 10px 0;padding:10px 14px;border:1px solid var(--amber-line);background:var(--amber-tint);color:var(--amber-ink);border-radius:8px;font-size:13px;" x-data="{ open: true }" x-show="open">
                    <span x-text="$store.ui.lang==='en' ? 'That page of this profile does not exist or is not open to you, so Overview is shown.' : 'Halaman profil itu tiada atau tidak dibuka kepada anda, jadi Ringkasan dipaparkan.'">That page of this profile does not exist or is not open to you, so Overview is shown.</span>
                </div>
            @endif
            <div class="uj-pg-bar" x-ref="bar" role="tablist" @keydown.arrow-right.prevent="move($event, 1)" @keydown.arrow-left.prevent="move($event, -1)" style="display:flex;gap:4px;padding:6px;border-bottom:1px solid var(--hairline);flex-wrap:wrap;">
                @foreach ($visibleGroups as $gKey => $gPanels)
                    @php [$gEn, $gMs] = \App\Support\ProfileGroups::GROUPS[$gKey]; @endphp
                    <button type="button" role="tab" class="uj-pg-btn" data-group="{{ $gKey }}" @click="go('{{ $gKey }}')"
                        :aria-selected="group === '{{ $gKey }}' ? 'true' : 'false'" :tabindex="group === '{{ $gKey }}' ? 0 : -1"
                        style="font-size:13px;padding:7px 14px;border-radius:7px;white-space:nowrap;cursor:pointer;border:0;transition:background .12s;"
                        :style="group === '{{ $gKey }}' ? { color:'#fff', background:'var(--red)', fontWeight:'600' } : { color:'var(--body)', background:'transparent', fontWeight:'400' }"
                        x-text="$store.ui.lang==='en' ? @js($gEn) : @js($gMs)">{{ $gEn }}</button>
                @endforeach
            </div>
            <div style="padding:8px 10px 0;">
                <select class="uj-pg-select" data-group-select aria-label="Profile group" x-model="group" @change="go(group)" style="{{ $fs }}">
                    @foreach ($visibleGroups as $gKey => $gPanels)
                        @php [$gEn, $gMs] = \App\Support\ProfileGroups::GROUPS[$gKey]; @endphp
                        <option value="{{ $gKey }}" x-text="$store.ui.lang==='en' ? @js($gEn) : @js($gMs)">{{ $gEn }}</option>
                    @endforeach
                </select>
            </div>

            {{-- Overview · career timeline, employment details, skills tags, personality, interests, documents link-out --}}
            <div id="sec-overview" data-section="overview" x-show="has('overview')" class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'overview'])
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Employment' : 'Pekerjaan'">Employment</span></div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:16px 24px;font-size:13px;">
                        <div style="display:flex;flex-direction:column;gap:3px;min-width:0;"><span style="font-size:11px;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? 'Department' : 'Jabatan'">Department</span></span><span style="color:var(--ink);font-weight:500;">{{ $p->department?->name ?? '—' }}</span></div>
                        <div style="display:flex;flex-direction:column;gap:3px;min-width:0;"><span style="font-size:11px;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? 'Branch' : 'Cawangan'">Branch</span></span><span style="color:var(--ink);font-weight:500;">{{ $p->branch?->name ?? '—' }}</span></div>
                        <div style="display:flex;flex-direction:column;gap:3px;min-width:0;"><span style="font-size:11px;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? 'Reports to' : 'Melapor kepada'">Reports to</span></span><span style="color:var(--ink);font-weight:500;">{{ $p->reportsTo?->name ?? '—' }}</span></div>
                        <div style="display:flex;flex-direction:column;gap:3px;min-width:0;"><span style="font-size:11px;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? 'Employment type' : 'Jenis pekerjaan'">Employment type</span></span><span style="color:var(--ink);font-weight:500;">{{ $p->employmentType?->name ?? '—' }}</span></div>
                    </div>
                </div>

                @if ($p->skills)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Skills' : 'Kemahiran'">Skills</span></div>
                    <div style="display:flex;flex-wrap:wrap;gap:7px;">@foreach ($p->skills as $s)<span style="font-size:12px;color:var(--ink);background:var(--canvas);border:1px solid var(--hairline);padding:5px 11px;border-radius:9999px;">{{ $s }}</span>@endforeach</div>
                </div>
                @endif

                @if ($pers && ($profileTestGate ?? false))
                <div>
                    <div class="uj-section-head" style="margin-bottom:14px;"><span x-text="$store.ui.lang==='en' ? 'Personality profile' : 'Profil personaliti'">Personality profile</span></div>
                    <div style="margin-bottom:14px;">
                        <div style="font-size:16px;font-weight:600;color:var(--ink);">{{ $pers['type'] ?? '' }}</div>
                        <div style="font-size:12.5px;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? 'Spirit animal:' : 'Haiwan semangat:'">Spirit animal:</span> <span style="color:var(--red);font-weight:500;">{{ $pers['animal'] ?? '' }}</span></div>
                    </div>
                    <div style="display:flex;flex-direction:column;gap:11px;">
                        @foreach (($pers['traits'] ?? []) as $tr)
                            <div><div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span style="font-size:12px;color:var(--body);">{{ $tr['label'] }}</span><span style="font-size:11px;color:var(--muted);font-family:var(--font-mono);">{{ $tr['pct'] }}%</span></div><div class="uj-progress"><span style="width:{{ $tr['pct'] }}%;background:{{ Amanahku::SWATCH[$tr['color']] ?? 'var(--success)' }};"></span></div></div>
                        @endforeach
                    </div>
                    <div style="margin-top:14px;padding-top:14px;border-top:1px solid var(--hairline-soft);font-size:12px;color:var(--body);line-height:1.5;">{{ $pers['blurb'] ?? '' }}</div>
                </div>
                @endif
                @if ($isOwn && ($profileTestGate ?? false))
                <div>
                    {{-- CR-15: the test lost its sidebar row, so the profile page links to it. --}}
                    <a href="{{ route('app.screen', 'profile-test') }}" class="uj-btn-ghost" style="display:inline-flex;height:36px;align-items:center;padding:0 16px;font-size:13px;text-decoration:none;"><span x-text="$store.ui.lang==='en' ? @js($pers ? 'Retake the Profile Test' : 'Take the Profile Test') : @js($pers ? 'Ambil semula Ujian Profil' : 'Ambil Ujian Profil')">{{ $pers ? 'Retake the Profile Test' : 'Take the Profile Test' }}</span></a>
                </div>
                @endif

                @if ($p->interests)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Career interests' : 'Minat kerjaya'">Career interests</span></div>
                    <div style="display:flex;flex-wrap:wrap;gap:7px;">@foreach ($p->interests as $i)<span style="font-size:12px;color:var(--red);background:var(--red-tint);padding:5px 11px;border-radius:9999px;font-weight:500;">{{ $i }}</span>@endforeach</div>
                </div>
                @endif

                <div>
                    <a href="{{ route('app.screen', 'documents') }}" class="uj-btn-ghost" style="display:inline-flex;height:36px;align-items:center;padding:0 16px;font-size:13px;text-decoration:none;"><span x-text="$store.ui.lang==='en' ? 'Open Documents' : 'Buka Dokumen'">Open Documents</span></a>
                </div>
            </div>

            @if ($employmentGate ?? false)
                {{-- Employment · the Worksy employment record; Timeline · one card per progression row --}}
                <div id="sec-employment" data-section="employment" x-show="has('employment')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'employment'])@include('partials.profile.employment-tab')</div>
                <div id="sec-timeline" data-section="timeline" x-show="has('timeline')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'timeline'])@include('partials.profile.timeline-tab')</div>
            @endif

            @if ($personalGate ?? false)
                {{-- Personal · Worksy personal information; Family · parents, spouse, children, dependents --}}
                <div id="sec-personal" data-section="personal" x-show="has('personal')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'personal'])@include('partials.profile.personal-tab')</div>
                <div id="sec-family" data-section="family" x-show="has('family')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'family'])@include('partials.profile.family-tab')</div>
            @endif

            @if ($bankGate ?? false)
                {{-- Bank & Statutory · the salary structure (SalaryStructure) as Worksy shows it --}}
                <div id="sec-bank" data-section="bank" x-show="has('bank')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'bank'])@include('partials.profile.bank-tab')</div>
            @endif
            @if ($experienceGate ?? false)
                {{-- Experience · TP3, previous employment, education, certificates, awards, languages, training, skills --}}
                <div id="sec-experience" data-section="experience" x-show="has('experience')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'experience'])@include('partials.profile.experience-tab')</div>
            @endif
            @if ($workGate ?? false)
                {{-- Work · work details, work location, assets --}}
                <div id="sec-workinfo" data-section="workinfo" x-show="has('workinfo')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'workinfo'])@include('partials.profile.work-tab')</div>
            @endif
            @if ($attachmentGate ?? false)
                {{-- Dokumen · the person's document folder (HR/management only), same as Peti Dokumen --}}
                <div id="sec-attachment" data-section="attachment" x-show="has('attachment')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'attachment'])@include('partials.profile.attachment-tab')</div>
            @endif

            {{-- Tasks · work items + assigned-tasks box with the Assign modal --}}
            <div id="sec-work" data-section="work" x-show="has('work')" x-cloak style="padding:6px 0;">@include('partials.profile.section-head', ['k' => 'work'])
                <div class="uj-section-head" style="margin:14px 20px 6px;"><span x-text="$store.ui.lang==='en' ? 'Work items' : 'Item kerja'">Work items</span></div>
                @forelse ($wItems as $w)
                    @php [$tl, $tc] = $wTag[$w->type] ?? ['Task', 'var(--info)']; [$sl, $scol] = $wStatus[$w->status] ?? ['—', 'var(--muted)']; @endphp
                    <div class="uj-row" style="display:flex;align-items:center;gap:12px;padding:12px 20px;border-bottom:1px solid var(--hairline-soft);">
                        <div style="flex:1;min-width:0;">
                            <div style="font-size:13.5px;color:var(--ink);font-weight:500;">{{ $w->title }}</div>
                            <div style="font-size:11.5px;color:var(--muted);margin-top:2px;"><span style="color:{{ $tc }};font-weight:600;">{{ $tl }}</span>@if ($w->due_label) · {{ $w->due_label }}@endif</div>
                        </div>
                        @if ($w->priority)<span style="font-size:10.5px;font-weight:600;color:{{ $wPri[$w->priority] ?? 'var(--muted)' }};">{{ ucfirst($w->priority) }}</span>@endif
                        <span style="display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:600;color:{{ $scol }};white-space:nowrap;"><span style="width:8px;height:8px;border-radius:50%;background:{{ $scol }};"></span>{{ $sl }}</span>
                    </div>
                @empty
                    <div style="padding:32px 20px;text-align:center;font-size:13px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'No work items in progress.' : 'Tiada item kerja sedang berjalan.'">No work items in progress.</div>
                @endforelse

                @if (($canAssign ?? false) && ! $isOwn && ! $p->isArchived())
                <div style="padding:18px 20px 4px;" x-data="{ assign: {{ $errors->getBag('assign')->any() ? 'true' : 'false' }} }">
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px;padding-top:8px;">
                        <div class="uj-section-head" style="flex:1;">
                            <span x-text="$store.ui.lang==='en' ? 'Assigned tasks' : 'Tugas diberi'">Assigned tasks</span>
                        </div>
                        <button type="button" @click="assign = true" class="uj-btn-ghost" style="height:30px;padding:0 12px;font-size:12px;">
                            <span x-text="$store.ui.lang==='en' ? 'Assign task' : 'Beri tugas'">Assign task</span>
                        </button>
                    </div>

                    {{-- Tracking list: tasks already assigned to this person, soonest due first. --}}
                    @forelse ($assignedTasks ?? [] as $t)
                        @php
                            $tcol = ['todo' => 'var(--muted)', 'prog' => 'var(--info)', 'review' => 'var(--amber)', 'done' => 'var(--success)'][$t->status] ?? 'var(--muted)';
                            $tlab = ['todo' => 'To Do', 'prog' => 'In Progress', 'review' => 'In Review', 'done' => 'Done'][$t->status] ?? $t->status;
                            $overdue = $t->due_at && $t->status !== 'done' && $t->due_at->isPast();
                        @endphp
                        <div style="display:flex;align-items:flex-start;gap:10px;padding:10px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;margin-top:3px;width:8px;height:8px;border-radius:50%;background:{{ $tcol }};"></span>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:13px;color:var(--ink);font-weight:500;line-height:1.35;">{{ $t->title }}</div>
                                <div style="font-size:11.5px;color:var(--muted);margin-top:3px;">
                                    {{ $tlab }} · {{ $t->assignedBy?->name ?? '—' }}
                                    @if ($t->due_at)<span style="color:{{ $overdue ? 'var(--error)' : 'var(--muted)' }};">· {{ $t->due_at->format('d M') }}{{ $overdue ? ' · overdue' : '' }}</span>@endif
                                </div>
                            </div>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No tasks assigned to this person yet.' : 'Tiada tugas diberi kepada orang ini lagi.'">No tasks assigned to this person yet.</p>
                    @endforelse

                    {{-- Assign modal — teleported to body + centered. --}}
                    <template x-teleport="body">
                    <div x-show="assign" x-cloak @click.self="assign = false"
                         style="position:fixed;inset:0;z-index:120;display:flex;padding:40px 16px;background:rgba(18,18,30,.42);overflow-y:auto;"
                         @keydown.escape.window="assign = false">
                        <form method="post" action="{{ route('work.assign', $p) }}" class="uj-card"
                              style="width:100%;max-width:520px;margin:auto;padding:0;overflow:hidden;">
                            @csrf
                            <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid var(--hairline);">
                                <span style="font-size:13px;font-weight:600;color:var(--ink);">
                                    <span x-text="$store.ui.lang==='en' ? 'Assign a task to' : 'Beri tugas kepada'">Assign a task to</span> {{ $p->name }}
                                </span>
                                <button type="button" @click="assign = false" style="font-size:20px;line-height:1;color:var(--muted);background:transparent;cursor:pointer;">×</button>
                            </div>
                            <div style="padding:20px;display:flex;flex-direction:column;gap:14px;">
                                @if ($errors->getBag('assign')->any())<div style="background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12px;border-radius:8px;padding:8px 11px;">{{ $errors->getBag('assign')->first() }}</div>@endif
                                <div>
                                    <label style="display:block;font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:5px;" x-text="$store.ui.lang==='en' ? 'Title' : 'Tajuk'">Title</label>
                                    <input name="title" maxlength="160" required value="{{ old('title') }}" style="{{ $fs }}" />
                                </div>
                                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                                    <div>
                                        <label style="display:block;font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:5px;" x-text="$store.ui.lang==='en' ? 'Type' : 'Jenis'">Type</label>
                                        <select name="type" style="{{ $fs }}">@foreach (['adhoc' => 'Adhoc', 'task' => 'Task', 'assignment' => 'Assignment'] as $v => $l)<option value="{{ $v }}" @selected(old('type', 'adhoc') === $v)>{{ $l }}</option>@endforeach</select>
                                    </div>
                                    <div>
                                        <label style="display:block;font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:5px;" x-text="$store.ui.lang==='en' ? 'Priority' : 'Keutamaan'">Priority</label>
                                        <select name="priority" style="{{ $fs }}">@foreach (['high' => 'High', 'medium' => 'Medium', 'low' => 'Low'] as $v => $l)<option value="{{ $v }}" @selected(old('priority', 'medium') === $v)>{{ $l }}</option>@endforeach</select>
                                    </div>
                                </div>
                                <div>
                                    <label style="display:block;font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:5px;" x-text="$store.ui.lang==='en' ? 'Due date' : 'Tarikh akhir'">Due date</label>
                                    <input name="due_at" type="date" required value="{{ old('due_at') }}" style="{{ $fs }}" />
                                </div>
                                <div>
                                    <label style="display:block;font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:5px;" x-text="$store.ui.lang==='en' ? 'Description' : 'Penerangan'">Description</label>
                                    <textarea name="description" rows="3" maxlength="5000" style="width:100%;border:1px solid var(--hairline);border-radius:8px;padding:9px 11px;font-size:13px;color:var(--ink);outline:none;resize:vertical;font-family:inherit;">{{ old('description') }}</textarea>
                                </div>
                                <button type="submit" class="uj-btn-primary" style="height:40px;font-size:13px;">
                                    <span x-text="$store.ui.lang==='en' ? 'Assign task' : 'Beri tugas'">Assign task</span>
                                </button>
                            </div>
                        </form>
                    </div>
                    </template>
                </div>
                @endif
            </div>

            {{-- Leave & Attendance · balances by type, request history, this-month attendance --}}
            @if ($leaveGate ?? false)
            <div id="sec-leave" data-section="leave" x-show="has('leave')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'leave'])
                <div>
                    @php
                        $thisYear = now()->year;
                        $nextYear = $thisYear + 1;
                        $trimD = fn ($d) => rtrim(rtrim(number_format((float) $d, 1), '0'), '.');
                    @endphp
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Leave balances' : 'Baki cuti'">Leave balances</span>@if (! empty($leaveYears)) <span style="font-weight:400;color:var(--muted);">· {{ $thisYear }} &amp; {{ $nextYear }}</span>@endif</div>
                    <div style="display:flex;flex-wrap:wrap;gap:10px;">
                        @forelse ($p->leaveBalances as $b)
                            @php $next = $leaveYears[$b->leave_type_id][$nextYear] ?? null; @endphp
                            <div style="min-width:130px;flex:1;border:1px solid var(--hairline-soft);border-radius:8px;padding:10px 12px;">
                                <div style="font-size:11.5px;color:var(--muted);">{{ $b->leaveType?->name ?? '—' }}</div>
                                {{-- A granted type (Replacement) has no yearly entitlement to count
                                     against — its quota is whatever HR granted — so it shows a bare
                                     balance rather than a "/ 0" denominator. Next to it, next year's
                                     balance in December or while next year's leave exists. --}}
                                <div style="display:flex;flex-wrap:wrap;gap:4px 16px;align-items:baseline;">
                                    <div style="font-size:16px;color:var(--ink);font-weight:600;font-family:var(--font-mono);">@if (! empty($leaveYears) && $b->year)<span style="font-size:11px;color:var(--muted);font-weight:500;">{{ $b->year }}</span> @endif{{ $trimD($b->balance) }}@if (! $b->leaveType?->is_hr_granted_only && $b->effectiveEntitlement() > 0) <span style="font-size:11px;color:var(--muted);font-weight:400;">/ {{ $trimD($b->effectiveEntitlement()) }}</span>@endif</div>
                                    @if ($next)
                                        <div style="font-size:16px;color:var(--ink);font-weight:600;font-family:var(--font-mono);"><span style="font-size:11px;color:var(--muted);font-weight:500;">{{ $nextYear }}</span> {{ $trimD($next['left']) }} <span style="font-size:11px;color:var(--muted);font-weight:400;">/ {{ $trimD($next['quota']) }}</span></div>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <div style="padding:24px 4px;text-align:center;font-size:13px;color:var(--muted);width:100%;" x-text="$store.ui.lang==='en' ? 'No leave balances set up.' : 'Tiada baki cuti ditetapkan.'">No leave balances set up.</div>
                        @endforelse
                    </div>
                </div>

                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Leave request history' : 'Sejarah permohonan cuti'">Leave request history</span></div>
                    @forelse ($leaveHistory ?? [] as $lr)
                        @php [$lcol, $len, $lms] = $leaveSt[$lr->status] ?? ['var(--muted)', ucfirst($lr->status), ucfirst($lr->status)]; @endphp
                        <div class="uj-row" style="display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;width:8px;height:8px;border-radius:50%;background:{{ $lcol }};"></span>
                            <div style="flex:1;min-width:0;">
                                @php
                                    $lrFrom = $leaveFacts?->fromBalance($lr);
                                    $lrDecision = $leaveFacts?->decision($lr);
                                @endphp
                                <div style="font-size:13px;color:var(--ink);font-weight:500;">{{ $lr->leaveType?->name ?? '—' }}</div>
                                <div style="font-size:11.5px;color:var(--muted);font-family:var(--font-mono);">{{ $lr->date_from?->format('d M') }} → {{ $lr->wholeDateTo()->format('d M Y') }} · {{ $trimD($lr->wholeDays()) }}d</div>
                                @if ($lrFrom)
                                    <div style="font-size:11.5px;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? 'From balance:' : 'Daripada baki:'">From balance:</span> <span style="color:var(--ink);font-weight:500;" x-text="$store.ui.lang==='en' ? @js($lrFrom['en']) : @js($lrFrom['ms'])">{{ $lrFrom['en'] }}</span>
                                        @if ($lrFrom['early'])<span class="uj-stamp" data-tone="amber" style="white-space:normal;" x-text="$store.ui.lang==='en' ? '2027 leave, paid from 2026' : 'Cuti 2027, dibayar daripada baki 2026'">2027 leave, paid from 2026</span>@endif
                                    </div>
                                @endif
                                <div style="font-size:11.5px;color:var(--muted);">
                                    <span x-text="$store.ui.lang==='en' ? 'Applied' : 'Dimohon'">Applied</span> {{ $lr->created_at?->format('d/m/Y') }}
                                    @if ($lrDecision)
                                        · <span x-text="$store.ui.lang==='en' ? @js($lrDecision['en']) : @js($lrDecision['ms'])">{{ $lrDecision['en'] }}</span> {{ $lrDecision['at']?->format('d/m/Y') }}@if ($lrDecision['by']) <span x-text="$store.ui.lang==='en' ? 'by' : 'oleh'">by</span> {{ $lrDecision['by'] }}@endif
                                    @endif
                                </div>
                            </div>
                            <span style="font-size:11px;font-weight:600;color:{{ $lcol }};white-space:nowrap;" x-text="$store.ui.lang==='en' ? @js($len) : @js($lms)">{{ $len }}</span>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No leave requests yet.' : 'Tiada permohonan cuti lagi.'">No leave requests yet.</p>
                    @endforelse
                </div>

                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Attendance · this month' : 'Kehadiran · bulan ini'">Attendance · this month</span></div>
                    @forelse ($attendance ?? [] as $a)
                        @php
                            $aLate = $a->status === 'late';
                            $aIn   = $a->clock_in ? substr((string) $a->clock_in, 0, 5) : '—';
                            $aOut  = $a->clock_out ? substr((string) $a->clock_out, 0, 5) : '—';
                            $aDot  = $a->clock_in ? ($aLate ? 'var(--amber)' : 'var(--success)') : 'var(--muted-soft)';
                        @endphp
                        <div class="uj-row" style="display:flex;align-items:center;gap:10px;padding:9px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;width:8px;height:8px;border-radius:50%;background:{{ $aDot }};"></span>
                            <span style="font-size:12.5px;color:var(--ink);font-weight:500;min-width:54px;">{{ $a->date->format('d M') }}</span>
                            <span style="font-size:12.5px;color:var(--body);font-family:var(--font-mono);">{{ $aIn }} → {{ $aOut }}</span>
                            @if ($aLate)<span style="font-size:10.5px;color:var(--amber);font-weight:600;margin-left:auto;"><span x-text="$store.ui.lang==='en' ? 'Late' : 'Lewat'">Late</span></span>@endif
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No attendance recorded this month.' : 'Tiada kehadiran direkod bulan ini.'">No attendance recorded this month.</p>
                    @endforelse
                </div>
            </div>
            @endif

            {{-- KPI History · objectives with progress (hidden when Performance module is off) --}}
            @if ($kpiGate ?? false)
            <div id="sec-kpi" data-section="kpi" x-show="has('kpi')" x-cloak style="padding:6px 0;">@include('partials.profile.section-head', ['k' => 'kpi'])
                @forelse ($p->kpiItems as $k)
                    <div style="padding:13px 20px;border-bottom:1px solid var(--hairline-soft);">
                        <div style="display:flex;justify-content:space-between;gap:12px;margin-bottom:7px;">
                            <div style="min-width:0;"><div style="font-size:13.5px;color:var(--ink);font-weight:500;">{{ $k->title }}</div><div style="font-size:11px;color:var(--muted);text-transform:capitalize;">{{ $k->category }}</div></div>
                            <div style="text-align:right;white-space:nowrap;"><span style="font-size:12.5px;color:var(--ink);font-weight:600;font-family:var(--font-mono);">{{ $k->actual }}</span><span style="font-size:11.5px;color:var(--muted);"> / {{ $k->target }}</span></div>
                        </div>
                        <div style="display:flex;align-items:center;gap:8px;"><div class="uj-progress" style="flex:1;"><span style="width:{{ $k->progress }}%;background:{{ Amanahku::SWATCH[$k->status] ?? 'var(--success)' }};"></span></div><span style="font-size:11px;color:var(--muted);font-family:var(--font-mono);">{{ $k->progress }}%</span><span style="font-size:11px;color:var(--muted);">· w{{ $k->weight }}</span></div>
                    </div>
                @empty
                    <div style="padding:32px 20px;text-align:center;font-size:13px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'No KPI objectives set.' : 'Tiada objektif KPI ditetapkan.'">No KPI objectives set.</div>
                @endforelse
            </div>
            @endif

            {{-- Performance · goals, reviews, probation, skill matrix --}}
            @if ($perfShow)
            <div id="sec-performance" data-section="performance" x-show="has('performance')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'performance'])
                @if ($goalsGate ?? false)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Goals' : 'Matlamat'">Goals</span></div>
                    @forelse ($goals ?? [] as $g)
                        <div style="padding:11px 0;border-top:1px solid var(--hairline-soft);">
                            <div style="display:flex;justify-content:space-between;gap:12px;margin-bottom:6px;">
                                <div style="min-width:0;"><div style="font-size:13.5px;color:var(--ink);font-weight:500;">{{ $g->title }}</div><div style="font-size:11px;color:var(--muted);text-transform:capitalize;">{{ $g->category }} · {{ $g->period }}</div></div>
                                <span style="font-size:11px;font-weight:600;color:var(--muted);text-transform:capitalize;white-space:nowrap;">{{ $g->status }}</span>
                            </div>
                            <div style="display:flex;align-items:center;gap:8px;"><div class="uj-progress" style="flex:1;"><span style="width:{{ $g->progress }}%;background:var(--success);"></span></div><span style="font-size:11px;color:var(--muted);font-family:var(--font-mono);">{{ $g->progress }}%</span></div>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No goals set.' : 'Tiada matlamat ditetapkan.'">No goals set.</p>
                    @endforelse
                </div>
                @endif

                @if ($reviewsGate ?? false)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Performance reviews' : 'Penilaian prestasi'">Performance reviews</span></div>
                    @forelse ($reviews ?? [] as $r)
                        <div class="uj-row" style="display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;width:8px;height:8px;border-radius:50%;background:{{ $r->acknowledged_at ? 'var(--success)' : 'var(--amber)' }};"></span>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:13px;color:var(--ink);font-weight:500;">{{ $r->period_label ?? $r->cycle }}</div>
                                <div style="font-size:11.5px;color:var(--muted);font-family:var(--font-mono);">{{ $r->review_date?->format('d M Y') }}</div>
                            </div>
                            <span style="font-size:12.5px;color:var(--ink);font-weight:600;font-family:var(--font-mono);white-space:nowrap;">{{ $r->rating_label ?? $r->overall_rating }}</span>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No performance reviews yet.' : 'Tiada penilaian prestasi lagi.'">No performance reviews yet.</p>
                    @endforelse
                </div>
                @endif

                @if ($probationGate ?? false)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Probation' : 'Percubaan'">Probation</span></div>
                    @forelse ($probation ?? [] as $pr)
                        <div class="uj-row" style="display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;width:8px;height:8px;border-radius:50%;background:{{ $probSt[$pr->status] ?? 'var(--muted)' }};"></span>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:13px;color:var(--ink);font-weight:500;font-family:var(--font-mono);">{{ $pr->start_date?->format('d M Y') }} → {{ $pr->end_date?->format('d M Y') }}</div>
                                <div style="font-size:11.5px;color:var(--muted);">{{ $pr->length_days }} <span x-text="$store.ui.lang==='en' ? 'days' : 'hari'">days</span></div>
                            </div>
                            <span style="font-size:11px;font-weight:600;color:{{ $probSt[$pr->status] ?? 'var(--muted)' }};text-transform:capitalize;white-space:nowrap;">{{ $pr->status }}</span>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No probation record.' : 'Tiada rekod percubaan.'">No probation record.</p>
                    @endforelse
                </div>
                @endif

                @if ($skillsGate ?? false)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Skill matrix' : 'Matriks kemahiran'">Skill matrix</span></div>
                    @forelse ($skills ?? [] as $es)
                        <div class="uj-row" style="display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;width:8px;height:8px;border-radius:50%;background:{{ $es->verified ? 'var(--success)' : 'var(--muted-soft)' }};"></span>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:13px;color:var(--ink);font-weight:500;">{{ $es->skill?->name ?? '—' }}</div>
                                <div style="font-size:11.5px;color:var(--muted);">{{ $es->level_label }}@if (! $es->verified) · <span x-text="$store.ui.lang==='en' ? 'self-rated' : 'nilai sendiri'"></span>@endif</div>
                            </div>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No skills recorded.' : 'Tiada kemahiran direkodkan.'">No skills recorded.</p>
                    @endforelse
                </div>
                @endif
            </div>
            @endif

            {{-- Money · payslips, claims, loans, overtime --}}
            @if ($moneyShow)
            <div id="sec-money" data-section="money" x-show="has('money')" x-cloak class="uj-tab-stack" style="padding:20px;">@include('partials.profile.section-head', ['k' => 'money'])
                @if ($payrollGate ?? false)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Payslips' : 'Slip gaji'">Payslips</span></div>
                    @forelse ($payslips ?? [] as $ps)
                        <div class="uj-row" style="display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;width:8px;height:8px;border-radius:50%;background:var(--success);"></span>
                            <div style="flex:1;min-width:0;">
                                @if (request()->attributes->get('employee')?->id === $ps->employee_id && $ps->payrollRun?->status === 'finalized')
                                    <a href="{{ route('app.screen', ['screen' => 'payroll-my', 'payslip' => $ps->id]) }}" style="font-size:13px;color:var(--ink);font-weight:500;font-family:var(--font-mono);text-decoration:none;">{{ $money($ps->net_pay) }}</a>
                                @else
                                    <div style="font-size:13px;color:var(--ink);font-weight:500;font-family:var(--font-mono);">{{ $money($ps->net_pay) }}</div>
                                @endif
                                <div style="font-size:11.5px;color:var(--muted);">{{ $ps->created_at?->format('d M Y') }}</div>
                            </div>
                            <span style="font-size:11.5px;color:var(--muted);font-family:var(--font-mono);white-space:nowrap;"><span x-text="$store.ui.lang==='en' ? 'Gross' : 'Kasar'"></span> {{ $money($ps->gross) }}</span>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No payslips yet.' : 'Tiada slip gaji lagi.'">No payslips yet.</p>
                    @endforelse
                </div>
                @endif

                @if ($claimsGate ?? false)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Claims' : 'Tuntutan'">Claims</span></div>
                    @forelse ($claims ?? [] as $cl)
                        <div class="uj-row" style="display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;width:8px;height:8px;border-radius:50%;background:{{ $claimSt[$cl->status] ?? 'var(--muted)' }};"></span>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:13px;color:var(--ink);font-weight:500;">{{ $cl->title ?? $cl->type }}</div>
                                <div style="font-size:11.5px;color:var(--muted);font-family:var(--font-mono);">{{ $cl->date?->format('d M Y') }}</div>
                            </div>
                            <div style="text-align:right;white-space:nowrap;">
                                <div style="font-size:13px;color:var(--ink);font-weight:600;font-family:var(--font-mono);">{{ $money($cl->amount) }}</div>
                                <div style="font-size:11px;font-weight:600;color:{{ $claimSt[$cl->status] ?? 'var(--muted)' }};text-transform:capitalize;">{{ $cl->status }}</div>
                            </div>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No claims yet.' : 'Tiada tuntutan lagi.'">No claims yet.</p>
                    @endforelse
                </div>
                @endif

                @if ($loansGate ?? false)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Loans & advances' : 'Pinjaman & pendahuluan'">Loans & advances</span></div>
                    @forelse ($loans ?? [] as $ln)
                        <div class="uj-row" style="display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;width:8px;height:8px;border-radius:50%;background:{{ $loanSt[$ln->status] ?? 'var(--muted)' }};"></span>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:13px;color:var(--ink);font-weight:500;text-transform:capitalize;">{{ $ln->type }}</div>
                                <div style="font-size:11.5px;color:var(--muted);">{{ $ln->installments }} <span x-text="$store.ui.lang==='en' ? 'installments' : 'ansuran'"></span></div>
                            </div>
                            <div style="text-align:right;white-space:nowrap;">
                                <div style="font-size:13px;color:var(--ink);font-weight:600;font-family:var(--font-mono);">{{ $money($ln->amount) }}</div>
                                <div style="font-size:11px;font-weight:600;color:{{ $loanSt[$ln->status] ?? 'var(--muted)' }};text-transform:capitalize;">{{ $ln->status }}</div>
                            </div>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No loans or advances.' : 'Tiada pinjaman atau pendahuluan.'">No loans or advances.</p>
                    @endforelse
                </div>
                @endif

                @if ($overtimeGate ?? false)
                <div>
                    <div class="uj-section-head" style="margin-bottom:12px;"><span x-text="$store.ui.lang==='en' ? 'Overtime' : 'Kerja lebih masa'">Overtime</span></div>
                    @forelse ($overtime ?? [] as $ot)
                        <div class="uj-row" style="display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--hairline-soft);">
                            <span style="flex-shrink:0;width:8px;height:8px;border-radius:50%;background:{{ $otSt[$ot->status] ?? 'var(--muted)' }};"></span>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:13px;color:var(--ink);font-weight:500;font-family:var(--font-mono);">{{ $ot->ot_date?->format('d M Y') }}</div>
                                <div style="font-size:11.5px;color:var(--muted);">{{ $ot->hours }}h · ×{{ $ot->rate_multiplier }}</div>
                            </div>
                            <span style="font-size:11px;font-weight:600;color:{{ $otSt[$ot->status] ?? 'var(--muted)' }};text-transform:capitalize;white-space:nowrap;">{{ $ot->status }}</span>
                        </div>
                    @empty
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'No overtime records.' : 'Tiada rekod kerja lebih masa.'">No overtime records.</p>
                    @endforelse
                </div>
                @endif
            </div>
            @endif

        </div>
    </div>
@endif
@endsection
