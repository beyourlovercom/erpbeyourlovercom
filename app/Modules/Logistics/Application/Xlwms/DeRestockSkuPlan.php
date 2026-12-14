<?php

namespace App\Modules\Logistics\Application\Xlwms;

use RuntimeException;

/** Verified ERP data only. Dangerous goods classification is not inferred from a battery flag. */
final class DeRestockSkuPlan
{
    public static function defaults(object $product): array
    {
        $out = ['sku' => $product->sku, 'productName' => trim((string) ($product->name ?? '')) ?: null, 'sizeUnit' => 'cm', 'weightUnit' => 'kg', 'dangerousCargo' => null];
        foreach (['length' => 'length_cm', 'width' => 'width_cm', 'height' => 'height_cm', 'weight' => 'shipping_weight_kg'] as $k => $f) {
            $v = $product->$f ?? null;
            $out[$k] = is_numeric($v) && is_finite((float) $v) && (float) $v >= 0.001 ? number_format((float) $v, 3, '.', '') : null;
        }

        return $out;
    }

    public static function missing(array $defaults): array
    {
        return array_values(array_filter(['productName', 'length', 'width', 'height', 'weight', 'dangerousCargo'], fn ($k) => ($defaults[$k] ?? null) === null));
    }

    public static function payload(array $defaults, array $input): array
    {
        foreach ($input as $k => $v) {
            if (! in_array($k, self::missing($defaults), true)) {
                throw new RuntimeException('DE_RESTOCK_SKU_OVERRIDE');
            }
        }
        $r = array_replace($defaults, $input);
        if (! is_string($r['sku'] ?? null) || ! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $r['sku']) || ! is_string($r['productName'] ?? null) || trim($r['productName']) === '' || mb_strlen($r['productName']) > 255 || ! in_array($r['dangerousCargo'] ?? null, range(1, 8), true) || ($r['sizeUnit'] ?? null) !== 'cm' || ($r['weightUnit'] ?? null) !== 'kg') {
            throw new RuntimeException('DE_RESTOCK_SKU_PROFILE');
        }
        foreach (['length', 'width', 'height', 'weight'] as $f) {
            $v = $r[$f] ?? null;
            if (! is_numeric($v) || ! is_finite((float) $v) || (float) $v < 0.001 || abs((float) $v - round((float) $v, 3)) > 1e-8) {
                throw new RuntimeException('DE_RESTOCK_SKU_PROFILE');
            }$r[$f] = number_format((float) $v, 3, '.', '');
        }

        return $r;
    }
}
