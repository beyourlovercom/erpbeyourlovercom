<?php

namespace App\Modules\Shell\Application;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\Contracts\InventoryRepository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

final class ErpShellNavigation
{
    public function __construct(private readonly InventoryRepository $inventory) {}

    public function for(Authenticatable $user): array
    {
        $items = collect(config('erp_shell_navigation'))->map(function (array $item) use ($user): array {
            if (($item['key'] ?? null) === 'marketing') {
                $item['children'][] = [
                    'key' => 'marketing-analytics', 'label' => '分析系统', 'path' => '/ana',
                    'route' => 'analytics.entry', 'permission' => 'marketing.view',
                    'internal_only' => true, 'full_page' => true, 'placeholder' => false,
                ];
                if (\App\Modules\Marketing\Experience\Controllers\SeoNativeEntryController::allows($user)
                    && \App\Modules\Marketing\Experience\Controllers\SeoNativeEntryController::nativeEntryUrl() !== null) {
                    $item['children'][] = [
                        'key' => 'marketing-seo', 'label' => 'SEO 系统', 'path' => '/seo',
                        'route' => 'seo.native.entry', 'permission' => 'marketing.view',
                        'internal_only' => true, 'full_page' => true, 'placeholder' => false,
                    ];
                }
            }
            return $item;
        })->flatMap(function (array $item): array {
            if (($item['key'] ?? null) !== 'mail') {
                return [$item];
            }

            // Keep the original /mail launch untouched. A sibling is visible
            // even before opening the mail module (which normally opens Koi).
            // Derive the fallback from the existing internal-only item so it
            // never introduces another permission or mailbox grant.
            return [$item, array_replace($item, [
                'key' => 'mail-legacy',
                'label' => '邮件工作台（旧版）',
                'path' => '/mail?view=legacy',
                'full_page' => true,
                'children' => [],
            ])];
        });
        if (config('ticket_os.enabled')) {
            $ticket = config('ticket_os.navigation');
            // Remove the legacy duplicate even when production is using cached configuration.
            $ticket['children'] = array_values(array_filter($ticket['children'],
                fn (array $child) => ($child['key'] ?? null) !== 'ticket-os-all'));
            if (config('ticket_os.simple_operations_enabled')) {
                $ticket['children'] = [...$ticket['children'], ...config('ticket_os.simple_navigation', [])];
                // Runtime entry preserves the existing cached configuration and all old routes.
                if ($user instanceof \App\Modules\Identity\Infrastructure\Models\User
                    && \App\Modules\Support\Experience\Controllers\TicketOperationsReportController::allows($user)) {
                    array_unshift($ticket['children'], ['key'=>'ticket-os-overview','label'=>'工单总表','path'=>'/ticket-os/overview','route'=>'ticket-os.overview.index','permission'=>'analysis.view','placeholder'=>false]);
                }
                foreach ($ticket['children'] as &$child) if (($child['key']??null)==='ticket-os-reports') $child['label']='周/月报表';
                unset($child);
            }
            $items->push($ticket);
        }
        return $items
            ->filter(fn (array $item) => $this->allowed($user, $item))
            ->map(function (array $item) use ($user): array {
                $serialized = $this->serialize($user, $item);
                if ($item['key'] === 'inventory') {
                    $serialized['children'] = $this->withWarehouseShortcuts($serialized['children']);
                }

                return $serialized;
            })
            ->values()->all();
    }

    private function withWarehouseShortcuts(array $children): array
    {
        $shortcuts = collect($this->inventory->warehouseList())
            ->filter(fn (array $warehouse): bool => (bool) ($warehouse['is_active'] ?? false))
            ->map(fn (array $warehouse): array => [
                'key' => 'inventory-warehouse-'.$warehouse['id'],
                'label' => $warehouse['name'],
                'emoji' => null,
                'path' => '/inventory/'.$warehouse['slug'],
                'route' => 'inventory.warehouse.show',
                'placeholder' => false,
                'group' => false,
                'children' => [],
            ])
            ->values()->all();

        $result = [];
        foreach ($children as $child) {
            $result[] = $child;
            if ($child['key'] === 'inventory-list') {
                $result = [...$result, ...$shortcuts];
            }
        }

        return $result;
    }

    private function allowed(Authenticatable $user, array $item): bool
    {
        if (($item['internal_only'] ?? false) && (! $user instanceof User || ! $user->is_active || DealerAccountAccess::external($user))) {
            return false;
        }
        if (($item['key'] ?? null) === 'logistics-billing'
            && (! config('billing_manager.enabled') || ! $user->is_active
                || app(\App\Modules\Finance\Application\BillingManagerScope::class)->codes($user) === [])) {
            return false;
        }

        $permissionsAny = array_values(array_filter([
            $item['permission'] ?? null,
            ...($item['permissions_any'] ?? []),
        ]));

        if ($permissionsAny !== [] && ! collect($permissionsAny)->contains(fn (string $permission) => Gate::forUser($user)->allows($permission))) {
            // Only explicitly opted-in modules may be exposed through a narrower
            // authorized child. This avoids leaking unrelated prototype-backed
            // modules when a user lacks the parent module permission.
            if (! ($item['allow_child_entry'] ?? false)
                || empty($item['children'])
                || ! collect($item['children'])->contains(fn (array $child) => $this->allowed($user, $child))) {
                return false;
            }
        }

        foreach ($item['permissions_all'] ?? [] as $permission) {
            if (! Gate::forUser($user)->allows($permission)) {
                return false;
            }
        }

        return true;
    }

    private function serialize(Authenticatable $user, array $item): array
    {
        $children = collect($item['children'] ?? [])
            ->filter(fn (array $child) => empty($child['permission']) || $this->allowed($user, $child))
            ->map(fn (array $child) => $this->serialize($user, $child))
            ->values()->all();

        return [
            'key' => $item['key'],
            'label' => $item['label'],
            'emoji' => $item['emoji'] ?? null,
            'path' => $item['path'],
            'route' => $item['route'],
            'placeholder' => $item['placeholder'],
            'group' => $item['group'] ?? false,
            ...(($item['full_page'] ?? false) ? ['full_page' => true] : []),
            'children' => $children,
        ];
    }
}
