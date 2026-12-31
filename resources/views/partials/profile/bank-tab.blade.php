{{-- Bank & Statutory: SalaryStructure read grid + edit modal posting to payroll.salary (back() returns here).
     Expects $p, $canEditSalaryStructure, $fs. --}}
@php
    use App\Support\StatutoryOptions;
    $L = fn ($en, $ms) => \App\Support\ProfileText::l($en, $ms);
    $s = $p->salaryStructure;
    $canEdit = $canEditSalaryStructure ?? false;
    $v = fn ($x) => filled($x) ? $x : '—';
    $yn = fn ($b) => $b ? $L('Yes', 'Ya') : $L('No', 'Tidak');
    $acct = $s?->bank_account_no;
    $acctShown = $acct ? ($canEdit ? $acct : '•••• '.substr($acct, -4)) : '—';
    $relief = $s?->child_relief_breakdown ?? [];
    // Worksy shows the rates under the category: Custom's own %, or the Additional on top of statutory.
    $epfExtra = fn ($x) => $s?->epf_additional_by === 'amount' ? 'RM '.number_format((float) $x, 2) : rtrim(rtrim(number_format((float) $x, 2), '0'), '.').'%';
    $epfRows = match (true) {
        $s?->epf_scheme === 'custom' => [['Employee %', 'Pekerja %', $epfExtra($s->epf_employee_rate_override)], ['Employer %', 'Majikan %', $epfExtra($s->epf_employer_rate_override)]],
        (float) $s?->epf_additional_employee > 0 || (float) $s?->epf_additional_employer > 0 => [['Additional Employee', 'Tambahan Pekerja', $epfExtra($s->epf_additional_employee)], ['Additional Employer', 'Tambahan Majikan', $epfExtra($s->epf_additional_employer)]],
        default => [],
    };
    // Payroll citizenship status (salary_structures.nationality): HR and directors only. Not the country in Personal.
    $payCitizen = ['citizen' => ['Citizen', 'Warganegara'], 'pr' => ['Permanent resident', 'Penduduk tetap'], 'foreign' => ['Foreign', 'Warga asing']];
    $payCitizenNow = $s?->nationality ?? 'citizen';
    $country = trim((string) $p->nationality);
    $countryIsMy = in_array(mb_strtolower($country), ['malaysia', 'malaysian', 'warganegara malaysia', 'my'], true);
    $citizenMismatch = $canEdit && $country !== '' && ($countryIsMy ? $payCitizenNow === 'foreign' : $payCitizenNow === 'citizen');
    $sections = [
        ['Bank', 'Bank', [
            ['Bank', 'Bank', $v($s?->bank_name)], ['Account No', 'No. Akaun', $acctShown], ['Account Holder', 'Pemegang Akaun', $v($s?->bank_holder_name ?: $p->name)],
        ]],
        ['Income Tax', 'Cukai Pendapatan', [
            ['Tax No', 'No. Cukai', $v($s?->tax_no)], ['Resident', 'Pemastautin', $s ? $yn($s->tax_resident) : '—'],
            ...($canEdit ? [['Citizenship status for payroll', 'Status warganegara untuk gaji', isset($payCitizen[$payCitizenNow]) ? $L(...$payCitizen[$payCitizenNow]) : $payCitizenNow]] : []),
            ['Employee Status', 'Status Pekerja', StatutoryOptions::EMPLOYEE_TAX_STATUS[$s?->employee_tax_status] ?? '—'],
            ['Tax Category', 'Kategori Cukai', StatutoryOptions::TAX_CATEGORIES[$s?->tax_category] ?? '—'],
            ['Spouse Working', 'Pasangan Bekerja', $s ? $yn($s->spouse_working) : '—'], ['Child Relief Units', 'Unit Pelepasan Anak', $v($s?->children_relief_count)],
            ['Disabled (self)', 'OKU (sendiri)', $s ? $yn($s->disabled_self) : '—'], ['Disabled (spouse)', 'OKU (pasangan)', $s ? $yn($s->disabled_spouse) : '—'],
        ]],
        ['EPF', 'KWSP', [['EPF No', 'No. KWSP', $v($s?->epf_no)], ['Scheme', 'Skim', StatutoryOptions::EPF_SCHEMES[$s?->epf_scheme] ?? '—'], ...$epfRows]],
        ['SOCSO / EIS', 'PERKESO / SIP', [
            ['SOCSO No', 'No. PERKESO', $v($s?->socso_no)], ['Category', 'Kategori', StatutoryOptions::SOCSO_CATEGORIES[$s?->socso_category] ?? '—'],
            ['SOCSO exempt', 'Dikecualikan PERKESO', $s ? $yn($s->socso_exempt) : '—'], ['HRD Corp exempt', 'Dikecualikan HRD Corp', $s ? $yn($s->hrdf_exempt) : '—'],
            ['SKBBK (Lindung 24 Jam)', 'SKBBK (Lindung 24 Jam)', $s ? $yn($s->skbbk_opt_in) : '—'],
        ]],
        ['Zakat', 'Zakat', [
            ['Zakat (monthly)', 'Zakat (bulanan)', $s ? 'RM '.number_format($s->zakat_monthly, 2) : '—'], ['Zakat authority', 'Pihak berkuasa zakat', StatutoryOptions::ZAKAT_AUTHORITIES[$s?->zakat_authority] ?? '—'],
        ]],
    ];
    $old = fn (string $k, $default = null) => old($k, $s?->{$k} ?? $default);
    $sel = function (string $name, array $options, $current, bool $keyed) use ($fs) {
        $h = '<select name="'.$name.'"><option value="">—</option>';
        $seen = false;
        foreach ($options as $k => $o) {
            $val = $keyed ? (string) $k : $o;
            $on = (string) $current === $val;
            $seen = $seen || $on;
            $h .= '<option value="'.e($val).'"'.($on ? ' selected' : '').'>'.e($o).'</option>';
        }
        if (! $seen && filled($current)) { // a value outside the list (free-text history) stays selectable
            $h .= '<option value="'.e((string) $current).'" selected>'.e((string) $current).'</option>';
        }
        return $h.'</select>';
    };
    $chk = fn (string $name, bool $on) => '<input type="hidden" name="'.$name.'" value="0" /><input type="checkbox" name="'.$name.'" value="1"'.(old($name, $on) ? ' checked' : '').' />';
    $chkRow = 'display:flex;align-items:center;gap:8px;font-size:12.5px;color:var(--body);font-weight:400;min-height:44px;margin:0;';
@endphp


@php
    $canSeeSalaryHere = $canSeeSalary ?? false;
    $lastSalaryChange = $canSeeSalaryHere ? ($progressions ?? collect())->first(fn ($r) => in_array('basic_salary', (array) $r->changed_fields, true) || in_array('salary', (array) $r->changed_fields, true)) : null;
    $payModeWord = \App\Support\ProfileText::word('pay_mode', $p->pay_mode ?? 'monthly');
    $statRows = collect($sections)->filter(fn ($sec) => $sec[0] !== 'Bank')->all();
    $bankRows = collect($sections)->firstWhere(0, 'Bank')[2] ?? [];
@endphp
<div class="pf-stack" data-pay-cards>
    <div class="pf-note" data-pay-visibility style="margin:0;"><svg class="pf-ico" viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
        <div><b>{!! $L('Who sees this group:', 'Siapa melihat kumpulan ini:') !!}</b> {!! $L('HR and directors, and the person themselves. The account number shows only its last 4 digits unless you can edit it. The payroll status of citizenship is for HR and directors only. Managers and other staff do not see this group.', 'HR dan pengarah, serta orang itu sendiri. Nombor akaun hanya menunjukkan 4 digit terakhir kecuali anda boleh menyuntingnya. Status kewarganegaraan gaji hanya untuk HR dan pengarah. Pengurus dan staf lain tidak melihat kumpulan ini.') !!}</div></div>
@if ($citizenMismatch)
    <div data-citizen-mismatch role="note" class="pf-strip">
        {!! $L('The country in Personal ('.$country.') and the citizenship status for payroll ('.($payCitizen[$payCitizenNow][0] ?? $payCitizenNow).') may not agree. They are two separate facts: please check both.', 'Negara di Peribadi ('.$country.') dan status warganegara untuk gaji ('.($payCitizen[$payCitizenNow][1] ?? $payCitizenNow).') mungkin tidak sepadan. Ia dua fakta berasingan: sila semak kedua-duanya.') !!}
    </div>
@endif
    @if (! $s && ! $canEdit)
        <p style="font-size:12.5px;color:var(--muted);margin:0;">{!! $L('No salary structure set yet.', 'Struktur gaji belum ditetapkan.') !!}</p>
    @endif
    <div class="pf-g2">
        @if ($canSeeSalaryHere)
        <section class="uj-card pf-card" data-card="salary" :data-editing="editSalary ? '' : null">
            <div class="pf-sh"><h3>{!! $L('Salary', 'Gaji') !!}</h3><button type="button" x-show="!editSalary" @click="editSalary = true" class="uj-btn-ghost pf-btn sm" data-edit-card="salary"><svg class="pf-ico" style="width:16px;height:16px;" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/></svg>{!! $L('Edit', 'Sunting') !!}</button></div>
            <div x-show="!editSalary"><dl class="pf-rows">
                <div class="pf-r"><dt>{!! $L('Basic salary', 'Gaji pokok') !!}</dt><dd>{{ $p->salary === null ? '—' : 'RM '.number_format((float) $p->salary, 2) }}</dd></div>
                <div class="pf-r"><dt>{!! $L('Pay mode', 'Mod bayaran') !!}</dt><dd>{!! $payModeWord !!}</dd></div>
                <div class="pf-r"><dt>{!! $L('Last changed', 'Diubah terakhir') !!}</dt><dd>@if ($lastSalaryChange){!! \App\Support\ProfileText::date($lastSalaryChange->effective_on) !!}@else—@endif</dd></div>
            </dl></div>
            @if ($canEditEmployment ?? false)
            <form x-show="editSalary" x-cloak x-data="changedOnly()" data-restored="{{ $errors->any() ? 'true' : 'false' }}" data-errors="{{ $errors->any() ? json_encode(collect($errors->getMessages())->map(fn ($m) => $m[0])->all()) : '' }}" data-changed-only method="post" action="{{ route('employees.employment.update', $p) }}">
                @csrf
                <div class="pf-ed" style="grid-template-columns:repeat(2,minmax(0,1fr));">
                    <div class="pf-f"><label>{!! $L('Effective date', 'Tarikh berkuat kuasa') !!} *</label><input type="date" name="effective_on" data-always value="{{ old('effective_on', now()->toDateString()) }}" required /></div>
                    <div class="pf-f"><label>{!! $L('Basic salary (RM)', 'Gaji pokok (RM)') !!}</label><input type="number" name="salary" value="{{ old('salary', $p->salary) }}" min="0" step="0.01" /></div>
                    <div class="pf-f"><label>{!! $L('Pay mode', 'Mod bayaran') !!}</label><select name="pay_mode">@foreach (['monthly' => ['Monthly rate', 'Kadar bulanan'], 'daily' => ['Daily rate', 'Kadar harian'], 'hourly' => ['Hourly rate', 'Kadar jam']] as $k => [$en2, $ms2])<option value="{{ $k }}" @selected(($p->pay_mode ?? 'monthly') === $k)>{{ $en2 }}</option>@endforeach</select></div>
                </div>
                @include('partials.profile.card-bar', ['close' => 'editSalary = false'])
            </form>
            @endif
        </section>
        @endif
        <section class="uj-card pf-card" data-card="bank" :data-editing="editBank ? '' : null">
            <div class="pf-sh"><h3>{!! $L('Bank', 'Bank') !!}</h3><button type="button" x-show="!editBank" @click="editBank = true" class="uj-btn-ghost pf-btn sm" data-edit-card="bank"><svg class="pf-ico" style="width:16px;height:16px;" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/></svg>{!! $L($s ? 'Edit' : 'Set up', $s ? 'Sunting' : 'Tetapkan') !!}</button></div>
            <div x-show="!editBank"><dl class="pf-rows">
                @foreach ($bankRows as [$ren, $rms, $val])
                    @php $isMissing = $val === '—' && in_array($ren, ['Bank', 'Account No'], true); @endphp
                    <div class="pf-r"><dt>{!! $L($ren, $rms) !!}</dt><dd class="{{ $isMissing ? 'mis' : '' }}">@if ($isMissing){!! $L('Not filled in', 'Belum diisi') !!}@else{{ $val }}@endif</dd></div>
                @endforeach
            </dl></div>
            @if ($canEdit)
            <form x-show="editBank" x-cloak x-data="changedOnly()" data-restored="{{ $errors->any() ? 'true' : 'false' }}" data-errors="{{ $errors->any() ? json_encode(collect($errors->getMessages())->map(fn ($m) => $m[0])->all()) : '' }}" data-changed-only method="post" action="{{ route('payroll.salary') }}">
                @csrf
                <input type="hidden" name="employee_id" value="{{ $p->id }}" />
            @if ($errors->any() && session('form') === 'bank')<div class="pf-note" style="border-color:var(--red);color:var(--red);">{{ $errors->first() }}<span data-save-failed style="display:block;margin-top:3px;color:var(--ink);">{!! $L('Nothing was saved. Your changes are still here: fix the line above and save again.', 'Tiada yang disimpan. Perubahan anda masih di sini: betulkan baris di atas dan simpan semula.') !!}</span></div>@endif
                <div class="pf-ed" style="grid-template-columns:repeat(2,minmax(0,1fr));">
                <div class="pf-f"><label>{!! $L('Effective from', 'Berkuat kuasa dari') !!}</label><input name="effective_from" type="date" value="{{ old('effective_from', $s?->effective_from?->toDateString() ?? now()->toDateString()) }}" /></div>
                </div>
            <div class="pf-ed">
                <div class="pf-f"><label>{!! $L('Bank', 'Bank') !!}</label>{!! $sel('bank_name', StatutoryOptions::BANKS, StatutoryOptions::bankFor($old('bank_name')) ?? $old('bank_name'), false) !!}</div>
                <div class="pf-f"><label>{!! $L('Account No', 'No. Akaun') !!}</label><input name="bank_account_no" value="{{ $old('bank_account_no') }}" maxlength="40" /></div>
                <div x-data="{ custom: {{ $old('bank_holder_name') ? 'true' : 'false' }} }" style="grid-column:1/-1;">
                    <label style="{{ $chkRow }}margin-bottom:6px;"><input type="checkbox" x-model="custom" /> {!! $L('Account holder name differs from employee name', 'Nama pemegang akaun berbeza daripada nama pekerja') !!}</label>
                    <input name="bank_holder_name" x-show="custom" :disabled="!custom" value="{{ $old('bank_holder_name') }}" maxlength="160" placeholder="{{ $p->name }}" />
                </div>
            </div>
                @include('partials.profile.card-bar', ['close' => 'editBank = false'])
            </form>
            @endif
        </section>
    </div>
    <section class="uj-card pf-card" data-card="statutory" :data-editing="editStat ? '' : null">
        <div class="pf-sh"><h3>{!! $L('Tax, EPF and SOCSO', 'Cukai, KWSP & PERKESO') !!}</h3><button type="button" x-show="!editStat" @click="editStat = true" class="uj-btn-ghost pf-btn sm" data-edit-card="statutory"><svg class="pf-ico" style="width:16px;height:16px;" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/></svg>{!! $L('Edit', 'Sunting') !!}</button></div>
        <div x-show="!editStat">
            @foreach ($statRows as [$en, $ms, $rows])
                <div class="pf-sh" style="padding-bottom:0;"><h3 style="font-size:13px;">{!! $L($en, $ms) !!}</h3></div>
                <dl class="pf-rows c4" style="padding-top:6px;">
                    @foreach ($rows as [$ren, $rms, $val])
                        @php $isMissing = $val === '—' && in_array($ren, ['EPF No', 'SOCSO No'], true) && ! ($s?->socso_exempt && $ren === 'SOCSO No'); @endphp
                        <div class="pf-r"><dt>{!! $L($ren, $rms) !!}</dt><dd class="{{ $isMissing ? 'mis' : '' }}">@if ($isMissing){!! $L('Not filled in', 'Belum diisi') !!}@else{{ $val }}@endif</dd></div>
                    @endforeach
                </dl>
            @endforeach
            @if ($relief)
                <div style="padding:0 20px 14px;font-size:12px;color:var(--body);">
                    @foreach (StatutoryOptions::CHILD_RELIEF_CATEGORIES as $key => [$cen, $cms])
                        <div>{!! $L($cen, $cms) !!}: {{ $relief[$key]['100'] ?? 0 }} × 100%, {{ $relief[$key]['50'] ?? 0 }} × 50%</div>
                    @endforeach
                </div>
            @endif
        </div>
        @if ($canEdit)
        <form x-show="editStat" x-cloak x-data="changedOnly()" data-restored="{{ $errors->any() ? 'true' : 'false' }}" data-errors="{{ $errors->any() ? json_encode(collect($errors->getMessages())->map(fn ($m) => $m[0])->all()) : '' }}" data-changed-only method="post" action="{{ route('payroll.salary') }}">
            @csrf
            <input type="hidden" name="employee_id" value="{{ $p->id }}" />
            @if ($errors->any() && session('form') === 'bank')<div class="pf-note" style="border-color:var(--red);color:var(--red);">{{ $errors->first() }}<span data-save-failed style="display:block;margin-top:3px;color:var(--ink);">{!! $L('Nothing was saved. Your changes are still here: fix the line above and save again.', 'Tiada yang disimpan. Perubahan anda masih di sini: betulkan baris di atas dan simpan semula.') !!}</span></div>@endif
            <div class="pf-ed">
                <div class="pf-f"><label>{!! $L('Effective from', 'Berkuat kuasa dari') !!}</label><input name="effective_from" type="date" value="{{ old('effective_from', $s?->effective_from?->toDateString() ?? now()->toDateString()) }}" /></div>
            </div>
            <div class="pf-ed">
                <div class="pf-f"><label>{!! $L('Tax No', 'No. Cukai') !!}</label><input name="tax_no" value="{{ $old('tax_no') }}" maxlength="40" /></div>
                <div class="pf-f"><label>{!! $L('Resident', 'Pemastautin') !!}</label>{!! $sel('tax_resident', ['1' => 'Yes', '0' => 'No'], old('tax_resident', $s ? ($s->tax_resident ? '1' : '0') : '1'), true) !!}</div>
                <div class="pf-f"><label>{!! $L('Employee Status', 'Status Pekerja') !!}</label>{!! $sel('employee_tax_status', StatutoryOptions::EMPLOYEE_TAX_STATUS, $old('employee_tax_status'), true) !!}</div>
                <div class="pf-f"><label>{!! $L('Tax Category', 'Kategori Cukai') !!}</label>{!! $sel('tax_category', StatutoryOptions::TAX_CATEGORIES, $old('tax_category'), true) !!}</div>
                <div class="pf-f"><label>{!! $L('Child relief units (PCB)', 'Unit pelepasan anak (PCB)') !!}</label><input name="children_relief_count" type="number" min="0" max="20" value="{{ $old('children_relief_count', 0) }}" /></div>
                <label style="{{ $chkRow }}">{!! $chk('spouse_working', (bool) $s?->spouse_working) !!} {!! $L('Spouse working', 'Pasangan bekerja') !!}</label>
                <label style="{{ $chkRow }}">{!! $chk('disabled_self', (bool) $s?->disabled_self) !!} {!! $L('Disabled (self)', 'OKU (sendiri)') !!}</label>
                <label style="{{ $chkRow }}">{!! $chk('disabled_spouse', (bool) $s?->disabled_spouse) !!} {!! $L('Disabled (spouse)', 'OKU (pasangan)') !!}</label>
            </div>
            <div class="pf-f full" style="font-size:12px;color:var(--muted);padding:0 20px;">{!! $L('Dependent children by LHDN category (count at 100% and at 50% shared relief). Reference only; PCB uses the relief units above.', 'Anak tanggungan mengikut kategori LHDN (bilangan pada 100% dan 50%). Rujukan sahaja; PCB menggunakan unit pelepasan di atas.') !!}</div>
            <div class="pf-f" style="display:grid;grid-template-columns:1fr 90px 90px;gap:8px 12px;align-items:center;font-size:12.5px;padding:8px 20px 16px;">
                <div></div><div style="font-size:11px;font-weight:600;color:var(--muted);">100%</div><div style="font-size:11px;font-weight:600;color:var(--muted);">50%</div>
                @foreach (StatutoryOptions::CHILD_RELIEF_CATEGORIES as $key => [$cen, $cms])
                    <div>{!! $L($cen, $cms) !!}</div>
                    <input type="number" min="0" max="20" name="child_relief[{{ $key }}][100]" value="{{ old("child_relief.$key.100", $relief[$key]['100'] ?? 0) }}" />
                    <input type="number" min="0" max="20" name="child_relief[{{ $key }}][50]" value="{{ old("child_relief.$key.50", $relief[$key]['50'] ?? 0) }}" />
                @endforeach
            </div>
            <div class="pf-sh" style="padding-bottom:0;"><h3 style="font-size:13px;">EPF · SOCSO / EIS</h3></div>
            <div class="pf-ed">
                <div class="pf-f"><label>{!! $L('EPF No', 'No. KWSP') !!}</label><input name="epf_no" value="{{ $old('epf_no') }}" maxlength="40" /></div>
                {{-- Worksy's EPF Category block: Custom swaps in its own rates, anything but Exempt can add extra on top. --}}
                <div x-data="{ scheme: @js((string) $old('epf_scheme')), by: @js($old('epf_additional_by') ?? 'percentage') }" style="grid-column:1/-1;display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px 16px;">
                    <div class="pf-f"><label>{!! $L('EPF Scheme', 'Skim KWSP') !!}</label>
                        <select name="epf_scheme" x-model="scheme"><option value="">—</option>@foreach (StatutoryOptions::EPF_SCHEMES as $k => $o)<option value="{{ $k }}">{{ $o }}</option>@endforeach</select>
                    </div>
                    <template x-if="scheme === 'custom'">
                        <div style="display:contents;">
                            <div class="pf-f"><label>{!! $L('Employee %', 'Pekerja %') !!}</label><input name="epf_employee_rate_override" type="number" step="0.01" min="0" max="100" value="{{ $old('epf_employee_rate_override') }}" required /></div>
                            <div class="pf-f"><label>{!! $L('Employer %', 'Majikan %') !!}</label><input name="epf_employer_rate_override" type="number" step="0.01" min="0" max="100" value="{{ $old('epf_employer_rate_override') }}" required /></div>
                        </div>
                    </template>
                    <template x-if="scheme !== 'custom' && scheme !== 'exempt'">
                        <div style="display:contents;">
                            <div class="pf-f"><label>{!! $L('Additional By', 'Tambahan Mengikut') !!}</label>
                                <select name="epf_additional_by" x-model="by">@foreach (StatutoryOptions::EPF_ADDITIONAL_BY as $k => $o)<option value="{{ $k }}">{{ $o }}</option>@endforeach</select>
                            </div>
                            <div class="pf-f"><label>{!! $L('Additional Employee', 'Tambahan Pekerja') !!} <span x-text="by === 'amount' ? '(RM)' : '(%)'"></span></label><input name="epf_additional_employee" type="number" step="0.01" min="0" value="{{ $old('epf_additional_employee') }}" /></div>
                            <div class="pf-f"><label>{!! $L('Additional Employer', 'Tambahan Majikan') !!} <span x-text="by === 'amount' ? '(RM)' : '(%)'"></span></label><input name="epf_additional_employer" type="number" step="0.01" min="0" value="{{ $old('epf_additional_employer') }}" /></div>
                        </div>
                    </template>
                </div>
                <div class="pf-f"><label>{!! $L('SOCSO No', 'No. PERKESO') !!}</label><input name="socso_no" value="{{ $old('socso_no') }}" maxlength="40" /></div>
                <div class="pf-f"><label>{!! $L('SOCSO Category', 'Kategori PERKESO') !!}</label>{!! $sel('socso_category', StatutoryOptions::SOCSO_CATEGORIES, $old('socso_category'), true) !!}</div>
                <div class="pf-f"><label>{!! $L('Citizenship status for payroll', 'Status warganegara untuk gaji') !!}</label>{!! $sel('nationality', ['citizen' => 'Citizen', 'pr' => 'Permanent resident', 'foreign' => 'Foreign'], $old('nationality', 'citizen'), true) !!}<p style="font-size:11px;color:var(--muted);margin:4px 0 0;">{!! $L('Used by payroll. Not the country in Personal.', 'Digunakan oleh gaji. Bukan negara di Peribadi.') !!}</p></div>
                <label style="{{ $chkRow }}">{!! $chk('socso_exempt', (bool) $s?->socso_exempt) !!} {!! $L('SOCSO exempt (no PERKESO number required)', 'Dikecualikan PERKESO (no. PERKESO tidak diperlukan)') !!}</label>
                <label style="{{ $chkRow }}">{!! $chk('hrdf_exempt', (bool) $s?->hrdf_exempt) !!} {!! $L('HRD Corp levy exempt', 'Dikecualikan levi HRD Corp') !!}</label>
                <label style="{{ $chkRow }}">{!! $chk('skbbk_opt_in', (bool) $s?->skbbk_opt_in) !!} {!! $L('SKBBK (Lindung 24 Jam, employee-paid)', 'SKBBK (Lindung 24 Jam, dibayar pekerja)') !!}</label>
            </div>
            <div class="pf-sh" style="padding-bottom:0;"><h3 style="font-size:13px;">Zakat</h3></div>
            <div class="pf-ed">
                <div class="pf-f"><label>{!! $L('Zakat (RM / month)', 'Zakat (RM / bulan)') !!}</label><input name="zakat_monthly" type="number" step="0.01" min="0" value="{{ $old('zakat_monthly', 0) }}" /></div>
                <div class="pf-f"><label>{!! $L('Zakat authority', 'Pihak berkuasa zakat') !!}</label>{!! $sel('zakat_authority', StatutoryOptions::ZAKAT_AUTHORITIES, $old('zakat_authority'), true) !!}</div>
            </div>
            @include('partials.profile.card-bar', ['close' => 'editStat = false'])
        </form>
        @endif
    </section>
</div>
