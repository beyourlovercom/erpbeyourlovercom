<?php

namespace Tests\Feature\Logistics;

use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventorySnapshot;
use App\Modules\Logistics\Application\FulfillmentAllocationSubmissionService;
use App\Modules\Logistics\Infrastructure\Models\WarehouseGiftSkuMapping;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderItem;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class FulfillmentAllocationV11GiftZoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_wait_stock_exposes_shipping_address_physical_zone_and_gift_options(): void
    {
        [$user, $order, $giftItem, , $mapping] = $this->giftScenario(8);

        $this->actingAs($user)->get('/logistics/wait-stock')->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->component('Logistics/FulfillmentAllocation')
                ->where('orders.data.0.id', $order->id)
                ->where('orders.data.0.postal_code', '90001')
                ->where('orders.data.0.province_state', 'California')
                ->where('orders.data.0.address_line_1', '123 West Test Ave')
                ->where('orders.data.0.us_fulfillment_zone.zone', 'west')
                ->where('orders.data.0.us_fulfillment_zone.zone_label', '美西区')
                ->where('orders.data.0.us_fulfillment_zone.warehouse_priority.0', 'US-SM')
                ->where('orders.data.0.us_fulfillment_zone.warehouse_priority.1', 'US-LA')
                ->has('warehouses', 8) // Tingon partner warehouse is a manual-only allocation option
                ->where('warehouses.2.code', 'US-SM')
                ->where('warehouses.2.name', '美国3世迈仓')
                ->where('orders.data.0.carrier_routes.US-SM.carrier', 'USPS')
                ->where('orders.data.0.carrier_routes.US-SM.automatic', true)
                ->where('orders.data.0.items.0.id', $giftItem->id)
                ->where('orders.data.0.items.0.is_gift', true)
                ->where('orders.data.0.items.0.gift_options_by_warehouse.US-SM.0.mapping_id', $mapping->id)
                ->where('orders.data.0.items.0.gift_options_by_warehouse.US-SM.0.can_fulfill', true)
        );
    }

    public function test_legacy_us_sj_submission_is_normalized_to_us_sm(): void
    {
        [$user, $order, $giftItem, , $mapping] = $this->giftScenario(8);

        $allocation = app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $giftItem->id, 'source_code' => 'US-SJ', 'gift_mapping_id' => $mapping->id],
        ], 'legacy stale browser payload', $user);

        self::assertSame('US-SM', $allocation->manual_assignments[0]['source_code']);
        self::assertSame('US-SM', $order->fresh()->shipment?->warehouse?->code);
    }

    public function test_gift_requires_actual_fulfillment_sku_selection(): void
    {
        [$user, $order, $giftItem] = $this->giftScenario(8);

        $this->expectGiftError('gift 必须选择实际履约礼品 SKU', function () use ($user, $order, $giftItem): void {
            app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
                ['order_item_id' => $giftItem->id, 'source_code' => 'US-SM'],
            ], null, $user);
        });
    }

    public function test_blocked_oms_snapshot_allows_manual_gift_but_keeps_strict_resolver_gate(): void
    {
        [$user, $order, $giftItem, , $mapping] = $this->giftScenario(8);
        $sm = Warehouse::query()->where('code', 'US-SM')->firstOrFail();
        WarehouseInventory::query()->where('warehouse_id', $sm->id)->update(['provider_available_quantity' => null, 'provider_stock_synced_at' => null]);
        XlwmsInventorySnapshot::query()->create([
            'warehouse_id' => $sm->id, 'wh_code' => 'OMS-US-SM',
            'checksum' => hash('sha256', uniqid('blocked-', true)),
            'status' => 'blocked', 'fetched_at' => now(), 'summary' => ['v2' => true],
        ]);

        $this->expectGiftError('供应商库存尚未核实；可人工选择有效礼品 SKU', function () use ($giftItem, $mapping): void {
            app(\App\Modules\Logistics\Application\GiftSkuResolutionService::class)->resolve($giftItem, 'US-SM', $mapping->id);
        });
        $allocation = app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $giftItem->id, 'source_code' => 'US-SM', 'gift_mapping_id' => $mapping->id],
        ], 'Vita manual gift stock exception', $user);
        $audit = $allocation->plan_snapshot['gift_stock_exception_acknowledgement'];
        self::assertTrue($audit['acknowledged']);
        self::assertSame($user->id, $audit['actor_id']);
        self::assertSame('provider_stock_unknown', $audit['items'][0]['reason']);
        self::assertSame('US-SM', $order->fresh()->shipment?->warehouse?->code);
    }

    public function test_oms_unverified_gift_sku_is_manually_selectable_but_not_auto_eligible(): void
    {
        [$user, $order, $giftItem, , $mapping] = $this->giftScenario(8);
        $sm = Warehouse::query()->where('code', 'US-SM')->firstOrFail();
        WarehouseInventory::query()->where('warehouse_id', $sm->id)->update(['provider_available_quantity' => null, 'provider_stock_synced_at' => null]);
        XlwmsInventorySnapshot::query()->create([
            'warehouse_id' => $sm->id, 'wh_code' => 'OMS-US-SM',
            'checksum' => hash('sha256', uniqid('unverified-', true)),
            'status' => 'applied', 'fetched_at' => now(), 'applied_at' => now(),
            'summary' => ['v2' => true],
        ]);
        $options = app(\App\Modules\Logistics\Application\GiftSkuResolutionService::class)->options('gift', 1);
        self::assertFalse($options['US-SM'][0]['can_fulfill']);
        self::assertSame('provider_stock_unknown', $options['US-SM'][0]['stock_gate_reason']);

        $allocation = app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $giftItem->id, 'source_code' => 'US-SM', 'gift_mapping_id' => $mapping->id],
        ], 'OMS identity not yet synced', $user);
        self::assertSame('provider_stock_unknown',
            $allocation->plan_snapshot['gift_stock_exception_acknowledgement']['items'][0]['reason']);
    }

    public function test_gift_rejects_mapping_from_another_warehouse(): void
    {
        [$user, $order, $giftItem, $actualGift] = $this->giftScenario(8);
        $morePlus = $this->warehouse('US-LA', '美西 MorePlus');
        WarehouseInventory::query()->create([
            'warehouse_id' => $morePlus->id, 'product_id' => $actualGift->id,
            'quantity_on_hand' => 10, 'quantity_reserved' => 0,
        ]);
        $wrong = WarehouseGiftSkuMapping::query()->create([
            'warehouse_id' => $morePlus->id, 'source_sku' => 'gift',
            'fulfillment_product_id' => $actualGift->id, 'priority' => 1, 'is_active' => true,
        ]);

        $this->expectGiftError('所选礼品 SKU 不属于当前发货仓', function () use ($user, $order, $giftItem, $wrong): void {
            app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
                ['order_item_id' => $giftItem->id, 'source_code' => 'US-SM', 'gift_mapping_id' => $wrong->id],
            ], null, $user);
        });
    }

    public function test_order_007_1119_c42587_manual_by489a_gift_allows_zero_stock_without_inventory_fabrication(): void
    {
        [$user, $order, $giftItem, $actualGift, $mapping] = $this->giftScenario(0);
        $order->update(['erp_order_id' => '007-1119-c42587']);
        $actualGift->update(['sku' => 'BY489A', 'name' => 'BEYOURLOVER LUBRICANT 35ML']);

        $this->expectGiftError('所选实际礼品 SKU 在该仓库存不足或库存未知', function () use ($giftItem, $mapping): void {
            app(\App\Modules\Logistics\Application\GiftSkuResolutionService::class)->resolve($giftItem, 'US-SM', $mapping->id);
        });
        $allocation = app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $giftItem->id, 'source_code' => 'US-SM', 'gift_mapping_id' => $mapping->id],
        ], 'BY489A arrives within three days', $user);

        self::assertSame('BY489A', $giftItem->fresh()->resolved_fulfillment_sku);
        self::assertSame('BY489A', $allocation->plan_snapshot['segments'][0]['items'][0]['resolved_fulfillment_sku']);
        $audit = $allocation->plan_snapshot['gift_stock_exception_acknowledgement'];
        self::assertTrue($audit['acknowledged']);
        self::assertSame($user->id, $audit['actor_id']);
        self::assertSame('US-SM', $audit['items'][0]['warehouse_code']);
        self::assertSame('BY489A', $audit['items'][0]['resolved_fulfillment_sku']);
        self::assertSame(1, $audit['items'][0]['required_quantity']);
        self::assertSame(0, WarehouseInventory::query()->where('product_id', $actualGift->id)->value('quantity_on_hand'));
    }

    public function test_unknown_gift_inventory_allows_manual_preflight_and_audited_allocation(): void
    {
        [$user, $order, $giftItem, $actualGift, $mapping] = $this->giftScenario(0);
        WarehouseInventory::query()->where('product_id', $actualGift->id)->delete();
        $options = app(\App\Modules\Logistics\Application\GiftSkuResolutionService::class)->options('gift', 1);
        self::assertFalse($options['US-SM'][0]['can_fulfill']);

        $assignment = ['order_item_id' => $giftItem->id, 'source_code' => 'US-SM', 'gift_mapping_id' => $mapping->id];
        $this->actingAs($user)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/preflight', [
            'assignments' => [$assignment],
        ])->assertOk()->assertJsonPath('can_submit', true);

        $allocation = app(FulfillmentAllocationSubmissionService::class)->submitManual(
            $order, [$assignment], 'manual gift stock unknown', $user
        );
        $exception = $allocation->plan_snapshot['gift_stock_exception_acknowledgement']['items'][0];
        self::assertSame('provider_stock_unknown', $exception['reason']);
        self::assertNull($exception['available_quantity']);
        self::assertFalse(WarehouseInventory::query()->where('product_id', $actualGift->id)
            ->where('warehouse_id', $mapping->warehouse_id)->exists());
    }

    public function test_split_derived_order_uses_resolved_gift_sku_while_parent_keeps_source_fact(): void
    {
        [$user, $order, $giftItem, $actualGift, $mapping] = $this->giftScenario(8, true);
        $regular = $order->items()->where('sku', 'MF414A')->firstOrFail();

        app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $giftItem->id, 'source_code' => 'US-SM', 'gift_mapping_id' => $mapping->id],
            ['order_item_id' => $regular->id, 'source_code' => 'FACTORY'],
        ], 'gift resolved by Vita', $user, true);

        $parentGift = $giftItem->fresh();
        self::assertSame('gift', $parentGift->sku);
        self::assertSame('gift', $parentGift->source_sku);
        self::assertSame($actualGift->sku, $parentGift->resolved_fulfillment_sku);

        $children = $order->fresh()->fulfillmentChildren()->with(['items', 'shipment.warehouse'])->get();
        self::assertCount(2, $children);
        $giftChild = $children->first(fn (Order $child): bool => $child->shipment?->warehouse?->code === 'US-SM');
        self::assertNotNull($giftChild);
        $childGift = $giftChild->items->firstOrFail();
        self::assertSame($actualGift->id, $childGift->product_id);
        self::assertSame($actualGift->sku, $childGift->sku);
        self::assertSame('gift', $childGift->source_sku);
        self::assertSame($actualGift->sku, $childGift->resolved_fulfillment_sku);
        self::assertSame('USPS', $giftChild->shipment?->carrier);
        self::assertSame('automatic', $giftChild->shipment?->carrier_selection_source);
        $factoryChild = $children->first(fn (Order $child): bool => $child->shipment?->warehouse?->code === 'FACTORY');
        self::assertNotNull($factoryChild);
        self::assertNull($factoryChild->shipment?->carrier);
        self::assertNull($factoryChild->shipment?->service);
        self::assertNull($factoryChild->shipment?->carrier_selection_source);
    }

    public function test_recovery_repairs_woo_rebuilt_pending_gift_without_changing_source_or_shipment(): void
    {
        [$user, $order, $giftItem, $realGift, $mapping] = $this->giftScenario(8);
        app(FulfillmentAllocationSubmissionService::class)->submitManual(
            $order, [['order_item_id' => $giftItem->id,
                'source_code' => 'US-SM', 'gift_mapping_id' => $mapping->id]],
            'Vita selected actual gift', $user
        );
        $originalId = $giftItem->id;
        $giftItem->delete();
        $replacement = $order->items()->create([
            'product_id' => $giftItem->source_product_id ?: $giftItem->product_id,
            'sku' => 'gift', 'product_summary' => 'Random Gift',
            'quantity' => 1, 'unit_price' => '0.00', 'line_revenue' => '0.00',
        ]);
        self::assertNotSame($originalId, $replacement->id);
        $this->artisan('erp:repair-allocated-gift-skus', ['--order' => [$order->id]])->assertSuccessful();
        self::assertSame('gift', $replacement->fresh()->sku);
        $this->artisan('erp:repair-allocated-gift-skus', [
            '--order' => [$order->id], '--apply' => true,
        ])->assertSuccessful();
        $actual = $replacement->fresh();
        self::assertSame($realGift->sku, $actual->sku);
        self::assertSame($realGift->id, $actual->product_id);
        self::assertSame('gift', $actual->source_sku);
        self::assertSame($giftItem->product_id, $actual->source_product_id);
        $allocation = $order->fresh('fulfillmentAllocation')->fulfillmentAllocation;
        self::assertSame($replacement->id, $allocation->plan_snapshot['segments'][0]['items'][0]['order_item_id']);
        self::assertSame($replacement->id, $allocation->manual_assignments[0]['order_item_id']);
        self::assertSame('pending', $order->fresh('shipment')->shipment->shipment_status);
        $this->assertDatabaseHas('audit_records', ['action' => 'order_item.selected_gift_sku_restored']);
    }

    /** @return array{User,Order,OrderItem,Product,WarehouseGiftSkuMapping} */
    public function test_ny_and_ca_manual_gift_and_regular_allocation_without_stock_proof_remains_advisory_but_mapping_is_required(): void
    {
        config()->set('xlwms.us_ny_inventory_physical_apply_enabled', true);
        config()->set('wlwy.ca_inventory_apply_enabled', true);
        config()->set('warehouse_final_sku.require_verified_mapping', true);
        foreach (['US-NY', 'CA'] as $code) {
            [$user, $order, $gift, $product, $mapping] = $this->giftScenario(8);
            $warehouse = Warehouse::query()->where('code', $code)->firstOrFail();
            $order->address()->update(['country' => $code === 'CA' ? 'CA' : 'US']);
            $mapping->update(['warehouse_id' => $warehouse->id]);
            $stock = WarehouseInventory::query()->create([
                'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
                'quantity_on_hand' => 8, 'quantity_reserved' => 0,
                'provider_available_quantity' => 8, 'provider_stock_synced_at' => null,
                'provider_stock_state' => 'identity_invalidated',
            ]);
            $regular = Product::query()->create(['sku' => 'REG-'.uniqid(), 'name' => 'Regular', 'is_active' => false]);
            $item = $order->items()->create(['product_id' => $regular->id, 'sku' => $regular->sku,
                'product_summary' => 'Regular', 'quantity' => 1, 'unit_price' => '1.00', 'line_revenue' => '1.00']);
            $this->actingAs($user)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual', [
                'assignments' => [
                    ['order_item_id' => $gift->id, 'source_code' => $code, 'gift_mapping_id' => $mapping->id],
                    ['order_item_id' => $item->id, 'source_code' => $code],
                ],
            ])->assertOk()->assertJsonPath('status', 'submitted');
            self::assertSame($code, $order->fresh()->shipment->warehouse->code);
            self::assertSame($product->id, $gift->fresh()->product_id);
            self::assertNull($gift->fresh()->final_sku);
            self::assertNull($item->fresh()->final_sku);
            self::assertCount(2, $order->fulfillmentAllocation()->firstOrFail()->plan_snapshot['sku_mapping_warnings']);
            self::assertNotEmpty(app(\App\Modules\Logistics\Application\WarehouseFinalSkuResolver::class)->blockers($order->fresh()));
            self::assertSame(8, $stock->fresh()->quantity_on_hand);
            self::assertSame(0, $stock->fresh()->quantity_reserved);
            self::assertNull($stock->fresh()->provider_stock_synced_at);
            self::assertNull(app(\App\Modules\Inventory\Application\Contracts\InventoryReservationRepository::class)->activeForOrder($order->id));
            self::assertEmpty(app(\App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation::class)->dispatchBlockers($order->fresh(), $code));
            self::assertNotEmpty(app(\App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation::class)->dispatchBlockerDetails($order->fresh(), $code));
            $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $order->id, 'status' => 'reserved']);
        }
    }

    private function giftScenario(int $giftStock, bool $withRegular = false): array
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $factory = $this->warehouse('FACTORY', '中国工厂');
        $sm = $this->warehouse('US-SM', '美国3世迈仓');
        $this->warehouse('US-NY', '美东纽约仓');

        $order = Order::query()->create([
            'internal_order_number' => 'GIFT-'.uniqid(), 'erp_order_id' => '007-0914-'.random_int(10000, 99999),
            'source_type' => 'manual', 'order_kind' => 'customer', 'external_order_number' => 'EXT-'.uniqid(),
            'order_date' => '2026-11-04', 'order_status' => 'pending_shipment', 'currency' => 'USD',
        ]);
        $order->address()->create([
            'recipient_name' => 'George Gil-Machuca', 'phone' => '10000000000', 'country' => 'US',
            'province_state' => 'CA', 'city' => 'Los Angeles', 'address_line_1' => '123 West Test Ave',
            'address_line_2' => 'Apt 2', 'postal_code' => '90001',
        ]);
        $giftSource = Product::query()->create([
            'sku' => 'gift-source-'.uniqid(), 'name' => 'Website Gift Placeholder',
            'product_type' => 'simple', 'source_type' => 'manual', 'is_active' => true,
        ]);
        $giftItem = $order->items()->create([
            'product_id' => $giftSource->id, 'product_summary' => 'Gift', 'sku' => 'gift',
            'quantity' => 1, 'unit_price' => '0.00', 'line_revenue' => '0.00',
        ]);
        if ($withRegular) {
            $regular = Product::query()->create([
                'sku' => 'MF414A', 'name' => 'MF414A', 'product_type' => 'simple', 'source_type' => 'manual', 'is_active' => true,
            ]);
            $order->items()->create([
                'product_id' => $regular->id, 'product_summary' => 'MF414A', 'sku' => 'MF414A',
                'quantity' => 1, 'unit_price' => '19.99', 'line_revenue' => '19.99',
            ]);
        }
        $actualGift = Product::query()->create([
            'sku' => 'GIFT-SM-01-'.uniqid(), 'name' => '世迈实际礼品',
            'product_type' => 'simple', 'source_type' => 'manual', 'is_active' => true,
        ]);
        WarehouseInventory::query()->create([
            'warehouse_id' => $sm->id, 'product_id' => $actualGift->id,
            'quantity_on_hand' => $giftStock, 'quantity_reserved' => 0,
            'provider_available_quantity' => $giftStock, 'provider_stock_synced_at' => now(),
        ]);
        $mapping = WarehouseGiftSkuMapping::query()->create([
            'warehouse_id' => $sm->id, 'source_sku' => 'gift', 'fulfillment_product_id' => $actualGift->id,
            'priority' => 1, 'is_active' => true, 'note' => 'V1.1 test mapping',
        ]);
        unset($factory);

        return [$user, $order->fresh(['items', 'address']), $giftItem->fresh(), $actualGift, $mapping];
    }

    private function warehouse(string $code, string $name): Warehouse
    {
        return Warehouse::query()->firstOrCreate(['code' => $code], [
            'slug' => strtolower(str_replace('_', '-', $code)).'-'.uniqid(),
            'name' => $name, 'country_code' => $code === 'FACTORY' ? 'CN' : 'US',
            'is_active' => true, 'priority' => 10,
        ]);
    }

    private function expectGiftError(string $message, callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected gift resolution to be rejected.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
            self::assertSame($message, $exception->getMessage());
        }
    }

    private function userWith(array $permissions): User
    {
        $role = Role::query()->create(['key' => 'gift-zone-'.uniqid(), 'label' => 'Gift Zone Test']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
