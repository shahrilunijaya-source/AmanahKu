{{-- The bar at the foot of an editing card: how many fields changed and which, Cancel, and the save button (its label is kept by changedOnly()).
     Expects $close (an Alpine statement that closes the editor). Sits inside a form that has x-data="changedOnly()". --}}
@php use App\Support\ProfileText as T; @endphp
<div class="pf-sticky" data-card-bar>
    <div class="s"><b x-text="count === 0 ? ($store.ui.lang==='en' ? 'No changes yet' : 'Belum ada perubahan') : count + ($store.ui.lang==='en' ? (count === 1 ? ' field changed' : ' fields changed') : ' medan diubah')">No changes yet</b> <span x-show="summary" x-text="'· ' + summary"></span></div>
    <div style="display:flex;gap:8px;">
        <button type="reset" class="uj-btn-ghost pf-btn" @click="{{ $close }}">{!! T::l('Cancel', 'Batal') !!}</button>
        <button type="submit" class="uj-btn-primary pf-btn">{!! T::l('Save changes', 'Simpan perubahan') !!}</button>
    </div>
</div>
