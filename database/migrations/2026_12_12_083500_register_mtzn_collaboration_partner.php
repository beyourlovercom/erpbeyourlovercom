<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('order_collaboration_partners')->where('code', 'MTZN')->orWhere('identity_prefix', 'MTZN')->exists() || DB::table('orders')->where('erp_order_id', 'like', 'MTZN%')->exists()) {
            throw new RuntimeException('MTZN identity already in use');
        }
        DB::table('order_collaboration_partners')->insert(['code' => 'MTZN', 'name' => '墨瞳智能', 'identity_prefix' => 'MTZN', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        $id = DB::table('order_collaboration_partners')->where('code', 'MTZN')->value('id');
        if (DB::table('orders')->where('collaboration_partner_id', $id)->exists() || DB::table('dealer_account_bindings')->where('landing_key', 'like', 'mtzn.%')->exists()) {
            throw new RuntimeException('MTZN in use');
        }
        DB::table('order_collaboration_partners')->where('id', $id)->delete();
    }
};
