<?php

namespace App\Modules\Identity\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Application\Exceptions\IdentityGuardException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class RolePermissionsService
{
    private const ROLE_CLASS = 'App\\Modules\\Identity\\Infrastructure\\Models\\Role';

    private const PERMISSION_CLASS = 'App\\Modules\\Identity\\Infrastructure\\Models\\Permission';

    private const USER_CLASS = 'App\\Modules\\Identity\\Infrastructure\\Models\\User';

    private const GUARD_KEY = 'system.permissions.manage';

    public function __construct(private readonly AuditRecorder $audit) {}

    /** @return list<array{preset: string, label: string, permissions: list<string>}> */
    public function allPresets(): array
    {
        return array_map(function (RolePreset $preset): array {
            $roleClass = self::ROLE_CLASS;
            $role = $roleClass::query()->where('key', $preset->roleKey())->first();
            $permissions = $role ? $role->permissions()->pluck('key')->sort()->values()->all() : $preset->permissions();

            return [
                'preset' => $preset->value,
                'label' => $preset->label(),
                'permissions' => $permissions,
            ];
        }, RolePreset::cases());
    }

    /**
     * @param  list<string>  $permissionKeys
     */
    public function updatePreset(RolePreset $preset, array $permissionKeys, Authenticatable $actor, ?array $expected = null): void
    {
        if ($preset === RolePreset::ChunyiExternal && $permissionKeys !== []) {
            throw new \InvalidArgumentException('CY 专属角色不允许授予全局权限。');
        }

        DB::transaction(function () use ($preset, $permissionKeys, $actor, $expected): void {
            $roleClass = self::ROLE_CLASS;
            $permissionClass = self::PERMISSION_CLASS;

            $role = $roleClass::query()->firstOrCreate(['key' => $preset->roleKey()], ['label' => $preset->label()]);
            $created = $role->wasRecentlyCreated;
            $role->forceFill(['label' => $preset->label()])->save();

            $role = $roleClass::query()->whereKey($role->id)->lockForUpdate()->firstOrFail();
            $beforeKeys = $role->permissions()->pluck('key')->sort()->values()->all();
            $baseline = $created ? $preset->permissions() : $beforeKeys;
            if ($expected !== null) {
                $actual = $baseline;
                sort($actual);
                sort($expected);
                if ($actual !== $expected) {
                    throw new \InvalidArgumentException('角色权限已被其他操作更新，请刷新后重试。');
                }
            }

            $legacy = array_values(array_filter($beforeKeys, fn (string $key): bool => ! PermissionCatalog::isValid($key)));
            foreach ($permissionKeys as $key) {
                if (! PermissionCatalog::isValid($key) && ! in_array($key, $legacy, true)) {
                    throw new \InvalidArgumentException('包含无效的权限键。');
                }
            }
            $permissionKeys = array_values(array_unique([...$permissionKeys, ...$legacy]));

            $ids = collect($permissionKeys)
                ->map(fn (string $key): int => $permissionClass::query()->firstOrCreate(['key' => $key], ['label' => $key])->id)
                ->all();
            $role->permissions()->sync($ids);

            $this->guardLastPermissionsHolder($role);

            $afterKeys = collect($permissionKeys)->sort()->values()->all();

            $this->audit->record(
                AuditActor::user($actor, AuditSource::InternalSystem),
                'role_template.permissions_updated',
                get_class($role),
                $role->getKey(),
                before: ['role' => $preset->value, 'permissions' => $beforeKeys],
                after: ['role' => $preset->value, 'permissions' => $afterKeys],
                reason: 'role_template_permissions_updated',
            );
        });
    }

    /** Toggle just one module grant without replacing unrelated or legacy permissions. */
    public function updateModule(RolePreset $preset, string $module, bool $enabled, Authenticatable $actor): void
    {
        if (! array_key_exists($module, ModulePermissionCatalog::modules())) {
            throw new \InvalidArgumentException('无效的业务模块。');
        }

        DB::transaction(function () use ($preset, $module, $enabled, $actor): void {
            $roleClass = self::ROLE_CLASS;
            $role = $roleClass::query()->where('key', $preset->roleKey())->lockForUpdate()->first();
            $before = $role ? $role->permissions()->pluck('key')->all() : $preset->permissions();
            $after = $enabled
                ? array_values(array_unique([...$before, $module]))
                : array_values(array_filter($before, fn (string $key): bool => $key !== $module));
            $this->updatePreset($preset, $after, $actor, $before);
        });
    }

    /** Ensure at least one active user retains system.permissions.manage after this role-template change. */
    private function guardLastPermissionsHolder(Model $role): void
    {
        $userClass = self::USER_CLASS;

        $holderCount = $userClass::query()
            ->where('is_active', true)
            ->get()
            ->filter(fn (Model $u): bool => $u->hasPermission(self::GUARD_KEY))
            ->count();

        if ($holderCount === 0) {
            throw IdentityGuardException::lastPermissionsHolder();
        }
    }
}
