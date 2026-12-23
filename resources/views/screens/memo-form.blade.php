@extends('layouts.app')

@php
    $gone = array_map('intval', (array) old('remove_files', []));
    $saved = $memo ? $memo->attachments->map(fn ($f) => [
        'id' => $f->id, 'name' => $f->name, 'ext' => $f->extension(), 'size' => $f->size, 'gone' => in_array($f->id, $gone, true),
    ])->values() : collect();
    $form = [
        'saved' => $saved,
        'max' => \App\Models\Memo::MAX_FILES,
        'title' => old('title', $memo?->title ?? ''),
        'body' => old('body', $memo?->body ?? ''),
        // An unticked box sends nothing, so after a failed save the absence is the answer.
        'stamp' => $errors->any() ? (bool) old('needs_stamp') : (bool) $memo?->needs_stamp,
    ];
@endphp

@section('screen')
<form class="uj-mm" method="post" enctype="multipart/form-data" action="{{ $memo ? route('memos.update', $memo) : route('memos.store') }}"
      x-data="memoForm(@js($form))" @submit="send($event)" @pageshow.window="sending = false" novalidate>
    @csrf
    <div class="uj-mm-tools">
        <a class="uj-mm-back" href="{{ $memo ? route('memos.show', $memo) : route('app.screen', 'memos') }}">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>@include('partials.t', $memo ? ['en' => 'Back to the memo', 'ms' => 'Kembali ke memo'] : ['en' => 'Memos', 'ms' => 'Memo'])
        </a>
    </div>

    <div class="uj-mm-open">
        <section class="uj-mm-sheet uj-mm-paper">
            @include('partials.memo-clip', ['bind' => 'clipped'])
            @include('partials.memo-letterhead')
            <h1 class="uj-mm-sr">@include('partials.t', $memo ? ['en' => 'Edit memo', 'ms' => 'Sunting memo'] : ['en' => 'Write a memo', 'ms' => 'Tulis memo'])</h1>
            <dl class="uj-mm-meta">
                <dt>@include('partials.t', ['en' => 'To', 'ms' => 'Kepada'])</dt>
                <dd>@include('partials.t', ['en' => "All staff ({$memoPeopleCount})", 'ms' => "Semua staf ({$memoPeopleCount})"])</dd>
                <dt>@include('partials.t', ['en' => 'From', 'ms' => 'Daripada'])</dt>
                <dd>{{ $memoAuthor?->display_name ?? 'HR' }}</dd>
                <dt>@include('partials.t', ['en' => 'Date', 'ms' => 'Tarikh'])</dt>
                <dd>@include('partials.memo-date', ['date' => $memo?->created_at ?? now(), 'format' => 'D MMM YYYY'])</dd>
                <dt><label for="memo-title">@include('partials.t', ['en' => 'Subject', 'ms' => 'Perkara'])</label></dt>
                <dd>
                    <input class="uj-mm-pen uj-mm-subj" id="memo-title" name="title" x-ref="title" x-model="title" maxlength="160" autocomplete="off"
                           :placeholder="$store.ui.lang==='en' ? 'What is this memo about?' : 'Memo ini tentang apa?'" :aria-invalid="noTitle" aria-describedby="memo-title-err">
                    <div class="uj-mm-err" id="memo-title-err" x-show="noTitle" x-cloak>@include('partials.t', ['en' => 'Give the memo a subject.', 'ms' => 'Masukkan perkara memo.'])</div>
                    @error('title')<div class="uj-mm-err" role="alert" x-show="! noTitle">{{ $message }}</div>@enderror
                </dd>
            </dl>
            <textarea class="uj-mm-pen" name="body" x-ref="body" x-model="body" maxlength="8000" aria-label="Message" :aria-label="$store.ui.lang==='en' ? 'Message' : 'Mesej'"
                      :placeholder="$store.ui.lang==='en' ? 'Write the memo here' : 'Tulis memo di sini'" :aria-invalid="noBody" aria-describedby="memo-body-err"></textarea>
            <div class="uj-mm-err" id="memo-body-err" x-show="noBody" x-cloak>@include('partials.t', ['en' => 'Write a message or attach a document.', 'ms' => 'Tulis mesej atau lampirkan dokumen.'])</div>
            @error('body')<div class="uj-mm-err" role="alert" x-show="! noBody">{{ $message }}</div>@enderror
            <div class="uj-mm-sign">
                <div class="uj-mm-by"><b>{{ $memoAuthor?->display_name ?? 'HR' }}</b>{{ $memoAuthor?->position }}</div>
                <div class="uj-mm-box" x-show="stamp" x-cloak>@include('partials.t', ['en' => 'Staff stamp here when they have read it', 'ms' => 'Staf mengecop di sini setelah membaca'])</div>
            </div>
        </section>

        <aside class="uj-mm-side">
            <section>
                <h2>@include('partials.t', ['en' => 'Attachments', 'ms' => 'Lampiran'])</h2>
                <label class="uj-mm-drop" :data-over="over" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="over = false; add($event.dataTransfer.files)">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 11l-9 9a5.5 5.5 0 0 1-8-8l9-9a3.7 3.7 0 0 1 5.3 5.3l-9 9a1.8 1.8 0 0 1-2.6-2.6l8-8"/></svg>
                    <span><b>@include('partials.t', ['en' => 'Clip documents here', 'ms' => 'Lampirkan dokumen di sini'])</b>
                        @include('partials.t', ['en' => 'PDF, Word, JPG or PNG. Up to '.\App\Models\Memo::MAX_FILES.' files, 8 MB each', 'ms' => 'PDF, Word, JPG atau PNG. Maksimum '.\App\Models\Memo::MAX_FILES.' fail, 8 MB setiap satu'])</span>
                    <input class="uj-mm-sr" type="file" multiple accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" @change="add($event.target.files); $event.target.value = ''">
                </label>
                {{-- What is really sent: only the files that passed, kept in step by memoForm. --}}
                <input type="file" name="files[]" x-ref="files" multiple hidden tabindex="-1">
                <template x-for="f in saved.filter(f => f.gone)" :key="f.id"><input type="hidden" name="remove_files[]" :value="f.id"></template>
                <div class="uj-mm-docs" aria-live="polite">
                    <template x-for="f in list" :key="f.key">
                        <span class="uj-mm-docw"><span class="uj-mm-doc uj-mm-paper" :data-bad="Boolean(f.bad)">
                            <span class="uj-mm-ext" x-text="f.ext"></span>
                            <span class="uj-mm-fn"><span x-text="f.name"></span><small x-text="note(f, $store.ui.lang)"></small></span>
                            <button type="button" class="uj-mm-ico" @click="remove(f)" :aria-label="($store.ui.lang==='en' ? 'Remove ' : 'Buang ') + f.name">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg></button>
                        </span></span>
                    </template>
                </div>
                @if ($errors->has('files') || $errors->has('files.*'))
                    <div class="uj-mm-err" role="alert">{{ $errors->first('files') ?: $errors->first('files.*') }}</div>
                @endif
                @if ($errors->any())
                    <p class="uj-mm-hint">@include('partials.t', ['en' => 'Please clip any new documents again before you send.', 'ms' => 'Sila lampirkan semula dokumen baharu sebelum menghantar.'])</p>
                @endif
            </section>

            <label class="uj-mm-chk">
                <input type="checkbox" name="needs_stamp" value="1" x-model="stamp">
                <span><b>@include('partials.t', ['en' => 'Ask staff to stamp it as read', 'ms' => 'Minta staf mengecop setelah membaca'])</b>
                    @include('partials.t', ['en' => 'For policies, such as the sexual harassment memo.', 'ms' => 'Untuk polisi, contohnya memo gangguan seksual.'])</span>
            </label>

            <div class="uj-mm-send">
                <button class="uj-btn-primary uj-mm-btn" :disabled="sending">@include('partials.t', $memo ? ['en' => 'Save changes', 'ms' => 'Simpan perubahan'] : ['en' => 'Send memo', 'ms' => 'Hantar memo'])</button>
                @if (! $memo)
                    <p>@include('partials.t', ['en' => "Goes to all {$memoPeopleCount} staff as a notification in Amanahku.", 'ms' => "Dihantar kepada semua {$memoPeopleCount} staf sebagai pemberitahuan dalam Amanahku."])</p>
                @else
                    @if ($memoStampCount)
                        <p x-show="stamp">@include('partials.t', [
                            'en' => "{$memoStampCount} staff have stamped this memo. If you change the subject, message or documents, they will be asked to stamp it again.",
                            'ms' => "{$memoStampCount} staf telah mengecop memo ini. Jika anda mengubah perkara, mesej atau dokumen, mereka akan diminta mengecop semula.",
                        ])</p>
                    @endif
                    @unless ($memo->needs_stamp)
                        <p x-show="stamp" x-cloak>@include('partials.t', ['en' => 'Staff will be notified that this memo now needs their stamp.', 'ms' => 'Staf akan dimaklumkan bahawa memo ini kini memerlukan cop mereka.'])</p>
                    @endunless
                    <p x-show="! stamp" x-cloak>@include('partials.t', ['en' => 'Staff will see the updated memo. No new notification is sent.', 'ms' => 'Staf akan melihat memo yang dikemas kini. Tiada pemberitahuan baharu dihantar.'])</p>
                @endif
            </div>
        </aside>
    </div>
</form>
@endsection
