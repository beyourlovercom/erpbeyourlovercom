<?php

namespace App\Modules\Identity\Application;

/**
 * Canonical ERP1 business module grants. A new ordinary action should use the
 * owning module's registered permission; a new key must be classified here
 * explicitly. Unknown keys and privileged settings are never wildcard-granted.
 */
final class ModulePermissionCatalog
{
    /** @return array<string, array{label: string, permissions: list<string>}> */
    public static function modules(): array
    {
        return [
            'module.dashboard' => ['label' => '仪表盘', 'permissions' => ['dashboard.view']],
            'module.orders' => ['label' => '订单', 'permissions' => ['orders.view', 'orders.create', 'orders.import', 'orders.edit', 'orders.archive', 'orders.restore']],
            'module.logistics' => ['label' => '物流', 'permissions' => ['logistics.view', 'logistics.operate', 'domestic.review', 'logistics.rates.import']],
            'module.sync' => ['label' => '同步', 'permissions' => ['sync.view', 'sync.operate']],
            'module.b2b' => ['label' => 'B2B', 'permissions' => ['b2b.view', 'b2b.operate']],
            'module.customers' => ['label' => '客户', 'permissions' => ['customers.view', 'customers.operate']],
            'module.marketing' => ['label' => '营销', 'permissions' => ['marketing.view', 'marketing.operate', 'marketing.emails.view']],
            'module.kol' => ['label' => '网红', 'permissions' => ['kol.view', 'kol.operate', 'kol.payouts.request']],
            'module.inventory' => ['label' => '库存', 'permissions' => ['inventory.view', 'inventory.operate', 'inventory.overdue.manage', 'inventory.warehouses.manage', 'inventory.packaging.submit', 'inventory.packaging.review']],
            'module.procurement' => ['label' => '采购', 'permissions' => ['procurement.view', 'procurement.create', 'procurement.operate']],
            'module.products' => ['label' => '产品', 'permissions' => ['products.view', 'products.operate', 'products.parameters.submit', 'products.design.operate']],
            'module.guides' => ['label' => '指南', 'permissions' => ['guides.view', 'guides.manage']],
            'module.accounting' => ['label' => '算账', 'permissions' => ['accounting.view', 'analysis.view']],
        ];
    }

    /** @return list<string> */
    public static function operationsGrants(): array
    {
        return ['module.orders', 'module.logistics', 'module.products', 'module.inventory', 'module.marketing'];
    }

    /** @param list<string> $keys @return list<string> */
    public static function expand(array $keys): array
    {
        $effective = array_fill_keys($keys, true);
        foreach (self::modules() as $grant => $module) {
            if (! isset($effective[$grant])) {
                continue;
            }
            foreach ($module['permissions'] as $key) {
                $effective[$key] = true;
            }
        }

        return array_keys($effective);
    }

    /** Explicit security/financial/compatibility keys outside normal module grants. */
    public static function independentKeys(): array
    {
        return [
            'customers.import', 'customers.export',
            'kol.views.manage', 'kol.approvals.manage', 'kol.affiliates.manage', 'kol.payouts.approve', 'kol.payouts.manage',
            'system.permissions.manage', 'audit.view',
            'b2b.approve', 'b2b.partner.view', 'b2b.partner.operate', 'b2b.wallet.finance',
            'backup.view', 'backup.create', 'backup.download', 'backup.publish_github',
            'backup.delete', 'backup.restore', 'backup.manage',
            'prototype.view', 'architecture.foundation.view',
            'billing.domestic', 'billing.overseas', 'billing.review', 'billing.monitor',
        ];
    }
}
