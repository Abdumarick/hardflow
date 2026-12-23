<nav id="sale-print" aria-label="{{ __('printing.menu') }}" class="flex flex-wrap items-center gap-2 rounded-xl border bg-white p-3 text-sm shadow-sm">
    <span class="px-2 font-bold text-slate-600">{{ __('printing.menu') }}</span>
    @foreach($sale->status === \App\Enums\SaleStatus::Draft ? ['order', 'invoice'] : ['receipt', 'collection', 'copies', 'invoice'] as $kind)
        <a href="{{ route('owner.sales.documents', ['sale' => $sale, 'kind' => $kind]) }}" data-sales-document
           class="rounded-lg border border-blue-100 bg-blue-50 px-3 py-2 font-semibold text-blue-800 hover:bg-blue-100">{{ __('printing.'.$kind) }}</a>
    @endforeach
    @if($sale->releases->where('status', 'confirmed')->isNotEmpty())
        <details class="w-full px-2 py-1">
            <summary class="cursor-pointer font-semibold text-slate-600">{{ __('printing.past') }}</summary>
            <div class="mt-2 flex flex-wrap gap-3">
                @foreach($sale->releases->where('status', 'confirmed') as $release)
                    <a class="font-bold text-blue-700 underline" data-sales-document
                       href="{{ route('owner.sales.documents', ['sale' => $sale, 'kind' => 'collection', 'release' => $release->public_id]) }}">{{ $release->release_number }}</a>
                @endforeach
            </div>
        </details>
    @endif
</nav>
