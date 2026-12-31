<?php

namespace App\Modules\Shell\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class WorkspacePreference
{
    public const NAMESPACE = 'workspace.tabs.v3';
    private const DOMESTIC = ['review','stockout','pending','frozen','outsource','today-4px','today-weship','exceptions','today','all'];

    public function __construct(private readonly ErpShellNavigation $navigation) {}

    public function resume(User $user): ?string
    {
        $saved = app(UserUiPreferenceService::class)->get($user, self::NAMESPACE);
        return $saved === null ? null : $this->normalize($user, $saved)['active'];
    }

    private function routeAllowed(User $user, string $href): bool
    {
        // Match only the known navigation entry, without executing a controller.
        try { $route = Route::getRoutes()->match(Request::create($href, 'GET')); }
        catch (HttpException) { return false; }
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware) || ! str_starts_with($middleware, 'can:')) continue;
            $ability = substr($middleware, 4);
            if (str_contains($ability, ',') || ! $user->can($ability)) return false;
        }
        return true;
    }

    public function normalize(User $user, array $value): array
    {
        $allowed = [];
        $walk = function (array $items) use (&$walk, &$allowed): void {
            foreach ($items as $item) {
                $path = explode('?', (string) ($item['path'] ?? ''))[0];
                if (preg_match('~^/[a-zA-Z0-9/_-]+$~D', $path)
                    && ! ($item['placeholder'] ?? false)
                    && ! ($item['full_page'] ?? false)
                    && ! preg_match('~/(?:create|import|edit|backup)$~D', $path)) {
                    $allowed[$path] = (string) ($item['label'] ?? '工作页面');
                }
                $walk($item['children'] ?? []);
            }
        };
        $walk($this->navigation->for($user));
        // Existing work lists reached from module pages instead of sidebar.
        foreach ([
            '/inventory/overdue'=>['inventory.view','超期库存'],
            '/purchase/orders'=>['procurement.view','采购订单'],
            '/logistics/review'=>['logistics.view','复核单'],
            '/logistics/completed'=>['logistics.view','已完成'],
            '/logistics/cancelled'=>['logistics.view','已取消'],
            '/logistics/rates'=>['logistics.view','物流报价'],
            '/kol/payouts'=>['kol.view','结算工作流'],
        ] as $path => [$permission,$label]) {
            if ($user->can($permission)) $allowed[$path] = $label;
        }

        // These are distinct operational read views, not arbitrary query strings.
        if (isset($allowed['/logistics/china'])) {
            foreach (self::DOMESTIC as $view) $allowed['/logistics/china?view='.$view] = '国内发货 · '.(['review'=>'待审核','stockout'=>'缺货','pending'=>'待发货','frozen'=>'冻结发货','outsource'=>'外采单','today-4px'=>'今日速达','today-weship'=>'今日纬狮','exceptions'=>'异常订单','today'=>'今日订单','all'=>'全部国内订单'][$view]);
        }
        if (isset($allowed['/logistics/oversea'])) {
            foreach (['us-ny','us-moreplus','us-3sm','de-tianyun','ca','us-amz'] as $warehouse) {
                $allowed['/logistics/oversea/'.$warehouse] = '海外仓 · '.$warehouse;
            }
        }
        // Orders have their own route permission, independent of the customer/kol module.
        if ($user->can('orders.view')) {
            $allowed['/orders']='订单总表';
            $allowed['/customers/orders']='客户订单';
            $allowed['/kol/orders']='网红订单';
        }
        $tabs = []; $seen = []; $pins = 0;
        foreach (array_slice(is_array($value['tabs'] ?? null) ? $value['tabs'] : [], 0, 90) as $tab) {
            if (! is_array($tab)) continue;
            $href = $tab['href'] ?? null;
            if (! is_string($href) || ! isset($allowed[$href]) || isset($seen[$href]) || ! $this->routeAllowed($user, $href)) continue;
            $seen[$href] = true;
            $pinned = ($tab['pinned'] ?? false) === true && $pins < 3;
            if ($pinned) $pins++;
            $tabs[] = ['key'=>$href,'href'=>$href,'title'=>$allowed[$href],
                'lastUsed'=>is_int($tab['lastUsed'] ?? null) ? max(0,min($tab['lastUsed'], 9999999999999)) : 0,
                'pinned'=>$pinned];
            if ($pinned) {
                $rank = $tab['pinOrder'] ?? null;
                $tabs[array_key_last($tabs)]['pinOrder'] = is_int($rank) && $rank > 0 && $rank <= 1000000000 ? $rank : $pins;
            }
            if (count($tabs) === 30) break;
        }
        $tabs = [...array_filter($tabs, fn ($tab) => $tab['pinned']), ...array_filter($tabs, fn ($tab) => ! $tab['pinned'])];
        $active = $value['active'] ?? null;
        return ['version'=>3,'tabs'=>$tabs,'active'=>is_string($active) && isset($seen[$active]) && $active !== '/marketing/traffic' ? $active : null];
    }
}
