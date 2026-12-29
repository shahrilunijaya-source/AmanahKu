{{-- Review step, "Only some staff": filters and manual selection, folded. Nothing in here is posted; a filter change updates the list below at once (payrollWizard refilter). --}}
<div x-show="kind !== 'final'" style="border:1px solid var(--hairline);border-radius:12px;padding:14px 20px;margin-bottom:16px;">
    <button type="button" @click="someOpen = ! someOpen" :aria-expanded="someOpen" aria-controls="pw-some"
            style="width:100%;display:flex;justify-content:space-between;align-items:center;gap:10px;background:none;border:0;padding:0;font-size:14px;font-weight:600;color:var(--ink);cursor:pointer;text-align:left;">
        <span x-text="t('Only some staff', 'Pilih sebahagian staf saja')">Only some staff</span>
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" :style="{ transform: someOpen ? 'rotate(180deg)' : 'none' }" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
    </button>
    <p style="font-size:12.5px;color:var(--muted);margin:4px 0 0;" x-text="t('Everyone available is in the list below. Add a filter to keep only the staff who match, or start from an empty list and add people one by one.', 'Semua staf tersedia ada dalam senarai di bawah. Tambah penapis untuk kekalkan staf yang sepadan sahaja, atau mula dengan senarai kosong dan tambah seorang demi seorang.')"></p>
    <div id="pw-some" x-show="someOpen" style="margin-top:14px;">
        <div class="pw-row" style="margin-bottom:14px;">
            <button type="button" class="pw-pillbtn" :aria-pressed="method === 'all'" :style="method === 'all' ? { borderColor: 'var(--red)', color: 'var(--red)' } : {}" @click="select('all')" x-text="t('All available staff', 'Semua staf tersedia')">All available staff</button>
            <button type="button" class="pw-pillbtn" :aria-pressed="method === 'manual'" :style="method === 'manual' ? { borderColor: 'var(--red)', color: 'var(--red)' } : {}" @click="filters = []; select('manual')" x-text="t('Empty list, I add people myself', 'Senarai kosong, saya tambah sendiri')">Empty list, I add people myself</button>
        </div>
    <div style="display:flex;flex-wrap:wrap;gap:18px;align-items:flex-start;">
        {{-- Filter Options: Worksy's buttons in Worksy's order, the working ones only. --}}
        <div style="flex:0 1 230px;min-width:0;border:1px solid var(--hairline);border-radius:12px;padding:14px;">
            <div style="font-size:14px;font-weight:600;color:var(--ink);margin-bottom:10px;" x-text="t('Filter Options', 'Pilihan Penapis')">Filter Options</div>
            <input type="search" x-model="filterQ" :placeholder="t('Search', 'Cari')" class="pw-input uj-field" style="height:36px;font-size:13px;margin-bottom:10px;" />
            <div style="max-height:620px;overflow-y:auto;padding-right:2px;">
                <template x-for="d in filterDefs.filter(d => d.type !== 'off' && (d.en + ' ' + d.ms).toLowerCase().includes(filterQ.toLowerCase()))" :key="d.key">
                    <button type="button" class="pw-fbtn" :aria-pressed="hasFilter(d.key)" @click="addFilter(d)" :disabled="method === 'manual'">
                        <span x-text="t(d.en, d.ms)"></span>
                    </button>
                </template>
            </div>
        </div>

        {{-- Filter Added --}}
        <div style="flex:1 1 320px;min-width:0;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;min-height:32px;">
                <div style="font-size:14px;font-weight:600;color:var(--ink);" x-text="t('Filter Added', 'Penapis Ditambah')">Filter Added</div>
                <button type="button" class="uj-btn-primary" style="height:30px;padding:0 16px;font-size:12px;border-radius:9999px;" x-show="filters.length" @click="filters = []" x-text="t('Clear All', 'Kosongkan Semua')">Clear All</button>
            </div>
            <p x-show="! filters.length" style="font-size:12.5px;color:var(--muted);margin:0;" x-text="t('No filter added: every available employee for this cycle is in the list.', 'Tiada penapis ditambah: semua pekerja tersedia untuk kitaran ini ada dalam senarai.')"></p>
            <template x-for="f in filters" :key="f.key">
                <div style="border:1px solid var(--hairline);border-radius:10px;margin-bottom:12px;overflow:hidden;">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:9px 14px;background:var(--red);color:#fff;">
                        <b style="font-size:13px;" x-text="t(f.def.en, f.def.ms)"></b>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <button type="button" style="height:26px;padding:0 14px;border-radius:9999px;border:0;background:#fff;color:var(--red);font-size:12px;font-weight:500;cursor:pointer;" @click="removeFilter(f.key)" x-text="t('Clear', 'Kosongkan')">Clear</button>
                            <button type="button" style="background:none;border:0;color:#fff;cursor:pointer;display:flex;" @click="f.open = ! f.open" :aria-expanded="f.open" :aria-label="t('Show or hide', 'Tunjuk atau sembunyi')">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" :style="{ transform: f.open ? 'rotate(180deg)' : 'none' }"><path d="m6 9 6 6 6-6"/></svg>
                            </button>
                        </div>
                    </div>
                    <div x-show="f.open" style="padding:14px;">
                        {{-- List filter: Available / Included dual list. --}}
                        <template x-if="f.def.type === 'list'">
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:18px;">
                                <template x-for="side in ['a', 'i']" :key="side">
                                    <div>
                                        <div style="font-size:12.5px;font-weight:500;color:var(--ink);margin-bottom:6px;" x-text="t(f.def.en, f.def.ms) + ' ' + (side === 'a' ? t('Available', 'Tersedia') : t('Included', 'Dimasukkan'))"></div>
                                        <input type="search" x-model="f['q' + side]" :placeholder="t('Search...', 'Cari...')" class="pw-input uj-field" style="height:34px;font-size:13px;margin-bottom:6px;" />
                                        <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:6px;">
                                            <button type="button" style="background:none;border:0;padding:0;color:var(--red);cursor:pointer;font-size:12px;" @click="f['p' + side] = side === 'a' ? avail(f) : incl(f)" x-text="t('Select All', 'Pilih Semua')">Select All</button>
                                            <span style="color:var(--muted);" x-text="f['p' + side].length + ' ' + t('selected', 'dipilih')"></span>
                                        </div>
                                        <div class="pw-box" style="border:0;padding:0;">
                                            <template x-for="o in (side === 'a' ? avail(f) : incl(f))" :key="o">
                                                <label class="pw-opt"><input type="checkbox" :value="o" x-model="f['p' + side]" style="accent-color:var(--red);"><span x-text="o"></span></label>
                                            </template>
                                            <p x-show="! (side === 'a' ? avail(f) : incl(f)).length" style="font-size:12px;color:var(--muted);margin:6px 2px;" x-text="t('Nothing here.', 'Tiada apa-apa.')"></p>
                                        </div>
                                        <div style="text-align:right;margin-top:8px;">
                                            <button type="button" class="pw-pillbtn" @click="moveFilter(f, side === 'a')" x-text="t('Move to', 'Pindah ke') + ' ⇄'">Move to</button>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </template>
                        {{-- Range filter: min / max. --}}
                        <template x-if="f.def.type === 'range'">
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;max-width:460px;">
                                <label><span class="pw-label" x-text="t('Minimum', 'Minimum')">Minimum</span><input type="number" min="0" x-model="f.min" class="pw-input uj-field" /></label>
                                <label><span class="pw-label" x-text="t('Maximum', 'Maksimum')">Maximum</span><input type="number" min="0" x-model="f.max" class="pw-input uj-field" /></label>
                            </div>
                        </template>
                        {{-- Date filter: from / to. --}}
                        <template x-if="f.def.type === 'date'">
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;max-width:460px;">
                                <label><span class="pw-label" x-text="t('From', 'Dari')">From</span><input type="date" x-model="f.from" class="pw-input uj-field" /></label>
                                <label><span class="pw-label" x-text="t('To', 'Hingga')">To</span><input type="date" x-model="f.to" class="pw-input uj-field" /></label>
                            </div>
                        </template>
                        <p style="font-size:11.5px;color:var(--muted);margin:10px 0 0;" x-text="eligible().filter(p => matches(p)).length + ' ' + t('employees match every filter', 'pekerja sepadan dengan semua penapis')"></p>
                    </div>
                </div>
            </template>
        </div>
    </div>
</div>
</div>
