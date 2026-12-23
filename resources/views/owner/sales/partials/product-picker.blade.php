<div class="flex min-h-0 min-w-0 flex-col border-b lg:col-span-3 lg:border-b-0 lg:border-r">
    <div class="space-y-2 border-b p-3">
        <div class="flex items-center gap-2">
            <input id="product-quick-search" x-model="search" type="search" autocomplete="off" @keydown.enter.stop.prevent
                   class="min-w-0 flex-1 rounded-lg border-slate-200 text-sm" aria-label="{{ __('sales.search') }}" placeholder="{{ __('sales.search') }}">
            <div class="flex shrink-0 rounded-lg border p-1 text-xs font-bold">
                @foreach(['cards', 'list'] as $view)
                    <button type="button" @click="productView='{{ $view }}'" :aria-pressed="productView==='{{ $view }}'"
                            :class="productView==='{{ $view }}' ? 'bg-blue-700 text-white' : 'text-slate-600'"
                            class="rounded px-2 py-1">{{ __('sales.'.$view) }}</button>
                @endforeach
            </div>
        </div>
        <div class="flex max-h-36 flex-wrap gap-1.5 overflow-y-auto" role="group" aria-label="{{ __('catalogue.category') }}">
            <button type="button" @click="category=null" :aria-pressed="category===null"
                    :class="category===null ? 'bg-blue-700 text-white' : 'bg-slate-100 text-slate-700'"
                    class="rounded-full px-3 py-1.5 text-xs font-semibold">{{ __('sales.all') }}</button>
            @foreach($categories as $categoryId => $label)
                <button type="button" @click="category={{ $categoryId }}" :aria-pressed="category==={{ $categoryId }}"
                        :class="category==={{ $categoryId }} ? 'bg-blue-700 text-white' : 'bg-slate-100 text-slate-700'"
                        class="max-w-full break-words rounded-full px-3 py-1.5 text-xs font-semibold">{{ $label }}</button>
            @endforeach
        </div>
        <div class="flex items-center justify-between gap-2 text-xs text-slate-500">
            <span aria-live="polite" x-text="@js(__('sales.results', ['count' => '__N__'])).replace('__N__',filteredProducts.length)"></span>
            <button type="button" x-show="category!==null || search.length" x-cloak @click="category=null; search=''"
                    class="font-semibold text-blue-700">{{ __('sales.clear_filters') }}</button>
        </div>
    </div>
    <div class="min-h-0 flex-1 overflow-y-auto p-3" x-cloak>
        <div :class="productView==='cards' ? 'grid grid-cols-2 gap-2 sm:grid-cols-3 2xl:grid-cols-4' : 'space-y-1'">
            <template x-for="product in filteredProducts" :key="product.id">
                <article class="flex min-w-0 rounded-xl border p-3 text-left transition hover:border-blue-300 hover:bg-blue-50"
                         :class="productView==='cards' ? 'flex-col' : 'items-center gap-3'">
                    <div class="flex shrink-0 items-center justify-center overflow-hidden rounded-lg bg-slate-100 text-xl text-slate-400"
                         :class="productView==='cards' ? 'mb-2 aspect-[4/2] w-full' : 'h-11 w-11'">
                        <template x-if="product.image_url"><img :src="product.image_url" :alt="product.name" loading="lazy" class="h-full w-full object-cover"></template>
                        <span x-show="!product.image_url" aria-hidden="true">▦</span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <h3 class="break-words text-xs font-bold text-slate-950" x-text="product.name"></h3>
                        <p class="mt-1 break-all font-mono text-[10px] text-slate-500" x-text="product.sku+' · '+product.unit"></p>
                        <div class="mt-2 flex flex-wrap items-center justify-between gap-1">
                            <span x-show="product.price_level_id !== null" class="text-xs font-bold text-blue-700" x-text="priceText(product.price)"></span>
                            <span x-show="product.price_level_id === null" class="text-xs font-bold text-amber-800">{{ __('sales.no_price') }}</span>
                            <span class="rounded-full px-2 py-1 text-[10px] font-bold" :class="product.stock<=10 ? 'bg-amber-50 text-amber-800' : 'bg-emerald-50 text-emerald-800'">
                                {{ __('sales.store_stock') }} <span x-text="product.stock"></span>
                            </span>
                        </div>
                        <p x-show="product.site_stock>0 || product.curing>0" class="mt-1 text-[11px] text-slate-600">
                            {{ __('sales.site_ready') }} <span x-text="product.site_stock"></span> · {{ __('production.curing_now') }} <span x-text="product.curing"></span>
                        </p>
                        <p x-show="product.stock<=0 && product.site_stock>0" class="mt-1 text-[11px] text-amber-800">{{ __('sales.transfer_first') }}</p>
                    </div>
                    <div :class="productView==='cards' ? 'mt-3 w-full' : 'w-24 shrink-0 sm:w-32'">
                        <button type="button" x-show="product.price_level_id !== null" @click="add(product)" :disabled="product.stock<=0"
                                class="w-full rounded-lg bg-blue-700 px-2 py-2 text-xs font-bold text-white disabled:bg-slate-200 disabled:text-slate-600"
                                x-text="product.stock>0 ? @js(__('sales.add_cart')) : @js(__('sales.out_of_stock'))"></button>
                        @if($canSetPrice)
                            <button type="button" x-show="product.price_level_id === null" @click="openPrice(product)"
                                    class="w-full rounded-lg border border-blue-200 bg-blue-50 px-2 py-2 text-xs font-bold text-blue-800">{{ __('sales.set_price') }}</button>
                        @else
                            <p x-show="product.price_level_id === null" class="text-xs text-slate-600">{{ __('sales.ask_price') }}</p>
                        @endif
                    </div>
                </article>
            </template>
        </div>
        <p x-show="filteredProducts.length===0" class="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">{{ __('sales.no_matches') }}</p>
    </div>
    @if($canSetPrice)
        <dialog x-ref="priceDialog" aria-labelledby="initial-price-title" class="m-auto w-full max-w-md rounded-xl p-5 shadow-xl backdrop:bg-slate-900/50">
            <form method="POST" @submit.prevent="savePrice($el)" class="space-y-4 text-sm">
                @csrf
                <h2 id="initial-price-title" class="text-lg font-bold">{{ __('sales.set_price') }}</h2>
                <p class="font-semibold" x-text="pricingProduct?.name + ' · ' + pricingProduct?.unit"></p>
                <p class="text-slate-600">{{ __('sales.price_scope') }}</p>
                <input type="hidden" name="branch_id" value="{{ $branch->id }}">
                <input type="hidden" name="product_unit_id" :value="pricingProduct?.product_unit_id">
                <label class="block font-semibold">{{ __('sales.price_level') }}
                    <select name="price_level_id" class="mt-1 block w-full rounded-lg border-slate-200 text-sm" required>
                        @foreach($posLevels as $level)<option value="{{ $level->id }}">{{ $level->name }}</option>@endforeach
                    </select>
                </label>
                <label class="block font-semibold">{{ __('sales.unit_price_cart') }} ({{ $business->currency }})
                    <input x-ref="initialAmount" name="amount" type="number" min="0.01" step="0.01" autofocus required class="mt-1 block w-full rounded-lg border-slate-200">
                </label>
                <p x-show="pricingProduct?.minimum_price > 0" class="text-xs text-slate-600">{{ __('sales.minimum_price') }} <strong x-text="priceText(pricingProduct?.minimum_price)"></strong></p>
                <p x-show="priceError" x-text="priceError" role="alert" class="text-rose-700"></p>
                <div class="flex justify-end gap-2">
                    <button type="button" @click="$refs.priceDialog.close()" :disabled="savingPrice" class="rounded-lg border px-4 py-2">{{ __('production.close') }}</button>
                    <button :disabled="savingPrice" class="rounded-lg bg-blue-700 px-4 py-2 font-bold text-white disabled:opacity-50">{{ __('catalogue.save_price') }}</button>
                </div>
            </form>
        </dialog>
    @endif
</div>
