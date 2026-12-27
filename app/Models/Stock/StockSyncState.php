<?php

namespace App\Models\Stock;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** One row: whether someone asked for a sync, and when the last one finished. */
class StockSyncState extends Model
{
    private const ID = 1;

    protected $table = 'stock_sync_state';

    protected $guarded = [];

    protected $casts = [
        'requests' => 'integer',
        'handled' => 'integer',
        'requested_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    public static function current(): self
    {
        return static::query()->createOrFirst(['id' => self::ID])->refresh();
    }

    public function isWaiting(): bool
    {
        return $this->requests > $this->handled;
    }

    /** Asks for a sync. Asking again while one is waiting changes nothing. */
    public static function request(User $by): void
    {
        static::current();

        static::query()->whereKey(self::ID)->whereColumn('requests', '<=', 'handled')->increment('requests', 1, [
            'requested_by' => $by->id,
            'requested_at' => now(),
        ]);
    }

    /** @param  int  $request  the request number the dashboard saw when it started */
    public static function finish(int $request): void
    {
        $state = static::current();
        $state->handled = max($state->handled, min($request, $state->requests));
        $state->last_synced_at = now();
        $state->save();
    }
}
