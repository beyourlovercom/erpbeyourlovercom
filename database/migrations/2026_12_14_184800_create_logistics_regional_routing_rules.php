<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('logistics_regional_routing_rules', function (Blueprint $table): void {
            $table->id();
            $table->char('country_code', 2);
            $table->string('province_state', 80)->default('');
            $table->string('postal_prefix', 12)->default('');
            $table->string('action', 24);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['country_code','province_state','postal_prefix'], 'regional_route_condition_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('logistics_regional_routing_rules')->exists()) {
            throw new RuntimeException('Preserve regional routing rules; use verified backup and forward repair.');
        }
        Schema::dropIfExists('logistics_regional_routing_rules');
    }
};
