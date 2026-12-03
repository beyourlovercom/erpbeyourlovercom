<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('b2b_source_mappings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('source_version_id')->constrained('b2b_source_workbooks');
            $t->unsignedInteger('row_index');
            $t->foreignId('product_id')->constrained('products');
            $t->string('product_sku', 255);
            $t->string('state', 20);
            $t->text('reason');
            $t->foreignId('submitted_by')->constrained('users');
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->text('review_note')->nullable();
            $t->timestamps();
            $t->unique(['source_version_id', 'row_index']);
            $t->unique(['source_version_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('b2b_source_mappings');
    }
};
