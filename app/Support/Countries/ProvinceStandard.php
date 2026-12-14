<?php

namespace App\Support\Countries;

/** Exact country-scoped WooCommerce subdivision labels; never infer from city or ZIP. */
final class ProvinceStandard
{
    private static ?array $dictionary = null;

    private static function names(?string $country): array
    {
        self::$dictionary ??= json_decode(file_get_contents(dirname(__DIR__, 3).'/resources/data/countries/woo-states-10.3.0.json'), true, 512, JSON_THROW_ON_ERROR);

        return self::$dictionary[CountryStandard::resolve($country) ?? ''] ?? [];
    }

    public static function forAddress(?string $country, ?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }
        $names = self::names($country);
        $key = strtoupper(trim($value));
        $countryCode = CountryStandard::resolve($country);
        if ($countryCode === 'DE' && preg_match('/^[A-Z]{2}$/D', $key)) {
            $key = 'DE-'.$key;
        }
        if ($countryCode === 'US') {
            return UsStateStandard::name($value) ?? $names[$key] ?? $value;
        }

        return $names[$key] ?? $value;
    }

    /** For carrier contracts only. Unknown or ambiguous values remain unresolved. */
    public static function code(?string $country, ?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        if (CountryStandard::resolve($country) === 'US') {
            return UsStateStandard::resolve($value);
        }
        $names = self::names($country);
        $key = mb_strtolower(trim($value), 'UTF-8');
        $matches = [];
        foreach ($names as $code => $name) {
            if ($key === mb_strtolower((string) $code, 'UTF-8') || $key === mb_strtolower($name, 'UTF-8')) {
                $matches[] = (string) $code;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }
}
