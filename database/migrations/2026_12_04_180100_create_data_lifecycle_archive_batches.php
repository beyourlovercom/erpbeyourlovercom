<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_lifecycle_archive_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('table_name', 64);
            $table->string('scope', 40);
            $table->char('digest', 64);
            $table->unsignedInteger('row_count');
            $table->json('order_ids')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['table_name', 'scope', 'digest'], 'lifecycle_archive_unique');
            $table->index(['table_name', 'scope'], 'lifecycle_archive_scope');
        });
    }

    public function down(): void
    {
        // Dropping the catalog after archive application would conceal history.
        if (DB::table('data_lifecycle_archive_batches')->exists()) {
            throw new RuntimeException('Restore and verify archived originals before removing the archive catalog.');
        }
        Schema::dropIfExists('data_lifecycle_archive_batches');
    }
};
