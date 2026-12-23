@extends('layouts.app')

@php
    $files = $memo->attachments;
    $people = [
        ['id' => 'memo-notyet', 'list' => $memoNotYet, 'ticked' => false, 'en' => 'Not yet', 'ms' => 'Belum'],
        ['id' => 'memo-done', 'list' => $memoDone, 'ticked' => true] + ($memo->needs_stamp
            ? ['en' => 'Stamped', 'ms' => 'Telah mengecop'] : ['en' => 'Opened', 'ms' => 'Telah membuka']),
    ];
@endphp

@section('screen')
<div class="uj-mm">
    <div class="uj-mm-tools" x-data="{ ask: false }">
        <a class="uj-mm-back" href="{{ route('app.screen', 'memos') }}" data-morph="[data-memo='{{ $memo->id }}']">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>@include('partials.t', ['en' => 'Memos', 'ms' => 'Memo'])
        </a>
        @if ($memoCanManage)
            <div class="uj-mm-tools-r" x-show="! ask">
                <a class="uj-mm-ico" href="{{ route('memos.edit', $memo) }}" :aria-label="$store.ui.lang==='en' ? 'Edit memo' : 'Sunting memo'" aria-label="Edit memo">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg></a>
                <button type="button" class="uj-mm-ico" @click="ask = true; setTimeout(() => $refs.keep.focus(), 20)" :aria-label="$store.ui.lang==='en' ? 'Delete memo' : 'Padam memo'" aria-label="Delete memo">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/></svg></button>
            </div>
            <form class="uj-mm-tools-r" method="post" action="{{ route('memos.destroy', $memo) }}" x-show="ask" x-cloak @keydown.escape="ask = false">
                @csrf
                <span>@include('partials.t', ['en' => 'Delete this memo? Staff can no longer open it. Their stamps stay on record.', 'ms' => 'Padam memo ini? Staf tidak lagi boleh membukanya. Cop mereka kekal dalam rekod.'])</span>
                <button type="button" class="uj-btn-ghost uj-mm-btn" x-ref="keep" @click="ask = false">@include('partials.t', ['en' => 'Keep', 'ms' => 'Batal'])</button>
                <button class="uj-btn-primary uj-mm-btn">@include('partials.t', ['en' => 'Delete', 'ms' => 'Padam'])</button>
            </form>
        @endif
    </div>

    <div class="uj-mm-open">
        <article class="uj-mm-sheet uj-mm-paper">
            @if ($files->isNotEmpty())
                @include('partials.memo-clip')
            @endif
            @include('partials.memo-letterhead')
            <dl class="uj-mm-meta">
                <dt>@include('partials.t', ['en' => 'To', 'ms' => 'Kepada'])</dt>
                <dd>@include('partials.t', ['en' => "All staff ({$memoPeopleCount})", 'ms' => "Semua staf ({$memoPeopleCount})"])</dd>
                <dt>@include('partials.t', ['en' => 'From', 'ms' => 'Daripada'])</dt>
                <dd>{{ $memo->author?->display_name ?? 'HR' }}</dd>
                <dt>@include('partials.t', ['en' => 'Date', 'ms' => 'Tarikh'])</dt>
                <dd>@include('partials.memo-date', ['date' => $memo->created_at, 'format' => 'D MMM YYYY']) @if ($memo->version > 1)· @include('partials.t', ['en' => 'changed', 'ms' => 'diubah']) @include('partials.memo-date', ['date' => $memo->updated_at, 'format' => 'D MMM YYYY'])@endif</dd>
                <dt>@include('partials.t', ['en' => 'Subject', 'ms' => 'Perkara'])</dt>
                <dd><h1 class="uj-mm-subj">{{ $memo->title }}</h1></dd>
            </dl>
            <div class="uj-mm-txt">{{ $memo->body }}</div>
            <div class="uj-mm-sign">
                <div class="uj-mm-by"><b>{{ $memo->author?->display_name ?? 'HR' }}</b>{{ $memo->author?->position }}</div>
                @if ($memo->needs_stamp)
                    @if ($memoMyRead)
                        <div class="uj-mm-box" id="cop" data-done>
                            <span class="uj-mm-chop" @if (session('memo_stamped')) data-hit role="status" @endif>
                                @include('partials.t', ['en' => 'Read', 'ms' => 'Telah dibaca'])
                                <small>{{ $employee->display_name }}<br>@include('partials.memo-date', ['date' => $memoMyRead->stamped_at, 'format' => 'D MMM YYYY, HH:mm'])</small>
                            </span>
                        </div>
                    @elseif ($memoIsMine)
                        <form class="uj-mm-box" id="cop" method="post" action="{{ route('memos.stamp', $memo) }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $memo->version }}">
                            @error('version')
                                <span class="uj-mm-err" role="alert">@include('partials.t', ['en' => $message, 'ms' => 'HR mengubah memo ini semasa anda membacanya. Sila baca semula sebelum mengecop.'])</span>
                            @else
                                <span>@include('partials.t', ['en' => 'Read it all? Stamp it here.', 'ms' => 'Sudah baca semuanya? Cop di sini.'])</span>
                            @enderror
                            <button class="uj-btn-primary uj-mm-btn">@include('partials.t', ['en' => 'I have read this', 'ms' => 'Saya telah membacanya'])</button>
                        </form>
                    @else
                        <div class="uj-mm-box">@include('partials.t', ['en' => 'Staff stamp here when they have read it', 'ms' => 'Staf mengecop di sini setelah membaca'])</div>
                    @endif
                @endif
            </div>
        </article>

        <aside class="uj-mm-side">
            @if ($files->isNotEmpty())
                <section>
                    <h2>@include('partials.t', ['en' => 'Attachments', 'ms' => 'Lampiran'])<span class="uj-mm-num">{{ $files->count() }}</span></h2>
                    <div class="uj-mm-docs">
                        @foreach ($files as $file)
                            <span class="uj-mm-docw"><a class="uj-mm-doc uj-mm-paper" href="{{ route('memos.files.show', $file) }}" target="_blank" rel="noopener">
                                <span class="uj-mm-ext">{{ $file->extension() }}</span>
                                <span class="uj-mm-fn">{{ $file->name }}<small>{{ $file->sizeLabel() }}</small></span>
                            </a></span>
                        @endforeach
                    </div>
                </section>
            @endif

            @if ($memoCanManage)
                <section class="uj-mm-slip uj-mm-paper" data-memo-slip>
                    @include('partials.memo-clip')
                    <div class="uj-mm-no">{{ $memoDone->count() }}<i>/{{ $memoPeopleCount }}</i></div>
                    <p>@include('partials.t', $memo->needs_stamp ? ['en' => 'staff have stamped it', 'ms' => 'staf telah mengecop'] : ['en' => 'staff have opened it', 'ms' => 'staf telah membukanya'])</p>
                    @if ($memoNotYet->isNotEmpty())
                        <form method="post" action="{{ route('memos.remind', $memo) }}">
                            @csrf
                            @if ($memo->reminded_at?->isToday())
                                <button class="uj-btn-ghost uj-mm-btn" disabled>@include('partials.t', ['en' => 'Reminder sent today', 'ms' => 'Peringatan dihantar hari ini'])</button>
                            @else
                                <button class="uj-btn-ghost uj-mm-btn">@include('partials.t', ['en' => "Remind {$memoNotYet->count()} staff", 'ms' => "Ingatkan {$memoNotYet->count()} staf"])</button>
                            @endif
                        </form>
                    @endif
                    @foreach ($people as $group)
                        @continue($group['list']->isEmpty())
                        @php $show = $group['list']->count() > 6 ? 5 : 6; @endphp
                        <div x-data="{ all: false }">
                            <h3>@include('partials.t', ['en' => $group['en'], 'ms' => $group['ms']])<span class="uj-mm-num">{{ $group['list']->count() }}</span></h3>
                            @foreach ($group['list']->take($show) as $person)
                                @include('partials.memo-person', ['read' => $group['ticked'] ? $memo->doneRead($person) : null])
                            @endforeach
                            @if ($group['list']->count() > $show)
                                <div class="uj-mm-more" id="{{ $group['id'] }}" :data-open="all"><div>
                                    @foreach ($group['list']->skip($show) as $person)
                                        @include('partials.memo-person', ['read' => $group['ticked'] ? $memo->doneRead($person) : null])
                                    @endforeach
                                </div></div>
                                @include('partials.memo-fold-btn', ['n' => $group['list']->count(), 'id' => $group['id']])
                            @endif
                        </div>
                    @endforeach
                </section>
            @endif
        </aside>
    </div>

    {{-- Rough ink edge for the big rubber stamp. Lives in the screen because in-app links swap only <main>. --}}
    <svg width="0" height="0" style="position:absolute" aria-hidden="true"><filter id="uj-mm-ink" x="-5%" y="-5%" width="110%" height="110%">
        <feTurbulence type="fractalNoise" baseFrequency=".55" numOctaves="2" seed="4" result="n"/>
        <feColorMatrix in="n" values="0 0 0 0 0  0 0 0 0 0  0 0 0 0 0  0 0 0 -5 4.1" result="m"/>
        <feComposite in="SourceGraphic" in2="m" operator="in"/>
    </filter></svg>
</div>
@endsection
