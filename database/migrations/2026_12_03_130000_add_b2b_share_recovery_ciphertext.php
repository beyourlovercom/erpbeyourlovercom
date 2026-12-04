<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('b2b_price_books', function (Blueprint $table) {
            $table->text('share_ciphertext')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('b2b_price_books', function (Blueprint $table) {
            $table->dropColumn('share_ciphertext');
        });
    }
};
