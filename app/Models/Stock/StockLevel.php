<?php

namespace App\Models\Stock;

use Illuminate\Database\Eloquent\Model;

/** The stock the dashboard last worked out for a product, after sales. */
class StockLevel extends Model
{
    protected $fillable = ['item_number', 'on_hand', 'sales_missing', 'through_entry_id', 'as_of'];

    protected $casts = [
        'on_hand' => 'integer',
        'sales_missing' => 'boolean',
        'through_entry_id' => 'integer',
        'as_of' => 'datetime',
    ];
}
