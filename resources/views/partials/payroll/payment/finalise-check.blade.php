{{-- "Before you finalise": read only, never blocks Finalize (FinaliseCheck). $points from payoutChecks. --}}
<section class="uj-finalise-check" aria-labelledby="finalise-check-{{ $runId }}">
    <h3 id="finalise-check-{{ $runId }}" x-text="$store.ui.lang==='en' ? 'Before you finalise' : 'Semakan sebelum muktamad'">Before you finalise</h3>
    @if ($points === [])
        <p class="uj-finalise-check-clear"><span aria-hidden="true">✓</span> <span x-text="$store.ui.lang==='en' ? 'Nothing outstanding' : 'Tiada apa yang tertinggal'">Nothing outstanding</span></p>
    @else
        <ul>
            @foreach ($points as $point)
                <li data-point="{{ $point['key'] }}">
                    <div class="uj-finalise-check-line">
                        <span x-text="$store.ui.lang==='en' ? @js($point['en']) : @js($point['ms'])">{{ $point['en'] }}</span>
                        @if ($point['url'])
                            <a href="{{ $point['url'] }}" x-text="$store.ui.lang==='en' ? 'Open' : 'Buka'">Open</a>
                        @endif
                    </div>
                    @if ($point['names'] !== [])
                        <details>
                            <summary x-text="$store.ui.lang==='en' ? 'Names' : 'Nama'">Names</summary>
                            <p>{{ implode(', ', $point['names']) }}</p>
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
