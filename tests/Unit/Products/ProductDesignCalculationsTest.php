<?php

namespace Tests\Unit\Products;

use App\Modules\Products\Application\ProductDesignCalculations as Design;
use PHPUnit\Framework\TestCase;

final class ProductDesignCalculationsTest extends TestCase
{
    public function test_sf036c_design_values_are_calculated_without_actual_carton_values(): void
    {
        self::assertSame(33.8, Design::millimetresToCentimetres(338));
        self::assertSame(6, Design::unitsPerCarton(1, 2, 3));
        self::assertSame(14.0, Design::estimatedGrossKg(12, 2));
        self::assertEqualsWithDelta(0.056296188, Design::cubicMetres(35.1, 40.4, 39.7), 0.000000001);
        self::assertNotEqualsWithDelta(0.056296188, Design::cubicMetres(40.4, 31.5, 39.7), 0.000000001);
    }

    public function test_unknown_is_not_treated_as_zero(): void
    {
        self::assertNull(Design::unitsPerCarton(1, null, 3));
        self::assertNull(Design::estimatedGrossKg(null, 2));
        self::assertNull(Design::cubicMetres(null, 40, 30));
        self::assertSame(0.0, Design::estimatedGrossKg(0, 0));
    }

    public function test_invalid_layout_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Design::unitsPerCarton(1, 0, 3);
    }
}
