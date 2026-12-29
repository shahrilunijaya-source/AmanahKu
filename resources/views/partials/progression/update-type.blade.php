{{-- Update Type select and its "Others (please specify)" note, for the single and batch update.
     Expects $default, $fs, $L, and an enclosing x-data with `type`. --}}
@php $lbl = 'display:block;font-size:11.5px;color:var(--muted);margin-bottom:4px;'; @endphp
<div style="max-width:320px;"><label style="{{ $lbl }}">{!! $L('Update Type', 'Jenis Kemas Kini') !!} *</label>
    <select name="update_type" required x-model="type" style="{{ $fs }}">@if ($default === '')<option value="">—</option>@endif @foreach (\App\Services\EmploymentRecordService::UPDATE_TYPES as $k => [$en, $ms])<option value="{{ $k }}" @selected(old('update_type', $default) === $k) x-text="$store.ui.lang==='en' ? @js($en) : @js($ms)">{{ $en }}</option>@endforeach</select></div>
<div style="max-width:320px;" x-show="type === 'other'" x-cloak><label style="{{ $lbl }}">{!! $L('Please specify', 'Nyatakan') !!} *</label>
    <input name="update_type_other" maxlength="{{ \App\Services\EmploymentRecordService::UPDATE_TYPE_OTHER_MAX }}" value="{{ old('update_type_other') }}" :required="type === 'other'" :disabled="type !== 'other'" style="{{ $fs }}" /></div>
