<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per (child table, parent key) recording the latest revision at which
 * that parent's child set changed — including deletes and re-parenting, which
 * leave no child row behind to carry a revision. Maintained by DB triggers.
 */
return new class extends Migration
{
    private const CHILD_TABLES = [
        'pb_price_group_quantity_pricing' => 'price_group_number',
        'pb_sku_upcs' => 'item_number',
        'pb_sku_quantity_pricing' => 'item_number',
        'pb_sku_linked_skus' => 'item_number',
        'pb_sku_linkable_skus' => 'item_number',
    ];

    private const CHUNK = 1000;

    public function up(): void
    {
        Schema::create('pb_sync_child_touches', function (Blueprint $table) {
            $table->id();
            $table->string('child_table', 48);
            $table->string('parent_key', 13);
            $table->unsignedBigInteger('revision');

            $table->unique(['child_table', 'parent_key'], 'pb_sync_child_touches_table_parent_unique');
            $table->index('revision', 'pb_sync_child_touches_revision_index');
        });

        // Seed a revision-1 touch for every existing parent so a since=0 sync
        // delivers complete child sets.
        foreach (self::CHILD_TABLES as $child => $parentColumn) {
            $after = null;

            while (true) {
                $parents = DB::table($child)
                    ->select($parentColumn)
                    ->distinct()
                    ->whereNotNull($parentColumn)
                    ->when($after !== null, fn ($q) => $q->where($parentColumn, '>', $after))
                    ->orderBy($parentColumn)
                    ->limit(self::CHUNK)
                    ->pluck($parentColumn);

                if ($parents->isEmpty()) {
                    break;
                }

                DB::table('pb_sync_child_touches')->insertOrIgnore(
                    $parents->map(fn ($p) => [
                        'child_table' => $child,
                        'parent_key' => $p,
                        'revision' => 1,
                    ])->all()
                );

                $after = $parents->last();
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pb_sync_child_touches');
    }
};
