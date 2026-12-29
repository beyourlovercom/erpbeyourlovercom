<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('warehouse_inventory', function (Blueprint $table): void {
            // NULL represents a legacy observation; do not reinterpret an old
            // or missing timestamp as invalid stock or rewrite its quantity.
            $table->string('provider_stock_state', 32)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('warehouse_inventory')->whereNotNull('provider_stock_state')->exists()) {
            throw new RuntimeException('Cannot discard populated provider stock observation state. Roll back code, not data.');
        }
        Schema::table('warehouse_inventory', fn (Blueprint $table) => $table->dropColumn('provider_stock_state'));
    }
};
