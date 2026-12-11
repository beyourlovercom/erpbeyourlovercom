<?php

namespace App\Modules\Identity\Infrastructure\Models;

use App\Modules\Identity\Application\ModulePermissionCatalog;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    /** @var array{super_admin:bool,permissions:array<string,true>}|null */
    private ?array $permissionStateCache = null;

    protected $fillable = ['name', 'email', 'contact_name', 'mobile', 'phone', 'qq', 'password', 'is_active', 'permission_mode'];

    protected $hidden = ['password', 'remember_token'];

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class);
    }

    public function customPermissions()
    {
        return $this->belongsToMany(Permission::class, 'permission_user');
    }

    public function hasPermission(string $permission): bool
    {
        // Dashboard is the mandatory home of every active ERP account.
        if ($permission === 'dashboard.view') {
            return (bool) $this->is_active;
        }

        $state = $this->permissionState();

        return $state['super_admin'] || isset($state['permissions'][$permission]);
    }

    /** Opaque client workspace scope; authorization itself remains server-side. */
    public function workspacePermissionFingerprint(): string
    {
        $state = $this->permissionState();
        $keys = array_keys($state['permissions']);
        sort($keys, SORT_STRING);
        $roles = $this->roles()->pluck('key')->all();
        sort($roles, SORT_STRING);

        return hash('sha256', json_encode([$this->id, $this->is_active, $this->permission_mode, $state['super_admin'], $keys, $roles], JSON_THROW_ON_ERROR));
    }

    /** @return array{super_admin:bool,permissions:array<string,true>} */
    private function permissionState(): array
    {
        if ($this->permissionStateCache !== null) {
            return $this->permissionStateCache;
        }

        if ($this->permission_mode === 'custom') {
            $roles = $this->roles()->get();
            $superAdmin = $roles->contains('key', 'super_admin');
            $keys = $superAdmin ? [] : $this->customPermissions()->pluck('key')->all();
        } else {
            $roles = $this->roles()->with('permissions:id,key')->get();
            $superAdmin = $roles->contains('key', 'super_admin');
            $keys = $superAdmin
                ? []
                : $roles->flatMap(fn (Role $role) => $role->permissions->pluck('key'))->unique()->values()->all();
        }

        if ($roles->contains(fn ($r) => in_array($r->key, ['chunyi_external', 'dealer_external'], true))) {
            $superAdmin = false;
            $keys = [];
        }

        return $this->permissionStateCache = [
            'super_admin' => $superAdmin,
            'permissions' => array_fill_keys(ModulePermissionCatalog::expand($keys), true),
        ];
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }
}
