<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds a nullable `revision` column (+ index) to the eight POS-synced tables
 * and backfills existing rows to revision 1 in small chunks so no single
 * statement holds locks on a large table for long.
 */
return new class extends Migration
{
    private const TABLES = [
        'pb_departments' => 'department_number',
        'pb_price_groups' => 'price_group_number',
        'pb_price_group_quantity_pricing' => 'id',
        'pb_skus' => 'item_number',
        'pb_sku_upcs' => 'id',
        'pb_sku_quantity_pricing' => 'id',
        'pb_sku_linked_skus' => 'id',
        'pb_sku_linkable_skus' => 'id',
    ];

    private const CHUNK = 1000;

    public function up(): void
    {
        foreach (self::TABLES as $table => $key) {
            if (! Schema::hasColumn($table, 'revision')) {
                Schema::table($table, function (Blueprint $t) use ($table) {
                    $t->unsignedBigInteger('revision')->nullable();
                    $t->index('revision', "{$table}_revision_index");
                });
            }

            $this->backfill($table, $key);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            if (Schema::hasColumn($table, 'revision')) {
                Schema::table($table, function (Blueprint $t) use ($table) {
                    $t->dropIndex("{$table}_revision_index");
                    $t->dropColumn('revision');
                });
            }
        }
    }

    private function backfill(string $table, string $key): void
    {
        // Walk the primary key in ascending chunks; each UPDATE touches at most
        // CHUNK rows, so row locks are short-lived on a live database.
        $after = null;

        while (true) {
            $keys = DB::table($table)
                ->when($after !== null, fn ($q) => $q->where($key, '>', $after))
                ->orderBy($key)
                ->limit(self::CHUNK)
                ->pluck($key);

            if ($keys->isEmpty()) {
                return;
            }

            DB::table($table)
                ->whereIn($key, $keys->all())
                ->whereNull('revision')
                ->update(['revision' => 1]);

            $after = $keys->last();
        }
    }
};
