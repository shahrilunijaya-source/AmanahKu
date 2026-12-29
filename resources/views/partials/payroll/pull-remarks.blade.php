{{-- HR's notes from the Process Payroll pull preview (payroll_runs.pull_remarks), for HR screens only:
     never on the payslip, email, PDF or API. Expects $notes: [source => [employee id => text]] and $names: [employee id => name]. --}}
@php
    $sourceLabels = ['fixed' => ['Allowance/Deduction', 'Elaun/Potongan'], 'overtime' => ['Overtime', 'Kerja lebih masa'], 'claims' => ['Claims', 'Tuntutan'], 'unpaid' => ['Unpaid leave', 'Cuti tanpa gaji']];
@endphp
@if (! empty($notes))
    <div style="margin:0 0 12px;padding:10px 14px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);font-size:12.5px;color:var(--body);">
        <b style="color:var(--ink);" x-text="$store.ui.lang === 'en' ? 'Notes from the pull preview (HR only)' : 'Catatan daripada pratonton tarikan (HR sahaja)'">Notes from the pull preview (HR only)</b>
        <ul style="margin:6px 0 0;padding-left:18px;">
            @foreach ($notes as $source => $byEmployee)
                @foreach ($byEmployee as $employeeId => $text)
                    <li><span x-text="$store.ui.lang === 'en' ? @js($sourceLabels[$source][0] ?? $source) : @js($sourceLabels[$source][1] ?? $source)">{{ $sourceLabels[$source][0] ?? $source }}</span>@if (count($names) > 1) · {{ $names[$employeeId] ?? '#'.$employeeId }}@endif: {{ $text }}</li>
                @endforeach
            @endforeach
        </ul>
    </div>
@endif
