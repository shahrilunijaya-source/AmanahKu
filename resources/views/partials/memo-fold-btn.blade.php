{{-- Opens the rest of a long memo list. Sits inside an x-data="{ all: false }". Params: $n (total), $id (the folded part) --}}
<button type="button" class="uj-mm-tgl" @click="all = ! all" :aria-expanded="all" aria-controls="{{ $id }}">
    <span x-text="all ? ($store.ui.lang==='en' ? 'Show less' : 'Tunjuk kurang') : ($store.ui.lang==='en' ? 'Show all {{ $n }}' : 'Tunjuk semua {{ $n }}')">Show all {{ $n }}</span>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
</button>
