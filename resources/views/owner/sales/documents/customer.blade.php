@php
    $order = $sheet === 'order';
    $draft = $order || $sale?->status === \App\Enums\SaleStatus::Draft;
    $subtotal = collect($lines)->reduce(fn ($sum, $row) => bcadd($sum, bcadd($row['total'], $row['discount'], 2), 2), '0');
    $discount = collect($lines)->reduce(fn ($sum, $row) => bcadd($sum, $row['discount'], 2), '0');
@endphp
<div class="notice">
    @if($draft)
        {{ __('printing.unpaid_order') }}
    @else
        {{ __('printing.'.$sale->payment_status->value) }}
        @if($kind === 'copies') · {{ __('printing.customer_copy') }} @endif
    @endif
</div>
@if($order)
    <p class="subset" data-partial="{{ (int) ($partialOrder ?? false) }}" @if(empty($partialOrder)) hidden @endif>{{ __('printing.subset') }}</p>
@endif
@if($thermal)
    @include('owner.sales.documents.thermal-items', ['rows'=>$lines, 'labels'=>[__('sales.qty'),__('sales.unit_price'),__('sales.discounts'),__('sales.total')]])
@else
<table>
    <thead><tr>
        <th>{{ __('sales.item') }}</th><th>{{ __('sales.qty') }}</th><th>{{ __('sales.unit_price') }}</th>
        <th>{{ __('sales.discounts') }}</th><th>{{ __('sales.total') }}</th>
    </tr></thead>
    <tbody>
        @foreach($lines as $index => $row)
            <tr @if($order) data-choice="{{ $index }}" data-net="{{ $row['total'] }}" data-discount="{{ $row['discount'] }}" @endif>
                <td>@if($order)<span class="box"></span>@endif<strong>{{ $row['name'] }}</strong><small>{{ $row['sku'] }}</small></td>
                <td data-label="{{ __('sales.qty') }}">{{ $qty($row['qty']) }} {{ $row['unit'] }}</td>
                <td data-label="{{ __('sales.unit_price') }}">{{ $money($row['price']) }}</td>
                <td data-label="{{ __('sales.discounts') }}">{{ $money($row['discount']) }}</td>
                <td data-label="{{ __('sales.total') }}"><strong>{{ $money($row['total']) }}</strong></td>
            </tr>
        @endforeach
    </tbody>
</table>
@endif
<div class="totals">
    <div><span>{{ __('sales.subtotal') }}</span><span>{{ $business->currency }} <b data-sum="gross">{{ $money($subtotal) }}</b></span></div>
    <div><span>{{ __('sales.discounts') }}</span><span>− {{ $business->currency }} <b data-sum="discount">{{ $money($discount) }}</b></span></div>
    <div class="total"><span>{{ __('sales.total') }}</span><span>{{ $business->currency }} <b data-sum="net">{{ $money(bcsub($subtotal, $discount, 2)) }}</b></span></div>
    @unless($draft)
        <div><span>{{ __('printing.amount_paid') }}</span><strong>{{ $business->currency }} {{ $money($paid) }}</strong></div>
        <div><span>{{ __('sales.balance_due') }}</span><strong>{{ $business->currency }} {{ $money($balance) }}</strong></div>
    @endunless
</div>
@if($order)
    <div class="signatures">
        <div><span class="box"></span>{{ __('printing.checked') }}</div>
        <div class="line">{{ __('printing.customer_signature') }}</div>
        <div class="line">{{ __('printing.changes') }}</div>
    </div>
@else
    @if($allocations->isNotEmpty())
        <section class="payments">
            <h3>{{ __('printing.payments') }}</h3>
            @foreach($allocations as $allocation)
                <div class="payment">
                    <div>{{ $allocation->payment->account->method->name }} · {{ $allocation->payment->payment_number }}
                        @if($allocation->payment->external_reference)<small>{{ __('printing.reference') }} {{ $allocation->payment->external_reference }}</small>@endif
                    </div>
                    <strong>{{ $business->currency }} {{ $money($allocation->amount) }}</strong>
                </div>
            @endforeach
        </section>
    @endif
    @if($sheet === 'receipt')
        <div class="verification">
            <a id="qr" href="{{ route('owner.sales.show', $sale) }}" aria-label="{{ __('printing.verify') }}">@if($pdf)<img src="{{ \App\Support\DocumentPdf::qr(route('owner.sales.show', $sale)) }}" alt="">@endif</a>
            <div><strong>{{ __('printing.verify') }}</strong><small>{{ __('printing.staff_only') }}</small>{{ $sale->sale_number }}</div>
        </div>
    @endif
    @if($settings->get('receipt_footer'))<p class="note">{{ $settings->get('receipt_footer') }}</p>@endif
@endif
