<?php

use App\Modules\Identity\Application\ModulePermissionCatalog;
use App\Modules\Identity\Application\RolePreset;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $modules = ModulePermissionCatalog::modules();
        $now = now();
        foreach ($modules as $key => $module) {
            DB::table('permissions')->insertOrIgnore([
                'key' => $key, 'label' => $module['label'].'完整授权',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach ([
            RolePreset::Administrator->roleKey() => array_keys($modules),
            RolePreset::Operations->roleKey() => ModulePermissionCatalog::operationsGrants(),
        ] as $roleKey => $grants) {
            $roleId = DB::table('roles')->where('key', $roleKey)->value('id');
            if (! $roleId) {
                continue;
            }
            foreach (DB::table('permissions')->whereIn('key', $grants)->pluck('id') as $permissionId) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        // Additive/non-destructive: reverting application code disables expansion.
        // Existing explicit rights and custom grants must never be deleted by rollback.
    }
};
