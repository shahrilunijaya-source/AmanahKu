{{-- Overview: read-only cards. Who sees which card follows DESIGN.md: Hubungan needs the personal group (not a manager),
     Rekod kerja needs the job group, the manager note stands in for both, Kemahiran only when there is something to show. --}}
@php
    use App\Support\ProfileText as T;
    $row = fn (string $en, string $ms, $value, bool $mis = false) => ['en' => $en, 'ms' => $ms, 'value' => $value, 'mis' => $mis];
    $sekilas = [
        $row('Department', 'Jabatan', $p->department?->name ?? '—'),
        $row('Branch', 'Cawangan', $p->branch?->name ?? '—'),
        $row('Reports to', 'Melapor kepada', $p->reportsTo?->name ?? '—'),
        $row('Employment type', 'Jenis pekerjaan', $p->employmentType?->name ?? '—'),
    ];
    $hubungan = [
        $row('Phone', 'Telefon', filled($p->phone) ? $p->phone : null, blank($p->phone)),
        $row('Work e-mail', 'E-mel kerja', filled($p->email) ? $p->email : null, blank($p->email)),
    ];
    $hasSkills = filled($p->skills) || filled($p->interests);
    $latest = ($employmentGate ?? false) ? $progressions->first() : null;
    $upcoming = collect($leaveHistory ?? [])->filter(fn ($lr) => in_array($lr->status, ['approved', 'verified', 'submitted'], true) && $lr->wholeDateTo()->isFuture())->sortBy('date_from')->take(2);
    $payslip = ($payrollGate ?? false) && $isOwn ? collect($payslips ?? [])->first() : null;
    $quickLinks = $isOwn && ! ($canEdit ?? false) && ($payslip || count($leaveHistory ?? []));
    $groupLink = fn (string $g) => route('app.screen', 'profile').($isOwn ? '' : '?emp='.$p->id).($isOwn ? '?' : '&').'tab='.$g;
    $chev = '<svg class="pf-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>';
@endphp
<div id="sec-overview" data-section="overview" x-show="has('overview')" class="pf-stack" style="padding:16px 0 0;">
    @include('partials.profile.fill-card')
    <div class="pf-g2">
        <section class="uj-card pf-card" data-card="sekilas">
            <div class="pf-sh"><h3>{!! T::l('At a glance', 'Sekilas') !!}</h3></div>
            <dl class="pf-rows">
                @foreach ($sekilas as $r)<div class="pf-r"><dt>{!! T::l($r['en'], $r['ms']) !!}</dt><dd>{{ $r['value'] }}</dd></div>@endforeach
            </dl>
        </section>
        @if ($personalGate ?? false)
            <section class="uj-card pf-card" data-card="hubungan">
                <div class="pf-sh"><h3>{!! T::l('Contact', 'Hubungan') !!}</h3></div>
                <dl class="pf-rows">
                    @foreach ($hubungan as $r)<div class="pf-r"><dt>{!! T::l($r['en'], $r['ms']) !!}</dt><dd class="{{ $r['mis'] ? 'mis' : '' }}">@if ($r['mis']){!! T::l('Not filled in', 'Belum diisi') !!}@else{{ $r['value'] }}@endif</dd></div>@endforeach
                </dl>
            </section>
        @else
            <section class="uj-card pf-card" data-card="manager-note">
                <div class="pf-sh"><h3>{!! T::l('What you can see here', 'Apa yang anda boleh lihat di sini') !!}</h3></div>
                <p style="margin:0;padding:0 20px 16px;font-size:12.5px;color:var(--muted);line-height:1.5;">{!! T::l('As a manager you see the work, leave, attendance, KPI and performance of staff in your team. Personal details, pay and documents are held by HR.', 'Sebagai pengurus, anda melihat kerja, cuti, kehadiran, KPI dan prestasi staf dalam pasukan anda. Maklumat peribadi, gaji dan dokumen dipegang oleh HR.') !!}</p>
            </section>
        @endif
    </div>
    <div class="pf-g2">
        @if ($hasSkills)
            <section class="uj-card pf-card" data-card="skills">
                <div class="pf-sh"><h3>{!! T::l('Skills and interests', 'Kemahiran dan minat') !!}</h3></div>
                <div style="padding:0 20px 16px;font-size:12.5px;color:var(--muted);line-height:1.6;">
                    @if (filled($p->skills))<div>{!! T::l('Skills', 'Kemahiran') !!}: {{ implode(', ', (array) $p->skills) }}</div>@endif
                    @if (filled($p->interests))<div>{!! T::l('Interests', 'Minat') !!}: {{ implode(', ', (array) $p->interests) }}</div>@endif
                </div>
            </section>
        @endif
        @if ($latest && ! $quickLinks)
            <section class="uj-card pf-card" data-card="job-record">
                <div class="pf-sh"><h3>{!! T::l('Job record', 'Rekod kerja') !!}</h3></div>
                @php [$stEn2, $stMs2] = T::status($p->status, $p->confirmed_at !== null); @endphp
                <a class="pf-li" href="{{ $groupLink('job') }}" @click.prevent="go('job')">
                    <span class="t"><span class="t1">{!! T::l($stEn2, $stMs2) !!}@if ($p->joined_at) · {!! T::date($p->confirmed_at ?? $p->joined_at) !!}@endif</span>
                        <span class="t2" style="display:block;">{!! T::l('Latest change', 'Perubahan terakhir') !!}: {!! T::date($latest->effective_on) !!}</span></span>{!! $chev !!}
                </a>
            </section>
        @elseif ($quickLinks)
            <section class="uj-card pf-card" data-card="quick-links">
                <div class="pf-sh"><h3>{!! T::l('Quick links', 'Pautan pantas') !!}</h3></div>
                @if ($payslip)<a class="pf-li" href="{{ route('app.screen', ['screen' => 'payroll-my', 'payslip' => $payslip->id]) }}"><span class="t"><span class="t1">{!! T::l('Latest payslip', 'Slip gaji terkini') !!}</span><span class="t2" style="display:block;">{!! T::date($payslip->created_at, false) !!}</span></span>{!! $chev !!}</a>@endif
                <a class="pf-li" href="{{ $groupLink('leave') }}" @click.prevent="go('leave')"><span class="t"><span class="t1">{!! T::l('Leave history', 'Sejarah cuti') !!}</span>@if (count($leaveHistory ?? []))<span class="t2" style="display:block;">{!! T::l(count($leaveHistory).(count($leaveHistory) === 1 ? ' request' : ' requests'), count($leaveHistory).' permohonan') !!}</span>@endif</span>{!! $chev !!}</a>
            </section>
        @elseif (! ($employmentGate ?? false) && $upcoming->isNotEmpty())
            <section class="uj-card pf-card" data-card="upcoming-leave">
                <div class="pf-sh"><h3>{!! T::l('Upcoming leave', 'Cuti akan datang') !!}</h3></div>
                @foreach ($upcoming as $lr)
                    <div class="pf-li"><span class="t"><span class="t1">{{ $lr->leaveType?->name ?? '—' }}</span><span class="t2" style="display:block;">{!! T::date($lr->date_from) !!} – {!! T::date($lr->wholeDateTo()) !!}</span></span></div>
                @endforeach
            </section>
        @endif
    </div>
    @include('partials.wall', ['employee' => $p, 'wall' => $wall ?? collect(), 'canHideFlowers' => $canHideFlowers ?? false, 'canGiveFlower' => $canGiveFlower ?? false, 'flowersLeft' => $flowersLeft ?? 0, 'alreadyGaveThisMonth' => $alreadyGaveThisMonth ?? false])
    @if ($pers && ($profileTestGate ?? false))
        <section class="uj-card pf-card" data-card="personality">
            <div class="pf-sh"><h3>{!! T::l('Personality profile', 'Profil personaliti') !!}</h3></div>
            <div style="padding:0 20px 16px;font-size:13px;color:var(--body);">
                <b style="color:var(--ink);">{{ $pers['type'] ?? '' }}</b> · {!! T::l('Spirit animal', 'Haiwan semangat') !!}: {{ $pers['animal'] ?? '' }}
                <div style="margin-top:6px;color:var(--muted);line-height:1.5;">{{ $pers['blurb'] ?? '' }}</div>
            </div>
        </section>
    @endif
    @if ($isOwn && ($profileTestGate ?? false))
        <div><a href="{{ route('app.screen', 'profile-test') }}" class="uj-btn-ghost pf-btn">{!! T::l($pers ? 'Retake the Profile Test' : 'Take the Profile Test', $pers ? 'Ambil semula Ujian Profil' : 'Ambil Ujian Profil') !!}</a></div>
    @endif
    @if ($canViewFull ?? false)
        <div><a href="{{ route('app.screen', 'documents') }}" class="uj-btn-ghost pf-btn" data-open-documents>{!! T::l('Open Documents', 'Buka Dokumen') !!}</a></div>
    @endif
</div>
