<?php

namespace App\Http\Controllers\PosSync;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PosSync\Concerns\RespondsUnavailable;
use App\Services\PosSync\ImportGuard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HeadController extends Controller
{
    use RespondsUnavailable;

    public function __invoke(Request $request, ImportGuard $guard): Response
    {
        $state = $guard->state();

        if (! $state->available) {
            return $this->unavailable($state);
        }

        $etag = '"rev-'.$state->revision.'-'.$state->resetRevision.'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'no-cache, private'];

        if (in_array($etag, $request->getETags(), true) || in_array('W/'.$etag, $request->getETags(), true)) {
            return response('', 304, $headers);
        }

        return response()->json(['revision' => $state->revision], 200, $headers);
    }
}
