<?php

namespace App\Http\Controllers\PosSync;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PosSync\Concerns\RespondsUnavailable;
use App\Services\PosSync\ImportGuard;
use App\Services\PosSync\SnapshotStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SnapshotController extends Controller
{
    use RespondsUnavailable;

    public function __invoke(Request $request, ImportGuard $guard, SnapshotStore $store): Response
    {
        $state = $guard->state();

        if (! $state->available) {
            return $this->unavailable($state);
        }

        $manifest = $store->manifest();

        // No snapshot yet, or the latest predates a full import/reset.
        if ($manifest === null || $manifest['revision'] < $state->resetRevision || ! is_file($store->path($manifest['file']))) {
            return response()->json(
                ['error' => 'snapshot_not_ready'],
                503,
                ['Retry-After' => (string) config('pos-sync.retry_after', 60)],
            );
        }

        $headers = [
            'Content-Type' => 'application/gzip',
            'ETag' => '"snap-'.$manifest['revision'].'"',
            'X-Snapshot-Revision' => (string) $manifest['revision'],
            'X-Snapshot-Checksum' => 'sha256='.$manifest['sha256'],
            'X-Snapshot-Generated-At' => $manifest['generated_at'],
            'Cache-Control' => 'no-cache, private',
        ];

        if (in_array($headers['ETag'], $request->getETags(), true)) {
            return response('', 304, $headers);
        }

        return response()->download($store->path($manifest['file']), $manifest['file'], $headers);
    }
}
