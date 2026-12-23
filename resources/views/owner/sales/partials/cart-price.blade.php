<div class="mt-2 flex flex-wrap items-center gap-2">
    <label class="flex min-w-0 flex-1 items-center gap-2 text-xs font-semibold text-slate-600">
        <span class="shrink-0">{{ __('sales.unit_price_cart') }} ({{ $business->currency }})</span>
        <input type="number" min="0" step="0.01" required x-model.number="item.price"
               @readonly(!$canOverridePrice) @input="clearMinimumReason(item)"
               class="cart-number w-full min-w-0 rounded border-slate-200 py-1 text-right read-only:bg-slate-50">
    </label>
</div>
<div x-show="belowCost(item)" :data-below-cost="belowCost(item) ? 'yes' : 'no'" x-cloak
     class="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-950" tabindex="-1">
    <p class="font-semibold">{{ __('sales.price_too_low') }}</p>
    <p x-show="item.minimum_price != null" class="mt-1">
        {{ __('sales.minimum_price') }} <strong x-text="money(item.minimum_price)"></strong>
    </p>
    @if($canOverridePrice)
        <button type="button" x-show="item.minimum_price != null" @click="useMinimum(item)"
                class="mt-2 rounded-md bg-amber-900 px-3 py-2 font-bold text-white">
            <span x-show="!Number(item.adjustmentValue)">{{ __('sales.use_minimum') }}</span>
            <span x-show="Number(item.adjustmentValue) && item.price >= item.minimum_price">{{ __('sales.clear_discount') }}</span>
            <span x-show="Number(item.adjustmentValue) && item.price < item.minimum_price">{{ __('sales.reset_price') }}</span>
        </button>
    @else
        <p class="mt-1">{{ __('sales.ask_price_manager') }}</p>
    @endif
</div>
