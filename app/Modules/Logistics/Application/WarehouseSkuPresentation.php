<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Orders\Infrastructure\Models\OrderItem;

/**
 * Never present a placeholder as a verified warehouse SKU.
 * A historical gift with no selected physical mapping is explicitly unresolved.
 */
final class WarehouseSkuPresentation
{
    public static function sku(OrderItem $item): string
    {
        $sku = trim((string) ($item->final_sku ?: $item->resolved_fulfillment_sku ?: $item->sku));
        if (strcasecmp($sku, 'gift') === 0) {
            return '实际礼品SKU未登记';
        }

        return $sku;
    }

    /** Display only; never feed this label into a warehouse payload. */
    public static function label(OrderItem $item, ?\App\Modules\Products\Infrastructure\Models\Product $product = null): string
    {
        $sku = self::sku($item);
        if ($sku === '实际礼品SKU未登记') {
            return $sku;
        }
        $product ??= $item->relationLoaded('product') ? $item->product : null;
        $name = self::displayName($item, $product);
        if ($sku === '') {
            return $name !== '' ? $name : '无SKU';
        }
        return $name === '' ? $sku : $sku.'-'.$name;
    }

    /** Strip only known, complete SKU prefixes, never arbitrary digits or variant codes. */
    private static function displayName(OrderItem $item, ?\App\Modules\Products\Infrastructure\Models\Product $product): string
    {
        $identities = array_values(array_unique(array_filter(array_map(
            static fn ($code): string => trim((string) $code),
            [self::sku($item), $product?->sku, $item->sku, $item->resolved_fulfillment_sku]
        ), static fn (string $code): bool => $code !== '' && strcasecmp($code, 'gift') !== 0)));
        usort($identities, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ([$product?->material_full_name, $product?->name, $item->product_summary] as $raw) {
            $name = trim((string) $raw);
            // Repeated imports may produce SKU-SKU-名称. Stop at a different SKU.
            do {
                $before = $name;
                foreach ($identities as $code) {
                    if (strcasecmp($name, $code) === 0) {
                        $name = '';
                        break;
                    }
                    if (preg_match('/^'.preg_quote($code, '/').'(?:[\s\-_:：－　]+|(?=\p{Han}))/iu', $name, $prefix) === 1) {
                        $name = trim(substr($name, strlen($prefix[0])));
                        break;
                    }
                }
            } while ($name !== $before && $name !== '');
            if ($name !== '') {
                return $name;
            }
        }
        return '';
    }

    public static function verified(OrderItem $item): bool
    {
        $final = trim((string) $item->final_sku);
        $source = trim((string) $item->sku);
        $resolved = trim((string) $item->resolved_fulfillment_sku);
        if ($final !== '') {
            return strcasecmp($final, 'gift') !== 0
                && ($resolved === '' || strcasecmp($final, $resolved) === 0);
        }

        // Preserve the pre-Final-SKU safeguard for legacy rows. A different
        // resolved SKU with no verified final SKU is not safe for dispatch.
        return $source !== '' && strcasecmp($source, 'gift') !== 0
            && ($resolved === '' || strcasecmp($source, $resolved) === 0);
    }
}
