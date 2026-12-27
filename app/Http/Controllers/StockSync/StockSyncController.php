<?php

namespace App\Http\Controllers\StockSync;

use App\Http\Controllers\Controller;
use App\Models\Stock\StockEntry;
use App\Models\Stock\StockItem;
use App\Models\Stock\StockLevel;
use App\Models\Stock\StockSyncState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Called by the dashboard only (AllowStockSync). Writes the stock_* tables, never pb_*. */
class StockSyncController extends Controller
{
    private const PAGE = 500;

    /** Cheap: the dashboard asks every minute whether someone pressed "Sync now". */
    public function status(): JsonResponse
    {
        $state = StockSyncState::current();

        return response()->json(['request' => $state->requests, 'waiting' => $state->isWaiting()]);
    }

    /** Entries after an id, oldest first, with every product's tracking switch. */
    public function entries(Request $request): JsonResponse
    {
        $after = (int) $request->validate(['after' => ['required', 'integer', 'min:0']])['after'];

        $entries = StockEntry::query()
            ->leftJoin('stock_entries as target', 'target.id', '=', 'stock_entries.undoes_id')
            ->where('stock_entries.id', '>', $after)
            ->orderBy('stock_entries.id')
            ->limit(self::PAGE + 1)
            ->get(['stock_entries.*', 'target.ulid as undoes_ulid']);

        return response()->json([
            'items' => StockItem::query()
                ->leftJoin('pb_skus', 'pb_skus.item_number', '=', 'stock_items.item_number')
                ->orderBy('stock_items.id')
                ->get(['stock_items.*', 'pb_skus.english_description'])
                ->map(fn (StockItem $item) => [
                    'item_number' => $item->item_number,
                    'item_name' => $item->english_description === null ? null : trim($item->english_description),
                    'is_tracked' => $item->is_tracked,
                    'tracked_since' => $item->tracked_since?->toIso8601ZuluString(),
                ]),
            'entries' => $entries->take(self::PAGE)->map(fn (StockEntry $entry) => [
                'id' => $entry->id,
                'ulid' => $entry->ulid,
                'item_number' => $entry->item_number,
                'item_name' => $entry->item_name,
                'upc' => $entry->upc,
                'type' => $entry->type->value,
                'quantity' => $entry->quantity,
                'undoes_ulid' => $entry->undoes_ulid,
                'user_name' => $entry->user_name,
                'occurred_at' => $entry->occurred_at->toIso8601ZuluString(),
            ])->values(),
            'complete' => $entries->count() <= self::PAGE,
        ]);
    }

    /** The dashboard's stock numbers. Sending the same ones again changes nothing. */
    public function levels(Request $request): JsonResponse
    {
        $data = $request->validate([
            'request' => ['required', 'integer', 'min:0'],
            'through_entry_id' => ['required', 'integer', 'min:0'],
            'as_of' => ['required', 'date'],
            'levels' => ['present', 'array', 'max:20000'],
            'levels.*.item_number' => ['required', 'string', 'max:13', 'distinct'],
            'levels.*.on_hand' => ['present', 'nullable', 'integer', 'between:-1000000,1000000'],
            'levels.*.sales_missing' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($data) {
            $now = now();

            foreach (array_chunk($data['levels'], 500) as $chunk) {
                StockLevel::query()->upsert(
                    array_map(fn (array $level) => [
                        'item_number' => $level['item_number'],
                        'on_hand' => $level['on_hand'],
                        'sales_missing' => $level['sales_missing'],
                        'through_entry_id' => $data['through_entry_id'],
                        'as_of' => Carbon::parse($data['as_of'])->utc()->format('Y-m-d H:i:s'),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $chunk),
                    ['item_number'],
                    ['on_hand', 'sales_missing', 'through_entry_id', 'as_of', 'updated_at'],
                );
            }

            StockSyncState::finish((int) $data['request']);
        });

        return response()->json(['saved' => count($data['levels'])]);
    }
}
