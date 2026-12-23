<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-xs font-bold uppercase tracking-widest text-blue-700">{{ __('catalogue.management_title') }}</p>
                <h1 class="mt-1 text-2xl font-bold">{{ $product->name }}</h1>
            </div>
            <a class="rounded-xl border bg-white px-4 py-2 text-sm font-bold text-blue-700" href="{{ route('owner.catalogue.index') }}">{{ __('catalogue.all_products') }}</a>
        </div>
    </x-slot>
    <div class="mx-auto max-w-6xl space-y-4 px-3 py-5 sm:px-5">
        @if(session('status'))
            <p role="status" class="rounded-xl bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('status') }}</p>
        @endif
        @if($errors->any())
            <div role="alert" class="rounded-xl bg-rose-50 p-4 text-sm text-rose-800">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif
        <section class="space-y-3 rounded-2xl border bg-white p-4 shadow-sm">
            <form method="GET" action="{{ route('owner.catalogue.products.manage', $product) }}">
                <label for="find-product" class="text-sm font-bold">{{ __('catalogue.find_another') }}</label>
                <div class="mt-2 flex gap-2">
                    <input type="search" id="find-product" name="search" value="{{ $search }}" placeholder="{{ __('catalogue.search_reference') }}"
                           class="min-w-0 flex-1 rounded-xl border-slate-300 text-sm">
                    <button class="rounded-xl bg-blue-700 px-4 py-2 text-sm font-bold text-white">{{ __('catalogue.find_product') }}</button>
                </div>
            </form>
            @if($matches)
                <div class="divide-y">
                    @forelse($matches as $match)
                        <a href="{{ route('owner.catalogue.products.manage', $match) }}" class="flex flex-wrap items-center justify-between gap-2 py-3 text-sm hover:bg-blue-50">
                            <span><strong>{{ $match->name }}</strong> · {{ $match->sku }} @if($match->barcode) · {{ $match->barcode }} @endif</span>
                            <span class="font-bold text-blue-700">{{ __('catalogue.manage') }} →</span>
                        </a>
                    @empty
                        <p role="status" class="py-2 text-sm text-slate-600">{{ __('catalogue.no_matches') }}</p>
                    @endforelse
                </div>
                {{ $matches->links() }}
                <a class="block text-sm font-bold text-blue-700" href="{{ route('owner.catalogue.products.manage', $product) }}">{{ __('catalogue.clear') }}</a>
            @endif
            <nav class="flex justify-between gap-3 border-t pt-3 text-sm font-bold text-blue-700">
                @if($previous)
                    <a rel="prev" href="{{ route('owner.catalogue.products.manage', $previous) }}" title="{{ $previous->name }} · {{ $previous->sku }}">← {{ __('catalogue.previous_product') }}</a>
                @endif
                @if($next)
                    <a rel="next" href="{{ route('owner.catalogue.products.manage', $next) }}" title="{{ $next->name }} · {{ $next->sku }}" class="ml-auto text-right">{{ __('catalogue.next_product') }} →</a>
                @endif
            </nav>
        </section>
        @include('owner.catalogue.partials.product-editor')
    </div>
</x-app-layout>
