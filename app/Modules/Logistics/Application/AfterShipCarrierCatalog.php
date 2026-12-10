<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Logistics\Infrastructure\Models\Carrier;

final class AfterShipCarrierCatalog
{
    /** Preserve historical aliases and existing slugs; only unknown carriers use Others. */
    public static function defaultSlug(string $name): string
    {
        return self::seedSlug($name) ?? 'other';
    }

    /** Null means an unreviewed name, not a confirmed unsupported carrier. */
    public static function seedSlug(string $name): ?string
    {
        $normalized = self::normalize($name);
        foreach ((array) config('erp_logistics.carriers', []) as $definition) {
            foreach ([...($definition['aliases'] ?? []), $definition['value'] ?? ''] as $alias) {
                if ($normalized !== '' && $normalized === self::normalize((string) $alias)) {
                    return (string) ($definition['aftership_slug'] ?? 'other') ?: 'other';
                }
            }
        }

        return null;
    }

    /** @param iterable<Carrier> $masters */
    public static function fromMasters(string $name, iterable $masters): string
    {
        $normalized = self::normalize($name);
        $fallback = self::defaultSlug($name);
        // Prefer exact canonical names over aliases (historical duplicate names exist).
        foreach ($masters as $master) {
            if ($normalized !== '' && self::normalize((string) $master->name) === $normalized) {
                return trim((string) $master->aftership_slug) ?: self::defaultSlug((string) $master->name);
            }
        }
        $matches = [];
        foreach ($masters as $master) {
            if ($normalized !== '' && in_array($normalized, array_map(self::normalize(...), array_map('strval', [$master->name_en, $master->name_zh])), true)) {
                $matches[] = trim((string) $master->aftership_slug) ?: self::defaultSlug((string) $master->name);
            }
        }
        $matches = array_values(array_unique($matches));
        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            return 'other';
        }
        // Aliases from the historical seed map follow the canonical master row.
        foreach ((array) config('erp_logistics.carriers', []) as $definition) {
            foreach ((array) ($definition['aliases'] ?? []) as $alias) {
                if ($normalized === '' || self::normalize((string) $alias) !== $normalized) {
                    continue;
                }
                foreach ($masters as $master) {
                    if (self::normalize((string) $master->name) === self::normalize((string) $definition['value'])) {
                        return trim((string) $master->aftership_slug) ?: $fallback;
                    }
                }
            }
        }

        return $fallback;
    }

    public function slug(string $name): string
    {
        return self::fromMasters($name, Carrier::query()->get(['name', 'name_en', 'name_zh', 'aftership_slug']));
    }

    public static function normalize(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', str_replace(['_', '-'], ' ', $name)) ?? $name));
    }
}
