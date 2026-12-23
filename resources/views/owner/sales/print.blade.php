<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $documentNumber }}</title>
    <style>body{font-family:Arial,sans-serif;color:#0f172a;max-width:850px;margin:40px auto;padding:24px}header{display:flex;justify-content:space-between;border-bottom:3px solid #1d4ed8;padding-bottom:20px}h1{margin:0;font-size:27px}.platform{margin:4px 0 0;color:#64748b;font-size:10px;font-weight:700;letter-spacing:.08em;text-transform:uppercase}table{width:100%;border-collapse:collapse;margin-top:28px}th,td{padding:12px;border-bottom:1px solid #e2e8f0;text-align:left}.right{text-align:right}@media print{button{display:none}body{margin:0}}</style>
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <style>
        body { margin: 16px auto; padding: 12px; font-size: 14px }
        header { padding-bottom: 8px }
        h2, h3, p { margin: 5px 0 }
        table { margin-top: 10px }
        th, td { padding: 5px; overflow-wrap: anywhere }
        tr { break-inside: avoid }
        .actions > * { background: #1d4ed8; color: white; padding: 9px 12px; border: 0; border-radius: 6px; cursor: pointer; text-decoration: none; font: bold 13px Arial }
        @media print { .actions { display: none } }
        @if($pdf ?? false)
            body { margin: 0; font: 9pt "DejaVu Sans", sans-serif }
            header { display: table; width: 100%; table-layout: fixed }
            header > div { display: table-cell }
            table { table-layout: fixed; word-wrap: break-word }
        @endif
    </style>
</head>
<body>
    @php($documentBusiness = $document->branch->business)
    <header><div><h1>{{ $documentBusiness->name }}</h1><p class="platform">HardFlow</p></div><div class="right"><h2>{{ $kind }}</h2><strong>{{ $documentNumber }}</strong><p>{{ $documentDate->format('d M Y') }}</p></div></header>
    <section><h3>{{ __('sales.customer') }}</h3><p>{{ $document->customer?->name ?? $document->walk_in_name ?? __('sales.walk_in_customer_lower') }}<br>{{ $document->customer?->phone ?? $document->walk_in_phone }}</p></section>
    <table>
        <thead><tr><th>{{ __('sales.item') }}</th><th>{{ __('sales.qty') }}</th><th>{{ __('sales.unit_price') }}</th><th class="right">{{ __('sales.total') }}</th></tr></thead>
        <tbody>@foreach($document->items as $item)<tr><td>{{ $item->product->name }}</td><td>{{ rtrim(rtrim((string) $item->quantity, '0'), '.') }} {{ $item->productUnit->unit->symbol }}</td><td>{{ number_format((float) $item->applied_unit_price, 2) }}</td><td class="right">{{ number_format((float) $item->line_total, 2) }}</td></tr>@endforeach</tbody>
    </table>
    <h2 class="right">{{ __('sales.total') }}: {{ $documentBusiness->currency }} {{ number_format((float) $document->total_amount, 2) }}</h2>
    @unless($pdf ?? false)
        <div class="actions">
            <button onclick="window.print()">{{ __('sales.print') }}</button>
            <a href="{{ request()->fullUrlWithQuery(['download'=>1]) }}">{{ __('printing.download') }}</a>
        </div>
    @endunless
</body>
</html>
