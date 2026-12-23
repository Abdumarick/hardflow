<x-app-layout>
    <style>
        .pos-cart .cart-number {
            appearance: textfield;
            -moz-appearance: textfield;
            padding-inline: .375rem;
            font-size: .875rem;
            font-variant-numeric: tabular-nums;
            font-weight: 600;
        }
        .pos-cart .cart-number::-webkit-inner-spin-button,
        .pos-cart .cart-number::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
        .pos-cart .cart-quantity { width: 6.5rem; }
        .pos-cart .adjustment-options { flex: 1 1 13.75rem; min-width: 0; }
        .pos-cart .adjustment-options select:first-child { flex: 1 1 6rem; }
        .pos-cart .adjustment-options select:last-child { flex: 1 1 7.25rem; }
        .pos-cart .adjustment-amount { flex: 1 1 12.5rem; min-width: 0; }
        .pos-cart .adjustment-amount input { flex: 1 1 8rem; width: 8rem; }
        .pos-cart .cart-rows {
            min-height: clamp(14rem, 30dvh, 20rem);
            max-height: 56dvh;
            overflow-y: auto;
            scrollbar-gutter: stable;
        }
        .pos-cart .cart-empty { min-height: inherit; }
        .pos-cart .cart-rows.expanded { min-height: 60dvh; max-height: 72dvh; }
        .pos-cart > :not(.cart-rows) { flex-shrink: 0; }
        @media (min-width: 1024px) {
            .mobile-pos-area .pos-cart { max-height: calc(100dvh - 1rem); overflow-y: auto; }
            .mobile-pos-area .pos-cart:has(.cart-rows.expanded) { max-height: none; }
            .pos-cart .cart-actions { padding-block: .5rem; }
            .pos-cart .cart-actions > :not([hidden]) ~ :not([hidden]) { margin-top: .45rem; }
        }
        @media (max-height: 640px) {
            .pos-cart .cart-actions { position: static; }
        }
        @media (max-width: 1023px) {
            .mobile-pos-area { overflow: visible; padding-bottom: 5.5rem; }
            .pos-cart { position: fixed; inset-inline: 0; bottom: 0; z-index: 30; max-height: 92dvh; overflow-y: auto; border-top: 1px solid #e2e8f0; background: #fff; box-shadow: 0 -10px 28px rgba(15,23,42,.14); }
            .pos-cart:not(.mobile-open) > :not(.mobile-cart-summary):not(input[type="hidden"]) { display: none; }
            .pos-cart.mobile-open { top: .75rem; left: .75rem; right: auto; bottom: auto; width: calc(100vw - 1.5rem); max-height: calc(100dvh - 1.5rem); border: 1px solid #dbeafe; border-radius: 1rem; }
            .pos-cart.mobile-open .mobile-cart-summary { position: sticky; top: 0; z-index: 2; border-bottom: 1px solid #e2e8f0; }
            .pos-product-cards button::after { content: 'Select product'; display: block; margin-top: .65rem; border-radius: .5rem; padding: .5rem; background: #1d4ed8; color: #fff; text-align: center; font-size: .72rem; font-weight: 700; }
            .pos-product-cards button:disabled::after { content: 'Out of stock'; background: #94a3b8; }
        }
    </style>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3"><div><p class="text-xs font-bold uppercase tracking-widest text-blue-700">{{ __('sales.title') }}</p><h1 class="mt-1 text-2xl font-bold">{{ __('sales.new_sale') }}</h1></div><div class="rounded-lg border bg-slate-50 px-3 py-2 text-xs text-slate-500">{{ $business->name }} · {{ $branch->name }}</div></div>
    </x-slot>

    @php
        $quotationMode = request('mode') === 'quotation';
        $posCustomers = $customers->where('is_active', true)
            ->reject(fn ($customer) => !$quotationMode && $customer->name === \App\Models\Customer::WALK_IN_NAME
                && !$customer->phone && !$customer->email && !$customer->is_credit_customer)
            ->map->only(['id', 'name', 'phone'])->values();
    @endphp
    <div class="mx-auto max-w-[1600px] px-3 py-4 sm:px-5" x-data="posWorkspace(@js($posProducts), @js($posCustomers), @js(['added' => __('sales.added'), 'notFound' => __('sales.not_found')]), @js($business->currency))" x-init="screen = @js(in_array(request('screen'), ['pos','history','fulfillment','customers'], true) ? request('screen') : 'pos')">
        @if(session('status'))<div class="mb-3 rounded-xl bg-emerald-50 p-3 text-sm font-semibold text-emerald-700">{{ session('status') }}</div>@endif
        @if($errors->any())<div class="mb-3 rounded-xl bg-rose-50 p-3 text-sm font-semibold text-rose-700">{{ $errors->first() }}</div>@endif
        @unless($quotationMode)
            @include('owner.stock.alerts',['audience'=>'seller'])
            <script data-cfasync="false" defer src="{{ \App\Http\Controllers\DocumentAssetController::url('stock') }}"></script>
        @endunless

        <div class="mb-3 flex flex-wrap items-center justify-between gap-2"><div class="flex flex-wrap gap-2"><button @click="screen='pos'" :class="screen==='pos'?'bg-blue-700 text-white':'bg-white text-slate-600'" class="rounded-lg border px-4 py-2 text-sm font-bold">{{ __('sales.new_sale') }}</button><button @click="screen='history'" :class="screen==='history'?'bg-blue-700 text-white':'bg-white text-slate-600'" class="rounded-lg border px-4 py-2 text-sm font-bold">{{ __('sales.documents') }}</button><button @click="screen='fulfillment'" :class="screen==='fulfillment'?'bg-blue-700 text-white':'bg-white text-slate-600'" class="rounded-lg border px-4 py-2 text-sm font-bold">{{ __('sales.fulfillment') }}</button><button @click="screen='customers'" :class="screen==='customers'?'bg-blue-700 text-white':'bg-white text-slate-600'" class="rounded-lg border px-4 py-2 text-sm font-bold">{{ __('sales.customers') }}</button></div><button x-show="held.length" @click="resumeHeld()" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-bold text-amber-700"><span x-text="held.length"></span> {{ __('sales.held') }}</button></div>

        <form x-show="screen==='history' || screen==='fulfillment'" x-cloak method="GET" action="{{ route('owner.sales.index') }}" class="mb-5 flex flex-wrap items-center gap-2 rounded-xl border bg-white p-3">
            <input type="hidden" name="screen" :value="screen">
            <input type="hidden" name="sales_view" :value="salesView">
            @if($salesFilter)<input type="hidden" name="sales_filter" value="{{ $salesFilter }}">@endif
            <input name="sale_search" value="{{ request('sale_search') }}" class="min-w-52 flex-1 rounded-lg border-slate-200 text-sm" placeholder="Search sale number or customer">
            <select name="sale_status" @change="$el.form.submit()" class="rounded-lg border-slate-200 text-sm"><option value="">All sale statuses</option>@foreach(['draft', 'confirmed', 'cancelled'] as $status)<option value="{{ $status }}" @selected(request('sale_status') === $status)>{{ ucfirst($status) }}</option>@endforeach</select>
            <select name="fulfillment_status" @change="$el.form.submit()" class="rounded-lg border-slate-200 text-sm"><option value="">All fulfillment statuses</option>@foreach(['on_hold', 'partially_released', 'released'] as $status)<option value="{{ $status }}" @selected(request('fulfillment_status') === $status)>{{ str($status)->replace('_', ' ')->headline() }}</option>@endforeach</select>
            <select name="per_page" @change="$el.form.submit()" class="rounded-lg border-slate-200 text-sm"><option value="6" @selected(request('per_page', 9) == 6)>6 per page</option><option value="9" @selected(request('per_page', 9) == 9)>9 per page</option><option value="12" @selected(request('per_page') == 12)>12 per page</option><option value="24" @selected(request('per_page') == 24)>24 per page</option></select>
            <div x-show="screen==='fulfillment'" class="flex rounded-lg border p-1 text-xs font-bold"><button type="button" @click="salesView='cards'" :class="salesView==='cards'?'bg-blue-700 text-white':'text-slate-500'" class="rounded px-2 py-1">Cards</button><button type="button" @click="salesView='list'" :class="salesView==='list'?'bg-blue-700 text-white':'text-slate-500'" class="rounded px-2 py-1">List</button></div>
            <button class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-bold text-white">Filter</button>
            @if($salesFilter)<a href="{{ route('owner.sales.index', ['screen' => 'history']) }}" class="rounded-lg border bg-white px-3 py-2 text-xs font-bold text-slate-600">Clear {{ $salesFilter }} filter</a>@endif
        </form>

        <section x-show="screen==='pos'">
            @unless($quotationMode)
                @include('owner.sales.documents.cart-form')
            @endunless
            <div class="mb-3 flex items-center gap-2 rounded-xl border bg-white p-2"><span class="pl-2 text-blue-700">▣</span><input x-model="barcode" @keydown.enter.prevent="scan()" class="flex-1 border-0 bg-transparent font-mono text-sm focus:ring-0" placeholder="{{ __('sales.scan_placeholder') }}"><span class="pr-2 text-xs text-slate-400" x-text="scanStatus || @js(__('sales.ready_scan'))"></span></div>
            <div class="mobile-pos-area grid min-h-[calc(100dvh-14rem)] overflow-hidden rounded-xl border bg-white lg:grid-cols-5">
                @include('owner.sales.partials.product-picker')

                <form method="POST" action="{{ $quotationMode ? route('owner.sales.quotations.store') : route('owner.sales.store') }}" @submit="checkCart($event)" x-ref="cartForm" class="pos-cart flex min-h-0 flex-col lg:col-span-2 lg:self-start lg:max-h-[calc(100dvh-6rem)]" :class="{ 'mobile-open': mobileCartOpen }">@csrf
                    <button type="button" @click="mobileCartOpen=!mobileCartOpen" class="mobile-cart-summary flex items-center justify-between gap-3 bg-white px-4 py-3 text-left lg:hidden"><div><p class="text-xs font-bold text-slate-500" x-text="cart.length + ' item' + (cart.length===1?'':'s') + ' in current sale'"></p><p class="mt-1 text-lg font-black" x-text="money(total)"></p></div><span class="rounded-lg bg-blue-700 px-4 py-2.5 text-sm font-bold text-white" x-text="mobileCartOpen ? 'Continue shopping' : 'View cart'"></span></button>
                    @if($quotationMode)<input type="hidden" name="document_type" value="quotation">@endif
                    <div class="flex items-center justify-between border-b px-4 py-3"><h2 class="text-sm font-bold">{{ $quotationMode ? __('sales.current_quotation') : __('sales.current_sale') }}</h2><div class="flex items-center gap-2"><span class="rounded bg-slate-100 px-2 py-1 text-[10px]" x-text="@js(__('sales.items_count', ['count' => '__COUNT__'])).replace('__COUNT__', cart.length)"></span><button type="button" @click="cartExpanded=!cartExpanded" class="text-xs font-bold text-slate-500" x-text="cartExpanded ? 'Compact' : 'Expand'"></button><button type="button" @click="hold()" class="text-xs font-bold text-slate-500">{{ __('sales.hold') }}</button></div></div>
                    <div class="space-y-2 border-b p-3">
                        @if($quotationMode)
                        <label for="pos-customer" class="block text-xs font-bold text-slate-600">{{ __('sales.registered_customer') }}</label>
                        <div class="relative lg:hidden"><input type="hidden" name="customer_id" x-model="customerId"><input x-model="customerSearch" @focus="customerPickerOpen=true" @input="customerPickerOpen=true; customerId=''; walkInName=customerSearch" class="w-full rounded-lg border-slate-200 text-sm" placeholder="Search customer or type walk-in name"><div x-show="customerPickerOpen" x-cloak class="absolute z-30 mt-1 max-h-52 w-full overflow-y-auto rounded-lg border bg-white shadow-lg"><button type="button" @click="customerId=''; walkInName=customerSearch; customerPickerOpen=false" class="block w-full px-3 py-3 text-left text-sm hover:bg-slate-50">Use “<span x-text="customerSearch || 'walk-in customer'"></span>” as walk-in customer</button><template x-for="customer in customers.filter(customer => customer.name.toLowerCase().includes(customerSearch.toLowerCase())).slice(0,12)" :key="customer.id"><button type="button" @click="customerId=customer.id; customerSearch=customer.name; walkInName=''; walkInPhone=''; customerPickerOpen=false" class="block w-full border-t px-3 py-3 text-left text-sm hover:bg-blue-50"><span class="font-bold" x-text="customer.name"></span><span class="ml-1 text-xs text-slate-500" x-text="customer.phone || ''"></span></button></template></div></div>
                        <select id="pos-customer" name="customer_id" x-model="customerId" :disabled="isMobile" @change="if (customerId) { walkInName = ''; walkInPhone = '' }" class="hidden w-full rounded-lg border-slate-200 text-sm lg:block">
                            <option value="">{{ __('sales.enter_customer_name') }}</option>
                            @foreach($customers->where('is_active',true) as $customer)<option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone?' · '.$customer->phone:'' }}</option>@endforeach
                        </select>
                        <div x-show="!customerId" class="grid gap-2 sm:grid-cols-2">
                            <input name="walk_in_name" x-model="walkInName" :type="isMobile ? 'hidden' : 'text'" :disabled="Boolean(customerId)" :required="!customerId && !isMobile" maxlength="255" autocomplete="name" aria-label="{{ __('sales.customer_name') }}" class="w-full rounded-lg border-slate-200 text-sm" placeholder="{{ __('sales.customer_name') }}">
                            <input name="walk_in_phone" x-model="walkInPhone" :disabled="Boolean(customerId)" maxlength="30" autocomplete="tel" aria-label="{{ __('sales.customer_phone_optional') }}" class="w-full rounded-lg border-slate-200 text-sm" placeholder="{{ __('sales.customer_phone_optional') }}">
                        </div>
                        <p class="text-[11px] text-slate-400" x-text="customerId ? @js(__('sales.registered_customer_help')) : @js(__('sales.walk_in_name_help'))"></p>
                        @else
                            @include('owner.sales.partials.sale-customer')
                        @endif
                        @if($quotationMode)<label class="block text-xs font-bold text-slate-600">{{ __('sales.valid_until') }}<input type="date" name="valid_until" value="{{ old('valid_until', now()->addDays(14)->toDateString()) }}" min="{{ now()->toDateString() }}" class="mt-1 w-full rounded-lg border-slate-200 text-sm"></label>@endif
                    </div>
                    <div x-show="shortageItems.length" x-cloak class="border-b border-rose-200 bg-rose-50 p-3 text-sm text-rose-800"><p class="font-bold">Stock warning — correct these quantities before creating the sale.</p><template x-for="item in shortageItems" :key="item.rowKey"><p class="mt-1"><span class="font-semibold" x-text="item.name"></span>: requested <span x-text="item.qty"></span>, available <span x-text="item.stock"></span> <span x-text="item.unit"></span>.</p></template></div>
                    <div class="cart-rows" :class="{ expanded: cartExpanded }"
                         x-ref="cartRows" @invalid.capture="revealInvalidRow($event)">
                        <div x-show="!cart.length" class="cart-empty flex flex-col items-center justify-center text-center"><div class="mb-2 rounded-2xl bg-slate-100 p-3 text-slate-400">◇</div><p class="text-sm font-bold">{{ __('sales.empty_cart') }}</p></div>
                        @unless($quotationMode)
                            <p x-show="remainingOnly && cart.length && !remainingToPrint.length" x-cloak role="status"
                               class="p-4 text-center text-sm font-semibold text-emerald-800">✓ {{ __('printing.all_printed') }}</p>
                        @endunless
                        <template x-for="(item,index) in cart" :key="item.rowKey">
                        <div x-show="!remainingOnly || !wasPrinted(item)" :data-cart-row="item.rowKey" class="border-b p-3">
                        <input type="hidden" :name="`items[${index}][product_unit_id]`" :value="item.product_unit_id"><input type="hidden" :name="`items[${index}][price_level_id]`" :value="item.price_level_id"><input type="hidden" :name="`items[${index}][applied_unit_price]`" :value="effectiveUnitPrice(item)"><input type="hidden" :name="`items[${index}][discount_amount]`" :value="discountAmount(item)">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-bold" x-text="item.name"></p>
                                <p class="font-mono text-[10px] text-slate-400" x-text="item.sku"></p>
                                @unless($quotationMode)
                                    <span x-show="wasPrinted(item)" x-cloak class="inline-flex rounded bg-emerald-50 px-2 py-0.5 text-xs font-bold text-emerald-800">✓ {{ __('printing.printed') }}</span>
                                    <span x-show="item.printedStamp && !wasPrinted(item)" x-cloak class="inline-flex rounded bg-amber-50 px-2 py-0.5 text-xs font-bold text-amber-900">{{ __('printing.reprint_needed') }}</span>
                                @endunless
                            </div>
                            @unless($quotationMode)
                                <label class="flex shrink-0 cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-xs font-semibold text-blue-800"
                                       :class="item.printForCheck ? 'bg-blue-100' : 'hover:bg-blue-50'">
                                    <input type="checkbox" x-model="item.printForCheck" class="h-4 w-4 rounded border-slate-400 text-blue-700"
                                           :aria-label="@js(__('printing.print_item')) + ' ' + item.name">
                                    {{ __('printing.menu') }}
                                </label>
                            @endunless
                            <button type="button" @click="remove(index)" class="text-rose-500">×</button>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-2"><button type="button" @click="item.qty=Math.max(1,item.qty-1)" class="rounded border px-2 py-1">−</button><input :name="`items[${index}][quantity]`" x-model.number="item.qty" type="number" min="1" aria-label="{{ __('sales.qty') }}" class="cart-number cart-quantity rounded border-slate-200 py-1 text-center"><button type="button" @click="item.qty++" class="rounded border px-2 py-1">+</button><select x-model.number="item.price_level_id" @change="changePrice(item, $event.target.value)" class="ml-auto rounded border-slate-200 py-1 text-xs"><template x-for="price in item.prices"><option :value="price.level_id" x-text="price.level"></option></template></select></div>
                        @include('owner.sales.partials.cart-price')
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <div class="adjustment-options flex items-center gap-1">
                                <select x-model="item.adjustmentDirection" aria-label="Price adjustment" class="rounded border-slate-200 py-1 text-xs">
                                    <option value="discount">Deduct</option>
                                    @if($canOverridePrice)<option value="increase">Add</option>@endif
                                </select>
                                <select x-model="item.adjustmentType" aria-label="Adjustment type" class="rounded border-slate-200 py-1 text-xs">
                                    <option value="percent">Percent (%)</option>
                                    <option value="amount">{{ $business->currency }}</option>
                                </select>
                            </div>
                            <div class="adjustment-amount flex items-center gap-1">
                                <button type="button" @click="changeAdjustment(item,-1)" class="shrink-0 rounded border px-2 py-1 text-sm">−</button>
                                <input x-model.number="item.adjustmentValue" type="number" min="0" step="0.01" aria-label="Adjustment value" class="cart-number rounded border-slate-200 py-1 text-center">
                                <button type="button" @click="changeAdjustment(item,1)" class="shrink-0 rounded border px-2 py-1 text-sm">+</button>
                            </div>
                        </div>
                        <input x-show="priceChanged(item)" x-model="item.overrideReason" :required="priceChanged(item)"
                               :name="`items[${index}][override_reason]`" maxlength="2000"
                               aria-label="{{ __('sales.price_reason') }}" placeholder="{{ __('sales.price_reason') }}"
                               class="mt-2 w-full rounded border-amber-200 py-1 text-xs">
                        <p class="mt-2 text-right text-sm font-bold" x-text="money(lineTotal(item))"></p></div></template></div>
                    <div class="cart-actions sticky bottom-0 z-10 space-y-3 border-t bg-white p-3 shadow-[0_-8px_20px_rgba(15,23,42,0.08)]">
                        @unless($quotationMode)
                            <div x-show="cart.length > 0" x-cloak class="flex flex-wrap items-center justify-between gap-1 text-xs font-semibold">
                                <span role="status" class="text-slate-600">
                                    <span class="text-emerald-800"><span x-text="cart.length - remainingToPrint.length"></span> {{ __('printing.printed') }}</span>
                                    · <span x-text="remainingToPrint.length"></span> {{ __('printing.to_print') }}
                                </span>
                                <button type="button" x-show="remainingOnly || remainingToPrint.length < cart.length"
                                        @click="toggleRemaining()" :aria-pressed="remainingOnly"
                                        class="rounded-lg border border-blue-200 bg-blue-50 px-2 py-1 font-bold text-blue-800">
                                    <span x-show="!remainingOnly">{{ __('printing.show_remaining') }}</span>
                                    <span x-show="remainingOnly">{{ __('printing.show_all') }} (<span x-text="cart.length"></span>)</span>
                                </button>
                                <button type="button" x-show="!remainingOnly && remainingToPrint.length && remainingToPrint.length < cart.length"
                                        @click="selectRemaining()" class="py-1 font-bold text-blue-700 underline">{{ __('printing.select_remaining') }}</button>
                            </div>
                            <div x-show="reviewItems.length > 0" x-cloak class="flex items-center gap-2">
                                <button type="submit" form="cart-review" :disabled="savingCustomer"
                                        class="flex-1 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-sm font-bold text-blue-800">
                                    <span x-show="!printSelection.length && !remainingOnly">{{ __('printing.print_order') }}</span>
                                    <span x-show="!printSelection.length && remainingOnly">{{ __('printing.print_remaining') }} (<span x-text="remainingToPrint.length"></span>)</span>
                                    <span x-show="printSelection.length">{{ __('printing.print_selected') }} (<span x-text="printSelection.length"></span>)</span>
                                </button>
                                <button type="button" x-show="printSelection.length" @click="clearPrintSelection()"
                                        class="px-2 py-2 text-xs font-semibold text-slate-600 underline">{{ __('printing.clear_selection') }}</button>
                            </div>
                        @endunless
                        <button x-show="belowCostCount > 0" x-cloak type="button" @click="reviewPrices()"
                                class="w-full rounded-lg bg-amber-50 px-3 py-2 text-left text-xs font-bold text-amber-900">
                            {{ __('sales.review_prices') }} (<span x-text="belowCostCount"></span>)
                        </button>
                        <div class="flex justify-between text-sm"><span class="text-slate-500">{{ __('sales.subtotal') }}</span><strong x-text="money(subtotal)"></strong></div><div class="flex justify-between text-sm text-emerald-600"><span>{{ __('sales.discounts') }}</span><strong x-text="'- '+money(discounts)"></strong></div><div class="flex justify-between border-t pt-2 text-lg font-bold"><span x-show="!remainingOnly">{{ __('sales.total') }}</span><span x-show="remainingOnly" x-cloak>{{ __('printing.cart_total') }}</span><span x-text="money(total)"></span></div><div class="grid grid-cols-2 gap-2"><button type="button" @click="hold()" class="min-h-12 rounded-lg border px-4 py-3 text-sm font-bold">{{ __('sales.hold_sale') }}</button><button type="submit" :disabled="cart.length === 0 || shortageItems.length > 0" class="min-h-12 rounded-lg bg-blue-700 px-4 py-3 text-sm font-bold text-white disabled:opacity-50">{{ $quotationMode ? __('sales.create_quotation') : __('sales.create_sale') }}</button></div></div>
                </form>
            </div>
        </section>

        <section x-show="screen==='history'" x-cloak class="grid gap-5 xl:grid-cols-2"><div class="space-y-3"><h2 class="font-bold">{{ $salesFilter === 'draft' ? 'Draft sales' : ($salesFilter === 'pending' ? 'Pending sales' : 'Sales') }}</h2>@forelse($sales as $sale)<article class="rounded-xl border bg-white p-4"><div class="flex flex-wrap items-start justify-between gap-3"><div><p class="font-bold">{{ $sale->sale_number }}</p><p class="mt-1 text-sm font-semibold text-slate-800">{{ $sale->customer?->name ?? $sale->walk_in_name ?? 'Walk-in customer' }}</p><p class="text-xs text-slate-500">{{ $sale->customer?->phone ?? $sale->walk_in_phone ?? 'No phone recorded' }} · {{ $sale->sale_date->format('d M Y') }}</p></div><div class="text-right"><p class="font-black">{{ $business->currency }} {{ number_format((float) $sale->total_amount, 2) }}</p><p class="mt-1 text-xs text-slate-500">{{ $sale->items->count() }} item(s)</p></div></div><div class="mt-3 flex flex-wrap gap-2"><span class="rounded-full bg-slate-100 px-2.5 py-1 text-[10px] font-bold uppercase text-slate-700">Sale: {{ $sale->status->value }}</span><span class="rounded-full bg-amber-50 px-2.5 py-1 text-[10px] font-bold uppercase text-amber-700">Payment: {{ str($sale->payment_status->value)->replace('_', ' ') }}</span><span class="rounded-full bg-blue-50 px-2.5 py-1 text-[10px] font-bold uppercase text-blue-700">Release: {{ str($sale->fulfillment_status->value)->replace('_', ' ') }}</span></div><div class="mt-3 flex flex-wrap gap-2">@if($sale->status===\App\Enums\SaleStatus::Draft)<a href="{{ route('owner.sales.show',$sale) }}" class="rounded-lg bg-slate-900 px-3 py-2 text-xs font-bold text-white">{{ __('sales.review_payment') }}</a>@endif<a data-sales-document href="{{ route('owner.sales.print',$sale) }}" class="rounded-lg bg-slate-100 px-3 py-2 text-xs font-bold">Print</a>@if($sale->status !== \App\Enums\SaleStatus::Cancelled)<a class="rounded-lg border px-3 py-2 text-xs font-bold text-blue-700" href="{{ route('owner.sales.show', $sale) }}#sale-print" data-print-options>{{ __('printing.options') }}</a><template>@include('owner.sales.documents.menu')</template>@endif</div></article>@empty<p class="rounded-xl border bg-white p-8 text-center text-slate-500">No sales match this view.</p>@endforelse</div><div class="space-y-3"><h2 class="font-bold">Quotations & proformas</h2>@forelse($quotations as $quotation)<article class="rounded-xl border bg-white p-4"><p class="font-bold">{{ $quotation->quotation_number }} · {{ $quotation->document_type }}</p><p class="text-xs text-slate-500">TZS {{ number_format((float)$quotation->total_amount,2) }} · {{ $quotation->status }}</p><div class="mt-3 flex gap-2"><a data-sales-document href="{{ route('owner.sales.quotations.print',$quotation) }}" class="rounded-lg bg-slate-100 px-3 py-2 text-xs font-bold">Print</a>@if($quotation->status!=='converted')<form method="POST" action="{{ route('owner.sales.quotations.convert',$quotation) }}">@csrf<button class="rounded-lg bg-blue-700 px-3 py-2 text-xs font-bold text-white">Convert to sale</button></form>@endif</div></article>@empty<p class="rounded-xl border bg-white p-8 text-center text-slate-500">No documents.</p>@endforelse</div></section>

        <div x-show="screen==='history'" x-cloak class="pt-4">{{ $sales->links() }}</div>

        <section x-show="screen==='fulfillment'" x-cloak class="space-y-5">
            <div><h2 class="text-xl font-bold">Fulfillment & customer returns</h2><p class="mt-1 text-sm text-slate-500">Release physical goods separately from the sale, then inspect and approve any returned items.</p></div>
            <div :class="salesView === 'cards' ? 'grid gap-4 xl:grid-cols-3' : 'space-y-3'">
                @forelse($sales as $sale)
                    <article class="rounded-xl border bg-white p-5 shadow-sm">
                        <div class="flex flex-wrap items-start justify-between gap-3"><div><p class="font-bold">{{ $sale->sale_number }}</p><p class="text-xs text-slate-500">Customer: {{ $sale->customer?->name ?? $sale->walk_in_name ?? 'Walk-in customer' }} · TZS {{ number_format((float) $sale->total_amount, 2) }}</p></div><div class="flex gap-2"><span class="rounded-full bg-slate-100 px-2 py-1 text-[10px] font-bold uppercase">{{ $sale->status->value }}</span><span class="rounded-full bg-blue-50 px-2 py-1 text-[10px] font-bold uppercase text-blue-700">{{ str($sale->fulfillment_status->value)->replace('_', ' ') }}</span></div></div>
                        @if($sale->status === \App\Enums\SaleStatus::Confirmed)
                            @php($outstandingItems = $sale->items->filter(fn($item) => bccomp((string) $item->released_quantity, (string) $item->quantity, 4) < 0))
                            @if($sale->stockCheck?->assigned_to)
                                <p class="mt-3 text-sm font-bold">{{ __('stock.checking') }} · {{ $sale->stockCheck->keeper?->name }}</p>
                            @elseif($outstandingItems->isNotEmpty() && !$sale->releases->contains('status','draft'))
                                <form method="POST" action="{{ route('owner.sales.releases.store', $sale) }}" class="mt-4 rounded-lg border border-blue-100 bg-blue-50/50 p-3">@csrf
                                    <p class="text-xs font-bold uppercase text-blue-700">Create goods release</p>
                                    @foreach($outstandingItems as $item)@php($outstanding = bcsub((string) $item->quantity, (string) $item->released_quantity, 4))<div class="mt-2 grid grid-cols-[1fr_110px] items-center gap-2"><label class="text-xs">{{ $item->product->name }} ({{ rtrim(rtrim($outstanding, '0'), '.') }} remaining)</label><input type="hidden" name="items[{{ $loop->index }}][sale_item_id]" value="{{ $item->id }}"><input name="items[{{ $loop->index }}][quantity]" type="number" min="0.0001" max="{{ rtrim(rtrim($outstanding, '0'), '.') }}" step="0.0001" value="{{ rtrim(rtrim($outstanding, '0'), '.') }}" class="rounded-lg border-blue-200 text-sm"></div>@endforeach
                                    <input name="notes" class="mt-2 w-full rounded-lg border-blue-200 text-sm" placeholder="Release notes (optional)"><button class="mt-2 rounded-lg bg-blue-700 px-3 py-2 text-xs font-bold text-white">Save draft release</button>
                                </form>
                            @endif

                            @if($sale->items->contains(fn($item) => bccomp((string) $item->released_quantity, '0', 4) > 0))
                                <form method="POST" action="{{ route('owner.sales.returns.store', $sale) }}" class="mt-4 rounded-lg border border-amber-200 bg-amber-50/60 p-3">@csrf
                                    <p class="text-xs font-bold uppercase text-amber-700">Request customer return</p>
                                    <select name="items[0][sale_item_id]" required class="mt-2 w-full rounded-lg border-amber-200 text-sm"><option value="">Select released item</option>@foreach($sale->items->where('released_quantity', '>', 0) as $item)<option value="{{ $item->id }}">{{ $item->product->name }} · released {{ $item->released_quantity }}</option>@endforeach</select>
                                    <div class="mt-2 grid grid-cols-2 gap-2"><input name="items[0][quantity]" required type="number" min="0.0001" step="0.0001" class="rounded-lg border-amber-200 text-sm" placeholder="Quantity"><select name="items[0][stock_status]" class="rounded-lg border-amber-200 text-sm"><option value="under_inspection">Under inspection</option><option value="available">Inspected · available</option><option value="damaged">Damaged</option><option value="returned">Returned stock</option></select></div>
                                    <input name="reason" required minlength="10" class="mt-2 w-full rounded-lg border-amber-200 text-sm" placeholder="Return reason and inspection notes"><button class="mt-2 rounded-lg bg-amber-600 px-3 py-2 text-xs font-bold text-white">Submit return request</button>
                                </form>
                            @endif
                        @endif

                        <div class="mt-4 space-y-2">@foreach($sale->releases as $release)<div class="flex items-center justify-between gap-2 rounded-lg bg-slate-50 p-2 text-xs"><span>{{ $release->release_number }}</span><span class="font-bold uppercase">{{ $release->status }}</span>@if($release->status === 'draft')<form method="POST" action="{{ route('owner.sales.releases.confirm', $release) }}">@csrf<button class="rounded bg-emerald-600 px-2 py-1 font-bold text-white">Confirm release</button></form>@elseif($release->status==='draft')<a class="font-bold text-blue-700 underline" href="{{ route('owner.sales.show',$sale) }}">{{ __('stock.progress') }}</a>@endif</div>@endforeach</div>
                        @if($sale->status !== \App\Enums\SaleStatus::Cancelled && !$sale->releases->contains(fn($release) => $release->status === 'confirmed'))<form method="POST" action="{{ route('owner.sales.cancel', $sale) }}" class="mt-4 flex gap-2">@csrf<input name="reason" required minlength="10" class="min-w-0 flex-1 rounded-lg border-rose-200 text-sm" placeholder="Cancellation reason"><button class="rounded-lg bg-rose-50 px-3 py-2 text-xs font-bold text-rose-700">Cancel sale</button></form>@endif
                    </article>
                @empty<div class="rounded-xl border bg-white p-10 text-center text-slate-500 xl:col-span-3">No sales available for fulfillment.</div>@endforelse
            </div>
            <div class="pt-1">{{ $sales->links() }}</div>

            <div class="rounded-xl border bg-white p-5"><h3 class="font-bold">Customer return decisions</h3><div class="mt-3 space-y-3">@forelse($saleReturns as $return)<article class="rounded-lg border p-3"><div class="flex flex-wrap justify-between gap-2"><div><p class="font-bold">{{ $return->return_number }} · {{ $return->sale->sale_number }}</p><p class="text-xs text-slate-500">Requested by {{ $return->requester->name }} · TZS {{ number_format((float) $return->total_amount, 2) }}</p></div><span class="text-xs font-bold uppercase">{{ $return->status->value }}</span></div><p class="mt-2 text-sm">{{ $return->reason }}</p><p class="mt-2 text-xs text-slate-500">@foreach($return->items as $item){{ $item->saleItem->product->name }} · {{ $item->quantity }} · {{ $item->stock_status->label() }}@if(!$loop->last), @endif @endforeach</p>@if($return->status === \App\Enums\SaleReturnStatus::Pending && $return->requested_by !== auth()->id())<form method="POST" action="{{ route('owner.sales.returns.decision', $return) }}" class="mt-3 flex flex-wrap gap-2">@csrf @method('PUT')<input name="reason" required minlength="10" class="min-w-52 flex-1 rounded-lg border-slate-200 text-sm" placeholder="Inspection and decision evidence"><button name="decision" value="approve" class="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-bold text-white">Approve</button><button name="decision" value="reject" class="rounded-lg bg-rose-50 px-3 py-2 text-xs font-bold text-rose-700">Reject</button></form>@endif</article>@empty<p class="py-6 text-center text-sm text-slate-500">No customer return requests.</p>@endforelse</div></div>
        </section>

        <section x-show="screen==='customers'" x-cloak class="grid gap-5 lg:grid-cols-2"><form method="POST" action="{{ route('owner.sales.customers.store') }}" class="rounded-xl border bg-white p-5">@csrf<h2 class="font-bold">Register customer</h2><div class="mt-4 grid gap-3"><input name="name" required class="rounded-lg border-slate-200" placeholder="Customer name"><input name="phone" class="rounded-lg border-slate-200" placeholder="Phone"><input name="email" type="email" class="rounded-lg border-slate-200" placeholder="Email"><input name="location" class="rounded-lg border-slate-200" placeholder="Location"><label class="text-sm"><input type="checkbox" name="is_credit_customer" value="1"> Credit customer</label><input name="credit_limit" type="number" min="0" class="rounded-lg border-slate-200" placeholder="Credit limit"><button class="rounded-lg bg-blue-700 px-4 py-3 font-bold text-white">Save customer</button></div></form><div class="rounded-xl border bg-white p-5"><h2 class="font-bold">Customer directory</h2><div class="mt-3 divide-y">@foreach($customers as $customer)<div class="py-3"><p class="font-bold">{{ $customer->name }}</p><p class="text-xs text-slate-500">{{ $customer->phone ?: 'No phone' }}</p></div>@endforeach</div></div></section>
    </div>


    <script>
        function posWorkspace(products, customers, labels, currency) {
            return {
                products, customers, labels, currency,
                customerId: @js((string) old('customer_id', '')),
                walkInName: @js((string) old('walk_in_name', '')),
                walkInPhone: @js((string) old('walk_in_phone', '')),
                savingCustomer: false, customerError: '',
                get matchingCustomers() {
                    const query = this.walkInName.trim().toLowerCase();
                    return query ? this.customers.filter(c => c.name.toLowerCase().includes(query)).slice(0, 12) : [];
                },
                chooseCustomer(id) {
                    this.customerId = String(id);
                    this.walkInName = this.walkInPhone = this.customerSearch = this.customerError = '';
                    this.customerPickerOpen = false;
                },
                async saveCustomer(form) {
                    if (this.savingCustomer || !this.walkInName.trim()) return;
                    this.savingCustomer = true;
                    this.customerPickerOpen = false;
                    this.customerError = '';
                    try {
                        const response = await fetch(@js(route('owner.sales.customers.select')), {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json', 'Accept': 'application/json',
                                'X-CSRF-TOKEN': form.elements._token.value,
                            },
                            body: JSON.stringify({ walk_in_name: this.walkInName, walk_in_phone: this.walkInPhone }),
                        });
                        const customer = await response.json();
                        if (!response.ok || !customer.id) {
                            this.customerError = customer.message || @js(__('sales.save_customer_error'));
                            return;
                        }
                        if (!this.customers.some(c => c.id === customer.id)) this.customers.push(customer);
                        await this.$nextTick();
                        this.chooseCustomer(customer.id);
                    } catch {
                        this.customerError = @js(__('sales.save_customer_error'));
                    } finally {
                        this.savingCustomer = false;
                    }
                },
                cart: [], held: [], search: '', category: null, barcode: '', scanStatus: '', screen: 'pos', productView: 'cards', salesView: @js(in_array(request('sales_view'), ['cards', 'list'], true) ? request('sales_view') : 'cards'), cartExpanded: false, mobileCartOpen: false, isMobile: window.innerWidth < 1024, customerPickerOpen: false, customerSearch: '', pricingProduct: null, savingPrice: false, priceError: '',
                nextRow: 0,
                reviewId: @js((string) \Illuminate\Support\Str::uuid()),
                reviewChannel: null,
                remainingOnly: false,
                pendingCartRow: null,
                init() {
                    this.$watch('mobileCartOpen', open => {
                        if (open && this.pendingCartRow !== null) {
                            const key = this.pendingCartRow;
                            this.pendingCartRow = null;
                            this.$nextTick(() => this.revealProduct(key));
                        }
                    });
                    if (document.getElementById('cart-review') && 'BroadcastChannel' in window) {
                        this.reviewChannel = new BroadcastChannel('cart-review-' + this.reviewId);
                        this.reviewChannel.onmessage = event => this.markPrinted(event.data);
                    }
                    window.addEventListener('resize', () => this.isMobile = window.innerWidth < 1024);
                    const previous = @js(old('items', []));
                    if (!Array.isArray(previous)) return;
                    for (const line of previous) {
                        const product = this.products.find(p => p.product_unit_id == line?.product_unit_id);
                        if (product?.price_level_id == null) continue;
                        const price = product?.prices.find(p => p.level_id == line.price_level_id);
                        if (!price) continue;
                        this.cart.push({
                            ...product, rowKey: ++this.nextRow, printForCheck: false, price_level_id: price.level_id,
                            price: Number(line.applied_unit_price ?? price.amount), qty: Number(line.quantity),
                            adjustmentDirection: 'discount', adjustmentType: 'amount',
                            adjustmentValue: Number(line.discount_amount || 0), overrideReason: line.override_reason || '',
                        });
                    }
                    if (this.cart.length) this.mobileCartOpen = true;
                },
                normalizeSearch(value) {
                    return String(value ?? '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
                },
                get filteredProducts() {
                    const words = this.normalizeSearch(this.search).split(/\s+/).filter(Boolean);
                    return this.products.filter(product => {
                        if (this.category !== null && !product.category_ids.includes(this.category)) return false;
                        if (!words.length) return true;
                        let text = this.normalizeSearch([product.name, product.sku, product.barcode, product.category, product.brand, product.unit].join(' '));
                        if (/\b(?:blocks?|bricks?|(?:ma)?tofa[lr]i)\b/.test(text)) {
                            text += ' blocks bricks tofali tofari matofali matofari';
                        }
                        return words.every(word => text.includes(word));
                    });
                },
                priceText(amount) {
                    return amount == null ? '' : this.currency + ' ' + Number(amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                },
                openPrice(product) {
                    if (this.savingPrice || !product.price_url) return;
                    this.pricingProduct = product;
                    this.priceError = '';
                    this.$refs.initialAmount.form.reset();
                    this.$nextTick(() => this.$refs.priceDialog.showModal());
                },
                async savePrice(form) {
                    const product = this.pricingProduct;
                    if (this.savingPrice || !product?.price_url) return;
                    this.savingPrice = true;
                    this.priceError = '';
                    try {
                        const response = await fetch(product.price_url, {
                            method: 'POST', headers: { Accept: 'application/json' }, body: new FormData(form),
                        });
                        const price = await response.json();
                        if (!response.ok || !price.level_id) {
                            this.priceError = price.message || @js(__('sales.price_error'));
                            return;
                        }
                        product.prices = [price];
                        product.price = price.amount;
                        product.price_level_id = price.level_id;
                        product.price_url = null;
                        this.$refs.priceDialog.close();
                    } catch {
                        this.priceError = @js(__('sales.price_error'));
                    } finally {
                        this.savingPrice = false;
                    }
                },
                add(product) {
                    if (product.price_level_id == null || product.stock <= 0) return;
                    const item = this.cart.find(cartItem => cartItem.id === product.id);
                    if (item) item.qty++;
                    else this.cart.push({ ...product, rowKey: ++this.nextRow, printForCheck: false, qty: 1, adjustmentDirection: 'discount', adjustmentType: 'percent', adjustmentValue: 0, overrideReason: '' });
                    const key = item?.rowKey ?? this.nextRow;
                    if (this.isMobile && !this.mobileCartOpen) this.pendingCartRow = key;
                    else this.$nextTick(() => this.revealProduct(key));
                },
                revealProduct(key) {
                    const list = this.$refs.cartRows;
                    const row = list.querySelector('[data-cart-row="' + key + '"]');
                    if (!row?.offsetHeight) return;
                    // Move only the list, keeping the product picker in place.
                    const top = row.getBoundingClientRect().top - list.getBoundingClientRect().top;
                    const bottom = top + row.offsetHeight - list.clientHeight;
                    if (top < 0 || row.offsetHeight > list.clientHeight) list.scrollTop += top;
                    else if (bottom > 0) list.scrollTop += bottom;
                },
                remove(index) { this.cart.splice(index, 1); },
                toggleRemaining() {
                    this.remainingOnly = !this.remainingOnly;
                    this.$nextTick(() => { this.$refs.cartRows.scrollTop = 0; });
                },
                revealInvalidRow(event) {
                    if (!this.remainingOnly || event.target.getClientRects().length) return;
                    event.preventDefault();
                    this.remainingOnly = false;
                    const field = event.target;
                    this.$nextTick(() => field.reportValidity());
                },
                get visibleItems() { return this.remainingOnly ? this.remainingToPrint : this.cart; },
                get printSelection() { return this.visibleItems.filter(item => item.printForCheck); },
                get reviewItems() {
                    const selected = this.printSelection;
                    return selected.length ? selected : this.visibleItems;
                },
                clearPrintSelection() { this.cart.forEach(item => item.printForCheck = false); },
                destroy() { this.reviewChannel?.close(); },
                reviewStamp(item) {
                    return [item.rowKey, item.product_unit_id, Number(item.qty), this.effectiveUnitPrice(item).toFixed(2), this.discountAmount(item)].join('|');
                },
                wasPrinted(item) { return item.printedStamp === this.reviewStamp(item); },
                get remainingToPrint() { return this.cart.filter(item => !this.wasPrinted(item)); },
                selectRemaining() { this.cart.forEach(item => item.printForCheck = !this.wasPrinted(item)); },
                markPrinted(stamps) {
                    if (!Array.isArray(stamps)) return;
                    const printed = new Set(stamps);
                    // A preview may be confirmed after the seller edits or holds this cart.
                    for (const item of [...this.cart, ...this.held.flatMap(sale => sale.cart)]) {
                        const stamp = this.reviewStamp(item);
                        if (!printed.has(stamp)) continue;
                        item.printedStamp = stamp;
                        item.printForCheck = false;
                    }
                },
                priceLevel(item) { return item.prices.find(price => price.level_id == item.price_level_id); },
                changePrice(item, levelId) {
                    item.price_level_id = Number(levelId);
                    item.price = this.priceLevel(item).amount;
                    item.overrideReason = '';
                },
                priceChanged(item) {
                    return this.effectiveUnitPrice(item) !== Number(this.priceLevel(item)?.amount);
                },
                belowCost(item) {
                    if (item.minimum_price == null) {
                        return Boolean(this.priceLevel(item)?.below_cost && !this.priceChanged(item));
                    }
                    const minimum = Number(item.minimum_price);
                    return this.effectiveUnitPrice(item) < minimum
                        || this.lineTotal(item) < this.lineAmount(minimum, item.qty);
                },
                get belowCostCount() { return this.cart.filter(item => this.belowCost(item)).length; },
                clearMinimumReason(item) {
                    if (item.overrideReason === @js(__('sales.minimum_reason'))) item.overrideReason = '';
                },
                useMinimum(item) {
                    if (item.minimum_price == null) return;
                    item.adjustmentValue = 0;
                    if (Number(item.price) < item.minimum_price || item.price == null) {
                        item.price = item.minimum_price;
                        item.overrideReason = this.priceChanged(item) ? @js(__('sales.minimum_reason')) : '';
                    }
                },
                reviewPrices() {
                    this.remainingOnly = false;
                    this.mobileCartOpen = true;
                    this.cartExpanded = true;
                    this.$nextTick(() => {
                        const warning = this.$refs.cartForm.querySelector('[data-below-cost="yes"]');
                        warning?.focus({ preventScroll: true });
                        warning?.scrollIntoView({ block: 'center' });
                    });
                },
                checkCart(event) {
                    if (this.savingCustomer || this.belowCostCount) event.preventDefault();
                    if (this.belowCostCount) this.reviewPrices();
                },
                changeAdjustment(item, step) { const increment = item.adjustmentType === 'percent' ? 1 : 500; item.adjustmentValue = Math.max(0, Number(item.adjustmentValue || 0) + (step * increment)); },
                effectiveUnitPrice(item) {
                    const price = Number(item.price);
                    const value = Number(item.adjustmentValue || 0);
                    const extra = item.adjustmentDirection === 'increase' ? (item.adjustmentType === 'percent' ? price * value / 100 : value) : 0;
                    return Number((price + extra).toFixed(2));
                },
                lineAmount(price, qty) {
                    return Math.trunc(Math.round(price * 100) * Math.round(Number(qty) * 10000) / 10000) / 100;
                },
                lineSubtotal(item) { return this.lineAmount(this.effectiveUnitPrice(item), item.qty); },
                discountAmount(item) { if (item.adjustmentDirection !== 'discount') return '0.00'; const gross = this.lineSubtotal(item); const value = Number(item.adjustmentValue || 0); return Math.min(gross, item.adjustmentType === 'percent' ? gross * value / 100 : value).toFixed(2); },
                lineTotal(item) { return Number((this.lineSubtotal(item) - Number(this.discountAmount(item))).toFixed(2)); },
                get subtotal() { return this.cart.reduce((sum, item) => sum + this.lineSubtotal(item), 0); },
                get discounts() { return this.cart.reduce((sum, item) => sum + Number(this.discountAmount(item)), 0); },
                get total() { return this.subtotal - this.discounts; },
                get shortageItems() { return this.cart.filter(item => Number(item.qty) > Number(item.stock)); },
                money(value) { return this.currency+' '+Number(value).toLocaleString('en-US', { maximumFractionDigits: 2 }); },
                scan() {
                    const query = this.normalizeSearch(this.barcode);
                    if (!query) return;
                    const matches = this.products.filter(p => this.normalizeSearch(p.sku) === query || this.normalizeSearch(p.barcode) === query);
                    const product = matches.find(p => p.price_level_id != null && p.stock > 0) || matches[0];
                    if (!product) this.scanStatus = this.labels.notFound;
                    else if (product.price_level_id == null || product.stock <= 0) {
                        this.search = this.barcode.trim();
                        this.category = null;
                        this.scanStatus = product.price_level_id == null ? @js(__('sales.no_price')) : @js(__('sales.out_of_stock'));
                    } else {
                        this.add(product);
                        this.scanStatus = '✓ ' + this.labels.added;
                    }
                    this.barcode = '';
                    setTimeout(() => this.scanStatus = '', 1500);
                },
                hold() {
                    if (!this.cart.length || this.savingCustomer) return;
                    const { cart, customerId, walkInName, walkInPhone, customerSearch } = this;
                    this.held.push({ cart, customerId, walkInName, walkInPhone, customerSearch, remainingOnly: this.remainingOnly });
                    this.cart = [];
                    this.remainingOnly = false;
                    this.chooseCustomer('');
                },
                resumeHeld() {
                    if (!this.held.length || this.savingCustomer) return;
                    const previous = this.held.pop();
                    if (this.cart.length) this.hold();
                    this.chooseCustomer('');
                    Object.assign(this, previous);
                },
            };
        }
    </script>
    @include('owner.sales.documents.modal')
</x-app-layout>
