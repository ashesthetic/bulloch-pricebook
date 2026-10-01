<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tombstones for hard-deleted parent entities (pb_skus, pb_departments,
 * pb_price_groups). Rows are written by the pos_sync_* DB triggers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pb_deletions', function (Blueprint $table) {
            $table->id();
            $table->string('entity', 32);
            $table->string('key', 32);
            $table->unsignedBigInteger('revision');
            $table->dateTime('deleted_at');

            $table->index('revision', 'pb_deletions_revision_index');
            $table->index(['entity', 'key'], 'pb_deletions_entity_key_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pb_deletions');
    }
};
