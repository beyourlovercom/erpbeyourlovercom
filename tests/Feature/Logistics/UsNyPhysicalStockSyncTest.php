<?php

namespace Tests\Feature\Logistics;

use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Application\InventoryAvailabilityProjection;
use App\Modules\Inventory\Application\InventoryReservationService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation;
use App\Modules\Logistics\Application\Xlwms\UsNyPhysicalStockSyncService;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventorySnapshot;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class UsNyPhysicalStockSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_stock_applies_and_keeps_actual_allocation_reserved_across_hourly_refresh(): void
    {
        config()->set('xlwms.us_ny_inventory_physical_apply_enabled', true);
        $ny = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        $p = Product::query()->create(['sku' => 'NY-CANONICAL', 'name' => 'NY', 'is_active' => true]);
        ProductWarehouseSku::query()->create(['product_id' => $p->id, 'warehouse_id' => $ny->id,
            'sku' => 'NY-PHYSICAL', 'is_active' => true, 'verified_at' => now()]);
        $snapshot = $this->snapshot($ny, $p);
        $svc = app(UsNyPhysicalStockSyncService::class);
        $preview = $svc->reconcileSnapshot($snapshot->id);
        self::assertSame(1, $preview['verified_skus']);
        self::assertCount(2, $preview['quarantined']);
        self::assertSame(0, WarehouseInventory::query()->where('warehouse_id', $ny->id)->count());
        $svc->reconcileSnapshot($snapshot->id, true);
        $stock = WarehouseInventory::query()->where('warehouse_id', $ny->id)->where('product_id', $p->id)->firstOrFail();
        self::assertSame(10, $stock->quantity_on_hand);
        $order = Order::create(['internal_order_number' => 'NY-TEST-1', 'source_type' => 'manual',
            'order_kind' => 'customer', 'order_date' => now()->toDateString(), 'order_status' => 'pending_shipment']);
        $order->items()->create(['product_id' => $p->id, 'sku' => 'NY-PHYSICAL', 'product_summary' => 'NY',
            'quantity' => 1, 'unit_price' => '1.00', 'line_revenue' => '1.00']);
        $reservation = app(InventoryReservationService::class)->reserveAsSystem($order->id, $ny->id, 'ny-test');
        app(InventoryReservationService::class)->reserveAsSystem($order->id, $ny->id, 'ny-test');
        self::assertSame(0, $stock->fresh()->quantity_reserved);
        self::assertSame(8, app(InventoryAvailabilityProjection::class)->forRows(collect([$stock->fresh()]))[$stock->id]);
        $gate = app(UsNyAllocationReservation::class);
        self::assertSame([], $gate->dispatchBlockers($order));
        $other = Order::create(['internal_order_number' => 'NY-TEST-2', 'source_type' => 'manual',
            'order_kind' => 'customer', 'order_date' => now()->toDateString(), 'order_status' => 'pending_shipment']);
        $other->items()->create(['product_id' => $p->id, 'sku' => 'NY-PHYSICAL', 'product_summary' => 'NY',
            'quantity' => 8, 'unit_price' => '1.00', 'line_revenue' => '8.00']);
        self::assertSame([], $gate->dispatchBlockers($other));
        $svc->reconcileSnapshot($snapshot->id, true);
        self::assertSame(0, $stock->fresh()->quantity_reserved);
        self::assertSame(8, app(InventoryAvailabilityProjection::class)->forRows(collect([$stock->fresh()]))[$stock->id]);
        self::assertSame('provider_managed',$reservation['status']);
        $gate->commit($order,$ny->id,null);
        self::assertSame(0, $stock->fresh()->quantity_reserved);
        self::assertSame(8, app(InventoryAvailabilityProjection::class)->forRows(collect([$stock->fresh()]))[$stock->id]);
        self::assertSame(0, DB::table('inventory_reservations')->count());
    }

    public function test_latest_verified_snapshot_age_does_not_block_but_disabled_scope_still_does(): void
    {
        $ny = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        $p = Product::query()->create(['sku' => 'NY-STALE', 'name' => 'NY']);
        ProductWarehouseSku::query()->create(['product_id'=>$p->id,'warehouse_id'=>$ny->id,'sku'=>'NY-PHYSICAL','is_active'=>true,'verified_at'=>now()]);
        $s = $this->snapshot($ny, $p);
        $s->forceFill(['fetched_at' => now()->subHour()])->save();
        config()->set('xlwms.us_ny_inventory_physical_apply_enabled', true);
        app(UsNyPhysicalStockSyncService::class)->reconcileSnapshot($s->id, true);
        self::assertSame('verified',WarehouseInventory::query()->where('warehouse_id',$ny->id)->where('product_id',$p->id)->firstOrFail()->provider_stock_state);
        config()->set('xlwms.us_ny_inventory_physical_apply_enabled', false);
        $this->expectExceptionMessage('US_NY_PHYSICAL_APPLY_DISABLED');
        app(UsNyPhysicalStockSyncService::class)->reconcileSnapshot($s->id, true);
    }

    public function test_failed_source_preserves_counts_and_reservations_and_records_reason(): void
    {
        config()->set('xlwms.us_ny_inventory_physical_apply_enabled', true);
        $ny = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        $ca = Warehouse::query()->where('code', 'CA')->firstOrFail();
        $p = Product::query()->create(['sku' => 'NY-FAILURE', 'name' => 'Failure fixture']);
        $snapshot = $this->snapshot($ny, $p);
        foreach ([$ny, $ca] as $warehouse) {
            WarehouseInventory::query()->create([
                'warehouse_id' => $warehouse->id, 'product_id' => $p->id,
                'quantity_on_hand' => 10, 'quantity_reserved' => 2,
                'provider_available_quantity' => 8, 'provider_stock_synced_at' => now(),
            ]);
        }
        \App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection::query()->updateOrCreate(
            ['warehouse_id' => $ny->id, 'provider' => 'xlwms'],
            ['app_key_encrypted' => 'test-key', 'app_secret_encrypted' => 'test-secret', 'oms_warehouse_code' => 'WRONG'],
        );
        \Illuminate\Support\Facades\Log::spy();
        try {
            app(UsNyPhysicalStockSyncService::class)->run(true);
            self::fail('Expected source scope validation to fail');
        } catch (\RuntimeException $e) {
            self::assertSame('OMS_US_NY_WAREHOUSE_CODE_MISMATCH', $e->getMessage());
        }
        $stock = WarehouseInventory::query()->where('warehouse_id', $ny->id)->where('product_id', $p->id)->firstOrFail();
        self::assertSame(10, $stock->quantity_on_hand);
        self::assertSame(2, $stock->quantity_reserved);
        self::assertSame(8, $stock->provider_available_quantity);
        self::assertNotNull($stock->provider_stock_synced_at);
        self::assertSame('read_failed',$stock->provider_stock_state);
        self::assertSame(8,app(InventoryAvailabilityProjection::class)->forRows(collect([$stock]))[$stock->id]);
        self::assertNotNull(WarehouseInventory::query()->where('warehouse_id', $ca->id)->where('product_id', $p->id)->firstOrFail()->provider_stock_synced_at);
        self::assertSame('blocked', $snapshot->fresh()->status);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('us_ny.inventory_sync.failed', \Mockery::on(fn ($context) => $context['reason_code'] === 'OMS_US_NY_WAREHOUSE_CODE_MISMATCH' && $context['affected_skus'] === 1))->once();
    }

    public function test_scheduled_command_persists_safe_failure_reason_even_without_console_output(): void
    {
        config()->set('xlwms.us_ny_inventory_physical_apply_enabled', true);
        $ny = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        \App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection::query()->updateOrCreate(
            ['warehouse_id' => $ny->id, 'provider' => 'xlwms'],
            ['app_key_encrypted' => 'fixture-key', 'app_secret_encrypted' => 'fixture-secret', 'oms_warehouse_code' => 'WRONG'],
        );
        $this->artisan('xlwms:sync-us-ny-physical', ['--apply' => true])
            ->expectsOutput('US_NY_PHYSICAL_SYNC_FAILED:OMS_US_NY_WAREHOUSE_CODE_MISMATCH')->assertFailed();
        $this->assertDatabaseHas('audit_records', [
            'action' => 'inventory.us_ny_physical_sync_failed',
            'entity_id' => (string) $ny->id,
            'reason' => 'warehouse_inventory_sync_failure',
        ]);
    }

    private function snapshot(Warehouse $ny, Product $p): XlwmsInventorySnapshot
    {
        $s = XlwmsInventorySnapshot::query()->create(['warehouse_id' => $ny->id, 'wh_code' => 'US01',
            'checksum' => str_repeat('a', 64), 'status' => 'blocked', 'fetched_at' => now(),
            'provider_sku_count' => 3, 'mapped_sku_count' => 1, 'unmatched_sku_count' => 2,
            'blocked_sku_count' => 1, 'summary' => ['v2' => true], 'mismatches' => []]);
        foreach ([['NY-PHYSICAL', $p->id, 'matched', 10, 8, 2],
            ['UNVERIFIED', null, 'unmatched', 499, 499, 0], ['ZERO', null, 'unmatched', 0, 0, 0]] as [$sku,$id,$status,$total,$free,$locked]) {
            $s->rows()->create(['provider_sku' => $sku, 'product_id' => $id, 'resolution_status' => $status,
                'oms_total' => $total, 'oms_available' => $free, 'oms_locked' => $locked]);
        }

        return $s;
    }
}
