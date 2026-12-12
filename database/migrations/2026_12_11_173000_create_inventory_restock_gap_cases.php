<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inventory_restock_gap_cases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('state',32)->index();
            $table->string('reason',64)->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->json('current_snapshot');
            $table->json('accepted_snapshot')->nullable();
            $table->string('plan',40)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->unique(['warehouse_id','product_id'], 'restock_gap_warehouse_product_unique');
        });
        Schema::create('inventory_restock_gap_etas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('source_key',80);
            $table->date('expected_sellable_on')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['warehouse_id','source_key'], 'restock_gap_eta_source_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_restock_gap_etas');
        Schema::dropIfExists('inventory_restock_gap_cases');
    }
};
