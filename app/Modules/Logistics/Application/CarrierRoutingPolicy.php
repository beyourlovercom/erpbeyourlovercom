<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Logistics\Infrastructure\Models\CountryCarrierRule;

final class CarrierRoutingPolicy
{
    public function __construct(private readonly CarrierServiceCatalog $services) {}

    public function displayName(string $carrier): string
    {
        return $this->services->carrierDisplayName(trim($carrier));
    }

    /** @return array<string,mixed> */
    public function factoryRoute(?string $country): array
    {
        $country = strtoupper(trim((string) $country));
        $default = config('carrier_routing.factory_fallback', []);
        $override = $country !== '' ? config("carrier_routing.factory_country_overrides.{$country}") : null;
        if (! is_array($default)) $default = [];
        $rule = $country !== '' ? CountryCarrierRule::query()->with('carrier')
            ->where('country_code', $country)->where('is_active', true)->first() : null;
        if ($rule) {
            // Do not inherit 4PX service or rate metadata for a different carrier.
            // If its master or service is disabled, leave selection for staff.
            $carrier = $rule->carrier;
            if (! $carrier || ! $carrier->is_active || ! $this->services->defaultService($carrier->name, $country)) {
                return ['warehouse_code' => 'FACTORY', 'carrier' => '', 'service' => null, 'rate_source' => null, 'automatic_execution' => false];
            }
            return $this->normalizeRoute(['warehouse_code' => 'FACTORY', 'carrier' => $carrier->name,
                'service' => null, 'automatic_execution' => false, 'rate_source' => null], $country);
        }
        $route = is_array($override) ? array_replace($default, $override) : $default;
        return $this->normalizeRoute($route, $country);
    }

    /** @return array<string,mixed> */
    public function warehouseRoute(?string $country, string $warehouseCode): array
    {
        $country = strtoupper(trim((string) $country));
        $warehouseCode = strtoupper(trim($warehouseCode));
        if ($warehouseCode === 'FACTORY') {
            return $this->factoryRoute($country);
        }

        $route = $country !== '' ? config("carrier_routing.countries.{$country}.warehouses.{$warehouseCode}") : null;
        if (! is_array($route)) {
            $route = config("carrier_routing.warehouse_defaults.{$warehouseCode}");
        }
        return is_array($route) ? $this->normalizeRoute($route, $country) : [];
    }

    /** @param array<string,mixed> $route @return array<string,mixed> */
    private function normalizeRoute(array $route, ?string $country): array
    {
        $carrier = trim((string) ($route['carrier'] ?? ''));
        if ($carrier === '') return $route;
        $service = $this->services->resolve($carrier, $route['service'] ?? null, $country);
        if ($service) {
            $route['service'] = $service->service_value;
            $route['carrier_service_id'] = (int) $service->id;
        }
        return $route;
    }

    public function defaultCarrier(?string $country, string $warehouseCode): ?string
    {
        $carrier = trim((string) ($this->warehouseRoute($country, $warehouseCode)['carrier'] ?? ''));
        return $carrier !== '' ? $carrier : null;
    }
}
