@php
    $opening = $type === 'opening';
    $value = fn ($key) => old('type') === $type ? old($key) : null;
@endphp
<details class="rounded-xl border border-blue-100 bg-blue-50/50 p-4" @if(old('type') === $type) open @endif>
    <summary class="cursor-pointer text-sm font-bold text-blue-800">{{ __('production.'.$type) }}</summary>
    <p class="mt-2 text-sm text-slate-600">{{ __('production.'.$type.'_help') }}</p>
    <form method="POST" action="{{ route('owner.production.movements.store') }}" class="mt-4 grid gap-3 text-sm font-semibold text-slate-700 sm:grid-cols-2">
        @csrf
        <input type="hidden" name="branch_id" value="{{ $branch->id }}">
        <input type="hidden" name="request_id" value="{{ \Illuminate\Support\Str::uuid() }}">
        <input type="hidden" name="type" value="{{ $type }}">
        <label class="sm:col-span-2">{{ __('production.product') }}
            <select name="product_id" required class="{{ $field }}">
                <option value="">{{ __('production.choose') }}</option>
                @foreach($products as $product)
                    <option value="{{ $product->id }}" @selected($value('product_id') == $product->id)>{{ $product->name }} · {{ $product->sku }} ({{ $product->productUnits->first()?->unit?->symbol }})</option>
                @endforeach
            </select>
        </label>
        @foreach($opening ? ['to'] : ['from', 'to'] as $endpoint)
            <label>{{ $opening ? __('production.site') : __('production.'.$endpoint) }}
                <select name="{{ $endpoint }}" required class="{{ $field }}">
                    <option value="">{{ __('production.choose') }}</option>
                    @unless($opening)
                        <option value="0" @selected((string) $value($endpoint) === '0')>{{ __('production.store') }}</option>
                    @endunless
                    @foreach($activeSites as $site)
                        <option value="{{ $site->id }}" @selected($value($endpoint) == $site->id)>{{ $site->name }} · {{ $site->code }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach
        <label>{{ __('production.qty') }}
            <input type="number" min="0.0001" step="0.0001" name="quantity" required value="{{ $value('quantity') }}" class="{{ $field }}">
        </label>
        @if($opening)
            <label>{{ __('production.cost') }} ({{ $business->currency }})
                <input type="number" name="unit_cost" min="0.01" step="0.01" required value="{{ $value('unit_cost') }}" class="{{ $field }}">
            </label>
        @endif
        <label>{{ __('production.note') }}
            <input name="note" maxlength="255" value="{{ $value('note') }}" class="{{ $field }}">
        </label>
        <div class="sm:col-span-2"><button class="{{ $primary }}">{{ __('production.'.($opening ? 'record' : 'transfer')) }}</button></div>
    </form>
</details>
