<?php

namespace App\Modules\Products\Application;

/**
 * Canonical lifecycle values are separate from editable internal tags.
 * A null lifecycle is not a decision to change website saleability.
 */
final class ProductTagPolicy
{
    public const LIFECYCLES = [
        'development' => '开发中',
        'sampling' => '打样中',
        'normal' => '正常销售',
        'paused' => '暂停销售',
        'clearance' => '清仓中',
        'discontinued' => '已停产',
        'obsolete' => '已淘汰',
    ];

    public const SUPPLY_TYPES = [
        'in_house' => '自产款',
        'purchased' => '外采款',
        'oem' => 'OEM款',
        'odm' => 'ODM款',
        'dropship' => '代发款',
        'bundle' => '组合款',
    ];

    /** A composite commerce SKU is not a physical replenishment unit. */
    public static function isMultiProductSku(?string $sku): bool
    {
        return str_contains((string) $sku, '&');
    }

    public static function excludesRestockSuggestions(?string $lifecycle): bool
    {
        return $lifecycle === 'clearance' || self::requiresSoldOut($lifecycle);
    }

    public static function requiresSoldOut(?string $lifecycle): bool
    {
        return in_array($lifecycle, ['paused', 'discontinued', 'obsolete'], true);
    }
}
