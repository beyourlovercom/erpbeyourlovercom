<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            foreach (['us', 'other'] as $region) {
                $table->string('customs_'.$region.'_title', 255)->nullable();
                $table->string('customs_'.$region.'_chinese_title', 255)->nullable();
                $table->decimal('customs_'.$region.'_unit_usd', 12, 2)->nullable();
                $table->string('customs_'.$region.'_evidence', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve product customs evidence; use reviewed forward repair or verified backup.');
    }
};
