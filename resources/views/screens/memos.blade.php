@extends('layouts.app')

@php
    $isWaiting = fn ($memo) => $memoWaiting->contains($memo->id);
    $toRead = $memoCanManage ? $memos : $memos->filter($isWaiting)->values();
    $read = $memoCanManage ? collect() : $memos->reject($isWaiting)->values();
    // Fold a list only when it hides more than one row.
    $cut = fn ($list, int $max) => $list->count() > $max + 1 ? $max : $list->count();
    $gridCut = $cut($toRead, 8);
    $readCut = $cut($read, 5);
@endphp

@section('screen')
<div class="uj-mm">
    @if ($memoCanManage)
        <div class="uj-mm-act">
            <p>@if ($memos->isNotEmpty())@include('partials.t', [
                'en' => 'Each box is one staff member. It fills in when they have read the memo.',
                'ms' => 'Setiap kotak mewakili seorang staf. Kotak terisi apabila mereka telah membaca memo.',
            ])@endif</p>
            <a class="uj-btn-primary uj-mm-btn" href="{{ route('memos.create') }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>@include('partials.t', ['en' => 'Write a memo', 'ms' => 'Tulis memo'])
            </a>
        </div>
    @endif

    @if ($memos->isEmpty())
        <div class="uj-mm-tray uj-mm-empty">
            <b>@include('partials.t', ['en' => 'The tray is empty', 'ms' => 'Dulang masih kosong'])</b>
            <p>@include('partials.t', $memoCanManage
                ? ['en' => 'Write the first memo here. Staff get it in Amanahku, so there is no email to send.', 'ms' => 'Tulis memo pertama di sini. Staf menerimanya dalam Amanahku, jadi tidak perlu menghantar e-mel.']
                : ['en' => 'When HR sends a memo, it lands here.', 'ms' => 'Apabila HR menghantar memo, ia muncul di sini.'])</p>
        </div>
    @else
        <section class="{{ $memoCanManage ? '' : 'uj-mm-tray' }}" x-data="{ all: false }">
            @unless ($memoCanManage)
                <h2>@include('partials.t', ['en' => 'To read', 'ms' => 'Untuk dibaca'])<span class="uj-mm-num">{{ $toRead->count() }}</span></h2>
                @if ($toRead->isEmpty())
                    <p class="uj-mm-none">@include('partials.t', ['en' => 'You have read every memo.', 'ms' => 'Anda telah membaca semua memo.'])</p>
                @endif
            @endunless
            @if ($toRead->isNotEmpty())
                <div class="uj-mm-grid">
                    @foreach ($toRead->take($gridCut) as $memo)
                        @include('partials.memo-card', ['waiting' => $isWaiting($memo), 'tally' => $memoTally[$memo->id] ?? null])
                    @endforeach
                </div>
            @endif
            @if ($toRead->count() > $gridCut)
                <div class="uj-mm-more" id="memo-rest" :data-open="all"><div>
                    <div class="uj-mm-grid">
                        @foreach ($toRead->skip($gridCut) as $memo)
                            @include('partials.memo-card', ['waiting' => $isWaiting($memo), 'tally' => $memoTally[$memo->id] ?? null])
                        @endforeach
                    </div>
                </div></div>
                @include('partials.memo-fold-btn', ['n' => $toRead->count(), 'id' => 'memo-rest'])
            @endif
        </section>

        @if ($read->isNotEmpty())
            <section class="uj-mm-folder" x-data="{ all: false }">
                <h2>@include('partials.t', ['en' => 'Read', 'ms' => 'Telah dibaca'])<span class="uj-mm-num">{{ $read->count() }}</span></h2>
                <div class="uj-mm-folder-back">
                    @foreach ($read->take($readCut) as $memo)
                        @include('partials.memo-row')
                    @endforeach
                    @if ($read->count() > $readCut)
                        <div class="uj-mm-more" id="memo-read-rest" :data-open="all"><div>
                            @foreach ($read->skip($readCut) as $memo)
                                @include('partials.memo-row')
                            @endforeach
                        </div></div>
                    @endif
                </div>
                <div class="uj-mm-folder-front">
                    @if ($read->count() > $readCut)
                        @include('partials.memo-fold-btn', ['n' => $read->count(), 'id' => 'memo-read-rest'])
                    @endif
                </div>
            </section>
        @endif
    @endif
</div>
@endsection
