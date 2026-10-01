<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_terminals', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('terminal_code', 32)->unique();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->dateTime('last_seen_at')->nullable();
            $table->unsignedBigInteger('last_revision_synced')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_terminals');
    }
};
