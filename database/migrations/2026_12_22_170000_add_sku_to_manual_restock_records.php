<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_restock_records', function (Blueprint $table) {
            $table->string('sku', 128)->nullable()->index();
            // Keep durable snapshots even if the catalogue associations later change.
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('material_version_id')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('manual_restock_records')->where(fn ($q) => $q->whereNotNull('sku')->orWhereNotNull('product_id')->orWhereNotNull('material_version_id'))->exists()) {
            throw new RuntimeException('Preserve recorded factory-order SKU identities; rollback code only.');
        }
        Schema::table('manual_restock_records', function (Blueprint $table) {
            $table->dropIndex(['sku']);
            $table->dropColumn(['sku', 'product_id', 'material_version_id']);
        });
    }
};
