{{-- One line of "To fill in or update". Expects $item (ProfileCompletion::missingItems + canFill), $p. A button only where the viewer may fill it in; every other line says who will. --}}
@php
    use App\Support\ProfileText as T;
    $sectionName = \App\Support\ProfileGroups::SECTIONS[$item['section']] ?? ['', ''];
    [$gEn, $gMs] = \App\Support\ProfileGroups::GROUPS[$item['group']];
    $href = $item['key'] === 'personality'
        ? route('app.screen', 'profile-test')
        : route('app.screen', 'profile').'?emp='.$p->id.'&tab='.$item['section'].($item['edit'] ? '&edit='.$item['edit'] : '');
@endphp
<div class="pf-li" data-fill-item="{{ $item['key'] }}" style="min-height:62px;">
    <span class="t"><span class="t1">{!! T::l($item['label'], $item['label_ms']) !!}</span>
        <span class="t2" style="display:block;">{!! T::l($gEn.' › '.$sectionName[0], $gMs.' › '.$sectionName[1]) !!}</span></span>
    @if ($item['canFill'])
        <a href="{{ $href }}" class="uj-btn-ghost pf-btn sm" data-fill-button :aria-label="($store.ui.lang==='en' ? 'Fill in ' : 'Isi ') + ($store.ui.lang==='en' ? @js($item['label']) : @js($item['label_ms']))">{!! T::l('Fill in', 'Isi') !!}</a>
    @else
        <span class="wait" data-fill-waiting>{!! $item['by'] === 'hr' ? T::l('HR will fill this in', 'HR akan mengisi') : T::l('The staff member fills this in', 'Staf akan mengisi') !!}</span>
    @endif
</div>
