<dialog id="deletion-{{ $product->public_id }}" aria-labelledby="deletion-title-{{ $product->public_id }}"
        class="m-auto w-11/12 max-w-md overflow-y-auto whitespace-normal rounded-2xl bg-white p-0 text-left text-slate-900 shadow-2xl backdrop:bg-slate-950/50">
    <div class="space-y-4 p-5">
        <div>
            <p class="flex items-center gap-2 text-sm font-bold">
                @include('owner.catalogue.partials.deletion-mark', ['state' => $deletion['status']])
                {{ __('deletion.'.$deletion['status']) }}
            </p>
            <h3 class="mt-3 break-words text-lg font-bold" id="deletion-title-{{ $product->public_id }}">{{ $product->name }}</h3>
            <p class="break-words font-mono text-xs text-slate-500">{{ $product->sku }}</p>
        </div>
        <p class="text-sm text-slate-700">{{ __('deletion.'.$deletion['status'].'_help') }}</p>
        <div class="flex items-center justify-between gap-3 rounded-xl bg-slate-50 p-3 text-sm">
            <span>{{ __('deletion.available', ['branch' => $branch?->name ?? __('deletion.all_branches')]) }}</span>
            <strong class="whitespace-nowrap">{{ rtrim(rtrim(number_format($stock, 4), '0'), '.') }} {{ $baseUnit?->unit?->symbol }}</strong>
        </div>
        @if($canResetProducts)
            <div>
                <h4 class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ __('deletion.links') }}</h4>
                <dl class="mt-2 divide-y text-sm">
                    @foreach($deletion['counts'] + ['sale_items' => 0, 'purchase_items' => 0] as $table => $count)
                        <div class="flex justify-between gap-4 py-2">
                            <dt>{{ __('deletion.records.'.$table) }}</dt>
                            <dd class="font-bold">{{ number_format($count) }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        @elseif($deletion['status'] !== 'safe')
            <p class="text-sm text-slate-600">{{ __('deletion.owner_help') }}</p>
        @endif
        <div class="flex flex-wrap items-center justify-end gap-3 border-t pt-4">
            <form method="dialog"><button autofocus class="rounded-lg border px-4 py-2 text-sm font-bold">{{ __('deletion.close') }}</button></form>
            @if($canResetProducts && $deletion['status'] === 'reset')
                <form method="POST" action="{{ route('owner.settings.products.preview') }}">
                    @csrf
                    <input type="hidden" name="scope" value="selected">
                    <input type="hidden" name="products[]" value="{{ $product->public_id }}">
                    <button class="rounded-lg bg-amber-700 px-4 py-2 text-sm font-bold text-white">{{ __('deletion.preview') }}</button>
                </form>
            @endif
        </div>
    </div>
</dialog>
