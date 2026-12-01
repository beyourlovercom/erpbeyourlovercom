<?php

use App\Modules\Identity\Application\RolePreset;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('permissions')->insertOrIgnore([
            'key' => 'orders.import', 'label' => '批量导入订单', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $permissionId = DB::table('permissions')->where('key', 'orders.import')->value('id');
        $roleIds = DB::table('roles')->whereIn('key', [
            RolePreset::Administrator->roleKey(), RolePreset::Operations->roleKey(),
        ])->pluck('id');
        foreach ($roleIds as $roleId) {
            DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        // Additive grant: preserve existing explicit rights; old code does not consume this key.
        // Any revocation is a separate audited permission change.
    }
};
