<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock sync with the dashboard. The dashboard makes every call: it reads the
 * stock entries and sends back the stock left after sales.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Which API tokens may use stock sync. A table of its own, so a register's
        // read-only token never gains it and pos_terminals stays as it is.
        Schema::create('stock_sync_clients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_terminal_id')->unique()->constrained('pos_terminals')->cascadeOnDelete();
            $table->timestamps();
        });

        // The dashboard's last answer per product.
        Schema::create('stock_levels', function (Blueprint $table) {
            $table->id();
            $table->string('item_number', 13)->unique();
            $table->integer('on_hand')->nullable();
            $table->boolean('sales_missing')->default(false);
            $table->unsignedBigInteger('through_entry_id');
            $table->dateTime('as_of');
            $table->timestamps();
        });

        // One row. A sync is waiting while requests > handled.
        Schema::create('stock_sync_state', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('handled')->default(0);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('requested_at')->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_sync_state');
        Schema::dropIfExists('stock_levels');
        Schema::dropIfExists('stock_sync_clients');
    }
};
