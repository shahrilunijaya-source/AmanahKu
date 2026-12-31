{{-- "To fill in or update": what is missing for the person on this page, for the viewers the controller built $fillItems for. --}}
@php use App\Support\ProfileText as T; @endphp
@if (! empty($fillItems))
    <section class="uj-card pf-card pf-need" data-fill-card>
        <div class="pf-sh"><svg class="pf-ico ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l10 18H2L12 3z"/><path d="M12 10v5M12 18v.01"/></svg><h3>{!! T::l('To fill in or update', 'Perlu diisi atau dikemas kini') !!} · {{ count($fillItems) }}</h3></div>
        <div class="pf-lst">
            @foreach ($fillItems as $item)
                @include('partials.profile.fill-item', ['item' => $item])
            @endforeach
        </div>
        <div class="pf-foot">{!! $isOwn ? T::l('You can fill in your own part. HR fills in the rest.', 'Anda boleh mengisi bahagian anda. HR mengisi yang lain.') : T::l('You can fill these in from the group named on each line.', 'Anda boleh mengisi ini dari kumpulan yang dinamakan pada setiap baris.') !!}</div>
    </section>
@endif
