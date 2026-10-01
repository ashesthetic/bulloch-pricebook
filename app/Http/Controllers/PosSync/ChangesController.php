<?php

namespace App\Http\Controllers\PosSync;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PosSync\Concerns\RespondsUnavailable;
use App\Services\PosSync\ChangeFeed;
use App\Services\PosSync\ImportGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ChangesController extends Controller
{
    use RespondsUnavailable;

    public function __invoke(Request $request, ImportGuard $guard, ChangeFeed $feed): Response
    {
        $terminal = $request->attributes->get('pos_terminal');

        $validated = validator($request->query(), [
            'since' => ['required_without:cursor', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1'],
            'cursor' => ['nullable', 'string', 'max:2048'],
        ]);

        if ($validated->fails()) {
            return response()->json(['error' => 'invalid_request', 'messages' => $validated->errors()], 422);
        }

        $state = $guard->state();

        if (! $state->available) {
            return $this->unavailable($state);
        }

        $limit = min(
            (int) $request->query('limit', config('pos-sync.default_limit', 500)),
            (int) config('pos-sync.max_limit', 1000),
        );

        if ($request->filled('cursor')) {
            $position = $feed->decodeCursor((string) $request->query('cursor'), $terminal->id);

            if ($position === null) {
                return response()->json(['error' => 'invalid_cursor'], 400);
            }
        } else {
            $position = [
                'since' => (int) $request->query('since'),
                'to' => $state->revision, // pinned for the whole run
                'stage' => 0,
                'after_rev' => null,
                'after_key' => null,
            ];
        }

        // Behind a full import / reset, or ahead of the server (database
        // restored from an older backup): incremental sync cannot be trusted.
        if ($position['since'] < $state->resetRevision || $position['since'] > $state->revision) {
            return response()->json([
                'error' => 'snapshot_required',
                'revision' => $state->revision,
                'reset_revision' => $state->resetRevision,
            ], 409);
        }

        $payload = $feed->page($position, $limit, $terminal->id);

        if ($payload['complete']) {
            DB::table('pos_terminals')->where('id', $terminal->id)
                ->update(['last_revision_synced' => $payload['to_revision']]);
        }

        [$body, $checksum] = ChangeFeed::encode($payload);

        return response($body, 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
            'X-Checksum-Sha256' => $checksum,
        ]);
    }
}
