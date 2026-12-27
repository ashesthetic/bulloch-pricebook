<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which products have "Track stock" switched on.
 *
 * Kept apart from pb_skus on purpose: a pricebook import truncates pb_skus, and
 * any write to it makes every POS terminal re-sync. There is no foreign key for
 * the same reason; the product is linked by item_number only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_items', function (Blueprint $table) {
            $table->id();
            $table->string('item_number', 13)->unique();
            $table->boolean('is_tracked')->default(true);
            $table->dateTime('tracked_since')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_items');
    }
};
