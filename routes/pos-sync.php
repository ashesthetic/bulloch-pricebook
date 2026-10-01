<?php

use App\Http\Controllers\PosSync\ChangesController;
use App\Http\Controllers\PosSync\HeadController;
use App\Http\Controllers\PosSync\SnapshotController;
use Illuminate\Support\Facades\Route;

/*
| Read-only POS sync API. Loaded by PosSyncServiceProvider under the
| /api/pos/sync prefix, behind the pos.terminal bearer-token middleware.
| The POS always pulls; nothing here writes pricebook data.
*/

Route::middleware('throttle:pos-sync')->group(function () {
    Route::get('head', HeadController::class)->name('pos-sync.head');
    Route::get('changes', ChangesController::class)->name('pos-sync.changes');
});

Route::get('snapshot', SnapshotController::class)
    ->middleware('throttle:pos-sync-snapshot')
    ->name('pos-sync.snapshot');
