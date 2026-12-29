@extends('layouts.app')

{{-- Peti Dokumen: one folder per staff member (DocumentController::screenData).
     HR/management: the folder list, or one folder with ?staff=ID. Anyone else: their own
     folder, without HR-only files; another person's folder link shows a no-permission card. --}}
@php
    $L = fn ($en, $ms) => '<span x-text="'.e("\$store.ui.lang==='en' ? ".json_encode($en).' : '.json_encode($ms)).'">'.e($ms).'</span>';
    $months = ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];
    $dateMs = fn ($d) => $d ? $d->format('d').' '.$months[$d->month - 1].' '.$d->format('Y') : '';
    if ($denied) {
        $sub = ['en' => 'Staff document folders', 'ms' => 'Folder dokumen pekerja'];
    } elseif (! $privileged) {
        $sub = ['en' => 'Documents HR shares with you and files you upload yourself.', 'ms' => 'Dokumen yang HR kongsi dengan anda dan fail yang anda muat naik sendiri.'];
    } elseif ($folder) {
        $sub = ['en' => 'Staff document folder', 'ms' => 'Folder dokumen pekerja'];
    } else {
        $sub = ['en' => 'One folder per staff member. HR keeps and refers to every staff document here.', 'ms' => 'Satu folder bagi setiap pekerja. HR simpan dan rujuk semua dokumen pekerja di sini.'];
    }
    $back = 'display:inline-flex;align-items:center;gap:6px;font-size:13px;color:var(--body);text-decoration:none;margin-bottom:12px;min-height:32px;';
    $chev = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>';
@endphp

@section('screen')
<div x-init="$dispatch('uj-page-sub', @js($sub))"></div>

@if ($denied)
    <a href="{{ route('app.screen', 'documents') }}" style="{{ $back }}">{!! $chev !!}{!! $L('Back', 'Kembali') !!}</a>
    <div class="uj-card" data-no-permission style="padding:44px 20px;text-align:center;">
        <b style="display:block;font-size:15px;color:var(--ink);margin-bottom:6px;">{!! $L('You do not have permission to open this folder', 'Anda tiada kebenaran melihat folder ini') !!}</b>
        <p style="font-size:13px;color:var(--muted);max-width:330px;margin:0 auto 16px;">{!! $L('Staff document folders can only be opened by HR and management. If you need access, ask HR to give you permission.', 'Folder dokumen pekerja hanya boleh dibuka oleh HR dan pengurusan. Jika anda perlu akses, minta HR memberi kebenaran.') !!}</p>
        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
            <a href="{{ route('app.screen', 'dash') }}" class="uj-btn-ghost" style="height:40px;padding:0 16px;font-size:13px;display:inline-flex;align-items:center;text-decoration:none;">{!! $L('Back to dashboard', 'Kembali ke Papan Pemuka') !!}</a>
            <a href="{{ route('app.screen', 'documents') }}" class="uj-btn-ghost" style="height:40px;padding:0 16px;font-size:13px;display:inline-flex;align-items:center;text-decoration:none;">{!! $L('My documents', 'Dokumen saya') !!}</a>
        </div>
    </div>

@elseif (! $privileged)
    @if ($folder)
        @include('partials.documents.folder', ['owner' => $folder, 'docs' => $documents, 'privileged' => false, 'viewer' => $employee])
    @else
        <div class="uj-card uj-lv-empty"><b>{!! $L('No employee profile in this workspace', 'Tiada profil pekerja dalam ruang kerja ini') !!}</b></div>
    @endif

@elseif ($folder)
    @php
        $latest = $documents->max('created_at');
        $initials = collect(preg_split('/\s+/', trim($folder->name)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
        $meta = collect([$folder->staff_id, $folder->department?->name, $folder->branch?->name])->filter()->implode(' · ');
        $gone = $folder->archived_at !== null || $folder->status === 'resigned';
    @endphp
    <a href="{{ route('app.screen', 'documents') }}{{ $gone ? '?tab=resigned' : '' }}" style="{{ $back }}">{!! $chev !!}{!! $L('All folders', 'Semua folder') !!}</a>
    <div class="uj-card" style="padding:20px;margin-bottom:16px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
        <span aria-hidden="true" style="flex:0 0 56px;height:56px;border-radius:50%;display:grid;place-items:center;background:var(--shelf);color:var(--body);font-weight:600;font-size:18px;">{{ $initials }}</span>
        <div style="flex:1;min-width:200px;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <b style="font-size:17px;color:var(--ink);">{{ $folder->name }}</b>
                @if ($gone)<span class="uj-stamp">{!! $L('Resigned', 'Berhenti') !!}</span>@endif
            </div>
            @if ($meta)<div style="font-size:12.5px;color:var(--muted);margin-top:2px;">{{ $meta }}</div>@endif
            @if ($latest)<div style="font-size:12.5px;color:var(--muted);" x-text="$store.ui.lang==='en' ? @js('Latest file '.$latest->format('d M Y')) : @js('Fail terkini '.$dateMs($latest))"></div>@endif
        </div>
        <a href="{{ route('app.screen', 'profile') }}?emp={{ $folder->id }}" class="uj-btn-ghost" style="height:40px;padding:0 16px;font-size:13px;display:inline-flex;align-items:center;text-decoration:none;">{!! $L('Open profile', 'Buka profil') !!}</a>
    </div>
    @include('partials.documents.folder', ['owner' => $folder, 'docs' => $documents, 'privileged' => true, 'viewer' => $employee])

@else
    @php
        $rowsOf = fn ($people) => $people->map(fn ($p) => [
            'id' => $p->id, 'name' => $p->name, 'sid' => (string) $p->staff_id, 'dept' => $p->department?->name,
            'n' => (int) $p->documents_count,
            'en' => $p->documents_max_created_at ? \Illuminate\Support\Carbon::parse($p->documents_max_created_at)->format('d M Y') : null,
            'ms' => $p->documents_max_created_at ? $dateMs(\Illuminate\Support\Carbon::parse($p->documents_max_created_at)) : null,
        ])->all();
        $lists = ['active' => $rowsOf($active), 'resigned' => $rowsOf($resigned)];
    @endphp
    <div class="uj-card" data-folder-list
         x-data="{
            tab: new URLSearchParams(location.search).get('tab') === 'resigned' ? 'resigned' : 'active',
            q: '',
            lists: @js($lists),
            hit(p) { const q = this.q.trim().toLowerCase(); return ! q || p.name.toLowerCase().includes(q) || p.sid.toLowerCase().includes(q) },
            get rows() { return this.lists[this.tab].filter(p => this.hit(p)) },
            get otherHits() { return this.q.trim() ? this.lists[this.tab === 'active' ? 'resigned' : 'active'].filter(p => this.hit(p)).length : 0 },
         }">
        <div class="uj-card-head">
            <div style="display:flex;align-items:center;gap:8px;">
                <h3 class="uj-card-title">{!! $L('Staff folders', 'Folder pekerja') !!}</h3>
                <span class="uj-pill" style="background:var(--canvas);color:var(--muted);" x-text="lists[tab].length">{{ count($lists['active']) }}</span>
            </div>
        </div>
        <div class="uj-doc-tools">
            <label class="uj-mgmt-search">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <input type="search" x-model="q" :placeholder="$store.ui.lang==='en' ? 'Search by name or staff ID' : 'Cari nama atau ID staf'" :aria-label="$store.ui.lang==='en' ? 'Search by name or staff ID' : 'Cari nama atau ID staf'" autocomplete="off">
            </label>
            <div class="uj-seg" role="tablist">
                <button type="button" role="tab" :aria-selected="tab === 'active'" :data-on="tab === 'active' ? '' : null" @click="tab = 'active'">{!! $L('Active', 'Aktif') !!}&nbsp;<span class="uj-doc-n">{{ count($lists['active']) }}</span></button>
                <button type="button" role="tab" :aria-selected="tab === 'resigned'" :data-on="tab === 'resigned' ? '' : null" @click="tab = 'resigned'">{!! $L('Resigned', 'Berhenti') !!}&nbsp;<span class="uj-doc-n">{{ count($lists['resigned']) }}</span></button>
            </div>
        </div>
        <div class="uj-fold-row uj-fold-head" style="border-top:1px solid var(--hairline-soft);" aria-hidden="true">
            <span>{!! $L('Staff', 'Pekerja') !!}</span><span>{!! $L('Department', 'Jabatan') !!}</span><span>{!! $L('Files', 'Fail') !!}</span><span>{!! $L('Latest file', 'Fail terkini') !!}</span><span></span>
        </div>
        <template x-for="p in rows" :key="p.id">
            <a class="uj-fold-row" :href="@js(route('app.screen', 'documents')).concat('?staff=', p.id)" :aria-label="($store.ui.lang==='en' ? 'Folder of ' : 'Folder ') + p.name">
                <span style="display:flex;align-items:center;gap:12px;min-width:0;">
                    <span class="uj-fold-ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z"/></svg></span>
                    <span style="min-width:0;">
                        <span style="display:block;font-size:14px;font-weight:500;color:var(--ink);" x-text="p.name"></span>
                        <span style="display:block;font-size:12px;color:var(--muted);" x-text="p.sid"></span>
                        <span class="uj-fold-m" style="font-size:12px;color:var(--muted);" x-text="p.dept || ''"></span>
                        <span class="uj-fold-m uj-fold-n" style="font-size:11.5px;color:var(--muted);" x-text="p.n ? (p.n + ($store.ui.lang==='en' ? ' files · ' : ' fail · ') + p[$store.ui.lang==='en' ? 'en' : 'ms']) : ($store.ui.lang==='en' ? 'No files yet' : 'Belum ada fail')"></span>
                    </span>
                </span>
                <span class="uj-fold-d" style="font-size:13px;color:var(--body);" x-text="p.dept || '—'"></span>
                <span class="uj-fold-d uj-fold-n" x-text="p.n ? p.n + ($store.ui.lang==='en' ? ' files' : ' fail') : ''"></span>
                <span class="uj-fold-d uj-fold-n" style="color:var(--muted);" x-text="p.n ? p[$store.ui.lang==='en' ? 'en' : 'ms'] : ($store.ui.lang==='en' ? 'No files yet' : 'Belum ada fail')"></span>
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="color:var(--muted-soft);"><path d="M9 6l6 6-6 6"/></svg>
            </a>
        </template>
        <div x-show="! rows.length" x-cloak class="uj-lv-empty">
            <template x-if="q.trim()">
                <span style="display:flex;flex-direction:column;gap:6px;align-items:center;">
                    <b x-text="$store.ui.lang==='en' ? 'No staff match “' + q + '”' : 'Tiada pekerja sepadan dengan “' + q + '”'"></b>
                    <span x-show="otherHits" style="font-size:12.5px;">
                        <span x-text="$store.ui.lang==='en' ? otherHits + ' match in ' : otherHits + ' padanan dalam '"></span>
                        <button type="button" style="color:var(--red);text-decoration:underline;background:none;border:0;cursor:pointer;font:inherit;" @click="tab = tab === 'active' ? 'resigned' : 'active'" x-text="tab === 'active' ? ($store.ui.lang==='en' ? 'Resigned' : 'Berhenti') : ($store.ui.lang==='en' ? 'Active' : 'Aktif')"></button>
                    </span>
                    <span x-show="! otherHits" style="font-size:12.5px;" x-text="$store.ui.lang==='en' ? 'Check the spelling or search by staff ID.' : 'Semak ejaan atau cari dengan ID staf.'"></span>
                </span>
            </template>
            <template x-if="! q.trim()"><b x-text="$store.ui.lang==='en' ? 'Nobody here' : 'Tiada pekerja di sini'"></b></template>
        </div>
        <div x-show="tab === 'resigned' && rows.length" x-cloak style="padding:12px 20px;border-top:1px solid var(--hairline-soft);font-size:12px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Resigned staff folders can still be opened, downloaded and uploaded to.' : 'Folder pekerja yang berhenti masih boleh dibuka, dimuat turun dan dimuat naik.'"></div>
    </div>
@endif
@endsection
