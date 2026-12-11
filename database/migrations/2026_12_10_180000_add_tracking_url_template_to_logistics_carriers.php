<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('logistics_carriers', fn (Blueprint $table) => $table->string('tracking_url_template', 500)->nullable());
    }

    public function down(): void
    {
        Schema::table('logistics_carriers', fn (Blueprint $table) => $table->dropColumn('tracking_url_template'));
    }
};
