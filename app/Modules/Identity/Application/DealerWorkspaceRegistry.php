<?php

namespace App\Modules\Identity\Application;

final class DealerWorkspaceRegistry
{
    public const PAGES = ['import' => '导入 / 复制订单', 'order' => '订单列表', 'price' => '合作报价', 'inventory' => '合作库存', 'accounting' => '财务结算', 'settings' => '设置'];

    public static function get(string $key): array
    {
        return match ($key) {
            'cy' => ['key' => 'cy', 'name' => '春意', 'prefix' => 'CY', 'company_id' => (int) config('chunyi_workspace.company_id', 1), 'partner' => 'CHUNYI'],
            'mtzn' => ['key' => 'mtzn', 'name' => '墨瞳智能', 'prefix' => 'MTZN', 'company_id' => (int) config('chunyi_workspace.mtzn_company_id', 2), 'partner' => 'MTZN'],
            default => throw new \InvalidArgumentException('Unknown dealer workspace'),
        };
    }

    public static function requestKey(): string
    {
        $route = request()->route()?->getName() ?? '';

        return $route === 'orders.collaboration.mtzn' || str_starts_with($route, 'orders.collaboration.mtzn.') ? 'mtzn' : 'cy';
    }

    public static function forCompany($company): ?array
    {
        if (! $company) {
            return null;
        }
        foreach (['cy', 'mtzn'] as $key) {
            $w = self::get($key);
            if ((int) $company->id === $w['company_id'] && $company->name === $w['name']) {
                return $w;
            }
        }

        return null;
    }
}
