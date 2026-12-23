<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\StockBalance;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StockAvailability
{
    // The outstanding quantities are the reservations. Cancellation and partial releases
    // therefore take effect in the same transaction, including for pre-existing orders.
    public static function reserved(int $branch, int|array|null $product = null, bool $lock = false, ?int $exceptSaleId = null): array
    {
        $rows = DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')
            ->where('s.branch_id', $branch)->where('s.status', 'confirmed')
            ->whereColumn('i.quantity', '>', 'i.released_quantity')
            ->when($product !== null, fn ($q) => $q->whereIn('i.product_id', (array) $product))
            ->when($exceptSaleId !== null, fn ($q) => $q->where('s.id', '<>', $exceptSaleId))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['i.product_id', 'i.quantity', 'i.released_quantity', 'i.conversion_factor']);
        $totals = [];
        foreach ($rows as $row) {
            $qty = bcmul(bcsub($row->quantity, $row->released_quantity, 4), $row->conversion_factor, 4);
            $totals[$row->product_id] = bcadd($totals[$row->product_id] ?? '0', $qty, 4);
        }

        return $totals;
    }

    // Stock committed to this order is still available to its keeper. Compare all
    // lines of the same product together, even when sold in different units.
    public static function forOrder(Sale $sale): array
    {
        $products = $sale->items->groupBy('product_id');
        $ids = $products->keys()->all();
        $balances = StockBalance::where('business_id', $sale->business_id)
            ->where('branch_id', $sale->branch_id)->where('stock_status', 'available')
            ->whereIn('product_id', $ids)->pluck('quantity', 'product_id');
        $otherOrders = self::reserved($sale->branch_id, $ids, exceptSaleId: $sale->id);
        $result = [];
        foreach ($products as $product => $items) {
            $physical = $balances->get($product, '0');
            $available = self::free($physical, $otherOrders[$product] ?? '0');
            $needed = $items->reduce(fn ($total, $item) => bcadd($total, bcmul(
                bcsub($item->quantity, $item->released_quantity, 4), $item->conversion_factor, 4
            ), 4), '0');
            $status = match (true) {
                bccomp($available, $needed, 4) >= 0 => 'in_stock',
                bccomp($physical, '0', 4) <= 0 => 'out_of_stock',
                bccomp($available, '0', 4) === 0 => 'fully_reserved',
                default => 'insufficient_stock',
            };
            foreach ($items as $item) {
                $result[$item->id] = [
                    'physical' => bcdiv($physical, $item->conversion_factor, 4),
                    'available' => bcdiv($available, $item->conversion_factor, 4),
                    'total_needed' => $items->count() > 1 ? bcdiv($needed, $item->conversion_factor, 4) : null,
                    'status' => $status,
                ];
            }
        }

        return $result;
    }

    public static function free(string $physical, string $reserved): string
    {
        $free = bcsub($physical, $reserved, 4);

        return bccomp($free, '0', 4) < 0 ? '0.0000' : $free;
    }

    // A balance lock serializes confirmations. Use a current read for other orders
    // even when checkout started its transaction before a competing checkout.
    public static function lockedFree(int $branch, int $product, string $physical): string
    {
        return self::free($physical, self::reserved($branch, $product, true)[$product] ?? '0');
    }

    public static function assertCanConfirm(Sale $sale): void
    {
        foreach ($sale->items->groupBy('product_id')->sortKeys() as $product => $items) {
            $balance = StockBalance::where('branch_id', $sale->branch_id)->where('product_id', $product)
                ->where('stock_status', 'available')->lockForUpdate()->first();
            $free = self::lockedFree($sale->branch_id, $product, $balance?->quantity ?? '0');
            $needed = $items->reduce(fn ($sum, $item) => bcadd($sum, bcmul($item->quantity, $item->conversion_factor, 4), 4), '0');
            if (bccomp($needed, $free, 4) > 0) {
                throw ValidationException::withMessages(['sale' => __('stock.insufficient',['product' => $items->first()->product->name])]);
            }
        }
    }
}
