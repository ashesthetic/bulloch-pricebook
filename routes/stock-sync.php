<?php

use App\Http\Controllers\StockSync\StockSyncController;
use Illuminate\Support\Facades\Route;

/*
| Stock sync with the dashboard. Loaded by StockServiceProvider under
| /api/pos/sync/stock, behind the terminal token and AllowStockSync.
*/

Route::get('status', [StockSyncController::class, 'status'])->name('stock-sync.status');
Route::get('entries', [StockSyncController::class, 'entries'])->name('stock-sync.entries');
Route::put('levels', [StockSyncController::class, 'levels'])->name('stock-sync.levels');
