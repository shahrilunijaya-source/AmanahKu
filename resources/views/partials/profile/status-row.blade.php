{{-- Job record > Status, with "Change status" for HR and management. The modal posts to the same route as the old header modal
     (employees.update): name and status only, every other field is absent and so left as it is. Expects $p, $stOpts, $stColor, $fs, $canEditEmployment. --}}
<div data-status-row style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;font-size:13px;">
    <span style="font-size:11px;color:var(--muted);"><span x-text="$store.ui.lang==='en' ? 'Status' : 'Status'">Status</span></span>
    <span style="font-weight:600;color:{{ $stColor }};">{{ $stOpts[$p->status] ?? ucfirst($p->status) }}</span>
    @if ($canEditEmployment ?? false)
        <button type="button" @click="editStatus = true" class="uj-btn-ghost" style="height:30px;padding:0 12px;font-size:12px;"><span x-text="$store.ui.lang==='en' ? 'Change status' : 'Ubah status'">Change status</span></button>
    @endif
</div>
@if ($canEditEmployment ?? false)
    <template x-teleport="body">
    <div x-show="editStatus" x-cloak @click.self="editStatus = false" @keydown.escape.window="editStatus = false"
         style="position:fixed;inset:0;z-index:120;display:flex;padding:40px 16px;background:rgba(18,18,30,.42);overflow-y:auto;">
        <form method="post" action="{{ route('employees.update', $p) }}" class="uj-card" style="width:100%;max-width:440px;margin:auto;padding:20px;display:flex;flex-direction:column;gap:12px;">
            @csrf
            <input type="hidden" name="name" value="{{ $p->name }}" />
            <div style="font-size:13px;font-weight:600;color:var(--ink);"><span x-text="$store.ui.lang==='en' ? 'Change status' : 'Ubah status'">Change status</span> · {{ $p->name }}</div>
            @if ($errors->has('status'))<div style="background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12px;border-radius:8px;padding:8px 11px;">{{ $errors->first('status') }}</div>@endif
            @if ($p->status === 'resigned')
                <input type="hidden" name="status" value="resigned" />
                <p style="font-size:12.5px;color:var(--ink);margin:0;"><span x-text="$store.ui.lang==='en' ? 'Resigned' : 'Berhenti'">Resigned</span></p>
                <p style="font-size:11.5px;color:var(--muted);margin:0;"><span x-text="$store.ui.lang==='en' ? 'To bring them back, use' : 'Untuk mengambil semula, guna'">To bring them back, use</span> <a href="{{ route('app.screen', 'progression') }}?emp={{ $p->id }}&action=rehire" style="color:var(--red);" x-text="$store.ui.lang==='en' ? 'Progression > Rehire' : 'Kemajuan Kerjaya > Ambil Semula'">Progression &gt; Rehire</a>.</p>
            @else
                <div x-data="{ st: @js($p->status) }">
                    <select name="status" x-model="st" aria-label="Status" style="{{ $fs }}">@foreach (array_diff_key($stOpts, ['resigned' => 1]) as $v => $l)<option value="{{ $v }}" @selected($p->status === $v)>{{ $l }}</option>@endforeach</select>
                    @if ($p->status !== 'probation' && $p->confirmed_at)<p x-show="st === 'probation'" x-cloak data-undo-note style="font-size:11.5px;line-height:1.45;color:var(--amber-ink);background:var(--amber-tint);border:1px solid var(--amber-line);border-radius:8px;padding:8px 10px;margin:8px 0 0;"><span x-text="$store.ui.lang==='en' ? {{ json_encode('Saving as Probation removes the confirmation date '.$p->confirmed_at->format('d/m/Y').'. The Timeline keeps the record, shown as taken back.') }} : {{ json_encode('Menyimpan sebagai Percubaan membuang tarikh pengesahan '.$p->confirmed_at->format('d/m/Y').'. Garis Masa menyimpan rekod itu, ditunjukkan sebagai dibatalkan.') }}">Saving as Probation removes the confirmation date {{ $p->confirmed_at->format('d/m/Y') }}. The Timeline keeps the record, shown as taken back.</span></p>@endif
                    @if ($p->status === 'probation')<p style="font-size:11.5px;color:var(--muted);margin:8px 0 0;"><span x-text="$store.ui.lang==='en' ? 'The confirmation date cannot be edited while on probation. Confirm through' : 'Tarikh pengesahan tidak boleh disunting semasa percubaan. Sahkan melalui'">The confirmation date cannot be edited while on probation. Confirm through</span> <a href="{{ route('app.screen', 'progression') }}?emp={{ $p->id }}&action=confirmation" style="color:var(--red);" x-text="$store.ui.lang==='en' ? 'Progression > Confirmation' : 'Kemajuan Kerjaya > Pengesahan'">Progression &gt; Confirmation</a>.</p>@endif
                </div>
            @endif
            <div style="display:flex;gap:8px;justify-content:flex-end;">
                <button type="button" @click="editStatus = false" class="uj-btn-ghost" style="height:40px;padding:0 16px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Cancel' : 'Batal'">Cancel</span></button>
                <button type="submit" class="uj-btn-primary" style="height:40px;padding:0 18px;font-size:13px;"><span x-text="$store.ui.lang==='en' ? 'Save status' : 'Simpan status'">Save status</span></button>
            </div>
        </form>
    </div>
    </template>
@endif
