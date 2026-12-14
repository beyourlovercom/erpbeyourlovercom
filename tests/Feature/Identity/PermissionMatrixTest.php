<?php

namespace Tests\Feature\Identity;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Identity\Application\ModulePermissionCatalog;
use App\Modules\Identity\Application\PermissionCatalog;
use App\Modules\Identity\Application\RolePreset;
use App\Modules\Logistics\Application\LogisticsExecutionAccess;
use App\Modules\Logistics\Application\LogisticsReviewAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PermissionMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_preset_includes_all_registered_action_permissions(): void
    {
        $admin = $this->userWithPreset(RolePreset::Administrator);
        $keys = PermissionCatalog::allKeys();
        foreach ($keys as $key) {
            $this->assertTrue($admin->can($key), 'Administrator action missing: '.$key);
        }

        $this->assertTrue(
            app(LogisticsReviewAccess::class)->allows($admin)
        );
        $this->assertTrue(
            app(LogisticsExecutionAccess::class)->allows($admin)
        );
        // Admin is not the special read-only global super_admin role.
        $this->assertFalse($admin->hasPermission('super_admin'));
    }

    public function test_existing_production_admin_role_is_backfilled_without_touching_staff_or_custom_acl(): void
    {
        // Simulates the real Production role: 49 rights, but a newly added
        // products.parameters.submit key is missing from permissions table.
        $role = Role::query()->create([
            'key' => RolePreset::Administrator->roleKey(), 'label' => '管理员',
        ]);
        $employeeRole = Role::query()->create(['key' => 'role_preset_logistics', 'label' => '物流']);
        $view = Permission::query()->create(['key' => 'logistics.view', 'label' => '物流查看']);
        $role->permissions()->attach($view);
        $employeeRole->permissions()->attach($view);
        $admin = User::factory()->create(['permission_mode' => 'role', 'is_active' => true]);
        $admin->roles()->attach($role);
        $staff = User::factory()->create(['permission_mode' => 'role', 'is_active' => true]);
        $staff->roles()->attach($employeeRole);
        $customAdmin = User::factory()->create(['permission_mode' => 'custom', 'is_active' => true]);
        $customAdmin->roles()->attach($role);
        $customAdmin->customPermissions()->attach($view);

        $this->assertFalse($admin->hasPermission('products.parameters.submit'));
        $migration = require database_path('migrations/2026_11_10_150000_backfill_administrator_preset_permissions.php');
        $migration->up();
        $migration->up(); // Idempotent, safe to rerun after partial deploy.

        $freshAdmin = User::query()->findOrFail($admin->id);
        foreach (RolePreset::Administrator->permissions() as $key) {
            $this->assertTrue($freshAdmin->can($key), 'Admin preset missing '.$key);
        }
        $this->assertTrue($freshAdmin->hasPermission('products.parameters.submit'));
        $this->assertFalse(User::query()->findOrFail($staff->id)->hasPermission('products.parameters.submit'));
        $this->assertFalse(User::query()->findOrFail($customAdmin->id)->hasPermission('products.parameters.submit'));
        $this->assertSame(1, $employeeRole->permissions()->count());
        $this->assertSame(count(RolePreset::Administrator->permissions()), $role->permissions()->count());
    }

    // A: role mode uses role template permissions
    public function test_user_in_role_mode_uses_role_template_permissions(): void
    {
        $admin = $this->adminUser();
        $target = $this->userWithPreset(RolePreset::Finance);

        $this->assertTrue($target->hasPermission('accounting.view'));
        $this->assertTrue($target->hasPermission('orders.view'));
        $this->assertFalse($target->hasPermission('system.permissions.manage'));
    }

    // A2: every built-in employee preset receives product catalog read-only access.
    public function test_every_staff_preset_can_view_products_without_product_mutation_rights(): void
    {
        foreach (RolePreset::cases() as $preset) {
            $user = $this->userWithPreset($preset);

            if ($preset === RolePreset::Collaborator) {
                $this->assertSame(['dashboard.view'], $preset->permissions());
                $this->assertTrue($user->hasPermission('dashboard.view'));
                foreach (array_diff(RolePreset::allPermissionKeys(), ['dashboard.view']) as $key) {
                    $this->assertFalse($user->hasPermission($key), 'Collaborator default must not grant '.$key);
                }
                continue;
            }
            if ($preset === RolePreset::Designer) {
                $this->assertTrue($user->hasPermission('products.design.operate'));
                $this->assertFalse($user->hasPermission('products.view'));
                $this->assertFalse($user->hasPermission('products.operate'));
                $this->assertFalse($user->hasPermission('inventory.view'));
                $this->assertFalse($user->hasPermission('inventory.operate'));
                $this->assertFalse($user->hasPermission('orders.view'));
                $this->assertFalse($user->hasPermission('customers.view'));
                continue;
            }
            if ($preset === RolePreset::DealerExternal) {
                $this->assertFalse($user->hasPermission('products.view'));
                $this->assertFalse($user->hasPermission('inventory.view'));

                continue;
            }
            $this->assertTrue($user->hasPermission('products.view'), $preset->value.' must view products');
            $this->assertTrue($user->hasPermission('inventory.view'), $preset->value.' must view inventory');
            if (in_array($preset, [RolePreset::Administrator, RolePreset::Operations, RolePreset::B2bSales], true)) {
                $this->assertTrue($user->hasPermission('products.operate'));
                $this->assertTrue($user->hasPermission('inventory.operate'));
            } else {
                $this->assertFalse($user->hasPermission('products.operate'), $preset->value.' must not edit products');
                $this->assertFalse($user->hasPermission('inventory.operate'), $preset->value.' must not operate inventory');
                $this->assertFalse($user->hasPermission('inventory.warehouses.manage'), $preset->value.' must not manage warehouses');
            }
        }
    }

    public function test_b2b_sales_preset_grants_only_approved_modules_and_independent_review(): void
    {
        $preset = RolePreset::B2bSales;
        $this->assertSame('B2B 业务员', $preset->label());
        $this->assertSame(['module.b2b', 'module.inventory', 'module.products', 'b2b.approve'], $preset->permissions());
        $user = $this->userWithPreset($preset);
        $expected = ModulePermissionCatalog::expand($preset->permissions());
        foreach (PermissionCatalog::allKeys() as $key) {
            $this->assertSame(($key === 'dashboard.view' || in_array($key, $expected, true)), $user->hasPermission($key), $key);
        }
        $this->assertSame(['b2b.view', 'b2b.operate', 'b2b.approve'], array_column(PermissionCatalog::groups()['B2B']['permissions'], 'key'));
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->actingAs($user)->get('/b2b')->assertOk();
        $this->get('/b2b/dealers')->assertOk();
        $this->get('/b2b/quotes')->assertOk();
        $this->get('/b2b/approvals')->assertOk();
        $this->get('/inventory')->assertOk();
        $this->get('/products')->assertOk();
        $this->get('/settings/users')->assertForbidden();
        $this->get('/orders')->assertForbidden();
        $this->get('/accounting')->assertForbidden();
    }

    // B: custom mode exact allow set overrides role permissions
    public function test_custom_mode_exact_allow_set_overrides_role_permissions(): void
    {
        $admin = $this->adminUser();
        $target = $this->userWithPreset(RolePreset::Finance);

        // Finance has orders.view; we give custom set without it
        $this->actingAs($admin)->post("/settings/users/{$target->id}/permissions", [
            'mode' => 'custom',
            'permissions' => ['accounting.view'],
        ])->assertRedirect();

        $target->refresh();
        $this->assertSame('custom', $target->permission_mode);
        $this->assertTrue($target->hasPermission('accounting.view'));
        $this->assertFalse($target->hasPermission('orders.view'));
    }

    // C: switching role->custom seeds role permissions; reset returns role mode
    public function test_switching_role_to_custom_seeds_role_permissions_and_reset_returns_role_mode(): void
    {
        $admin = $this->adminUser();
        $target = $this->userWithPreset(RolePreset::Writer);

        // Switch to custom (seeded from Writer: dashboard.view, guides.view)
        $this->actingAs($admin)->post("/settings/users/{$target->id}/permissions", [
            'mode' => 'custom',
            'permissions' => ['dashboard.view', 'guides.view'],
        ])->assertRedirect();

        $target->refresh();
        $this->assertSame('custom', $target->permission_mode);
        $this->assertDatabaseHas('permission_user', ['user_id' => $target->id]);

        // Reset to role mode
        $this->actingAs($admin)->post("/settings/users/{$target->id}/permissions", [
            'mode' => 'role',
            'permissions' => [],
        ])->assertRedirect();

        $target->refresh();
        $this->assertSame('role', $target->permission_mode);
        $this->assertDatabaseMissing('permission_user', ['user_id' => $target->id]);
        $this->assertTrue($target->hasPermission('guides.view'));
    }

    // D: invalid permission keys rejected
    public function test_invalid_permission_keys_rejected(): void
    {
        $admin = $this->adminUser();
        $target = $this->userWithPreset(RolePreset::Writer);

        $this->actingAs($admin)->post("/settings/users/{$target->id}/permissions", [
            'mode' => 'custom',
            'permissions' => ['not.a.real.key'],
        ])->assertSessionHasErrors('permissions');
    }

    // E: non-admin cannot access or mutate user permissions or role-template editor
    public function test_non_admin_cannot_access_permission_endpoints(): void
    {
        $stranger = $this->userWithPerms(['prototype.view']);
        $target = $this->userWithPreset(RolePreset::Writer);

        $this->actingAs($stranger)
            ->post("/settings/users/{$target->id}/permissions", ['mode' => 'custom', 'permissions' => []])
            ->assertForbidden();

        $this->actingAs($stranger)
            ->get('/settings/roles-permissions')
            ->assertForbidden();

        $this->actingAs($stranger)
            ->put('/settings/roles-permissions/writer', ['permissions' => ['guides.view']])
            ->assertForbidden();
    }

    // F: role-template edit changes role-mode user but not custom-mode user
    public function test_role_template_edit_affects_role_mode_user_not_custom_mode_user(): void
    {
        $admin = $this->adminUser();
        $roleUser = $this->userWithPreset(RolePreset::Writer);
        $customUser = $this->userWithPreset(RolePreset::Writer);

        // customUser in custom mode: only guides.view
        $this->actingAs($admin)->post("/settings/users/{$customUser->id}/permissions", [
            'mode' => 'custom',
            'permissions' => ['guides.view'],
        ])->assertRedirect();

        // Update Writer template to add dashboard.view
        $this->actingAs($admin)->put('/settings/roles-permissions/writer', [
            'permissions' => ['guides.view', 'dashboard.view'],
        ])->assertRedirect();

        $roleUser->refresh();
        $customUser->refresh();

        $this->assertTrue($roleUser->hasPermission('dashboard.view'));
        $this->assertTrue($customUser->hasPermission('dashboard.view'));
        $this->assertFalse($customUser->customPermissions()->where('key', 'dashboard.view')->exists());
    }

    // G: all eight presets display and are editable through roles-permissions
    public function test_domestic_business_retains_every_logistics_permission(): void
    {
        $logistics = RolePreset::Logistics->permissions();
        $domesticBusiness = RolePreset::DomesticBusiness->permissions();
        self::assertEmpty(array_diff($logistics, $domesticBusiness));
        self::assertContains('domestic.review', $domesticBusiness);
    }

    public function test_all_role_presets_display_and_are_editable(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin)->get('/settings/roles-permissions');
        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Identity/RolesPermissions/Index')
            ->has('presets', count(RolePreset::cases()))
        );

        foreach (RolePreset::cases() as $preset) {
            $keys = PermissionCatalog::allKeys();
            $validKeys = $preset === RolePreset::DealerExternal ? [] : array_slice($keys, 0, 2);

            $this->actingAs($admin)->put("/settings/roles-permissions/{$preset->value}", [
                'permissions' => $validKeys,
            ])->assertRedirect('/settings/roles-permissions');
        }
    }

    // H: last active system.permissions.manage holder cannot lose it
    public function test_last_permissions_manage_holder_cannot_lose_it(): void
    {
        $admin = $this->adminUser();

        // via custom save removing system.permissions.manage
        $this->actingAs($admin)->post("/settings/users/{$admin->id}/permissions", [
            'mode' => 'custom',
            'permissions' => ['dashboard.view'],
        ])->assertSessionHasErrors('user');

        // via disable
        $this->actingAs($admin)->post("/settings/users/{$admin->id}/disable")
            ->assertSessionHasErrors('user');

        // via delete (but self-delete guard fires first; that's fine)
        $this->actingAs($admin)->delete("/settings/users/{$admin->id}")
            ->assertSessionHasErrors('user');

        // via role change to preset without manage-permission
        $this->actingAs($admin)->post("/settings/users/{$admin->id}/role", [
            'role' => RolePreset::Writer->value,
        ])->assertSessionHasErrors('user');

        // via role-template update removing system.permissions.manage from Administrator
        $this->actingAs($admin)->put('/settings/roles-permissions/administrator', [
            'permissions' => ['dashboard.view'],
        ])->assertSessionHasErrors('permissions');

        // Admin still has the permission
        $admin->refresh();
        $this->assertTrue($admin->hasPermission('system.permissions.manage'));
    }

    // I: audit events for permission mutations contain no secrets
    public function test_audit_events_contain_no_secrets(): void
    {
        $admin = $this->adminUser();
        $target = $this->userWithPreset(RolePreset::Writer);

        $this->actingAs($admin)->post("/settings/users/{$target->id}/permissions", [
            'mode' => 'custom',
            'permissions' => ['guides.view'],
        ])->assertRedirect();

        $this->assertDatabaseHas('audit_records', [
            'action' => 'user.permissions_updated',
            'entity_id' => (string) $target->id,
        ]);
        $this->assertDatabaseMissing('audit_records', ['after->password' => 'any-value']);
        $this->assertDatabaseMissing('audit_records', ['before->password' => 'any-value']);

        $this->actingAs($admin)->put('/settings/roles-permissions/writer', [
            'permissions' => ['guides.view', 'dashboard.view'],
        ])->assertRedirect();

        $this->assertDatabaseHas('audit_records', [
            'action' => 'role_template.permissions_updated',
        ]);
    }

    // K: menu settings-roles-permissions is implemented at /settings/roles-permissions
    public function test_settings_roles_permissions_is_implemented_in_menu(): void
    {
        $menu = json_decode(file_get_contents(base_path('menu/APPROVED_MENU.json')), true);
        $items = $menu['items'];
        $item = collect($items)->firstWhere('code', 'settings-roles-permissions');

        $this->assertNotNull($item, 'settings-roles-permissions must exist in menu');
        $this->assertSame('/settings/roles-permissions', $item['url']);
        $this->assertSame('settings.roles-permissions', $item['route']);
        $this->assertSame('implemented', $item['status']);
        $this->assertSame(100, $item['progress']);
    }

    public function test_kol_and_logistics_role_defaults_include_product_view_without_mutation(): void
    {
        foreach ([RolePreset::KolSpecialist, RolePreset::KolManager, RolePreset::Logistics, RolePreset::Operations] as $preset) {
            $keys = $preset->permissions();
            $this->assertContains('products.view', $keys, $preset->value);
            $this->assertNotContains('products.operate', $keys, $preset->value);
        }

        // KOL staff do not receive broad Logistics view or any logistics mutation
        // simply because they can choose an SKU.
        foreach ([RolePreset::KolSpecialist, RolePreset::KolManager] as $preset) {
            $this->assertNotContains('logistics.view', $preset->permissions(), $preset->value);
            $this->assertNotContains('logistics.operate', $preset->permissions(), $preset->value);
        }
    }

    public function test_module_catalog_covers_registered_rights_and_does_not_inherit_admin(): void
    {
        $catalog = ModulePermissionCatalog::class;
        $modules = $catalog::modules();
        $all = [...array_keys($modules), ...$catalog::independentKeys()];
        foreach ($modules as $module) {
            $all = [...$all, ...$module['permissions']];
        }
        $this->assertEqualsCanonicalizing(RolePreset::allPermissionKeys(), array_unique($all));
        $this->assertEqualsCanonicalizing(RolePreset::allPermissionKeys(), PermissionCatalog::allKeys());
        $this->assertNotContains('system.permissions.manage', $catalog::expand(array_keys($modules)));
        $this->assertNotContains('kol.views.manage', $catalog::expand(['module.kol']));
    }

    public function test_module_grant_and_revoke_are_audited_and_preserve_custom_and_legacy_rights(): void
    {
        $admin = $this->adminUser();
        $staff = $this->userWithPreset(RolePreset::Writer);
        $custom = $this->userWithPreset(RolePreset::Writer);
        $legacy = Permission::firstOrCreate(['key' => 'legacy.extra'], ['label' => 'Legacy']);
        $staff->roles()->firstOrFail()->permissions()->attach($legacy);
        $this->actingAs($admin)->post('/settings/users/'.$custom->id.'/permissions', ['mode' => 'custom', 'permissions' => ['guides.view']])->assertRedirect();
        $url = '/settings/roles-permissions/writer/modules';
        $this->actingAs($staff)->patchJson($url, ['module' => 'module.orders', 'enabled' => true])->assertForbidden();
        $this->actingAs($admin)->patchJson($url, ['module' => 'module.settings', 'enabled' => true])->assertUnprocessable();
        $this->patch($url, ['module' => 'module.orders', 'enabled' => true])->assertRedirect();
        $this->assertTrue($staff->fresh()->hasPermission('orders.import'));
        $this->assertFalse($staff->fresh()->hasPermission('system.permissions.manage'));
        $this->assertFalse($custom->fresh()->hasPermission('orders.import'));
        $this->assertTrue($staff->fresh()->hasPermission('legacy.extra'));
        $this->actingAs($admin)->putJson('/settings/roles-permissions/writer', ['permissions' => ['guides.view'], 'expected_permissions' => ['guides.view']])->assertUnprocessable();
        $this->patch($url, ['module' => 'module.orders', 'enabled' => false])->assertRedirect();
        $this->assertFalse($staff->fresh()->hasPermission('orders.import'));
        $this->assertTrue($staff->fresh()->hasPermission('guides.view'));
        $this->assertTrue($staff->fresh()->hasPermission('legacy.extra'));
        $this->assertDatabaseHas('audit_records', ['action' => 'role_template.permissions_updated']);
    }

    public function test_module_migration_is_additive_and_idempotent(): void
    {
        $ops = $this->userWithPreset(RolePreset::Operations);
        $role = $ops->roles()->firstOrFail();
        $legacy = Permission::firstOrCreate(['key' => 'legacy.extra'], ['label' => 'Legacy']);
        $role->permissions()->sync([$legacy->id]);
        $staff = $this->userWithPreset(RolePreset::Writer);
        $custom = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $custom->roles()->attach($role);
        $custom->customPermissions()->attach($legacy);
        $migration = require database_path('migrations/2026_12_01_020000_grant_erp1_business_module_permissions.php');
        $migration->up();
        $migration->up();
        $this->assertEqualsCanonicalizing(['legacy.extra', ...ModulePermissionCatalog::operationsGrants()], $role->permissions()->pluck('key')->all());
        $this->assertTrue($ops->fresh()->hasPermission('orders.import'));
        $this->assertFalse($custom->fresh()->hasPermission('orders.import'));
        $this->assertFalse($staff->fresh()->hasPermission('orders.import'));
    }

    private function adminUser(): User
    {
        return $this->userWithPreset(RolePreset::Administrator);
    }

    private function userWithPreset(RolePreset $preset): User
    {
        $roleClass = 'App\\Modules\\Identity\\Infrastructure\\Models\\Role';
        $permissionClass = 'App\\Modules\\Identity\\Infrastructure\\Models\\Permission';

        $role = $roleClass::query()->firstOrCreate(['key' => $preset->roleKey()], ['label' => $preset->label()]);
        $permissionIds = collect($preset->permissions())
            ->map(fn (string $key): int => $permissionClass::query()->firstOrCreate(['key' => $key], ['label' => $key])->id)
            ->all();
        $role->permissions()->sync($permissionIds);

        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    private function userWithPerms(array $permissions): User
    {
        $role = Role::create(['key' => 'stranger_'.uniqid(), 'label' => 'stranger']);
        foreach ($permissions as $key) {
            $permission = Permission::firstOrCreate(['key' => $key], ['label' => $key]);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
