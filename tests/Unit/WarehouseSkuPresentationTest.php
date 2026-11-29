<?php

namespace Tests\Unit;

use App\Modules\Logistics\Application\WarehouseSkuPresentation;
use App\Modules\Orders\Infrastructure\Models\OrderItem;
use PHPUnit\Framework\TestCase;

final class WarehouseSkuPresentationTest extends TestCase
{
    public function test_display_label_uses_inventory_name_verbatim_or_raw_sku(): void
    {
        $item = new OrderItem(['sku' => '617', 'product_summary' => 'Historical title']);
        $product = new \App\Modules\Products\Infrastructure\Models\Product(['sku' => '617', 'name' => 'Clock', 'material_full_name' => '闹钟']);
        foreach (['闹钟', '617-闹钟', '617闹钟', '617-617：闹钟', '6170闹钟', '617'] as $name) {
            $product->material_full_name = $name;
            self::assertSame($name, WarehouseSkuPresentation::label($item, $product));
        }
        foreach ([null, '', '  '] as $empty) {
            $product->material_full_name = $empty;
            self::assertSame('617', WarehouseSkuPresentation::label($item, $product));
        }
        self::assertSame('617', WarehouseSkuPresentation::label($item));
        $item->final_sku = '617-NY';
        $product->material_full_name = '617-闹钟';
        self::assertSame('617-闹钟', WarehouseSkuPresentation::label($item, $product));
        $product->material_full_name = null;
        self::assertSame('617-NY', WarehouseSkuPresentation::label($item, $product));
        self::assertSame('617', $item->sku);
        self::assertSame('实际礼品SKU未登记', WarehouseSkuPresentation::label(new OrderItem(['sku'=>'gift']), $product));
    }

    public function test_real_warehouse_sku_is_displayed_not_source_placeholder(): void
    {
        $actual = new OrderItem(['sku' => 'VX610A', 'source_sku' => 'gift',
            'resolved_fulfillment_sku' => 'VX610A']);
        self::assertSame('VX610A', WarehouseSkuPresentation::sku($actual));
        self::assertTrue(WarehouseSkuPresentation::verified($actual));
    }

    public function test_unproven_historical_gift_is_flagged_not_falsely_relabelled(): void
    {
        $legacy = new OrderItem(['sku' => 'gift']);
        self::assertSame('实际礼品SKU未登记', WarehouseSkuPresentation::sku($legacy));
        self::assertFalse(WarehouseSkuPresentation::verified($legacy));
    }

    public function test_mismatch_cannot_be_claimed_as_verified(): void
    {
        $mismatch = new OrderItem(['sku' => 'gift',
            'resolved_fulfillment_sku' => 'VX610A']);
        self::assertSame('实际礼品SKU未登记', WarehouseSkuPresentation::sku($mismatch));
        self::assertFalse(WarehouseSkuPresentation::verified($mismatch));
    }
}
