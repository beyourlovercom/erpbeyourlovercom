<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('roles')->insertOrIgnore(['key' => 'chunyi_external', 'label' => '春意负责人（外部专属）', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        $id = DB::table('roles')->where('key', 'chunyi_external')->value('id');
        if ($id && DB::table('role_user')->where('role_id', $id)->exists()) {
            throw new RuntimeException('Cannot remove active Chunyi external role');
        }
        DB::table('roles')->where('key', 'chunyi_external')->delete();
    }
};
