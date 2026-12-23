<?php

namespace App\Support;

use App\Models\Business;
use App\Models\Product;
use App\Models\Unit;
use HashContext;

class ProductCsvMatcher
{
    public function applyDecision(array $row, ?array $decision): array
    {
        if (($decision['action'] ?? null) === 'correct') {
            $row['sku'] = $decision['sku'];
            $row['barcode'] = $decision['barcode'];
        } elseif (($decision['action'] ?? null) === 'create') {
            $row['sku'] = $decision['sku'];
            $row['barcode'] = '';
        }

        return $row;
    }

    /** Bind approval to the effective CSV values, unit and product identity reviewed by the user. */
    public function recordMatch(HashContext $hash, int $line, array $row, Unit $unit, ?Product $product): void
    {
        hash_update($hash, json_encode([$line, $row, $unit->id, $product?->only([
            'id', 'name', 'sku', 'barcode', 'is_active',
        ])], JSON_THROW_ON_ERROR));
    }

    public function match(Business $business, array $row, Unit $unit, ?string $action = null, bool $lock = false): ?Product
    {
        $query = Product::query()->where('business_id', $business->id)
            ->when($lock, fn ($q) => $q->lockForUpdate());
        $skuMatch = filled($row['sku'])
            ? (clone $query)->whereRaw('UPPER(sku) = ?', [mb_strtoupper($row['sku'])])->first()
            : null;
        $barcodeMatch = filled($row['barcode'])
            ? (clone $query)->where('barcode', $row['barcode'])->first()
            : null;

        if ($skuMatch && $barcodeMatch && ! $skuMatch->is($barcodeMatch)) {
            throw ProductCsvConflict::forRow($row, ['SKU' => $skuMatch, 'Barcode' => $barcodeMatch],
                'The SKU and barcode belong to different products. Check both identifiers.');
        }

        $product = $skuMatch ?? $barcodeMatch;
        $via = $skuMatch ? ($barcodeMatch ? 'SKU and barcode' : 'SKU') : 'Barcode';
        if (! $product && filled($row['category']) && filled($row['brand'])) {
            $via = 'Name, category and brand';
            $matches = $query->whereRaw('LOWER(name) = ?', [mb_strtolower($row['name'])])
                ->whereHas('category', fn ($q) => $q->whereRaw('LOWER(name) = ?', [mb_strtolower($row['category'])]))
                ->whereHas('brand', fn ($q) => $q->whereRaw('LOWER(name) = ?', [mb_strtolower($row['brand'])]))
                ->limit(2)->get();
            if ($matches->count() > 1) {
                throw ProductCsvConflict::forRow($row, ['Possible match' => $matches[0], 'Another match' => $matches[1]],
                    'More than one product has this name, category and brand. Enter the correct SKU or barcode.');
            }
            $product = $matches->first();
        }
        if (! $product) {
            return null;
        }

        $product->load(['category', 'brand', 'productUnits.unit', 'productUnits.prices.priceLevel']);
        $matches = [$via => $product];
        $base = $product->productUnits->firstWhere('is_base', true);
        $differentUnit = ! $base || (int) $base->unit_id !== $unit->id;
        $differentName = mb_strtolower(trim($product->name)) !== mb_strtolower($row['name']);
        $differentSku = filled($row['sku']) && ! $skuMatch;
        $differentBarcode = filled($row['barcode']) && filled($product->barcode) && ! $barcodeMatch;

        if ($action === 'create') {
            throw ProductCsvConflict::forRow($row, $matches,
                'Removing the barcode still matches an existing product. Check the SKU and product details.');
        }
        if ($barcodeMatch && ! $skuMatch && ($differentName || $differentSku)) {
            $reason = $differentName ? 'The barcode belongs to a product with a different name.' : 'The barcode belongs to a different SKU.';
            throw ProductCsvConflict::forRow($row, $matches,
                $reason.($differentUnit ? ' The base units also differ.' : ''), $differentName);
        }
        if ($differentSku || ($differentBarcode && (! $skuMatch || $differentName)) || ($action === 'correct' && $differentName)) {
            throw ProductCsvConflict::forRow($row, $matches,
                'The identifiers and product details disagree. Check the SKU and barcode before updating this product.');
        }
        if ($differentUnit) {
            throw ProductCsvConflict::forRow($row, $matches, $base
                ? 'The base units differ. Verify the product and convert quantities and prices to the saved unit before uploading again.'
                : 'The saved product has no base unit. Check its units in Product Management.');
        }

        return $product;
    }
}
