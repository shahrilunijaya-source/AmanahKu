{{-- Job history card: one compact line per employee_progressions row, newest first; a line opens to the full record (and the correction form for HR and management). Expects $progressions, $canSeeSalary, $role. --}}
@php
    $L = fn ($en, $ms) => '<span x-text="'.e("\$store.ui.lang==='en' ? ".json_encode($en).' : '.json_encode($ms)).'">'.e($en).'</span>';
    $editable = in_array($role ?? null, ['management', 'hr'], true);
    $takenBackIds = $progressions->first() ? \App\Models\EmployeeProgression::takenBackIds($progressions->first()->employee_id) : [];
@endphp
<section class="uj-card pf-card" data-card="job-history">
    <div class="pf-sh"><h3>{!! $L('Job history', 'Sejarah kerja') !!}</h3><span class="who">{!! $L('Corrections are recorded, never written over', 'Pembetulan direkod, tidak ditulis ganti') !!}</span></div>
    @forelse ($progressions as $row)
        @include('partials.profile.timeline-row', ['row' => $row, 'open' => false, 'editable' => $editable, 'takenBackIds' => $takenBackIds])
    @empty
        <p style="font-size:12.5px;color:var(--muted);margin:0;padding:0 20px 16px;">{!! $L('No employment history yet.', 'Tiada sejarah pekerjaan lagi.') !!}</p>
    @endforelse
</section>
