<?php

namespace App\Modules\Identity\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class DealerAccountAccess
{
    public const ROLE = 'dealer_external';

    private const CY_ROUTES = [
        'cy.import' => ['label' => '春意 · 导入 / 复制订单', 'route' => 'orders.collaboration.cy.import'],
        'cy.order' => ['label' => '春意 · 订单列表', 'route' => 'orders.collaboration.cy.order'],
        'cy.price' => ['label' => '春意 · 合作报价', 'route' => 'orders.collaboration.cy.price'],
        'cy.inventory' => ['label' => '春意 · 合作库存', 'route' => 'orders.collaboration.cy.inventory'],
        'cy.accounting' => ['label' => '春意 · 财务结算', 'route' => 'orders.collaboration.cy.accounting'],
    ];

    public static function external($user): bool
    {
        return $user && $user->loadMissing('roles')->roles->contains(fn ($r) => in_array($r->key, [self::ROLE, 'chunyi_external'], true));
    }

    public static function binding($user): ?object
    {
        if (! self::external($user) || ! Schema::hasTable('dealer_account_bindings')) {
            return null;
        }

        return DB::table('dealer_account_bindings')->where('user_id', $user->id)->first();
    }

    private static function dealerCompany(int $id): ?object
    {
        return DB::table('companies')->where('id', $id)->whereNull('archived_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('b2b_price_books')->whereColumn('b2b_price_books.company_id', 'companies.id')->where('kind', 'dealer'))
            ->first(['id', 'name']);
    }

    private static function cyCompany($company): bool
    {
        return $company && (int) $company->id === (int) config('chunyi_workspace.company_id', 1) && $company->name === '春意';
    }

    public static function cy($user): bool
    {
        $b = self::binding($user);

        return $b && self::cyCompany(self::dealerCompany((int) $b->company_id)) && isset(self::CY_ROUTES[$b->landing_key]);
    }

    public static function options(): array
    {
        return DB::table('companies')->whereNull('archived_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('b2b_price_books')->whereColumn('b2b_price_books.company_id', 'companies.id')->where('kind', 'dealer'))
            ->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'entries' => self::entries($c)])->all();
    }

    private static function entries($company): array
    {
        return self::cyCompany($company)
            ? collect(self::CY_ROUTES)->map(fn ($v, $k) => ['value' => $k, 'label' => $v['label']])->values()->all()
            : [['value' => 'pending', 'label' => '尚未开通专属工作台']];
    }

    public static function validateBinding(array $data): array
    {
        $company = self::dealerCompany((int) ($data['dealer_company_id'] ?? 0));
        if (! $company) {
            throw ValidationException::withMessages(['dealer_company_id' => '请选择有效 B2B 经销商。']);
        }
        $key = $data['dealer_landing_key'] ?? '';
        if (! in_array($key, array_column(self::entries($company), 'value'), true)) {
            throw ValidationException::withMessages(['dealer_landing_key' => '登录入口必须属于所选经销商。']);
        }

        return ['company_id' => (int) $company->id, 'landing_key' => $key];
    }

    public static function landing($user): string
    {
        $b = self::binding($user);
        if ($b && self::cy($user)) {
            return route(self::CY_ROUTES[$b->landing_key]['route']);
        }

        return route('dealer.workspace.pending');
    }
}
