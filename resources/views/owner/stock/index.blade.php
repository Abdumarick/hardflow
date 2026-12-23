<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div><p class="text-xs font-bold uppercase tracking-widest text-blue-700">{{ $branch->name }}</p>
                <h1 class="text-2xl font-black">{{ __('stock.title') }}</h1></div>
            <div class="flex items-center gap-3 text-xs font-semibold text-slate-600">
                <span id="live-status" data-failed="{{ __('stock.offline') }}">{{ __('stock.live') }}</span>
                <label class="cursor-pointer"><input id="stock-sound" type="checkbox" class="rounded border-slate-300"
                    data-user="{{ auth()->id() }}" data-lang="{{ app()->getLocale()==='sw'?'sw-TZ':'en' }}"
                    data-enabled="{{ __('stock.voice_on') }}" data-voice="{{ __('stock.announcement') }}"> {{ __('stock.sound') }}</label>
            </div>
        </div>
    </x-slot>
    <div class="mx-auto max-w-6xl space-y-4 px-3 py-5 sm:px-5">
        @include('owner.stock.nav')
        @include('owner.stock.alerts',['audience'=>'keeper'])
        @php
            $keep = request()->only(['filter','q','direction']);
            $ranges = [
                'previous_day'=>[$first->subDay(),$first->subDay()],
                'yesterday'=>[$day->subDay(),$day->subDay()],
                'this_day'=>[$day,$day],
                'next_day'=>[$last->addDay(),$last->addDay()],
                'week'=>[$day->subDays(6),$day],
                'month'=>[$day->startOfMonth(),$day],
            ];
        @endphp
        <form method="GET" class="space-y-3 rounded-xl border bg-white p-3 shadow-sm">
            <div class="flex flex-wrap items-center gap-2 text-xs font-semibold">
                <a href="{{ route(request()->route()->getName(), $keep) }}" @class(['rounded-lg border px-3 py-2','bg-blue-700 text-white'=>!$period])>{{ __('stock.any_date') }}</a>
                @foreach($ranges as $key=>[$a,$b])
                    @php($range = ['from'=>$a->toDateString(),'to'=>$b->toDateString()])
                    <a href="{{ route(request()->route()->getName(), $range + $keep) }}"
                       @class(['rounded-lg border px-3 py-2 hover:border-blue-400','bg-blue-700 text-white'=>$period===$range && in_array($key,['yesterday','this_day','week','month'])])>{{ __('stock.'.$key) }}</a>
                @endforeach
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @foreach(['from','to'] as $field)
                    <label class="text-xs font-semibold">{{ __('stock.'.$field) }}
                        <input type="date" name="{{ $field }}" value="{{ $period[$field] ?? '' }}" class="rounded-lg border-slate-300 text-sm">
                    </label>
                @endforeach
                @if($tab!=='dashboard')
                <input name="q" value="{{ $q }}" class="min-w-0 flex-auto rounded-lg border-slate-300 text-sm" placeholder="{{ $tab==='inventory'?__('sales.search'):__('stock.search') }}">
                <select name="filter" class="rounded-lg border-slate-300 text-sm">
                    @foreach($tab==='orders'?['open','mine','new','checking','partial','done','all']:['all_stock','available','low','out'] as $option)
                        <option value="{{ $option }}" @selected($filter===$option || ($option==='done' && $filter==='today'))>{{ __('stock.'.$option) }}</option>
                    @endforeach
                </select>
                @endif
                @if($tab==='inventory')
                    <select name="direction" aria-label="{{ __('stock.movement_filter') }}" class="rounded-lg border-slate-300 text-sm">
                        <option value="">{{ __('stock.movement_filter') }}</option>
                        <option value="in" @selected($direction==='in')>{{ __('stock.stock_in') }}</option>
                        <option value="out" @selected($direction==='out')>{{ __('stock.stock_out') }}</option>
                    </select>
                @endif
                <button class="rounded-lg bg-blue-700 px-4 py-2.5 text-sm font-bold text-white">{{ __('stock.apply') }}</button>
                <a class="px-2 text-sm font-bold text-slate-600" href="{{ url()->current() }}">{{ __('stock.reset') }}</a>
            </div>
            @if($period || $direction)
                <p class="text-xs text-slate-600">{{ __('stock.'.$tab.'_date_help') }}</p>
            @endif
        </form>
        <a hidden id="incoming" role="status" href="{{ route('owner.stock.orders') }}" class="rounded-xl bg-blue-700 px-4 py-3 text-sm font-bold text-white">{{ __('stock.incoming') }} · <span></span> →</a>
        <div id="stock-feed" class="space-y-5">@include('owner.stock.live')</div>
    </div>
</x-app-layout>
