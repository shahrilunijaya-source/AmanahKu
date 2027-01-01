{{-- Job record card on the profile: the Worksy employment record read as rows, and for HR and management one inline editor in the same card.
     The editor holds the job fields (saved as one new Job history row on the effective date) and Staff ID, joined date, confirmation date and
     work arrangement (saved by EmployeeController::update, same rules). Expects $p, $canEditEmployment, $canSeeSalary, $fs and the org option lists. --}}
@php
    use App\Support\ProfileText as T;
    $isProbation = $p->status === 'probation';
@endphp
<section class="uj-card pf-card" data-card="job-record" :data-editing="editEmployment ? '' : null">
    <div class="pf-sh"><h3>{!! T::l('Job record', 'Rekod kerja') !!}</h3>
        <span class="who" x-show="editEmployment" x-cloak>{!! T::l('Editing', 'Sedang disunting') !!}</span>
        @if ($canEditEmployment ?? false)
            <span x-show="!editEmployment" style="display:flex;gap:8px;">
                <button type="button" @click="editStatus = true" class="uj-btn-ghost pf-btn sm">{!! T::l('Change status', 'Ubah status') !!}</button>
                <button type="button" @click="editEmployment = true" class="uj-btn-ghost pf-btn sm" data-edit-card="employment"><svg class="pf-ico" style="width:16px;height:16px;" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/></svg>{!! T::l('Edit', 'Sunting') !!}</button>
            </span>
        @endif
    </div>
    <div x-show="!editEmployment">
        @include('partials.profile.employment-rows', ['p' => $p, 'canSeeSalary' => $canSeeSalary ?? false, 'design' => true])
    </div>
    @if ($canEditEmployment ?? false)
        <form x-show="editEmployment" x-cloak x-data="changedOnly()" data-restored="{{ $errors->any() ? 'true' : 'false' }}" data-errors="{{ $errors->any() ? json_encode(collect($errors->getMessages())->map(fn ($m) => $m[0])->all()) : '' }}" data-changed-only method="post" action="{{ route('employees.employment.update', $p) }}" data-card-form="employment">
            @csrf
            <div class="pf-note edit"><svg class="pf-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/></svg>
                <div><b>{!! T::l('You are editing the Job record only.', 'Anda menyunting Rekod kerja sahaja.') !!}</b> {!! T::l('Only the fields you change are saved, with one new row in Job history on the effective date. Pay, bank and personal details are not changed from this form. Moving to another group with unsaved changes asks first.', 'Hanya medan yang anda ubah disimpan, dengan satu baris baharu dalam Sejarah kerja pada tarikh berkuat kuasa. Gaji, bank dan butiran peribadi tidak diubah dari borang ini. Berpindah ke kumpulan lain dengan perubahan belum disimpan akan bertanya dahulu.') !!}</div></div>
            @if ($errors->any() && ! in_array(session('form'), ['personal', 'family', 'bank', 'work', 'asset'], true))
                <div class="pf-note" style="border-color:var(--red);color:var(--red);">{{ $errors->first() }}<span data-save-failed style="display:block;margin-top:3px;color:var(--ink);">{!! T::l('Nothing was saved. Your changes are still here: fix the line above and save again.', 'Tiada yang disimpan. Perubahan anda masih di sini: betulkan baris di atas dan simpan semula.') !!}</span></div>
            @endif
            @php $waOpts = ['office' => ['Office', 'Pejabat'], 'client' => ['Client site', 'Tapak klien'], 'wfh' => ['Work from home', 'Kerja dari rumah'], 'hybrid' => ['Hybrid', 'Hibrid']]; @endphp
            <div class="pf-ed">
                <div class="pf-f"><label>{!! T::l('Effective date', 'Tarikh berkuat kuasa') !!} *</label><input type="date" name="effective_on" data-always value="{{ old('effective_on', now()->toDateString()) }}" required /></div>
                <div class="pf-f"><label>{!! T::l('Staff ID', 'ID staf') !!}</label><input name="staff_id" value="{{ old('staff_id', $p->staff_id) }}" maxlength="50" /></div>
                <div class="pf-f"><label>{!! T::l('Joined date', 'Tarikh menyertai') !!}</label><input type="date" name="joined_at" value="{{ old('joined_at', $p->joined_at?->format('Y-m-d')) }}" max="{{ now()->toDateString() }}" /></div>
                @if ($isProbation)
                    <div class="pf-f"><label>{!! T::l('Confirmation date', 'Tarikh pengesahan') !!}</label><input type="date" disabled value="{{ $p->confirmed_at?->format('Y-m-d') }}" style="opacity:.6;" />
                        <div class="was">{!! T::l('On probation: confirm through', 'Dalam percubaan: sahkan melalui') !!} <a href="{{ route('app.screen', 'progression') }}?emp={{ $p->id }}&action=confirmation" style="color:var(--red);">{!! T::l('Progression > Confirmation', 'Kemajuan Kerjaya > Pengesahan') !!}</a>.</div></div>
                @else
                    <div class="pf-f"><label>{!! T::l('Confirmation date', 'Tarikh pengesahan') !!}</label><input type="date" name="confirmed_at" value="{{ old('confirmed_at', $p->confirmed_at?->format('Y-m-d')) }}" />
                        <div class="was">{!! T::l('Corrects the record only. To take back a confirmation, use Undo confirmation under Progression > Confirmation.', 'Hanya membetulkan rekod. Untuk membatalkan pengesahan, guna Batalkan pengesahan di Kemajuan Kerjaya > Pengesahan.') !!}</div></div>
                @endif
                <div class="pf-f"><label>{!! T::l('Work arrangement', 'Pengaturan kerja') !!}</label>
                    <select name="work_arrangement">@foreach ($waOpts as $v => [$wEn, $wMs])<option value="{{ $v }}" @selected(old('work_arrangement', $p->work_arrangement ?? 'office') === $v) x-text="$store.ui.lang==='en' ? @js($wEn) : @js($wMs)">{{ $wEn }}</option>@endforeach</select></div>
            </div>
            @include('partials.profile.employment-form-fields', ['e' => $p, 'canSeeSalary' => $canSeeSalary ?? false, 'inCard' => true, 'fs' => ''])
            @include('partials.profile.card-bar', ['close' => 'editEmployment = false'])
        </form>
    @endif
</section>
@if ($canEditEmployment ?? false)
    @include('partials.profile.status-row')
@endif
