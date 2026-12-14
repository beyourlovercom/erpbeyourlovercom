<?php

namespace App\Modules\Identity\Application;

enum RolePreset: string
{
    case Logistics = 'logistics';
    case DomesticBusiness = 'domestic_business';
    case SalesRepresentative = 'sales_representative';
    case B2bSales = 'b2b_sales';
    case KolSpecialist = 'kol_specialist';
    case KolManager = 'kol_manager';
    case Finance = 'finance';
    case Operations = 'operations';
    case Writer = 'writer';
    case Designer = 'designer';
    case Collaborator = 'collaborator';
    case Administrator = 'administrator';
    case DealerExternal = 'dealer';

    public function roleKey(): string
    {
        return $this === self::DealerExternal ? 'dealer_external' : 'role_preset_'.$this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::Logistics => '物流',
            self::DomesticBusiness => '国内商务（Kaven）',
            self::SalesRepresentative => '业务员',
            self::B2bSales => 'B2B 业务员',
            self::KolSpecialist => '网红专员',
            self::KolManager => '网红经理',
            self::Finance => '财务',
            self::Operations => '运营',
            self::Writer => '写手',
            self::Designer => '设计师',
            self::Collaborator => '协作者',
            self::Administrator => '管理员',
            self::DealerExternal => '经销商',
        };
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return match ($this) {
            self::Logistics => ['dashboard.view', 'orders.view', 'orders.archive', 'logistics.view', 'logistics.operate', 'sync.view', 'sync.operate', 'products.view', 'inventory.view'],
            self::DomesticBusiness => ['dashboard.view', 'orders.view', 'orders.archive', 'logistics.view', 'logistics.operate', 'domestic.review', 'sync.view', 'sync.operate', 'products.view', 'inventory.view'],
            self::SalesRepresentative => ['dashboard.view', 'customers.view', 'customers.operate', 'orders.view', 'orders.create', 'orders.edit', 'products.view', 'inventory.view'],
            self::B2bSales => ['module.b2b', 'module.inventory', 'module.products', 'b2b.approve'],
            self::KolSpecialist => ['dashboard.view', 'kol.view', 'kol.operate', 'kol.payouts.request', 'orders.view', 'orders.create', 'orders.edit', 'products.view', 'inventory.view'],
            self::KolManager => ['dashboard.view', 'kol.view', 'kol.operate', 'kol.views.manage', 'kol.approvals.manage', 'kol.affiliates.manage', 'kol.payouts.request', 'kol.payouts.approve', 'orders.view', 'orders.create', 'orders.edit', 'products.view', 'inventory.view'],
            self::Finance => ['dashboard.view', 'orders.view', 'accounting.view', 'analysis.view', 'kol.payouts.manage', 'products.view', 'inventory.view'],
            self::Operations => ['b2b.partner.view', 'b2b.partner.operate', ...ModulePermissionCatalog::operationsGrants(), 'dashboard.view', 'customers.view', 'customers.operate', 'orders.view', 'orders.create', 'orders.import', 'orders.edit', 'orders.archive', 'logistics.view', 'domestic.review', 'sync.view', 'analysis.view', 'inventory.view', 'inventory.overdue.manage', 'procurement.view', 'products.view', 'kol.view', 'kol.operate', 'kol.views.manage', 'marketing.view', 'marketing.operate'],
            self::Writer => ['dashboard.view', 'guides.view', 'guides.manage', 'products.view', 'inventory.view'],
            self::Designer => ['dashboard.view', 'products.design.operate'],
            self::Collaborator => ['dashboard.view'],
            self::Administrator => self::allPermissionKeys(),
            self::DealerExternal => [],
        };
    }

    /** @return list<string> */
    public static function allPermissionKeys(): array
    {
        $keys = array_values(array_filter(array_map(
            fn (AuthorizationKeys $key): ?string => str_contains($key->value, '.') ? $key->value : null,
            AuthorizationKeys::cases(),
        )));
        sort($keys);

        return $keys;
    }

    public static function fromRoleKey(?string $roleKey): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->roleKey() === $roleKey) {
                return $case;
            }
        }

        return null;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $case): array => ['value' => $case->value, 'label' => $case->label()], self::cases());
    }
}
