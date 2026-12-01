<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipout_dispatch_attempts', function (Blueprint $table): void {
            // Existing first-submit paths retain the database-level one-current-row fence.
            // NULL is reserved for superseded attempts, never for an in-flight request.
            $table->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $table->unsignedBigInteger('retry_of_attempt_id')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->unique(['order_id', 'active_slot'], 'shipout_one_active_attempt');
            $table->unique('retry_of_attempt_id', 'shipout_one_successor_per_attempt');
        });
        Schema::table('shipout_dispatch_attempts', function (Blueprint $table): void {
            $table->dropUnique('shipout_once_per_erp_order');
        });
    }

    public function down(): void
    {
        // Never flatten or delete a real retry ledger to make a rollback pass.
        if (DB::table('shipout_dispatch_attempts')->select('order_id')->groupBy('order_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('SHIPOUT_MULTI_ATTEMPT_ROLLBACK_REQUIRES_FORWARD_FIX');
        }
        Schema::table('shipout_dispatch_attempts', function (Blueprint $table): void {
            $table->unique('order_id', 'shipout_once_per_erp_order');
            $table->dropUnique('shipout_one_active_attempt');
            $table->dropUnique('shipout_one_successor_per_attempt');
            $table->dropColumn(['active_slot', 'retry_of_attempt_id', 'superseded_at']);
        });
    }
};
