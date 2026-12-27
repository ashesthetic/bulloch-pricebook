<?php

namespace App\Services\Stock;

use App\Enums\StockEntryType;
use App\Models\Pricebook\Sku;
use App\Models\Stock\StockEntry;
use App\Models\Stock\StockItem;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only writer of the stock tables. Callers check permissions.
 */
class StockRecorder
{
    public const MAX_QUANTITY = 9999;

    public function setTracking(string $itemNumber, bool $tracked, User $by): StockItem
    {
        $item = StockItem::query()->firstOrNew(['item_number' => $itemNumber]);

        if ($tracked && ! ($item->exists && $item->is_tracked)) {
            $item->tracked_since = now();
        }

        $item->is_tracked = $tracked;
        $item->updated_by = $by->id;
        $item->save();

        return $item;
    }

    /**
     * @param  string  $ulid  made once per form, so a double tap or a retried
     *                        request returns the first entry instead of adding another
     */
    public function record(Sku $sku, StockEntryType $type, int $quantity, User $by, string $ulid, ?string $upc = null): StockEntry
    {
        if (! in_array($type, StockEntryType::enterable(), true)) {
            throw new InvalidArgumentException('An undo is made with undo().');
        }

        if ($quantity < $type->minimum() || $quantity > self::MAX_QUANTITY) {
            throw new InvalidArgumentException('The quantity is out of range.');
        }

        if (! StockItem::isTracked($sku->item_number)) {
            throw new RuntimeException('Stock isn’t tracked for this product.');
        }

        try {
            return StockEntry::query()->create([
                'ulid' => $ulid,
                'item_number' => $sku->item_number,
                'item_name' => trim($sku->english_description),
                'upc' => $upc,
                'type' => $type,
                'quantity' => $quantity,
                'user_id' => $by->id,
                'user_name' => $by->name,
                'occurred_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return StockEntry::query()->where('ulid', $ulid)->firstOrFail();
        }
    }

    /** Cancels an entry, whenever it was made. Undoing twice does nothing more. */
    public function undo(StockEntry $entry, User $by): StockEntry
    {
        if ($entry->type === StockEntryType::Undo) {
            throw new RuntimeException('An undo can’t be undone. Enter the stock again.');
        }

        try {
            return StockEntry::query()->create([
                'ulid' => (string) Str::ulid(),
                'item_number' => $entry->item_number,
                'item_name' => $entry->item_name,
                'upc' => $entry->upc,
                'type' => StockEntryType::Undo,
                'quantity' => $entry->quantity,
                'undoes_id' => $entry->id,
                'user_id' => $by->id,
                'user_name' => $by->name,
                'occurred_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return StockEntry::query()->where('undoes_id', $entry->id)->firstOrFail();
        }
    }
}
