{{-- What a menu mark says (DESIGN §5). Three kinds, told apart by shape and word, never by colour alone:

       red number   $n items wait for THIS person to verify, approve or pick up (BuildsNav::navAttention)
       "Due" tag    the monthly Knowledge Bank contribution is due (a reminder, not a queue);
                    on a section row or the rail it is a small amber ring instead
       (nothing)    nothing to say

     $id    the screen id (or section slug), for the words read to a screen reader and the tooltip
     $n     the number
     $due   the reminder
     $kind  row (a page row: pill or "Due" tag) | sec (a section row, rail icon or phone title: pill or ring)

     Wrapped in a display:contents span with data-nav-badge so partial navigation can swap in the
     fresh marks without a reload (resources/js/partial-nav.js). --}}
@php
    $n = (int) ($n ?? 0);
    $due = (bool) ($due ?? false);
    $kind = $kind ?? 'row';
    $what = [
        'approvals-leave' => ['leave requests', 'permohonan cuti'],
        'approvals-claims' => ['claims', 'tuntutan'],
        'approvals-timesheet' => ['timesheet days', 'hari lembaran masa'],
        'overtime' => ['overtime requests', 'permohonan kerja lebih masa'],
        'board' => ['new tasks', 'tugasan baharu'],
        'helpdesk' => ['tickets', 'tiket'],
        'memos' => ['memos', 'memo'],
        'events' => ['event invitations', 'jemputan acara'],
        'tot' => ['TOT slots', 'slot TOT'],
    ][$id ?? ''] ?? null;
    $tipEn = $n > 0 ? $n.' '.($what ? $what[0].' ' : '').'waiting for you' : 'Monthly contribution due';
    $tipMs = $n > 0 ? $n.' '.($what ? $what[1].' ' : '').'menunggu anda' : 'Sumbangan bulanan perlu dihantar';
@endphp
<span style="display:contents;" data-nav-badge="{{ $mark ?? $id ?? '' }}">
    @if ($n > 0)
        <span class="uj-nav-wait" aria-hidden="true" data-tip-en="{{ $tipEn }}" data-tip-ms="{{ $tipMs }}">{{ $n }}</span>
        <span class="uj-sr-only">, <span x-text="$store.ui.lang==='en' ? @js($tipEn) : @js($tipMs)">{{ $tipEn }}</span></span>
    @elseif ($due && $kind === 'row')
        <span class="uj-nav-due" aria-hidden="true" x-text="$store.ui.lang==='en' ? 'Due' : 'Perlu hantar'">Due</span>
        <span class="uj-sr-only">, <span x-text="$store.ui.lang==='en' ? @js($tipEn) : @js($tipMs)">{{ $tipEn }}</span></span>
    @elseif ($due)
        <span class="uj-nav-ring" aria-hidden="true"></span>
        <span class="uj-sr-only">, <span x-text="$store.ui.lang==='en' ? @js($tipEn) : @js($tipMs)">{{ $tipEn }}</span></span>
    @endif
</span>
