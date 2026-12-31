{{-- The top of the profile: a thin cover strip, the identity (name, chips, position, line of facts), the actions and ONE row of
     four facts joined to it. Expects $p, $isOwn, $fillItems, $viewedCompletion and the usual gates. --}}
@php
    use App\Support\ProfileText as T;
    [$stEn, $stMs] = T::status($p->status, $p->confirmed_at !== null);
    $annualRow = $p->annualLeaveRow();
    $trimDays = fn (float $d) => rtrim(rtrim(number_format($d, 1), '0'), '.');
        $openTasks = $p->workItems->whereIn('status', ['todo', 'prog', 'review']);
    $dueThisWeek = $openTasks->filter(fn ($w) => $w->due_at && $w->due_at->between(now()->startOfDay(), now()->endOfWeek()))->count();
    $bookedLeave = collect($leaveHistory ?? [])->filter(fn ($lr) => in_array($lr->status, ['approved', 'verified', 'submitted'], true) && $lr->date_from && $lr->date_from->isFuture())->sortBy('date_from')->first();
    $fillMine = collect($fillItems ?? [])->where('by', 'person')->count();
    $fillHr = collect($fillItems ?? [])->where('by', 'hr')->count();
    $missingCount = count($fillItems ?? []);
@endphp
<div class="uj-card" data-profile-top style="padding:0;overflow:visible;">
        <div x-data="{ pick: {{ $errors->has('photo') || $errors->has('preset') ? 'true' : 'false' }} }" @cover-pick.window="pick = !pick" data-cover-strip>
            <div class="pf-cover">
                <span>{!! T::l('Cover picture', 'Gambar sampul') !!}</span>
                <span style="display:flex;gap:8px;flex-wrap:wrap;">
                    @if ($isOwn)
                        <button type="button" class="uj-btn-ghost pf-btn sm" @click="pick = !pick" :aria-expanded="pick ? 'true' : 'false'" style="background:#fff;">{!! $p->cover_path ? T::l('Change cover picture', 'Tukar gambar sampul') : T::l('Pick a cover picture', 'Pilih gambar sampul') !!}</button>
                    @endif
                    @if ($p->cover_path)
                        <form method="post" action="{{ route('employees.cover.destroy', $p) }}" style="display:contents;">
                            @csrf
                            <button type="submit" class="uj-btn-ghost pf-btn sm" style="background:#fff;">{!! T::l('Remove cover picture', 'Buang gambar sampul') !!}</button>
                        </form>
                    @endif
                </span>
            </div>
            @if ($isOwn)
                <div x-show="pick" x-cloak style="padding:10px 20px 0;">@include('partials.profile-cover-picker', ['employee' => $p])</div>
            @endif
        </div>
    <div class="pf-hero">
        <div class="pf-av" style="background:{{ $p->avatar_color }};">{{ $p->initials }}</div>
        <div class="pf-id">
            <div class="pf-nm">
                <h3>{{ $p->display_name }}</h3>
                <span class="pf-pill" data-status-chip style="color:{{ $stColor }};">{!! T::l($stEn, $stMs) !!}</span>
                @if ($p->payroll_only && ($canSetPayrollOnly ?? false))<span class="pf-pill" style="border-style:dashed;border-color:var(--ink);color:var(--ink);" :title="$store.ui.lang==='en'?'Paid every month, hidden from attendance, timesheets and reports':'Dibayar setiap bulan, disembunyikan daripada kehadiran, lembaran masa dan laporan'">{!! T::l('Payroll only', 'Gaji sahaja') !!}</span>@endif
                @foreach (($awardBadges ?? collect()) as $badge)
                    @php $copy = \App\Support\AwardCatalog::copy($badge['key']); @endphp
                    <span class="pf-chp" data-award-badge="{{ $badge['key'] }}" title="{{ $copy['en']['name'] }}">{!! T::l($copy['en']['name'], $copy['ms']['name']) !!}@if ($badge['wins'] > 1)&nbsp;<span style="color:var(--muted);">×{{ $badge['wins'] }}</span>@endif</span>
                    @if ($badge['hallOfFame'])<span class="pf-chp" data-hall-of-fame="{{ $badge['key'] }}" title="Hall of Fame">{!! T::l('Hall of Fame', 'Dewan Kemasyhuran') !!}</span>@endif
                @endforeach
                @foreach (($questBadges ?? collect()) as $badge)
                    @php $until = \Illuminate\Support\Carbon::parse($badge->expires_at); @endphp
                    <span class="pf-chp" data-quest-badge="{{ $badge->quest_id }}" title="Side Quest, until {{ $until->format('j M') }}">{{ $badge->title }}</span>
                @endforeach
            </div>
            <div class="pf-sub">{{ collect([$p->positionBand?->title ?? $p->position, $p->department?->name, $p->branch?->name])->filter()->implode(' · ') ?: '—' }}</div>
            <div class="pf-meta">
                {!! T::l('Staff ID', 'ID staf') !!} {{ $p->staff_id ?? '—' }}
                @if ($p->joined_at) · {!! T::l('Joined', 'Menyertai') !!} {!! T::date($p->joined_at) !!} ({!! T::span($p->joined_at, $p->last_working_day) !!})@endif
                @if ($p->reportsTo) · {!! T::l('Reports to', 'Melapor kepada') !!} {{ $p->reportsTo->name }}@endif
            </div>
        </div>
        <div class="pf-acts{{ $isOwn ? '' : ' one-line' }}">
            @if (($msgEnabled ?? false) && ! $isOwn)
                <a href="{{ route('app.screen', 'messages') }}?to={{ $p->id }}" class="uj-btn-ghost pf-btn">{!! T::l('Message', 'Mesej') !!}</a>
            @endif
            <a href="{{ route('app.screen', 'orgchart') }}" class="uj-btn-ghost pf-btn">{!! T::l('Org chart', 'Carta organisasi') !!}</a>
            @if ($isOwn)
                <a href="{{ route('welcome.show') }}" class="uj-btn-ghost pf-btn">{!! T::l('Update my personal details', 'Kemas kini butiran peribadi saya') !!}</a>
                <button type="button" class="uj-btn-ghost pf-btn" x-data="{ plain: {{ ($keepItPlain ?? false) ? 'true' : 'false' }} }" :aria-pressed="plain ? 'true' : 'false'" :style="plain ? 'border-color:var(--ink);box-shadow:inset 3px 0 0 var(--ink)' : ''"
                    @click="plain = ! plain; fetch('/app/dashboard/prefs', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ plain: plain }) }).catch(() => {})">{!! T::l('Keep it plain', 'Mod ringkas') !!}</button>
            @endif
            @if ($canEdit)@include('partials.profile.account-actions')@endif
        </div>
    </div>
    <div class="pf-facts">
        <div class="pf-fact" data-fact="leave"><div class="k">{!! T::l('Annual leave', 'Cuti tahunan') !!}</div>
            <div class="v">{{ $trimDays($p->annualLeaveBalance()) }}@if ($annualRow && $annualRow->effectiveEntitlement() > 0) {!! T::l('of', 'daripada') !!} {{ $trimDays($annualRow->effectiveEntitlement()) }}@endif {!! T::l('days', 'hari') !!}</div>
            @if ($bookedLeave)<div class="s">{!! T::l($trimDays($bookedLeave->wholeDays()).' days booked from '.$bookedLeave->date_from->format('j M'), $trimDays($bookedLeave->wholeDays()).' hari ditempah mulai '.$bookedLeave->date_from->format('j').' '.['Jan','Feb','Mac','Apr','Mei','Jun','Jul','Ogo','Sep','Okt','Nov','Dis'][$bookedLeave->date_from->month - 1]) !!}</div>@endif</div>
        <div class="pf-fact" data-fact="tasks"><div class="k">{!! T::l('Open tasks', 'Tugasan terbuka') !!}</div>
            <div class="v">{{ $openTasks->count() }}</div>
            @if ($dueThisWeek)<div class="s">{!! T::l($dueThisWeek.' due this week', $dueThisWeek.' tamat minggu ini') !!}</div>@endif</div>
        @if ($kpiGate ?? false)
            <div class="pf-fact" data-fact="kpi"><div class="k">KPI · H1</div><div class="v">{{ $p->kpi_pct }}%</div></div>
        @endif
        @if ($viewedCompletion ?? null)
            <div class="pf-fact" data-fact="completion"><div class="k">{!! $isOwn ? T::l('Your profile', 'Profil anda') : T::l('Profile complete', 'Profil lengkap') !!}</div>
                <div class="v">{{ $viewedCompletion['pct'] }}%</div>
                <div class="s">
                    @if ($isOwn){!! T::l($fillMine.' for you, '.$fillHr.' for HR', $fillMine.' untuk anda, '.$fillHr.' untuk HR') !!}
                    @elseif ($missingCount){!! T::l($missingCount.' items still empty', $missingCount.' item belum diisi') !!}
                    @else{!! T::l('Nothing missing', 'Tiada yang tertinggal') !!}@endif
                </div>
                @php
                    $compGroups = collect($viewedCompletion['groups']);
                    $compDone = $compGroups->where('done', true)->count();
                @endphp
                {{-- How the percentage is counted: whole sections, and a section counts only once every item in it is filled. --}}
                <div class="s" data-completion-basis title="{{ $compGroups->map(fn ($g) => ($g['done'] ? '✓ ' : '✗ ').$g['label_ms'].' / '.$g['label'])->implode(' · ') }}">{!! T::l($compDone.' of '.$compGroups->count().' sections complete', $compDone.' daripada '.$compGroups->count().' bahagian lengkap') !!}</div></div>
        @else
            <div class="pf-fact" data-fact="status"><div class="k">{!! T::l('Probation', 'Percubaan') !!}</div><div class="v" style="color:{{ $stColor }};">{!! T::l($stEn, $stMs) !!}</div>
                @if ($p->confirmed_at ?? $p->joined_at)<div class="s">{!! $p->confirmed_at ? T::l('Since ', 'Sejak ') : T::l('Joined ', 'Menyertai ') !!}{!! T::date($p->confirmed_at ?? $p->joined_at) !!}</div>@endif</div>
        @endif
    </div>
</div>
