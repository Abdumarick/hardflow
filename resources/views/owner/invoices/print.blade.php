<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Invoice {{ $sale->sale_number }}</title>
    @unless($pdf ?? false)
        @vite(['resources/css/app.css'])
    @endunless
    <style>
        @page { margin: 9mm }
        body { background: white }
        .print-wrap td, .print-wrap th { padding: 5px 7px }
        .print-wrap tr { break-inside: avoid }
        .print-wrap .grid, .print-wrap .pb-6 { padding-top: 10px; padding-bottom: 10px; margin-bottom: 8px }
        @media print {
            .actions { display: none }
            body, .print-wrap { max-width: none; padding: 0 !important }
            .print-wrap table { min-width: 0 }
            .print-wrap .overflow-x-auto { overflow: visible }
        }
        @if($pdf ?? false)
            body { margin: 0; color: #1e293b; font: {{ $template === 'compact' ? '8pt' : '9pt' }} "DejaVu Sans"; word-wrap: break-word }
            p { margin: 0 }
            .text-2xl, .text-xl { font-size: 14pt }
            .font-black, .font-bold, .font-semibold { font-weight: bold }
            .text-slate-500, .text-slate-600 { color: #475569 }
            .text-emerald-600 { color: #047857 }
            .text-red-600 { color: #b91c1c }
            .block { display: block }
            .bg-slate-950, .bg-blue-700 { background: #172554; color: white }
            .bg-slate-100 { background: #f1f5f9 }
            .text-right, .justify-between > :last-child { text-align: right }
            .grid, .flex { display: table; width: 100%; table-layout: fixed }
            .grid > div, .flex > * { display: table-cell; vertical-align: top; padding: 2pt }
            .border-b, .border-y { border-bottom: 1pt solid #1e40af }
            .max-w-sm { width: 90mm; margin-left: auto; page-break-inside: avoid }
            table { width: 100%; table-layout: fixed; border-collapse: collapse }
            th:first-child, td:first-child { width: 28%; text-align: left }
            td { border-bottom: .5pt solid #cbd5e1 }
            .ml-1 { margin-left: 3pt }
            .border-t { border-top: .5pt solid #cbd5e1 }
        @endif
    </style>
</head>
<body class="bg-white p-3 sm:p-8">
    <div class="print-wrap mx-auto max-w-6xl">
        @unless($pdf ?? false)
            <div class="actions mb-4 flex flex-wrap justify-end gap-2">
                <button onclick="window.print()" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-bold text-white">Print / Save as PDF</button>
                <a href="{{ request()->fullUrlWithQuery(['download'=>1]) }}" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-bold text-white">{{ __('printing.download') }}</a>
            </div>
        @endunless
        <x-invoice.document :sale="$sale" :business="$business" :branch="$branch" :accounts="$accounts" :template="$template" />
    </div>
</body>
</html>
