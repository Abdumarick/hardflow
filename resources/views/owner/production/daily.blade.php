@php
    $siteId = old('site_id', $activeSites->contains('id', $lastBatch?->site_id) ? $lastBatch->site_id : ($activeSites->count() === 1 ? $activeSites->first()->id : ''));
    $productId = old('produced') !== null ? old('product_id') : ($products->contains('id', $lastBatch?->product_id) ? $lastBatch->product_id : ($products->count() === 1 ? $products->first()->id : ''));
@endphp
<section class="{{ $panel }} border-t-4 border-t-blue-600"
         x-data="{ site: @js((string) $siteId), product: @js((string) $productId), totals: @js($todayTotals), get daily() { return this.totals[this.site + '-' + this.product] || [0, 0] } }">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-lg font-bold">{{ __('production.daily') }}</h2>
        <span class="text-sm font-semibold text-slate-500">{{ \Carbon\Carbon::parse($today)->format('d M Y') }}</span>
    </div>
    <form method="POST" action="{{ route('owner.production.batches.store') }}" class="mt-3 space-y-3">
        @csrf
        <input type="hidden" name="branch_id" value="{{ $branch->id }}">
        <input type="hidden" name="request_id" value="{{ \Illuminate\Support\Str::uuid() }}">
        <div class="grid items-end gap-3 text-sm font-semibold text-slate-700 sm:grid-cols-2 xl:grid-cols-[1fr_1.25fr_0.75fr_auto]">
            <label>{{ __('production.site') }}
                <select name="site_id" x-model="site" required class="{{ $field }}">
                    <option value="">{{ __('production.choose') }}</option>
                    @foreach($activeSites as $site)
                        <option value="{{ $site->id }}" @selected($siteId == $site->id)>{{ $site->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>{{ __('production.block_type') }}
                <select name="product_id" x-model="product" required class="{{ $field }}">
                    <option value="">{{ __('production.choose') }}</option>
                    @foreach($products as $product)
                        <option value="{{ $product->id }}" @selected($productId == $product->id)>{{ $product->name }} · {{ $product->sku }} ({{ $product->productUnits->first()?->unit?->symbol }})</option>
                    @endforeach
                </select>
            </label>
            <label>{{ __('production.produced') }}
                <input name="produced" type="number" inputmode="numeric" step="1" min="1" max="999999999" required
                       value="{{ old('produced') }}" placeholder="0" class="{{ $field }} tabular-nums">
            </label>
            <button type="submit" class="{{ $primary }} min-h-10">+ {{ __('production.add_blocks') }}</button>
        </div>
        <div x-cloak x-show="site && product" class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg bg-blue-50 px-3 py-2 text-sm text-blue-900" aria-live="polite">
            <span>{{ __('production.today_output') }} <strong x-text="daily[0].toLocaleString()"></strong></span>
            <span>{{ __('production.damaged') }} <strong x-text="daily[1].toLocaleString()"></strong></span>
        </div>
        <details @if(old('damaged') || old('produced_on') || $errors->has('produced_on') || $errors->has('damaged')) open @endif>
            <summary class="cursor-pointer text-sm font-semibold text-blue-700">{{ __('production.more_details') }}</summary>
            <div class="mt-3 grid gap-3 text-sm font-semibold text-slate-700 sm:grid-cols-3">
                <label>{{ __('production.produced_on') }}
                    <input name="produced_on" type="date" max="{{ $today }}" value="{{ old('produced_on', $today) }}" class="{{ $field }}">
                </label>
                <label>{{ __('production.damaged_in_total') }}
                    <input name="damaged" type="number" inputmode="numeric" step="1" min="0" value="{{ old('damaged', 0) }}" class="{{ $field }}">
                </label>
                <label>{{ __('production.note') }}
                    <input name="note" maxlength="255" value="{{ old('produced_on') ? old('note') : '' }}" class="{{ $field }}">
                </label>
            </div>
        </details>
        <p class="text-xs text-slate-500">{{ __('production.daily_help') }}</p>
    </form>
</section>
