{{-- One timeline card for an EmployeeProgression $row. Expects $row, $canSeeSalary, $open (bool). --}}
@php
    $L = fn ($en, $ms) => '<span x-text="'.e("\$store.ui.lang==='en' ? ".json_encode($en).' : '.json_encode($ms)).'">'.e($en).'</span>';
    $titles = ['hired' => ['Hired', 'Diambil Bekerja'], 'confirmed' => ['Confirmed', 'Disahkan'], 'updated' => ['Updated', 'Dikemas kini'], 'resigned' => ['Resigned', 'Berhenti'], 'withdrawn' => ['Resignation Withdrawn', 'Perletakan Jawatan Ditarik Balik'], 'rehired' => ['Rehired', 'Diambil Semula'], 'unconfirmed' => ['Confirmation Undone', 'Pengesahan Dibatalkan']];
    $labels = ['status' => 'Status', 'department' => 'Department', 'division' => 'Division', 'section' => 'Section', 'position' => 'Position', 'job_grade' => 'Job Grade', 'category' => 'Category', 'line' => 'Line', 'branch' => 'Branch', 'reports_to' => 'Reporting To', 'employment_type' => 'Employment Type', 'probation_months' => 'Probation (months)', 'probation_days' => 'Probation (days)', 'basic_salary' => 'Basic Salary', 'pay_mode' => 'Pay Mode', 'payment_term' => 'Payment Term', 'payment_method' => 'Payment Method', 'reason' => 'Reason', 'last_working_day' => 'Last Working Day', 'confirmed_on' => 'Confirmation Date Removed'];
    $fmt = function (string $k, $v) {
        if ($v === null || $v === '') {
            return '—';
        }
        if ($k === 'reports_to') {
            return is_array($v) ? ($v['name'] ?? '—') : (string) $v;
        }
        if ($k === 'basic_salary') {
            return 'MYR '.number_format((float) $v, 2);
        }

        return is_scalar($v) ? (string) $v : json_encode($v);
    };
    $snap = $row->snapshot ?? [];
    if (! ($canSeeSalary ?? false)) {
        unset($snap['basic_salary'], $snap['pay_mode']);
    }
    // Payment term and method are the person's, HR's and the directors' only, in the history too.
    if (! (($canSeeSalary ?? false) || ($canSeePaymentTerms ?? false))) {
        unset($snap['payment_term'], $snap['payment_method']);
    }
    $changed = array_flip($row->changed_fields ?? []);
    // Errors from a rejected correction come back for the whole page, so scope them to the row that was submitted.
    $failed = $errors->any() && (int) old('row') === $row->id;
    $updateType = \App\Services\EmploymentRecordService::UPDATE_TYPES[$snap['update_type'] ?? ''] ?? null;
    // "Others (please specify)": the typed note is the label, e.g. "Lain-lain: Tukar nombor telefon".
    if (($snap['update_type'] ?? null) === 'other' && ($snap['update_type_other'] ?? '') !== '') {
        $updateType = ['Others: '.$snap['update_type_other'], 'Lain-lain: '.$snap['update_type_other']];
    }
    unset($snap['update_type'], $snap['update_type_other']);
    $takenBack = $row->type === 'confirmed' && in_array($row->id, $takenBackIds ?? \App\Models\EmployeeProgression::takenBackIds($row->employee_id), true);
@endphp
@php
    $labelsMs = ['status' => 'Status', 'department' => 'Jabatan', 'division' => 'Bahagian', 'section' => 'Seksyen', 'position' => 'Jawatan', 'job_grade' => 'Gred', 'category' => 'Kategori', 'line' => 'Barisan', 'branch' => 'Cawangan', 'reports_to' => 'Melapor kepada', 'employment_type' => 'Jenis pekerjaan', 'probation_months' => 'Percubaan (bulan)', 'probation_days' => 'Percubaan (hari)', 'basic_salary' => 'Gaji pokok', 'pay_mode' => 'Mod gaji', 'payment_term' => 'Tempoh bayaran', 'payment_method' => 'Kaedah bayaran', 'reason' => 'Sebab', 'last_working_day' => 'Hari bekerja terakhir', 'confirmed_on' => 'Tarikh pengesahan dibuang'];
    $changedEn = collect(array_keys($changed))->filter(fn ($k) => isset($labels[$k]) && array_key_exists($k, $snap))->map(fn ($k) => $labels[$k])->implode(', ');
    $changedMs = collect(array_keys($changed))->filter(fn ($k) => isset($labels[$k]) && array_key_exists($k, $snap))->map(fn ($k) => $labelsMs[$k] ?? $labels[$k])->implode(', ');
@endphp
<div x-data="{ open: {{ (($open ?? false) || $failed) ? 'true' : 'false' }} }" data-history-row style="border-top:1px solid var(--hairline-soft);">
    <button type="button" @click="open = !open" :aria-expanded="open ? 'true' : 'false'" class="pf-li" style="width:100%;text-align:left;background:none;border:0;cursor:pointer;">
        <span class="d">{!! \App\Support\ProfileText::date($row->effective_on) !!}</span>
        <span class="t" style="min-width:0;overflow-wrap:anywhere;"><span class="t1">{!! $L(...($titles[$row->type] ?? [ucfirst($row->type), ucfirst($row->type)])) !!}@if ($updateType) <span style="font-size:12px;font-weight:500;color:var(--muted);margin-left:8px;">· {!! $L(...$updateType) !!}</span>@endif @if ($takenBack) <span style="display:inline-block;font-size:11px;font-weight:600;color:var(--red);border:1px solid var(--red);border-radius:6px;padding:2px 8px;margin-left:8px;vertical-align:middle;">{!! $L('Taken back', 'Dibatalkan') !!}</span>@endif</span>@if ($changedEn !== '')<span class="t2" style="display:block;">{!! $L($changedEn, $changedMs) !!}</span>@endif</span>
        <svg class="pf-ico" viewBox="0 0 24 24" aria-hidden="true" :style="open ? 'transform:rotate(90deg)' : ''"><path d="M9 6l6 6-6 6"/></svg>
    </button>
    <div x-show="open" x-cloak style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px 32px;padding:4px 20px 16px;">
            {{-- Walk $labels, not $snap: MySQL JSON columns reorder object keys on write. --}}
            @foreach ($labels as $k => $label)
                @continue(! array_key_exists($k, $snap))
                @php $val = $snap[$k]; @endphp
                <div style="{{ isset($changed[$k]) ? 'background:var(--amber-tint,#fff7e6);border-radius:6px;padding:6px 8px;' : '' }}">
                    <div style="font-size:11px;color:var(--muted);">{!! $L($label, $labelsMs[$k] ?? $label) !!}</div>
                    <div style="font-size:13px;color:var(--ink);">{{ $fmt($k, $val) }}</div>
                </div>
            @endforeach
            @if ($row->remark)<div style="grid-column:1/-1;font-size:12.5px;color:var(--body);min-width:0;overflow-wrap:anywhere;">{{ $row->remark }}</div>@endif
            @if ($editable ?? false)
                <div style="grid-column:1/-1;" x-data="{ editing: {{ $failed ? 'true' : 'false' }} }">
                    <div x-show="!editing"><button type="button" @click="editing = true" title="Correct this record" aria-label="Correct this record" style="display:inline-flex;align-items:center;gap:6px;background:transparent;border:0;padding:0;cursor:pointer;font-size:12px;color:var(--info);">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9" /><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" /></svg>
                        {!! $L('Correct this record', 'Betulkan rekod ini') !!}
                    </button></div>
                    <div x-show="editing" x-cloak>
                        @if ($failed)<div style="background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12px;border-radius:8px;padding:8px 11px;margin-bottom:8px;">{{ $errors->first() }}</div>@endif
                        @include('partials.profile.timeline-row-edit', ['row' => $row, 'snap' => $snap, 'canSeeSalary' => $canSeeSalary ?? false, 'failed' => $failed, 'L' => $L])
                    </div>
                </div>
            @endif
            <div style="grid-column:1/-1;font-size:11.5px;color:var(--muted);margin-top:4px;">{!! $L('Recorded on', 'Direkod pada') !!} {!! \App\Support\ProfileText::date($row->created_at) !!}@if ($row->recordedBy), {!! $L('by', 'oleh') !!} {{ $row->recordedBy->name }}@endif</div>
        </div>
</div>
