<?php

namespace Tests\Feature\Orders;

use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Infrastructure\Models\InventoryReservation;
use App\Modules\Inventory\Infrastructure\Models\InventorySyncBatch;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class OrderItemAmendmentPreflightTest extends TestCase
{
    use RefreshDatabase;

    public function test_woo_combo_split_can_preview_then_save_without_changing_total_or_untouched_identity(): void
    {
        [$order, $combo, $a1, $mf, $untouched] = $this->fixture();
        $actor = $this->actor(['orders.view', 'orders.edit']);
        $items = [
            ['id' => $untouched->id, 'product_id' => $untouched->product_id, 'quantity' => 1, 'unit_price' => '39.60', 'product_summary' => 'ALAN'],
            ['product_id' => $a1->id, 'quantity' => 1, 'unit_price' => '90.00', 'product_summary' => ''],
            ['product_id' => $mf->id, 'quantity' => 1, 'unit_price' => '9.20', 'product_summary' => ''],
        ];
        $preview = $this->actingAs($actor)->postJson("/customers/orders/{$order->id}/items/preview", ['items' => $items])
            ->assertOk()->assertJsonPath('changed', true)->assertJsonPath('can_save_direct', true)
            ->assertJsonPath('fulfillment_only', true)->assertJsonPath('gross_delta', '0.00')
            ->assertJsonPath('no_writes', true)->json();
        $this->assertCount(2, $order->items()->get());

        $this->actingAs($actor)->patch("/customers/orders/{$order->id}", [
            'items' => $items, 'expected_revision' => $preview['expected_revision'],
            'amendment_reason' => '同意将组合 SKU 拆分为两个实物 SKU',
        ])->assertRedirect();
        $this->assertSame(['A1', 'MF414A', 'VG515A'], $order->items()->orderBy('sku')->pluck('sku')->all());
        $this->assertSame(1, $order->items()->where('id', $untouched->id)->count());
        $this->assertSame(77701, $order->items()->where('id', $untouched->id)->value('woocommerce_line_item_id'));
    }

    public function test_logistics_preset_can_preview_and_save_items_but_shipped_items_stay_locked(): void
    {
        [$order, $combo, $a1, $mf, $untouched] = $this->fixture();
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'role']);
        $role = Role::firstOrCreate(['key' => 'role_preset_logistics'], ['label' => 'Logistics']);
        foreach (['orders.view', 'logistics.operate'] as $key) {
            $role->permissions()->syncWithoutDetaching([\App\Models\Permission::firstOrCreate(['key' => $key], ['label' => $key])->id]);
        }
        $actor->roles()->attach($role);
        $items = [
            ['id' => $untouched->id, 'product_id' => $untouched->product_id, 'quantity' => 1, 'unit_price' => '39.60'],
            ['product_id' => $a1->id, 'quantity' => 1, 'unit_price' => '90.00'],
            ['product_id' => $mf->id, 'quantity' => 1, 'unit_price' => '9.20'],
        ];
        $preview = $this->actingAs($actor)->postJson("/customers/orders/{$order->id}/items/preview", ['items' => $items])
            ->assertOk()->assertJsonPath('can_save_direct', true)->json();
        $this->actingAs($actor)->patch("/customers/orders/{$order->id}", [
            'items' => $items, 'expected_revision' => $preview['expected_revision'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['A1', 'MF414A', 'VG515A'], $order->items()->orderBy('sku')->pluck('sku')->all());
        $order->shipment()->create(['shipment_status' => 'shipped', 'shipped_at' => now()]);
        $this->actingAs($actor)->patch("/customers/orders/{$order->id}", ['items' => [
            ['product_id' => $a1->id, 'quantity' => 1, 'unit_price' => '138.80'],
        ]])->assertSessionHasErrors('items');
        $this->assertSame(['A1', 'MF414A', 'VG515A'], $order->items()->orderBy('sku')->pluck('sku')->all());
    }

    public function test_woo_split_with_changed_total_can_save(): void
    {
        [$order, $combo, $a1, $mf] = $this->fixture();
        $actor = $this->actor(['orders.view', 'orders.edit']);
        $items = [
            ['product_id' => $a1->id, 'quantity' => 1, 'unit_price' => '90.00'],
            ['product_id' => $mf->id, 'quantity' => 1, 'unit_price' => '0.00'],
        ];
        $this->actingAs($actor)->postJson("/customers/orders/{$order->id}/items/preview", ['items' => $items])
            ->assertOk()->assertJsonPath('can_save_direct', true)->assertJsonPath('requires_replan', false)
            ->assertJsonPath('gross_delta', '-48.80');
        $this->actingAs($actor)->patch("/customers/orders/{$order->id}", ['items' => $items, 'order_total' => '95.00'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['A1', 'MF414A'], $order->items()->orderBy('sku')->pluck('sku')->all());
        $this->assertSame('95.00', $order->fresh()->order_total);
        $this->assertSame('90.00', $order->items()->where('sku', 'A1')->value('unit_price'));
    }

    public function test_shipped_order_can_change_price_and_total_without_overwriting_fulfillment_or_payment(): void
    {
        [$order, $combo, $a1, $mf, $untouched] = $this->fixture();
        $order->shipment()->create(['shipment_status' => 'shipped', 'shipped_at' => now()]);
        $order->financials()->create([
            'currency' => 'USD', 'provider_order_total' => '138.80', 'refund_amount' => '0.00',
            'revenue_provenance' => 'provider_import', 'completeness_status' => 'INCOMPLETE',
        ]);
        $items = $order->items()->get()->map(fn ($item) => $item->only(['id', 'product_id', 'product_summary', 'quantity', 'unit_price']))->all();
        $items[0]['unit_price'] = '50.00';
        $actor = $this->actor(['orders.view', 'orders.edit']);
        $path = "/customers/orders/{$order->id}";
        $this->actingAs($actor)->postJson($path.'/items/preview', ['items' => $items])
            ->assertOk()->assertJsonPath('can_save_direct', true)->assertJsonPath('fulfillment_changed', false);
        $this->actingAs($actor)->patch($path, ['items' => $items, 'order_total' => '99.00'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('99.00', $order->fresh()->order_total);
        $this->assertSame('50.00', $order->items()->whereKey($items[0]['id'])->sole()->unit_price);
        $this->assertSame('50.00', $order->items()->whereKey($items[0]['id'])->sole()->line_revenue);
        $this->assertSame('shipped', $order->shipment()->sole()->shipment_status);
        $this->assertSame('138.80', $order->financials()->sole()->provider_order_total);
        $this->assertSame('0.00', $order->financials()->sole()->refund_amount);
        $this->assertSame(77701, $order->items()->whereKey($untouched->id)->value('woocommerce_line_item_id'));
        $this->actingAs($actor)->patch($path, ['order_total' => '0.00'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('0.00', $order->fresh()->order_total);
        $this->actingAs($actor)->patch($path, ['order_total' => '-1.00'])->assertSessionHasErrors('order_total');
        $this->actingAs($this->actor(['orders.view']))->patch($path, ['order_total' => '10.00'])->assertForbidden();
        $this->assertSame('0.00', $order->fresh()->order_total);
    }

    public function test_legacy_allocated_order_can_save_without_preview(): void
    {
        [$order, $combo, $a1] = $this->fixture();
        $order->fulfillmentAllocation()->create(['status' => 'submitted', 'decision_source' => 'manual']);
        $actor = $this->actor(['orders.view', 'orders.edit']);
        $items = [['product_id' => $a1->id, 'quantity' => 1, 'unit_price' => '138.80']];
        $this->actingAs($actor)->patch("/customers/orders/{$order->id}", ['items' => $items])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['A1'], $order->items()->pluck('sku')->all());
    }

    public function test_kol_pending_warehouse_replacement_without_stock_or_preview(): void
    {
        $actor = $this->actor(['orders.view', 'orders.edit', 'kol.view']);
        $pink = Product::create(['sku' => 'VA617A-PINK', 'name' => 'Pink', 'product_type' => 'simple']);
        $yellow = Product::create(['sku' => 'VA617A', 'name' => 'Yellow', 'product_type' => 'simple']);
        $warehouse = Warehouse::where('code', 'FACTORY')->firstOrFail();
        $order = Order::create([
            'order_kind' => 'kol_fulfillment', 'source_type' => 'manual', 'order_status' => 'pending_shipment',
            'workflow_status' => 'sending', 'owner_id' => $actor->id,
            'order_date' => now()->toDateString(), 'internal_order_number' => 'TEST-KOL-AMEND',
            'erp_order_id' => 'TEST-KOL-AMEND', 'currency' => 'USD',
        ]);
        $old = $order->items()->create(['product_id' => $pink->id, 'sku' => $pink->sku, 'product_summary' => 'Pink', 'quantity' => 1, 'unit_price' => '0.00', 'line_revenue' => '0.00']);
        $order->shipment()->create(['shipment_status' => 'pending', 'warehouse_id' => $warehouse->id]);
        $order->fulfillmentAllocation()->create(['status' => 'submitted', 'decision_source' => 'manual',
            'plan_snapshot' => ['segments' => [['source_code' => 'FACTORY', 'warehouse_id' => $warehouse->id,
                'items' => [['sku' => $pink->sku, 'order_item_id' => $old->id, 'quantity' => 1]]]]]]);
        InventorySyncBatch::create(['warehouse_id' => $warehouse->id, 'source_type' => 'xlsx',
            'sync_mode' => 'full', 'status' => 'confirmed', 'confirmed_at' => now(), 'stock_count_at' => now()]);
        $stock = WarehouseInventory::create(['warehouse_id' => $warehouse->id, 'product_id' => $pink->id,
            'quantity_on_hand' => 1, 'quantity_reserved' => 0]);
        $reservation = app(InventoryReservationRepository::class)->reserve($order->id, $warehouse->id,
            'test-amendment', null, $actor->id);
        $this->actingAs($actor)->patch("/kol/orders/{$order->id}", ['items' => [
            ['id' => $old->id, 'product_id' => $yellow->id, 'quantity' => 1, 'unit_price' => '96.00'],
        ]])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('VA617A', $order->items()->sole()->sku);
        $this->assertSame('96.00', $order->items()->sole()->unit_price);
        $this->assertSame($warehouse->id, $order->shipment()->sole()->warehouse_id);
        $this->assertSame('sending', $order->fresh()->workflow_status);
        $this->assertSame('VA617A', $order->fulfillmentAllocation()->sole()->plan_snapshot['segments'][0]['items'][0]['sku']);
        $this->assertSame('released', InventoryReservation::findOrFail($reservation['id'])->status);
        $this->assertSame(0, $stock->fresh()->quantity_reserved);
        $this->assertSame(0, InventoryReservation::where('order_id', $order->id)->where('status', 'reserved')->count());
    }

    public function test_shipped_order_does_not_overwrite_history(): void
    {
        [$order, $combo, $a1] = $this->fixture();
        $order->shipment()->create(['shipment_status' => 'shipped', 'shipped_at' => now()]);
        $actor = $this->actor(['orders.view', 'orders.edit']);
        $this->actingAs($actor)->patch("/customers/orders/{$order->id}", ['items' => [
            ['product_id' => $a1->id, 'quantity' => 1, 'unit_price' => '138.80'],
        ]])->assertSessionHasErrors('items');
        $this->assertSame(2, $order->items()->count());
    }

    public function test_read_only_staff_cannot_use_preview_endpoint(): void
    {
        [$order, $combo, $a1] = $this->fixture();
        $actor = $this->actor(['orders.view']);
        $this->actingAs($actor)->postJson("/customers/orders/{$order->id}/items/preview", [
            'items' => [['product_id' => $a1->id, 'quantity' => 1, 'unit_price' => '9.00']],
        ])->assertForbidden();
    }

    public function test_allocation_dialog_reuses_existing_item_patch_with_revision_and_permissions(): void
    {
        [$order, $combo, $a1, $mf, $untouched] = $this->fixture();
        $actor = $this->actor(['orders.view', 'orders.edit']);
        $viewer = $this->actor(['orders.view']);
        $revision = \App\Modules\Orders\Application\OrderItemAmendmentPreflight::revisionForItems($order->items()->get());
        $items = [
            ['id' => $untouched->id, 'product_id' => $untouched->product_id, 'quantity' => 1, 'unit_price' => '39.60', 'product_summary' => 'ALAN'],
            ['product_id' => $a1->id, 'quantity' => 1, 'unit_price' => '99.20', 'product_summary' => ''],
            ['product_id' => $mf->id, 'quantity' => 1, 'unit_price' => '0.00', 'product_summary' => ''],
        ];
        $payload = ['items' => $items, 'expected_revision' => $revision, 'amendment_reason' => '确认分仓前修改实物 SKU'];
        $path = "/customers/orders/{$order->id}";
        $this->actingAs($viewer)->from('/logistics/wait-stock')->patch($path, $payload)->assertForbidden();
        $this->assertCount(2, $order->items()->get());
        $this->actingAs($actor)->from('/logistics/wait-stock')->patch($path, $payload)
            ->assertRedirect('/logistics/wait-stock')->assertSessionHasNoErrors();
        $this->assertSame(['A1', 'MF414A', 'VG515A'], $order->items()->orderBy('sku')->pluck('sku')->all());
        $this->assertSame(77701, $order->items()->whereKey($untouched->id)->value('woocommerce_line_item_id'));
        $this->actingAs($actor)->from('/logistics/wait-stock')->patch($path, $payload)->assertStatus(409);
        $this->assertCount(3, $order->items()->get());
    }

    private function fixture(): array
    {
        $combo = Product::create(['sku' => 'MF414A & A1', 'name' => 'Original Combo', 'product_type' => 'simple', 'woocommerce_product_id' => 71001]);
        $a1 = Product::create(['sku' => 'A1', 'name' => 'A1', 'product_type' => 'simple', 'woocommerce_product_id' => 71002]);
        $mf = Product::create(['sku' => 'MF414A', 'name' => 'MF414A', 'product_type' => 'simple', 'woocommerce_product_id' => 71003]);
        $vg = Product::create(['sku' => 'VG515A', 'name' => 'VG515A', 'product_type' => 'simple', 'woocommerce_product_id' => 71004]);
        $order = Order::create([
            'order_kind' => 'customer', 'source_type' => 'woocommerce', 'order_status' => 'pending_shipment',
            'order_date' => now()->toDateString(), 'internal_order_number' => 'TEST-7870',
            'erp_order_id' => 'TEST-7870', 'external_order_number' => 'TEST-7870', 'currency' => 'USD',
        ]);
        $order->items()->create(['product_id' => $combo->id, 'sku' => $combo->sku, 'product_summary' => 'Original Combo', 'quantity' => 1, 'unit_price' => '99.20', 'line_revenue' => '99.20', 'woocommerce_line_item_id' => 77700]);
        $untouched = $order->items()->create(['product_id' => $vg->id, 'sku' => $vg->sku, 'product_summary' => 'ALAN', 'quantity' => 1, 'unit_price' => '39.60', 'line_revenue' => '39.60', 'woocommerce_line_item_id' => 77701]);

        return [$order, $combo, $a1, $mf, $untouched];
    }

    private function actor(array $permissions): User
    {
        $role = Role::create(['key' => 'preflight-'.uniqid(), 'label' => 'preflight']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
