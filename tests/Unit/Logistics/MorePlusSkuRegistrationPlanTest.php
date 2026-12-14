<?php

namespace Tests\Unit\Logistics;

use App\Modules\Logistics\Application\ShipOut\MorePlusSkuRegistrationPlan as Plan;
use PHPUnit\Framework\TestCase;

final class MorePlusSkuRegistrationPlanTest extends TestCase
{
    private function defaults(): array
    {
        return Plan::defaults((object) ['sku' => 'FIXTURE-SKU', 'name' => 'Fixture Product', 'shipping_weight_kg' => '0.673', 'length_cm' => '25', 'width_cm' => '18', 'height_cm' => '10', 'has_battery' => 1], '1265864414750314497');
    }

    public function test_only_missing_fields_are_required_and_erp_values_are_retained(): void
    {
        $d = $this->defaults();
        self::assertSame(['type', 'shippingType', 'batteryType'], Plan::missing($d));
        $p = Plan::payload($d, ['type' => 1, 'shippingType' => 2, 'batteryType' => '3']);
        self::assertSame('FIXTURE-SKU', $p['omsSku']);
        self::assertSame(0, $p['weight1']);
        self::assertSame(673, $p['weight2']);
        self::assertSame(25.0, $p['length']);
        self::assertSame(['1265864414750314497'], $p['warehouseIds']);
        self::assertArrayNotHasKey('skuId', $p);
    }

    public function test_erp_master_cannot_be_overwritten(): void
    {
        $this->expectExceptionMessage('MP_SKU_PROFILE_OVERRIDE');
        Plan::payload($this->defaults(), ['omsSku' => 'OTHER', 'type' => 1, 'shippingType' => 2, 'batteryType' => '3']);
    }

    public function test_missing_battery_type_is_blocked(): void
    {
        $this->expectExceptionMessage('MP_SKU_BATTERY_TYPE_REQUIRED');
        Plan::payload($this->defaults(), ['type' => 1, 'shippingType' => 2]);
    }

    public function test_missing_weight_is_not_assumed(): void
    {
        $d = Plan::defaults((object) ['sku' => 'FIXTURE-SKU', 'name' => 'Fixture', 'shipping_weight_kg' => null, 'weight_kg' => 1.2, 'has_battery' => null], '1265864414750314497');
        self::assertContains('weight1', Plan::missing($d));
        self::assertContains('batteryFlag', Plan::missing($d));
        self::assertContains('length', Plan::missing($d));
    }

    public function test_battery_flag_and_type_can_be_supplied_together_when_both_missing(): void
    {
        $d = $this->defaults();
        $d['batteryFlag'] = null;
        $p = Plan::payload($d, ['type' => 1, 'shippingType' => 2, 'batteryFlag' => true, 'batteryType' => '3']);
        self::assertTrue($p['batteryFlag']);
        self::assertSame('3', $p['batteryType']);
    }
}
