{{-- What the viewer still has to do with a memo. Params: $memo --}}
@if ($memo->needs_stamp)
    <span class="uj-stamp" data-tone="amber">@include('partials.t', ['en' => 'Please stamp', 'ms' => 'Perlu dicop'])</span>
@else
    <span class="uj-stamp" data-tone="info">@include('partials.t', ['en' => 'New', 'ms' => 'Baharu'])</span>
@endif
