<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            // Existing catalogue records are unclassified until an explicit staff decision.
            $table->string('lifecycle_status', 32)->nullable()->index();
            $table->string('supply_type', 32)->nullable()->index();
        });

        Schema::create('product_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('color', 7)->default('#64748b');
            $table->unsignedInteger('sequence')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('product_tag_relations', function (Blueprint $table): void {
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_tag_id')->constrained('product_tags')->restrictOnDelete();
            $table->primary(['product_id', 'product_tag_id']);
            $table->index(['product_tag_id', 'product_id']);
        });

        $now = now();
        $names = ['爆款', '利润款', '引流款', '战略款', '潜力款', '新品', '常规款', '滞销款', '亏损款', '配件款', '赠品款', '独家款'];
        DB::table('product_tags')->insert(array_map(
            fn (string $name, int $i): array => [
                'name' => $name, 'sequence' => ($i + 1) * 10,
                'color' => '#64748b', 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ],
            $names,
            array_keys($names),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('product_tag_relations');
        Schema::dropIfExists('product_tags');
        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex(['lifecycle_status']);
            $table->dropIndex(['supply_type']);
            $table->dropColumn(['lifecycle_status', 'supply_type']);
        });
    }
};
