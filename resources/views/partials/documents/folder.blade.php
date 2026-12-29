{{-- One staff member's document folder: files by type, who can see each, and the upload panel.
     Used by Peti Dokumen (HR folder and the staff member's own view) and by the profile's
     Dokumen tab. Expects $owner (Employee), $docs (already filtered for the viewer by
     DocumentController::folderDocuments), $privileged, $viewer; optional $reloadUrl. --}}
@php
    use App\Models\EmployeeDocument;

    $types = EmployeeDocument::TYPES;
    $typeIcon = [
        'contract' => '<path d="M14 3v5h5"/><path d="M6 3h8l6 6v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z"/><path d="M9 13h6M9 17h6"/>',
        'id' => '<rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="9" cy="12" r="2"/><path d="M14 10h5M14 14h5"/>',
        'certificate' => '<circle cx="12" cy="8" r="5"/><path d="M8.5 13 7 21l5-3 5 3-1.5-8"/>',
        'official' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'medical' => '<path d="M19 14c1.5-1.5 3-3.2 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.8 0-3 .5-4.5 2-1.5-1.5-2.7-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4 3 5.5l7 7Z"/>',
        'other' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>',
    ];
    $lockIco = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>';
    $eyeIco = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
    $groups = collect(array_keys($types))->mapWithKeys(fn ($t) => [$t => $docs->filter(fn ($d) => $d->typeKey() === $t)->values()])->filter->isNotEmpty();
    $fmtSize = fn ($b) => $b >= 1048576 ? round($b / 1048576, 1).' MB' : ($b >= 1024 ? round($b / 1024).' KB' : $b.' B');
    $own = ! $privileged;
    $canDelete = fn ($d) => $privileged || ($d->uploadedByOwner() && $d->employee_id === $viewer?->id);
    $months = ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];
    $dateMs = fn ($d) => $d ? $d->format('d').' '.$months[$d->month - 1].' '.$d->format('Y') : '';
    $L = fn ($en, $ms) => '<span x-text="'.e("\$store.ui.lang==='en' ? ".json_encode($en).' : '.json_encode($ms)).'">'.e($ms).'</span>';
    $byWhom = function ($d) use ($privileged) {
        if (! $privileged) {
            return ['', ''];
        }
        $name = $d->uploader?->name ?? '—';

        return $d->uploadedByOwner() ? [' · by '.$name.' (staff)', ' · oleh '.$name.' (pekerja)'] : [' · by '.$name.' (HR)', ' · oleh '.$name.' (HR)'];
    };
    $titleEn = $privileged ? 'Files in folder' : 'My documents';
    $titleMs = $privileged ? 'Fail dalam folder' : 'Dokumen saya';
    $upload = [
        'url' => route('documents.store'),
        'owner' => $owner->id,
        'privileged' => $privileged,
        'reload' => $reloadUrl ?? null,
        'types' => collect($types)->map(fn ($t) => ['en' => $t[0], 'ms' => $t[1]])->all(),
    ];
@endphp

<div x-data="{ cat: '', up: false }" style="display:flex;flex-direction:column;gap:16px;">
    {{-- Upload panel. Files go one per request, so each gets its own result and the
         server's whole-request limit never bites; a failed one can be sent again. --}}
    <div x-show="up" x-cloak class="uj-card" style="padding:20px;"
         x-data="{
            cfg: @js($upload), queue: [], over: false, busy: false, banner: null,
            ok: ['pdf','jpg','jpeg','png','doc','docx'],
            lang() { return this.$store.ui.lang === 'en' ? 'en' : 'ms' },
            size(b) { return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.round(b / 1024) + ' KB' },
            add(list) {
                for (const f of list) {
                    const ext = (f.name.split('.').pop() || '').toLowerCase();
                    let err = null;
                    if (! this.ok.includes(ext)) err = { en: 'Format ' + ext.toUpperCase() + ' is not accepted. Use PDF, JPG, PNG, DOC or DOCX.', ms: 'Format ' + ext.toUpperCase() + ' tidak disokong. Guna PDF, JPG, PNG, DOC atau DOCX.' };
                    else if (f.size > 8 * 1024 * 1024) err = { en: 'File too big. The limit is 8 MB per file. Make it smaller or remove it.', ms: 'Fail terlalu besar. Had 8 MB bagi setiap fail. Kecilkan fail atau buang.' };
                    this.queue.push({ f, type: 'other', vis: this.cfg.privileged ? 'hr' : 'staff', err, state: err ? 'refused' : 'ready' });
                }
                this.banner = null;
            },
            get ready() { return this.queue.filter(q => q.state === 'ready' || q.state === 'failed') },
            get refused() { return this.queue.filter(q => q.state === 'refused') },
            get saved() { return this.queue.filter(q => q.state === 'saved') },
            async send() {
                this.busy = true;
                for (const q of this.ready) {
                    const fd = new FormData();
                    fd.append('employee_id', this.cfg.owner);
                    fd.append('files[]', q.f);
                    fd.append('types[]', q.type);
                    fd.append('visibility[]', q.vis);
                    try {
                        const r = await fetch(this.cfg.url, { method: 'POST', body: fd, headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content } });
                        if (r.ok) { q.state = 'saved'; q.err = null; continue; }
                        q.state = 'failed';
                        if (r.status === 413) q.err = { en: 'The server refused a file this big. Make it smaller and try again.', ms: 'Pelayan menolak fail sebesar ini. Kecilkan fail dan cuba lagi.' };
                        else if (r.status === 422) { const j = await r.json().catch(() => ({})); const m = Object.values(j.errors || {})[0]?.[0] || j.message; q.state = 'refused'; q.err = { en: m, ms: m }; }
                        else q.err = { en: 'Could not save (error ' + r.status + '). Try again.', ms: 'Tidak dapat disimpan (ralat ' + r.status + '). Cuba lagi.' };
                    } catch (e) {
                        q.state = 'failed';
                        q.err = { en: 'Connection lost. Nothing was changed for this file. Try again.', ms: 'Sambungan terputus. Fail ini tidak berubah. Cuba lagi.' };
                    }
                }
                this.busy = false;
                if (! this.ready.length && ! this.refused.length) { this.reload(); return; }
                this.banner = this.saved.length + ' / ' + this.queue.length;
            },
            reload() { if (this.cfg.reload) { location.href = this.cfg.reload } else { location.reload() } },
            close() { if (this.saved.length) { this.reload(); return; } this.queue = []; this.banner = null; this.up = false; },
         }">
        <h3 class="uj-card-title" style="margin:0 0 4px;">
            @if ($privileged)
                <span x-text="$store.ui.lang==='en' ? @js('Upload to '.$owner->name.'\'s folder') : @js('Muat naik ke folder '.$owner->name)">Muat naik ke folder {{ $owner->name }}</span>
            @else
                {!! $L('Upload documents', 'Muat naik dokumen') !!}
            @endif
        </h3>
        <p style="font-size:12px;color:var(--muted);margin:0 0 14px;">
            @if ($privileged)
                {!! $L('The owner is already chosen. Files are "HR only" by default. Change to "Staff can see" only if the staff member needs to see it.', 'Pemilik sudah dipilih. Fail ditanda “HR sahaja” secara lalai. Tukar kepada “Staf boleh lihat” hanya jika pekerja perlu melihatnya.') !!}
            @else
                {!! $L('Files you upload can be seen by you and HR only.', 'Fail yang anda muat naik boleh dilihat oleh anda dan HR sahaja.') !!}
            @endif
        </p>

        <div x-show="refused.length" x-cloak role="alert" style="display:flex;gap:8px;align-items:flex-start;background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12.5px;border-radius:8px;padding:9px 12px;margin-bottom:12px;">
            <span x-text="lang()==='en' ? refused.length + ' of ' + queue.length + ' files cannot be uploaded. Remove the files marked red or replace them.' : refused.length + ' daripada ' + queue.length + ' fail tidak boleh dimuat naik. Buang fail bertanda merah atau ganti dengannya.'"></span>
        </div>
        <div x-show="banner && ! refused.length" x-cloak role="status" style="background:var(--red-tint);border:1px solid var(--red);color:var(--red);font-size:12.5px;border-radius:8px;padding:9px 12px;margin-bottom:12px;"
             x-text="lang()==='en' ? saved.length + ' file(s) saved. ' + ready.length + ' failed and can be sent again.' : saved.length + ' fail berjaya disimpan. ' + ready.length + ' fail gagal dan boleh dihantar semula.'"></div>

        <button type="button" class="uj-doc-drop" :data-over="over ? '' : null" @click="$refs.pick.click()"
                @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="over = false; add($event.dataTransfer.files)">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 16l-4-4-4 4M12 12v9"/><path d="M20.4 18.6A5 5 0 0 0 18 9h-1.3A8 8 0 1 0 3 16.3"/></svg>
            <b style="color:var(--ink);font-size:13px;">{!! $L('Drop several files here or click to choose', 'Seret beberapa fail ke sini atau klik untuk pilih') !!}</b>
            <span>{!! $L('PDF, JPG, PNG, DOC or DOCX · up to 8 MB each', 'PDF, JPG, PNG, DOC atau DOCX · setiap fail sehingga 8 MB') !!}</span>
        </button>
        <input type="file" x-ref="pick" multiple accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" style="display:none;" @change="add($event.target.files); $event.target.value = ''" />

        <div style="margin-top:8px;">
            <template x-for="(q, i) in queue" :key="i">
                <div class="uj-doc-q" :data-err="q.state === 'refused' ? '' : null">
                    <div style="min-width:0;">
                        <div style="font-size:13px;color:var(--ink);font-weight:500;overflow-wrap:anywhere;" x-text="q.f.name"></div>
                        <div style="font-size:11.5px;color:var(--muted);">
                            <span x-text="size(q.f.size)"></span>
                            <span x-show="q.state === 'ready'" x-text="lang()==='en' ? ' · ready to upload' : ' · sedia dimuat naik'"></span>
                            <span x-show="q.state === 'saved'" x-text="lang()==='en' ? ' · ✓ Saved' : ' · ✓ Disimpan'"></span>
                        </div>
                        <div class="uj-doc-q-msg" x-show="q.err" x-text="q.err && q.err[lang()]" style="font-size:12px;color:var(--red);"></div>
                    </div>
                    <template x-if="q.state === 'ready' || q.state === 'failed'">
                        <select class="uj-lv-in" x-model="q.type" :aria-label="lang()==='en' ? 'File type' : 'Jenis fail'">
                            <template x-for="(t, k) in cfg.types" :key="k"><option :value="k" x-text="t[lang()]" :selected="k === q.type"></option></template>
                        </select>
                    </template>
                    <template x-if="cfg.privileged && (q.state === 'ready' || q.state === 'failed')">
                        <select class="uj-lv-in" x-model="q.vis" :aria-label="lang()==='en' ? 'Who can see this' : 'Siapa boleh lihat'">
                            <option value="hr" x-text="lang()==='en' ? 'HR only' : 'HR sahaja'"></option>
                            <option value="staff" x-text="lang()==='en' ? 'Staff can see' : 'Staf boleh lihat'"></option>
                        </select>
                    </template>
                    <button type="button" class="uj-doc-act" x-show="q.state !== 'saved'" @click="queue.splice(i, 1)" :aria-label="(lang()==='en' ? 'Remove ' : 'Buang ') + q.f.name">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>
            </template>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:14px;flex-wrap:wrap;">
            <button type="button" class="uj-btn-ghost" style="height:40px;padding:0 16px;font-size:13px;" @click="close()">{!! $L('Cancel', 'Batal') !!}</button>
            <button type="button" class="uj-btn-primary" style="height:40px;padding:0 18px;font-size:13px;" :disabled="busy || ! ready.length" @click="send()"
                    x-text="busy ? (lang()==='en' ? 'Uploading…' : 'Memuat naik…') : (queue.some(q => q.state === 'failed') ? (lang()==='en' ? 'Try again (' + ready.length + ' file)' : 'Cuba lagi (' + ready.length + ' fail)') : (refused.length ? (lang()==='en' ? 'Upload ' + ready.length + ' ready file(s)' : 'Muat naik ' + ready.length + ' fail yang sedia') : (lang()==='en' ? 'Upload ' + ready.length + ' file(s)' : 'Muat naik ' + ready.length + ' fail')))">Muat naik</button>
        </div>
    </div>

    <div class="uj-card uj-doc-list" data-folder-count="{{ $docs->count() }}">
        <div class="uj-card-head" style="flex-wrap:wrap;gap:10px;">
            <div style="display:flex;align-items:center;gap:8px;">
                <h3 class="uj-card-title">{!! $L($titleEn, $titleMs) !!}</h3>
                <span class="uj-pill" style="background:var(--canvas);color:var(--muted);">{{ $docs->count() }}</span>
            </div>
            <button type="button" @click="up = ! up" class="uj-btn-primary" style="height:36px;padding:0 14px;font-size:13px;">+ {!! $L('Upload', 'Muat naik') !!}</button>
        </div>

        @if ($docs->isNotEmpty())
            <div class="uj-doc-tools">
                <div class="uj-seg" role="group" :aria-label="$store.ui.lang==='en' ? 'File type' : 'Jenis fail'">
                    <button type="button" :data-on="cat === '' ? '' : null" @click="cat = ''">{!! $L('All', 'Semua') !!}&nbsp;<span class="uj-doc-n">{{ $docs->count() }}</span></button>
                    @foreach ($groups as $type => $list)
                        <button type="button" :data-on="cat === @js($type) ? '' : null" @click="cat = cat === @js($type) ? '' : @js($type)">{!! $L($types[$type][0], $types[$type][1]) !!}&nbsp;<span class="uj-doc-n">{{ $list->count() }}</span></button>
                    @endforeach
                </div>
            </div>
        @endif

        @forelse ($groups as $type => $list)
            <div x-show="! cat || cat === @js($type)">
                <div class="uj-doc-cat" style="cursor:default;color:var(--body);">{!! $L($types[$type][0], $types[$type][1]) !!} <span class="uj-doc-n">{{ $list->count() }}</span></div>
                @foreach ($list as $doc)
                    @php $by = $byWhom($doc); $ext = strtoupper(pathinfo($doc->original_name, PATHINFO_EXTENSION)); @endphp
                    <div class="uj-lv-rw" x-data="{ drawerOpen: false }">
                        <div class="uj-doc-row">
                            <button type="button" class="uj-lv-rw-head" @click="drawerOpen = true">
                                <span class="uj-lv-rw-ico" style="background:var(--shelf);color:var(--muted);">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">{!! $typeIcon[$type] !!}</svg>
                                </span>
                                <span class="uj-lv-rw-t">
                                    <span class="uj-lv-rw-1">{{ $doc->title }}</span>
                                    <span class="uj-lv-rw-2" x-text="$store.ui.lang==='en' ? @js($ext.' · '.$fmtSize($doc->size).' · '.$doc->created_at?->format('d M Y').$by[0]) : @js($ext.' · '.$fmtSize($doc->size).' · '.$dateMs($doc->created_at).$by[1])">{{ $ext }} · {{ $fmtSize($doc->size) }} · {{ $dateMs($doc->created_at) }}{{ $by[1] }}</span>
                                </span>
                            </button>
                            @if ($privileged)
                                @if ($doc->isHrOnly())
                                    <span class="uj-doc-vis">{!! $lockIco !!}{!! $L('HR only', 'HR sahaja') !!}</span>
                                @else
                                    <span class="uj-doc-vis" data-staff>{!! $eyeIco !!}{!! $L('Staff can see', 'Staf boleh lihat') !!}</span>
                                @endif
                            @elseif ($canDelete($doc))
                                <form method="post" action="{{ route('documents.destroy', $doc) }}" onsubmit="return ujAsk(this, 'Delete this document?')" style="display:contents;">
                                    @csrf
                                    <button type="submit" class="uj-doc-act" :aria-label="$store.ui.lang==='en' ? @js('Delete '.$doc->title) : @js('Padam '.$doc->title)">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6"/></svg>
                                    </button>
                                </form>
                            @else
                                <span class="uj-doc-vis" data-kept>{!! $L('Kept by HR', 'Disimpan oleh HR') !!}</span>
                            @endif
                            <a href="{{ route('documents.download', $doc) }}" class="uj-doc-act" :aria-label="$store.ui.lang==='en' ? @js('Download '.$doc->title) : @js('Muat turun '.$doc->title)">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg>
                            </a>
                        </div>
                        @include('partials.document-drawer', ['doc' => $doc, 'privileged' => $privileged, 'canDelete' => $canDelete($doc), 'types' => $types, 'fmtSize' => $fmtSize, 'dateMs' => $dateMs])
                    </div>
                @endforeach
            </div>
        @empty
            <div class="uj-lv-empty">
                @if ($privileged)
                    <b>{!! $L('This folder is empty', 'Folder ini masih kosong') !!}</b>
                    <span>{!! $L('Upload the first file with "+ Upload". It will be HR only unless you choose otherwise.', 'Muat naik fail pertama dengan “+ Muat naik”. Ia akan jadi HR sahaja melainkan anda pilih lain.') !!}</span>
                @else
                    <b>{!! $L('Nothing shared with you yet', 'Belum ada dokumen dikongsi') !!}</b>
                    <span>{!! $L('Files HR shares with you appear here. You can also upload your own.', 'Fail yang HR kongsi dengan anda akan muncul di sini. Anda juga boleh muat naik fail sendiri.') !!}</span>
                @endif
            </div>
        @endforelse
    </div>
    <p style="font-size:12px;color:var(--muted);margin:-6px 4px 0;">
        @if ($privileged)
            {!! $L('Files marked "HR only" are not shown to the staff member. Staff cannot delete files HR uploaded.', 'Fail ditanda “HR sahaja” tidak dipaparkan kepada pekerja. Pekerja tidak boleh memadam fail yang HR muat naik.') !!}
        @else
            {!! $L('You can delete files you uploaded yourself. Files HR keeps can only be deleted by HR.', 'Anda boleh memadam fail yang anda muat naik sendiri. Fail yang HR simpan hanya boleh dipadam oleh HR.') !!}
        @endif
    </p>
</div>
