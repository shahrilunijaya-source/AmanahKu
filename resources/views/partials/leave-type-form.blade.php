{{-- Shared add/edit form for a leave type. Expects $type (or null), $allLeaveTypes
     (for the "deducts from" picker), $action, $submitLabel. --}}
@php
    $lt = $type ?? null;
    $lbl = 'display:block;font-size:12px;font-weight:500;color:var(--ink);margin-bottom:5px;';
    $inp = 'width:100%;height:38px;padding:0 12px;border:1px solid var(--hairline);border-radius:8px;font-size:13px;outline:none;';
@endphp
<form method="post" action="{{ $action }}" style="display:flex;flex-direction:column;gap:12px;">
    @csrf
    <div style="display:flex;gap:12px;flex-wrap:wrap;">
        <div style="flex:2;min-width:180px;">
            <label style="{{ $lbl }}"><span x-text="$store.ui.lang==='en' ? 'Name *' : 'Nama *'">Name *</span></label>
            <input name="name" required maxlength="80" value="{{ old('name', $lt->name ?? '') }}" placeholder="Annual" style="{{ $inp }}" />
        </div>
        <div style="width:200px;">
            <label style="{{ $lbl }}"><span x-text="$store.ui.lang==='en' ? 'Flat days / year' : 'Hari tetap / tahun'">Flat days / year</span></label>
            <input type="number" step="0.5" min="0" max="9999" name="entitlement" value="{{ old('entitlement', $lt->entitlement ?? 0) + 0 }}" style="{{ $inp }}font-family:var(--font-mono);" />
            {{-- The service rules below take over from 2027; this figure still decides 2026 and any year no rule fits. --}}
            <span style="display:block;font-size:11px;color:var(--muted);margin-top:4px;line-height:1.35;"
                  x-text="$store.ui.lang==='en' ? 'Used up to 2026, and from 2027 when no service rule below fits.' : 'Diguna hingga 2026, dan dari 2027 jika tiada peraturan perkhidmatan di bawah yang sesuai.'">Used up to 2026, and from 2027 when no service rule below fits.</span>
        </div>
        <div style="width:120px;">
            <label style="{{ $lbl }}"><span x-text="$store.ui.lang==='en' ? 'Notice days' : 'Hari notis'">Notice days</span></label>
            <input type="number" min="0" max="365" name="min_notice_days" value="{{ old('min_notice_days', $lt->min_notice_days ?? 0) }}" style="{{ $inp }}font-family:var(--font-mono);" />
        </div>
    </div>
    <div style="display:flex;gap:12px;flex-wrap:wrap;">
        <div style="width:150px;">
            <label style="{{ $lbl }}"><span x-text="$store.ui.lang==='en' ? 'Monthly accrual' : 'Terakru bulanan'">Monthly accrual</span></label>
            <input type="number" step="0.01" min="0" max="31" name="monthly_accrual_days" value="{{ old('monthly_accrual_days', $lt->monthly_accrual_days ?? 0) + 0 }}" style="{{ $inp }}font-family:var(--font-mono);" />
        </div>
        <div style="width:150px;">
            <label style="{{ $lbl }}"><span x-text="$store.ui.lang==='en' ? 'Max carry forward' : 'Maks bawa hadapan'">Max carry forward</span></label>
            <input type="number" step="0.5" min="0" max="9999" name="max_carry_forward" value="{{ old('max_carry_forward', $lt->max_carry_forward ?? '') }}" placeholder="—" style="{{ $inp }}font-family:var(--font-mono);" />
        </div>
        <div style="flex:1;min-width:180px;">
            <label style="{{ $lbl }}"><span x-text="$store.ui.lang==='en' ? 'Deducts from (optional)' : 'Tolak daripada (pilihan)'">Deducts from (optional)</span></label>
            <select name="deducts_from_leave_type_id" style="{{ $inp }}background:#fff;">
                <option value=""><span>— none —</span></option>
                @foreach ($allLeaveTypes as $o)
                    @if (! $lt || $o->id !== $lt->id)
                        <option value="{{ $o->id }}" @selected(old('deducts_from_leave_type_id', $lt->deducts_from_leave_type_id ?? null) == $o->id)>{{ $o->name }}</option>
                    @endif
                @endforeach
            </select>
        </div>
    </div>
    {{-- The rollover runs every 1 January: say plainly what an empty cap does. --}}
    <p style="font-size:12px;color:var(--muted);margin:-4px 0 0;line-height:1.45;">
        <span x-text="$store.ui.lang==='en'
            ? 'Max carry forward: on 1 January, unused days up to this number move into the new year and the rest expire. Empty means nothing carries: every unused day expires.'
            : 'Maks bawa hadapan: pada 1 Januari, hari yang tidak digunakan sehingga jumlah ini dibawa ke tahun baharu dan bakinya luput. Kosong bermakna tiada yang dibawa: semua hari yang tidak digunakan luput.'">Max carry forward: on 1 January, unused days up to this number move into the new year and the rest expire. Empty means nothing carries: every unused day expires.</span>
        @if ($lt && ! $lt->is_hr_granted_only && ! $lt->is_unpaid && ! $lt->deducts_from_leave_type_id && $lt->max_carry_forward === null)
            <b style="color:var(--error);" x-text="$store.ui.lang==='en' ? 'Not set: nothing carries at the next rollover.' : 'Belum ditetapkan: tiada yang dibawa pada pertukaran tahun akan datang.'">Not set: nothing carries at the next rollover.</b>
        @endif
    </p>
    {{-- Days by length of service. Blank keeps the flat "Days / year" above. A tier reached
         at any time in a year counts for that whole year (see App\Services\LeaveLedger). --}}
    @php
        $tierRows = collect(old('service_tiers', $lt?->serviceTiers() ?? []))->values();
        $tierRows = $tierRows->concat(array_fill(0, max(0, 4 - $tierRows->count()), ['years' => '', 'days' => '']));
    @endphp
    <fieldset style="border:1px solid var(--hairline);border-radius:8px;padding:10px 12px 12px;margin:0;">
        <legend style="font-size:12px;font-weight:500;color:var(--ink);padding:0 4px;">
            <span x-text="$store.ui.lang==='en' ? 'Days by years of service, from 2027 (optional)' : 'Hari mengikut tahun perkhidmatan, dari 2027 (pilihan)'">Days by years of service, from 2027 (optional)</span>
        </legend>
        <p style="font-size:12px;color:var(--muted);margin:0 0 8px;line-height:1.45;"
           x-text="$store.ui.lang==='en' ? 'From this many completed years of service, the person gets this many days a year. Start at 0. Service comes from the joined date; reaching a tier during the year counts for that whole year. Applies from 2027.' : 'Dari bilangan tahun perkhidmatan ini, pekerja mendapat bilangan hari ini setahun. Mula dengan 0. Perkhidmatan dikira dari tarikh mula bekerja; mencapai tahap dalam tahun itu dikira untuk sepanjang tahun. Berkuat kuasa dari 2027.'"></p>
        <p style="font-size:12px;color:var(--ink);margin:0 0 8px;line-height:1.45;"
           x-text="$store.ui.lang==='en' ? 'Someone who joins during the year is not prorated: type their own total on the Balances tab.' : 'Pekerja yang mula bekerja pada pertengahan tahun tidak dikira secara pro rata: taip jumlah mereka sendiri di tab Baki.'">Someone who joins during the year is not prorated: type their own total on the Balances tab.</p>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:8px;">
            @foreach ($tierRows as $i => $tier)
                <div style="display:flex;gap:6px;align-items:center;">
                    <input type="number" min="0" max="60" step="1" name="service_tiers[{{ $i }}][years]" value="{{ $tier['years'] ?? '' }}"
                           aria-label="Years of service" placeholder="{{ $i === 0 ? '0' : '—' }}" style="{{ $inp }}width:64px;font-family:var(--font-mono);" />
                    <span style="font-size:12px;color:var(--muted);white-space:nowrap;" x-text="$store.ui.lang==='en' ? 'yrs →' : 'thn →'">yrs →</span>
                    <input type="number" min="0" max="366" step="0.5" name="service_tiers[{{ $i }}][days]" value="{{ isset($tier['days']) && $tier['days'] !== '' ? $tier['days'] + 0 : '' }}"
                           aria-label="Days a year" placeholder="—" style="{{ $inp }}width:70px;font-family:var(--font-mono);" />
                    <span style="font-size:12px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'days' : 'hari'">days</span>
                </div>
            @endforeach
        </div>
        @error('service_tiers')<div style="font-size:12px;color:var(--error);margin-top:6px;">{{ $message }}</div>@enderror
        @foreach ($errors->get('service_tiers.*') as $messages)
            <div style="font-size:12px;color:var(--error);margin-top:6px;">{{ $messages[0] }}</div>
        @endforeach
    </fieldset>
    <div style="display:flex;gap:20px;flex-wrap:wrap;">
        <label style="display:flex;gap:8px;align-items:center;font-size:13px;color:var(--body);cursor:pointer;">
            <input type="checkbox" name="requires_attachment" value="1" @checked(old('requires_attachment', $lt->requires_attachment ?? false)) />
            <span x-text="$store.ui.lang==='en' ? 'Requires attachment (MC / proof)' : 'Perlu lampiran (MC / bukti)'">Requires attachment</span>
        </label>
        <label style="display:flex;gap:8px;align-items:center;font-size:13px;color:var(--body);cursor:pointer;">
            <input type="checkbox" name="is_unplanned" value="1" @checked(old('is_unplanned', $lt->is_unplanned ?? false)) />
            <span x-text="$store.ui.lang==='en' ? 'Unplanned (emergency-style)' : 'Tidak dirancang (kecemasan)'">Unplanned</span>
        </label>
        <label style="display:flex;gap:8px;align-items:center;font-size:13px;color:var(--body);cursor:pointer;">
            <input type="checkbox" name="is_hr_granted_only" value="1" @checked(old('is_hr_granted_only', $lt->is_hr_granted_only ?? false)) />
            <span x-text="$store.ui.lang==='en' ? 'Quota granted by HR (no yearly entitlement)' : 'Kuota diberi HR (tiada kelayakan tahunan)'">Quota granted by HR</span>
        </label>
        <label style="display:flex;gap:8px;align-items:center;font-size:13px;color:var(--body);cursor:pointer;">
            <input type="checkbox" name="counts_calendar_days" value="1" @checked(old('counts_calendar_days', $lt->counts_calendar_days ?? false)) />
            <span x-text="$store.ui.lang==='en' ? 'Count every calendar day (weekends and holidays too)' : 'Kira setiap hari kalendar (termasuk hujung minggu dan cuti umum)'">Count every calendar day</span>
        </label>
    </div>
    <div><button type="submit" class="uj-btn-primary" style="height:38px;padding:0 16px;font-size:13px;">{{ $submitLabel }}</button></div>
</form>
