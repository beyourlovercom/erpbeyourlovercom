<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedBigInteger('sale_sync_revision')->default(0);
            $table->foreignId('sale_sync_outbox_id')->nullable()->constrained('sync_outbox')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sale_sync_outbox_id');
            $table->dropColumn('sale_sync_revision');
        });
    }
};
