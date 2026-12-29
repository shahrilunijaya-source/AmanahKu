{{-- Document detail as a side drawer — same .wd-* grammar as helpdesk/knowledge-bank
     drawers (do not add new .wd- rules). Teleported so it is never clipped by the row
     and only one paints at a time. Expects an ancestor with x-data="{ drawerOpen: false }",
     and $doc, $privileged, $canDelete, $types, $fmtSize, $dateMs from partials/documents/folder. --}}
@php
    $type = $doc->typeKey();
    $ownUpload = $doc->uploadedByOwner();
@endphp
<template x-teleport="body">
    <div x-show="drawerOpen" x-cloak>
        <div class="wd-scrim" :data-open="drawerOpen ? '' : null" @click="drawerOpen = false"></div>
        <aside class="wd" :data-open="drawerOpen ? '' : null" role="dialog" aria-modal="true" :aria-label="@js($doc->title)"
               @keydown.escape.window="drawerOpen = false">

            <div class="wd-head">
                <span class="uj-stamp" x-text="$store.ui.lang==='en' ? @js($types[$type][0]) : @js($types[$type][1])">{{ $types[$type][1] }}</span>
                <span style="margin-left:auto;font-size:12px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Esc to close' : 'Esc untuk tutup'"></span>
                <button type="button" class="wd-ico" @click="drawerOpen = false"
                        :aria-label="$store.ui.lang==='en' ? 'Close' : 'Tutup'">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
            </div>

            <div class="wd-body">
                <h2 class="wd-title">{{ $doc->title }}</h2>
                <p class="wd-sub" x-text="$store.ui.lang==='en' ? @js(($privileged ? ($doc->employee?->name ?? '—').' · ' : '').$fmtSize($doc->size).' · '.$doc->created_at?->format('d M Y')) : @js(($privileged ? ($doc->employee?->name ?? '—').' · ' : '').$fmtSize($doc->size).' · '.$dateMs($doc->created_at))"></p>

                {{-- Same attachment-chip markup as partials/ticket-drawer.blade.php —
                     extension badge + filename, pointing at the auth-gated download route,
                     never a public URL. --}}
                <a href="{{ route('documents.download', $doc) }}"
                   style="display:inline-flex;align-items:center;gap:7px;min-height:34px;padding:0 12px;border-radius:8px;border:1px solid var(--hairline-soft);font-size:12.5px;color:var(--body);text-decoration:none;">
                    <span style="font-weight:700;font-size:10.5px;color:var(--muted);">{{ strtoupper(pathinfo($doc->original_name, PATHINFO_EXTENSION)) }}</span>
                    <span style="overflow-wrap:anywhere;">{{ $doc->original_name }}</span>
                </a>

                <hr class="wd-rule">

                @if ($privileged)
                    {{-- Each change saves at once (one form, submitted on change). --}}
                    <form method="post" action="{{ route('documents.update', $doc) }}" x-ref="meta" style="display:flex;flex-direction:column;gap:8px;">
                        @csrf
                        <fieldset style="border:0;padding:0;margin:0;">
                            <legend style="font-size:12px;color:var(--muted);margin-bottom:6px;" x-text="$store.ui.lang==='en' ? 'Who can see this' : 'Siapa boleh lihat'">Siapa boleh lihat</legend>
                            @if ($ownUpload)
                                <p style="font-size:12.5px;color:var(--body);margin:0;" x-text="$store.ui.lang==='en' ? 'Staff can see. The staff member uploaded this file, so it stays visible to them.' : 'Staf boleh lihat. Pekerja sendiri memuat naik fail ini, jadi ia kekal boleh dilihat olehnya.'"></p>
                            @else
                                <div class="uj-seg" style="height:auto;">
                                    @foreach (['hr' => ['HR only', 'HR sahaja'], 'staff' => ['Staff can see', 'Staf boleh lihat']] as $v => $lbl)
                                        <label style="height:36px;flex:1;justify-content:center;gap:6px;" @if ($doc->visibility === $v) data-on @endif>
                                            <input type="radio" name="visibility" value="{{ $v }}" @checked($doc->visibility === $v) @change="$refs.meta.submit()" style="accent-color:var(--ink);" />
                                            <span x-text="$store.ui.lang==='en' ? @js($lbl[0]) : @js($lbl[1])">{{ $lbl[1] }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                <p style="font-size:12px;color:var(--muted);margin:6px 0 0;" x-text="$store.ui.lang==='en' ? 'The staff member does not see this file while it is HR only. Your choice is saved at once.' : 'Pekerja tidak akan melihat fail ini selagi ia “HR sahaja”. Pilihan disimpan terus.'"></p>
                            @endif
                        </fieldset>
                        <label style="font-size:12px;color:var(--muted);margin-top:6px;" for="doc-type-{{ $doc->id }}" x-text="$store.ui.lang==='en' ? 'File type' : 'Jenis fail'">Jenis fail</label>
                        <select id="doc-type-{{ $doc->id }}" name="doc_type" class="uj-lv-in" @change="$refs.meta.submit()">
                            @foreach ($types as $k => $t)
                                <option value="{{ $k }}" @selected($k === $type) x-text="$store.ui.lang==='en' ? @js($t[0]) : @js($t[1])">{{ $t[1] }}</option>
                            @endforeach
                        </select>
                        <p style="font-size:12px;color:var(--muted);margin:4px 0 0;" x-text="$store.ui.lang==='en' ? @js('Uploaded by '.($doc->uploader?->name ?? '—').' on '.$doc->created_at?->format('d M Y').'.') : @js('Dimuat naik oleh '.($doc->uploader?->name ?? '—').' pada '.$dateMs($doc->created_at).'.')"></p>
                    </form>
                    <hr class="wd-rule">
                @endif

                <div style="display:flex;gap:10px;">
                    <a href="{{ route('documents.download', $doc) }}" class="uj-btn-primary" style="height:40px;padding:0 18px;font-size:13px;text-decoration:none;display:inline-flex;align-items:center;" x-text="$store.ui.lang==='en' ? 'Download' : 'Muat turun'">Muat turun</a>
                    @if ($canDelete)
                        <form method="post" action="{{ route('documents.destroy', $doc) }}" onsubmit="return ujAsk(this, 'Delete this document?')">
                            @csrf
                            <button type="submit" class="uj-btn-ghost" style="height:40px;padding:0 16px;font-size:13px;color:var(--red);" x-text="$store.ui.lang==='en' ? 'Delete' : 'Padam'">Padam</button>
                        </form>
                    @endif
                </div>
            </div>
        </aside>
    </div>
</template>
