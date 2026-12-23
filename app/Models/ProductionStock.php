<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionStock extends Model
{
    protected $fillable = ['business_id', 'branch_id', 'site_id', 'product_id', 'quantity', 'average_cost'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'average_cost' => 'decimal:2'];
    }

    /** The caller holds the product lock and records the movement in the same transaction. */
    public static function receive(ProductionMovement $movement): void
    {
        $scope = $movement->only('business_id', 'branch_id', 'product_id') + ['site_id' => $movement->to_site_id];
        $target = self::where($scope)->lockForUpdate()->first() ?? new self($scope + ['quantity' => '0', 'average_cost' => '0']);
        $value = bcadd(bcmul($target->quantity, $target->average_cost, 6), bcmul($movement->quantity, $movement->unit_cost, 6), 6);
        $target->quantity = bcadd($target->quantity, $movement->quantity, 4);
        $target->average_cost = bcdiv($value, $target->quantity, 2);
        $target->save();
    }
}
