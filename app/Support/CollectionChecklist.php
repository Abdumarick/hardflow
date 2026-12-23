<?php

namespace App\Support;

use App\Models\Sale;
use Illuminate\Support\Collection;

final class CollectionChecklist
{
    /** Work out quantities at the time of this release, even when reprinting an older slip. */
    public static function forSale(Sale $sale, ?string $releaseId): array
    {
        $releases = $sale->releases->whereIn('status', ['draft', 'confirmed']);
        $confirmed = $releases->where('status', 'confirmed')->sortBy([['confirmed_at', 'asc'], ['id', 'asc']]);
        $release = $releaseId ? $releases->firstWhere('public_id', $releaseId) : $releases->firstWhere('status', 'draft');
        abort_if($releaseId && ! $release, 404);
        $outstanding = $sale->items->contains(fn ($item) => bccomp($item->quantity, $item->released_quantity, 4) > 0);
        if (! $release && ! $outstanding) {
            $release = $confirmed->last();
        }
        $completed = $release?->status === 'confirmed';
        $previous = $completed ? $confirmed->takeUntil(fn ($prior) => $prior->is($release)) : $confirmed;
        $before = self::quantities($previous);
        $current = $release ? self::quantities(collect([$release])) : [];
        $rows = [];
        foreach ($sale->items as $item) {
            $prior = $completed ? ($before[$item->id] ?? '0') : $item->released_quantity;
            $left = bcsub($item->quantity, $prior, 4);
            $collect = $release ? ($current[$item->id] ?? '0') : $left;
            if (bccomp($collect, '0', 4) <= 0) {
                continue;
            }
            abort_if(bccomp($collect, $left, 4) > 0, 409, __('printing.stale'));
            $rows[] = [
                'id' => $item->id, 'name' => $item->product->name, 'sku' => $item->product->sku,
                'unit' => $item->productUnit->unit->symbol, 'ordered' => $item->quantity,
                'previous' => $prior, 'collect' => $collect, 'remaining' => bcsub($left, $collect, 4),
            ];
        }
        abort_if(! $rows, 409, __('printing.stale'));

        return [
            'reference' => $release?->release_number ?? $sale->sale_number.'-CHECK-'.($confirmed->count() + 1),
            'release' => $release, 'completed' => $completed, 'rows' => $rows,
        ];
    }

    private static function quantities(Collection $releases): array
    {
        $result = [];
        foreach ($releases as $release) {
            foreach ($release->items as $line) {
                $result[$line->sale_item_id] = bcadd($result[$line->sale_item_id] ?? '0', $line->quantity, 4);
            }
        }

        return $result;
    }
}
