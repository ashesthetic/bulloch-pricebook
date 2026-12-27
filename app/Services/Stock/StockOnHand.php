<?php

namespace App\Services\Stock;

use App\Enums\StockEntryType;
use App\Models\Stock\StockEntry;
use App\Models\Stock\StockLevel;

/**
 * The stock to show here: the dashboard's last number, plus what was entered
 * since. Sales since then aren't known here, so it is always "as of" a time.
 */
class StockOnHand
{
    /** Null when there is no number to show yet. */
    public function for(string $itemNumber): ?int
    {
        $level = StockLevel::query()->where('item_number', $itemNumber)->first();
        $onHand = $level?->on_hand;
        $entries = StockEntry::query()->where('item_number', $itemNumber)->orderBy('id')->get()->keyBy('id');
        $undone = $entries->whereNotNull('undoes_id')->pluck('undoes_id')->flip();

        foreach ($entries->where('id', '>', $level?->through_entry_id ?? 0) as $entry) {
            if ($entry->type === StockEntryType::Undo) {
                $target = $entries->get($entry->undoes_id);

                // Undoing a count brings back an older one, and only the
                // dashboard knows what was sold since then.
                if ($target?->type === StockEntryType::Count && $target->id <= ($level?->through_entry_id ?? 0)) {
                    $onHand = null;
                } elseif ($onHand !== null && $target !== null && $target->id <= $level?->through_entry_id && ! $this->countedAfter($entries, $undone, $target)) {
                    $onHand -= $this->change($target);
                }

                continue;
            }

            if ($undone->has($entry->id)) {
                continue;
            }

            $onHand = $entry->type === StockEntryType::Count
                ? $entry->quantity
                : ($onHand === null ? null : $onHand + $this->change($entry));
        }

        return $onHand;
    }

    private function change(StockEntry $entry): int
    {
        return match ($entry->type) {
            StockEntryType::Receive => $entry->quantity,
            StockEntryType::Waste => -$entry->quantity,
            default => 0,
        };
    }

    /** A count made after an entry already includes it, so undoing it changes nothing. */
    private function countedAfter($entries, $undone, StockEntry $target): bool
    {
        return $entries->contains(fn (StockEntry $entry) => $entry->id > $target->id
            && $entry->type === StockEntryType::Count
            && ! $undone->has($entry->id));
    }
}
