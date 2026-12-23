<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Business;
use App\Models\User;
use App\Support\ProductDeletionStatus;
use App\Support\ProductResetBackup;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ResetProductsAction
{
    // Parent rows precede their children. Delete in reverse dependency order.
    public const TABLES = [
        'products' => 'Products',
        'product_units' => 'Product unit assignments',
        'product_prices' => 'Price records',
        'product_branch_settings' => 'Branch stock settings',
        'stock_balances' => 'Stock balances',
        'stock_movements' => 'Stock movements',
        'stock_counts' => 'Stock counts left empty',
        'stock_count_items' => 'Stock count lines',
        'stock_adjustments' => 'Adjustments left empty',
        'stock_adjustment_items' => 'Adjustment lines',
    ];

    public function __construct(private ProductResetBackup $backup) {}

    /** A null selection explicitly means the entire business catalogue. */
    public function preview(User $actor, Business $business, ?array $selection): array
    {
        Gate::forUser($actor)->authorize('resetProducts', $business);
        [$rows, $blocked] = $this->snapshot($business, $selection, false);

        return [
            'counts' => array_map('count', $rows),
            'blocked' => $blocked,
            'digest' => $this->backup->digest($rows),
            'products' => $rows['products']->map(fn ($p) => [
                'name' => $p->name, 'sku' => $p->sku, 'barcode' => $p->barcode,
            ])->all(),
            'stocked' => $rows['stock_balances']->where('quantity', '!=', 0)->pluck('product_id')->unique()->count(),
        ];
    }

    public function execute(User $actor, Business $business, array $review, string $reason): int
    {
        Gate::forUser($actor)->authorize('resetProducts', $business);

        return DB::transaction(function () use ($actor, $business, $review, $reason) {
            [$rows, $blocked] = $this->snapshot($business, $review['selection'], true);
            if ($blocked || ! hash_equals($review['digest'], $this->backup->digest($rows))) {
                throw ValidationException::withMessages(['reset' => 'Products or related records changed. Review the reset again.']);
            }

            $backup = $this->backup->write($business, $rows);
            foreach (array_reverse($rows) as $table => $records) {
                foreach ($records->pluck('id')->chunk(500) as $ids) {
                    $deleted = DB::table($table)->where('business_id', $business->id)->whereIn('id', $ids)->delete();
                    if ($deleted !== $ids->count()) {
                        throw ValidationException::withMessages(['reset' => 'The catalogue changed. No products were reset.']);
                    }
                }
            }

            AuditLog::create([
                'business_id' => $business->id, 'user_id' => $actor->id,
                'subject_type' => Business::class, 'subject_id' => $business->id,
                'action' => 'products.reset', 'reason' => $reason,
                'old_values' => ['counts' => array_map('count', $rows), 'backup' => $backup,
                    'scope' => $review['selection'] === null ? 'all' : 'selected', 'digest' => $review['digest']],
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(),
            ]);

            return $rows['products']->count();
        });
    }

    private function snapshot(Business $business, ?array $selection, bool $lock): array
    {
        $query = fn (string $table): Builder => DB::table($table)
            ->where('business_id', $business->id)->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate());

        $products = $query('products')->when($selection !== null, fn ($q) => $q->whereIn('public_id', $selection))->get();
        if ($products->isEmpty() || ($selection !== null && count($selection) !== $products->count())) {
            throw ValidationException::withMessages(['products' => 'Choose existing products from this business and preview again.']);
        }

        $ids = $products->pluck('id');
        $blocked = [];
        foreach (ProductDeletionStatus::PROTECTED as $table) {
            $linked = $query($table)->whereIntegerInRaw('product_id', $ids)->pluck('product_id')->unique();
            if ($linked->isNotEmpty()) {
                $label = __('deletion.records.'.$table);
                $blocked[$label] = $products->whereIn('id', $linked)->pluck('sku')->values()->all();
            }
        }

        $rows = ['products' => $products];
        foreach (['product_units', 'product_branch_settings', 'stock_balances', 'stock_movements'] as $table) {
            $rows[$table] = $query($table)->whereIntegerInRaw('product_id', $ids)->get();
        }
        $rows['product_prices'] = $query('product_prices')
            ->whereIntegerInRaw('product_unit_id', $rows['product_units']->pluck('id'))->get();

        foreach (['stock_counts' => ['stock_count_items', 'stock_count_id'],
            'stock_adjustments' => ['stock_adjustment_items', 'adjustment_id']] as $parent => [$items, $key]) {
            $rows[$items] = $query($items)->whereIntegerInRaw('product_id', $ids)->get();
            $touched = $rows[$items]->pluck($key)->unique();
            // Keep a shared count or adjustment whenever another product still uses it.
            $parents = $query($parent)->whereIntegerInRaw('id', $touched)->get();
            $shared = $query($items)->whereIntegerInRaw($key, $touched)
                ->whereIntegerNotInRaw('product_id', $ids)->pluck($key)->unique();
            $rows[$parent] = $parents->whereNotIn('id', $shared)->values();
        }

        $ordered = [];
        foreach (self::TABLES as $table => $label) {
            $ordered[$table] = $rows[$table];
        }

        return [$ordered, $blocked];
    }
}
