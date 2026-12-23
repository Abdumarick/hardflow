<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionBatch extends Model
{
    protected $fillable = ['business_id', 'branch_id', 'request_id', 'site_id', 'product_id', 'produced_on',
        'review_on', 'produced', 'damaged', 'note', 'recorded_by', 'reviewed_at', 'reviewed_by', 'rejected', 'movement_id'];

    protected function casts(): array
    {
        return ['produced_on' => 'date', 'review_on' => 'date', 'reviewed_at' => 'datetime',
            'produced' => 'integer', 'damaged' => 'integer', 'rejected' => 'integer'];
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('reviewed_at')->whereColumn('produced', '>', 'damaged');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(ProductionSite::class, 'site_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
