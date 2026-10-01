<?php

namespace App\Http\Middleware;

use App\Models\PosTerminal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the bearer token to an active POS terminal. The raw token is never
 * stored or logged; only its SHA-256 hash is compared.
 */
class AuthenticatePosTerminal
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        $terminal = is_string($token) && strlen($token) === 64
            ? PosTerminal::query()
                ->where('token_hash', PosTerminal::hashToken($token))
                ->where('active', true)
                ->first()
            : null;

        if ($terminal === null) {
            return response()->json(['error' => 'unauthenticated'], 401, [
                'WWW-Authenticate' => 'Bearer',
            ]);
        }

        $throttle = (int) config('pos-sync.last_seen_throttle', 60);

        if ($terminal->last_seen_at === null || $terminal->last_seen_at->lt(now()->subSeconds($throttle))) {
            DB::table('pos_terminals')->where('id', $terminal->id)->update(['last_seen_at' => now()]);
        }

        $request->attributes->set('pos_terminal', $terminal);

        return $next($request);
    }
}
