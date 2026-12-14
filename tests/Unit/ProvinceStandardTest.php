<?php

namespace Tests\Unit;

use App\Support\Countries\ProvinceStandard;
use PHPUnit\Framework\TestCase;

final class ProvinceStandardTest extends TestCase
{
    public function test_country_scoped_exact_code_expansion(): void
    {
        foreach ([
            ['ES', 'B', 'Barcelona'],
            ['US', 'CA', 'California'],
            ['US', 'NY', 'New York'],
            ['CA', 'ON', 'Ontario'],
            ['AU', 'NSW', 'New South Wales'],
            ['DE', 'DE-HH', 'Hamburg'],
            ['DE', 'HH', 'Hamburg'],
            ['JP', 'JP13', 'Tokyo'],
            ['US', 'AE', 'Armed Forces Europe'],
        ] as [$country, $code, $name]) {
            self::assertSame($name, ProvinceStandard::forAddress($country, $code));
            self::assertSame($name, ProvinceStandard::forAddress($country, $name));
        }
    }

    public function test_unknown_values_are_not_guessed_or_cleared(): void
    {
        self::assertSame('B', ProvinceStandard::forAddress('US', 'B'));
        self::assertSame('Boulder', ProvinceStandard::forAddress('US', 'Boulder'));
        self::assertSame('Existing local name', ProvinceStandard::forAddress('ES', 'Existing local name'));
        self::assertSame('', ProvinceStandard::forAddress('ES', ''));
        self::assertNull(ProvinceStandard::forAddress('ES', null));
    }

    public function test_carrier_codes_remain_available(): void
    {
        self::assertSame('CA', ProvinceStandard::code('US', 'California'));
        self::assertSame('ON', ProvinceStandard::code('CA', 'Ontario'));
        self::assertSame('NSW', ProvinceStandard::code('AU', 'New South Wales'));
        self::assertSame('B', ProvinceStandard::code('ES', 'Barcelona'));
        self::assertNull(ProvinceStandard::code('CA', 'Boulder'));
    }
}
