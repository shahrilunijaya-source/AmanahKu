{{-- The printed top of every memo. Params: $tenant (from the app shell) --}}
<div class="uj-mm-lh"><i>{{ mb_substr($tenant['initials'] ?: $tenant['name'], 0, 1) }}</i>{{ $tenant['name'] }}</div>
<p class="uj-mm-big" aria-hidden="true">MEMO</p>
