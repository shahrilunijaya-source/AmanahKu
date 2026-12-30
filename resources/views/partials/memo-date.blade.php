{{-- A memo date in both languages. Params: $date, $format (isoFormat) --}}
@include('partials.t', ['en' => $date->copy()->locale('en')->isoFormat($format), 'ms' => $date->copy()->locale('ms')->isoFormat($format)])
