<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('b2b_price_books', function (Blueprint $table): void {
            $table->string('share_slug', 48)->nullable()->unique();
            $table->string('share_password_hash', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('b2b_price_books', function (Blueprint $table): void {
            $table->dropUnique(['share_slug']);
            $table->dropColumn(['share_slug', 'share_password_hash']);
        });
    }
};
