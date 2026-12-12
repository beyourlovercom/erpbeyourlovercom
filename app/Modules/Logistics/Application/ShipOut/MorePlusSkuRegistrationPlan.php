<?php

namespace App\Modules\Logistics\Application\ShipOut;

use RuntimeException;

/** Read-only registration contract. Never submits, edits or aliases a warehouse SKU. */
final class MorePlusSkuRegistrationPlan
{
    public static function defaults(object $product, string $warehouse): array
    {
        $positive = static fn ($v) => is_numeric($v) && is_finite((float) $v) && (float) $v >= 0.001 && (float) $v <= 99999.999;
        $name = trim((string) ($product->name ?? ''));
        $grams = $positive($product->shipping_weight_kg ?? null) ? (int) round((float) $product->shipping_weight_kg * 1000) : null;
        $battery = $product->has_battery ?? null;
        $out = ['omsSku' => $product->sku, 'skuNameEN' => $name !== '' && preg_match('/^[\x20-\x7e]{1,120}$/D', $name) ? $name : null,
            'warehouseIds' => [$warehouse], 'distanceUnit' => 'cm', 'massUnit' => 'kg',
            'weight1' => $grams ? intdiv($grams, 1000) : null, 'weight2' => $grams ? $grams % 1000 : null,
            'batteryFlag' => in_array($battery, [true, false, 0, 1, '0', '1'], true) ? (bool) $battery : null,
            'type' => null, 'shippingType' => null, 'batteryType' => null];
        foreach (['length', 'width', 'height'] as $k) {
            $v = $product->{$k.'_cm'} ?? null;
            $out[$k] = $positive($v) ? round((float) $v, 3) : null;
        }

        return $out;
    }

    public static function missing(array $defaults): array
    {
        $required = ['skuNameEN', 'weight1', 'weight2', 'length', 'width', 'height', 'batteryFlag', 'type', 'shippingType'];
        if (($defaults['batteryFlag'] ?? null) === true) {
            $required[] = 'batteryType';
        }

        return array_values(array_filter($required, fn ($k) => ($defaults[$k] ?? null) === null));
    }

    /** Only fill genuinely missing fields from verified product data; operator cannot override ERP defaults.
     * The returned payload is for inspection, not authorization or provider submission. */
    public static function payload(array $defaults, array $input): array
    {
        $allowed = self::missing($defaults);
        if (($defaults['batteryFlag'] ?? null) === null && ($input['batteryFlag'] ?? null) === true) {
            $allowed[] = 'batteryType';
        }
        foreach ($input as $k => $v) {
            if (! in_array($k, $allowed, true)) {
                throw new RuntimeException('MP_SKU_PROFILE_OVERRIDE');
            }
        }
        $out = array_replace($defaults, $input);
        if (! is_string($out['omsSku'] ?? null) || ! preg_match('/^[A-Za-z0-9._-]{1,40}$/D', $out['omsSku'])
            || ($out['warehouseIds'] ?? null) !== ['1265864414750314497']
            || ($out['distanceUnit'] ?? null) !== 'cm' || ($out['massUnit'] ?? null) !== 'kg'
            || ! is_string($out['skuNameEN'] ?? null) || ! preg_match('/^[\x20-\x7e]{1,120}$/D', $out['skuNameEN']) || trim($out['skuNameEN']) === ''
            || ! is_int($out['weight1'] ?? null) || $out['weight1'] < 0 || $out['weight1'] > 99999
            || ! is_int($out['weight2'] ?? null) || $out['weight2'] < 0 || $out['weight2'] > 999 || $out['weight1'] + $out['weight2'] === 0
            || ! is_bool($out['batteryFlag'] ?? null) || ($out['type'] ?? null) !== 1 || ! in_array($out['shippingType'] ?? null, [1, 2], true)) {
            throw new RuntimeException('MP_SKU_PROFILE_INCOMPLETE');
        }
        foreach (['length', 'width', 'height'] as $k) {
            $v = $out[$k] ?? null;
            if (! is_numeric($v) || ! is_finite((float) $v) || (float) $v < 0.001 || (float) $v > 99999.999) {
                throw new RuntimeException('MP_SKU_PROFILE_INCOMPLETE');
            }
            $out[$k] = round((float) $v, 3);
        }
        // The provider describes battery types 1–6 but declares a string, so use
        // only those documented identifiers; live acceptance remains pending.
        if ($out['batteryFlag']) {
            if (! in_array($out['batteryType'] ?? null, ['1', '2', '3', '4', '5', '6'], true)) {
                throw new RuntimeException('MP_SKU_BATTERY_TYPE_REQUIRED');
            }
        } else {
            unset($out['batteryType']);
        }

        return $out;
    }
}
