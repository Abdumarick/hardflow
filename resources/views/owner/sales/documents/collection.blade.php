<div class="notice">
    @unless($pdf)<span id="preview-label">{{ __('printing.preview') }} · </span>@endunless
    <span id="reprint" @if(empty($reprint)) hidden @endif>{{ __('printing.reprint') }} · </span>
    {{ $checklist['reference'] }} · {{ __('printing.store_copy') }}
</div>
<p class="warning">{{ $checklist['completed'] ? __('printing.already_released') : __('printing.check_only') }}</p>
@if($checklist['completed'])
    <p>{{ __('printing.collected_on') }} {{ $checklist['release']->confirmed_at?->timezone($business->timezone)->format('d M Y H:i') }}</p>
@endif
<p class="subset" @if(empty($partialOrder)) hidden @endif>{{ __('printing.subset') }}</p>
@php
    $columns = ['ordered' => __('printing.ordered'), 'previous' => __('printing.previous'),
        'collect' => __('printing.'.($checklist['completed'] ? 'collected' : 'collect')), 'remaining' => __('printing.remaining')];
@endphp
@if($thermal)
    @include('owner.sales.documents.thermal-items', ['rows'=>$checklist['rows'], 'labels'=>array_values($columns)])
@else
<table>
    <thead><tr><th>{{ __('sales.item') }}</th>@foreach($columns as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
    <tbody>
        @foreach($checklist['rows'] as $index => $row)
            <tr data-choice="{{ $index }}">
                <td><span class="box"></span><strong>{{ $row['name'] }}</strong><small>{{ $row['sku'] }} · {{ $row['unit'] }}</small></td>
                @foreach($columns as $key => $label)
                    <td data-label="{{ $label }}" @class(['emphasis' => $key === 'collect'])>{{ $qty($row[$key]) }}</td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
@endif
<div class="verification">
    <a id="stock-qr" href="{{ route('owner.stock.show', $sale) }}" aria-label="{{ __('stock.scan') }}">@if($pdf)<img src="{{ \App\Support\DocumentPdf::qr(route('owner.stock.show', $sale)) }}" alt="">@endif</a>
    <div><strong>{{ __('stock.scan') }}</strong><small>{{ __('printing.staff_only') }}</small>{{ $sale->sale_number }}</div>
</div>
<div class="signatures">
    <div>{{ __('printing.location') }} · {{ $branch->name }}</div>
    @foreach(['collector','vehicle','remarks','store_signature','customer_signature'] as $key)
        <div class="line">{{ __('printing.'.$key) }}</div>
    @endforeach
</div>
