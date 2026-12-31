@extends('layouts.app')

{{--
    Approvals > Timesheet: the days the viewer's own reports sent in (Waiting) and the days
    already approved or sent back (Decided). The queue is the one the "To approve" tab on
    Timesheet Reports held (App\Timesheet\ApprovalQueue, read by AppController::screen via
    TimesheetController::approvalsData); the page opens even when nothing waits.
--}}
@section('screen')
@include('partials.guide', [
    'key' => 'approvals-timesheet',
    'en'  => [
        'title' => 'Approvals: timesheet',
        'body'  => 'The days your direct reports sent in wait here for you. Waiting needs your decision; Decided is what you already approved or sent back. The red number beside this page in the menu counts the waiting days.',
        'who'   => 'Managers approve their own reports',
        'steps' => ['Open Waiting and read a day.', 'Approve it, or send it back with a reason.', 'Use Decided to look back at what you did.'],
    ],
    'ms'  => [
        'title' => 'Kelulusan: lembaran masa',
        'body'  => 'Hari yang dihantar oleh pegawai di bawah anda menunggu di sini. Menunggu perlukan keputusan anda; Diputuskan ialah yang sudah anda luluskan atau hantar semula. Nombor merah di sebelah halaman ini dalam menu mengira hari yang menunggu.',
        'who'   => 'Pengurus meluluskan pegawai di bawahnya',
        'steps' => ['Buka Menunggu dan baca satu hari.', 'Luluskan, atau hantar semula dengan sebab.', 'Guna Diputuskan untuk melihat semula keputusan anda.'],
    ],
])
@php
    $queue = $approvalQueue ?? [];
    $approveCount = collect($queue)->sum(fn ($p) => count($p['days']));
    $decided = $approvalDecided ?? collect();
@endphp
<div class="uj-lv" x-data="{ st: @js(request()->query('st') === 'decided' ? 'decided' : 'pending') }">
    <div class="uj-lv-tabs" role="tablist">
        <button type="button" class="uj-lv-tab" role="tab" :data-on="st === 'pending' ? '' : null"
                :aria-selected="st === 'pending'" @click="st = 'pending'">
            <span x-text="$store.ui.lang==='en' ? 'Waiting' : 'Menunggu'">Waiting</span>
            @if ($approveCount > 0)<span class="uj-lv-tab-n">{{ $approveCount }}</span>@endif
        </button>
        <button type="button" class="uj-lv-tab" role="tab" :data-on="st === 'decided' ? '' : null"
                :aria-selected="st === 'decided'" @click="st = 'decided'"
                x-text="$store.ui.lang==='en' ? 'Decided' : 'Sudah diputuskan'">Decided</button>
    </div>

    <div role="tabpanel" x-show="st === 'pending'" class="uj-lv-panel">
        @if ($approveCount > 0)
            @include('partials.timesheet-report.approvals', ['queue' => $queue, 'total' => $approveCount])
        @else
            @include('partials.approval-empty', ['kind' => 'timesheet', 'decidedKey' => 'decided'])
        @endif
    </div>

    <div role="tabpanel" x-show="st === 'decided'" x-cloak class="uj-lv-panel">
        @if ($decided->isEmpty())
            <div class="uj-card uj-lv-empty">
                <span x-text="$store.ui.lang==='en' ? 'No days decided in the last 60 days.' : 'Tiada hari diputuskan dalam 60 hari lepas.'">No days decided in the last 60 days.</span>
            </div>
        @else
            <div class="uj-card">
                @foreach ($decided as $day)
                    @php
                        $emp = $day->timesheet->employee;
                        $back = $day->status === \App\Models\TimesheetDay::STATUS_RETURNED;
                    @endphp
                    <div style="display:flex;align-items:center;gap:12px;padding:12px 4px;{{ $loop->first ? '' : 'border-top:1px solid var(--hairline-soft);' }}" data-decided-day>
                        <span style="width:34px;height:34px;border-radius:50%;background:{{ $emp->avatar_color ?: config('amanahku.avatar_color', '#1f8a65') }};color:#fff;font-weight:600;font-size:12px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">{{ $emp->initials }}</span>
                        <span style="flex:1;min-width:0;">
                            <b style="display:block;font-weight:600;">{{ $emp->display_name }}</b>
                            <span style="font-size:var(--t-sm);color:var(--muted);">{{ $day->entry_date->format('D j M Y') }}@if ($back && $day->return_reason) · {{ $day->return_reason }}@endif</span>
                        </span>
                        <span class="uj-chip-tone" style="padding:3px 10px;font-size:12px;font-weight:600;" data-tone="{{ $back ? 'amber' : 'success' }}"
                              x-text="$store.ui.lang==='en' ? @js($back ? 'Sent back' : 'Approved') : @js($back ? 'Dikembalikan' : 'Diluluskan')">{{ $back ? 'Sent back' : 'Approved' }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
@endsection
