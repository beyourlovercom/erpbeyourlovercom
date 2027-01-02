<?php

namespace App\Modules\Logistics\Application\Email;

use App\Modules\Logistics\Application\AfterShipCarrierCatalog;
use App\Modules\Logistics\Application\TrackingLinkRules;

final class ShippingNoticeTracking
{
    public const UNIVERSAL = 'https://t.17track.net/en#nums=';

    public static function valid(string $number): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/+\-]{5,127}\z/D', $number) === 1
            && preg_match('/\A(?:TEST|MOCK|VOID|UAT|DEMO|DUMMY|PLACEHOLDER|UNKNOWN|NONE|N\/A)/i', $number) !== 1
            && ! in_array(strtoupper($number), ['TEST', 'MOCK', 'VOID', 'UAT', 'DEMO', 'DUMMY', 'PLACEHOLDER', 'UNKNOWN', 'NONE', 'N/A', 'NULL', 'TBD', 'NA', '0'], true);
    }

    public static function wy(string $number): bool
    {
        $number = trim($number);

        return self::valid($number) && str_starts_with(strtoupper($number), 'WY');
    }

    /** Same canonical official defaults as the ERP grid; arbitrary master URLs
     * are not used in customer mail. Domestic is always 17TRACK. */
    public static function link(string $carrier, string $number, bool $domestic): ?array
    {
        if (! self::valid($number) || trim($carrier) === '') {
            return null;
        }
        $universal = $domestic || self::wy($number);
        $fallback = ['carrier_name' => $universal ? '17TRACK' : $carrier, 'tracking_url' => self::UNIVERSAL.rawurlencode($number)];
        if ($universal) {
            return $fallback;
        }
        $rules = json_decode(file_get_contents(resource_path('js/lib/trackingLinkDefaults.json')), true, 32, JSON_THROW_ON_ERROR);
        $key = AfterShipCarrierCatalog::normalize($carrier);
        $exact = array_values(array_filter($rules, fn ($r) => AfterShipCarrierCatalog::normalize($r['name']) === $key));
        $matching = $exact ?: array_values(array_filter($rules, fn ($r) => in_array($key, array_map([AfterShipCarrierCatalog::class, 'normalize'], $r['aliases']), true)));
        if (count($matching) !== 1) {
            return $fallback;
        }
        $rule = $matching[0];
        if (! TrackingLinkRules::validTemplate($rule['template'])) {
            return $fallback;
        }

        return ['carrier_name' => $rule['name'], 'tracking_url' => str_replace('{tracking_number}', rawurlencode($number), $rule['template'])];
    }
}
