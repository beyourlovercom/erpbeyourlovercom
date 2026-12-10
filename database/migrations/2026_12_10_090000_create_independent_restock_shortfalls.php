<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('independent_restock_shortfalls', function(Blueprint $t):void {
            $t->id();
            $t->foreignId('source_order_id')->constrained('independent_restock_orders')->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $t->unsignedInteger('quantity');
            $t->unsignedInteger('cancelled_qty')->default(0);
            $t->timestamps();
            $t->unique(['source_order_id','product_id'],'restock_shortfall_source_sku_unique');
            $t->index(['warehouse_id','product_id']);
        });
        Schema::create('independent_restock_shortfall_allocations',function(Blueprint $t):void {
            $t->id();
            $t->foreignId('shortfall_id')->constrained('independent_restock_shortfalls')->restrictOnDelete();
            $t->foreignId('order_id')->constrained('independent_restock_orders')->restrictOnDelete();
            $t->unsignedInteger('reserved_qty');
            $t->unsignedInteger('fulfilled_qty')->default(0);
            $t->timestamps();
            $t->unique(['shortfall_id','order_id'],'restock_shortfall_allocation_unique');
            $t->index('order_id');
        });
    }
    public function down():void {
        Schema::dropIfExists('independent_restock_shortfall_allocations');
        Schema::dropIfExists('independent_restock_shortfalls');
    }
};
