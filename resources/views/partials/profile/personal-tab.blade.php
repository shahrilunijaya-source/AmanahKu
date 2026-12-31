{{-- Personal tab: Worksy personal information, contact, emergency contact and identification.
     Expects $p (Employee), $canEditPersonal, $canEditIdentity, $fs. --}}
@php
    use App\Support\PersonalOptions;
    $L = fn ($en, $ms) => \App\Support\ProfileText::l($en, $ms);
    $d = fn ($v) => \App\Support\ProfileText::date($v);
    $v = fn ($x) => filled($x) ? $x : '—';
    $marital = isset(PersonalOptions::MARITAL[$p->marital_status]) ? $L(...PersonalOptions::MARITAL[$p->marital_status]) : ($p->marital_status ? (string) $p->marital_status : '—');
    $genderWord = ['male' => ['Male', 'Lelaki'], 'female' => ['Female', 'Perempuan']];
    $sections = [
        ['Personal Information', 'Maklumat Peribadi', [
            ['Display name', 'Nama paparan', $p->name], ['First Name', 'Nama Pertama', $v($p->first_name)], ['Last Name', 'Nama Akhir', $v($p->last_name)],
            ['Full Name per IC/Passport', 'Nama Penuh mengikut IC/Pasport', $v($p->full_name_ic)], ['Known Name', 'Nama Panggilan', $v($p->nickname)],
            ['Religion', 'Agama', $v($p->religion)], ['Birth Date', 'Tarikh Lahir', $d($p->date_of_birth)],
            ['Gender', 'Jantina', $p->gender ? (isset($genderWord[$p->gender]) ? $L(...$genderWord[$p->gender]) : (string) $p->gender) : '—'], ['Marital Status', 'Status Perkahwinan', $marital],
            ['Race', 'Bangsa', $v($p->race)], ['Nationality', 'Kewarganegaraan', $v($p->nationality)], ['Blood Type', 'Jenis Darah', $v($p->blood_type)],
        ]],
        ['Contact & Address', 'Hubungan & Alamat', [
            ['Phone', 'Telefon', $v($p->phone)], ['Personal Email', 'E-mel Peribadi', $v($p->personal_email)],
            ['Address Line 1', 'Alamat Baris 1', $v($p->address)], ['Address Line 2', 'Alamat Baris 2', $v($p->address_2)],
            ['City', 'Bandar', $v($p->city)], ['State', 'Negeri', $v($p->state)], ['Postcode', 'Poskod', $v($p->postcode)], ['Country', 'Negara', $v($p->country)],
        ]],
        ['Emergency Contact', 'Hubungan Kecemasan', [
            ['Name', 'Nama', $v($p->emergency_contact_name)], ['Phone', 'Telefon', $v($p->emergency_contact_phone)], ['Relationship', 'Hubungan', $v($p->emergency_contact_relationship)],
        ]],
        ['Identification', 'Pengenalan', [
            ['NRIC', 'No. K/P', $v($p->nric)], ['Passport No', 'No. Pasport', $v($p->passport_no)], ['Passport Expiry', 'Tamat Pasport', $d($p->passport_expiry)],
            ['Permit No', 'No. Permit', $v($p->permit_no)], ['Permit Expiry', 'Tamat Permit', $d($p->permit_expiry)],
        ]],
    ];
    $old = fn (string $k) => old($k, $p->{$k});
    $oldDate = fn (string $k) => old($k, $p->{$k}?->toDateString());
    $sel = function (string $name, array $options, $current, bool $keyed = false) use ($fs) {
        $h = '<select name="'.$name.'"><option value="">—</option>';
        foreach ($options as $k => $o) {
            $val = $keyed ? $k : $o;
            $label = $keyed ? $o[0] : $o;
            $words = $keyed && isset($o[1]) ? ' x-text="$store.ui.lang===\'en\' ? '.e(json_encode($o[0])).' : '.e(json_encode($o[1])).'"' : '';
            $h .= '<option value="'.e($val).'"'.($current === $val ? ' selected' : '').$words.'>'.e($label).'</option>';
        }
        return $h.'</select>';
    };
@endphp

<section class="uj-card pf-card" data-card="personal" :data-editing="editPersonal ? '' : null">
    <div class="pf-sh"><h3>{!! $L('Identity and contact', 'Identiti dan perhubungan') !!}</h3>
        <span class="who" x-show="editPersonal" x-cloak>{!! $L('Editing', 'Sedang disunting') !!}</span>
        @if ($canEditPersonal ?? false)<button type="button" x-show="!editPersonal" @click="editPersonal = true" class="uj-btn-ghost pf-btn sm" data-edit-card="personal"><svg class="pf-ico" style="width:16px;height:16px;" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/></svg>{!! $L('Edit', 'Sunting') !!}</button>@endif
    </div>
    <div x-show="!editPersonal">
        @foreach ($sections as [$en, $ms, $rows])
            <div class="pf-sh" style="padding-bottom:0;"><h3 style="font-size:13px;">{!! $L($en, $ms) !!}</h3></div>
            <dl class="pf-rows c3" style="padding-top:6px;">
                @foreach ($rows as [$ren, $rms, $val])
                    <div class="pf-r"><dt>{!! $L($ren, $rms) !!}</dt>@php $isMissing = $val === '—' && in_array($ren, ['Birth Date', 'Gender', 'Marital Status', 'Phone', 'Address Line 1', 'Name', 'NRIC'], true); @endphp<dd class="{{ $isMissing ? 'mis' : '' }}">@if ($isMissing){!! $L('Not filled in', 'Belum diisi') !!}@else{{ $val }}@endif</dd></div>
                @endforeach
            </dl>
        @endforeach
    </div>
    @if ($canEditPersonal ?? false)
        <form x-show="editPersonal" x-cloak x-data="changedOnly()" data-restored="{{ $errors->any() ? 'true' : 'false' }}" data-errors="{{ $errors->any() ? json_encode(collect($errors->getMessages())->map(fn ($m) => $m[0])->all()) : '' }}" data-changed-only method="post" action="{{ route('employees.personal.update', $p) }}">
            @csrf
            <div class="pf-note edit"><svg class="pf-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/></svg><div><b>{!! $L('You are editing Identity and contact only.', 'Anda menyunting Identiti dan perhubungan sahaja.') !!}</b> {!! $L('Only the fields you change are saved. Job and pay details are not changed from this form.', 'Hanya medan yang anda ubah disimpan. Butiran kerja dan gaji tidak diubah dari borang ini.') !!}</div></div>
            @if ($errors->any() && session('form') === 'personal')<div class="pf-note" style="border-color:var(--red);color:var(--red);">{{ $errors->first() }}<span data-save-failed style="display:block;margin-top:3px;color:var(--ink);">{!! $L('Nothing was saved. Your changes are still here: fix the line above and save again.', 'Tiada yang disimpan. Perubahan anda masih di sini: betulkan baris di atas dan simpan semula.') !!}</span></div>@endif
            <div class="pf-ed">
                @if ($canRenameStaff ?? false)<div class="pf-f"><label>{!! $L('Display name', 'Nama paparan') !!}</label><input name="name" value="{{ $old('name') }}" maxlength="120" required /></div>@endif
                <div class="pf-f"><label>{!! $L('First Name', 'Nama Pertama') !!}</label><input name="first_name" value="{{ $old('first_name') }}" maxlength="120" /></div>
                <div class="pf-f"><label>{!! $L('Last Name', 'Nama Akhir') !!}</label><input name="last_name" value="{{ $old('last_name') }}" maxlength="120" /></div>
                <div class="pf-f"><label>{!! $L('Full Name per IC/Passport', 'Nama Penuh mengikut IC/Pasport') !!}</label><input name="full_name_ic" value="{{ $old('full_name_ic') }}" maxlength="200" /></div>
                <div class="pf-f"><label>{!! $L('Known Name', 'Nama Panggilan') !!}</label><input name="nickname" value="{{ $old('nickname') }}" maxlength="60" /></div>
                <div class="pf-f"><label>{!! $L('Religion', 'Agama') !!}</label>{!! $sel('religion', PersonalOptions::RELIGIONS, $old('religion')) !!}</div>
                <div class="pf-f"><label>{!! $L('Birth Date', 'Tarikh Lahir') !!}</label><input type="date" name="date_of_birth" value="{{ $oldDate('date_of_birth') }}" /></div>
                <div class="pf-f"><label>{!! $L('Gender', 'Jantina') !!}</label>{!! $sel('gender', $genderWord, $old('gender'), true) !!}</div>
                <div class="pf-f"><label>{!! $L('Marital Status', 'Status Perkahwinan') !!}</label>{!! $sel('marital_status', PersonalOptions::MARITAL, $old('marital_status'), true) !!}</div>
                <div class="pf-f"><label>{!! $L('Race', 'Bangsa') !!}</label>{!! $sel('race', PersonalOptions::RACES, $old('race')) !!}</div>
                <div class="pf-f"><label>{!! $L('Nationality', 'Kewarganegaraan') !!}</label>{!! $sel('nationality', PersonalOptions::NATIONALITIES, $old('nationality')) !!}</div>
                <div class="pf-f"><label>{!! $L('Blood Type', 'Jenis Darah') !!}</label>{!! $sel('blood_type', PersonalOptions::BLOOD_TYPES, $old('blood_type')) !!}</div>
            </div>

            <div class="pf-sh" style="padding-bottom:0;"><h3 style="font-size:13px;">{!! $L('Contact & Address', 'Hubungan & Alamat') !!}</h3></div>
            <div class="pf-ed">
                <div class="pf-f"><label>{!! $L('Phone', 'Telefon') !!}</label><input name="phone" value="{{ $old('phone') }}" maxlength="40" /></div>
                <div class="pf-f"><label>{!! $L('Personal Email', 'E-mel Peribadi') !!}</label><input type="email" name="personal_email" value="{{ $old('personal_email') }}" maxlength="190" /></div>
                <div class="pf-f full"><label>{!! $L('Address Line 1', 'Alamat Baris 1') !!}</label><input name="address" value="{{ $old('address') }}" maxlength="500" /></div>
                <div class="pf-f full"><label>{!! $L('Address Line 2', 'Alamat Baris 2') !!}</label><input name="address_2" value="{{ $old('address_2') }}" maxlength="255" /></div>
                <div class="pf-f"><label>{!! $L('City', 'Bandar') !!}</label><input name="city" value="{{ $old('city') }}" maxlength="100" /></div>
                <div class="pf-f"><label>{!! $L('State', 'Negeri') !!}</label><input name="state" value="{{ $old('state') }}" maxlength="100" /></div>
                <div class="pf-f"><label>{!! $L('Postcode', 'Poskod') !!}</label><input name="postcode" value="{{ $old('postcode') }}" maxlength="12" /></div>
                <div class="pf-f"><label>{!! $L('Country', 'Negara') !!}</label><input name="country" value="{{ $old('country') ?? 'Malaysia' }}" maxlength="80" /></div>
            </div>

            <div class="pf-sh" style="padding-bottom:0;"><h3 style="font-size:13px;">{!! $L('Emergency Contact', 'Hubungan Kecemasan') !!}</h3></div>
            <div class="pf-ed">
                <div class="pf-f"><label>{!! $L('Name', 'Nama') !!}</label><input name="emergency_contact_name" value="{{ $old('emergency_contact_name') }}" maxlength="160" /></div>
                <div class="pf-f"><label>{!! $L('Phone', 'Telefon') !!}</label><input name="emergency_contact_phone" value="{{ $old('emergency_contact_phone') }}" maxlength="40" /></div>
                <div class="pf-f"><label>{!! $L('Relationship', 'Hubungan') !!}</label><input name="emergency_contact_relationship" value="{{ $old('emergency_contact_relationship') }}" maxlength="60" /></div>
            </div>

            @if ($canEditIdentity ?? false)
                <div class="pf-sh" style="padding-bottom:0;"><h3 style="font-size:13px;">{!! $L('Identification', 'Pengenalan') !!}</h3></div>
                <div class="pf-ed">
                    <div class="pf-f"><label>{!! $L('NRIC', 'No. K/P') !!}</label><input name="nric" value="{{ $old('nric') }}" maxlength="20" /></div>
                    <div class="pf-f"><label>{!! $L('Passport No', 'No. Pasport') !!}</label><input name="passport_no" value="{{ $old('passport_no') }}" maxlength="40" /></div>
                    <div class="pf-f"><label>{!! $L('Passport Expiry', 'Tamat Pasport') !!}</label><input type="date" name="passport_expiry" value="{{ $oldDate('passport_expiry') }}" /></div>
                    <div class="pf-f"><label>{!! $L('Permit No', 'No. Permit') !!}</label><input name="permit_no" value="{{ $old('permit_no') }}" maxlength="60" /></div>
                    <div class="pf-f"><label>{!! $L('Permit Expiry', 'Tamat Permit') !!}</label><input type="date" name="permit_expiry" value="{{ $oldDate('permit_expiry') }}" /></div>
                </div>
            @endif

            @include('partials.profile.card-bar', ['close' => 'editPersonal = false'])
        </form>
    @endif
</section>
