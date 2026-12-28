<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('logistics_legacy_archive_batches', function (Blueprint $t): void {
            $t->id();
            $t->string('filename', 255);
            $t->char('source_sha256', 64)->unique();
            $t->char('manifest_sha256', 64);
            $t->string('state', 20)->index(); // preview, committed, rolled_back
            $t->unsignedInteger('row_count');
            $t->boolean('evidence_only')->default(false);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('committed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('committed_at')->nullable();
            $t->foreignId('rolled_back_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('rolled_back_at')->nullable();
            $t->timestamps();
        });
        Schema::create('logistics_legacy_archive_rows', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('batch_id')->constrained('logistics_legacy_archive_batches')->restrictOnDelete();
            $t->unsignedInteger('source_row_number');
            $t->text('source_order_no')->nullable();
            $t->text('source_tracking_raw')->nullable();
            $t->text('source_status_raw')->nullable();
            $t->text('source_warehouse_raw')->nullable();
            $t->text('source_carrier_raw')->nullable();
            $t->text('source_input_time_raw')->nullable();
            $t->text('source_sku_raw')->nullable();
            $t->text('source_quantity_raw')->nullable();
            $t->char('evidence_hash', 64)->index();
            $t->boolean('duplicate_evidence')->default(false);
            $t->string('match_kind', 48)->index();
            $t->foreignId('matched_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $t->unsignedInteger('order_candidates')->default(0);
            $t->unsignedInteger('tracking_candidates')->default(0);
            $t->foreignId('matched_kol_id')->nullable()->constrained('kols')->nullOnDelete();
            $t->string('kol_match_kind',48)->default('unmatched')->index();
            $t->unsignedInteger('kol_candidates')->default(0);
            $t->timestamps();
            $t->unique(['batch_id', 'source_row_number'], 'log_legacy_archive_source_row_uq');
        });
    }

    public function down(): void
    {
        foreach (['logistics_legacy_archive_rows', 'logistics_legacy_archive_batches'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Preserve historical shipment evidence; roll back application code only.');
            }
        }
        Schema::dropIfExists('logistics_legacy_archive_rows');
        Schema::dropIfExists('logistics_legacy_archive_batches');
    }
};
