@php
    $issues = collect($importPreview['errors']);
    $eligible = $issues->filter(fn ($error) => ($error['comparison']['can_create'] ?? false)
        && empty($error['comparison']['same_name']))->pluck('row')->all();
    $choices = array_fill_keys($issues->pluck('row')->all(), 'keep');
@endphp
<form method="POST" action="{{ route('owner.catalogue.import.recheck') }}" class="space-y-3"
      x-data="{ choices: @js($choices), eligible: @js($eligible) }">
    @csrf
    <input type="hidden" name="token" value="{{ $importPreview['token'] }}">
    <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900">
        <h3 class="font-black">Rows requiring correction · {{ $importPreview['blocked'] }}</h3>
        <p class="mt-1">Compare each CSV row with the catalogue. Correct its identifiers, skip it or leave it blocked. Rechecking only changes this preview.</p>
        @if($eligible)
            <p class="mt-2">For genuinely new products, you can leave the conflicting barcode blank. The existing product keeps its barcode. The bulk option excludes rows with a matching name in the catalogue.</p>
        @endif
        @if($issues->count() < $importPreview['blocked'])
            <p class="mt-2 font-bold">Showing the first {{ $issues->count() }} issues. Resolve these and recheck to see the next rows.</p>
        @endif
    </div>
    <div class="flex flex-wrap items-center gap-2 text-xs font-bold">
        @if($eligible)
            <button type="button" @click="eligible.forEach(row => choices[row] = 'create')"
                    class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-blue-800">Set {{ count($eligible) }} eligible rows to new without barcodes</button>
        @endif
        <button type="button" @click="Object.keys(choices).forEach(row => choices[row] = 'skip')"
                class="rounded-lg border px-3 py-2 text-slate-700">Skip all shown issues</button>
        <button type="button" @click="Object.keys(choices).forEach(row => choices[row] = 'keep')"
                class="rounded-lg px-3 py-2 text-slate-600 hover:bg-slate-100">Clear selections</button>
    </div>
    <div class="divide-y overflow-hidden rounded-xl border">
        <div class="hidden grid-cols-3 gap-4 bg-slate-50 px-4 py-3 text-xs font-bold uppercase tracking-wide text-slate-600 md:grid">
            <span>CSV product</span><span>Saved product</span><span>Action for this row</span>
        </div>
        @foreach($issues as $error)
            @php
                $line = $error['row'];
                $comparison = $error['comparison'] ?? null;
                $csv = $comparison['csv'] ?? null;
            @endphp
            <div class="space-y-3 p-4 text-sm" x-data="{ sku: @js($csv['sku'] ?? ''), barcode: @js($csv['barcode'] ?? '') }">
                <p class="text-rose-800"><strong>Row {{ $line }}</strong> · {{ $error['message'] }}</p>
                <div class="grid gap-4 md:grid-cols-3">
                    @if($comparison)
                        <div class="min-w-0 break-words">
                            <p class="text-xs font-bold uppercase text-slate-500 md:hidden">CSV product</p>
                            <p class="font-bold text-slate-950">{{ $csv['name'] }}</p>
                            <p>SKU · {{ filled($csv['sku']) ? $csv['sku'] : '—' }}</p>
                            <p>Barcode · {{ filled($csv['barcode']) ? $csv['barcode'] : '—' }}</p>
                            <p>Unit · <strong>{{ $csv['unit'] }}</strong></p>
                            @if(!empty($comparison['same_name']))
                                <details class="mt-2 rounded-lg bg-amber-50 p-3 text-xs text-amber-900">
                                    <summary class="cursor-pointer font-bold">This name already exists. Check saved identifiers.</summary>
                                    <p class="mt-2">Choose only if this is the same item. Showing up to 10 products.</p>
                                    @foreach($comparison['same_name'] as $candidate)
                                        <button type="button" class="mt-2 block w-full rounded-lg border border-amber-200 bg-white p-2 text-left"
                                                @click="sku = @js($candidate['sku']); barcode = @js($candidate['barcode'] ?? ''); choices[{{ $line }}] = 'correct'">
                                            <strong>Use SKU {{ $candidate['sku'] }}</strong>
                                            <span class="block">Barcode {{ $candidate['barcode'] ?? '—' }} · {{ $candidate['unit'] ?? 'No base unit' }} @unless($candidate['active']) (inactive) @endunless</span>
                                        </button>
                                    @endforeach
                                </details>
                            @endif
                        </div>
                        <div class="min-w-0 space-y-3 break-words">
                            @foreach($comparison['existing'] as $saved)
                                <div>
                                    <p class="text-xs font-bold text-blue-700">Matched by {{ $saved['via'] }}</p>
                                    <p class="font-bold text-slate-950">{{ $saved['name'] }} @unless($saved['active']) (inactive) @endunless</p>
                                    <p>SKU · {{ $saved['sku'] }}</p>
                                    <p>Barcode · {{ filled($saved['barcode']) ? $saved['barcode'] : '—' }}</p>
                                    <p>Base unit · <strong>{{ $saved['unit'] ?? 'Missing' }}</strong></p>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="text-slate-600 md:col-span-2">Correct the source file and upload it again, or skip this row for this batch.</p>
                    @endif
                    <div class="space-y-2">
                        <select name="choices[{{ $line }}][action]" x-model="choices[{{ $line }}]" aria-label="Action for row {{ $line }}"
                                class="w-full rounded-lg border-slate-300 text-sm">
                            <option value="keep">Leave blocked</option>
                            @if($comparison)
                                <option value="correct">Correct SKU or barcode</option>
                                @if($comparison['can_create'])<option value="create">New product without barcode</option>@endif
                            @endif
                            <option value="skip">Skip this row</option>
                        </select>
                        @if($comparison)
                            <fieldset x-cloak x-show="choices[{{ $line }}] === 'correct'" :disabled="choices[{{ $line }}] !== 'correct'" class="space-y-2">
                                @foreach(['sku' => 'SKU', 'barcode' => 'Barcode'] as $field => $label)
                                    <label class="block text-xs font-bold">{{ $label }}
                                        <input name="choices[{{ $line }}][{{ $field }}]" x-model="{{ $field }}" value="{{ $csv[$field] }}" maxlength="255"
                                               class="mt-1 w-full rounded-lg border-slate-300 text-sm font-normal">
                                    </label>
                                @endforeach
                                <p class="text-xs text-slate-600">Use the saved identifiers to update that product. Unused identifiers can create a new product. Check the result below after rechecking.</p>
                            </fieldset>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
    <div class="sticky bottom-0 flex flex-wrap items-center justify-between gap-3 border-t bg-white py-3">
        <p class="text-xs text-slate-600">Your original CSV stays unchanged. Approval is a separate step.</p>
        <button class="rounded-xl bg-blue-700 px-5 py-2.5 text-sm font-bold text-white">Apply choices and recheck</button>
    </div>
</form>
