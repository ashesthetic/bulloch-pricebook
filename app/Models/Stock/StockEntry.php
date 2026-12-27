<?php

namespace App\Models\Stock;

use App\Enums\StockEntryType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** One line of the stock log. Append-only: see StockRecorder. */
class StockEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'ulid', 'item_number', 'item_name', 'upc', 'type', 'quantity',
        'undoes_id', 'user_id', 'user_name', 'occurred_at',
    ];

    protected $casts = [
        'type' => StockEntryType::class,
        'quantity' => 'integer',
        'occurred_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Stock entries are never edited. Undo the entry instead.'));
        static::deleting(fn () => throw new LogicException('Stock entries are never deleted. Undo the entry instead.'));
    }

    /** The entry that undid this one, if any. */
    public function undoneBy(): HasOne
    {
        return $this->hasOne(self::class, 'undoes_id');
    }
}
