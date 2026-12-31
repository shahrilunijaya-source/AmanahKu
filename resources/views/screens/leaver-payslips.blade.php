@extends('layouts.wizard')

@php
    // Month and kind, built the same way in both languages (EN matches PayrollController's run label).
    $kindEn = ['monthly' => '', 'mid_month' => ' mid month', 'bonus' => ' bonus', 'final' => ' final pay'];
    $kindMs = ['monthly' => '', 'mid_month' => ' pertengahan bulan', 'bonus' => ' bonus', 'final' => ' gaji akhir'];
@endphp

@section('screen')
<div x-data>
<div style="margin-bottom:20px;">
    <h1 style="font-size:23px;font-weight:600;color:var(--ink);margin:0 0 6px;">@include('partials.t', ['en' => 'Your payslips', 'ms' => 'Slip gaji anda'])</h1>
    <p style="font-size:13.5px;color:var(--muted);margin:0;">@include('partials.t', [
        'en' => 'You no longer work at '.$currentTenant->name.'. You can still open your payslips here.',
        'ms' => 'Anda tidak lagi bekerja di '.$currentTenant->name.'. Slip gaji anda masih boleh dibuka di sini.',
    ])</p>
</div>

<div class="uj-card" style="padding:6px 0;">
    @forelse ($payslips as $payslip)
        @php
            $run = $payslip->payrollRun;
            $month = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $run->period.'-01');
            $paid = $payslip->held_for_cp22a ? null : $run->payment_date;
        @endphp
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:14px 20px;{{ $loop->first ? '' : 'border-top:1px solid var(--hairline);' }}">
            <div style="min-width:0;">
                <div style="font-size:14.5px;font-weight:600;color:var(--ink);">@include('partials.t', [
                    'en' => $month->format('F Y').($kindEn[$run->kind] ?? ''),
                    'ms' => $month->locale('ms')->translatedFormat('F Y').($kindMs[$run->kind] ?? ''),
                ])</div>
                @if ($paid)
                    <div style="font-size:12.5px;color:var(--muted);margin-top:2px;">@include('partials.t', [
                        'en' => 'Paid on '.$paid->format('j F Y'),
                        'ms' => 'Dibayar pada '.$paid->locale('ms')->translatedFormat('j F Y'),
                    ])</div>
                @endif
            </div>
            <a href="{{ route('payroll.payslips.preview', $payslip) }}" target="_blank" rel="noopener" class="uj-btn-primary" style="padding:9px 18px;text-decoration:none;">@include('partials.t', ['en' => 'Open PDF', 'ms' => 'Buka PDF'])</a>
        </div>
    @empty
        <p style="padding:18px 20px;margin:0;font-size:13.5px;color:var(--muted);">@include('partials.t', [
            'en' => 'No payslip has been issued to you yet. When HR issues one, it will be here and you will get an email.',
            'ms' => 'Belum ada slip gaji dikeluarkan kepada anda. Apabila HR mengeluarkannya, ia akan ada di sini dan anda akan menerima e-mel.',
        ])</p>
    @endforelse
</div>

@if ($hasOtherCompanies)
    <p style="margin:16px 0 0;font-size:13px;"><a href="{{ route('tenant.select') }}" style="color:var(--ink);">@include('partials.t', ['en' => 'Switch to another company', 'ms' => 'Tukar ke syarikat lain'])</a></p>
@endif
</div>
@endsection
