<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('logistics_carriers', function (Blueprint $table): void {
            $table->json('customs_rules')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve audited customs rules; use reviewed forward repair.');
    }
};
