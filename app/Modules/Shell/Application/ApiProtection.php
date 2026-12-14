<?php

namespace App\Modules\Shell\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class ApiProtection
{
    private ?int $warehouseWrite = null;

    public static function enforced(): bool
    {
        return ! app()->environment('testing') || config('api_protection.test_enforce') === true;
    }

    public function isOwner(?User $user): bool
    {
        $pin = (string) config('api_protection.owner_email_sha256');
        return $user && $user->is_active && (int) $user->id === (int) config('api_protection.owner_id')
            && strlen($pin) === 64 && hash_equals($pin, hash('sha256', strtolower(trim($user->email))))
            && $user->can('system.permissions.manage');
    }

    public function provisioned(): bool
    {
        return (int) config('api_protection.owner_id') > 0
            && preg_match('/^[a-f0-9]{64}$/D', (string) config('api_protection.owner_email_sha256')) === 1;
    }

    private function grantKey(Request $request, string $scope): string
    {
        return 'api-protection:click-grant:v2:'.hash('sha256', $request->session()->getId().'|'.$request->user()->id.'|'.$scope);
    }

    /** Explicit Owner action in an authenticated, CSRF-protected session. */
    public function unlock(Request $request, string $scope): void
    {
        abort_unless(!$request->attributes->get('erp.local_admin_bypass.active')
            && $this->isOwner($request->user()) && $this->provisioned(), 403, '仅已登录的 Owner 可解锁 API');
        Cache::put($this->grantKey($request, $scope), true, now()->addMinutes(10));
    }

    public function revoke(Request $request, string $scope): void
    {
        Cache::forget($this->grantKey($request, $scope));
    }

    public function consume(Request $request, string $scope): void
    {
        abort_unless(!$request->attributes->get('erp.local_admin_bypass.active') && $this->isOwner($request->user()) && $this->provisioned(), 403, 'API 已锁定');
        $key = $this->grantKey($request, $scope);
        Cache::lock($key.':mutex', 15)->block(3, function () use ($key): void {
            abort_unless(Cache::pull($key) === true, 403, '请在 API 管理页面重新解锁');
        });
    }

    public function permitsWarehouseWrite(?int $id): bool
    {
        return $id !== null && $this->warehouseWrite === $id;
    }

    public function warehouseWrite(Request $request, int $id, callable $write): mixed
    {
        $this->consume($request, 'warehouse-'.$id);
        $this->warehouseWrite = $id;
        try {
            return $write();
        } finally {
            $this->warehouseWrite = null;
        }
    }
}
