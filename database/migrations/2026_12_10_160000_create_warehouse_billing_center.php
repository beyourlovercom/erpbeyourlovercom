<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_api_cost_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->string('provider', 32);
            $t->timestamp('observed_at');
            $t->unsignedInteger('order_count');
            $t->string('source_hash', 64);
            $t->index(['warehouse_id', 'id']);
        });
        Schema::create('warehouse_api_cost_observations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('warehouse_api_cost_runs')->restrictOnDelete();
            $t->string('provider_order_id', 100);
            $t->json('evidence');
            $t->unique(['run_id', 'provider_order_id']);
            $t->index(['provider_order_id', 'run_id']);
        });
        Schema::create('warehouse_billing_comparison_files', function (Blueprint $t) {
            $t->id();
            $t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->string('invoice_number', 190);
            $t->date('invoice_date');
            $t->string('source_hash', 64);
            $t->string('original_name', 255);
            $t->string('storage_path', 255);
            $t->json('evidence');
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('uploaded_at');
            $t->unique(['warehouse_id', 'source_hash'], 'wb_compare_warehouse_hash_uq');
            $t->index(['warehouse_id', 'invoice_date'], 'wb_compare_warehouse_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_billing_comparison_files');
        Schema::dropIfExists('warehouse_api_cost_observations');
        Schema::dropIfExists('warehouse_api_cost_runs');
    }
};
