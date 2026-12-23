<x-app-layout>
    <x-slot name="header">
        <p class="text-xs font-bold uppercase tracking-widest text-blue-700">{{ $branch->name }} · {{ __('stock.title') }}</p>
        <h1 class="text-xl font-bold">{{ $sale->sale_number }}</h1>
    </x-slot>
    @php
        $qty=fn($v)=>rtrim(rtrim(number_format((float)$v,4,'.',''),'0'),'.');
        $closed=$sale->status->value==='cancelled'||$sale->fulfillment_status->value==='released';
        $mine=!$closed && $check?->assigned_to===auth()->id();
        $cleared=$sale->clearedForRelease();
        $state=$closed?($sale->status->value==='cancelled'?'cancelled':'done'):($sale->status->value==='draft'?'draft':($cleared?'cleared':'waiting'));
        $action=fn($key)=>route('owner.stock.update',[$sale,$key]);
        $revision=$check?->revision??0;
        $canHandoff=$mine || auth()->user()->hasPermissionInBusiness(\App\Enums\PermissionName::StockAuthorizeCredit,$branch->business_id);
    @endphp
    <div class="mx-auto max-w-3xl space-y-4 px-3 py-5 sm:px-5">
        @include('owner.stock.nav',['tab'=>'orders'])
        <section class="space-y-3 rounded-xl border bg-white p-4 shadow-sm">
            <div class="flex flex-wrap justify-between gap-2">
                <div><h2 class="text-lg font-bold">{{ $sale->customer?->name ?? $sale->walk_in_name ?? __('sales.walk_in_customer') }}</h2>
                    <p class="text-xs text-slate-500">{{ __('stock.seller') }} · {{ $seller }} · {{ $sale->created_at->timezone($branch->business->timezone)->format('d M Y H:i') }}</p>
                </div>
                <span @class(['self-start rounded px-2 py-1 text-xs font-bold',$cleared?'bg-emerald-50 text-emerald-800':'bg-amber-50 text-amber-900'])>{{ __('stock.'.$state) }}</span>
            </div>
            @unless($closed)
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span>{{ __('stock.keeper') }} · <strong>{{ $check?->keeper?->name??__('stock.unassigned') }}</strong></span>
                    @if(!$check?->assigned_to || $canHandoff)
                        <form method="POST" action="{{ $action($check?->assigned_to?'handoff':'claim') }}">
                            @csrf
                            <input type="hidden" name="revision" value="{{ $revision }}">
                            <button data-mutate @class(['rounded-lg px-3 py-2 font-bold',$check?->assigned_to?'border text-blue-700':'bg-blue-700 text-white'])>{{ __('stock.'.($check?->assigned_to?'handoff':'claim')) }}</button>
                        </form>
                    @endif
                </div>
                @if($draft)
                    <div class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                        <strong>{{ __('stock.pending') }} · {{ $draft->release_number }}</strong>
                        <p>{{ __('stock.match_draft') }}</p>
                        @if($mine)
                            <form action="{{ $action('void-draft') }}" method="POST" class="mt-2">
                                @csrf
                                <input type="hidden" name="revision" value="{{ $revision }}">
                                <input type="hidden" name="draft" value="{{ $draft->public_id }}">
                                <label><input type="checkbox" name="confirmed" required value="1" class="rounded"> {{ __('stock.void') }}</label>
                                <button data-mutate class="ml-2 font-bold underline">{{ __('stock.void') }}</button>
                            </form>
                        @endif
                    </div>
                @endif
            @endunless
        </section>
        <section id="picking" data-revision="{{ $revision }}" data-save="{{ $mine?$action('save'):'' }}" data-state="{{ $state }}" data-draft="{{ $draft?->public_id }}"
                 data-saving="{{ __('stock.saving') }}" data-saved="{{ __('stock.saved') }}" data-failed="{{ __('stock.failed') }}" data-offline="{{ __('stock.offline') }}">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2 text-sm font-semibold">
                <span>{{ __('stock.checked') }} · <strong id="progress"></strong> / {{ $sale->items->count() }}</span>
                @unless($closed)<label><input type="checkbox" id="remaining" class="rounded border-slate-300"> {{ __('stock.show_remaining') }}</label>@endunless
            </div>
            @if($mine)<p class="mb-3 text-xs text-slate-600">{{ __('stock.short_help') }}</p>@endif
            <div class="space-y-3">
                @foreach($sale->items as $item)
                    @php
                        $left=bcsub($item->quantity,$item->released_quantity,4);
                        $line=$check?->lines[$item->id]??[];
                        $amount=$line['qty']??'0';
                        $canEdit=$mine && (float)$left>0;
                        $unit=$item->productUnit->unit->symbol;
                        $stock=$availability[$item->id];
                        $reported=($line['short']??false) && bccomp($amount,$left,4)<0;
                    @endphp
                    <article data-item="{{ $item->id }}" data-left="{{ $qty($left) }}" data-unit="{{ $unit }}" class="rounded-xl border bg-white p-4 shadow-sm">
                        <div class="flex items-start gap-3">
                            <input type="checkbox" data-tick aria-label="{{ __('stock.checked') }} {{ $item->product->name }}" @disabled(!$canEdit) class="mt-1 h-6 w-6 shrink-0 rounded-md border-slate-400 text-emerald-600">
                            <div class="min-w-0 flex-1">
                                <h3 class="font-bold">{{ $item->product->name }}</h3>
                                <p class="text-xs text-slate-500">{{ $item->product->sku }} · {{ $unit }}</p>
                            </div>
                            <div class="text-right">
                                @if($closed || $left==0)
                                    <strong class="text-sm text-slate-600">{{ $state==='cancelled' ? __('stock.cancelled') : __('printing.collected') }}</strong>
                                @else
                                    <p class="text-xs text-slate-600">{{ __('stock.needed') }}</p>
                                    <strong class="text-lg text-blue-800">{{ $qty($left) }} {{ $unit }}</strong>
                                @endif
                            </div>
                        </div>
                        <div data-stock-summary class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg bg-slate-50 px-2 py-2 text-sm" aria-live="polite">
                            @if(!$closed && $left>0)
                                <span @if($stock['status']==='in_stock') data-in-stock @if($reported) hidden @endif @endif
                                    @class(['rounded-md px-2 py-1 text-xs font-bold',
                                    'bg-emerald-50 text-emerald-800'=>$stock['status']==='in_stock',
                                    'bg-rose-50 text-rose-700'=>$stock['status']==='out_of_stock',
                                    'bg-amber-50 text-amber-900'=>in_array($stock['status'],['fully_reserved','insufficient_stock']),
                                ])>{{ __('stock.'.$stock['status']) }}</span>
                            @endif
                            <span>{{ __('stock.in_store') }} · <strong>{{ $qty($stock['physical']) }} {{ $unit }}</strong></span>
                            @if(!$closed && $left>0)
                                <span>{{ __('stock.for_order') }} · <strong>{{ $qty($stock['available']) }} {{ $unit }}</strong></span>
                                @if($stock['total_needed']!==null)
                                    <span>{{ __('stock.total_needed') }} · <strong>{{ $qty($stock['total_needed']) }} {{ $unit }}</strong></span>
                                @endif
                            @endif
                        </div>
                        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600">
                            <span>{{ __('printing.ordered') }} · {{ $qty($item->quantity) }}</span>
                            <span>{{ __('printing.collected') }} · {{ $qty($item->released_quantity) }}</span>
                            @if($draft)<strong>{{ __('stock.slip_qty') }} · {{ $qty($draft->items->firstWhere('sale_item_id',$item->id)?->quantity??0) }}</strong>@endif
                        </div>
                        <div @if(!$left || $left==0 || $closed) hidden @endif>
                            <div class="mt-3 flex flex-wrap items-center gap-3 border-t pt-3 text-sm">
                                <label class="font-semibold">{{ __('printing.collect') }}
                                    <input data-qty type="number" step="0.0001" min="0" max="{{ $qty($left) }}" value="{{ $qty($amount) }}" required @disabled(!$canEdit)
                                           class="ml-1 w-28 rounded-lg border-slate-300 text-sm font-bold">
                                </label>
                                <span class="text-xs">{{ __('stock.later') }} · <strong data-later></strong></span>
                                <label data-report @if(!$reported && (!$canEdit || $amount==$left)) hidden @endif class="font-semibold text-slate-600">
                                    <input data-short type="checkbox" @checked($reported) @disabled(!$canEdit) class="rounded border-slate-300 text-rose-600">
                                    <span data-report-action @if($reported) hidden @endif>{{ __('stock.report_missing') }}</span>
                                    <span data-reported @unless($reported) hidden @endunless class="text-rose-700">{{ __('stock.reported') }}</span>
                                </label>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
            <div class="sticky bottom-0 z-10 mt-3 space-y-2 rounded-xl border bg-white p-3 shadow-lg">
                <p id="save-status" role="status" class="text-sm font-semibold text-slate-600"></p>
                <button id="retry" hidden class="font-bold text-blue-700 underline">{{ __('stock.retry') }}</button>
                <a id="reload" hidden href="{{ url()->current() }}" class="font-bold text-blue-700 underline">{{ __('stock.reload') }}</a>
                @if($mine)
                    @if($cleared)
                        <p id="release-help" role="status" class="rounded-lg bg-amber-50 p-3 text-sm font-semibold text-amber-900"
                           data-empty="{{ __('stock.release_empty') }}" data-wait="{{ __('stock.release_wait') }}"
                           data-invalid="{{ __('stock.release_invalid') }}" data-retry="{{ __('stock.release_retry') }}"
                           data-stale="{{ __('stock.stale') }}">{{ __('stock.release_loading') }}</p>
                        <button id="review-release" disabled aria-describedby="release-help" class="w-full rounded-lg bg-blue-700 px-4 py-3 font-bold text-white disabled:opacity-50">{{ __('stock.review') }}</button>
                    @else
                        <p class="text-sm font-semibold text-amber-900">{{ __('stock.'.($state==='draft'?'release_draft':'release_payment')) }}</p>
                    @endif
                @elseif(!$closed)
                    <p class="text-sm font-semibold text-amber-900">{{ $check?->assigned_to ? __('stock.release_assigned', ['keeper'=>$check->keeper?->name ?? __('stock.keeper')]) : __('stock.release_claim') }}</p>
                @endif
            </div>
            @if($mine && $cleared)
                <dialog id="release-review" class="m-auto w-11/12 max-w-md rounded-2xl bg-white p-5 shadow-xl backdrop:bg-slate-900/50">
                    <h2 class="text-lg font-bold">{{ __('stock.review') }} · {{ $sale->sale_number }}</h2>
                    <p class="mt-2 text-sm">{{ __('stock.confirm_help') }}</p>
                    <ul id="quantities" class="my-4 divide-y text-sm"></ul>
                    <form method="POST" action="{{ $action('release') }}" class="space-y-2">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $revision }}">
                        <button name="confirmed" value="1" data-mutate class="w-full rounded-lg bg-emerald-700 p-3 font-bold text-white">{{ __('stock.confirm') }}</button>
                        <button type="button" autofocus onclick="this.closest('dialog').close()" class="w-full rounded-lg border p-3 font-bold">{{ __('stock.back') }}</button>
                    </form>
                </dialog>
            @endif
            <p hidden id="changed">{{ __('stock.review_changes') }}</p>
        </section>
        @if($sale->releases->where('status','confirmed')->isNotEmpty())
            <section class="rounded-xl border bg-white p-4 text-sm">
                <h2 class="font-bold">{{ __('stock.history') }}</h2>
                @foreach($sale->releases->where('status','confirmed')->sortByDesc('id') as $release)
                    <details class="mt-2 border-t pt-2">
                        <summary class="cursor-pointer font-semibold">{{ $release->release_number }} · {{ $keepers->get($release->confirmed_by) }} · {{ $release->confirmed_at?->timezone($branch->business->timezone)->format('d M H:i') }}</summary>
                        @foreach($release->items as $record)
                            <p class="mt-1">{{ $sale->items->firstWhere('id',$record->sale_item_id)?->product?->name }} · {{ $qty($record->quantity) }}</p>
                        @endforeach
                    </details>
                @endforeach
            </section>
        @endif
    </div>
</x-app-layout>
