<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_id');
            $table->string('pancake_order_id');
            $table->unsignedTinyInteger('status');
            $table->char('fingerprint', 40);
            $table->foreignId('push_batch_id')->nullable()->constrained('push_batches')->nullOnDelete();
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');
            $table->dateTime('changed_at');
            $table->dateTime('finished_at')->nullable();

            $table->unique(['store_id', 'pancake_order_id']);
            $table->index('finished_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
