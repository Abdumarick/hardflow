<section class="overflow-hidden rounded-2xl border border-rose-200 bg-white shadow-sm">
    <div class="border-b border-rose-200 bg-rose-50 p-5">
        <p class="text-xs font-bold uppercase tracking-widest text-rose-700">Data management / Danger Zone</p>
        <h2 class="mt-1 text-xl font-black text-slate-950">{{ isset($preview) ? 'Review product reset' : 'Reset products' }}</h2>
        <p class="mt-2 text-sm text-rose-900">This permanently removes products, prices and stock history from <strong>all branches of {{ $business->name }}</strong>. It also frees their SKUs and barcodes.</p>
    </div>

    @if(!isset($preview))
        <div class="space-y-5 p-5">
            <p class="text-sm text-slate-600">Categories, brands, units, users, branches and audit logs stay in place. Products linked to sales, purchases or other business documents are protected. Previewing makes no changes.</p>
            @if($products->isEmpty())
                <p class="rounded-xl bg-slate-50 p-4 text-sm font-semibold">The catalogue is empty.</p>
            @else
                <form method="POST" action="{{ route('owner.settings.products.preview') }}" x-data="{ search: '', selected: [] }">
                    @csrf
                    <input type="hidden" name="scope" value="selected">
                    <h3 class="font-bold text-slate-950">Choose products</h3>
                    <label class="mt-2 block text-sm text-slate-600">Search by name, SKU or barcode
                        <input type="search" x-model.debounce.150ms="search" class="{{ $field }}" placeholder="Find a product">
                    </label>
                    <div class="mt-3 max-h-72 divide-y overflow-y-auto rounded-xl border">
                        @foreach($products as $product)
                            <label class="flex cursor-pointer items-center gap-3 px-4 py-3 hover:bg-slate-50" x-show="$el.textContent.toLowerCase().includes(search.trim().toLowerCase())">
                                <input type="checkbox" name="products[]" value="{{ $product->public_id }}" x-model="selected" class="rounded border-slate-300 text-blue-700">
                                <span class="min-w-0 break-words text-sm">
                                    <strong>{{ $product->name }}</strong>
                                    @unless($product->is_active)<span class="ml-2 text-xs text-slate-500">Inactive</span>@endunless
                                    <span class="block text-xs text-slate-600">{{ $product->sku }} @if($product->barcode) · {{ $product->barcode }} @endif</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-slate-600"><strong x-text="selected.length">0</strong> selected · up to 500 per batch</p>
                        <button class="rounded-xl bg-blue-700 px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50" :disabled="selected.length === 0 || selected.length > 500">Preview selected products</button>
                    </div>
                </form>
                <form method="POST" action="{{ route('owner.settings.products.preview') }}" class="flex flex-wrap items-center justify-between gap-4 border-t pt-5">
                    @csrf
                    <input type="hidden" name="scope" value="all">
                    <div>
                        <h3 class="font-bold text-slate-950">Reset the entire catalogue</h3>
                        <p class="mt-1 text-sm text-slate-600">Includes all {{ number_format($products->count()) }} active and inactive products, regardless of search or selection.</p>
                    </div>
                    <button class="rounded-xl border border-rose-300 px-4 py-2.5 text-sm font-bold text-rose-700 hover:bg-rose-50">Preview all products</button>
                </form>
            @endif
        </div>
    @else
        <div class="space-y-5 p-5">
            <div>
                <h3 class="text-lg font-bold">{{ $review['selection'] === null ? 'Entire catalogue' : 'Selected products' }} · {{ number_format($preview['counts']['products']) }} products</h3>
                <p class="mt-1 text-sm text-slate-600">{{ $preview['stocked'] }} products have non-zero stock. All their balances will be removed, including stock on hand.</p>
            </div>
            <details class="rounded-xl border p-4" @if($preview['counts']['products'] <= 5) open @endif>
                <summary class="cursor-pointer text-sm font-bold text-blue-700">Check product names, SKUs and barcodes</summary>
                <ul class="mt-3 max-h-60 divide-y overflow-y-auto text-sm">
                    @foreach($preview['products'] as $item)
                        <li class="break-words py-2"><strong>{{ $item['name'] }}</strong> · {{ $item['sku'] }} @if($item['barcode']) · {{ $item['barcode'] }} @endif</li>
                    @endforeach
                </ul>
            </details>
            @if($preview['blocked'])
                <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    <h3 class="font-bold">This reset is blocked. Nothing has been removed.</h3>
                    <p class="mt-1">These documents still use the listed SKUs. Leave those products out of your selection or deactivate them in Product Management.</p>
                    <ul class="mt-3 space-y-2">
                        @foreach($preview['blocked'] as $label => $skus)
                            <li class="break-words"><strong>{{ $label }}</strong> · {{ implode(', ', $skus) }}</li>
                        @endforeach
                    </ul>
                </div>
                <a class="inline-block text-sm font-bold text-blue-700" href="{{ route('owner.settings.index', ['tab' => 'danger']) }}">Change selection</a>
            @else
                <div>
                    <h3 class="font-bold">Records to remove</h3>
                    <dl class="mt-2 grid gap-x-6 text-sm sm:grid-cols-2">
                        @foreach(\App\Actions\ResetProductsAction::TABLES as $table => $label)
                            <div class="flex items-center justify-between gap-3 border-b py-2"><dt class="text-slate-600">{{ $label }}</dt><dd class="font-bold">{{ number_format($preview['counts'][$table]) }}</dd></div>
                        @endforeach
                    </dl>
                </div>
                <p class="rounded-xl bg-slate-50 p-4 text-sm text-slate-700">HardFlow will verify an encrypted backup before deleting any records. Recovery requires a server administrator. Shared stock counts keep their other products. Existing CSV previews will expire.</p>
                <form class="space-y-4" method="POST" action="{{ route('owner.settings.products.reset') }}">
                    @csrf @method('DELETE')
                    <input type="hidden" name="token" value="{{ $review['token'] }}">
                    <label class="block text-sm font-semibold">Reason for this reset
                        <textarea class="{{ $field }}" name="reason" maxlength="500" rows="2" required>{{ old('reason') }}</textarea>
                    </label>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="block text-sm font-semibold">Your current password
                            <input class="{{ $field }}" type="password" name="current_password" autocomplete="current-password" required>
                        </label>
                        <label class="block text-sm font-semibold">Type <strong class="text-rose-700">RESET PRODUCTS</strong> to confirm
                            <input class="{{ $field }}" name="confirmation" autocomplete="off" pattern="RESET PRODUCTS" required>
                        </label>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-4 border-t pt-4">
                        <a class="text-sm font-bold text-slate-600" href="{{ route('owner.settings.index', ['tab' => 'danger']) }}">Cancel</a>
                        <button class="rounded-xl bg-rose-700 px-5 py-3 text-sm font-bold text-white hover:bg-rose-800">Permanently delete {{ number_format($preview['counts']['products']) }} products</button>
                    </div>
                </form>
            @endif
        </div>
    @endif
</section>
