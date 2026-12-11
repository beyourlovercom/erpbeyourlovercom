<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Logistics\Infrastructure\Models\Carrier;

final class TrackingLinkRules
{
    /** Only HTTPS, fixed public-looking authority and one placeholder in path/query/fragment. */
    public static function validTemplate(string $template): bool
    {
        if (strlen($template) > 500 || substr_count($template, '{tracking_number}') !== 1
            || preg_match('/[\s\\\\]/u', $template) || ! str_starts_with($template, 'https://')) {
            return false;
        }
        $parts = parse_url(str_replace('{tracking_number}', 'TRACK1234', $template));
        $authority = preg_split('~[/?#]~', substr($template, 8), 2)[0] ?? '';
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user'], $parts['pass']) && ! isset($parts['port'])
            && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/iD', $authority) === 1
            && ! str_contains($authority, '..') && strtolower($parts['host'] ?? '') === strtolower($authority);
    }

    /** Public URL configuration only; never expose credentials or order data. */
    public static function forBrowser(): array
    {
        return Carrier::query()->get(['name', 'name_en', 'name_zh', 'display_name', 'tracking_url_template'])
            ->map(function (Carrier $carrier): array {
                $aliases = [$carrier->name_en, $carrier->name_zh, $carrier->display_name, $carrier->displayName()];
                foreach ((array) config('erp_logistics.carriers', []) as $definition) {
                    if (AfterShipCarrierCatalog::normalize($carrier->name) === AfterShipCarrierCatalog::normalize((string) $definition['value'])) {
                        $aliases = [...$aliases, ...($definition['aliases'] ?? []), $definition['label'] ?? ''];
                    }
                }
                $template = (string) $carrier->tracking_url_template;
                return ['name' => $carrier->name, 'aliases' => array_values(array_unique(array_filter($aliases))),
                    'template' => self::validTemplate($template) ? $template : null];
            })->all();
    }
}
