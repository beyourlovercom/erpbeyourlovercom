<?php

namespace App\Modules\Identity\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class DealerAccountAccess
{
    public const ROLE = 'dealer_external';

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

    public static function workspace($user): ?array
    {
        $b = self::binding($user);
        if (! $b) {
            return null;
        }
        $w = DealerWorkspaceRegistry::forCompany(self::dealerCompany((int) $b->company_id));
        if (! $w || ! in_array($b->landing_key, array_map(fn ($p) => $w['key'].'.'.$p, array_keys(DealerWorkspaceRegistry::PAGES)), true)) {
            return null;
        }

        return $w;
    }

    public static function cy($user): bool
    {
        return (self::workspace($user)['key'] ?? null) === 'cy';
    }

    public static function options(): array
    {
        return DB::table('companies')->whereNull('archived_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('b2b_price_books')->whereColumn('b2b_price_books.company_id', 'companies.id')->where('kind', 'dealer'))
            ->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'entries' => self::entries($c)])->all();
    }

    private static function entries($company): array
    {
        $w = DealerWorkspaceRegistry::forCompany($company);
        if (! $w) {
            return [['value' => 'pending', 'label' => '尚未开通专属工作台']];
        }

        return collect(DealerWorkspaceRegistry::PAGES)->map(fn ($label, $page) => ['value' => $w['key'].'.'.$page, 'label' => $w['name'].' · '.$label])->values()->all();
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
        $w = self::workspace($user);
        if ($b && $w) {
            return route('orders.collaboration.'.$b->landing_key);
        }

        return route('dealer.workspace.pending');
    }
}
