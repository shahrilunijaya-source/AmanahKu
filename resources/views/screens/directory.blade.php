@extends('layouts.app')

@php use App\Support\Amanahku; @endphp

@section('screen')
@php $fs = 'height:40px;padding:0 11px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;background:#fff;color:var(--ink);outline:none;'; @endphp
@include('partials.guide', [
    'key' => 'directory',
    'en'  => [
        'title' => 'Employee directory',
        'body'  => 'The searchable list of everyone in the company across all branches and departments. Search by name, filter by department or status, and click any person to open their full profile. To add or import staff, go to Administration → Add & Import Staff.',
    ],
    'ms'  => [
        'title' => 'Direktori pekerja',
        'body'  => 'Senarai semua orang dalam syarikat merentas semua cawangan dan jabatan yang boleh dicari. Cari ikut nama, tapis ikut jabatan atau status, dan klik mana-mana orang untuk buka profil penuh mereka. Untuk tambah atau import staf, pergi ke Pentadbiran → Tambah & Import Staf.',
    ],
])
<div>

@php $leaverPlan = session('leaverPlan'); @endphp
<div class="uj-card" x-data="{ leaverOpen: {{ $leaverPlan ? 'true' : 'false' }} }">
    <form method="get" action="{{ route('app.screen', 'directory') }}" style="padding:16px 20px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;border-bottom:1px solid var(--hairline);">
        @if ($archived ?? false)<input type="hidden" name="view" value="archived" />@endif
        <div style="position:relative;flex:1;min-width:220px;">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--muted-soft)" stroke-width="2" stroke-linecap="round" style="position:absolute;left:11px;top:50%;transform:translateY(-50%);"><circle cx="11" cy="11" r="8"></circle><path d="M21 21l-4-4"></path></svg>
            <input name="q" value="{{ $filters['q'] }}" :placeholder="$store.ui.lang==='en' ? 'Search employees…' : 'Cari pekerja…'" style="width:100%;height:36px;padding:0 12px 0 33px;background:var(--canvas);border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;color:var(--ink);" />
        </div>
        <select name="dept" onchange="this.form.submit()" style="height:36px;padding:0 10px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;color:var(--body);background:#fff;">
            <option value="" x-text="$store.ui.lang==='en' ? 'All departments' : 'Semua jabatan'">All departments</option>
            @foreach ($departments as $d)<option value="{{ $d }}" @selected($filters['dept'] === $d)>{{ $d }}</option>@endforeach
        </select>
        <select name="status" onchange="this.form.submit()" style="height:36px;padding:0 10px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;color:var(--body);background:#fff;">
            <option value="" x-text="$store.ui.lang==='en' ? 'All status' : 'Semua status'">All status</option>
            @foreach (['active' => 'Active', 'probation' => 'Probation', 'on_leave' => 'On Leave'] as $v => $l)<option value="{{ $v }}" @selected($filters['status'] === $v)>{{ $l }}</option>@endforeach
        </select>
        <button type="submit" class="uj-btn-primary" style="height:36px;padding:0 14px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Search' : 'Cari'">Search</span></button>
        @if ($canArchive ?? false)
            @if ($archived ?? false)
                <a href="{{ route('app.screen', 'directory') }}" class="uj-btn-ghost" style="display:inline-flex;align-items:center;height:36px;padding:0 14px;font-size:13px;text-decoration:none;margin-left:auto;"><span x-text="$store.ui.lang==='en' ? 'Back to active' : 'Kembali ke aktif'">Back to active</span></a>
                <button type="button" @click="leaverOpen = ! leaverOpen" class="uj-btn-ghost" style="height:36px;padding:0 14px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Upload leaver dates' : 'Muat naik tarikh berhenti'">Upload leaver dates</span></button>
            @else
                <a href="{{ route('app.screen', ['screen' => 'directory', 'view' => 'archived']) }}" class="uj-btn-ghost" style="display:inline-flex;align-items:center;height:36px;padding:0 14px;font-size:13px;text-decoration:none;margin-left:auto;"><span x-text="$store.ui.lang==='en' ? 'Archived' : 'Diarkib'">Archived</span>@if (($archivedCount ?? 0) > 0)<span style="margin-left:7px;background:var(--hairline);color:var(--muted);border-radius:9px;padding:1px 7px;font-size:11px;font-weight:600;">{{ $archivedCount }}</span>@endif</a>
            @endif
        @endif
    </form>

    @if (($archived ?? false) && ($canArchive ?? false))
    {{-- Upload leaver dates. Picking a file submits it straight to LeaverBackfillController::preview (writes nothing); Apply posts the ready rows back and the server checks them again. --}}
    <div x-show="leaverOpen" x-cloak
         x-transition:enter="uj-leaver-enter" x-transition:enter-start="uj-leaver-from" x-transition:leave="uj-leaver-leave" x-transition:leave-end="uj-leaver-from"
         style="padding:16px 20px;border-bottom:1px solid var(--hairline);display:flex;flex-direction:column;gap:12px;">
        <div style="display:flex;align-items:center;gap:12px;">
            <p style="flex:1;font-size:12.5px;color:var(--muted);margin:0;">
                <span x-text="$store.ui.lang==='en' ? 'Records leaving dates for resigned staff and archives them on their last day. CSV columns:' : 'Rekod tarikh berhenti staf yang telah berhenti dan arkibkan mereka pada hari terakhir. Lajur CSV:'"></span>
                <span style="font-family:var(--font-mono);font-size:11.5px;">name, last_working_day, resigned_on, joined_on</span>
            </p>
            <form method="post" action="{{ route('leavers.preview') }}" enctype="multipart/form-data">
                @csrf
                <label class="uj-btn-ghost" style="display:inline-flex;align-items:center;height:32px;padding:0 12px;font-size:12.5px;cursor:pointer;">
                    <input type="file" name="file" accept=".csv,text/csv" required style="display:none;" @change="$el.form.requestSubmit()" />
                    <span x-text="$store.ui.lang==='en' ? @js($leaverPlan ? 'Choose another file' : 'Choose CSV') : @js($leaverPlan ? 'Pilih fail lain' : 'Pilih CSV')"></span>
                </label>
            </form>
        </div>

        @if ($leaverPlan)
            @php
                // Ready rows first, then already done, then skipped.
                $leaverRows = collect($leaverPlan)->sortBy(fn ($r) => ['ready' => 0, 'done' => 1, 'skipped' => 2][$r['outcome']] ?? 3)->values();
                $leaverReady = $leaverRows->where('outcome', 'ready')->values();
                $leaverDate = fn (string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? \Carbon\Carbon::parse($d)->format('j M Y') : $d;
            @endphp
            <div>
                @foreach ($leaverRows as $r)
                    <div style="display:flex;align-items:baseline;gap:12px;padding:9px 0;{{ $loop->first ? '' : 'border-top:1px solid var(--hairline-soft);' }}">
                        <div style="flex:1;min-width:0;">
                            <div style="font-size:13px;color:{{ $r['outcome'] === 'ready' ? 'var(--ink)' : 'var(--muted)' }};">{{ $r['name'] }}</div>
                            @if ($r['outcome'] !== 'skipped')
                                <div style="font-size:11.5px;color:var(--muted);margin-top:2px;">
                                    <span x-text="$store.ui.lang==='en' ? 'Last day' : 'Hari terakhir'">Last day</span> {{ $leaverDate($r['last_working_day']) }}@if ($r['resigned_on'] !== '') · <span x-text="$store.ui.lang==='en' ? 'notice' : 'notis'">notice</span> {{ $leaverDate($r['resigned_on']) }}@endif @if ($r['joined_on'] !== '') · <span x-text="$store.ui.lang==='en' ? 'joined' : 'mula'">joined</span> {{ $leaverDate($r['joined_on']) }}@endif
                                </div>
                            @endif
                        </div>
                        <span style="font-size:12px;text-align:right;max-width:55%;color:{{ $r['outcome'] === 'skipped' ? 'var(--amber-ink)' : 'var(--muted)' }};">{{ ucfirst($r['detail']) }}</span>
                    </div>
                @endforeach
            </div>
            @if ($leaverReady->isNotEmpty())
                <form method="post" action="{{ route('leavers.apply') }}" style="display:flex;justify-content:flex-end;"
                      @submit.prevent="$store.ask.form($el, { title: $store.ui.lang==='en' ? @js('Apply to '.$leaverReady->count().' '.($leaverReady->count() === 1 ? 'person' : 'people').'?') : @js('Guna untuk '.$leaverReady->count().' orang?'), body: $store.ui.lang==='en' ? 'Their leaving dates are recorded and they are archived on their last working day. Their login then opens only their payslips, and open work goes to their manager.' : 'Tarikh berhenti mereka direkod dan mereka diarkibkan pada hari bekerja terakhir. Log masuk mereka kemudian hanya membuka slip gaji mereka, dan kerja terbuka diserahkan kepada pengurus.', ok: $store.ui.lang==='en' ? 'Apply' : 'Guna' })">
                    @csrf
                    @foreach ($leaverReady as $i => $r)
                        @foreach (['name', 'last_working_day', 'resigned_on', 'joined_on'] as $field)
                            <input type="hidden" name="rows[{{ $i }}][{{ $field }}]" value="{{ $r[$field] }}" />
                        @endforeach
                    @endforeach
                    <button type="submit" class="uj-btn-primary" style="height:34px;padding:0 14px;font-size:12.5px;"><span x-text="$store.ui.lang==='en' ? @js('Apply to '.$leaverReady->count().' '.($leaverReady->count() === 1 ? 'person' : 'people')) : @js('Guna untuk '.$leaverReady->count().' orang')"></span></button>
                </form>
            @endif
        @endif
    </div>
    @endif

    @php
        $dirGrid = ($canSeeSalary ?? false)
            ? '2fr 1.4fr 1.2fr 1fr 0.9fr 1fr 1.1fr'
            : '2fr 1.4fr 1.2fr 1fr 1fr 1.1fr';
    @endphp
    <div style="display:grid;grid-template-columns:{{ $dirGrid }};gap:8px;padding:12px 20px;font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:0.5px;border-bottom:1px solid var(--hairline-soft);"><span x-text="$store.ui.lang==='en' ? 'Employee' : 'Pekerja'">Employee</span><span x-text="$store.ui.lang==='en' ? 'Position' : 'Jawatan'">Position</span><span x-text="$store.ui.lang==='en' ? 'Department' : 'Jabatan'">Department</span><span x-text="$store.ui.lang==='en' ? 'Branch' : 'Cawangan'">Branch</span>@if ($canSeeSalary ?? false)<span x-text="$store.ui.lang==='en' ? 'Salary' : 'Gaji'">Salary</span>@endif<span x-text="$store.ui.lang==='en' ? 'Status' : 'Status'">Status</span>@if ($archived ?? false)<span x-text="$store.ui.lang==='en' ? 'Action' : 'Tindakan'">Action</span>@else<span x-text="$store.ui.lang==='en' ? 'Workload' : 'Beban kerja'">Workload</span>@endif</div>

    @php $isArchived = $archived ?? false; @endphp
    @forelse ($employees as $e)
        @php
            $stColor = ['active' => 'var(--success)', 'probation' => 'var(--amber)', 'on_leave' => 'var(--muted)', 'resigned' => 'var(--error)'][$e->status] ?? 'var(--body)';
            $stLabel = ['active' => 'Active', 'probation' => 'Probation', 'on_leave' => 'On Leave', 'resigned' => 'Resigned'][$e->status] ?? $e->status;
            $rowStyle = 'display:grid;grid-template-columns:'.$dirGrid.';gap:8px;padding:13px 20px;border-bottom:1px solid var(--hairline-soft);align-items:center;';
        @endphp
        {{-- Archived rows are non-clickable (they carry a Restore form, so they can't be wrapped in an <a>); active rows link straight to the profile. --}}
        @if ($isArchived)
        <div style="{{ $rowStyle }}">
        @else
        <a href="{{ route('app.screen', ['screen' => 'profile', 'emp' => $e->id]) }}" class="uj-row group" style="text-decoration:none;{{ $rowStyle }}">
        @endif
            <div style="display:flex;align-items:center;gap:11px;min-width:0;"><div style="width:34px;height:34px;border-radius:50%;background:{{ $e->avatar_color }};color:#fff;display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:600;flex-shrink:0;">{{ $e->initials }}</div><div style="min-width:0;"><div style="font-size:13.5px;color:var(--ink);font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $e->display_name }}@if ($e->payroll_only) <span class="uj-stamp" data-tone="amber" x-text="$store.ui.lang==='en'?'Payroll only':'Gaji sahaja'">Payroll only</span>@endif</div><div style="font-size:11.5px;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">@if ($isArchived && $e->archived_at)<span x-text="$store.ui.lang==='en' ? 'Archived' : 'Diarkib'">Archived</span> {{ $e->archived_at->format('d M Y') }}@else{{ $e->email }}@endif</div></div>@if (($canSetPayrollOnly ?? false) && ! $isArchived)
                {{-- Payroll-only eye: shows on row hover (always when hidden). Posts through the shared form below the list. --}}
                <button type="button" @click.prevent.stop="$dispatch('payroll-only', { url: @js(route('employees.payroll-only', $e)), name: @js($e->name), on: {{ $e->payroll_only ? 'false' : 'true' }} })"
                        class="{{ $e->payroll_only ? '' : 'opacity-0 group-hover:opacity-100 focus-visible:opacity-100 [@media(hover:none)]:opacity-100' }}"
                        style="margin-left:auto;flex-shrink:0;width:28px;height:28px;display:inline-flex;align-items:center;justify-content:center;border-radius:6px;background:transparent;cursor:pointer;color:{{ $e->payroll_only ? 'var(--amber-ink)' : 'var(--muted)' }};"
                        :title="$store.ui.lang==='en' ? {{ $e->payroll_only ? "'Show in attendance, timesheets and reports again'" : "'Hide from attendance, timesheets and reports (still paid)'" }} : {{ $e->payroll_only ? "'Papar semula dalam kehadiran, lembaran masa dan laporan'" : "'Sembunyikan daripada kehadiran, lembaran masa dan laporan (masih dibayar)'" }}"
                        :aria-label="$store.ui.lang==='en' ? {{ $e->payroll_only ? "'Show again'" : "'Hide (payroll only)'" }} : {{ $e->payroll_only ? "'Papar semula'" : "'Sembunyikan (gaji sahaja)'" }}">
                    @if ($e->payroll_only)
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.7 5.1A10.4 10.4 0 0 1 12 5c7 0 10 7 10 7a13.2 13.2 0 0 1-1.7 2.7"/><path d="M6.6 6.6A13.5 13.5 0 0 0 2 12s3 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><line x1="2" y1="2" x2="22" y2="22"/></svg>
                    @else
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    @endif
                </button>
            @endif</div>
            <span style="font-size:13px;color:var(--body);">{{ $e->positionBand?->title ?? '—' }}</span>
            <span style="font-size:13px;color:var(--body);">{{ $e->department?->name }}</span>
            <span style="font-size:13px;color:var(--body);">{{ $e->branch?->name }}</span>
            @if ($canSeeSalary ?? false)<span style="font-size:12.5px;color:var(--body);font-family:var(--font-mono);">{{ $e->salary ? 'RM '.number_format((float) $e->salary, 0) : '—' }}</span>@endif
            <span style="font-size:12px;font-weight:600;color:{{ $stColor }};">{{ $stLabel }}</span>
            @if ($isArchived && ! $e->archived_at)
            {{-- Resigned but never archived (no offboarding case closed them out): offer the archive step itself, which also detaches their login and reporting lines. --}}
            <div style="display:flex;gap:8px;align-items:center;">
                <form method="post" action="{{ route('employees.destroy', $e) }}" @submit.prevent="$store.ask.form($el, { title: $store.ui.lang==='en' ? @js('Archive '.$e->name.'?') : @js('Arkibkan '.$e->name.'?'), body: $store.ui.lang==='en' ? 'They have resigned. Once archived, their login opens only their payslips, and any open work goes to their manager.' : 'Mereka telah berhenti. Selepas diarkibkan, log masuk mereka hanya membuka slip gaji mereka, dan kerja terbuka diserahkan kepada pengurus.', ok: $store.ui.lang==='en' ? 'Archive' : 'Arkibkan' })">
                    @csrf
                    <button type="submit" class="uj-btn-ghost" style="height:30px;padding:0 14px;font-size:12px;"><span x-text="$store.ui.lang==='en' ? 'Archive' : 'Arkibkan'">Archive</span></button>
                </form>
            </div>
            @elseif ($isArchived)
            <div style="display:flex;gap:8px;align-items:center;">
                <form method="post" action="{{ route('employees.restore', $e) }}" @submit.prevent="$store.ask.form($el, { title: $store.ui.lang==='en' ? @js('Restore '.$e->name.'?') : @js('Pulihkan '.$e->name.'?'), body: $store.ui.lang==='en' ? 'They go back into the directory and every staff picker.' : 'Mereka kembali ke direktori dan setiap pemilih staf.', ok: $store.ui.lang==='en' ? 'Restore' : 'Pulihkan' })">
                    @csrf
                    <button type="submit" class="uj-btn-ghost" style="height:30px;padding:0 14px;font-size:12px;"><span x-text="$store.ui.lang==='en' ? 'Restore' : 'Pulihkan'">Restore</span></button>
                </form>
                {{-- Permanent delete: type-to-confirm because it is irreversible and cascades history. The server refuses if the person has payroll records. --}}
                <form method="post" action="{{ route('employees.force-delete', $e) }}" @submit.prevent="$store.ask.form($el, { title: $store.ui.lang==='en' ? @js('Permanently delete '.$e->name.'?') : @js('Padam '.$e->name.' secara kekal?'), body: $store.ui.lang==='en' ? 'This cannot be undone. Type the full name to confirm.' : 'Tindakan ini tidak boleh dibuat asal. Taip nama penuh untuk sahkan.', ok: $store.ui.lang==='en' ? 'Delete' : 'Padam', match: @js($e->name) })">
                    @csrf
                    <button type="submit" class="uj-btn-ghost" style="height:30px;padding:0 14px;font-size:12px;color:var(--red);border-color:var(--red);"><span x-text="$store.ui.lang==='en' ? 'Delete' : 'Padam'">Delete</span></button>
                </form>
            </div>
            @else
            <span style="display:inline-flex;align-items:center;gap:7px;font-size:12.5px;color:var(--body);"><span style="width:9px;height:9px;border-radius:50%;background:{{ Amanahku::SWATCH[$e->workload] }};"></span>{{ $e->workload_label }}</span>
            @endif
        @if ($isArchived)
        </div>
        @else
        </a>
        @endif
    @empty
        <div style="padding:48px 24px;text-align:center;font-size:13.5px;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? ({{ $isArchived ? "'No archived staff.'" : "'No employees match your search.'" }}) : ({{ $isArchived ? "'Tiada staf diarkibkan.'" : "'Tiada pekerja sepadan dengan carian anda.'" }})"></span></div>
    @endforelse

    {{-- Payroll-only eye handler (a <form> can't sit inside the row's <a>, so the rows dispatch
         an event here). Hiding opens an in-page dialog for the reason, which
         EmployeeController::payrollOnly writes to the audit log; native prompt() is avoided
         because embedded browsers (VS Code's) refuse it. Showing again posts straight away. --}}
    @if (($canSetPayrollOnly ?? false) && ! $isArchived)
        <div x-data="{ open: false, url: '', name: '' }"
             @payroll-only.window="url = $event.detail.url; name = $event.detail.name;
                 if ($event.detail.on) { open = true; $nextTick(() => $refs.reason.focus()); } else { $nextTick(() => $refs.show.submit()); }">
            <form x-ref="show" method="post" :action="url" style="display:none;">
                @csrf
                <input type="hidden" name="payroll_only" value="0" />
            </form>
            <template x-teleport="body">
                <div x-show="open" x-cloak @click.self="open = false" @keydown.escape.window="open = false"
                     style="position:fixed;inset:0;z-index:120;display:flex;padding:40px 16px;background:rgba(18,18,30,.42);overflow-y:auto;">
                    <form method="post" :action="url" class="uj-card" style="width:100%;max-width:440px;margin:auto;padding:20px;display:flex;flex-direction:column;gap:12px;">
                        @csrf
                        <input type="hidden" name="payroll_only" value="1" />
                        <b style="font-size:14px;color:var(--ink);" x-text="($store.ui.lang==='en' ? 'Hide ' : 'Sembunyikan ') + name + '?'"></b>
                        <p style="font-size:12.5px;color:var(--muted);margin:0;" x-text="$store.ui.lang==='en' ? 'They stay in payroll and are still paid, but drop out of attendance, timesheets and reports.' : 'Mereka kekal dalam gaji dan masih dibayar, tetapi tidak lagi dipaparkan dalam kehadiran, lembaran masa dan laporan.'"></p>
                        <input x-ref="reason" name="reason" type="text" required maxlength="255"
                               :placeholder="$store.ui.lang==='en' ? 'Reason (goes into the audit log)' : 'Sebab (direkod dalam log audit)'"
                               :aria-label="$store.ui.lang==='en' ? 'Reason' : 'Sebab'" style="display:block;height:38px;padding:0 11px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;background:#fff;color:var(--ink);width:100%;" />
                        <div style="display:flex;gap:8px;justify-content:flex-end;">
                            <button type="button" @click="open = false" class="uj-btn-ghost" style="height:36px;padding:0 14px;font-size:12.5px;"><span x-text="$store.ui.lang==='en' ? 'Cancel' : 'Batal'">Cancel</span></button>
                            <button type="submit" class="uj-btn-primary" style="height:36px;padding:0 14px;font-size:12.5px;"><span x-text="$store.ui.lang==='en' ? 'Hide' : 'Sembunyikan'">Hide</span></button>
                        </div>
                    </form>
                </div>
            </template>
        </div>
    @endif

    <div style="padding:14px 20px;display:flex;align-items:center;justify-content:space-between;">
        <span style="font-size:12.5px;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? 'Showing' : 'Memaparkan'">Showing</span> {{ $employees->count() }} <span x-text="$store.ui.lang==='en' ? 'of' : 'daripada'">of</span> {{ $total }} <span x-text="$store.ui.lang==='en' ? 'employees' : 'pekerja'">employees</span></span>
        <div>{{ $employees->onEachSide(1)->links() }}</div>
    </div>
</div>
</div>
@endsection
