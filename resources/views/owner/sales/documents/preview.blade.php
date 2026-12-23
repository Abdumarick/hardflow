<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    @unless($pdf ?? false)<meta name="csrf-token" content="{{ csrf_token() }}">@endunless
    <title>{{ __('printing.'.$kind) }} · {{ $sale?->sale_number ?? $business->name }}</title>
    @if($pdf ?? false)
        @include('owner.sales.documents.pdf-styles')
    @else
        <link rel="stylesheet" href="{{ \App\Http\Controllers\DocumentAssetController::url('layout') }}">
        <style id="paper-rule">@page {size: A4; margin: 9mm}</style>
    @endif
</head>
@php
    $settings = $business->settings()->whereIn('key', ['receipt_footer','logo_path'])->get()->pluck('value','key');
    $logo = $settings->get('logo_path');
    $pdf = $pdf ?? false;
    $thermal = $thermal ?? false;
    $qty = fn ($amount) => rtrim(rtrim(number_format((float) $amount, 4, '.', ''), '0'), '.');
    $money = fn ($amount) => number_format((float) $amount, 2);
    $selection = $checklist['rows'] ?? ($kind === 'order' ? $lines : []);
    $sheets = $kind === 'copies' ? ['receipt', 'collection'] : [$kind];
@endphp
<body data-paper="a4" data-error="{{ __('printing.print_error') }}">
    @unless($pdf)
    <aside class="controls">
        <div class="actions">
            <strong>{{ __('printing.'.$kind) }}</strong>
            <label>{{ __('printing.paper') }}
                <select id="paper"><option value="a4">A4</option><option value="thermal">80 mm</option></select>
            </label>
            <button type="button" id="print-action">{{ __('printing.print') }}</button>
            <button type="button" id="download-action"
                    data-url="{{ $sale ? route('owner.sales.documents.download', ['sale'=>$sale,'kind'=>$kind]) : route('owner.sales.cart-preview') }}"
                    data-cart="{{ json_encode($cart ?? []) }}" data-error="{{ __('printing.download_error') }}">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 15v5h16v-5"/></svg>
                {{ __('printing.download') }}
            </button>
        </div>
        @if($selection)
            <details>
                <summary>{{ __('printing.select') }} · <span id="count">{{ count($selection) }}</span> / {{ count($selection) }}</summary>
                <div class="choices">
                    <label><input type="checkbox" id="select-all" checked> {{ __('sales.all') }}</label>
                    @foreach($selection as $index => $row)
                        <label><input type="checkbox" checked class="pick" value="{{ $row['id'] ?? $index }}" data-index="{{ $index }}"
                                      @if(!empty($reviewId)) data-stamp="{{ $row['stamp'] }}" @endif>
                            {{ $row['name'] }} · {{ $row['sku'] }} · {{ $qty($row['collect'] ?? $row['qty']) }} {{ $row['unit'] }}
                        </label>
                    @endforeach
                </div>
            </details>
        @endif
        @if(!empty($reviewId))
            <dialog id="review-confirm" data-review="{{ $reviewId }}" aria-labelledby="review-question">
                <h3 id="review-question">{{ __('printing.print_question') }} (<span id="review-count"></span>)</h3>
                <div class="actions">
                    <button type="button" id="review-no" autofocus>{{ __('printing.not_printed') }}</button>
                    <button type="button" id="review-yes">{{ __('printing.mark_printed') }}</button>
                </div>
            </dialog>
        @endif
        @if($checklist)
            <p>{{ __('printing.selection_note') }}</p>
            <div id="collection-data" data-url="{{ route('owner.sales.collection-prints', $sale) }}"
                 data-reference="{{ $checklist['reference'] }}" data-release="{{ $checklist['release']?->public_id }}"
                 data-completed="{{ (int) $checklist['completed'] }}"></div>
        @endif
        <p role="alert" id="error" hidden></p>
    </aside>
    @endunless
    @foreach($sheets as $sheet)
        <main class="sheet {{ $sheet }}">
            <header>
                <div class="identity">
                    @if($logo && (!$pdf || \Illuminate\Support\Facades\Storage::disk('public')->exists($logo)))
                        <img class="logo" src="{{ $pdf ? \Illuminate\Support\Facades\Storage::disk('public')->path($logo) : \Illuminate\Support\Facades\Storage::disk('public')->url($logo) }}" alt="">
                    @else
                        <span class="monogram">{{ mb_strtoupper(mb_substr($business->name, 0, 1)) }}</span>
                    @endif
                    <div>
                        <h1>{{ $business->name }}</h1>
                        <strong>{{ $branch->name }}</strong>
                        <div>{{ $branch->address ?: $business->address }}</div>
                        <div>{{ $branch->phone ?: $business->phone }} {{ $business->email }}</div>
                        @if($business->tin)<div>TIN {{ $business->tin }}</div>@endif
                    </div>
                </div>
                <div class="heading">
                    <h2>{{ __('printing.'.$sheet) }}</h2>
                    <strong>{{ $sale?->sale_number ?? __('printing.cart') }}</strong>
                    <div>{{ $date }}</div>
                    @if($sheet === 'invoice' && $sale->due_date)<div>{{ __('printing.due') }} {{ $sale->due_date->format('d M Y') }}</div>@endif
                </div>
            </header>
            <div class="parties">
                <div><small>{{ __('sales.customer') }}</small><strong>{{ $customerName }}</strong> {{ $customerPhone }}</div>
                <div><small>{{ __('printing.seller') }}</small>{{ $seller }}</div>
            </div>
            @if($sheet === 'collection')
                @include('owner.sales.documents.collection')
            @else
                @include('owner.sales.documents.customer')
            @endif
            <footer>{{ $business->name }} · {{ $branch->name }} · {{ $sale?->sale_number ?? __('printing.cart') }}</footer>
        </main>
    @endforeach
    @unless($pdf)
    @if($checklist || in_array('receipt', $sheets, true))
        <script data-cfasync="false" src="{{ \App\Http\Controllers\DocumentAssetController::url('qr') }}"></script>
    @endif
    <script data-cfasync="false" src="{{ \App\Http\Controllers\DocumentAssetController::url('documents') }}"></script>
    @endunless
</body>
</html>
