<div id="order-alerts" data-url="{{ route('owner.stock.alerts',['audience'=>$audience]) }}" role="status" hidden
     class="mb-3 rounded-xl border border-blue-200 bg-blue-50 px-3 py-2 text-sm font-semibold text-blue-900">
    <a target="_blank" rel="noopener" class="underline"></a>
    <button type="button" class="ml-3 rounded-lg border border-blue-200 bg-white px-3 py-1 text-xs">{{ __('stock.dismiss') }}</button>
</div>
