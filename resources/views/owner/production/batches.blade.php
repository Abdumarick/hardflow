<details id="batches" class="{{ $panel }} scroll-mt-24" @if($dueCount || request()->has('batches') || old('batch_id')) open @endif>
    <summary class="cursor-pointer text-base font-bold">
        {{ __('production.batches') }}
        <span class="ml-2 inline-block rounded-full bg-slate-100 px-2 py-1 text-xs font-semibold text-slate-700">{{ __('production.curing_now') }} · {{ $pendingCount - $dueCount }}</span>
        <span @class(['ml-1 inline-block rounded-full px-2 py-1 text-xs font-bold', 'bg-amber-100 text-amber-900' => $dueCount, 'bg-slate-100 text-slate-700' => !$dueCount])>{{ __('production.due') }} · {{ $dueCount }}</span>
    </summary>
    <div class="mt-3 divide-y divide-slate-100">
        @foreach($batches as $batch)
            @php
                $remaining = $batch->produced - $batch->damaged;
                $closed = $batch->reviewed_at || !$remaining;
                $due = !$closed && $batch->review_on->toDateString() <= $today;
                $retry = old('batch_id') == $batch->id;
            @endphp
            <article class="py-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold">{{ $batch->product->name }} · {{ $batch->site->name }}</h3>
                        <p class="mt-1 text-xs text-slate-500">#{{ $batch->id }} · {{ $batch->produced_on->format('d M Y') }} · {{ $batch->recorder->name }}</p>
                    </div>
                    <div class="text-sm">
                        <span>{{ __('production.produced') }} <strong>{{ number_format($batch->produced) }}</strong></span>
                        <span class="ml-2">{{ __('production.damaged') }} <strong>{{ number_format($batch->damaged) }}</strong></span>
                    </div>
                    @if($closed)
                        <span class="rounded-lg bg-slate-100 px-3 py-2 text-xs font-bold text-slate-700">
                            {{ __('production.approved') }} · {{ number_format($remaining - $batch->rejected) }}
                            @if($batch->reviewer) · {{ __('production.rejected') }} {{ number_format($batch->rejected) }} · {{ $batch->reviewer->name }} @endif
                        </span>
                    @else
                        <span @class(['rounded-lg px-3 py-2 text-xs font-bold', 'bg-amber-50 text-amber-900' => $due, 'bg-blue-50 text-blue-800' => !$due])>
                            {{ number_format($remaining) }} · {{ __('production.'.($due ? 'due' : 'curing_now')) }} · {{ $batch->review_on->format('d M Y') }}
                        </span>
                    @endif
                </div>
                @if($batch->note)<p class="mt-1 break-words text-xs text-slate-600">{{ $batch->note }}</p>@endif
                @if($due && $canTransfer)
                    @php
                        $lastCost = $canViewCost ? $products->firstWhere('id', $batch->product_id)?->productionStocks->firstWhere('site_id', $batch->site_id)?->average_cost : null;
                        $reject = $retry ? (int) old('rejected') : 0;
                    @endphp
                    <details class="mt-2" @if($retry) open @endif>
                        <summary class="cursor-pointer text-sm font-bold text-blue-700">{{ __('production.inspect') }}</summary>
                        <form method="POST" action="{{ route('owner.production.batches.inspect', $batch) }}"
                              x-data="{ rejected: @js($reject), available: @js($remaining) }"
                              class="mt-3 grid items-end gap-3 rounded-xl bg-slate-50 p-3 text-sm font-semibold sm:grid-cols-3">
                            @csrf
                            <input type="hidden" name="branch_id" value="{{ $branch->id }}">
                            <input type="hidden" name="batch_id" value="{{ $batch->id }}">
                            <label>{{ __('production.rejected') }}
                                <input name="rejected" type="number" x-model.number="rejected" value="{{ $reject }}" required min="0" max="{{ $remaining }}" class="{{ $field }}">
                            </label>
                            <label>{{ __('production.good_cost') }} ({{ $business->currency }})
                                <input name="unit_cost" type="number" min="0.01" step="0.01" :required="rejected < available" :disabled="rejected === available"
                                       value="{{ $retry ? old('unit_cost') : ($lastCost > 0 ? $lastCost : '') }}" class="{{ $field }}">
                            </label>
                            <button class="{{ $primary }}">{{ __('production.finish_inspection') }}</button>
                            <p class="text-sm text-slate-600 sm:col-span-3">{{ __('production.approve_count') }} <strong x-text="Math.max(0, available - rejected).toLocaleString()"></strong></p>
                        </form>
                    </details>
                @endif
            </article>
        @endforeach
    </div>
    {{ $batches->links() }}
</details>
