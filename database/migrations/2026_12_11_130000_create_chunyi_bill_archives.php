<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chunyi_bill_archives', function (Blueprint $t) {
            $t->id();
            $t->string('billing_month', 7);
            $t->char('source_hash', 64)->unique();
            $t->string('original_name', 255);
            $t->unsignedInteger('row_count');
            $t->unsignedInteger('duplicate_count');
            $t->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('chunyi_operation_fee_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->unsignedInteger('amount_cents');
            $t->string('reason', 500);
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at');
            $t->index(['order_id', 'id'], 'cy_operation_revision_idx');
        });
        Schema::create('chunyi_bill_archive_rows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('archive_id')->constrained('chunyi_bill_archives')->restrictOnDelete();
            $t->unsignedInteger('source_row');
            $t->string('order_no', 128);
            $t->string('tracking_no', 128)->nullable();
            $t->unique(['archive_id', 'source_row'], 'cy_archive_row_unique');
            $t->index('order_no', 'cy_archive_order_idx');
            $t->index('tracking_no', 'cy_archive_tracking_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('chunyi_bill_archives')->exists() || DB::table('chunyi_operation_fee_revisions')->exists()) {
            throw new RuntimeException('Historical bill archive cannot be removed');
        }
        Schema::dropIfExists('chunyi_operation_fee_revisions');
        Schema::dropIfExists('chunyi_bill_archive_rows');
        Schema::dropIfExists('chunyi_bill_archives');
    }
};
