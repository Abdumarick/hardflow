<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-xs font-bold uppercase tracking-widest text-blue-700">{{ $business->name }} · {{ $branch->name }}</p>
                <h1 class="mt-1 text-2xl font-black">{{ __('production.title') }}</h1>
            </div>
            @if(auth()->user()->hasPermissionInBusiness(\App\Enums\PermissionName::ProductsView, $business))
                <div class="flex flex-wrap items-center gap-3 text-sm font-bold text-blue-700">
                    <a href="{{ route('owner.catalogue.index') }}">{{ __('production.open_catalogue') }}</a>
                    @if(!$blockCategory && $canSetUpBlocks)
                        <form method="POST" action="{{ route('owner.catalogue.categories.store') }}">
                            @csrf
                            <input type="hidden" name="name" value="Blocks (Tofali)">
                            <button class="rounded-lg border border-slate-200 px-4 py-2">{{ __('production.setup_blocks') }}</button>
                        </form>
                    @endif
                    @if($canCreate)
                        <a class="rounded-lg border border-blue-200 bg-blue-50 px-4 py-2" href="{{ route('owner.catalogue.index', ['create' => 'product', 'manufactured' => 1, 'category_id' => $blockCategory?->is_active ? $blockCategory->id : null]) }}">+ {{ __('production.add_product') }}</a>
                    @endif
                </div>
            @endif
        </div>
    </x-slot>
    @php
        $field = 'mt-1 block w-full rounded-lg border-slate-200 bg-white text-sm font-normal';
        $primary = 'rounded-lg bg-blue-700 px-4 py-2.5 text-sm font-bold text-white hover:bg-blue-800';
        $panel = 'rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5';
        $quantity = fn ($value) => rtrim(rtrim(number_format((float) $value, 4), '0'), '.');
    @endphp
    <div class="mx-auto max-w-[1600px] space-y-5 px-3 py-5 sm:px-6">
        @if(session('status'))
            <p role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('status') }}</p>
        @endif
        @if($errors->any())
            <div role="alert" class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif
        @if($canRecord && $activeSites->isNotEmpty() && $products->isNotEmpty())
            @include('owner.production.daily')
        @endif
        @if($batches->total())
            @include('owner.production.batches')
        @endif
        <section class="{{ $panel }}">
            <div class="flex flex-wrap items-baseline gap-2">
                <h2 class="text-lg font-bold">{{ __('production.sites') }}</h2>
                <span class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-bold text-emerald-800">{{ $activeSites->count() }} · {{ __('production.active') }}</span>
            </div>
            @if($sites->isEmpty())<p class="mt-2 text-sm text-slate-600">{{ __('production.no_sites') }}</p>@endif
            @if($manage)
                <details class="mt-3 rounded-xl border border-dashed border-blue-200 p-3" @if(old('form') === 'site-new') open @endif>
                    <summary class="cursor-pointer text-sm font-bold text-blue-700">+ {{ __('production.add_site') }}</summary>
                    @include('owner.production.site-form', ['site' => null])
                </details>
            @endif
            <div class="mt-3 grid items-start gap-3 lg:grid-cols-2">
                @foreach($sites as $site)
                    <article class="rounded-xl border border-slate-200 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-bold">{{ $site->name }} <span class="ml-1 font-mono text-xs text-slate-500">{{ $site->code }}</span></h3>
                            <span @class(['rounded-full px-2.5 py-1 text-xs font-bold', 'bg-emerald-50 text-emerald-800' => $site->is_active, 'bg-slate-100 text-slate-600' => !$site->is_active])>{{ __('production.'.($site->is_active ? 'active' : 'inactive')) }}</span>
                        </div>
                        @if($site->location)<p class="mt-1 break-words text-sm text-slate-600">{{ $site->location }}</p>@endif
                        <p class="mt-2 text-sm text-slate-600">{{ __('production.supervisor') }} · {{ $site->supervisor?->name ?? __('production.unassigned') }}</p>
                        <p class="mt-1 text-xs text-slate-500">{{ __('production.review', ['days' => $site->curing_days]) }}</p>
                        @if($manage)
                            <details class="mt-3" @if(old('form') === 'site-'.$site->id) open @endif>
                                <summary class="cursor-pointer text-sm font-semibold text-blue-700">{{ __('production.edit_site') }}</summary>
                                @include('owner.production.site-form')
                            </details>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
        <section class="{{ $panel }}">
            <h2 class="text-lg font-bold">{{ __('production.ready') }}</h2>
            <p class="mt-1 text-sm text-slate-600">{{ __('production.ready_help') }}</p>
            @if($products->isEmpty())
                <p class="mt-4 rounded-xl bg-slate-50 p-4 text-sm text-slate-700">{{ __('production.no_products') }}</p>
            @else
                <div class="mt-4 overflow-x-auto rounded-xl border border-slate-200">
                    <table class="w-full whitespace-nowrap text-right text-sm tabular-nums">
                        <thead class="bg-slate-50 text-xs text-slate-600">
                            <tr>
                                <th class="p-3 text-left">{{ __('production.product') }}</th>
                                <th class="p-3">{{ __('production.store') }}</th>
                                @foreach($activeSites as $site)<th class="p-3">{{ $site->name }}</th>@endforeach
                                <th class="bg-blue-50 p-3 text-blue-800">{{ __('production.total') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach($products as $product)
                                @php
                                    $store = $product->stockBalances->first()?->quantity ?? '0';
                                    $balances = $product->productionStocks->keyBy('site_id');
                                    $total = $balances->reduce(fn ($sum, $row) => bcadd($sum, $row->quantity, 4), $store);
                                @endphp
                                <tr>
                                    <th class="p-3 text-left font-bold">{{ $product->name }}<span class="block text-xs font-normal text-slate-500">{{ $product->sku }} · {{ $product->productUnits->first()?->unit?->symbol }}</span></th>
                                    <td class="p-3">{{ $quantity($store) }}</td>
                                    @foreach($activeSites as $site)
                                        <td class="p-3">{{ $quantity($balances->get($site->id)?->quantity ?? 0) }}</td>
                                    @endforeach
                                    <td class="bg-blue-50 p-3 font-bold text-blue-800">{{ $quantity($total) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if($activeSites->isNotEmpty())
                    <div class="mt-4 grid items-start gap-3 xl:grid-cols-2">
                        @if($canOpen) @include('owner.production.movement-form', ['type' => 'opening']) @endif
                        @if($canTransfer) @include('owner.production.movement-form', ['type' => 'transfer']) @endif
                    </div>
                @endif
            @endif
        </section>
        <section class="{{ $panel }}">
            <h2 class="text-lg font-bold">{{ __('production.history') }}</h2>
            @if($history->isEmpty())
                <p class="mt-2 text-sm text-slate-500">{{ __('production.none') }}</p>
            @else
                <div class="my-4 overflow-x-auto">
                    <table class="w-full whitespace-nowrap text-left text-sm">
                        <thead class="bg-slate-50 text-xs text-slate-600">
                            <tr>
                                @foreach(['when', 'product', 'movement', 'qty'] as $key)<th class="p-3">{{ __('production.'.$key) }}</th>@endforeach
                                @if($canViewCost)<th class="p-3">{{ __('production.cost_label') }} ({{ $business->currency }})</th>@endif
                                <th class="p-3">{{ __('production.who') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach($history as $entry)
                                <tr>
                                    <td class="p-3 text-slate-500">{{ $entry->created_at->timezone($business->timezone)->format('d M Y H:i') }}</td>
                                    <td class="p-3 font-semibold">{{ $entry->product->name }}<span class="block text-xs font-normal text-slate-500">{{ $entry->product->sku }}</span></td>
                                    <td class="p-3">
                                        {{ match ($entry->type) { 'opening' => __('production.opening'), 'production' => __('production.title'), default => $entry->origin?->name ?? __('production.store') } }} → {{ $entry->destination?->name ?? __('production.store') }}
                                        <span class="block max-w-xs whitespace-normal break-words text-xs text-slate-500">{{ $entry->note }}</span>
                                    </td>
                                    <td class="p-3 font-bold tabular-nums">{{ $quantity($entry->quantity) }} {{ $entry->product->productUnits->first()?->unit?->symbol }}</td>
                                    @if($canViewCost)<td class="p-3 tabular-nums">{{ number_format((float) $entry->unit_cost, 2) }}</td>@endif
                                    <td class="p-3">{{ $entry->actor->name }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $history->links() }}
            @endif
        </section>
    </div>
</x-app-layout>
