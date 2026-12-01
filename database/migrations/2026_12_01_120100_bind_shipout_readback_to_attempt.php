<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipout_oms_readbacks', function (Blueprint $table): void {
            $table->unsignedBigInteger('dispatch_attempt_id')->nullable();
            $table->index(['dispatch_attempt_id', 'id'], 'shipout_readback_attempt_latest');
        });
        // Only backfill an exact nonempty OMS identity. Leave ambiguous legacy
        // evidence intact, unbound; never rewrite original status or timestamps.
        DB::table('shipout_oms_readbacks')->whereNotNull('provider_order_id')->where('provider_order_id', '!=', '')
            ->orderBy('id')->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $id = DB::table('shipout_dispatch_attempts')->where('order_id', $row->order_id)
                        ->where('provider_order_id', $row->provider_order_id)->value('id');
                    if ($id !== null) {
                        DB::table('shipout_oms_readbacks')->where('id', $row->id)->update(['dispatch_attempt_id' => $id]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('shipout_oms_readbacks', function (Blueprint $table): void {
            $table->dropIndex('shipout_readback_attempt_latest');
            $table->dropColumn('dispatch_attempt_id');
        });
    }
};
