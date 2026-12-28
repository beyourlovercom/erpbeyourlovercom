<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\InventoryReservationService;
use App\Modules\Inventory\Infrastructure\Models\InventorySyncBatch;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventorySnapshot;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class InventoryReservationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reserve_aggregates_order_lines_and_replay_is_idempotent(): void
    {
        $user = $this->userWith(['inventory.operate']);
        [$order, $warehouse, $product] = $this->scenario(10, [1, 2]);
        $expires = now()->addHour();

        $first = app(InventoryReservationService::class)->reserve($order->id, $warehouse->id, 'res-001', $expires, $user);
        $second = app(InventoryReservationService::class)->reserve($order->id, $warehouse->id, 'res-001', $expires, $user);

        $this->assertSame('reserved', $first['status']);
        $this->assertFalse($first['idempotent']);
        $this->assertTrue($second['idempotent']);
        $this->assertSame(3, $first['items'][0]['quantity']);
        $this->assertSame(3, WarehouseInventory::query()->where('product_id', $product->id)->value('quantity_reserved'));
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseCount('inventory_reservation_items', 1);
        $this->assertSame(1, $this->auditCount('inventory.reservation.reserved'));
    }

    public function test_same_order_same_payload_reuses_active_reservation_across_retry_keys(): void
    {
        $user = $this->userWith(['inventory.operate']);
        [$order, $warehouse] = $this->scenario(10, [2]);
        $service = app(InventoryReservationService::class);
        $first = $service->reserve($order->id, $warehouse->id, 'res-active-1', null, $user);
        $second = $service->reserve($order->id, $warehouse->id, 'res-active-2', null, $user);

        $this->assertSame($first['id'], $second['id']);
        $this->assertTrue($second['idempotent']);
        $this->assertDatabaseCount('inventory_reservations', 1);
    }

    public function test_same_key_with_changed_payload_conflicts(): void
    {
        $user = $this->userWith(['inventory.operate']);
        [$order, $warehouse] = $this->scenario(10, [2]);
        $service = app(InventoryReservationService::class);
        $service->reserve($order->id, $warehouse->id, 'res-payload', null, $user);
        $order->items()->firstOrFail()->update(['quantity' => 3]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('different payload');
        $service->reserve($order->id, $warehouse->id, 'res-payload', null, $user);
    }

    public function test_reservation_requires_confirmed_full_inventory_authority(): void
    {
        $user = $this->userWith(['inventory.operate']);
        [$order, $warehouse] = $this->scenario(10, [2], false);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('confirmed full inventory authority');
        app(InventoryReservationService::class)->reserve($order->id, $warehouse->id, 'res-no-authority', null, $user);
    }

    public function test_insufficient_multi_product_stock_rolls_back_entire_reservation(): void
    {
        $user = $this->userWith(['inventory.operate']);
        $warehouse = $this->authoritativeWarehouse();
        $p1 = $this->product('RES-A');
        $p2 = $this->product('RES-B');
        $order = $this->order([[$p1, 2], [$p2, 5]]);
        WarehouseInventory::create(['warehouse_id' => $warehouse->id, 'product_id' => $p1->id, 'quantity_on_hand' => 10, 'quantity_reserved' => 0]);
        WarehouseInventory::create(['warehouse_id' => $warehouse->id, 'product_id' => $p2->id, 'quantity_on_hand' => 4, 'quantity_reserved' => 0]);

        try {
            app(InventoryReservationService::class)->reserve($order->id, $warehouse->id, 'res-insufficient', null, $user);
            $this->fail('Expected insufficient inventory exception.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Insufficient available inventory', $e->getMessage());
        }

        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertSame(0, WarehouseInventory::query()->sum('quantity_reserved'));
    }

    public function test_release_restores_reserved_quantity_and_is_idempotent(): void
    {
        $user = $this->userWith(['inventory.operate']);
        [$order, $warehouse, $product] = $this->scenario(10, [4]);
        $service = app(InventoryReservationService::class);
        $reserved = $service->reserve($order->id, $warehouse->id, 'res-release', null, $user);
        $released = $service->release($reserved['id'], $user, 'order_changed');
        $replay = $service->release($reserved['id'], $user, 'order_changed');

        $this->assertSame('released', $released['status']);
        $this->assertFalse($released['idempotent']);
        $this->assertTrue($replay['idempotent']);
        $this->assertSame(0, WarehouseInventory::query()->where('product_id', $product->id)->value('quantity_reserved'));
        $this->assertSame(1, $this->auditCount('inventory.reservation.released'));
    }

    public function test_commit_consumes_on_hand_and_reserved_once(): void
    {
        $user = $this->userWith(['inventory.operate']);
        [$order, $warehouse, $product] = $this->scenario(10, [4]);
        $service = app(InventoryReservationService::class);
        $reserved = $service->reserve($order->id, $warehouse->id, 'res-commit', now()->addHour(), $user);
        $committed = $service->commit($reserved['id'], $user);
        $replay = $service->commit($reserved['id'], $user);
        $inventory = WarehouseInventory::query()->where('product_id', $product->id)->firstOrFail();

        $this->assertSame('committed', $committed['status']);
        $this->assertTrue($replay['idempotent']);
        $this->assertSame(6, $inventory->quantity_on_hand);
        $this->assertSame(0, $inventory->quantity_reserved);
        $this->assertSame(1, $this->auditCount('inventory.reservation.committed'));
        $this->assertDatabaseHas('inventory_adjustments', ['warehouse_inventory_id' => $inventory->id, 'reason' => 'reservation_committed', 'quantity_before' => 10, 'quantity_after' => 6, 'reserved_before' => 4, 'reserved_after' => 0]);
    }

    public function test_expire_only_when_due_and_restores_reserved_quantity(): void
    {
        Carbon::setTestNow('2026-09-05 12:00:00');
        $user = $this->userWith(['inventory.operate']);
        [$order, $warehouse, $product] = $this->scenario(10, [2]);
        $service = app(InventoryReservationService::class);
        $reserved = $service->reserve($order->id, $warehouse->id, 'res-expire', now()->addMinutes(30), $user);

        try {
            $service->expire($reserved['id'], $user);
            $this->fail('Expected not-due exception.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('not due', $e->getMessage());
        }

        Carbon::setTestNow('2026-09-05 12:31:00');
        $expired = $service->expire($reserved['id'], $user);
        $replay = $service->expire($reserved['id'], $user);
        $this->assertSame('expired', $expired['status']);
        $this->assertTrue($replay['idempotent']);
        $this->assertSame(0, WarehouseInventory::query()->where('product_id', $product->id)->value('quantity_reserved'));
        $this->assertSame(1, $this->auditCount('inventory.reservation.expired'));
        Carbon::setTestNow();
    }

    public function test_unresolved_order_item_fails_closed_before_inventory_mutation(): void
    {
        $user = $this->userWith(['inventory.operate']);
        $warehouse = $this->authoritativeWarehouse();
        $order = Order::create(['internal_order_number' => 'RES-UNRESOLVED', 'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => now()->toDateString(), 'order_status' => 'pending_shipment']);
        $order->items()->create(['product_id' => null, 'sku' => 'OLD', 'product_summary' => 'Historical', 'quantity' => 1, 'unit_price' => '1.00', 'line_revenue' => '1.00']);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('canonical product identity');
        app(InventoryReservationService::class)->reserve($order->id, $warehouse->id, 'res-unresolved', null, $user);
    }

    public function test_logistics_operator_can_reserve_for_assisted_fulfillment(): void
    {
        $user = $this->userWith(['logistics.operate']);
        [$order, $warehouse, $product] = $this->scenario(10, [2]);
        $result = app(InventoryReservationService::class)->reserve($order->id, $warehouse->id, 'res-logistics', null, $user);

        $this->assertSame('reserved', $result['status']);
        $this->assertSame(2, WarehouseInventory::query()->where('product_id', $product->id)->value('quantity_reserved'));
    }

    public function test_inventory_operate_permission_is_required(): void
    {
        $user = $this->userWith(['inventory.view']);
        [$order, $warehouse] = $this->scenario(10, [1]);
        $this->expectException(AuthorizationException::class);
        app(InventoryReservationService::class)->reserve($order->id, $warehouse->id, 'res-forbidden', null, $user);
    }

    public function test_moreplus_reservation_and_commit_never_decrement_provider_mirror(): void
    {
        $user = $this->userWith(['inventory.operate']);
        $warehouse = Warehouse::query()->where('slug', 'us-la')->firstOrFail();
        $product = $this->product('RES-MP-PROVIDER');
        $order = $this->order([[$product, 2]]);
        $row = WarehouseInventory::create([
            'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
            'quantity_on_hand' => 7, 'quantity_reserved' => 0,
            'provider_available_quantity' => 6, 'provider_stock_synced_at' => now(),
        ]);
        $service = app(InventoryReservationService::class);
        $reservation = $service->reserve($order->id, $warehouse->id, 'res-moreplus-ledger', null, $user);
        $this->assertSame(2, $row->fresh()->quantity_reserved);
        $this->assertSame(6, $row->fresh()->provider_available_quantity);
        $this->assertSame(4, $row->fresh()->quantity_available);
        $service->commit($reservation['id'], $user);
        $this->assertSame(7, $row->fresh()->quantity_on_hand);
        $this->assertSame(6, $row->fresh()->provider_available_quantity);
        $this->assertSame(4, $row->fresh()->quantity_available);
        $this->assertSame(0, $row->fresh()->quantity_reserved);
    }

    public function test_moreplus_requires_real_signed_provider_stock_mirror_not_old_excel(): void
    {
        $user = $this->userWith(['inventory.operate']);
        $warehouse = Warehouse::query()->where('slug', 'us-la')->firstOrFail();
        $this->confirmFull($warehouse);
        $product = $this->product('RES-MP-NO-SYNC');
        $order = $this->order([[$product, 1]]);
        WarehouseInventory::create([
            'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
            'quantity_on_hand' => 70, 'quantity_reserved' => 0,
        ]);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('authoritative provider inventory sync');
        app(InventoryReservationService::class)->reserve($order->id, $warehouse->id, 'res-mp-denied', null, $user);
    }

    public function test_sku_isolation_allows_single_manual_sku_reservation_without_full_warehouse_import(): void
    {
        config()->set('inventory_sku_gate.enabled',true);
        $user=$this->userWith(['inventory.operate']);
        [$order,$warehouse,$product]=$this->scenario(10,[2],false);
        $service=app(InventoryReservationService::class);
        $reserved=$service->reserve($order->id,$warehouse->id,'res-sku-isolated-ny',null,$user);
        self::assertSame('reserved',$reserved['status']);
        self::assertSame(2,(int)WarehouseInventory::where('product_id',$product->id)->value('quantity_reserved'));
        $service->commit($reserved['id'],$user);
        self::assertSame(8,(int)WarehouseInventory::where('product_id',$product->id)->value('quantity_on_hand'));
        self::assertSame(0,(int)WarehouseInventory::where('product_id',$product->id)->value('quantity_reserved'));
    }

    public function test_us_sm_partial_provider_coverage_only_reserves_verified_sku_and_never_decrements_provider_mirror(): void
    {
        config()->set('inventory_sku_gate.enabled',true);
        $user=$this->userWith(['inventory.operate']);
        $warehouse=Warehouse::query()->where('code','US-SM')->firstOrFail();
        $good=$this->product('GLOBAL-SM-VERIFIED');
        $unknown=$this->product('GLOBAL-SM-UNKNOWN');
        $order=$this->order([[$good,2]]);
        $badOrder=$this->order([[$unknown,1]]);
        $inventory=WarehouseInventory::create([
            'warehouse_id'=>$warehouse->id,'product_id'=>$good->id,
            'quantity_on_hand'=>9,'quantity_reserved'=>0,
        ]);
        WarehouseInventory::create([
            'warehouse_id'=>$warehouse->id,'product_id'=>$unknown->id,
            'quantity_on_hand'=>30,'quantity_reserved'=>0,
        ]);
        $snapshot=XlwmsInventorySnapshot::query()->create([
            'warehouse_id'=>$warehouse->id,'wh_code'=>'OMS-US-SM',
            'checksum'=>hash('sha256','GLOBAL-SM-PARTIAL'),'status'=>'partial_applied',
            'fetched_at'=>now(),'applied_at'=>now(),
            'provider_sku_count'=>2,'mapped_sku_count'=>1,'unmatched_sku_count'=>1,'blocked_sku_count'=>1,
            'summary'=>['v2'=>true,'v2_applied'=>true,'sku_isolation'=>true,
                'sku_isolation_write_proof'=>true,
                'applied_product_ids'=>[$good->id]],
        ]);
        $snapshot->rows()->create([
            'provider_sku'=>'GLOBAL-SM-VERIFIED','product_id'=>$good->id,
            'resolution_status'=>'matched','oms_total'=>9,'oms_available'=>9,'oms_locked'=>0,
        ]);
        $snapshot->rows()->create([
            'provider_sku'=>'GLOBAL-SM-UNKNOWN','product_id'=>null,
            'resolution_status'=>'unmatched','oms_total'=>0,'oms_available'=>0,'oms_locked'=>0,
        ]);
        DB::table('xlwms_inventory_unverified_ages')->insert([
            'warehouse_id' => $warehouse->id, 'product_id' => $good->id,
            'unknown_age_quantity' => 9, 'last_snapshot_id' => $snapshot->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $service=app(InventoryReservationService::class);
        $reserved=$service->reserve($order->id,$warehouse->id,'res-sku-isolated-sm',null,$user);
        self::assertSame('reserved',$reserved['status']);
        self::assertSame(2,(int)$inventory->fresh()->quantity_reserved);
        self::assertSame(9, (int) DB::table('xlwms_inventory_unverified_ages')
            ->where('product_id', $good->id)->value('unknown_age_quantity'));
        $service->commit($reserved['id'],$user);
        self::assertSame(9,(int)$inventory->fresh()->quantity_on_hand);
        self::assertSame(0,(int)$inventory->fresh()->quantity_reserved);
        try {
            $service->reserve($badOrder->id,$warehouse->id,'res-sku-unknown-sm',null,$user);
            self::fail('Unverified OMS SKU must not reserve any inventory.');
        } catch (DomainException $e) {
            self::assertStringContainsString('OMS inventory SKU not confirmed',$e->getMessage());
        }
        self::assertSame(30,(int)WarehouseInventory::where('product_id',$unknown->id)->value('quantity_on_hand'));
    }

    public function test_us_sm_physical_proof_reserves_unknown_age_stock_but_not_oms_locked_units(): void
    {
        config()->set('inventory_sku_gate.enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        $user = $this->userWith(['inventory.operate']);
        $warehouse = Warehouse::query()->where('code', 'US-SM')->firstOrFail();
        $product = $this->product('SM-PHYSICAL-PILLOW');
        \App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection::query()->updateOrCreate(
            ['warehouse_id' => $warehouse->id, 'provider' => 'xlwms'],
            ['oms_warehouse_code' => 'Yangfan', 'app_key_encrypted' => 'test', 'app_secret_encrypted' => 'test']);
        $snapshot = XlwmsInventorySnapshot::query()->create([
            'warehouse_id' => $warehouse->id, 'wh_code' => 'Yangfan', 'checksum' => str_repeat('b', 64),
            'status' => 'blocked', 'fetched_at' => now(), 'provider_sku_count' => 1,
            'mapped_sku_count' => 1, 'unmatched_sku_count' => 0, 'blocked_sku_count' => 1,
            'summary' => ['v2' => true],
        ]);
        $snapshot->rows()->create(['provider_sku' => $product->sku, 'product_id' => $product->id,
            'resolution_status' => 'matched', 'oms_total' => 4, 'oms_available' => 3, 'oms_locked' => 1]);
        DB::table('xlwms_inventory_unverified_ages')->insert([
            'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
            'unknown_age_quantity' => 4, 'last_snapshot_id' => $snapshot->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(\App\Modules\Logistics\Application\Xlwms\XlwmsAuthoritativePhysicalStockSyncService::class)
            ->reconcileSnapshot('US-SM', $snapshot->id, true);
        $service = app(InventoryReservationService::class);
        $order = $this->order([[$product, 2]]);
        $reserved = $service->reserve($order->id, $warehouse->id, 'sm-physical-good', null, $user);
        self::assertSame('reserved', $reserved['status']);
        $tooMany = $this->order([[$product, 2]]);
        try {
            $service->reserve($tooMany->id, $warehouse->id, 'sm-physical-insufficient', null, $user);
            self::fail('OMS-locked and ERP-reserved quantities must not be reoffered');
        } catch (DomainException $e) {
            self::assertStringContainsString('Insufficient available inventory', $e->getMessage());
        }
        $stock = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)->firstOrFail();
        self::assertSame(2, $stock->quantity_reserved);
        $service->commit($reserved['id'], $user);
        self::assertSame(4, $stock->fresh()->quantity_on_hand);
        self::assertSame(4, (int) DB::table('xlwms_inventory_unverified_ages')
            ->where('product_id', $product->id)->value('unknown_age_quantity'));
    }

    public function test_de_provider_proof_isolates_availability_and_reservation_and_preserves_other_warehouse(): void
    {
        config()->set('inventory_sku_gate.enabled', true);
        config()->set('xlwms.de_authoritative_auto_apply_enabled', true);
        $user = $this->userWith(['inventory.operate']);
        $de = Warehouse::query()->where('code', 'DE')->firstOrFail();
        $ny = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        $good = $this->product('GLOBAL-DE-GOOD');
        $bad = $this->product('GLOBAL-DE-UNKNOWN');
        WarehouseInventory::create(['warehouse_id' => $de->id, 'product_id' => $bad->id,
            'quantity_on_hand' => 30, 'quantity_reserved' => 0]);
        WarehouseInventory::create(['warehouse_id' => $ny->id, 'product_id' => $bad->id,
            'quantity_on_hand' => 6, 'quantity_reserved' => 0]);
        $snapshot = XlwmsInventorySnapshot::query()->create([
            'warehouse_id' => $de->id, 'wh_code' => 'Hannover', 'checksum' => str_repeat('d', 64),
            'status' => 'blocked', 'fetched_at' => now(), 'provider_sku_count' => 2,
            'mapped_sku_count' => 1, 'unmatched_sku_count' => 1, 'blocked_sku_count' => 1,
            'summary' => ['v2' => true],
        ]);
        $snapshot->rows()->create(['provider_sku' => $good->sku, 'product_id' => $good->id,
            'resolution_status' => 'matched', 'oms_total' => 8, 'oms_available' => 8, 'oms_locked' => 0]);
        $snapshot->rows()->create(['provider_sku' => 'UNMATCHED-DE', 'product_id' => null,
            'resolution_status' => 'unmatched', 'oms_total' => 0, 'oms_available' => 0, 'oms_locked' => 0]);
        app(\App\Modules\Logistics\Application\Xlwms\DeAuthoritativePhysicalStockSyncService::class)
            ->reconcileSnapshot($snapshot->id, true);
        $reader = app(\App\Modules\Inventory\Infrastructure\EloquentInventoryAvailabilityReader::class);
        $rows = $reader->forProductIds([$good->id, $bad->id]);
        self::assertSame(8, collect($rows[$good->id])->firstWhere('warehouse_id', $de->id)['quantity_available']);
        self::assertSame(0, collect($rows[$bad->id])->firstWhere('warehouse_id', $de->id)['quantity_available']);
        self::assertSame(6, collect($rows[$bad->id])->firstWhere('warehouse_id', $ny->id)['quantity_available']);
        $service = app(InventoryReservationService::class);
        $goodOrder = $this->order([[$good, 2]]);
        $reserved = $service->reserve($goodOrder->id, $de->id, 'res-de-good', null, $user);
        self::assertSame('reserved', $reserved['status']);
        $mixed = $this->order([[$good, 1], [$bad, 1]]);
        try {
            $service->reserve($mixed->id, $de->id, 'res-de-mixed', null, $user);
            self::fail('Unconfirmed DE SKU must block the entire affected order');
        } catch (DomainException $e) {
            self::assertStringContainsString('OMS inventory SKU not confirmed', $e->getMessage());
        }
        $stock = WarehouseInventory::query()->where('warehouse_id', $de->id)->where('product_id', $good->id)->firstOrFail();
        self::assertSame(2, $stock->quantity_reserved);
        $service->commit($reserved['id'], $user);
        self::assertSame(8, $stock->fresh()->quantity_on_hand);
        self::assertSame(0, $stock->fresh()->quantity_reserved);
        $nyOrder = $this->order([[$bad, 1]]);
        self::assertSame('reserved', $service->reserve($nyOrder->id, $ny->id, 'res-ny-independent', null, $user)['status']);
    }

    /** @return array{0:Order,1:Warehouse,2:Product} */
    private function scenario(int $qoh, array $lineQuantities, bool $authoritative = true): array
    {
        $warehouse = Warehouse::query()->where('slug', 'us-ny')->firstOrFail();
        if ($authoritative) {
            $this->confirmFull($warehouse);
        }
        $product = $this->product('RES-'.uniqid());
        $order = $this->order(array_map(fn (int $q): array => [$product, $q], $lineQuantities));
        WarehouseInventory::create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity_on_hand' => $qoh, 'quantity_reserved' => 0]);

        return [$order, $warehouse, $product];
    }

    private function authoritativeWarehouse(): Warehouse
    {
        $warehouse = Warehouse::query()->where('slug', 'us-ny')->firstOrFail();
        $this->confirmFull($warehouse);

        return $warehouse;
    }

    private function confirmFull(Warehouse $warehouse): void
    {
        InventorySyncBatch::create(['warehouse_id' => $warehouse->id, 'source_type' => 'xlsx', 'sync_mode' => 'full', 'status' => 'confirmed', 'confirmed_at' => now(), 'stock_count_at' => now()]);
    }

    private function product(string $sku): Product
    {
        return Product::create(['sku' => $sku, 'name' => $sku, 'source_type' => 'manual', 'product_type' => 'simple']);
    }

    /** @param list<array{0:Product,1:int}> $rows */
    private function order(array $rows): Order
    {
        $order = Order::create(['internal_order_number' => 'RES-'.uniqid(), 'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => now()->toDateString(), 'order_status' => 'pending_shipment']);
        foreach ($rows as [$product, $quantity]) {
            $order->items()->create(['product_id' => $product->id, 'sku' => $product->sku, 'product_summary' => $product->name, 'quantity' => $quantity, 'unit_price' => '1.00', 'line_revenue' => number_format($quantity, 2, '.', '')]);
        }

        return $order;
    }

    private function auditCount(string $action): int
    {
        return (int) DB::table('audit_records')->where('action', $action)->count();
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['key' => 'reservation-'.uniqid(), 'label' => 'Reservation Test']);
        foreach ($permissions as $key) {
            $permission = Permission::firstOrCreate(['key' => $key], ['label' => $key]);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
        $user->roles()->attach($role);

        return $user;
    }
}
