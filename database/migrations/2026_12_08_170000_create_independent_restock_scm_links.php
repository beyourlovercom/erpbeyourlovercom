<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('independent_restock_scm_links', function (Blueprint $table): void {
            $table->uuid('batch_id')->primary();
            $table->foreign('batch_id')->references('id')->on('scm_tracking_batches')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('independent_restock_orders')->restrictOnDelete();
            $table->json('quantities');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('independent_restock_scm_links');
    }
};
