<?php

namespace Tests\Unit\Inventory;

use App\Modules\Inventory\Application\IndependentRestock\Packing;
use PHPUnit\Framework\TestCase;

final class IndependentRestockPackingTest extends TestCase
{
    public function test_rounding_and_carton_totals(): void
    {
        $lines = [];
        foreach ([[200, 12, 'up'], [100, 24, 'up'], [150, 24, 'down']] as $i => [$qty, $pack, $rounding]) {
            $lines[] = ['product_id' => $i + 1, 'units_per_carton' => $pack, 'actual_qty' => Packing::actual($qty, $pack, $rounding)];
        }
        self::assertSame([204, 120, 144], array_column($lines, 'actual_qty'));
        self::assertSame(468, array_sum(array_column($lines, 'actual_qty')));
        self::assertCount(28, Packing::generate($lines));
        self::assertSame([], Packing::mismatches($lines, Packing::generate($lines)));
    }

    public function test_mixed_partial_and_unknown_packing(): void
    {
        $lines = [['product_id' => 1, 'actual_qty' => 13, 'units_per_carton' => 12], ['product_id' => 2, 'actual_qty' => 3, 'units_per_carton' => null]];
        $cartons = Packing::generate($lines);
        self::assertCount(2, $cartons);
        self::assertSame(1, $cartons[1]['lines'][0]['qty']);
        self::assertSame(3, Packing::actual(3, null, 'up'));
        $cartons[1]['lines'][] = ['product_id' => 2, 'qty' => 3];
        self::assertCount(2, $cartons);
        self::assertSame([], Packing::mismatches($lines, $cartons));
        $cartons[1]['lines'][0]['qty'] = 2;
        self::assertSame([1 => 14], Packing::mismatches($lines, $cartons));
    }
}
