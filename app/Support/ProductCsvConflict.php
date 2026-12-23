<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Validation\ValidationException;

class ProductCsvConflict extends ValidationException
{
    public array $comparison;

    /** @param array<string, Product> $matches */
    public static function forRow(array $row, array $matches, string $message, bool $canCreate = false): self
    {
        $existing = [];
        foreach ($matches as $via => $product) {
            $unit = $product->productUnits->firstWhere('is_base', true)?->unit;
            $existing[] = [
                'via' => $via, 'name' => $product->name, 'sku' => $product->sku,
                'barcode' => $product->barcode, 'unit' => $unit?->symbol ?: $unit?->name,
                'active' => $product->is_active,
            ];
        }
        $exception = self::withMessages(['file' => $message]);
        $exception->comparison = [
            'csv' => array_intersect_key($row, array_flip(['name', 'sku', 'barcode', 'unit'])),
            'existing' => $existing, 'can_create' => $canCreate,
        ];

        return $exception;
    }
}
