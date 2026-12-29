@extends('layouts.app')

@section('screen')
@include('partials.guide', [
    'key' => 'leave-setup',
    'en'  => [
        'title' => 'Leave setup',
        'body'  => 'Set each person\'s opening leave balance, per leave type. Use this to carry forward balances from your previous system when you first go live — type the number of days each person has left, then save. These are the live balances: monthly accrual adds to them, and approved leave is deducted from them.',
        'who'   => 'HR & Management',
        'steps' => [
            'Open the Balances tab and find the person. Each column is one leave type (annual, sick, and so on).',
            'Tick the types that apply to them — untick one and it stops being offered to them, so an intern gets no annual leave.',
            'Type the days they are carrying forward into the matching cell. Leave a cell blank to keep its current balance.',
            'Click "Save balances" at the bottom. The numbers show immediately on each profile and dashboard.',
        ],
    ],
    'ms'  => [
        'title' => 'Tetapan cuti',
        'body'  => 'Tetapkan baki cuti permulaan setiap orang, mengikut jenis cuti. Gunakan ini untuk membawa ke hadapan baki daripada sistem terdahulu semasa mula guna — taip bilangan hari yang tinggal bagi setiap orang, kemudian simpan. Ini adalah baki langsung: hari yang diperoleh setiap bulan ditambah kepadanya, dan cuti diluluskan ditolak daripadanya.',
        'who'   => 'HR & Pengurusan',
        'steps' => [
            'Buka tab Baki dan cari orang itu. Setiap lajur ialah satu jenis cuti (tahunan, sakit, dan sebagainya).',
            'Tandakan jenis yang layak untuknya — buang tanda dan jenis itu tidak lagi ditawarkan, jadi pelatih tiada cuti tahunan.',
            'Taip hari yang dibawa ke hadapan dalam sel yang berkaitan. Biarkan sel kosong untuk kekalkan baki semasanya.',
            'Klik "Simpan baki" di bawah. Nombor akan dipapar serta-merta pada setiap profil dan papan pemuka.',
        ],
    ],
])

@php
    // One screen, four jobs: the type list, the holiday calendar, the per-person balance
    // grid, and granting replacement quota. They used to stack into one very long page.
    // The tab lives in ?tab= so a redirect after a save comes back to the same one.
    $setupTabs = ['types', 'holidays', 'balances', 'replacement'];
    $initialTab = in_array(request()->query('tab'), $setupTabs, true) ? request()->query('tab') : 'types';
@endphp

<div x-data="{
        tab: @js($initialTab),
        {{-- The page intro speaks for the tab that is open; the header listens for uj-page-sub. --}}
        intros: {
            types: { en: 'Set the rules for each leave type: how many days a year, what happens to unused days, and how staff apply.', ms: 'Tetapkan peraturan setiap jenis cuti: berapa hari setahun, apa jadi pada baki yang tidak habis, dan cara staf memohon.' },
            holidays: { en: 'The public holidays that leave and attendance count around.', ms: 'Cuti umum yang diambil kira oleh cuti dan kehadiran.' },
            balances: { en: 'Set each person\'s opening leave balance: carry forward balances from your previous system.', ms: 'Tetapkan baki cuti permulaan setiap orang: bawa ke hadapan baki daripada sistem terdahulu anda.' },
            replacement: { en: 'Give staff the days they earned by working a rest day.', ms: 'Beri staf hari yang diperoleh kerana bekerja pada hari rehat.' },
        },
        init() { this.$nextTick(() => this.$dispatch('uj-page-sub', this.intros[this.tab])); },
        go(t) {
            this.tab = t;
            this.$dispatch('uj-page-sub', this.intros[t]);
            // Keep the URL honest without navigating, so a save (which redirects back) and
            // a shared link both land on the tab you were on.
            const u = new URL(window.location);
            t === 'types' ? u.searchParams.delete('tab') : u.searchParams.set('tab', t);
            history.replaceState(null, '', u);
        },
    }">

    <div class="uj-lv-tabs" role="tablist" style="margin-bottom:16px;">
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'types' ? '' : null"
                :aria-selected="tab === 'types'" @click="go('types')">
            <span x-text="$store.ui.lang==='en' ? 'Leave types' : 'Jenis cuti'">Leave types</span>
        </button>
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'holidays' ? '' : null"
                :aria-selected="tab === 'holidays'" @click="go('holidays')">
            <span x-text="$store.ui.lang==='en' ? 'Public holidays' : 'Cuti umum'">Public holidays</span>
        </button>
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'balances' ? '' : null"
                :aria-selected="tab === 'balances'" @click="go('balances')">
            <span x-text="$store.ui.lang==='en' ? 'Balances' : 'Baki'">Balances</span>
        </button>
        <button type="button" class="uj-lv-tab" role="tab" :data-on="tab === 'replacement' ? '' : null"
                :aria-selected="tab === 'replacement'" @click="go('replacement')">
            <span x-text="$store.ui.lang==='en' ? 'Replacement' : 'Cuti ganti'">Replacement</span>
        </button>
    </div>

    <div role="tabpanel" x-show="tab === 'types'" x-cloak>
    {{-- ============================ LEAVE TYPES ============================
         The master list every opening balance + request is set against. Managed here
         because Leave Setup is where "no leave types yet" otherwise dead-ends. --}}
    <div style="display:flex;align-items:center;gap:9px;margin:0 0 11px;">
        <h2 style="font-size:14px;font-weight:600;color:var(--ink);margin:0;"><span x-text="$store.ui.lang==='en' ? 'Leave types' : 'Jenis cuti'">Leave types</span></h2>
        <span style="font-size:11px;font-weight:600;color:var(--muted);background:var(--canvas);border:1px solid var(--hairline);padding:2px 9px;border-radius:9999px;">{{ $leaveTypes->count() }}</span>
    </div>

    @if ($leaveTypes->isEmpty())
        <div class="uj-card" style="padding:20px;margin-bottom:14px;">
            <p style="font-size:13px;color:var(--muted);margin:0 0 12px;"><span x-text="$store.ui.lang==='en' ? 'No leave types yet. Load the standard Malaysian set to start, then tweak the numbers — or add your own below.' : 'Tiada jenis cuti lagi. Muat set standard Malaysia untuk mula, kemudian laras nombornya — atau tambah sendiri di bawah.'">No leave types yet.</span></p>
            <form method="post" action="{{ route('leave.types.standard') }}">
                @csrf
                <button type="submit" class="uj-btn-primary" style="height:40px;padding:0 18px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Load standard Malaysian set' : 'Muat set standard Malaysia'">Load standard Malaysian set</span></button>
            </form>
            @include('partials.coachmark', [
                'key' => 'guide-leave-types',
                'when' => "\$store.guide.current === 'leave_types'",
                'anchor' => 'button[type=submit]',
                'en' => ['title' => 'Load the standard set', 'body' => 'Click Load standard Malaysian set. You can change the days on each type after; one type is enough for staff to be let in.'],
                'ms' => ['title' => 'Muat set standard', 'body' => 'Klik Muat set standard Malaysia. Anda boleh ubah bilangan hari setiap jenis selepas itu; satu jenis sudah cukup untuk staf dibenarkan masuk.'],
            ])
        </div>
    @endif

    <div class="uj-card" style="padding:0;margin-bottom:14px;" x-data="{ open: @js(old('_form') === 'new') }">
        <button @click="open = ! open" type="button" :aria-expanded="open" style="width:100%;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 20px;background:none;cursor:pointer;border:0;">
            <span style="display:flex;align-items:center;gap:9px;font-size:13.5px;font-weight:600;color:var(--ink);">
                <span aria-hidden="true" style="width:24px;height:24px;border-radius:7px;background:var(--red-tint);color:var(--red);display:flex;align-items:center;justify-content:center;font-size:16px;line-height:1;">+</span>
                <span x-text="$store.ui.lang==='en' ? 'Add leave type' : 'Tambah jenis cuti'">Add leave type</span>
            </span>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" :style="open ? 'transform:rotate(180deg);transition:.15s' : 'transition:.15s'"><path d="M6 9l6 6 6-6"/></svg>
        </button>
        <div x-show="open" x-cloak style="padding:18px 22px;border-top:1px solid var(--hairline);">
            @include('partials.leave-type-form', ['type' => null, 'allLeaveTypes' => $leaveTypes, 'action' => route('leave.types.store')])
        </div>
    </div>

    {{-- A type with balances or requests cannot be deleted. Nothing to decide, so this is
         a message with one neutral OK, not the confirm dialog (red is for deleting). --}}
    <dialog x-data="{ title: { en: '', ms: '' } }" @lt-in-use.window="title = $event.detail; $el.showModal()" id="lt-in-use" aria-labelledby="lt-in-use-title"
            style="margin:auto;width:calc(100% - 40px);max-width:420px;padding:24px;border:0;border-radius:16px;box-shadow:0 24px 70px rgba(31,30,26,.30);">
        <form method="dialog" style="display:flex;flex-direction:column;gap:12px;margin:0;">
            <h2 id="lt-in-use-title" style="font-size:16px;font-weight:600;color:var(--ink);margin:0;" x-text="$store.ui.lang==='en' ? title.en : title.ms"></h2>
            <p style="font-size:13.5px;color:var(--muted);margin:0;line-height:1.5;"
               x-text="$store.ui.lang==='en' ? 'Staff already have balances or requests for this leave, so it cannot be deleted. It stays in the list.' : 'Staf sudah ada baki atau permohonan untuk cuti ini, jadi ia tidak boleh dipadam. Ia kekal dalam senarai.'"></p>
            <div style="display:flex;justify-content:flex-end;margin-top:4px;">
                <button type="submit" autofocus class="uj-btn-ghost" style="height:38px;padding:0 20px;font-size:13px;">OK</button>
            </div>
        </form>
    </dialog>
    <style>#lt-in-use::backdrop { background: rgba(31,30,26,.55); backdrop-filter: blur(2px); }</style>

    @foreach ($leaveTypes as $lt)
        @php
            // The closed card says the whole rule in one sentence, in both languages.
            $sentence = \App\Support\LeaveTypeSentence::for($lt, $leaveTypes);
            $inUse = in_array($lt->id, $leaveTypesInUse ?? [], true);
            $msName = \App\Models\LeaveType::malayName($lt->name);
        @endphp
        <div class="uj-card" style="padding:14px 20px;margin-bottom:10px;" x-data="{ edit: @js(old('_form') === (string) $lt->id) }">
            <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
                <div style="flex:1;min-width:220px;">
                    <h3 style="font-size:13.5px;color:var(--ink);font-weight:600;margin:0;">{{ $lt->name }}</h3>
                    <p style="font-size:12.5px;color:var(--muted);margin:3px 0 0;line-height:1.45;" x-text="$store.ui.lang==='en' ? @js($sentence['en']) : @js($sentence['ms'])">{{ $sentence['en'] }}</p>
                </div>
                <button @click="edit = ! edit" type="button" class="uj-btn-ghost" :aria-expanded="edit" style="height:32px;font-size:12px;padding:0 14px;"><span x-text="edit ? ($store.ui.lang==='en' ? 'Close' : 'Tutup') : ($store.ui.lang==='en' ? 'Edit' : 'Sunting')">Edit</span></button>
            </div>
            <div x-show="edit" x-cloak style="margin-top:14px;padding-top:14px;border-top:1px solid var(--hairline-soft);">
                @include('partials.leave-type-form', ['type' => $lt, 'allLeaveTypes' => $leaveTypes, 'action' => route('leave.types.update', $lt)])
                {{-- Delete sits under the form, quieter than Edit, and says what it does first.
                     A type with balances or requests cannot go (the server refuses too). --}}
                <form method="post" action="{{ route('leave.types.delete', $lt) }}" style="margin-top:14px;padding-top:12px;border-top:1px solid var(--hairline-soft);"
                      @submit.prevent="@if ($inUse) $dispatch('lt-in-use', { en: @js($lt->name.' cannot be deleted'), ms: @js($msName.' tidak boleh dipadam') }) @else $store.ask.form($el, { title: $store.ui.lang==='en' ? @js('Delete '.$lt->name.'?') : @js('Padam '.$msName.'?'), body: $store.ui.lang==='en' ? @js('It leaves the list and staff can no longer apply for it. Any type taken from it goes back to its own balance. This cannot be undone.') : @js('Ia dibuang daripada senarai dan staf tidak boleh memohonnya lagi. Jenis yang diambil daripadanya kembali kepada baki sendiri. Ini tidak boleh dibatalkan.'), ok: $store.ui.lang==='en' ? 'Delete' : 'Padam' }) @endif">
                    @csrf
                    <button type="submit" style="background:none;border:0;padding:0;font-size:12px;color:var(--muted);cursor:pointer;text-decoration:underline;"><span x-text="$store.ui.lang==='en' ? 'Delete this leave type' : 'Padam jenis cuti ini'">Delete this leave type</span></button>
                </form>
            </div>
        </div>
    @endforeach
    </div>

    <div role="tabpanel" x-show="tab === 'holidays'" x-cloak x-data="{
            {{-- The day a typed date falls on, in the page language, shown beside the date box. --}}
            dayName(v) {
                if (! v) return '';
                const d = new Date(v + 'T00:00:00');
                if (isNaN(d)) return '';
                return ($store.ui.lang === 'en' ? ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] : ['Ahad', 'Isnin', 'Selasa', 'Rabu', 'Khamis', 'Jumaat', 'Sabtu'])[d.getDay()];
            },
        }">
    {{-- ============================ PUBLIC HOLIDAYS ============================
         The holiday calendar leave + attendance work against. Same home as leave types. --}}
    <div style="display:flex;align-items:center;gap:9px;margin:24px 0 11px;">
        <h2 style="font-size:14px;font-weight:600;color:var(--ink);margin:0;"><span x-text="$store.ui.lang==='en' ? 'Public holidays' : 'Cuti umum'">Public holidays</span></h2>
        <span style="font-size:11px;font-weight:600;color:var(--muted);background:var(--canvas);border:1px solid var(--hairline);padding:2px 9px;border-radius:9999px;">{{ $holidays->count() }}</span>
    </div>

    @if ($holidays->isEmpty())
        <div class="uj-card" style="padding:20px;margin-bottom:14px;">
            <p style="font-size:13px;color:var(--muted);margin:0 0 12px;"><span x-text="$store.ui.lang==='en' ? 'No public holidays yet. Load the 2026 Malaysian set — then verify the lunar-calendar dates (Raya, CNY, Deepavali…) against the official gazette.' : 'Tiada cuti umum lagi. Muat set Malaysia 2026 — kemudian sahkan tarikh kalendar lunar (Raya, Tahun Baru Cina, Deepavali…) dengan warta rasmi.'">No public holidays yet.</span></p>
            <form method="post" action="{{ route('holiday.standard') }}">
                @csrf
                <button type="submit" class="uj-btn-primary" style="height:40px;padding:0 18px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Load 2026 Malaysian holidays' : 'Muat cuti Malaysia 2026'">Load 2026 Malaysian holidays</span></button>
            </form>
        </div>
    @endif

    <div class="uj-card" style="padding:0;margin-bottom:14px;" x-data="{ open: false }">
        <button @click="open = ! open" type="button" style="width:100%;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 20px;background:none;cursor:pointer;border:0;">
            <span style="display:flex;align-items:center;gap:9px;font-size:13.5px;font-weight:600;color:var(--ink);">
                <span style="width:24px;height:24px;border-radius:7px;background:var(--red-tint);color:var(--red);display:flex;align-items:center;justify-content:center;font-size:16px;line-height:1;">+</span>
                <span x-text="$store.ui.lang==='en' ? 'Add public holiday' : 'Tambah cuti umum'">Add public holiday</span>
            </span>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" :style="open ? 'transform:rotate(180deg);transition:.15s' : 'transition:.15s'"><path d="M6 9l6 6 6-6"/></svg>
        </button>
        <div x-show="open" x-cloak style="padding:18px 22px;border-top:1px solid var(--hairline);">
            <form method="post" action="{{ route('holiday.store') }}" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;">
                @csrf
                <div style="flex:2;min-width:180px;">
                    <label style="display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;"><span x-text="$store.ui.lang==='en' ? 'Name *' : 'Nama *'">Name *</span></label>
                    <input name="name" required maxlength="120" placeholder="National Day" style="width:100%;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;" />
                </div>
                <div style="width:240px;" x-data="{ d: '' }">
                    <label for="hol-new-date" style="display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;"><span x-text="$store.ui.lang==='en' ? 'Date *' : 'Tarikh *'">Date *</span></label>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <input id="hol-new-date" type="date" name="date" required x-model="d" aria-describedby="hol-new-day" style="width:170px;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;" />
                        <span id="hol-new-day" aria-live="polite" style="font-size:12.5px;color:var(--muted);" x-text="dayName(d)"></span>
                    </div>
                </div>
                <div style="width:150px;">
                    <label style="display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;"><span x-text="$store.ui.lang==='en' ? 'State (optional)' : 'Negeri (pilihan)'">State (optional)</span></label>
                    <input name="state" maxlength="80" placeholder="All" style="width:100%;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;" />
                </div>
                <div style="flex:1 1 100%;display:flex;gap:12px;flex-wrap:wrap;">
                    <div style="flex:1;min-width:220px;">
                        <label style="display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;"><span x-text="$store.ui.lang==='en' ? 'Clock-out greeting (EN, optional)' : 'Ucapan keluar kerja (EN, pilihan)'">Clock-out greeting (EN, optional)</span></label>
                        <input name="greeting_en" maxlength="200" placeholder="Have a restful break — see you after the holiday." style="width:100%;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;" />
                    </div>
                    <div style="flex:1;min-width:220px;">
                        <label style="display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;"><span x-text="$store.ui.lang==='en' ? 'Clock-out greeting (BM, optional)' : 'Ucapan keluar kerja (BM, pilihan)'">Clock-out greeting (BM, optional)</span></label>
                        <input name="greeting_ms" maxlength="200" placeholder="Selamat bercuti, jumpa lagi selepas cuti." style="width:100%;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;" />
                    </div>
                </div>
                <button type="submit" class="uj-btn-primary" style="height:38px;padding:0 16px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Add' : 'Tambah'">Add</span></button>
            </form>
        </div>
    </div>

    @if ($holidays->isNotEmpty())
        @php
            // This year first, then the years ahead, then the past (closed: it is history).
            $thisYear = now()->year;
            $today = now()->startOfDay();
            $byYear = $holidays->groupBy(fn ($h) => $h->date->year);
            $yearOrder = $byYear->keys()->sortBy(fn ($y) => $y >= $thisYear ? $y - $thisYear : 1000 + $thisYear - $y);
            $inputStyle = 'height:34px;padding:0 10px;border:1px solid var(--hairline);border-radius:8px;font-size:12.5px;outline:none;';
        @endphp
        @foreach ($yearOrder as $year)
            @php
                $list = $byYear[$year];
                $ahead = $list->filter(fn ($h) => $h->date->gte($today))->count();
            @endphp
            <details class="hol-year" style="margin-bottom:14px;" @if ($year >= $thisYear) open @endif>
                <summary style="display:flex;align-items:center;gap:9px;cursor:pointer;padding:4px 2px 9px;list-style:none;">
                    <svg class="hol-chev" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                    <h3 style="font-size:13.5px;font-weight:600;color:var(--ink);margin:0;">{{ $year }}</h3>
                    <span style="font-size:12px;color:var(--muted);"
                          x-text="$store.ui.lang==='en' ? @js($list->count().' '.($list->count() === 1 ? 'holiday' : 'holidays').($ahead > 0 ? ' · '.$ahead.' still to come' : '')) : @js($list->count().' cuti umum'.($ahead > 0 ? ' · '.$ahead.' akan datang' : ''))">{{ $list->count() }}</span>
                </summary>
                <div class="uj-card" style="padding:6px 0;">
                    @foreach ($list as $h)
                        @php
                            $weekend = $h->date->isWeekend();
                            $past = $h->date->lt($today);
                        @endphp
                        <div x-data="{ greet: false, edit: false, d: @js($h->date->toDateString()) }" style="padding:8px 20px;{{ ! $loop->last ? 'border-bottom:1px solid var(--hairline-soft);' : '' }}">
                            <div x-show="! edit" class="hol-row">
                                <span style="width:178px;flex-shrink:0;font-size:12.5px;color:{{ $past ? 'var(--muted)' : 'var(--ink)' }};font-variant-numeric:tabular-nums;"
                                      x-text="$store.ui.lang==='en' ? @js($h->date->format('l, j M Y')) : @js($h->date->locale('ms')->translatedFormat('l, j M Y'))">{{ $h->date->format('l, j M Y') }}</span>
                                <span style="flex:1;min-width:160px;font-size:13px;color:var(--ink);">{{ $h->name }}@if ($h->state)<span style="color:var(--muted);font-size:11.5px;"> · {{ $h->state }}</span>@endif
                                    @if ($weekend)
                                        <span style="margin-left:6px;font-size:10.5px;color:var(--muted);background:var(--canvas);border:1px solid var(--hairline);padding:1px 7px;border-radius:9999px;white-space:nowrap;" x-text="$store.ui.lang==='en' ? 'Weekend' : 'Hujung minggu'">Weekend</span>
                                    @endif
                                    @if ($h->greeting_en || $h->greeting_ms)<span style="display:block;color:var(--muted);font-size:11.5px;">“{{ $h->greeting_en ?: $h->greeting_ms }}”</span>@endif
                                </span>
                                <span style="display:flex;gap:6px;margin-left:auto;">
                                    <button type="button" class="uj-btn-ghost" style="height:28px;font-size:11.5px;padding:0 10px;" @click="edit = true; greet = false; $nextTick(() => $refs.name.focus())"
                                            :aria-label="($store.ui.lang==='en' ? 'Edit ' : 'Ubah ') + @js($h->name)"><span x-text="$store.ui.lang==='en' ? 'Edit' : 'Ubah'">Edit</span></button>
                                    <button type="button" class="uj-btn-ghost" style="height:28px;font-size:11.5px;padding:0 10px;" @click="greet = ! greet" :aria-expanded="greet"><span x-text="$store.ui.lang==='en' ? 'Greeting' : 'Ucapan'">Greeting</span></button>
                                    <form method="post" action="{{ route('holiday.delete', $h) }}" onsubmit="return ujAsk(this, 'Delete this holiday?')">
                                        @csrf
                                        <button type="submit" class="uj-btn-ghost" style="height:28px;font-size:11.5px;padding:0 10px;color:var(--error);"><span x-text="$store.ui.lang==='en' ? 'Delete' : 'Padam'">Delete</span></button>
                                    </form>
                                </span>
                            </div>
                            {{-- Inline edit: name, date and state. The greeting keeps its own form. --}}
                            <form x-show="edit" x-cloak method="post" action="{{ route('holiday.update', $h) }}" @keydown.escape="edit = false" class="hol-edit">
                                @csrf
                                <label style="flex:2;min-width:180px;">
                                    <span style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;" x-text="$store.ui.lang==='en' ? 'Name' : 'Nama'">Name</span>
                                    <input name="name" x-ref="name" required maxlength="120" value="{{ $h->name }}" style="width:100%;{{ $inputStyle }}" />
                                </label>
                                <label style="width:250px;">
                                    <span style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;" x-text="$store.ui.lang==='en' ? 'Date' : 'Tarikh'">Date</span>
                                    <span style="display:flex;align-items:center;gap:8px;">
                                        <input type="date" name="date" required x-model="d" style="width:160px;{{ $inputStyle }}" />
                                        <span aria-live="polite" style="font-size:12px;color:var(--muted);" x-text="dayName(d)"></span>
                                    </span>
                                </label>
                                <label style="width:150px;">
                                    <span style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;" x-text="$store.ui.lang==='en' ? 'State (optional)' : 'Negeri (pilihan)'">State (optional)</span>
                                    <input name="state" maxlength="80" value="{{ $h->state }}" placeholder="All" style="width:100%;{{ $inputStyle }}" />
                                </label>
                                <span style="display:flex;gap:6px;">
                                    <button type="submit" class="uj-btn-primary" style="height:34px;padding:0 14px;font-size:12.5px;"><span x-text="$store.ui.lang==='en' ? 'Save' : 'Simpan'">Save</span></button>
                                    <button type="button" class="uj-btn-ghost" style="height:34px;padding:0 12px;font-size:12.5px;" @click="edit = false; d = @js($h->date->toDateString())"><span x-text="$store.ui.lang==='en' ? 'Cancel' : 'Batal'">Cancel</span></button>
                                </span>
                            </form>
                            <form x-show="greet" x-cloak method="post" action="{{ route('holiday.greeting', $h) }}" class="hol-greet">
                                @csrf
                                <input name="greeting_en" maxlength="200" value="{{ $h->greeting_en }}" placeholder="EN greeting" aria-label="EN greeting" style="flex:1;min-width:200px;{{ $inputStyle }}" />
                                <input name="greeting_ms" maxlength="200" value="{{ $h->greeting_ms }}" placeholder="Ucapan BM" aria-label="Ucapan BM" style="flex:1;min-width:200px;{{ $inputStyle }}" />
                                <button type="submit" class="uj-btn-primary" style="height:34px;padding:0 14px;font-size:12.5px;"><span x-text="$store.ui.lang==='en' ? 'Save' : 'Simpan'">Save</span></button>
                            </form>
                        </div>
                    @endforeach
                </div>
            </details>
        @endforeach
        <style>
            .hol-year > summary::-webkit-details-marker { display: none; }
            .hol-row { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
            .hol-edit { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end; padding: 2px 0; }
            .hol-greet { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; padding: 8px 0 4px; }
            .hol-chev { transition: transform 150ms ease; }
            .hol-year[open] .hol-chev { transform: rotate(90deg); }
        </style>
    @endif
    </div>

    <div role="tabpanel" x-show="tab === 'balances'" x-cloak>
    @php $cellStyle = 'width:74px;height:34px;padding:0 8px;border:1px solid var(--hairline);border-radius:7px;font-size:13px;text-align:center;font-family:var(--font-mono);background:#fff;color:var(--ink);outline:none;'; @endphp

    @if ($leaveTypes->isEmpty())
        <div class="uj-card" style="padding:22px;text-align:center;color:var(--muted);font-size:13px;">
            <span x-text="$store.ui.lang==='en' ? 'No leave types yet. Add leave types before setting opening balances.' : 'Tiada jenis cuti lagi. Tambah jenis cuti sebelum menetapkan baki permulaan.'">No leave types yet.</span>
        </div>
    @elseif ($setupStaff->isEmpty())
        <div class="uj-card" style="padding:22px;text-align:center;color:var(--muted);font-size:13px;">
            <span x-text="$store.ui.lang==='en' ? 'No active staff to set balances for.' : 'Tiada staf aktif untuk menetapkan baki.'">No active staff.</span>
        </div>
    @else
        {{-- One Alpine scope holds every editable cell: on (offered to them), bal (days
             left) and ent (their own yearly total, null = the type's default). The table
             only reads it; edits happen in the docked panel below, so each cell stays a
             glanceable "left / entitled" figure. Hidden inputs stay disabled until their
             own value changes, so a save only touches what HR actually edited. --}}
        @php
            $editableTypes = $leaveTypes->filter(fn ($t) => ! $t->is_hr_granted_only && ! $t->is_unpaid && ! $t->deducts_from_leave_type_id);
            // Grid pattern: one Tab stop into the grid (the first editable cell), arrows from there.
            $firstEditableTypeId = $editableTypes->first()?->id;
            $gridCells = [];
            $rowKeys = [];
            foreach ($setupStaff as $e) {
                $row = $balanceMatrix->get($e->id);
                $entRow = $entitlementMatrix->get($e->id);
                foreach ($editableTypes as $t) {
                    $bal = $row?->get($t->id);
                    // def: what the rules give this person this year (length-of-service tier or flat).
                    // cf: days carried in from last year, part of the total but never typed here.
                    $gridCells[$e->id.'_'.$t->id] = ['on' => $bal !== null, 'bal' => $bal, 'ent' => $entRow?->get($t->id),
                        'def' => \App\Services\LeaveLedger::ruleEntitlement($e, $t, now()->year),
                        'cf' => (float) ($e->leaveBalances->firstWhere('leave_type_id', $t->id)?->carriedDays() ?? 0)];
                    $rowKeys[$e->id][] = $e->id.'_'.$t->id;
                }
            }
            $gridStaff = $setupStaff->mapWithKeys(fn ($e) => [$e->id => ['n' => $e->display_name, 'r' => $e->position ?? '']]);
            $gridTypes = $editableTypes->mapWithKeys(fn ($t) => [$t->id => ['n' => $t->name, 'd' => (float) $t->entitlement]]);
            $days = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
        @endphp
        <style>
            .lbx-btn { transition: transform 160ms cubic-bezier(0.23, 1, 0.32, 1), background-color 160ms ease; }
            .lbx-btn:active { transform: scale(0.97); }
            .lbx-seg button { border: 0; background: transparent; height: 28px; padding: 0 11px; font-size: 12px; color: var(--muted); border-radius: 6px; cursor: pointer; }
            .lbx-seg button.on { background: var(--surface, #fff); color: var(--ink); box-shadow: 0 0 0 1px var(--hairline); }
            .lbx-scroll thead th { position: sticky; top: 0; z-index: 2; background: var(--surface, #fff); box-shadow: inset 0 -1px 0 var(--hairline); }
            .lbx-scroll thead th:first-child { left: 0; z-index: 3; }
            .lbx-scroll tbody td { border-bottom: 1px solid var(--hairline-soft); }
            /* Phone: the sticky staff column was wider than the screen and hid every type column. */
            @media (max-width: 640px) { .lbx-scroll td[role=rowheader] { padding-left: 12px !important; padding-right: 8px !important; } .lbx-scroll td[role=rowheader] > div { max-width: 112px; overflow: hidden; text-overflow: ellipsis; } }
            .lbx-cell { scroll-margin: 84px 0 0 240px; cursor: pointer; outline: none; transition: background-color 120ms ease; }
            @media (hover: hover) and (pointer: fine) { .lbx-cell:hover { background: var(--canvas); } }
            .lbx-cell:focus-visible, .lbx-cell.is-sel { background: var(--canvas); box-shadow: inset 0 0 0 1.5px var(--red); }
            .lbx-bar { height: 3px; border-radius: 2px; background: var(--hairline-soft); overflow: hidden; margin-top: 5px; }
            .lbx-bar i { display: block; height: 100%; border-radius: 2px; background: #2f8f5b; transform-origin: left; transition: transform 240ms cubic-bezier(0.23, 1, 0.32, 1); }
            .lbx-bar i.low { background: #a8670b; }
            .lbx-panel { transition: opacity 180ms cubic-bezier(0.23, 1, 0.32, 1), transform 180ms cubic-bezier(0.23, 1, 0.32, 1); }
            .lbx-panel.swap { opacity: .35; transform: translateY(3px); }
            @media (prefers-reduced-motion: reduce) { .lbx-panel, .lbx-bar i, .lbx-btn { transition: opacity 150ms ease; transform: none !important; } }
        </style>
        <form method="post" action="{{ route('leave.setup.save') }}" @submit="if (invalid) $event.preventDefault()"
              x-init="$nextTick(() => fit()); $watch('sel', () => $nextTick(() => { fit(); $root.querySelector('td.is-sel')?.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }))" @resize.window.debounce.150ms="fit()"
              x-data="{
                  q: '', f: 'all', sel: null, swap: false,
                  rows: @js($setupStaff->map(fn ($e) => mb_strtolower(trim($e->display_name.' '.$e->name.' '.$e->position)))->values()),
                  rowKeys: @js($setupStaff->map(fn ($e) => $rowKeys[$e->id] ?? [])->values()),
                  staff: @js($gridStaff), types: @js($gridTypes),
                  cells: @js((object) $gridCells), orig: @js((object) $gridCells),
                  fmt(v) { return v === null || v === '' || isNaN(v) ? '0' : String(Number(Number(v).toFixed(1))); },
                  tid(k) { return k.split('_')[1]; },
                  own(k) { const c = this.cells[k]; return c.ent !== null ? c.ent : c.def; },
                  tot(k) { return this.own(k) + (this.cells[k].cf || 0); },
                  pct(k) { const t = this.tot(k); return t > 0 ? Math.max(0, Math.min(1, (this.cells[k].bal || 0) / t)) : 0; },
                  low(k) { const c = this.cells[k], t = this.tot(k); return c.on && t > 0 && (c.bal || 0) / t <= 0.25; },
                  changed(k, f) { return this.cells[k][f] !== this.orig[k][f]; },
                  dirty(k) { return this.changed(k, 'on') || this.changed(k, 'bal') || this.changed(k, 'ent'); },
                  get invalid() { return Object.values(this.cells).some(c => c.on && (c.bal === null || c.bal < 0 || (c.ent !== null && c.ent < 0))); },
                  get dirtyCount() { return Object.keys(this.cells).filter(k => this.dirty(k)).length; },
                  hit(i) {
                      const h = this.rows[i], q = this.q.trim().toLowerCase();
                      if (q !== '' && ! h.includes(q)) return false;
                      if (this.f === 'low') return this.rowKeys[i].some(k => this.low(k));
                      if (this.f === 'custom') return this.rowKeys[i].some(k => this.custom(k));
                      return true;
                  },
                  get shown() { return this.rows.filter((h, i) => this.hit(i)).length; },
                  pick(k) { if (this.sel !== k) { this.swap = true; this.sel = k; requestAnimationFrame(() => this.swap = false); } this.$nextTick(() => this.$refs.daysLeft?.focus()); },
                  num(v) { return v === '' ? null : Number(v); },
                  setOn(on) { const c = this.cells[this.sel]; c.on = on; if (on && c.bal === null) c.bal = this.tot(this.sel); },
                  setEnt(v) { this.cells[this.sel].ent = this.num(v); },
                  custom(k) { const c = this.cells[k]; return c.on && c.ent !== null && c.ent !== c.def; },
                  fillCol(t, v) {
                      if (v === '' || v === null) return;
                      this.rowKeys.forEach((keys, i) => { if (! this.hit(i)) return; keys.forEach(k => { if (this.tid(k) == t && this.cells[k].on) this.cells[k].bal = Number(v); }); });
                  },
                  move(e, dx, dy) {
                      const td = e.target.closest('td.lbx-cell'); if (! td) return;
                      e.preventDefault();
                      let next = null;
                      if (dx) { next = td; do { next = dx > 0 ? next.nextElementSibling : next.previousElementSibling; } while (next && ! next.classList.contains('lbx-cell')); }
                      else { let tr = td.parentElement; do { tr = dy > 0 ? tr.nextElementSibling : tr.previousElementSibling; } while (tr && tr.style.display === 'none'); next = tr?.cells[td.cellIndex]; }
                      if (next?.classList.contains('lbx-cell')) next.focus();
                  },
                  rove(e) {
                      const td = e.target.closest('td.lbx-cell'); if (! td) return;
                      this.$root.querySelectorAll('td.lbx-cell[tabindex=\'0\']').forEach(c => { if (c !== td) c.tabIndex = -1; });
                      td.tabIndex = 0;
                  },
                  /** Size the grid to the room left above the docked panel, so its sideways scrollbar is always visible. */
                  fit() {
                      const box = this.$refs.box, dock = this.$refs.dock;
                      const scroller = box.closest('main') ?? document.scrollingElement;
                      const origin = scroller === document.scrollingElement ? 0 : scroller.getBoundingClientRect().top;
                      const top = box.getBoundingClientRect().top - origin + scroller.scrollTop;
                      box.style.maxHeight = Math.max(320, scroller.clientHeight - top - dock.offsetHeight - 12) + 'px';
                  },
                  discard() { this.cells = JSON.parse(JSON.stringify(this.orig)); },
              }">
            @csrf
            <div style="display:flex;align-items:center;gap:9px;margin:0 0 10px;flex-wrap:wrap;">
                <h2 style="font-size:14px;font-weight:600;color:var(--ink);margin:0;"><span x-text="$store.ui.lang==='en' ? 'Leave balances' : 'Baki cuti'">Leave balances</span></h2>
                <span style="font-size:11px;font-weight:600;color:var(--muted);background:var(--canvas);border:1px solid var(--hairline);padding:2px 9px;border-radius:9999px;"><span x-text="shown">{{ $setupStaff->count() }}</span> <span x-text="$store.ui.lang==='en' ? 'staff' : 'staf'">staff</span></span>
                <div style="margin-left:auto;position:relative;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="2" stroke-linecap="round" style="position:absolute;left:10px;top:50%;transform:translateY(-50%);pointer-events:none;"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                    <input type="search" x-model="q" @keydown.escape="q = ''"
                           :placeholder="$store.ui.lang==='en' ? 'Search name or nickname' : 'Cari nama atau gelaran'"
                           style="width:230px;height:32px;padding:0 12px 0 30px;border:1px solid var(--hairline);border-radius:8px;font-size:12.5px;outline:none;background:var(--surface,#fff);color:var(--ink);" />
                </div>
            </div>
            <div style="display:flex;align-items:center;gap:10px;margin:0 0 12px;flex-wrap:wrap;">
                <div class="lbx-seg" role="group" style="display:flex;gap:2px;background:var(--canvas);border:1px solid var(--hairline-soft);padding:2px;border-radius:8px;">
                    <button type="button" class="lbx-btn" :class="f === 'all' && 'on'" @click="f = 'all'" x-text="$store.ui.lang==='en' ? 'All' : 'Semua'">All</button>
                    <button type="button" class="lbx-btn" :class="f === 'low' && 'on'" @click="f = 'low'" x-text="$store.ui.lang==='en' ? 'Running low' : 'Hampir habis'">Running low</button>
                    <button type="button" class="lbx-btn" :class="f === 'custom' && 'on'" @click="f = 'custom'" x-text="$store.ui.lang==='en' ? 'Custom total' : 'Jumlah khas'">Custom total</button>
                </div>
                <div style="margin-left:auto;display:flex;align-items:center;gap:14px;font-size:11.5px;color:var(--muted);">
                    <span><b style="font-family:var(--font-mono);color:var(--ink);font-weight:600;">9</b><span style="font-family:var(--font-mono);"> / 14</span> = <span x-text="$store.ui.lang==='en' ? 'days left / entitled this year, +N carried from last year' : 'baki hari / kelayakan tahun ini, +N dibawa dari tahun lepas'">days left / entitled this year, +N carried from last year</span></span>
                    <span style="display:flex;align-items:center;gap:5px;"><span style="width:6px;height:6px;border-radius:50%;background:var(--red);"></span><span x-text="$store.ui.lang==='en' ? 'custom total' : 'jumlah khas'">custom total</span></span>
                </div>
            </div>

            {{-- Height capped to the window so the sideways scrollbar is always on screen,
                 not 40 rows down. Header row and staff column stay put while it scrolls. --}}
            <div class="uj-card lbx-scroll" x-ref="box" style="padding:0;overflow:auto;max-height:max(320px, calc(100vh - 500px));overscroll-behavior:contain;">
                <table role="grid" aria-describedby="lbx-hint" :aria-label="$store.ui.lang==='en' ? 'Leave balances by staff and leave type' : 'Baki cuti mengikut staf dan jenis cuti'" style="border-collapse:separate;border-spacing:0;width:100%;min-width:{{ 220 + $leaveTypes->count() * 108 }}px;font-size:13px;"
                       @keydown.arrow-right="move($event, 1, 0)" @keydown.arrow-left="move($event, -1, 0)" @keydown.arrow-down="move($event, 0, 1)" @keydown.arrow-up="move($event, 0, -1)" @focusin="rove($event)">
                    <thead>
                        <tr>
                            <th style="background:var(--surface,#fff);text-align:left;padding:11px 16px;font-size:11.5px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;"><span x-text="$store.ui.lang==='en' ? 'Staff' : 'Staf'">Staff</span></th>
                            @foreach ($leaveTypes as $type)
                                <th style="text-align:left;padding:11px 12px;font-size:12px;font-weight:600;color:var(--ink);white-space:nowrap;vertical-align:top;">
                                    {{ $type->name }}
                                    @if ($type->is_hr_granted_only)
                                        {{-- Quota is handed out one grant at a time on the Replacement tab, each with
                                             the remark saying what earned it, so it is not an opening balance to type
                                             into a grid. Shown here read-only. --}}
                                        <div style="margin-top:3px;font-size:11px;font-weight:400;color:var(--muted);white-space:nowrap;"
                                             x-text="$store.ui.lang==='en' ? 'granted, see Replacement' : 'diberi, lihat Cuti ganti'">granted, see Replacement</div>
                                    @elseif ($type->is_unpaid)
                                        {{-- Not an entitlement — salary not paid for a day not worked. No quota
                                             to open, and open to everyone, so there is nothing to tick. --}}
                                        <div style="margin-top:3px;font-size:11px;font-weight:400;color:var(--muted);white-space:nowrap;"
                                             x-text="$store.ui.lang==='en' ? 'no quota · days used {{ now()->year }}' : 'tiada kuota · hari digunakan {{ now()->year }}'">no quota · days used {{ now()->year }}</div>
                                    @elseif ($type->deducts_from_leave_type_id)
                                        {{-- Spends another type's balance, so there is nothing to open here. --}}
                                        <div style="margin-top:3px;font-size:11px;font-weight:400;color:var(--muted);white-space:nowrap;"
                                             x-text="$store.ui.lang==='en' ? 'off {{ $leaveTypes->firstWhere('id', $type->deducts_from_leave_type_id)?->name ?? 'Annual' }}' : 'dari {{ $leaveTypes->firstWhere('id', $type->deducts_from_leave_type_id)?->name ?? 'Annual' }}'">off {{ $leaveTypes->firstWhere('id', $type->deducts_from_leave_type_id)?->name ?? 'Annual' }}</div>
                                    @else
                                        <div style="margin-top:3px;font-size:11px;font-weight:400;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? 'default' : 'lalai'">default</span> {{ $type->serviceTiers() !== [] ? $type->serviceTiersLabel() : $days($type->entitlement) }}</div>
                                        {{-- Fill the days-left figure for every eligible person still in view,
                                             e.g. resetting Medical to 14 for everyone at the start of the year. --}}
                                        <div x-data="{ v: '' }" style="display:flex;gap:4px;margin-top:6px;font-weight:400;">
                                            <input type="number" step="0.5" min="0" max="9999" x-model="v"
                                                   :placeholder="$store.ui.lang==='en' ? 'all' : 'semua'"
                                                   :aria-label="$store.ui.lang==='en' ? 'Days left for everyone shown, {{ $type->name }}' : 'Baki hari untuk semua yang dipapar, {{ $type->name }}'"
                                                   @keydown.enter.prevent="fillCol({{ $type->id }}, v)"
                                                   style="width:56px;height:26px;padding:0 6px;border:1px solid var(--hairline);border-radius:6px;font-size:11.5px;text-align:right;font-family:var(--font-mono);outline:none;" />
                                            <button type="button" @click="fillCol({{ $type->id }}, v)" class="uj-btn-ghost lbx-btn" style="height:26px;padding:0 8px;font-size:11px;"><span x-text="$store.ui.lang==='en' ? 'Set' : 'Isi'">Set</span></button>
                                        </div>
                                    @endif
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($setupStaff as $e)
                            @php $row = $balanceMatrix->get($e->id); @endphp
                            <tr x-show="hit({{ $loop->index }})">
                                <td role="rowheader" style="position:sticky;left:0;z-index:1;background:var(--surface,#fff);padding:9px 16px;">
                                    <div style="font-weight:600;color:var(--ink);white-space:nowrap;" title="{{ $e->display_name }}">{{ $e->display_name }}</div>
                                    <div style="font-size:11px;color:var(--muted);white-space:nowrap;">{{ $e->position ?? '—' }}@if ($e->display_name !== $e->name) · {{ $e->name }}@endif</div>
                                </td>
                                @foreach ($leaveTypes as $type)
                                    @php $cell = $row?->get($type->id); $k = $e->id.'_'.$type->id; @endphp
                                    @if ($type->is_hr_granted_only)
                                        {{-- Read-only: the balance is the sum of the grants, not something typed here. --}}
                                        <td style="padding:9px 12px;font-size:12.5px;color:var(--muted);font-family:var(--font-mono);">{{ $cell === null ? '—' : $days($cell) }}</td>
                                    @elseif ($type->is_unpaid)
                                        {{-- Read-only count of approved Unpaid days this year: no input, never saved. --}}
                                        <td data-k="unpaid-used" style="padding:9px 12px;font-size:12.5px;color:var(--ink);font-family:var(--font-mono);font-weight:600;">{{ $days($unpaidUsed[$e->id] ?? 0) ?: '0' }}</td>
                                    @elseif ($type->deducts_from_leave_type_id)
                                        @php $src = $row?->get($type->deducts_from_leave_type_id); @endphp
                                        <td style="padding:9px 12px;font-size:12.5px;color:var(--muted);font-family:var(--font-mono);">{{ $src === null ? '—' : $days($src) }}</td>
                                    @else
                                        {{-- The tick IS the eligibility: a person is offered a leave type exactly
                                             when they have a balance row for it, so switching it off removes the
                                             row on save. The hidden inputs post only once their own value has
                                             changed, so an untouched cell sends nothing and is left as it is. --}}
                                        <td class="lbx-cell" tabindex="{{ $loop->parent->first && $type->id === $firstEditableTypeId ? 0 : -1 }}" role="gridcell" style="padding:9px 12px;min-width:84px;"
                                            :class="sel === '{{ $k }}' && 'is-sel'" :aria-selected="sel === '{{ $k }}'"
                                            @click="pick('{{ $k }}')" @keydown.enter.prevent="pick('{{ $k }}')" @keydown.space.prevent="pick('{{ $k }}')">
                                            <input type="hidden" name="applies[{{ $e->id }}][{{ $type->id }}]" value="{{ $cell === null ? 0 : 1 }}" disabled :value="cells['{{ $k }}'].on ? 1 : 0" :disabled="! changed('{{ $k }}', 'on')" />
                                            <input type="hidden" name="balances[{{ $e->id }}][{{ $type->id }}]" value="{{ $days($cell) }}" disabled :value="cells['{{ $k }}'].bal ?? ''" :disabled="! changed('{{ $k }}', 'bal')" />
                                            <input type="hidden" name="entitlements[{{ $e->id }}][{{ $type->id }}]" value="" disabled :value="cells['{{ $k }}'].ent ?? ''" :disabled="! changed('{{ $k }}', 'ent')" />
                                            <div x-show="cells['{{ $k }}'].on" @if ($cell === null) style="display:none;" @endif>
                                                <div style="font-family:var(--font-mono);white-space:nowrap;display:flex;align-items:center;gap:4px;">
                                                    <span style="font-weight:600;color:var(--ink);" x-text="fmt(cells['{{ $k }}'].bal)">{{ $days($cell) }}</span>
                                                    <span style="font-size:11.5px;color:var(--muted);">/ <span x-text="fmt(own('{{ $k }}'))">{{ $days($entitlementMatrix->get($e->id)?->get($type->id) ?? ($gridCells[$k]['def'] ?? $type->entitlement)) }}</span></span>
                                                    @if (($gridCells[$k]['cf'] ?? 0) > 0)
                                                        <span style="font-size:11px;color:var(--info);" :title="$store.ui.lang==='en' ? '{{ $days($gridCells[$k]['cf']) }} carried from {{ now()->year - 1 }}' : '{{ $days($gridCells[$k]['cf']) }} dibawa dari {{ now()->year - 1 }}'">+{{ $days($gridCells[$k]['cf']) }}<span class="sr-only" x-text="$store.ui.lang==='en' ? ' carried from {{ now()->year - 1 }}' : ' dibawa dari {{ now()->year - 1 }}'"> carried from {{ now()->year - 1 }}</span></span>
                                                    @endif
                                                    <span x-show="custom('{{ $k }}')" x-cloak style="width:5px;height:5px;border-radius:50%;background:var(--red);" :title="$store.ui.lang==='en' ? 'Custom total' : 'Jumlah khas'"><span class="sr-only" x-text="$store.ui.lang==='en' ? 'custom total' : 'jumlah khas'"></span></span>
                                                    <span x-show="dirty('{{ $k }}')" x-cloak style="width:5px;height:5px;border-radius:50%;background:#a8670b;" :title="$store.ui.lang==='en' ? 'Not saved yet' : 'Belum disimpan'"><span class="sr-only" x-text="$store.ui.lang==='en' ? 'not saved yet' : 'belum disimpan'"></span></span>
                                                </div>
                                                <div class="lbx-bar"><i :class="low('{{ $k }}') && 'low'" :style="'transform:scaleX(' + pct('{{ $k }}') + ')'"></i></div>
                                            </div>
                                            <div x-show="! cells['{{ $k }}'].on" style="font-size:11.5px;color:var(--muted);white-space:nowrap;{{ $cell !== null ? 'display:none;' : '' }}">
                                                <span style="display:inline-flex;align-items:center;gap:4px;">
                                                    <span x-text="$store.ui.lang==='en' ? 'Not eligible' : 'Tidak layak'">Not eligible</span>
                                                    <span x-show="dirty('{{ $k }}')" x-cloak style="width:5px;height:5px;border-radius:50%;background:#a8670b;"><span class="sr-only" x-text="$store.ui.lang==='en' ? 'not saved yet' : 'belum disimpan'"></span></span>
                                                </span>
                                            </div>
                                        </td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div x-show="shown === 0" x-cloak style="padding:22px;text-align:center;color:var(--muted);font-size:13px;">
                    <span x-text="$store.ui.lang==='en' ? 'Nobody matches that.' : 'Tiada yang sepadan.'">Nobody matches that.</span>
                </div>
            </div>

            {{-- Docked at the bottom of the scroll area so the panel stays next to whichever
                 cell was clicked, however far down the list it is. --}}
            <div x-ref="dock" style="position:sticky;bottom:-48px;z-index:2;margin-top:12px;padding:4px 0 48px;margin-bottom:-48px;background:var(--canvas, #f7f6f3);">
                <div class="uj-card lbx-panel" :class="swap && 'swap'" style="padding:14px 16px;">
                    <template x-if="! sel">
                        <p id="lbx-hint" style="margin:0;font-size:12.5px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Click a cell, or move with the arrow keys and press Enter, to change someone\'s days, their yearly total, or whether the leave type applies to them.' : 'Klik satu sel, atau gerak dengan kekunci anak panah dan tekan Enter, untuk ubah baki hari, jumlah setahun, atau sama ada jenis cuti itu terpakai untuknya.'"></p>
                    </template>
                    <template x-if="sel">
                        <div>
                            <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;">
                                <div style="width:30px;height:30px;border-radius:50%;background:#fcebeb;color:#791f1f;display:flex;align-items:center;justify-content:center;font-size:11.5px;font-weight:600;flex-shrink:0;" x-text="staff[sel.split('_')[0]].n.slice(0, 2).toUpperCase()"></div>
                                <div style="min-width:0;">
                                    <div style="font-weight:600;color:var(--ink);font-size:13px;" x-text="staff[sel.split('_')[0]].n + ' · ' + types[tid(sel)].n"></div>
                                    <div style="font-size:11.5px;color:var(--muted);" x-text="staff[sel.split('_')[0]].r || '—'"></div>
                                </div>
                                <label style="margin-left:auto;display:flex;align-items:center;gap:8px;font-size:12px;color:var(--muted);cursor:pointer;">
                                    <span x-text="$store.ui.lang==='en' ? 'Eligible' : 'Layak'">Eligible</span>
                                    <input type="checkbox" :checked="cells[sel].on" @change="setOn($event.target.checked)" style="width:16px;height:16px;accent-color:var(--red);cursor:pointer;" />
                                </label>
                                <button type="button" class="uj-btn-ghost lbx-btn" @click="sel = null" :aria-label="$store.ui.lang==='en' ? 'Close' : 'Tutup'" style="height:28px;width:28px;padding:0;display:flex;align-items:center;justify-content:center;">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
                                </button>
                            </div>
                            <div x-show="cells[sel].on"><div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;">
                                <label style="display:block;">
                                    <span style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;" x-text="$store.ui.lang==='en' ? 'Entitled this year' : 'Kelayakan tahun ini'"></span>
                                    <input type="number" step="0.5" min="0" max="9999" :value="cells[sel].ent ?? ''" :placeholder="fmt(cells[sel].def)" @input="setEnt($event.target.value)"
                                           style="width:100%;height:34px;padding:0 10px;border:1px solid var(--hairline);border-radius:7px;font-size:13px;font-family:var(--font-mono);background:#fff;color:var(--ink);outline:none;" />
                                    <span style="display:block;font-size:11px;color:var(--muted);margin-top:4px;">
                                        <template x-if="! custom(sel)"><span x-text="$store.ui.lang==='en' ? 'Same as the default' : 'Sama dengan lalai'"></span></template>
                                        <template x-if="custom(sel)"><span><span x-text="($store.ui.lang==='en' ? 'Default is ' : 'Lalai ialah ') + fmt(cells[sel].def) + ' · '"></span><a href="#" @click.prevent="cells[sel].ent = null" style="color:var(--red);" x-text="$store.ui.lang==='en' ? 'Reset' : 'Set semula'"></a></span></template>
                                    </span>
                                </label>
                                <label style="display:block;">
                                    <span style="display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;" x-text="$store.ui.lang==='en' ? 'Days left' : 'Baki hari'"></span>
                                    <input type="number" step="0.5" min="0" max="9999" :value="cells[sel].bal ?? ''" @input="if ($event.target.value !== '') cells[sel].bal = num($event.target.value)" x-ref="daysLeft"
                                           style="width:100%;height:34px;padding:0 10px;border:1px solid var(--hairline);border-radius:7px;font-size:13px;font-family:var(--font-mono);background:#fff;color:var(--ink);outline:none;" />
                                    <span style="display:block;font-size:11px;color:var(--muted);margin-top:4px;" x-text="cells[sel].cf > 0
                                        ? ($store.ui.lang==='en' ? 'Includes ' + fmt(cells[sel].cf) + ' days carried from {{ now()->year - 1 }}' : 'Termasuk ' + fmt(cells[sel].cf) + ' hari dibawa dari {{ now()->year - 1 }}')
                                        : ($store.ui.lang==='en' ? 'Includes days carried forward' : 'Termasuk hari dibawa ke hadapan')"></span>
                                </label>
                                <div style="background:var(--canvas);border-radius:8px;padding:9px 12px;">
                                    <div style="font-size:11.5px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Used so far' : 'Telah digunakan'"></div>
                                    <div style="font-family:var(--font-mono);font-size:18px;font-weight:600;color:var(--ink);margin-top:1px;"><span x-text="fmt(Math.max(0, tot(sel) - (cells[sel].bal || 0)))"></span><span style="font-size:11px;color:var(--muted);font-weight:400;" x-text="$store.ui.lang==='en' ? ' days' : ' hari'"></span></div>
                                    <div style="font-size:11px;color:var(--muted);" x-text="cells[sel].cf > 0
                                        ? ($store.ui.lang==='en' ? fmt(own(sel)) + ' for {{ now()->year }} + ' + fmt(cells[sel].cf) + ' carried, minus days left' : fmt(own(sel)) + ' untuk {{ now()->year }} + ' + fmt(cells[sel].cf) + ' dibawa, tolak baki')
                                        : ($store.ui.lang==='en' ? 'Entitled minus days left' : 'Kelayakan tolak baki')"></div>
                                </div>
                            </div></div>
                            <p x-show="cells[sel].on && (cells[sel].bal === null || cells[sel].bal < 0 || (cells[sel].ent !== null && cells[sel].ent < 0))" style="margin:8px 0 0;font-size:12px;color:var(--red);" x-text="$store.ui.lang==='en' ? 'Enter a number of 0 or more.' : 'Masukkan nombor 0 atau lebih.'"></p>
                            <p x-show="! cells[sel].on" style="margin:0;font-size:12.5px;color:var(--muted);" x-text="$store.ui.lang==='en' ? types[tid(sel)].n + ' is not offered to them. Tick Eligible to give them the default ' + fmt(cells[sel].def) + ' days.' : types[tid(sel)].n + ' tidak ditawarkan kepadanya. Tandakan Layak untuk beri lalai ' + fmt(cells[sel].def) + ' hari.'"></p>
                        </div>
                    </template>
                </div>
                <div style="display:flex;align-items:center;gap:10px;padding:10px 2px 2px;">
                    <span x-show="dirtyCount > 0" x-cloak style="font-size:12.5px;color:var(--ink);">
                        <span style="display:inline-flex;align-items:center;gap:6px;"><span style="width:6px;height:6px;border-radius:50%;background:#a8670b;"></span>
                        <span x-text="dirtyCount + ($store.ui.lang==='en' ? (dirtyCount === 1 ? ' unsaved change' : ' unsaved changes') : ' perubahan belum disimpan')"></span></span>
                    </span>
                    <span style="flex:1;"></span>
                    <button type="button" x-show="dirtyCount > 0" x-cloak @click="discard()" class="uj-btn-ghost lbx-btn" style="height:38px;padding:0 14px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Discard' : 'Buang'">Discard</span></button>
                    <button type="submit" class="uj-btn-primary lbx-btn" style="height:38px;padding:0 20px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Save changes' : 'Simpan perubahan'">Save changes</span></button>
                </div>
            </div>
        </form>
    @endif
    </div>

    <div role="tabpanel" x-show="tab === 'replacement'" x-cloak>
    {{-- Grant replacement quota — a type flagged "HR grants only" (Replacement) carries no
         yearly entitlement, so its quota is whatever HR hands out here. The days land on the
         employee's balance and they apply for them themselves through the normal chain
         (LeaveController::grant). Each grant keeps its remark so the days can be traced back
         to the rest day that earned them. --}}
    @php
        $grantedTypes = $leaveTypes->where('is_hr_granted_only', true);
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
    @endphp
    @if ($grantedTypes->isEmpty() || $setupStaff->isEmpty())
        <div class="uj-card" style="padding:22px;text-align:center;color:var(--muted);font-size:13px;">
            <span x-text="$store.ui.lang==='en' ? 'Nothing to grant here yet. Mark a leave type “HR grants only” on the Leave types tab (Replacement is the usual one) and add active staff.' : 'Tiada kuota untuk diberi lagi. Tandakan jenis cuti sebagai “HR beri sahaja” pada tab Jenis cuti (biasanya Cuti ganti) dan tambah staf aktif.'">Nothing to grant here yet.</span>
        </div>
    @else
        <div style="display:flex;align-items:center;gap:9px;margin:0 0 6px;">
            <h2 style="font-size:14px;font-weight:600;color:var(--ink);margin:0;"><span x-text="$store.ui.lang==='en' ? 'Grant replacement quota' : 'Beri kuota cuti ganti'">Grant replacement quota</span></h2>
        </div>
        <p style="font-size:12px;color:var(--muted);margin:0 0 11px;"><span x-text="$store.ui.lang==='en' ? 'Give the days someone earned by working a rest day. They then apply for those days themselves, whenever they want, and cannot apply for more than they hold. Enter a negative number to correct a mistake.' : 'Beri hari yang diperoleh kerana bekerja pada hari rehat. Mereka memohon hari itu sendiri, bila-bila masa, dan tidak boleh memohon lebih daripada baki. Masukkan nombor negatif untuk membetulkan kesilapan.'"></span></p>

        <div class="uj-card" style="padding:18px 22px;">
            <form method="post" action="{{ route('leave.grant') }}" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;">
                @csrf
                <div style="flex:2;min-width:200px;">
                    <label style="display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;"><span x-text="$store.ui.lang==='en' ? 'Staff *' : 'Staf *'">Staff *</span></label>
                    <select name="employee_id" required style="width:100%;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;background:#fff;">
                        @foreach ($setupStaff as $e)
                            <option value="{{ $e->id }}" @selected(old('employee_id') == $e->id)>{{ $e->display_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div style="width:170px;">
                    <label style="display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;"><span x-text="$store.ui.lang==='en' ? 'Leave type *' : 'Jenis cuti *'">Leave type *</span></label>
                    <select name="leave_type_id" required style="width:100%;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;background:#fff;">
                        @foreach ($grantedTypes as $t)
                            <option value="{{ $t->id }}" @selected(old('leave_type_id') == $t->id)>{{ $t->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div style="width:130px;">
                    <label style="display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;"><span x-text="$store.ui.lang==='en' ? 'Days *' : 'Hari *'">Days *</span></label>
                    {{-- Half days are real here: a half rest day worked earns 0.5. --}}
                    <input type="number" name="days" step="0.5" required value="{{ old('days', '1') }}" placeholder="1.5" style="width:100%;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;" />
                </div>
                <div style="flex:2;min-width:220px;">
                    <label style="display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;"><span x-text="$store.ui.lang==='en' ? 'What is this quota for? *' : 'Kuota ini untuk apa? *'">What is this quota for? *</span></label>
                    <input name="remark" maxlength="255" required value="{{ old('remark') }}" placeholder="Worked Saturday 31 Aug" style="width:100%;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;" />
                </div>
                <button type="submit" class="uj-btn-primary" style="height:38px;padding:0 16px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Grant' : 'Beri'">Grant</span></button>
            </form>
        </div>

        @if (($leaveGrants ?? collect())->isNotEmpty())
            <h2 style="font-size:14px;font-weight:600;color:var(--ink);margin:22px 0 6px;"><span x-text="$store.ui.lang==='en' ? 'Recent grants' : 'Kuota diberi terkini'">Recent grants</span></h2>
            <div class="uj-card" style="padding:0;overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;font-size:13px;">
                    <thead>
                        <tr style="text-align:left;color:var(--muted);font-size:12px;">
                            <th style="padding:10px 16px;font-weight:500;"><span x-text="$store.ui.lang==='en' ? 'Staff' : 'Staf'">Staff</span></th>
                            <th style="padding:10px 16px;font-weight:500;"><span x-text="$store.ui.lang==='en' ? 'Days' : 'Hari'">Days</span></th>
                            <th style="padding:10px 16px;font-weight:500;"><span x-text="$store.ui.lang==='en' ? 'For' : 'Untuk'">For</span></th>
                            <th style="padding:10px 16px;font-weight:500;"><span x-text="$store.ui.lang==='en' ? 'Granted' : 'Diberi'">Granted</span></th>
                            <th style="padding:10px 16px;"><span class="uj-sr-only" x-text="$store.ui.lang==='en' ? 'Edit' : 'Ubah'">Edit</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($leaveGrants as $g)
                            {{-- A grant can be corrected in place: days and remark only. The balance
                                 moves by the difference (LeaveController::updateGrant). The staff
                                 member and the leave type stay put — those would be a new grant. --}}
                            <tr style="border-top:1px solid var(--hairline);" x-data="{ edit: false }">
                                <td style="padding:10px 16px;">{{ $g->employee?->display_name }}</td>
                                <td style="padding:10px 16px;font-variant-numeric:tabular-nums;color:{{ $g->days < 0 ? 'var(--danger, #c0392b)' : 'var(--ink)' }};">
                                    <span x-show="! edit">{{ $g->days > 0 ? '+' : '' }}{{ $num($g->days) }}</span>
                                    <input type="number" name="days" step="0.5" required form="grant-edit-{{ $g->id }}" value="{{ $num($g->days) }}"
                                           x-show="edit" x-cloak
                                           style="width:80px;height:32px;padding:0 8px;border:1px solid var(--hairline);border-radius:7px;font-size:13px;outline:none;" />
                                </td>
                                <td style="padding:10px 16px;color:var(--muted);">
                                    <span x-show="! edit">{{ $g->remark }}</span>
                                    <input name="remark" maxlength="255" required form="grant-edit-{{ $g->id }}" value="{{ $g->remark }}"
                                           x-show="edit" x-cloak
                                           style="width:100%;min-width:180px;height:32px;padding:0 10px;border:1px solid var(--hairline);border-radius:7px;font-size:13px;outline:none;" />
                                </td>
                                <td style="padding:10px 16px;color:var(--muted);white-space:nowrap;">{{ $g->created_at?->format('j M Y') }}{{ $g->grantedBy ? ' · '.$g->grantedBy->display_name : '' }}</td>
                                <td style="padding:10px 16px;text-align:right;white-space:nowrap;">
                                    <button type="button" x-show="! edit" @click="edit = true" class="uj-btn-ghost" style="height:30px;padding:0 12px;font-size:12px;">
                                        <span x-text="$store.ui.lang==='en' ? 'Edit' : 'Ubah'">Edit</span>
                                    </button>
                                    <button type="submit" form="grant-edit-{{ $g->id }}" x-show="edit" x-cloak class="uj-btn-primary" style="height:30px;padding:0 12px;font-size:12px;">
                                        <span x-text="$store.ui.lang==='en' ? 'Save' : 'Simpan'">Save</span>
                                    </button>
                                    <button type="button" x-show="edit" x-cloak @click="edit = false" class="uj-btn-ghost" style="height:30px;padding:0 10px;font-size:12px;">
                                        <span x-text="$store.ui.lang==='en' ? 'Cancel' : 'Batal'">Cancel</span>
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                {{-- The edit forms live outside the table: a <form> cannot wrap a <tr>, so the
                     cells' inputs point at these by id instead. --}}
                @foreach ($leaveGrants as $g)
                    <form id="grant-edit-{{ $g->id }}" method="post" action="{{ route('leave.grant.update', $g->id) }}" hidden>
                        @csrf
                        @method('PATCH')
                    </form>
                @endforeach
            </div>
        @endif
    @endif
    </div>
</div>

@endsection
