<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stock sync is for the dashboard's token only. Runs after pos.terminal, which
 * has already checked the token.
 */
class AllowStockSync
{
    public function handle(Request $request, Closure $next): Response
    {
        $terminal = $request->attributes->get('pos_terminal');

        if ($terminal === null || ! DB::table('stock_sync_clients')->where('pos_terminal_id', $terminal->id)->exists()) {
            return response()->json(['error' => 'stock_sync_not_allowed'], 403);
        }

        return $next($request);
    }
}
