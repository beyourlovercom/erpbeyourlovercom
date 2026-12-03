<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('amazon_order_item_id', 64)->nullable();
            $table->string('amazon_source_sku', 128)->nullable();
            $table->unsignedInteger('amazon_imported_quantity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn(['amazon_order_item_id', 'amazon_source_sku', 'amazon_imported_quantity']);
        });
    }
};
