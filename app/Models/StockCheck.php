<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockCheck extends Model
{
    protected $fillable = ['sale_id', 'assigned_to', 'credit_by', 'credit_at', 'lines', 'revision'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'credit_at' => 'datetime', 'revision' => 'integer'];
    }

    public function keeper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
