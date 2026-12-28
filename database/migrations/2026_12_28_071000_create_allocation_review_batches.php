<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('allocation_review_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('actor_id')->index();
            $table->string('payload_hash', 64);
            $table->string('decision', 8);
            $table->text('note')->nullable();
            $table->string('state', 16)->default('pending')->index();
            $table->timestamps();
        });
        Schema::create('allocation_review_batch_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('allocation_id');
            $table->string('fingerprint', 64);
            $table->string('order_number', 128)->nullable();
            $table->string('state', 24)->default('pending');
            $table->string('message', 500)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamps();
            $table->unique(['batch_id', 'order_id']);
            $table->index(['batch_id', 'state', 'id']);
            $table->foreign('batch_id')->references('id')->on('allocation_review_batches')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('allocation_review_batches')->exists() || DB::table('allocation_review_batch_items')->exists()) {
            throw new RuntimeException('Preserve populated allocation review receipts; rollback application code only.');
        }
        Schema::dropIfExists('allocation_review_batch_items');
        Schema::dropIfExists('allocation_review_batches');
    }
};
