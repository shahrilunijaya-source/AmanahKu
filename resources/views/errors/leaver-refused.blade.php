@extends('layouts.wizard', ['pageTitle' => 'Not available'])

{{-- EnsureNotArchived: a person who has left opened anything but their payslips. --}}
@section('screen')
<div x-data>
<div class="uj-card" style="padding:28px 22px;text-align:center;max-width:520px;margin:24px auto 0;">
    <h1 style="font-size:20px;font-weight:600;color:var(--ink);margin:0 0 10px;">@include('partials.t', ['en' => 'This page is not open to you', 'ms' => 'Halaman ini tidak dibuka kepada anda'])</h1>
    <p style="font-size:13.5px;color:var(--muted);line-height:1.6;margin:0 0 20px;">@include('partials.t', [
        'en' => 'You have left '.($tenant?->name ?? 'this company').', so AmanahKu here now holds only your payslips.',
        'ms' => 'Anda telah meninggalkan '.($tenant?->name ?? 'syarikat ini').', jadi AmanahKu di sini kini hanya menyimpan slip gaji anda.',
    ])</p>
    <a href="{{ route('leaver.payslips') }}" class="uj-btn-primary" style="display:inline-block;padding:10px 20px;text-decoration:none;">@include('partials.t', ['en' => 'Your payslips', 'ms' => 'Slip gaji anda'])</a>
</div>
</div>
@endsection
