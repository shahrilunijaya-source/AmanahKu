{{-- Workplace and assets card: work details, work location and the assets issued to this person; HR and management edit the details inline.
     Expects $p, $canEditWork, $workSites, $aIcon, $aSc. --}}
@php
    use App\Support\ProfileText as T;
    $L = fn ($en, $ms) => T::l($en, $ms);
    $canEdit = $canEditWork ?? false;
    $v = fn ($x) => filled($x) ? $x : '—';
    $dd = fn ($x) => T::date($x);
    $site = $p->workSite;
    $schedule = T::word('arrangement', $p->work_arrangement ?? 'office');
    $times = $site && $site->work_start ? substr($site->work_start, 0, 5).' – '.substr((string) $site->work_end, 0, 5) : null;
    $allowedIds = $p->allowedWorkSites->pluck('id')->all();
    $form = session('form');
    $assetStatus = ['assigned' => ['In use', 'Digunakan'], 'available' => ['Available', 'Ada'], 'maintenance' => ['In repair', 'Dalam baik pulih'], 'retired' => ['Retired', 'Dilupuskan']];
    $assetKind = ['laptop' => ['Laptop', 'Komputer riba'], 'phone' => ['Phone', 'Telefon'], 'vehicle' => ['Vehicle', 'Kenderaan'], 'furniture' => ['Furniture', 'Perabot'], 'other' => ['Other', 'Lain-lain']];
    $rows = [
        ['Employee ID', 'ID pekerja', $v($p->staff_id)], ['Attendance ID', 'ID kehadiran', $v($p->attendance_id)],
        ['Work phone', 'Telefon kerja', $v($p->work_phone)], ['Work e-mail', 'E-mel kerja', $v($p->email)],
        ['Schedule', 'Jadual', $times ? new \Illuminate\Support\HtmlString(T::word('arrangement', $p->work_arrangement ?? 'office').e(', '.$times)) : $schedule],
        ['Primary work location', 'Lokasi kerja utama', $site?->name ?? '—'],
        ['Benefit start date', 'Tarikh mula faedah', $dd($p->benefit_start_at ?? $p->confirmed_at)],
        ['Allowed clock-in sites', 'Lokasi daftar masuk dibenarkan', $p->allowedWorkSites->isEmpty() ? T::l('Any configured site', 'Mana-mana lokasi yang ditetapkan') : $p->allowedWorkSites->pluck('name')->join(', ')],
    ];
@endphp
<section class="uj-card pf-card" data-card="workplace" :data-editing="editWork ? '' : null">
    <div class="pf-sh"><h3>{!! $L('Workplace and assets', 'Tempat kerja dan aset') !!}</h3>
        <span class="who" x-show="editWork" x-cloak>{!! $L('Editing', 'Sedang disunting') !!}</span>
        @if ($canEdit)<button type="button" x-show="!editWork" @click="editWork = true" class="uj-btn-ghost pf-btn sm" data-edit-card="work"><svg class="pf-ico" style="width:16px;height:16px;" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/></svg>{!! $L('Edit', 'Sunting') !!}</button>@endif
    </div>
    <div x-show="!editWork">
        <dl class="pf-rows c3">
            @foreach ($rows as [$ren, $rms, $val])
                <div class="pf-r"><dt>{!! $L($ren, $rms) !!}</dt><dd>{{ $val }}</dd></div>
            @endforeach
        </dl>
    </div>
    @if ($canEdit)
        <form x-show="editWork" x-cloak x-data="changedOnly()" data-restored="{{ $errors->any() ? 'true' : 'false' }}" data-errors="{{ $errors->any() ? json_encode(collect($errors->getMessages())->map(fn ($m) => $m[0])->all()) : '' }}" data-changed-only method="post" action="{{ route('employees.work.update', $p) }}">
            @csrf
            @if ($errors->any() && $form === 'work')<div class="pf-note" style="border-color:var(--red);color:var(--red);">{{ $errors->first() }}<span data-save-failed style="display:block;margin-top:3px;color:var(--ink);">{!! $L('Nothing was saved. Your changes are still here: fix the line above and save again.', 'Tiada yang disimpan. Perubahan anda masih di sini: betulkan baris di atas dan simpan semula.') !!}</span></div>@endif
            <div class="pf-ed">
                <div class="pf-f"><label>{!! $L('Attendance ID', 'ID kehadiran') !!}</label><input name="attendance_id" maxlength="40" value="{{ old('attendance_id', $p->attendance_id) }}" /></div>
                <div class="pf-f"><label>{!! $L('Work phone', 'Telefon kerja') !!}</label><input name="work_phone" maxlength="40" value="{{ old('work_phone', $p->work_phone) }}" /></div>
                <div class="pf-f"><label>{!! $L('Benefit start date', 'Tarikh mula faedah') !!}</label><input type="date" name="benefit_start_at" value="{{ old('benefit_start_at', ($p->benefit_start_at ?? $p->confirmed_at)?->toDateString()) }}" /></div>
                <div class="pf-f"><label>{!! $L('Primary work location', 'Lokasi kerja utama') !!}</label>
                    <select name="work_site_id"><option value="">—</option>@foreach ($workSites as $s)<option value="{{ $s->id }}" @selected(old('work_site_id', $p->work_site_id) == $s->id)>{{ $s->name }}</option>@endforeach</select></div>
                <div class="pf-f full">
                    <label>{!! $L('Allowed clock-in sites (none ticked = any configured site)', 'Lokasi daftar masuk dibenarkan (tiada = mana-mana lokasi)') !!}</label>
                    <input type="hidden" name="allowed_work_sites" value="" data-always />
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:6px 14px;font-size:12.5px;color:var(--body);">
                        @foreach ($workSites as $s)
                            <label style="display:flex;align-items:center;gap:8px;margin:0;font-weight:400;color:var(--body);"><input type="checkbox" data-always name="allowed_work_sites[]" value="{{ $s->id }}" @checked(in_array($s->id, (array) old('allowed_work_sites', $allowedIds)))> {{ $s->name }}</label>
                        @endforeach
                    </div>
                </div>
            </div>
            @include('partials.profile.card-bar', ['close' => 'editWork = false'])
        </form>
    @endif
    @forelse ($p->assets as $a)
        <div x-data="{ open: {{ ($form === 'asset' && old('_asset') == $a->id) ? 'true' : 'false' }} }" data-asset-row style="border-top:1px solid var(--hairline-soft);">
            <div class="pf-li" style="border-top:0;">
                <span class="t"><span class="t1">{{ $a->name }}{{ $a->serial ? ', '.$a->serial : '' }}</span>
                    <span class="t2" style="display:block;">{!! $L(...($assetKind[$a->category] ?? [ucfirst($a->category), ucfirst($a->category)])) !!} · {!! $L('Issued', 'Dikeluarkan') !!} {!! $dd($a->assigned_at) !!}@if ($a->returned_at) · {!! $L('Returned', 'Dipulangkan') !!} {!! $dd($a->returned_at) !!}@endif @if ($a->reference_no) · Ref {{ $a->reference_no }}@endif · <span style="color:{{ $aSc[$a->status] ?? 'var(--muted)' }};font-weight:600;">{!! $L(...($assetStatus[$a->status] ?? [ucfirst($a->status), ucfirst($a->status)])) !!}</span>@if ($a->remark) · {{ $a->remark }}@endif</span></span>
                @if ($canEdit)<button type="button" @click="open = !open" :aria-expanded="open ? 'true' : 'false'" class="uj-btn-ghost pf-btn sm">{!! $L('Edit', 'Sunting') !!}</button>@endif
            </div>
            @if ($canEdit)
                <form x-show="open" x-cloak method="post" action="{{ route('assets.details', $a) }}">
                    @csrf
                    <input type="hidden" name="_asset" value="{{ $a->id }}" />
                    @if ($form === 'asset' && old('_asset') == $a->id && $errors->any())<div class="pf-note" style="border-color:var(--red);color:var(--red);">{{ $errors->first() }}</div>@endif
                    <div class="pf-ed" style="grid-template-columns:repeat(3,minmax(0,1fr));">
                        <div class="pf-f"><label>{!! $L('Returned on', 'Tarikh pulang') !!}</label><input type="date" name="returned_at" value="{{ old('_asset') == $a->id ? old('returned_at') : $a->returned_at?->toDateString() }}" /></div>
                        <div class="pf-f"><label>{!! $L('Reference No', 'No. rujukan') !!}</label><input name="reference_no" maxlength="80" value="{{ old('_asset') == $a->id ? old('reference_no') : $a->reference_no }}" /></div>
                        <div class="pf-f"><label>{!! $L('Remark', 'Catatan') !!}</label><input name="remark" maxlength="500" value="{{ old('_asset') == $a->id ? old('remark') : $a->remark }}" /></div>
                        <div><button type="submit" class="uj-btn-primary pf-btn">{!! $L('Save', 'Simpan') !!}</button></div>
                    </div>
                </form>
            @endif
        </div>
    @empty
        <p style="font-size:12.5px;color:var(--muted);margin:0;padding:10px 20px 16px;border-top:1px solid var(--hairline-soft);">{!! $L('No assets assigned to this person.', 'Tiada aset ditugaskan kepada orang ini.') !!}</p>
    @endforelse
</section>
