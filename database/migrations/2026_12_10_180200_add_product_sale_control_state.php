<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            // One bounded current baseline map on the canonical parent owner.
            $table->json('sale_sync_state')->nullable();
            $table->timestamp('sale_sync_checked_at')->nullable()->index();
            $table->timestamp('sale_sync_attempted_at')->nullable()->index();
            $table->string('sale_sync_verified_status', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex(['sale_sync_checked_at']);
            $table->dropIndex(['sale_sync_attempted_at']);
            $table->dropColumn(['sale_sync_state', 'sale_sync_checked_at', 'sale_sync_attempted_at', 'sale_sync_verified_status']);
        });
    }
};
