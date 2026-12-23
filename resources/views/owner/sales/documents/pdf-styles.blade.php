<style>
    @page { margin: {{ $thermal ? '3mm' : '9mm' }} }
    body { margin: 0; color: #111827; font: {{ $thermal ? '8pt' : '9pt' }}/1.15 "DejaVu Sans", sans-serif; word-wrap: break-word }
    [hidden] { display: none }
    .sheet + .sheet { page-break-before: always }
    header { border-bottom: 1pt solid #1e40af; padding-bottom: 4pt }
    h1, h2, h3, p { margin: 0 0 2pt }
    h1, h2 { font-size: {{ $thermal ? '11pt' : '14pt' }} }
    h2, .monogram { color: #1e40af }
    h3 { font-size: 1.05em; page-break-after: avoid }
    .logo, .monogram { float: left; width: 9mm; height: 9mm; margin-right: 2mm }
    .monogram { font-size: 16pt; text-align: center; border: 1pt solid #1e40af }
    .identity > div { margin-left: 12mm }
    small { font-size: .88em; color: #475569; display: block }
    .parties, .totals > div, .payment, .verification { display: table; width: 100%; table-layout: fixed }
    .parties > div, .totals > div > *, .payment > *, .verification > * { display: table-cell; vertical-align: middle }
    .parties > div { padding: 4pt 0 }
    .parties > div:last-child, .totals > div > :last-child, .payment > strong { text-align: right }
    .notice, .subset, .warning { text-align: center; font-weight: bold; padding: 2pt; page-break-after: avoid }
    .notice { border: .6pt solid }
    table { table-layout: fixed; width: 100%; border-collapse: collapse; margin: 4pt 0; font-size: .95em }
    td, th { border-bottom: .5pt solid #cbd5e1; padding: 1.3pt 2.5pt; text-align: right; vertical-align: top }
    th { border-color: #334155 }
    td:first-child, th:first-child { width: 34%; text-align: left }
    td small { display: inline; margin-left: 3pt }
    .roll-item { margin: 2pt 0; border-bottom: .5pt dashed; page-break-inside: avoid }
    .roll-item td { width: auto; border: none; padding: 1pt 0 }
    .box { display: inline-block; width: 3.5mm; height: 3.5mm; border: .6pt solid; margin-right: 3pt; vertical-align: middle }
    .totals, .verification, .signatures, .payment { page-break-inside: avoid }
    .totals > div > *, .payment > * { padding: 1pt 0 }
    .total { border-top: .7pt solid; border-bottom: .7pt solid; font-size: 1.05em }
    .total, .emphasis { font-weight: bold }
    .signatures, .payments, .verification, footer { border-top: .5pt dashed #64748b; margin-top: 5pt; padding-top: 3pt }
    .line { padding-top: 10pt; border-bottom: .5pt dotted }
    .verification a { width: 26mm }
    .verification img { width: 24mm; height: 24mm }
    footer, .note { text-align: center; white-space: pre-line; font-size: .9em }
    @unless($thermal)
        header { display: table; width: 100%; table-layout: fixed }
        .identity, .heading { display: table-cell; vertical-align: top }
        .heading { width: 38%; text-align: right }
        .totals { width: 90mm; margin-left: auto }
    @endunless
</style>
