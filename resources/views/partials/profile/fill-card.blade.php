{{-- "To fill in or update": what is missing for the person on this page. Only for the viewers the controller built $fillItems for. --}}
@if (! empty($fillItems))
    <div data-fill-card style="border:1px solid var(--amber-line);background:var(--amber-tint);border-radius:10px;padding:14px 18px;">
        <div style="font-size:13px;font-weight:600;color:var(--amber-ink);"><span x-text="$store.ui.lang==='en' ? 'To fill in or update' : 'Perlu diisi atau dikemas kini'">To fill in or update</span> · {{ count($fillItems) }}</div>
        <ul style="list-style:none;margin:8px 0 0;padding:0;columns:2 320px;column-gap:32px;">
            @foreach ($fillItems as $item)
                @include('partials.profile.fill-item', ['item' => $item])
            @endforeach
        </ul>
    </div>
@endif
