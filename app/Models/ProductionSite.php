<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionSite extends Model
{
    protected $fillable = ['business_id', 'branch_id', 'code', 'name', 'location', 'supervisor_id', 'curing_days', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'curing_days' => 'integer'];
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(ProductionStock::class, 'site_id');
    }
}
