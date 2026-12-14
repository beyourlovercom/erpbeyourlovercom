<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\CountryCarrierRule;

final class CountryCarrierRuleOverview
{
    public function __construct(private readonly CarrierRoutingPolicy $routing) {}

    /** Read-through projection only; never grants warehouse eligibility or dispatch. */
    public function data(): array
    {
        $custom = CountryCarrierRule::query()->with('carrier')->get()->keyBy('country_code');
        $legacy = config('carrier_routing.factory_country_overrides', []);
        $masters = Carrier::query()->get()->keyBy('name');
        $warehouses = Warehouse::query()->get()->keyBy(fn ($w) => strtoupper($w->code));
        $rows = [];
        $make = function (string $country, string $warehouse, string $type, array $route, ?CountryCarrierRule $rule = null, ?string $strategy = null) use ($masters, $warehouses): array {
            $carrier = $masters->get($route['carrier'] ?? '');
            $w = $warehouses->get($warehouse);
            return [
                'key' => $country.':'.$warehouse, 'id' => $rule?->id,
                'country_code' => $country, 'warehouse_code' => $warehouse,
                'warehouse_name' => config("warehouse_master.warehouses.{$warehouse}.name_zh", $warehouse),
                'warehouse_active' => $w?->is_active,
                'kind' => $type, 'allocation_strategy' => $strategy,
                'carrier_id' => $rule?->carrier_id ?? $carrier?->id,
                'carrier_name' => $rule?->carrier?->displayName() ?? $carrier?->displayName() ?? ($route['carrier'] ?? ''),
                'carrier_code' => $rule?->carrier?->name ?? ($route['carrier'] ?? ''),
                'carrier_active' => $rule?->carrier?->is_active ?? $carrier?->is_active ?? false,
                'is_active' => $rule?->is_active ?? true,
                'effective_carrier' => $carrier?->displayName() ?? ($route['carrier'] ?? ''),
                'service' => $route['service'] ?? null,
                'service_ready' => filled($route['carrier_service_id'] ?? null),
            ];
        };
        $codes = array_unique([...array_keys($legacy), ...$custom->keys()->all()]);
        sort($codes);
        foreach ($codes as $code) {
            $rule = $custom->get($code);
            $row = $make($code, 'FACTORY', $rule ? 'custom' : 'legacy', $this->routing->factoryRoute($code), $rule);
            $row['has_legacy'] = array_key_exists($code, $legacy);
            $rows[] = $row;
        }

        $pairs = [];
        foreach (config('carrier_routing.countries', []) as $code => $policy) {
            foreach (array_keys($policy['warehouses'] ?? []) as $warehouse) {
                $pairs[$code][$warehouse] = 'warehouse_fixed';
            }
        }
        // Physical eligibility is not automatic allocation. Expose eligible
        // destinations using the existing warehouse default, separately labeled.
        foreach (config('warehouse_routing.destination_allowlists', []) as $warehouse => $countries) {
            if (! config("carrier_routing.warehouse_defaults.{$warehouse}")) continue;
            foreach ($countries as $code) {
                $pairs[$code][$warehouse] ??= 'warehouse_default';
            }
        }
        ksort($pairs);
        foreach ($pairs as $code => $byWarehouse) {
            ksort($byWarehouse);
            foreach ($byWarehouse as $warehouse => $type) {
                $rows[] = $make($code, $warehouse, $type, $this->routing->warehouseRoute($code, $warehouse), null,
                    config("warehouse_routing.countries.{$code}.strategy"));
            }
        }
        $fallback = $this->routing->factoryRoute(null);
        return ['rows' => $rows, 'fallback' => [
            'carrier' => $this->routing->displayName($fallback['carrier'] ?? ''),
            'service' => $fallback['service'] ?? null,
        ]];
    }
}
