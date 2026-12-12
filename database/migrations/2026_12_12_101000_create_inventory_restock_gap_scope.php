<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_restock_gap_scope', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(1);
            $table->json('configuration');
            $table->timestamps();
        });
        DB::table('inventory_restock_gap_scope')->insert(['id' => 1, 'revision' => 1, 'configuration' => json_encode(['warehouse_ids' => null, 'mode' => 'all', 'product_ids' => [], 'exceptions' => []]), 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('inventory_restock_gap_cases', function (Blueprint $table): void {
            $table->string('paused_from_state', 32)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_restock_gap_scope')->where('revision', '>', 1)->exists() || DB::table('inventory_restock_gap_cases')->where('state', 'paused')->exists()) {
            throw new RuntimeException('Preserve configured monitoring scope and paused case history; use forward recovery.');
        }
        Schema::table('inventory_restock_gap_cases', fn (Blueprint $table) => $table->dropColumn('paused_from_state'));
        Schema::dropIfExists('inventory_restock_gap_scope');
    }
};
