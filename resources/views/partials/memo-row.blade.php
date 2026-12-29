{{-- A read memo standing in the folder. Params: $memo --}}
@php $stamped = $memo->needs_stamp && $memo->reads->contains(fn ($r) => $r->stamped_at && $r->version === $memo->version); @endphp
<a class="uj-mm-st uj-mm-paper" href="{{ route('memos.show', $memo) }}" data-memo="{{ $memo->id }}" data-morph="self">
    <span class="uj-mm-g">
        <b>{{ $memo->title }}</b>
        <small>@include('partials.memo-date', ['date' => $memo->created_at, 'format' => 'D MMM YYYY'])@if ($memo->attachments_count) · @include('partials.t', ['en' => $memo->attachments_count.' '.($memo->attachments_count === 1 ? 'file' : 'files'), 'ms' => $memo->attachments_count.' fail'])@endif</small>
    </span>
    @if ($stamped)
        <span class="uj-mm-chop" data-small>@include('partials.t', ['en' => 'Read', 'ms' => 'Telah dibaca'])</span>
    @endif
</a>
