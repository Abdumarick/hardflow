@php
    $qty = fn($v)=>rtrim(rtrim(number_format((float)$v,4,'.',''),'0'),'.');
    $tz = $branch->business->timezone;
@endphp
<div hidden data-latest="{{ $latest }}" data-branch="{{ $branch->id }}" data-open="{{ $latestOpen?->id ?? 0 }}"
     data-number="{{ $latestOpen?->sale_number }}" data-url="{{ $latestOpen ? route('owner.stock.show',$latestOpen) : '' }}"></div>
@if($tab==='dashboard')
    <section class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        @foreach($counts+['low'=>$levels->get('low',0),'out'=>$levels->get('out',0)] as $label=>$count)
            @php
                $cardPeriod = $label==='today' && !$period ? ['from'=>$day->toDateString(),'to'=>$day->toDateString()] : $period;
                $cardUrl = in_array($label,['low','out'])
                    ? route('owner.stock.inventory',['filter'=>$label])
                    : route('owner.stock.orders',['filter'=>$label==='today'?'done':$label]+$cardPeriod);
            @endphp
            <a href="{{ $cardUrl }}"
               class="rounded-xl border bg-white p-4 shadow-sm hover:border-blue-400">
                <p class="text-xs font-semibold text-slate-600">{{ __('stock.'.($label==='today' && $period?'completed':$label)) }}</p>
                <p @class(['mt-1 text-3xl font-black','text-blue-700'=>$label==='new','text-emerald-700'=>$label==='today','text-amber-700'=>in_array($label,['low','partial']),'text-rose-700'=>$label==='out'])>{{ $count }}</p>
            </a>
        @endforeach
    </section>
@endif
@if($tab!=='inventory')
    <section>
        <div class="mb-3 flex items-center justify-between">
            <h2 class="font-bold">{{ __('stock.'.($tab==='dashboard'?'open':'orders')) }} ({{ $orders->total() }})</h2>
            @if($tab==='dashboard')<a class="text-sm font-bold text-blue-700" href="{{ route('owner.stock.orders',['filter'=>'all']+$period) }}">{{ __('stock.all') }} →</a>@endif
        </div>
        <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            @forelse($orders as $order)
                @php
                    $check=$order->stockCheck;
                    $closed=$order->status->value==='cancelled'||$order->fulfillment_status->value==='released';
                    $count=$order->items->filter(fn($i)=>bccomp(bcadd($i->released_quantity,$check?->lines[$i->id]['qty']??'0',4),$i->quantity,4)>=0)->count();
                    $label=$closed?($order->status->value==='cancelled'?'cancelled':'done'):($order->status->value==='draft'?'draft':($order->clearedForRelease()?'cleared':'waiting'));
                @endphp
                <a href="{{ route('owner.stock.show',$order) }}" class="space-y-2 rounded-xl border bg-white p-4 shadow-sm hover:border-blue-400">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-mono text-sm font-bold text-blue-700">{{ $order->sale_number }}</span>
                        <span class="text-xs text-slate-500">{{ $order->created_at->timezone($tz)->format('d M Y H:i') }}</span>
                    </div>
                    @if($order->last_release && $order->fulfillment_status->value==='released')
                        <p class="text-xs text-emerald-800">{{ __('stock.completed') }} · {{ \Illuminate\Support\Carbon::parse($order->last_release)->timezone($tz)->format('d M Y H:i') }}</p>
                    @endif
                    <h3 class="font-bold">{{ $order->customer?->name ?? $order->walk_in_name ?? __('sales.walk_in_customer') }}</h3>
                    <p class="text-xs text-slate-600">{{ __('stock.seller') }} · {{ $sellers->get($order->created_by) }}</p>
                    <div class="flex flex-wrap gap-1 text-xs font-semibold">
                        <span @class(['rounded px-2 py-1', 'bg-emerald-50 text-emerald-800'=>in_array($label,['cleared','done']), 'bg-amber-50 text-amber-900'=>!in_array($label,['cleared','done'])])>{{ __('stock.'.$label) }}</span>
                        @if($order->fulfillment_status->value==='partially_released')<span class="rounded bg-violet-50 px-2 py-1 text-violet-800">{{ __('stock.partial') }}</span>@endif
                        @if(!$closed && !$check?->assigned_to && $order->created_at->lt(now()->subMinutes(30)))<span class="rounded bg-rose-50 px-2 py-1 text-rose-800">{{ __('stock.late') }}</span>@endif
                        @if(collect($check?->lines)->contains('short',true))<span class="rounded bg-rose-50 px-2 py-1 text-rose-800">{{ __('stock.short') }}</span>@endif
                    </div>
                    <div class="flex justify-between gap-2 text-xs font-semibold text-slate-600"><span>{{ $check?->keeper?->name ?? ($closed?__('stock.'.$label):__('stock.unassigned')) }}</span><span>{{ $count }} / {{ $order->items->count() }}</span></div>
                    <div class="h-1.5 overflow-hidden rounded bg-slate-100"><div class="h-full bg-blue-600" style="width: {{ 100*$count/max(1,$order->items->count()) }}%"></div></div>
                </a>
            @empty
                <p class="col-span-full rounded-xl border bg-white p-6 text-center text-sm text-slate-500">{{ __('stock.no_orders') }}</p>
            @endforelse
        </div>
        @if($tab==='orders')<div class="mt-4">{{ $orders->links() }}</div>@endif
    </section>
@endif
@if($tab==='inventory')
    <div class="flex flex-wrap justify-between gap-2">
        <h2 class="font-bold">{{ __('stock.current_levels') }} ({{ $rows->count() }})</h2>
        <a href="#movements" class="text-sm font-bold text-blue-700">{{ __('stock.movements') }} ({{ $movements->total() }}) ↓</a>
    </div>
    <p class="text-sm text-slate-600">{{ __('stock.stock_help') }}</p>
    <section class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
        @forelse($rows as $row)
            <article class="rounded-xl border bg-white p-4 shadow-sm">
                <div class="flex items-start justify-between gap-2">
                    <h3 class="text-sm font-bold">{{ $row['product']->name }}</h3>
                    <span @class(['shrink-0 text-xs font-bold','text-rose-700'=>$row['state']==='out','text-amber-700'=>$row['state']==='low','text-emerald-700'=>$row['state']==='available'])>{{ __('stock.'.$row['state']) }}</span>
                </div>
                <p class="text-xs text-slate-500">{{ $row['product']->sku }} · {{ $row['unit'] }}</p>
                <div class="mt-3 grid grid-cols-3 divide-x text-center">
                    @foreach(['physical','reserved','free'] as $field)
                        <div><p class="text-xs text-slate-500">{{ __('stock.'.$field) }}</p><strong>{{ $qty($row[$field]) }}</strong></div>
                    @endforeach
                </div>
                @foreach($row['other'] as $key=>$value)<span class="mr-3 text-xs text-amber-800">{{ __('stock.'.$key) }} · {{ $qty($value) }}</span>@endforeach
            </article>
        @empty
            <p class="text-sm text-slate-600">{{ __('stock.no_stock') }}</p>
        @endforelse
    </section>
@endif
@if($tab!=='orders')
    <div class="grid items-start gap-4 md:grid-cols-2">
        @if($sites->isNotEmpty())
            <section class="divide-y rounded-xl border bg-white">
                <h2 class="p-4 font-bold">{{ __('stock.sites') }}</h2>
                @foreach($sites as $site)
                    <div class="p-4 text-sm">
                        <strong>{{ $site['site'] }} · {{ $site['product'] }}</strong>
                        <p class="mt-1 text-xs"><span class="font-bold text-emerald-700">{{ __('stock.ready') }} {{ $qty($site['ready']) }}</span> · {{ __('stock.curing') }} {{ $site['curing'] }}</p>
                        @if($site['review'])<p class="text-xs text-slate-600">{{ __('stock.review_date') }} {{ $site['review']->format('d M Y') }}</p>@endif
                    </div>
                @endforeach
            </section>
        @endif
        <section id="movements" class="divide-y rounded-xl border bg-white">
            <h2 class="p-4 font-bold">{{ __('stock.movements') }}</h2>
            @forelse($movements as $move)
                <div class="flex items-center justify-between gap-2 p-3 text-sm">
                    <div><strong>{{ $move->product->name }}</strong>
                        <p class="text-xs text-slate-500">{{ str($move->movement_type->value)->headline() }} · {{ $move->occurred_at->timezone($tz)->format('d M Y H:i') }} · {{ $move->actor?->name }}</p>
                        <p class="text-xs text-slate-600">{{ __('stock.balance_change') }} · {{ $qty($move->balance_before) }} → {{ $qty($move->balance_after) }}</p>
                    </div>
                    <strong @class(['text-emerald-700'=>$move->quantity_delta>0,'text-rose-700'=>$move->quantity_delta<0])>{{ $move->quantity_delta>0?'+':'' }}{{ $qty($move->quantity_delta) }}</strong>
                </div>
            @empty
                <p class="p-3 text-sm text-slate-600">{{ __('stock.no_movements') }}</p>
            @endforelse
            @if($tab==='inventory' && $movements->hasPages())
                <div class="p-3">{{ $movements->links('pagination::simple-tailwind') }}</div>
            @elseif($tab==='dashboard')
                <a class="block p-3 text-sm font-bold text-blue-700" href="{{ route('owner.stock.inventory',$period) }}#movements">{{ __('stock.movement_filter') }} →</a>
            @endif
        </section>
    </div>
@endif
