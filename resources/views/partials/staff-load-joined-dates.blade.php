{{-- Bulk joined and confirmation date update (JoinedDateBulkUpdate): template download, upload, preview, confirm.
     Uses the .sl-drop / .sl-report styles from screens/staff-load. --}}
@php
    $jdPreview = session('joined_dates_preview');
    $jdRows = collect($jdPreview['rows'] ?? [])->sortBy(fn (array $r) => [['error' => 0, 'change' => 1, 'unchanged' => 2][$r['outcome']], $r['row']])->values();
    $jdCounts = $jdRows->countBy('outcome');
    $jdStamp = ['change' => ['success', 'Will change', 'Akan berubah'], 'unchanged' => ['', 'No change', 'Tiada perubahan'], 'error' => ['error', 'Error', 'Ralat']];
    // Month in words (5 Nov 2018 / 5 Ogs 2018) so a day and month swapped by Excel shows before confirming.
    $jdDate = fn (?string $d) => $d
        ? '<span x-text="$store.ui.lang===\'en\' ? '.e(json_encode(\Carbon\Carbon::parse($d)->format('j M Y'))).' : '.e(json_encode(\Carbon\Carbon::parse($d)->locale('ms')->translatedFormat('j M Y'))).'">'.e(\Carbon\Carbon::parse($d)->format('j M Y')).'</span>'
        : '—';
@endphp
<div class="uj-card" style="padding:20px;margin-bottom:16px;" x-data="{ file: null, busy: false }">
    <h3 class="uj-card-title" style="margin-bottom:4px;"><span x-text="$store.ui.lang==='en' ? 'Bulk update joined and confirmation dates' : 'Kemas kini tarikh menyertai dan pengesahan secara pukal'">Bulk update joined and confirmation dates</span></h3>
    <p style="font-size:12.5px;color:var(--muted);margin:0 0 14px;max-width:75ch;"><span x-text="$store.ui.lang==='en' ? 'Download the template. It lists every current staff member with their joined and confirmation dates today. Paste the new dates into the New joined date and New confirmation date columns as dd/mm/yyyy (or as Excel dates), leave a cell blank to keep its date, then upload it. A confirmation date only corrects the record: status and salary stay as they are, and staff on probation are confirmed through Progression > Confirmation. You see what will change before anything is saved.' : 'Muat turun templat. Ia menyenaraikan setiap staf semasa dengan tarikh menyertai dan tarikh pengesahan mereka sekarang. Tampal tarikh baharu dalam lajur New joined date dan New confirmation date sebagai dd/mm/yyyy (atau tarikh Excel), biarkan sel kosong untuk mengekalkan tarikh, kemudian muat naik. Tarikh pengesahan hanya membetulkan rekod: status dan gaji kekal, dan staf dalam percubaan disahkan melalui Kemajuan Kerjaya > Pengesahan. Anda melihat apa yang akan berubah sebelum apa-apa disimpan.'">Download the template, paste the new dates, upload it, check the preview, then confirm.</span></p>
    <p style="font-size:12.5px;color:var(--ink);margin:-6px 0 14px;"><span x-text="$store.ui.lang==='en' ? 'Day first: 05/11/2018 is 5 November 2018.' : 'Hari dahulu: 05/11/2018 ialah 5 November 2018.'">Day first: 05/11/2018 is 5 November 2018.</span></p>
    <form method="post" action="{{ route('employees.joined-dates.preview') }}" enctype="multipart/form-data" @submit="busy = true" style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
        @csrf
        <label class="sl-drop" :data-picked="file ? '' : null" style="flex:1;min-width:260px;padding:16px 18px;">
            <input type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required class="sr-only" @change="file = $event.target.files[0] || null" />
            <span style="font-size:13px;color:var(--ink);" x-text="file ? file.name : ($store.ui.lang==='en' ? 'Choose the filled-in template (.xlsx, up to 2 MB)' : 'Pilih templat yang telah diisi (.xlsx, sehingga 2 MB)')">Choose the filled-in template (.xlsx, up to 2 MB)</span>
        </label>
        <button type="submit" class="uj-btn-primary" style="height:40px;padding:0 20px;font-size:13.5px;" :disabled="! file || busy" :style="! file || busy ? { opacity: .5, cursor: 'not-allowed' } : {}"
                x-text="$store.ui.lang==='en' ? 'Preview' : 'Pratonton'">Preview</button>
        <a href="{{ route('employees.joined-dates.template') }}" style="font-size:12.5px;color:var(--red);text-decoration:none;"><span x-text="$store.ui.lang==='en' ? 'Download template' : 'Muat turun templat'">Download template</span></a>
    </form>

    @if ($jdRows->isNotEmpty())
        <section aria-labelledby="jd-preview-title" style="margin-top:18px;padding-top:16px;border-top:1px solid var(--hairline);">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
                <h4 id="jd-preview-title" style="font-size:14px;font-weight:600;color:var(--ink);margin:0 6px 0 0;" x-text="$store.ui.lang==='en' ? 'Preview' : 'Pratonton'">Preview</h4>
                @foreach (['change', 'unchanged', 'error'] as $o)
                    @if ($jdCounts->get($o))<span class="uj-stamp" data-tone="{{ $jdStamp[$o][0] }}"><span style="font-family:var(--font-mono);margin-right:4px;">{{ $jdCounts->get($o) }}</span><span x-text="$store.ui.lang==='en' ? @js(strtolower($jdStamp[$o][1])) : @js(strtolower($jdStamp[$o][2]))">{{ strtolower($jdStamp[$o][1]) }}</span></span>@endif
                @endforeach
            </div>
            <p style="font-size:12.5px;color:var(--muted);margin:0 0 10px;max-width:75ch;">
                @if ($jdCounts->get('change'))
                    <span x-text="$store.ui.lang==='en' ? @js('Confirm saves only the '.$jdCounts->get('change').' rows marked Will change. Rows with an error and rows with no change are not touched.') : @js('Sahkan hanya menyimpan '.$jdCounts->get('change').' baris bertanda Akan berubah. Baris dengan ralat dan baris tanpa perubahan tidak disentuh.')"></span>
                @else
                    <span x-text="$store.ui.lang==='en' ? 'Nothing to save: no row would change a date. Fix the rows with an error and upload again.' : 'Tiada apa untuk disimpan: tiada baris yang mengubah tarikh. Betulkan baris dengan ralat dan muat naik semula.'"></span>
                @endif
                <span x-text="$store.ui.lang==='en' ? 'Past payslips and leave balances are not recalculated.' : 'Slip gaji dan baki cuti yang lalu tidak dikira semula.'"></span>
            </p>
            <div style="max-height:420px;overflow:auto;border:1px solid var(--hairline);border-radius:10px;">
                <table class="sl-report">
                    <thead><tr>
                        <th style="width:56px;" x-text="$store.ui.lang==='en' ? 'Row' : 'Baris'">Row</th>
                        <th x-text="$store.ui.lang==='en' ? 'Staff ID' : 'ID Staf'">Staff ID</th>
                        <th x-text="$store.ui.lang==='en' ? 'Name' : 'Nama'">Name</th>
                        <th x-text="$store.ui.lang==='en' ? 'Joined: current' : 'Menyertai: semasa'">Joined: current</th>
                        <th x-text="$store.ui.lang==='en' ? 'Joined: new' : 'Menyertai: baharu'">Joined: new</th>
                        <th x-text="$store.ui.lang==='en' ? 'Confirmed: current' : 'Disahkan: semasa'">Confirmed: current</th>
                        <th x-text="$store.ui.lang==='en' ? 'Confirmed: new' : 'Disahkan: baharu'">Confirmed: new</th>
                        <th style="width:120px;" x-text="$store.ui.lang==='en' ? 'Result' : 'Keputusan'">Result</th>
                        <th x-text="$store.ui.lang==='en' ? 'Reason' : 'Sebab'">Reason</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($jdRows as $r)
                            <tr>
                                <td style="font-family:var(--font-mono);color:var(--muted);">{{ $r['row'] }}</td>
                                <td style="font-family:var(--font-mono);">{{ $r['staff_id'] !== '' ? $r['staff_id'] : '—' }}</td>
                                <td style="font-weight:500;">{{ $r['name'] !== '' ? $r['name'] : '—' }}</td>
                                <td style="white-space:nowrap;">{!! $jdDate($r['current']) !!}</td>
                                <td style="white-space:nowrap;font-weight:500;">{!! $jdDate($r['new']) !!}</td>
                                <td style="white-space:nowrap;">{!! $jdDate($r['current_confirmed'] ?? null) !!}</td>
                                <td style="white-space:nowrap;font-weight:500;">{!! $jdDate($r['new_confirmed'] ?? null) !!}</td>
                                <td><span class="uj-stamp" data-tone="{{ $jdStamp[$r['outcome']][0] }}" x-text="$store.ui.lang==='en' ? @js($jdStamp[$r['outcome']][1]) : @js($jdStamp[$r['outcome']][2])">{{ $jdStamp[$r['outcome']][1] }}</span></td>
                                <td style="color:{{ $r['outcome'] === 'error' ? 'var(--error)' : 'var(--muted)' }};">{{ $r['reason'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($jdCounts->get('change'))
                <form method="post" action="{{ route('employees.joined-dates.apply') }}" style="margin-top:12px;">
                    @csrf
                    <input type="hidden" name="token" value="{{ $jdPreview['token'] }}" />
                    <button type="submit" class="uj-btn-primary" style="height:40px;padding:0 20px;font-size:13.5px;"><span x-text="$store.ui.lang==='en' ? @js('Confirm and update '.$jdCounts->get('change').' staff') : @js('Sahkan dan kemas kini '.$jdCounts->get('change').' staf')">Confirm</span></button>
                </form>
            @endif
        </section>
    @endif
</div>
