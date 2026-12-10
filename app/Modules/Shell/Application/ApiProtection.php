<?php

namespace App\Modules\Shell\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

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

    private function unlockHash(): string
    {
        if ((string)config('api_protection.vault_path')!=='') {
            return (string)app(ApiConfigVault::class)->unlockHash();
        }
        return (string)config('api_protection.unlock_hash');
    }

    public function canInitialize(): bool
    {
        return config('api_protection.vault_status')==='ready' && !$this->provisioned();
    }

    public function initialize(Request $request,string $loginPassword,string $unlockPassword): void
    {
        abort_unless($this->isOwner($request->user())&&$this->canInitialize(),403);
        $rate='api-protection:unlock:'.$request->user()->id;
        abort_if(RateLimiter::tooManyAttempts($rate,5),429);
        RateLimiter::hit($rate,900);
        abort_unless(Hash::check($loginPassword,$request->user()->getAuthPassword())&&!hash_equals($loginPassword,$unlockPassword),403);
        app(ApiConfigVault::class)->initializeUnlockHash(password_hash($unlockPassword,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT));
        RateLimiter::clear($rate);
    }

    public function provisioned(): bool
    {
        return (int) config('api_protection.owner_id') > 0
            && strlen((string) config('api_protection.owner_email_sha256')) === 64
            && password_get_info($this->unlockHash())['algo'] !== null;
    }

    private function grantKey(Request $request, string $scope): string
    {
        return 'api-protection:grant:'.hash('sha256', $request->session()->getId().'|'.$request->user()->id.'|'.$scope);
    }

    public function unlock(Request $request, string $scope, string $loginPassword, string $unlockPassword): void
    {
        abort_unless(!$request->attributes->get('erp.local_admin_bypass.active') && $this->isOwner($request->user()) && $this->provisioned(), 403, 'API 保护未授权');
        $rate = 'api-protection:unlock:'.$request->user()->id;
        abort_if(RateLimiter::tooManyAttempts($rate, 5), 429, '尝试次数过多');
        RateLimiter::hit($rate, 900);
        abort_unless(Hash::check($loginPassword, $request->user()->getAuthPassword())
            && password_verify($unlockPassword, $this->unlockHash()), 403, '验证失败');
        RateLimiter::clear($rate);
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
