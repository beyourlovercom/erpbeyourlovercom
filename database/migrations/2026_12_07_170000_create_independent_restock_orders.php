<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('independent_restock_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 96)->unique();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('transport_mode', 16)->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('current_revision')->default(0);
            $table->json('draft_payload');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('independent_restock_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('independent_restock_orders')->restrictOnDelete();
            $table->unsignedTinyInteger('version');
            $table->json('payload');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->unique(['order_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('independent_restock_versions');
        Schema::dropIfExists('independent_restock_orders');
    }
};
