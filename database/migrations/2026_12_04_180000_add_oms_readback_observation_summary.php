<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipout_oms_readbacks', function (Blueprint $table): void {
            $table->timestamp('last_observed_at')->nullable();
            $table->unsignedBigInteger('observation_count')->default(1);
        });
    }

    public function down(): void
    {
        if (DB::table('shipout_oms_readbacks')->where('observation_count', '>', 1)->exists()) {
            throw new RuntimeException('Preserve aggregated OMS evidence before removing observation columns.');
        }
        Schema::table('shipout_oms_readbacks', function (Blueprint $table): void {
            $table->dropColumn(['last_observed_at', 'observation_count']);
        });
    }
};
