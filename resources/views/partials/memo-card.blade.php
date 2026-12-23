{{-- A memo as a small sheet of paper.
     Params: $memo (with attachments_count), $waiting (this viewer still owes it),
     $tally (HR only: ['done' => int, 'total' => int]) --}}
@php
    $tally ??= null;
    $tilt = [-.7, .5, -.35, .65][$memo->id % 4];
@endphp
<a class="uj-mm-sh uj-mm-paper" style="--r:{{ $tilt }}deg" href="{{ route('memos.show', $memo) }}" data-memo="{{ $memo->id }}" data-morph="self">
    @if ($memo->attachments_count)
        @include('partials.memo-clip')
    @endif
    <span class="uj-mm-top" @if ($memo->attachments_count) data-clipped @endif>
        <b>MEMO</b><i>@include('partials.memo-date', ['date' => $memo->created_at, 'format' => 'D MMM'])</i>
    </span>
    <span class="uj-mm-ti">{{ $memo->title }}</span>
    <span class="uj-mm-ex">{{ \Illuminate\Support\Str::limit((string) $memo->body, 260) }}</span>
    <span class="uj-mm-bt">
        @if ($tally)
            {{-- One box each stops being readable past about 60 people, so a plain bar takes over. --}}
            @if ($tally['total'] <= 60)
                <span class="uj-mm-ticks" aria-hidden="true">@for ($i = 0; $i < $tally['total']; $i++)<i @if ($i < $tally['done']) data-y @endif></i>@endfor</span>
            @else
                <span class="uj-mm-bar" aria-hidden="true"><i style="width:{{ round($tally['done'] / $tally['total'] * 100) }}%"></i></span>
            @endif
            <span class="uj-mm-no">{{ $tally['done'] }}<i>/{{ $tally['total'] }}</i>
                <span class="uj-mm-sr">@include('partials.t', $memo->needs_stamp ? ['en' => 'stamped', 'ms' => 'telah mengecop'] : ['en' => 'opened', 'ms' => 'telah membuka'])</span></span>
        @else
            @if ($waiting)
                @include('partials.memo-state')
            @else
                <span></span>
            @endif
            @if ($memo->attachments_count)
                @include('partials.t', ['en' => $memo->attachments_count.' '.($memo->attachments_count === 1 ? 'file' : 'files'), 'ms' => $memo->attachments_count.' fail'])
            @endif
        @endif
    </span>
    @if ($tally && $waiting)
        <span class="uj-mm-mine">@include('partials.memo-state')</span>
    @endif
</a>
