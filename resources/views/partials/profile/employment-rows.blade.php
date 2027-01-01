{{-- Read-only grid of the Worksy employment record. Expects $p (Employee), $canSeeSalary. Shared by the
     profile Job record card ($design: drawn as the card's rows, in both languages) and the Progression "Current" column. --}}
@php
    use App\Support\ProfileText as T;
    $design = $design ?? false;
    $L = fn ($en, $ms) => '<span x-text="'.e("\$store.ui.lang==='en' ? ".json_encode($en).' : '.json_encode($ms)).'">'.e($en).'</span>';
    $d = $design ? fn ($v) => T::date($v) : fn ($v) => $v ? $v->format('d/m/Y') : '—';
    $period = $design ? fn ($m, $dd) => T::period($m, $dd) : fn ($m, $dd) => ($m || $dd) ? trim(($m ? "{$m}M " : '').($dd ? "{$dd}D" : '')) : '—';
    $payModeL = ['monthly' => 'Monthly Rate', 'daily' => 'Daily Rate', 'hourly' => 'Hourly Rate'];
    $termL = ['daily' => 'Daily', 'weekly' => 'Weekly', 'biweekly' => 'Bi-Weekly', 'monthly' => 'Monthly'];
    $methodL = ['cash' => 'Cash', 'bank' => 'Bank', 'cheque' => 'Cheque'];
    if ($design) {
        [$stEn, $stMs] = T::status($p->status, $p->confirmed_at !== null);
    }
    $rows = [
        ...($design ? [['Status', 'Status', T::l($stEn, $stMs), 'data-status-row'], ['Staff ID', 'ID staf', $p->staff_id ?? '—'], ['Work arrangement', 'Pengaturan kerja', T::word('arrangement', $p->work_arrangement ?? 'office')]] : []),
        ['Hire Date', 'Tarikh Mula', $d($p->joined_at)],
        ...($design ? [['Length of service', 'Tempoh perkhidmatan', $p->joined_at ? T::span($p->joined_at, $p->last_working_day) : '—'], ['Due for confirmation', 'Tarikh pengesahan dijangka', ($p->joined_at && ($p->probation_months || $p->probation_days)) ? T::date($p->joined_at->copy()->addMonths((int) $p->probation_months)->addDays((int) $p->probation_days)) : '—']] : []),
        ['Probation Period', 'Tempoh Percubaan', $period($p->probation_months, $p->probation_days)],
        ['Confirmation Date', 'Tarikh Pengesahan', $d($p->confirmed_at)],
        ['Resign Notice Period', 'Tempoh Notis Berhenti', $period($p->resign_notice_months, $p->resign_notice_days)],
        ['Resigned Date', 'Tarikh Berhenti', $d($p->resigned_at)],
        ['Short Notice Period', 'Tempoh Notis Singkat', $period($p->short_notice_months, $p->short_notice_days)],
        ['Branch', 'Cawangan', $p->branch?->name ?? '—'],
        ['Department', 'Jabatan', $p->department?->name ?? '—'],
        ['Division', 'Bahagian', $p->division ?? '—'],
        ['Position', 'Jawatan', $p->positionBand?->title ?? $p->position ?? '—'],
        ['Reporting To', 'Melapor Kepada', $p->reportsTo?->name ?? '—'],
        ['Category', 'Kategori', $p->category ?? '—'],
        ['Job Grade', 'Gred', $p->job_grade ?? '—'],
        ['Line', 'Barisan', $p->line ?? '—'],
        ['Section', 'Seksyen', $p->section ?? '—'],
        ['Employment Type', 'Jenis Pekerjaan', $p->employmentType?->name ?? '—'],
    ];
    if (($canSeeSalary ?? false) && ! $design) {
        $rows[] = ['Basic Salary', 'Gaji Pokok', $p->salary === null ? '—' : ($design ? new \Illuminate\Support\HtmlString(e('RM '.number_format((float) $p->salary, 2)).' · '.T::word('pay_mode', $p->pay_mode)) : 'MYR '.number_format((float) $p->salary, 2).' · '.($payModeL[$p->pay_mode] ?? $p->pay_mode))];
    }
    // Payment term and method: the person, HR and directors only (not plain management).
    if (($canSeeSalary ?? false) || ($canSeePaymentTerms ?? false)) {
        $rows[] = ['Payment Term', 'Tempoh Bayaran', $design ? T::word('term', $p->payment_term) : ($termL[$p->payment_term] ?? '—')];
        $rows[] = ['Payment Method', 'Kaedah Bayaran', $design ? T::word('method', $p->payment_method) : ($methodL[$p->payment_method] ?? '—')];
    }
    $rows[] = ['Remark', 'Catatan', $p->employment_remark ?? '—'];
@endphp
@if ($design)
    <dl class="pf-rows c3">
        @foreach ($rows as $r)
            <div class="pf-r" {{ $r[3] ?? '' }}><dt>{!! $L($r[0], $r[1]) !!}</dt><dd>{{ $r[2] }}</dd></div>
        @endforeach
    </dl>
@else
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax({{ $minCol ?? '260px' }},1fr));gap:14px 32px;">
    @foreach ($rows as [$en, $ms, $val])
        <div><div style="font-size:11px;color:var(--muted);margin-bottom:2px;">{!! $L($en, $ms) !!}</div><div style="font-size:13px;color:var(--ink);">{{ $val }}</div></div>
    @endforeach
</div>
@endif
