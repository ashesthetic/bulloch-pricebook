<?php

namespace App\Http\Controllers\PosSync\Concerns;

use App\Services\PosSync\SyncState;
use Illuminate\Http\JsonResponse;

trait RespondsUnavailable
{
    protected function unavailable(SyncState $state): JsonResponse
    {
        return response()->json(
            ['error' => 'pricebook_unavailable', 'reason' => $state->unavailableReason],
            503,
            ['Retry-After' => (string) config('pos-sync.retry_after', 60)],
        );
    }
}
