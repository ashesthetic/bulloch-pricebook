<?php

namespace App\Models\Stock;

use Illuminate\Database\Eloquent\Model;

class StockItem extends Model
{
    protected $fillable = ['item_number', 'is_tracked', 'tracked_since', 'updated_by'];

    protected $casts = [
        'is_tracked' => 'boolean',
        'tracked_since' => 'datetime',
    ];

    public static function isTracked(string $itemNumber): bool
    {
        return static::query()->where('item_number', $itemNumber)->where('is_tracked', true)->exists();
    }
}
