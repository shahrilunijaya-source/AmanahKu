{{--
    Profile Wall (CR-13 birthday wishes + CR-23 flowers): everything a person
    has received, newest first, grouped by year. Re-rendered wholesale by
    FlowerController on every give/hide (targeted by DOM id — the give-a-flower
    button lives in this card's own header (partials.flower-give)), same
    pattern the dashboard birthday band uses for its wishes region: no full
    reload. The wrapper always renders (with its stable id, `hidden` when
    empty) rather than being omitted, so the header button has something to
    swap even before this person's very first wish or flower.

    $employee        Employee (the profile subject / flower recipient)
    $wall            Collection<year, Collection<row>> from App\Support\ProfileWall
                      row: ['type' => 'wish'|'flower', 'date' => Carbon, 'model' => ...]
    $canHideFlowers  bool  viewer is HR
    $canGiveFlower, $flowersLeft, $alreadyGaveThisMonth  from FlowerController::wallViewData, so a re-render keeps the button
--}}
@php $wallEmpty = $wall->isEmpty(); @endphp
<section class="uj-card pf-card" id="uj-wall-{{ $employee->id }}" data-card="wall" @if ($wallEmpty && ! ($canGiveFlower ?? false)) hidden @endif x-data="{
            busy: false,
            async hide(flowerId) {
                if (this.busy) return;
                const root = this.$root;
                this.busy = true;
                try {
                    const res = await fetch(@js(url('/app/flowers')) + '/' + flowerId + '/hide', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, Accept: 'application/json', 'Content-Type': 'application/json' },
                    });
                    if (!res.ok) throw new Error(res.status);
                    const data = await res.json();
                    root.outerHTML = data.html;
                } catch (e) {
                    $store.toast.error($store.ui.lang==='en' ? 'That did not save. Try again.' : 'Tidak berjaya disimpan. Cuba lagi.');
                } finally { this.busy = false; }
            },
         }">
    <div class="pf-sh"><h3><span x-text="$store.ui.lang==='en' ? 'Wall' : 'Dinding'">Wall</span></h3>
        @if ($canGiveFlower ?? false)@include('partials.flower-give', ['employee' => $employee, 'flowersLeft' => $flowersLeft ?? 0, 'alreadyGaveThisMonth' => $alreadyGaveThisMonth ?? false])@endif
    </div>
    @if ($wallEmpty)
        <p style="margin:0;padding:0 20px 16px;font-size:12.5px;color:var(--muted);" x-text="$store.ui.lang==='en' ? 'Nothing here yet.' : 'Belum ada apa-apa di sini.'">Nothing here yet.</p>
    @else
        <div class="pf-rows" style="padding-bottom:12px;">
            @foreach ($wall as $year => $rows)
                @foreach ($rows as $row)
                    @php
                        $isWish = $row['type'] === 'wish';
                        $m = $row['model'];
                        $who = $isWish ? $m->author : $m->giver;
                        $when = $isWish ? $m->celebrated_on : $m->created_at;
                        $text = $isWish ? $m->body : $m->note;
                    @endphp
                    <div class="pf-r" data-wall-item="{{ $isWish ? 'wish' : 'flower' }}">
                        <div style="font-size:14px;color:var(--ink);word-break:break-word;">@if ($isWish && $m->is_thanks)🙏 @elseif (! $isWish)🌸 @endif{{ $text }}</div>
                        <div style="margin-top:4px;font-size:12px;color:var(--muted);">{{ $who->display_name }} · {!! \App\Support\ProfileText::date($when) !!}
                            @if (! $isWish && ($canHideFlowers ?? false))
                                <button type="button" style="font-size:12px;color:var(--muted);background:transparent;cursor:pointer;text-decoration:underline;margin-left:6px;" @click="hide({{ $m->id }})"><span x-text="$store.ui.lang==='en' ? 'Hide' : 'Sembunyi'">Hide</span></button>
                            @endif
                        </div>
                    </div>
                @endforeach
            @endforeach
        </div>
    @endif
</section>
