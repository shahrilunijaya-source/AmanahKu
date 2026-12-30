@extends('layouts.app')

@section('screen')
@include('partials.guide', [
    'key' => 'leave-setup',
    'en'  => [
        'title' => 'Leave setup',
        'body'  => 'Set each person\'s opening leave balance, per leave type. Use this to carry forward balances from your previous system when you first go live — type the number of days each person has left, then save. These are the live balances: monthly accrual adds to them, and approved leave is deducted from them.',
        'who'   => 'HR & Management',
        'steps' => [
            'Open the Balances tab. "By staff" lists everyone on the left; pick a person to see all their leave at once on the right.',
            'Click a leave type to change the days left, their own yearly total, or untick Offered so it stops being offered to them (an intern gets no annual leave).',
            '"By leave type" shows one type for everyone, where you can also set the days left for all staff shown in one go.',
            'Click "Save changes" in the bar that appears. Nothing is stored before that, and the numbers then show on each profile and dashboard.',
        ],
    ],
    'ms'  => [
        'title' => 'Tetapan cuti',
        'body'  => 'Tetapkan baki cuti permulaan setiap orang, mengikut jenis cuti. Gunakan ini untuk membawa ke hadapan baki daripada sistem terdahulu semasa mula guna — taip bilangan hari yang tinggal bagi setiap orang, kemudian simpan. Ini adalah baki langsung: hari yang diperoleh setiap bulan ditambah kepadanya, dan cuti diluluskan ditolak daripadanya.',
        'who'   => 'HR & Pengurusan',
        'steps' => [
            'Buka tab Baki. "Ikut staf" menyenaraikan semua orang di kiri; pilih seorang untuk lihat semua cutinya sekali gus di kanan.',
            'Klik satu jenis cuti untuk ubah baki hari, jumlah setahunnya sendiri, atau buang tanda Layak supaya cuti itu tidak lagi ditawarkan (pelatih tiada cuti tahunan).',
            '"Ikut jenis cuti" menunjukkan satu jenis untuk semua orang, dan di situ anda boleh tetapkan baki semua staf yang dipaparkan sekali gus.',
            'Klik "Simpan perubahan" pada bar yang muncul. Tiada apa disimpan sebelum itu, dan nombor kemudian dipapar pada setiap profil dan papan pemuka.',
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

    {{-- At 390 px the four Malay tabs ran past the edge ("Cuti ganti" faded out): tighter padding fits them. --}}
    <style>@media (max-width: 480px) { .uj-lv-tabs[data-leave-tabs] .uj-lv-tab { padding: 0 10px; } }</style>
    <div class="uj-lv-tabs" role="tablist" style="margin-bottom:16px;" data-leave-tabs>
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

    {{-- From 1 November (as the HR bell), a reminder while next year has no public holiday yet: leave and
         attendance count around this list, so an empty year counts every holiday as a work day. --}}
    @php
        $holidayNextYear = now()->year + 1;
    @endphp
    @if (\App\Support\SettingsHome::lookingAhead() && ! $holidays->contains(fn ($h) => $h->date->year === $holidayNextYear))
        <div class="uj-alert" data-holiday-reminder role="status" style="background:color-mix(in srgb,var(--amber) 9%,#fff);border-color:color-mix(in srgb,var(--amber) 40%,var(--hairline));color:var(--amber-ink);">
            <span class="uj-alert-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l10 18H2L12 3z"/><path d="M12 10v5M12 18v.01"/></svg></span>
            <span class="uj-alert-msg" x-text="$store.ui.lang==='en' ? @js($holidayNextYear.' has no public holidays yet. Add them before 1 January so leave and attendance are counted correctly.') : @js($holidayNextYear.' belum ada cuti umum. Tambah sebelum 1 Januari supaya cuti dan kehadiran dikira dengan betul.')">{{ $holidayNextYear }} has no public holidays yet. Add them before 1 January so leave and attendance are counted correctly.</span>
        </div>
    @endif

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

    @if ($leaveTypes->isEmpty())
        <div class="uj-card" style="padding:22px;text-align:center;color:var(--muted);font-size:13px;">
            <span x-text="$store.ui.lang==='en' ? 'No leave types yet. Add leave types before setting opening balances.' : 'Tiada jenis cuti lagi. Tambah jenis cuti sebelum menetapkan baki permulaan.'">No leave types yet.</span>
        </div>
    @elseif ($setupStaff->isEmpty())
        <div class="uj-card" style="padding:22px;text-align:center;color:var(--muted);font-size:13px;">
            <span x-text="$store.ui.lang==='en' ? 'No active staff to set balances for.' : 'Tiada staf aktif untuk menetapkan baki.'">No active staff.</span>
        </div>
    @else
        @include('partials.leave-setup-balances')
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
