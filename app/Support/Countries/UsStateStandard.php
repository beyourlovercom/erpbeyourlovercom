<?php

namespace App\Support\Countries;

/** Exact USPS state-name/code normalization; never infer a state from a city or ZIP. */
final class UsStateStandard
{
    private const NAMES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas',
        'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware',
        'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho',
        'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas',
        'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland',
        'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi',
        'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada',
        'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York',
        'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma',
        'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina',
        'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah',
        'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington', 'WV' => 'West Virginia',
        'WI' => 'Wisconsin', 'WY' => 'Wyoming', 'DC' => 'District of Columbia',
        'AS' => 'American Samoa', 'GU' => 'Guam', 'MP' => 'Northern Mariana Islands',
        'PR' => 'Puerto Rico', 'VI' => 'U.S. Virgin Islands',
        'AA' => 'Armed Forces Americas', 'AE' => 'Armed Forces Europe', 'AP' => 'Armed Forces Pacific',
    ];

    public static function resolve(?string $value): ?string
    {
        $key = strtoupper(trim(preg_replace('/\s+/u', ' ', $value ?? '') ?? ''));
        if (isset(self::NAMES[$key])) {
            return $key;
        }
        foreach (self::NAMES as $code => $name) {
            if ($key === strtoupper($name)) {
                return $code;
            }
        }

        return match ($key) {
            'WASHINGTON DC', 'WASHINGTON D.C.', 'WASHINGTON, DC', 'WASHINGTON, D.C.', 'D.C.' => 'DC',
            'US VIRGIN ISLANDS', 'VIRGIN ISLANDS', 'UNITED STATES VIRGIN ISLANDS' => 'VI',
            default => null,
        };
    }

    /** Return the existing canonical USPS name, not the carrier code. */
    public static function name(?string $value): ?string
    {
        $code = self::resolve($value);

        return $code === null ? null : self::NAMES[$code];
    }

    /** Normalize recognized US values only; leave unknown and non-US source values intact. */
    public static function forAddress(?string $country, ?string $value): ?string
    {
        return CountryStandard::resolve($country) === 'US' ? (self::resolve($value) ?? $value) : $value;
    }
}
