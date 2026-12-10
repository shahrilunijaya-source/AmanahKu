<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    @page { size: A4 landscape; margin: 24px 28px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111; }
    table { width: 100%; border-collapse: collapse; }
    .grid th, .grid td { border: 1px solid #999; padding: 4px 5px; }
    .grid th { font-weight: bold; background: #f0f0f0; text-align: left; }
    .grid thead { display: table-header-group; }
    .grid tr { page-break-inside: avoid; }
    .num { text-align: right; }
    .mono { font-family: DejaVu Sans Mono, monospace; }
    .total td { font-weight: bold; background: #f7f7f7; }
</style>
</head>
<body>
@php($columns = $file->columns())
<table style="margin-bottom:10px;">
    <tr>
        <td><b style="font-size:13px;">{{ $file->label() }}</b><br>{{ $tenant->name }}</td>
        <td style="text-align:right;">{{ $month->format('F Y') }}<br>Printed {{ now()->format('d/m/Y') }}</td>
    </tr>
</table>
<table class="grid">
    <thead>
        <tr>
            <th style="width:3%;">#</th>
            <th style="width:24%;">Employee</th>
            <th style="width:11%;">IC no.</th>
            @if ($refLabel)<th style="width:11%;">{{ $refLabel }}</th>@endif
            @foreach ($columns as [$en])
                <th class="num">{{ $en }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $i => $r)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td>{{ $r['name'] }}</td>
                <td class="mono">{{ $r['ic'] ?: '-' }}</td>
                @if ($refLabel)<td class="mono">{{ $r['ref'] ?: '-' }}</td>@endif
                @foreach (array_keys($columns) as $key)
                    <td class="num mono">{{ number_format($r['amounts'][$key], 2) }}</td>
                @endforeach
            </tr>
        @endforeach
        <tr class="total">
            <td colspan="{{ $refLabel ? 4 : 3 }}">Total</td>
            @foreach (array_keys($columns) as $key)
                <td class="num mono">{{ number_format($totals[$key], 2) }}</td>
            @endforeach
        </tr>
    </tbody>
</table>
</body>
</html>
