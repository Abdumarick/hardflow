@php
    $check=$sale->stockCheck;
    $finished=$sale->status->value==='cancelled'||$sale->fulfillment_status->value==='released';
    $checked=$sale->items->filter(fn($i)=>bccomp(bcadd($i->released_quantity,$check?->lines[$i->id]['qty']??'0',4),$i->quantity,4)>=0)->count();
@endphp
<section class="rounded-xl border bg-white p-4 text-sm shadow-sm" data-revision="{{ $check?->revision??0 }}">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <strong>{{ __('stock.progress') }} · {{ $checked }} / {{ $sale->items->count() }}</strong>
        <span class="font-semibold">{{ $sale->status->value==='cancelled'?__('stock.cancelled'):($check?->keeper?->name ?? ($finished ? __('stock.completed') : __('stock.unassigned'))) }}</span>
        @if(auth()->user()->hasPermissionInBusiness(\App\Enums\PermissionName::StockManage,$sale->business_id))
            <a class="font-bold text-blue-700 underline" href="{{ route('owner.stock.show',$sale) }}">{{ __('stock.view') }}</a>
        @endif
    </div>
    @if($sale->fulfillment_status->value==='partially_released')
        <p class="mt-1 font-bold text-blue-700">{{ __('stock.partial') }}</p>
    @endif
    @foreach($sale->items as $line)
        @if($line->released_quantity>0 || ($check?->lines[$line->id]['qty']??0)>0)
            <p class="mt-1 text-xs text-slate-600">{{ $line->product->name }} · {{ __('printing.collected') }} {{ (float)$line->released_quantity }} / {{ (float)$line->quantity }} · {{ __('stock.checked') }} {{ (float)($check?->lines[$line->id]['qty']??0) }}</p>
        @endif
        @if($check?->lines[$line->id]['short']??false)
            <p class="mt-1 font-semibold text-rose-700">{{ __('stock.short') }} · {{ $line->product->name }}</p>
        @endif
    @endforeach
    @if(!$finished && $sale->status->value==='confirmed')
        <p @class(['mt-2 text-xs font-bold','text-emerald-800'=>$sale->clearedForRelease(),'text-amber-800'=>!$sale->clearedForRelease()])>{{ $sale->clearedForRelease()?__('stock.cleared'):__('stock.blocked') }}</p>
        @if($sale->payment_status->value!=='paid' && auth()->user()->hasPermissionInBusiness(\App\Enums\PermissionName::StockAuthorizeCredit,$sale->business_id))
            <form class="mt-2 flex flex-wrap items-center gap-2" method="POST" action="{{ route('owner.stock.update',[$sale,$check?->credit_by?'revoke':'credit']) }}">
                @csrf
                <input name="revision" type="hidden" value="{{ $check?->revision??0 }}">
                @if(!$check?->credit_by)
                    <label><input type="checkbox" name="confirmed" value="1" required class="rounded border-slate-300"> {{ __('stock.credit_note') }}</label>
                @else
                    <strong>{{ __('stock.credit_ok') }}</strong>
                @endif
                <button class="rounded-lg border px-3 py-2 text-xs font-bold text-blue-700">{{ __('stock.'.($check?->credit_by?'revoke':'credit')) }}</button>
            </form>
        @endif
    @endif
</section>
