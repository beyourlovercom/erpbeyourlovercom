<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_order_references', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('provider', 32);
            $table->unsignedBigInteger('warehouse_id');
            $table->char('connection_key', 64);
            $table->char('scope_key', 64);
            $table->string('reference', 191);
            $table->char('normalized_key', 64);
            $table->timestamp('created_at');
            $table->unique(['scope_key', 'order_id'], 'warehouse_ref_order_unique');
            $table->unique(['scope_key', 'normalized_key'], 'warehouse_ref_value_unique');
            $table->index(['order_id', 'provider', 'warehouse_id'], 'warehouse_ref_order_lookup');
        });
    }

    public function down(): void
    {
        if (DB::table('warehouse_order_references')->exists()) {
            throw new RuntimeException('Preserve populated warehouse reference ledger; rollback code only.');
        }
        Schema::dropIfExists('warehouse_order_references');
    }
};
