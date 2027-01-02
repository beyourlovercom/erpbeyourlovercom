<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Do not backfill or reclassify any existing V1/V2 receipts.
        if (DB::table('shipping_email_tasks')->whereIn('status', ['pending', 'sending', 'submitted', 'uncertain'])->exists()
            || DB::table('shipping_email_settings')->where('enabled', true)->exists()) {
            throw new RuntimeException('Disable and reconcile existing shipping notification lane before scope migration.');
        }
        Schema::table('shipping_email_settings', fn (Blueprint $t) => $t->json('scope_rules')->nullable());
        Schema::table('shipping_email_tasks', function (Blueprint $t): void {
            $t->unsignedTinyInteger('scope_version')->nullable();
            $t->string('order_type', 24)->nullable();
            $t->string('logistics_channel', 32)->nullable();
            $t->json('scope_rules')->nullable();
            $t->string('scope_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('shipping_email_settings')->whereNotNull('scope_rules')->exists()
            || DB::table('shipping_email_tasks')->whereNotNull('scope_hash')->exists()) {
            throw new RuntimeException('Retain selected scope and immutable classification evidence during code rollback.');
        }
        Schema::table('shipping_email_tasks', fn (Blueprint $t) => $t->dropColumn(['scope_version', 'order_type', 'logistics_channel', 'scope_rules', 'scope_hash']));
        Schema::table('shipping_email_settings', fn (Blueprint $t) => $t->dropColumn('scope_rules'));
    }
};
