<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only log of stock received, counted and wasted. A mistake is fixed by
 * an "undo" entry that points at the wrong one; rows are never edited.
 *
 * occurred_at is UTC and DATETIME (not TIMESTAMP), so the MySQL session time
 * zone can't shift it: stock is worked out by comparing it with sale times.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_entries', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('item_number', 13);
            $table->string('item_name', 18);
            $table->string('upc', 13)->nullable();
            $table->string('type', 16);
            $table->unsignedInteger('quantity');
            $table->foreignId('undoes_id')->nullable()->unique()->constrained('stock_entries')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->dateTime('occurred_at');
            $table->dateTime('created_at');

            $table->index(['item_number', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_entries');
    }
};
