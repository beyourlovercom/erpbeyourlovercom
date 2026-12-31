<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The old protocol has a fixed sender, but unresolved immutable V1 receipts
        // must be reconciled with the old lane before conversion, never replayed.
        if (DB::table('shipping_email_tasks')->whereIn('status', ['pending', 'sending', 'submitted', 'uncertain'])->exists() || DB::table('shipping_email_settings')->where('enabled', true)->exists()) {
            throw new RuntimeException('Disable and reconcile original shipping lane before sender contract migration.');
        }
        Schema::table('shipping_email_settings', fn (Blueprint $t) => $t->string('sender', 254)->default('shipping@beyourlover.com'));
        Schema::table('shipping_email_tasks', function (Blueprint $t): void {
            $t->string('sender', 254)->default('shipping@beyourlover.com');
            $t->unsignedTinyInteger('transport_version')->default(1);
        });
    }

    public function down(): void
    {
        if (DB::table('shipping_email_tasks')->where('transport_version', 2)->exists() || DB::table('shipping_email_settings')->where('sender', '!=', 'shipping@beyourlover.com')->exists()) {
            throw new RuntimeException('Retain selected sender and immutable new transport evidence during code rollback.');
        }
        Schema::table('shipping_email_tasks', fn (Blueprint $t) => $t->dropColumn(['sender', 'transport_version']));
        Schema::table('shipping_email_settings', fn (Blueprint $t) => $t->dropColumn('sender'));
    }
};
