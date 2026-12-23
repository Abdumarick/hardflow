<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div><p class="text-xs font-bold uppercase tracking-widest text-blue-700">Sales / POS</p><h1 class="mt-1 text-2xl font-bold">Sale {{ $sale->sale_number }}</h1></div>
            <div class="flex gap-2"><a href="{{ route('owner.invoices.show', $sale) }}" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-bold text-white">View invoice</a><a href="{{ route('owner.sales.index') }}" class="rounded-lg border bg-white px-4 py-2 text-sm font-bold text-slate-700">Back to sales</a></div>
        </div>
    </x-slot>

    <div class="mx-auto max-w-5xl space-y-5 px-3 py-5 sm:px-5">
        @if($sale->status !== \App\Enums\SaleStatus::Cancelled)
            @include('owner.sales.documents.menu')
            <div id="keeper-progress" data-url="{{ route('owner.stock.progress', $sale) }}" aria-live="polite">
                @include('owner.stock.progress')
            </div>
            <script data-cfasync="false" defer src="{{ \App\Http\Controllers\DocumentAssetController::url('stock') }}"></script>
        @endif
        @if(session('status'))<div class="rounded-xl bg-emerald-50 p-3 text-sm font-semibold text-emerald-700">{{ session('status') }}</div>@endif
        @if($errors->any())<div class="rounded-xl bg-rose-50 p-3 text-sm font-semibold text-rose-700">{{ $errors->first() }}</div>@endif

        <section class="rounded-xl border bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b pb-4">
                <div><p class="text-sm text-slate-500">Customer</p><p class="font-bold">{{ $sale->customer?->name ?? $sale->walk_in_name ?? __('sales.walk_in_customer') }}</p>@if($sale->customer?->phone ?? $sale->walk_in_phone)<p class="text-sm text-slate-500">{{ $sale->customer?->phone ?? $sale->walk_in_phone }}</p>@endif</div>
                <div class="flex gap-2"><span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold uppercase">{{ $sale->status->value }}</span><span class="rounded-full bg-blue-50 px-3 py-1 text-xs font-bold uppercase text-blue-700">{{ str($sale->fulfillment_status->value)->replace('_', ' ') }}</span></div>
            </div>
            <div class="mt-4 space-y-3">
                @foreach($sale->items as $item)
                    <div class="flex items-center justify-between gap-4 text-sm"><div><p class="font-semibold">{{ $item->product->name }}</p><p class="text-xs text-slate-500">{{ rtrim(rtrim((string) $item->quantity, '0'), '.') }} {{ $item->productUnit->unit->symbol }} × {{ $business->currency }} {{ number_format((float) $item->applied_unit_price, 2) }}</p></div><strong>{{ $business->currency }} {{ number_format((float) $item->line_total, 2) }}</strong></div>
                @endforeach
            </div>
            <div class="mt-4 flex justify-between border-t pt-4 text-xl font-bold"><span>Total</span><span>{{ $business->currency }} {{ number_format((float) $sale->total_amount, 2) }}</span></div>
        </section>

        @if($sale->status === \App\Enums\SaleStatus::Draft)
            <section x-data="saleCheckout({{ (float) $sale->total_amount }})" class="rounded-xl border border-blue-100 bg-white p-5 shadow-sm">
                <div><h2 class="text-lg font-bold">Confirm sale & payment</h2><p class="mt-1 text-sm text-slate-500">Choose the payment method. Tick <span class="font-semibold">Customer paid the full amount</span> to fill the balance automatically. For a partial or split payment, leave it unticked and enter each amount.</p></div>
                @if($accounts->isEmpty())
                    <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">No active payment accounts are set up for this branch. The sale can still be confirmed as unpaid.</p>
                @else
                    <form method="POST" action="{{ route('owner.sales.checkout', $sale) }}" @submit="reviewPayment($event, $refs.paymentReview)" class="mt-5 space-y-3">@csrf
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950">
                            <input :checked="fullAmountPaid" @change="applyFullAmount($event.target.checked)" type="checkbox" class="mt-0.5 rounded border-emerald-400 text-emerald-600 focus:ring-emerald-500">
                            <span><span class="block font-bold">Customer paid the full amount</span><span class="mt-0.5 block text-xs text-emerald-800">Select one payment method below; the full {{ $business->currency }} {{ number_format((float) $sale->total_amount, 2) }} will be entered automatically.</span></span>
                        </label>
                        <div class="grid gap-3 sm:grid-cols-2">
                            @foreach($accounts as $account)
                                <div class="rounded-xl border p-4 transition" :class="selected({{ $account->id }}) ? 'border-blue-600 bg-blue-50' : 'border-slate-200'">
                                    <label class="flex items-center justify-between gap-3"><span class="font-bold">{{ $account->method->name }}</span><input type="checkbox" @change="toggle({{ $account->id }})" :checked="selected({{ $account->id }})"></label>
                                    <p class="mt-1 text-xs text-slate-500">{{ $account->name }}{{ $account->method->requires_reference ? ' · Reference required' : '' }}</p>
                                    <template x-if="selected({{ $account->id }})">
                                        <div class="mt-3 space-y-2">
                                            <input type="hidden" name="payments[{{ $account->id }}][payment_account_id]" value="{{ $account->id }}">
                                            <input name="payments[{{ $account->id }}][amount]" x-model.number="amounts[{{ $account->id }}]" type="number" required :readonly="fullAmountPaid" min="0.01" step="0.01" class="w-full rounded-lg border-slate-200 text-sm" placeholder="Amount received">
                                            <input {{ $account->method->requires_reference ? 'required' : '' }} name="payments[{{ $account->id }}][external_reference]" type="text" x-model="references[{{ $account->id }}]" maxlength="255" class="w-full rounded-lg border-slate-200 text-sm" placeholder="Transaction reference{{ $account->method->requires_reference ? ' (required)' : ' (optional)' }}">
                                        </div>
                                    </template>
                                </div>
                            @endforeach
                        </div>
                        <div class="rounded-lg bg-slate-50 p-4 text-sm"><div class="flex justify-between"><span>Payment entered</span><strong x-text="money(paid)"></strong></div><div class="mt-1 flex justify-between" :class="remaining < 0 ? 'text-rose-600' : 'text-slate-600'"><span>Balance after payment</span><strong x-text="money(remaining)"></strong></div></div>
                        <button type="submit" :disabled="!canPay" class="w-full rounded-lg bg-blue-700 px-4 py-3 font-bold text-white disabled:cursor-not-allowed disabled:opacity-50">{{ __('sales.review_payment') }}</button>
                        <dialog x-ref="paymentReview" aria-labelledby="payment-title" class="m-auto w-full max-w-md rounded-xl p-5 shadow-xl backdrop:bg-slate-900/50">
                            <h3 id="payment-title" class="text-lg font-bold">{{ __('sales.confirm_payment') }}</h3>
                            <p class="mt-1 text-sm text-slate-600">{{ $sale->customer?->name ?? $sale->walk_in_name ?? __('sales.walk_in_customer') }} · {{ $sale->sale_number }}</p>
                            <div class="my-4 space-y-2 border-y py-3 text-sm">
                                @foreach($accounts as $account)
                                    <div x-show="selected({{ $account->id }})">
                                        <div class="flex justify-between gap-3">
                                            <span>{{ $account->method->name }} · {{ $account->name }}</span>
                                            <strong class="shrink-0" x-text="money(amounts[{{ $account->id }}] || 0)"></strong>
                                        </div>
                                        <p class="break-all text-xs text-slate-500" x-text="references[{{ $account->id }}]"></p>
                                    </div>
                                @endforeach
                            </div>
                            <div class="flex justify-between gap-2 font-bold"><span>{{ __('sales.amount_received') }}</span><span x-text="money(paid)"></span></div>
                            <div class="flex justify-between gap-2 text-sm"><span>{{ __('sales.balance_due') }}</span><span x-text="money(remaining)"></span></div>
                            <p class="my-4 text-sm text-slate-600">{{ __('sales.payment_check') }}</p>
                            <div class="flex flex-wrap justify-end gap-2">
                                <button type="button" autofocus @click="$refs.paymentReview.close()" class="rounded-lg border px-4 py-3 text-sm font-bold">{{ __('sales.edit_payment') }}</button>
                                <button type="submit" name="payment_confirmed" value="1" :disabled="!canPay" class="rounded-lg bg-blue-700 px-4 py-3 text-sm font-bold text-white">{{ __('sales.confirm_payment') }}</button>
                            </div>
                        </dialog>
                    </form>
                @endif
                <form x-show="!active.length" method="POST" action="{{ route('owner.sales.confirm', $sale) }}" class="mt-4">
                    @csrf
                    <button type="submit" class="w-full rounded-lg border border-slate-300 px-4 py-3 text-sm font-bold text-slate-700">{{ __('sales.confirm_unpaid') }}</button>
                </form>
            </section>
        @else
            <section class="rounded-xl border border-emerald-100 bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-lg font-bold text-emerald-700">Sale complete</h2><p class="mt-1 text-sm text-slate-500">Payment status: <span class="font-semibold uppercase">{{ str($sale->payment_status->value)->replace('_', ' ') }}</span></p></div><a data-sales-document href="{{ route('owner.invoices.print', $sale) }}" class="rounded-lg border px-4 py-2 text-sm font-bold">Print invoice</a></div>
                @if($sale->paymentAllocations->isNotEmpty())<div class="mt-4 divide-y rounded-lg border">@foreach($sale->paymentAllocations as $allocation)<div class="flex justify-between p-3 text-sm"><span>{{ $allocation->payment->account->method->name }} · {{ $allocation->payment->account->name }}</span><strong>{{ $business->currency }} {{ number_format((float) $allocation->amount, 2) }}</strong></div>@endforeach</div>@endif
            </section>

            @if($sale->fulfillment_status !== \App\Enums\FulfillmentStatus::Released)
                @php($draftRelease = $sale->releases->firstWhere('status', 'draft'))
                <section class="rounded-xl border border-amber-200 bg-amber-50/40 p-5 shadow-sm"><h2 class="text-lg font-bold">Release goods and deduct stock</h2><p class="mt-1 text-sm text-slate-600">Create the release only when the customer receives the items. Confirming that release is the step that deducts stock.</p>
                <details class="mt-4 rounded-lg border border-amber-200 bg-white p-3"><summary class="cursor-pointer text-sm font-bold text-amber-800">Stock shortage? Record stock borrowed from a neighbour</summary><p class="mt-2 text-xs text-slate-600">This adds the borrowed stock to inventory with the neighbour and return date recorded, before the release is confirmed.</p><form method="POST" action="{{ route('owner.sales.borrow-neighbour-stock', $sale) }}" class="mt-3 grid gap-2 sm:grid-cols-2">@csrf<select name="sale_item_id" required class="rounded-lg border-amber-200 text-sm"><option value="">Product to borrow</option>@foreach($sale->items as $item)@php($outstandingBorrow = bcsub((string) $item->quantity, (string) $item->released_quantity, 4))@if(bccomp($outstandingBorrow, '0', 4) > 0)<option value="{{ $item->id }}">{{ $item->product->name }} · {{ rtrim(rtrim($outstandingBorrow, '0'), '.') }} remaining</option>@endif@endforeach</select><input name="quantity" required type="number" min="0.0001" step="0.0001" class="rounded-lg border-amber-200 text-sm" placeholder="Quantity borrowed"><input name="neighbour_name" required class="rounded-lg border-amber-200 text-sm" placeholder="Neighbour name"><input name="neighbour_phone" class="rounded-lg border-amber-200 text-sm" placeholder="Neighbour phone (optional)"><input name="return_due_date" type="date" class="rounded-lg border-amber-200 text-sm"><input name="notes" class="rounded-lg border-amber-200 text-sm" placeholder="Borrow notes (optional)"><button class="rounded-lg bg-amber-700 px-4 py-2 text-sm font-bold text-white sm:col-span-2">Record borrowed stock</button></form></details>
                @if($neighbourBorrows->isNotEmpty())<div class="mt-4 rounded-lg border bg-white p-3"><p class="text-sm font-bold">Neighbour stock records</p><div class="mt-2 space-y-2">@foreach($neighbourBorrows as $borrow)<div class="rounded-lg bg-slate-50 p-3 text-xs"><div class="flex flex-wrap items-center justify-between gap-2"><span class="font-bold">{{ $borrow->neighbour_name }} · {{ $borrow->quantity }} borrowed</span><span class="font-bold uppercase {{ $borrow->status === 'returned' ? 'text-emerald-700' : 'text-amber-700' }}">{{ str($borrow->status)->replace('_',' ') }}</span></div><p class="mt-1 text-slate-500">Return due: {{ $borrow->return_due_date?->format('d M Y') ?? 'Not set' }} · Remaining: {{ rtrim(rtrim(bcsub((string)$borrow->quantity, (string)$borrow->returned_quantity, 4), '0'), '.') }}</p>@if($borrow->status !== 'returned')<form method="POST" action="{{ route('owner.sales.neighbour-borrows.return', $borrow) }}" class="mt-2 grid gap-2 sm:grid-cols-[120px_1fr_auto]">@csrf<input name="quantity" required type="number" min="0.0001" step="0.0001" class="rounded-lg border-slate-200 text-sm" placeholder="Return qty"><input name="notes" class="rounded-lg border-slate-200 text-sm" placeholder="Return notes (optional)"><button class="rounded-lg bg-slate-700 px-3 py-2 text-xs font-bold text-white">Record return</button></form>@endif</div>@endforeach</div></div>@endif
                @if($sale->stockCheck?->assigned_to)
                    <p class="mt-4 text-sm font-bold">{{ __('stock.checking') }} · {{ $sale->stockCheck->keeper?->name }}</p>
                @elseif($draftRelease)
                    <div class="mt-4 rounded-lg border border-amber-200 bg-white p-4"><p class="font-bold">{{ $draftRelease->release_number }} is ready for confirmation</p><p class="mt-1 text-sm text-slate-500">Confirming it will deduct the listed quantities from available stock.</p><ul class="mt-3 divide-y text-sm">
                        @foreach($draftRelease->items as $releaseLine)
                            @php($ordered = $sale->items->firstWhere('id', $releaseLine->sale_item_id))
                            <li class="flex justify-between gap-2 py-1"><span>{{ $ordered->product->name }}</span><strong>{{ rtrim(rtrim($releaseLine->quantity, '0'), '.') }} {{ $ordered->productUnit->unit->symbol }}</strong></li>
                        @endforeach
                    </ul>
                    @if($sale->clearedForRelease())
                        <form method="POST" action="{{ route('owner.sales.releases.confirm', $draftRelease) }}" class="mt-3">@csrf<button class="rounded-lg bg-emerald-600 px-4 py-3 text-sm font-bold text-white">Confirm release & deduct stock</button></form>
                    @else
                        <p class="mt-2 text-sm text-amber-800">{{ __('stock.blocked') }}</p>
                    @endif
                    </div>
                @else
                <form method="POST" action="{{ route('owner.sales.releases.store', $sale) }}" class="mt-4 space-y-3">@csrf
                    @foreach($sale->items as $item)@php($outstanding = bcsub((string) $item->quantity, (string) $item->released_quantity, 4))@if(bccomp($outstanding, '0', 4) > 0)<div x-data="{ included: true }" class="grid items-center gap-2 sm:grid-cols-[1fr_150px]"><label class="text-sm font-semibold"><input type="checkbox" x-model="included" checked class="mr-2 rounded border-slate-300">{{ $item->product->name }} <span class="font-normal text-slate-500">({{ rtrim(rtrim($outstanding, '0'), '.') }} remaining)</span></label><input :disabled="!included" type="hidden" name="items[{{ $loop->index }}][sale_item_id]" value="{{ $item->id }}"><input name="items[{{ $loop->index }}][quantity]" :disabled="!included" type="number" min="0.0001" max="{{ rtrim(rtrim($outstanding, '0'), '.') }}" step="0.0001" value="{{ rtrim(rtrim($outstanding, '0'), '.') }}" class="rounded-lg border-amber-200 text-sm"></div>@endif@endforeach
                    <button class="rounded-lg bg-amber-600 px-4 py-3 text-sm font-bold text-white">Create goods release</button>
                </form>
                @endif</section>
            @endif
        @endif
    </div>

    <script>
        function saleCheckout(total) {
            return {
                total, amounts: {}, references: {}, active: [], fullAmountPaid: false,
                selected(id) { return this.active.includes(id); },
                toggle(id) {
                    if (this.selected(id)) {
                        this.active = this.active.filter(item => item !== id);
                        delete this.amounts[id];
                        delete this.references[id];
                        if (!this.active.length) this.fullAmountPaid = false;
                    } else if (this.fullAmountPaid) {
                        this.active = [id];
                        this.amounts = { [id]: this.total };
                        this.references = {};
                    } else {
                        this.active.push(id);
                    }
                },
                applyFullAmount(checked) {
                    this.fullAmountPaid = checked;
                    if (!checked || !this.active.length) return;
                    const id = this.active[0];
                    this.active = [id];
                    this.amounts = { [id]: this.total };
                    this.references = { [id]: this.references[id] || '' };
                },
                get paid() {
                    return this.active.reduce((sum, id) => sum + Math.round(Number(this.amounts[id] || 0) * 100), 0) / 100;
                },
                get remaining() { return Math.round((this.total - this.paid) * 100) / 100; },
                get canPay() {
                    return this.paid > 0 && this.remaining >= 0 && this.active.every(id => this.amounts[id] > 0);
                },
                reviewPayment(event, dialog) {
                    if (this.canPay && dialog.open && event.submitter?.name === 'payment_confirmed') return;
                    event.preventDefault();
                    if (this.canPay && !dialog.open) dialog.showModal();
                },
                money(value) {
                    return @js($business->currency) + ' ' + Number(value).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                },
            };
        }
    </script>
    @include('owner.sales.documents.modal')
</x-app-layout>
