<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('manual_restock_records', function (Blueprint $table): void {
            $table->id();
            $table->string('department', 8);
            $table->date('ordered_on');
            $table->string('product_name', 255);
            $table->string('material_number', 128);
            $table->string('monthly_average', 32)->nullable();
            $table->unsignedInteger('order_quantity');
            $table->text('remark')->nullable();
            $table->date('business_received_on')->nullable();
            $table->string('progress', 20)->default('ordered');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['ordered_on', 'id'], 'manual_restock_date_idx');
            $table->index(['department', 'progress'], 'manual_restock_filter_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('manual_restock_records') && DB::table('manual_restock_records')->exists()) {
            throw new RuntimeException('Manual restock history must be retained; roll back application code instead.');
        }
        Schema::dropIfExists('manual_restock_records');
    }
};
