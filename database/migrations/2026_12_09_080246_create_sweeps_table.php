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
        Schema::create('sweeps', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_id');
            $table->string('kind');
            $table->json('statuses');
            $table->dateTime('window_from');
            $table->dateTime('window_to');
            $table->unsignedInteger('last_page')->default(0);
            $table->unsignedInteger('orders_seen')->default(0);
            $table->unsignedInteger('orders_changed')->default(0);
            $table->string('status');
            $table->text('error')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();

            $table->index(['store_id', 'kind', 'window_from']);
            $table->index('started_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sweeps');
    }
};
