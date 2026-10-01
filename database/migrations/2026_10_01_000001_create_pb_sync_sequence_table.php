<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Single-row table holding the current pricebook revision for POS sync.
 *
 * - revision:       last revision handed out (incremented by DB triggers).
 * - last_import_id: newest pb_imports row the sync layer has acknowledged.
 * - reset_revision: terminals whose last synced revision is below this must
 *                   re-download a snapshot (set on install, after a full
 *                   import, and by `pos-sync:reset`).
 *
 * The sequence starts at a time-based floor (unix seconds x 1,000,000) rather
 * than 1, so if these migrations are ever rolled back and re-applied, no new
 * revision can collide with one a terminal already holds: every terminal is
 * below the new reset_revision and is forced to re-snapshot. Existing rows are
 * still stamped revision 1 (they are part of the initial snapshot). The value
 * stays below 2^53, so it is exact in JSON/JavaScript numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pb_sync_sequence', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(1);
            $table->unsignedBigInteger('last_import_id')->nullable();
            $table->unsignedBigInteger('reset_revision')->default(0);
        });

        $floor = time() * 1_000_000;

        DB::table('pb_sync_sequence')->insert([
            'id' => 1,
            'revision' => $floor,
            'last_import_id' => DB::table('pb_imports')->max('id'),
            'reset_revision' => $floor,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('pb_sync_sequence');
    }
};
