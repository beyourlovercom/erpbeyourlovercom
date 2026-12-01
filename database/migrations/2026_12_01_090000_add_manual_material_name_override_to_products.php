<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('products', fn(Blueprint $table) => $table->boolean('material_name_manual_override')->default(false));
    }

    public function down(): void {
        Schema::table('products', fn(Blueprint $table) => $table->dropColumn('material_name_manual_override'));
    }
};
