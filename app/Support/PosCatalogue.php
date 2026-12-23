<?php

namespace App\Support;

use App\Enums\PermissionName;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\ProductionStock;
use App\Models\StockBalance;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

class PosCatalogue
{
    public function build(Business $business, Branch $branch, User $actor, bool $quotation): array
    {
        $levels = $business->priceLevels()->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get();
        $products = Product::where('business_id', $business->id)->where('is_active', true)
            ->with(['brand', 'productUnits' => fn ($q) => $q->where('is_active', true)->where('can_sell', true)
                ->whereHas('unit', fn ($q) => $q->where('is_active', true))->orderByDesc('is_base')
                ->with(['unit', 'prices' => fn ($q) => $q->where('is_active', true)->where('current_slot', true)
                    ->whereIn('price_level_id', $levels->modelKeys())])])
            ->orderBy('name')->get();
        $scope = ['business_id' => $business->id, 'branch_id' => $branch->id];
        $balances = StockBalance::where($scope)->where('stock_status', 'available')
            ->get(['product_id', 'quantity', 'average_cost'])->keyBy('product_id');
        $reserved = StockAvailability::reserved($branch->id);
        $showSites = $actor->hasPermissionInBusiness(PermissionName::InventoryView, $business);
        $siteStock = $showSites ? ProductionStock::where($scope)->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) AS ready')->pluck('ready', 'product_id') : collect();
        $curing = $showSites ? ProductionBatch::where($scope)->pending()->groupBy('product_id')
            ->selectRaw('product_id, SUM(produced - damaged) AS pending')->pluck('pending', 'product_id') : collect();
        $enforceCost = ! $quotation && SalePriceFloor::enforced($business);
        $showMinimum = $actor->hasPermissionInBusiness(PermissionName::SalesViewProfit, $business);
        $canSetPrice = $actor->hasPermissionInBusiness(PermissionName::ProductsChangePrice, $business) && $levels->isNotEmpty();

        // Identify categories by ID. A parent filter also includes all its descendants.
        $nodes = Category::where('business_id', $business->id)->where('is_active', true)->get()->keyBy('id');
        $paths = [];
        foreach ($nodes as $node) {
            $path = [];
            for ($current = $node; $current && ! isset($path[$current->id]); $current = $nodes->get($current->parent_id)) {
                $path[$current->id] = $current->name;
            }
            $paths[$node->id] = ['ids' => array_keys($path), 'name' => implode(' / ', array_reverse($path))];
        }

        $items = collect();
        foreach ($products as $product) {
            $path = $paths[$product->category_id] ?? ['ids' => [0], 'name' => __('sales.uncategorized')];
            $balance = $balances->get($product->id);
            foreach ($product->productUnits as $unit) {
                $factor = (string) $unit->conversion_factor;
                $minimum = SalePriceFloor::perUnit((string) ($balance?->average_cost ?? '0'), $factor);
                $byLevel = $unit->prices->keyBy('price_level_id');
                $prices = $levels->filter(fn ($level) => $byLevel->has($level->id))->map(fn ($level) => [
                    'level_id' => $level->id, 'level' => $level->name, 'amount' => (float) $byLevel[$level->id]->amount,
                    'below_cost' => $enforceCost && bccomp((string) $byLevel[$level->id]->amount, $minimum, 2) < 0,
                ])->values();
                $items->push([
                    'id' => $product->public_id.'-'.$unit->id, 'product_unit_id' => $unit->id,
                    'name' => $product->name, 'sku' => $product->sku, 'barcode' => $product->barcode,
                    'image_url' => $product->image_path ? Storage::url($product->image_path) : null,
                    'category' => $path['name'], 'category_ids' => $path['ids'], 'brand' => $product->brand?->name,
                    'unit' => $unit->unit->symbol, 'conversion' => (float) $factor,
                    'minimum_price' => $enforceCost && $showMinimum ? (float) $minimum : null,
                    'stock' => (float) bcdiv(StockAvailability::free($balance?->quantity ?? '0', $reserved[$product->id] ?? '0'), $factor, 4),
                    'site_stock' => (float) bcdiv((string) $siteStock->get($product->id, 0), $factor, 4),
                    'curing' => (float) bcdiv((string) $curing->get($product->id, 0), $factor, 4),
                    'prices' => $prices, 'price' => $prices->first()['amount'] ?? null,
                    'price_level_id' => $prices->first()['level_id'] ?? null,
                    'price_url' => $canSetPrice && $prices->isEmpty() ? route('owner.sales.initial-price', $product) : null,
                ]);
            }
        }
        $categories = collect($paths)->map(fn ($path) => $path['name'])->sort(SORT_NATURAL | SORT_FLAG_CASE);
        if ($items->contains(fn ($item) => $item['category_ids'] === [0])) {
            $categories->put(0, __('sales.uncategorized'));
        }

        return ['posProducts' => $items, 'categories' => $categories, 'canSetPrice' => $canSetPrice, 'posLevels' => $levels];
    }
}
