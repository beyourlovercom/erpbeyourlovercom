<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\Exceptions\IdentityGuardException;
use App\Modules\Identity\Application\PermissionCatalog;
use App\Modules\Identity\Application\ModulePermissionCatalog;
use App\Modules\Identity\Application\RolePermissionsService;
use App\Modules\Identity\Application\RolePreset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class RolePermissionsController
{
    public function __construct(private readonly RolePermissionsService $rolePermissions) {}

    public function index(): Response
    {
        return Inertia::render('Identity/RolesPermissions/Index', [
            'presets' => $this->rolePermissions->allPresets(),
            'permissionCatalog' => PermissionCatalog::groups(),
            'moduleCatalog' => ModulePermissionCatalog::modules(),
        ]);
    }

    public function update(Request $request, string $preset): RedirectResponse
    {
        $presetEnum = RolePreset::tryFrom($preset);
        if ($presetEnum === null) {
            throw ValidationException::withMessages(['preset' => '无效的角色预设。']);
        }

        $data = $request->validate([
            'permissions' => ['present', 'array'],
            'expected_permissions' => ['sometimes', 'array'],
            'expected_permissions.*' => ['string'],
            'permissions.*' => ['string'],
        ]);

        $keys = $data['permissions'];

        try {
            $this->rolePermissions->updatePreset($presetEnum, $keys, $request->user(), $data['expected_permissions'] ?? null);
        } catch (IdentityGuardException $exception) {
            throw ValidationException::withMessages(['permissions' => $exception->getMessage()]);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['permissions' => $exception->getMessage()]);
        }

        return redirect()->route('settings.roles-permissions')->with('success', '角色权限已更新');
    }

    public function updateModule(Request $request, string $preset): RedirectResponse
    {
        $role = RolePreset::tryFrom($preset);
        abort_unless($role !== null, 404);
        $data = $request->validate([
            'module' => ['required', 'string', Rule::in(array_keys(ModulePermissionCatalog::modules()))],
            'enabled' => ['required', 'boolean'],
        ]);
        try {
            $this->rolePermissions->updateModule($role, $data['module'], (bool) $data['enabled'], $request->user());
        } catch (IdentityGuardException|\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['module' => $exception->getMessage()]);
        }

        return redirect()->route('settings.roles-permissions')->with('success', '模块授权已更新');
    }
}
