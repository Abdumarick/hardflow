<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionMovement extends Model
{
    protected $fillable = ['business_id', 'branch_id', 'request_id', 'type', 'product_id', 'from_site_id', 'to_site_id', 'quantity', 'unit_cost', 'performed_by', 'note'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Production movements are immutable.'));
        static::deleting(fn () => throw new \LogicException('Production movements are immutable.'));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    public function origin(): BelongsTo
    {
        return $this->belongsTo(ProductionSite::class, 'from_site_id');
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(ProductionSite::class, 'to_site_id');
    }
}
