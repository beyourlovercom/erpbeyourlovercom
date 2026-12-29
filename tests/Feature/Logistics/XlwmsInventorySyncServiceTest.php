<?php

namespace Tests\Feature\Logistics;

use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\EloquentInventoryAvailabilityReader;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventoryLot;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventoryLotConsumption;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Logistics\Application\Xlwms\XlwmsInventoryPageParser;
use App\Modules\Logistics\Application\Xlwms\XlwmsInventorySyncService;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventorySnapshot;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventoryLotReconciliation;
use App\Modules\Logistics\Application\Xlwms\XlwmsInventoryGateway;
use App\Modules\Products\Application\Contracts\ProductRepository;
use App\Modules\Products\Application\Contracts\SkuAliasRepository;
use App\Modules\Products\Application\Contracts\SkuReconciliationRepository;
use App\Modules\Products\Application\SkuIdentityResolver;
use App\Modules\Products\Application\VerifiedOmsProductIdentityResolver;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductSkuAlias;
use App\Modules\Products\Application\SkuMatchKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

final class XlwmsInventorySyncServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('xlwms_inventory_snapshots')) {
            $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_26_130000_create_xlwms_inventory_snapshots.php';
            $migration->up();
        }
        if (! Schema::hasTable('xlwms_inventory_unverified_ages')) {
            $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_26_140000_create_xlwms_lot_reconciliation_v2_tables.php';
            $migration->up();
        }
    }

    public function test_strict_sm_stock_resolves_current_warehouse_mapping_not_old_canonical(): void
    {
        [$warehouse, , $products] = $this->fixture(['MF414A']);
        config()->set('warehouse_final_sku.require_verified_mapping', true);
        \App\Modules\Products\Infrastructure\Models\ProductWarehouseSku::query()->create([
            'warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id,
            'sku' => 'MF414', 'is_active' => true, 'verified_at' => now(),
        ]);
        $service = $this->service($products, ['MF414A', 'MF414'], null, ['MF414A', 'MF414'], 0, ['MF414A'=>0, 'MF414'=>96]);
        $result = $service->sync(false);
        $rows = XlwmsInventorySnapshot::query()->findOrFail($result['snapshot_id'])->rows()->get()->keyBy('provider_sku');
        self::assertSame($products[0]->id, (int) $rows['MF414']->product_id);
        self::assertSame(96, (int) $rows['MF414']->oms_available);
        self::assertNull($rows['MF414A']->product_id);
        self::assertSame('unmatched', $rows['MF414A']->resolution_status);
    }

    public function test_real_shape_dry_run_apply_and_idempotence_are_transactional(): void
    {
        [$warehouse, $connection, $products] = $this->fixture(['SKU-A', 'SKU-B']);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id, 'quantity_on_hand' => 1, 'quantity_reserved' => 0]);
        $service = $this->service($products, ['SKU-A', 'SKU-B']);

        $dry = $service->sync();
        self::assertSame('read_only', $dry['status']);
        self::assertSame(1, WarehouseInventory::query()->where('product_id', $products[0]->id)->value('quantity_on_hand'));

        config()->set('xlwms.inventory_apply_enabled', true);
        $applied = $service->sync(true);
        self::assertSame('applied', $applied['status']);
        self::assertSame(10, WarehouseInventory::query()->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(5, WarehouseInventory::query()->where('product_id', $products[1]->id)->value('quantity_on_hand'));
        // The first post-apply read records the new ERP baseline; subsequent identical reads are idempotent.
        $stable = $service->sync(true);
        self::assertSame('applied', $stable['status']);
        self::assertSame($stable['snapshot_id'], $service->sync(true)['snapshot_id']);
        self::assertSame(2, XlwmsInventorySnapshot::query()->count());
    }

    public function test_german_customer_exclusion_does_not_apply_to_us_sm_warehouse(): void
    {
        [$warehouse, , $products] = $this->fixture(['zuodian']);
        $service = $this->service($products, ['zuodian']);
        $result = $service->sync(false, 'US-SM');
        $snapshot = XlwmsInventorySnapshot::query()->findOrFail($result['snapshot_id']);
        self::assertSame(1, (int) $snapshot->mapped_sku_count);
        self::assertSame(0, (int) $snapshot->unmatched_sku_count);
        self::assertSame('matched',
            $snapshot->rows()->where('provider_sku', 'zuodian')->value('resolution_status'));
        self::assertSame(10, (int) $snapshot->summary['oms_good_qty']);
    }

    public function test_unmatched_sku_blocks_without_partial_quantity_write(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id, 'quantity_on_hand' => 3, 'quantity_reserved' => 0]);
        $service = $this->service($products, ['SKU-A', 'SKU-B'], ['SKU-A']);
        config()->set('xlwms.inventory_apply_enabled', true);

        $result = $service->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertSame(3, WarehouseInventory::query()->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(1, WarehouseInventory::query()->where('product_id', $products[0]->id)->count());
        $unmatchedRow = XlwmsInventorySnapshot::query()->findOrFail($result['snapshot_id'])->rows()
            ->where('provider_sku', 'SKU-B')->firstOrFail();
        self::assertSame('unmatched', $unmatchedRow->resolution_status);
        self::assertSame(5, $unmatchedRow->oms_total);
        self::assertSame(15, $result['oms_good_qty']);
    }

    public function test_lot_state_blocks_apply_without_quantity_write(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id, 'quantity_on_hand' => 3, 'quantity_reserved' => 0]);
        WarehouseInventoryLot::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id, 'stock_status' => 'good', 'putaway_date' => '2026-01-01', 'quantity' => 3]);
        $service = $this->service($products, ['SKU-A']);
        config()->set('xlwms.inventory_apply_enabled', true);

        $result = $service->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertSame(3, WarehouseInventory::query()->where('product_id', $products[0]->id)->value('quantity_on_hand'));
    }

    public function test_catalog_only_skus_without_stock_ledger_do_not_force_zero_or_block(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        $service = $this->service($products, ['SKU-A', 'CATALOG-OTHER-WAREHOUSE'], null, ['SKU-A']);
        config()->set('xlwms.inventory_apply_enabled', true);
        $result = $service->sync(true);
        self::assertSame('applied', $result['status']);
        self::assertSame(0, (int) $result['unmatched_sku_count']);
        $catalogRow = XlwmsInventorySnapshot::query()->findOrFail($result['snapshot_id'])->rows()
            ->where('provider_sku', 'CATALOG-OTHER-WAREHOUSE')->firstOrFail();
        self::assertSame('catalog_only', $catalogRow->resolution_status);
        self::assertNull($catalogRow->oms_total);
        self::assertSame(10, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)
            ->where('product_id', $products[0]->id)->value('quantity_on_hand'));
    }

    public function test_historical_shimai_pi_alias_is_not_automatically_approved_for_oms(): void
    {
        [$warehouse, , $products] = $this->fixture(['VM467A']);
        ProductSkuAlias::query()->create([
            'product_id' => $products[0]->id, 'alias_sku' => 'VM467',
            'match_key' => SkuMatchKey::compute('VM467'),
            'source_type' => 'smgj_pi',
            'source_reference' => '美西-世迈仓PI(1).xlsx|PI|2026-09-01',
            'notes' => 'Verified supplier source alias',
        ]);
        $service = $this->service($products, ['VM467'], null, ['VM467']);
        config()->set('xlwms.inventory_apply_enabled', true);
        $result = $service->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertSame(1, $result['unmatched_sku_count']);
        self::assertSame(0, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)
            ->where('product_id', $products[0]->id)->count());
    }

    public function test_verified_alias_is_matched_in_stock_and_catalog_using_product_os(): void
    {
        [$warehouse, , $products] = $this->fixture(['CANONICAL-WHITE']);
        $alias = ProductSkuAlias::query()->create([
            'product_id' => $products[0]->id,
            'alias_sku' => 'XLWMS-WHITE',
            'match_key' => SkuMatchKey::compute('XLWMS-WHITE'),
            'source_type' => 'xlwms',
        ]);
        $alias->forceFill(['is_active'=>true,'oms_verified_at'=>now(),'oms_identity_evidence'=>'Same physical model, white color, packaging and barcode.'])->save();
        $service = $this->service($products, ['XLWMS-WHITE', 'CANONICAL-WHITE'], null, ['XLWMS-WHITE']);
        $result = $service->sync(false);
        self::assertSame('read_only', $result['status'], json_encode($result));
        $snapshot = XlwmsInventorySnapshot::query()->findOrFail($result['snapshot_id']);
        self::assertSame($products[0]->id, $snapshot->rows()->where('provider_sku', 'XLWMS-WHITE')->value('product_id'));
        self::assertSame('matched', $snapshot->rows()->where('provider_sku', 'XLWMS-WHITE')->value('resolution_status'));
        self::assertSame($products[0]->id, $snapshot->rows()->where('provider_sku', 'CANONICAL-WHITE')->value('product_id'));

        $alias->forceFill(['is_active' => false])->save();
        $blocked = $service->sync(false);
        self::assertSame('blocked', $blocked['status']);
        self::assertSame(1, $blocked['unmatched_sku_count']);
        self::assertNull(XlwmsInventorySnapshot::query()->findOrFail($blocked['snapshot_id'])->rows()->where('provider_sku', 'XLWMS-WHITE')->value('product_id'));
    }

    public function test_duplicate_provider_skus_for_one_canonical_product_block_v2_apply_atomically(): void
    {
        [$warehouse, , $products] = $this->fixture(['CANONICAL-WHITE']);
        ProductSkuAlias::query()->create([
            'product_id' => $products[0]->id, 'alias_sku' => 'XLWMS-WHITE',
            'match_key' => SkuMatchKey::compute('XLWMS-WHITE'),
            'source_type' => 'xlwms',
        ]);
        ProductSkuAlias::query()->where('alias_sku','XLWMS-WHITE')->firstOrFail()->forceFill(['is_active'=>true,'oms_verified_at'=>now(),'oms_identity_evidence'=>'Same physical product.'])->save();
        WarehouseInventory::query()->create([
            'warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id,
            'quantity_on_hand' => 20, 'quantity_reserved' => 0,
        ]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        $service = $this->service($products, ['CANONICAL-WHITE', 'XLWMS-WHITE']);
        $result = $service->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertSame(20, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(0, XlwmsInventoryLotReconciliation::query()->count());
    }

    public function test_normal_outbound_oms_lock_does_not_require_matching_local_erp_reservation(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id, 'product_id'=>$products[0]->id,
            'quantity_on_hand'=>3, 'quantity_reserved'=>0]);
        $service=$this->service($products,['SKU-A'],null,['SKU-A'],1,['SKU-A'=>10]);
        config()->set('xlwms.inventory_apply_enabled', true);
        $preview=$service->sync(false);
        self::assertSame('read_only', $preview['status']);
        self::assertSame(1, $preview['oms_locked_qty']);
        self::assertSame(9, $preview['oms_available_qty']);
        self::assertSame('applied', $service->sync(true)['status']);
        $inventory=WarehouseInventory::query()->where('warehouse_id',$warehouse->id)
            ->where('product_id',$products[0]->id)->firstOrFail();
        self::assertSame(10,(int)$inventory->quantity_on_hand);
        self::assertSame(0,(int)$inventory->quantity_reserved);
    }

    public function test_provider_locked_units_limit_erp_allocation_without_inventing_local_reservations(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id, 'product_id'=>$products[0]->id,
            'quantity_on_hand'=>10, 'quantity_reserved'=>0]);
        WarehouseInventoryLot::query()->create(['warehouse_id'=>$warehouse->id, 'product_id'=>$products[0]->id,
            'stock_status'=>'sellable','putaway_date'=>'2026-10-01','quantity'=>10]);
        $remote=$this->service($products,['SKU-A'],null,['SKU-A'],1,['SKU-A'=>10]);
        config()->set('xlwms.lot_reconciliation_v2_enabled',true);
        config()->set('xlwms.inventory_apply_enabled',true);
        $preview=$remote->sync(false);
        self::assertSame('read_only',$preview['status']);
        self::assertSame(1,$preview['oms_locked_qty']);
        config()->set('xlwms.inventory_first_apply_approved_checksum',$preview['checksum']);
        self::assertSame('applied',$remote->sync(true)['status']);
        self::assertSame(9,$this->usSmAvailable($warehouse->id,$products[0]->id));
        $stock = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $products[0]->id)->firstOrFail();
        $projection = app(\App\Modules\Inventory\Application\InventoryAvailabilityProjection::class);
        self::assertSame(9, $projection->forRows(collect([$stock]))[$stock->id]);
        self::assertSame(10, $stock->quantity_on_hand);
        self::assertSame(0,(int)WarehouseInventory::query()->where('warehouse_id',$warehouse->id)
            ->where('product_id',$products[0]->id)->value('quantity_reserved'));
        $row=XlwmsInventorySnapshot::query()->findOrFail($preview['snapshot_id'])
            ->rows()->where('provider_sku','SKU-A')->firstOrFail();
        self::assertSame(10,(int)$row->oms_total);
        self::assertSame(9,(int)$row->oms_available);
        self::assertSame(1,(int)$row->oms_locked);

        // The warehouse ships the pending order: remote lock clears but
        // physical QOH does not change until the later confirmed dispatch.
        $released=$this->service($products,['SKU-A'],null,['SKU-A'],0,['SKU-A'=>10]);
        self::assertSame('applied',$released->sync(true)['status']);
        self::assertSame(10,$this->usSmAvailable($warehouse->id,$products[0]->id));
    }

    public function test_supplier_available_quantity_is_not_reduced_by_legacy_erp_reservation(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id, 'product_id'=>$products[0]->id,
            'quantity_on_hand'=>10, 'quantity_reserved'=>2]);
        WarehouseInventoryLot::query()->create(['warehouse_id'=>$warehouse->id, 'product_id'=>$products[0]->id,
            'stock_status'=>'sellable','putaway_date'=>'2026-10-01','quantity'=>10]);
        config()->set('xlwms.lot_reconciliation_v2_enabled',true);
        config()->set('xlwms.inventory_apply_enabled',true);
        $service=$this->service($products,['SKU-A'],null,['SKU-A'],1,['SKU-A'=>10]);
        config()->set('xlwms.inventory_first_apply_approved_checksum',$service->sync(false)['checksum']);
        self::assertSame('applied',$service->sync(true)['status']);
        self::assertSame(9,$this->usSmAvailable($warehouse->id,$products[0]->id));
        self::assertSame(2,(int)WarehouseInventory::query()->where('warehouse_id',$warehouse->id)
            ->where('product_id',$products[0]->id)->value('quantity_reserved'));
    }

    public function test_blocked_provider_snapshot_closes_allocation_until_reconciled(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id, 'product_id'=>$products[0]->id,
            'quantity_on_hand'=>10, 'quantity_reserved'=>0]);
        WarehouseInventoryLot::query()->create(['warehouse_id'=>$warehouse->id, 'product_id'=>$products[0]->id,
            'stock_status'=>'sellable','putaway_date'=>'2026-10-01','quantity'=>10]);
        config()->set('xlwms.lot_reconciliation_v2_enabled',true);
        config()->set('xlwms.inventory_apply_enabled',true);
        $service=$this->service($products,['SKU-A'],null,['SKU-A'],1,['SKU-A'=>10]);
        config()->set('xlwms.inventory_first_apply_approved_checksum',$service->sync(false)['checksum']);
        self::assertSame('applied',$service->sync(true)['status']);
        self::assertSame(9,$this->usSmAvailable($warehouse->id,$products[0]->id));
        // Invalid OMS delta > R7 max must block the *next* snapshot.
        $failed=$this->service($products,['SKU-A'],null,['SKU-A'],1,['SKU-A'=>25]);
        self::assertSame('blocked',$failed->sync(true)['status']);
        self::assertSame(0,$this->usSmAvailable($warehouse->id,$products[0]->id));
        self::assertSame(10,(int)WarehouseInventory::query()->where('warehouse_id',$warehouse->id)
            ->where('product_id',$products[0]->id)->value('quantity_on_hand'));
    }

    private function usSmAvailable(int $warehouseId, int $productId): int
    {
        $choices=app(EloquentInventoryAvailabilityReader::class)->forProductIds([$productId]);
        return (int) collect($choices[$productId])->firstWhere('warehouse_id',$warehouseId)['quantity_available'];
    }

    public function test_v2_first_apply_requires_exact_reviewed_checksum_without_mutating_inventory(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id,
            'product_id' => $products[0]->id, 'quantity_on_hand' => 3, 'quantity_reserved' => 0]);
        $service = $this->service($products, ['SKU-A'], null, ['SKU-A'], 0, ['SKU-A' => 10]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);

        $readOnly = $service->sync(false);
        self::assertSame('read_only', $readOnly['status']);
        self::assertSame('blocked', $service->sync(true)['status']);
        self::assertSame(3, WarehouseInventory::query()->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(0, XlwmsInventoryLotReconciliation::query()->count());

        config()->set('xlwms.inventory_first_apply_approved_checksum', str_repeat('f', 64));
        self::assertSame('blocked', $service->sync(true)['status']);
        config()->set('xlwms.inventory_first_apply_approved_checksum', $readOnly['checksum']);
        self::assertSame('applied', $service->sync(true)['status']);
        self::assertSame(10, WarehouseInventory::query()->where('product_id', $products[0]->id)->value('quantity_on_hand'));
    }

    public function test_v2_applied_unchanged_full_oms_refetch_refreshes_fetched_at_without_reapplying_stock(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id,
            'product_id'=>$products[0]->id, 'quantity_on_hand'=>10, 'quantity_reserved'=>0]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        $service=$this->service($products,['SKU-A'],null,['SKU-A'],0,['SKU-A'=>10]);
        $preview=$service->sync(false);
        config()->set('xlwms.inventory_first_apply_approved_checksum',$preview['checksum']);
        $applied=$service->sync(true);
        self::assertSame('applied',$applied['status']);
        // The first post-apply read uses the new local lot baseline and may
        // create a second applied snapshot. The next full read is stable.
        $stable=$service->sync(true);
        self::assertSame('applied',$stable['status']);
        $snapshot=XlwmsInventorySnapshot::query()->findOrFail($stable['snapshot_id']);
        $originalAppliedAt=$snapshot->applied_at?->toIso8601String();
        $snapshot->forceFill(['fetched_at'=>now()->subHours(48)])->save();
        $beforeCount=XlwmsInventoryLotReconciliation::query()->count();
        $rechecked=$service->sync(true); // fake OMS full catalog+inventory GET, same stock
        $after=XlwmsInventorySnapshot::query()->findOrFail($rechecked['snapshot_id']);
        self::assertSame('applied',$rechecked['status']);
        self::assertSame((int)$snapshot->id,(int)$after->id);
        self::assertTrue($after->fetched_at->greaterThan(now()->subSeconds(120)));
        self::assertSame($originalAppliedAt,$after->applied_at?->toIso8601String());
        self::assertSame($beforeCount,XlwmsInventoryLotReconciliation::query()->count());
        self::assertSame(10,(int)WarehouseInventory::query()->where('warehouse_id',$warehouse->id)
            ->where('product_id',$products[0]->id)->value('quantity_on_hand'));
    }

    public function test_v2_failed_remote_refetch_cannot_make_old_applied_snapshot_fresh(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id,
            'product_id'=>$products[0]->id,'quantity_on_hand'=>10,'quantity_reserved'=>0]);
        config()->set('xlwms.lot_reconciliation_v2_enabled',true);
        config()->set('xlwms.inventory_apply_enabled',true);
        $good=$this->service($products,['SKU-A'],null,['SKU-A'],0,['SKU-A'=>10]);
        config()->set('xlwms.inventory_first_apply_approved_checksum',$good->sync(false)['checksum']);
        self::assertSame('applied',$good->sync(true)['status']);
        $stable=$good->sync(true);
        $snapshot=XlwmsInventorySnapshot::query()->findOrFail($stable['snapshot_id']);
        $old=now()->subHours(24)->startOfSecond();
        $snapshot->forceFill(['fetched_at'=>$old])->save();
        $gateway=Mockery::mock(XlwmsInventoryGateway::class);
        $gateway->shouldReceive('productPage')->once()->andThrow(new \RuntimeException('OMS_TRANSPORT_UNCERTAIN'));
        $failing=new XlwmsInventorySyncService($gateway,
            $this->app->make(VerifiedOmsProductIdentityResolver::class),
            new XlwmsInventoryPageParser(),$this->app->make(AuditRecorder::class));
        try {
            $failing->sync(true);
            self::fail('Provider fetch failure must stop before DB freshness update');
        } catch (\RuntimeException $e) {
            self::assertSame('OMS_TRANSPORT_UNCERTAIN',$e->getMessage());
        }
        self::assertTrue(XlwmsInventorySnapshot::query()->findOrFail($stable['snapshot_id'])->fetched_at->equalTo($old));
        self::assertSame(10,(int) WarehouseInventory::query()->where('warehouse_id',$warehouse->id)
            ->where('product_id',$products[0]->id)->value('quantity_on_hand'));
    }

    public function test_v2_recurring_large_delta_blocks_entire_batch_after_approved_initial_write(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A', 'SKU-B']);
        foreach ($products as $p) {
            WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id,
                'product_id'=>$p->id,'quantity_on_hand'=>10,'quantity_reserved'=>0]);
        }
        $service = $this->service($products, ['SKU-A','SKU-B'], null,
            ['SKU-A','SKU-B'],0,['SKU-A'=>10,'SKU-B'=>10]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('xlwms.inventory_first_apply_approved_checksum', $service->sync(false)['checksum']);
        self::assertSame('applied', $service->sync(true)['status']);

        $anomalous = $this->service($products, ['SKU-A','SKU-B'], null,
            ['SKU-A','SKU-B'],0,['SKU-A'=>11,'SKU-B'=>25]);
        $result = $anomalous->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertSame(10, WarehouseInventory::where('warehouse_id', $warehouse->id)
            ->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(10, WarehouseInventory::where('warehouse_id', $warehouse->id)
            ->where('product_id', $products[1]->id)->value('quantity_on_hand'));
        self::assertSame(2, XlwmsInventoryLotReconciliation::query()->count());
        self::assertContains('OMS_SKU_DELTA_EXCEEDS_AUTO_LIMIT',
            collect($result['mismatches'])->pluck('reason')->all());
    }

    public function test_v2_recurring_small_confirmed_delta_can_apply_with_automatic_limits(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id,
            'product_id'=>$products[0]->id,'quantity_on_hand'=>10,'quantity_reserved'=>0]);
        $initial = $this->service($products,['SKU-A'],null,['SKU-A'],0,['SKU-A'=>10]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('xlwms.inventory_first_apply_approved_checksum', $initial->sync(false)['checksum']);
        self::assertSame('applied', $initial->sync(true)['status']);

        $next = $this->service($products,['SKU-A'],null,['SKU-A'],0,['SKU-A'=>12]);
        self::assertSame('applied', $next->sync(true)['status']);
        self::assertSame(12, WarehouseInventory::query()->where('warehouse_id',$warehouse->id)
            ->where('product_id',$products[0]->id)->value('quantity_on_hand'));
    }

    public function test_v2_auto_sync_blocks_changed_provider_sku_coverage_even_if_delta_is_small(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A', 'SKU-B']);
        foreach ($products as $p) {
            WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id,
                'product_id'=>$p->id,'quantity_on_hand'=>5,'quantity_reserved'=>0]);
        }
        $baseline = $this->service($products,['SKU-A','SKU-B'],null,['SKU-A'],0,['SKU-A'=>5]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('xlwms.inventory_first_apply_approved_checksum', $baseline->sync(false)['checksum']);
        self::assertSame('applied', $baseline->sync(true)['status']);

        $changed = $this->service($products,['SKU-A','SKU-B'],null,['SKU-A','SKU-B'],0,['SKU-A'=>5,'SKU-B'=>5]);
        $result = $changed->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertContains('OMS_STOCK_SKU_COVERAGE_OR_IDENTITY_CHANGED',
            collect($result['mismatches'])->pluck('reason')->all());
        self::assertSame(5, WarehouseInventory::query()->where('warehouse_id',$warehouse->id)
            ->where('product_id',$products[1]->id)->value('quantity_on_hand'));
    }

    public function test_v2_unobserved_erp_stock_is_preserved_but_not_allocatable(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A', 'ERP-ONLY']);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id, 'quantity_on_hand' => 10, 'quantity_reserved' => 0]);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[1]->id, 'quantity_on_hand' => 20, 'quantity_reserved' => 0]);
        $otherWarehouse = Warehouse::query()->where('code', 'US-LA')->firstOrFail();
        $otherStock = WarehouseInventory::query()->create(['warehouse_id' => $otherWarehouse->id, 'product_id' => $products[1]->id, 'quantity_on_hand' => 7, 'quantity_reserved' => 2, 'provider_available_quantity'=>5]);
        \App\Modules\Inventory\Infrastructure\UsNyStockClock::stamp($otherStock, now());
        WarehouseInventoryLot::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id, 'stock_status' => 'sellable', 'putaway_date' => '2026-10-01', 'quantity' => 10]);
        $service = $this->service($products, ['SKU-A'], null, ['SKU-A'], 0, ['SKU-A' => 10]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('xlwms.inventory_first_apply_approved_checksum', $service->sync(false)['checksum']);
        self::assertSame('applied', $service->sync(true)['status']);

        $available = app(EloquentInventoryAvailabilityReader::class)->forProductIds([$products[0]->id, $products[1]->id]);
        $covered = collect($available[$products[0]->id])->firstWhere('warehouse_id', $warehouse->id);
        $missing = collect($available[$products[1]->id])->firstWhere('warehouse_id', $warehouse->id);
        self::assertSame(10, $covered['quantity_available']);
        self::assertSame(20, $missing['quantity_on_hand']);
        self::assertNull($missing['quantity_available']);
        self::assertNotNull($missing['stock_gate_reason']);
        self::assertSame(20, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)
            ->where('product_id', $products[1]->id)->value('quantity_on_hand'));
        $other = collect($available[$products[1]->id])->firstWhere('warehouse_id', $otherWarehouse->id);
        self::assertSame(5, $other['quantity_available']);
    }

    public function test_v2_unmatched_provider_sku_prevents_partial_apply(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id,
            'product_id' => $products[0]->id, 'quantity_on_hand' => 20, 'quantity_reserved' => 0]);
        $service = $this->service($products, ['SKU-A', 'SKU-NEW'], null,
            ['SKU-A', 'SKU-NEW'], 0, ['SKU-A' => 10, 'SKU-NEW' => 5]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);

        $result = $service->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertSame(20, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)
            ->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(0, DB::table('xlwms_inventory_lot_reconciliations')->count());
    }

    public function test_us_sm_command_applies_physical_stock_without_rewriting_financial_lots(): void
    {
        [$warehouse, , $products] = $this->fixture(['Pillow-blue', 'Pillow-green', 'Pillow-grey']);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('inventory_sku_gate.enabled', true);
        $lot = WarehouseInventoryLot::query()->create([
            'warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id,
            'stock_status' => 'sellable', 'putaway_date' => '2026-01-01', 'quantity' => 30,
        ]);
        $source = $this->service($products, ['Pillow-blue', 'Pillow-green', 'Pillow-grey', 'UNKNOWN-ZERO', 'UNKNOWN-POSITIVE'],
            null, null, 0, ['Pillow-blue' => 4, 'Pillow-green' => 3, 'Pillow-grey' => 7, 'UNKNOWN-ZERO' => 0, 'UNKNOWN-POSITIVE' => 6]);
        $this->app->instance(XlwmsInventorySyncService::class, $source);
        $this->artisan('xlwms:sync-inventory', ['--apply' => true])->assertSuccessful();
        $snapshot = XlwmsInventorySnapshot::query()->where('warehouse_id', $warehouse->id)->latest('id')->firstOrFail();
        self::assertTrue($snapshot->summary['us_sm_authoritative_physical_v1']);
        self::assertSame('blocked', $snapshot->status);
        self::assertSame(2, count($snapshot->summary['us_sm_physical_quarantined_skus']));
        self::assertSame(30, $lot->fresh()->quantity);
        self::assertSame(0, XlwmsInventoryLotReconciliation::query()->count());
        foreach ([4, 3, 7] as $i => $qty) {
            $stock = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)
                ->where('product_id', $products[$i]->id)->firstOrFail();
            self::assertSame($qty, $stock->quantity_on_hand);
            self::assertSame($qty, $this->usSmAvailable($warehouse->id, $products[$i]->id));
        }
        // A malformed next source warns, preserving the last trustworthy quantity.
        $invalid = $this->service($products, ['Pillow-blue'], null, null, 5, ['Pillow-blue' => 4]);
        $this->app->instance(XlwmsInventorySyncService::class, $invalid);
        $this->artisan('xlwms:sync-inventory', ['--apply' => true])->assertFailed();
        $unverified=collect(app(EloquentInventoryAvailabilityReader::class)->forProductIds([$products[0]->id])[$products[0]->id])->firstWhere('warehouse_id',$warehouse->id);
        self::assertSame(4,$unverified['quantity_available']);
        self::assertTrue($unverified['can_auto_allocate']);
        self::assertStringContainsString('同步失败',$unverified['provider_stock_warning']);
        self::assertSame(4, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)
            ->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        // Fresh valid re-fetch reauthorizes stock, without a fictitious FIFO write.
        $this->app->instance(XlwmsInventorySyncService::class, $source);
        $this->artisan('xlwms:sync-inventory', ['--apply' => true])->assertSuccessful();
        self::assertSame(4, $this->usSmAvailable($warehouse->id, $products[0]->id));
        $this->travel(2)->hours();
        self::assertSame(4, $this->usSmAvailable($warehouse->id, $products[0]->id));
    }

    public function test_us_sm_signed_observation_uses_absolute_clock_on_non_utc_mysql(): void
    {
        $mysql = DB::connection()->getDriverName() === 'mysql';
        $original = $mysql ? DB::scalar('SELECT @@session.time_zone') : null;
        if ($mysql) DB::statement("SET time_zone = '-08:00'");
        try {
            [$warehouse, , $products] = $this->fixture(['SM-CLOCK']);
            config()->set('xlwms.lot_reconciliation_v2_enabled', true);
            config()->set('xlwms.inventory_apply_enabled', true);
            config()->set('inventory_sku_gate.enabled', true);
            $source = $this->service($products, ['SM-CLOCK'], null, null, 0, ['SM-CLOCK'=>7]);
            $this->app->instance(XlwmsInventorySyncService::class,$source);
            $this->freezeSecond();
            $this->artisan('xlwms:sync-inventory',['--apply'=>true])->assertSuccessful();
            $row = \App\Modules\Inventory\Infrastructure\UsNyStockClock::withEpoch(WarehouseInventory::query())
                ->where('warehouse_id',$warehouse->id)->where('product_id',$products[0]->id)->firstOrFail();
            self::assertTrue(\App\Modules\Inventory\Infrastructure\UsNyStockClock::fresh($row,'US-SM'));
            self::assertSame(now()->getTimestamp(),$mysql ? (int)$row->ny_stock_epoch : $row->provider_stock_synced_at->getTimestamp());
            self::assertSame(7,$this->usSmAvailable($warehouse->id,$products[0]->id));
            if ($mysql) self::assertSame('-08:00',DB::scalar('SELECT @@session.time_zone'));
            $this->travel(10)->minutes();
            $this->artisan('xlwms:sync-inventory',['--apply'=>true])->assertSuccessful();
            $row = \App\Modules\Inventory\Infrastructure\UsNyStockClock::withEpoch(WarehouseInventory::query())->whereKey($row->id)->firstOrFail();
            self::assertSame(now()->getTimestamp(),$mysql ? (int)$row->ny_stock_epoch : $row->provider_stock_synced_at->getTimestamp());
            self::assertSame(7,$this->usSmAvailable($warehouse->id,$products[0]->id));
        } finally {
            $this->travelBack();
            if ($mysql) DB::statement('SET time_zone = ?',[$original]);
        }
    }

    public function test_v2_reduces_oldest_lot_and_quarantines_missing_dates(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A', 'SKU-B', 'SKU-C', 'SKU-D']);
        foreach ($products as $product) WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity_on_hand' => 20, 'quantity_reserved' => 0]);
        $old = WarehouseInventoryLot::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[3]->id, 'stock_status' => 'sellable', 'putaway_date' => '2026-01-01', 'quantity' => 20]);
        WarehouseInventoryLot::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[3]->id, 'stock_status' => 'sellable', 'putaway_date' => '2026-02-01', 'quantity' => 5]);
        $service = $this->service($products, ['SKU-A', 'SKU-B', 'SKU-C', 'SKU-D'], null, ['SKU-A', 'SKU-B', 'SKU-C', 'SKU-D'], 0, ['SKU-A' => 5, 'SKU-B' => 3, 'SKU-C' => 8, 'SKU-D' => 10]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('xlwms.inventory_first_apply_approved_checksum', $service->sync(false)['checksum']);

        $result = $service->sync(true);

        self::assertSame('applied', $result['status']);
        self::assertSame(5, WarehouseInventoryLot::query()->findOrFail($old->id)->quantity);
        self::assertSame(5, DB::table('xlwms_inventory_unverified_ages')->where('product_id', $products[0]->id)->value('unknown_age_quantity'));
        self::assertSame(3, DB::table('xlwms_inventory_unverified_ages')->where('product_id', $products[1]->id)->value('unknown_age_quantity'));
        self::assertSame(8, DB::table('xlwms_inventory_unverified_ages')->where('product_id', $products[2]->id)->value('unknown_age_quantity'));
        self::assertSame(4, XlwmsInventoryLotReconciliation::query()->count());
        $available = app(EloquentInventoryAvailabilityReader::class)->forProductIds([$products[0]->id]);
        $unknownAgeProduct = collect($available[$products[0]->id])->firstWhere('warehouse_id', $warehouse->id);
        self::assertSame(5, $unknownAgeProduct['quantity_available']);
    }

    public function test_v2_protected_lot_blocks_every_sku_without_partial_update(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A', 'SKU-B']);
        foreach ($products as $product) WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity_on_hand' => 20, 'quantity_reserved' => 0]);
        $batch = DB::table('inventory_sync_batches')->insertGetId(['warehouse_id' => $warehouse->id, 'source_type' => 'api', 'sync_mode' => 'full', 'status' => 'confirmed', 'preview_total_rows' => 1, 'preview_unique_skus' => 1, 'created_at' => now(), 'updated_at' => now()]);
        WarehouseInventoryLot::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id, 'stock_status' => 'sellable', 'putaway_date' => '2026-01-01', 'quantity' => 20, 'sync_batch_id' => $batch]);
        $service = $this->service($products, ['SKU-A', 'SKU-B'], null, ['SKU-A', 'SKU-B'], 0, ['SKU-A' => 5, 'SKU-B' => 5]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);

        $result = $service->sync(true);

        self::assertSame('blocked', $result['status']);
        self::assertSame(20, WarehouseInventory::query()->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(20, WarehouseInventory::query()->where('product_id', $products[1]->id)->value('quantity_on_hand'));
        self::assertDatabaseHas('xlwms_inventory_snapshots', ['id' => $result['snapshot_id'], 'status' => 'blocked']);
    }

    public function test_v2_p9_capture_changes_checksum_and_refreshes_previously_cached_snapshot(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        $product = $products[0];
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id,
            'product_id' => $product->id, 'quantity_on_hand' => 10, 'quantity_reserved' => 0]);
        $lot = WarehouseInventoryLot::query()->create(['warehouse_id' => $warehouse->id,
            'product_id' => $product->id, 'stock_status' => 'sellable',
            'putaway_date' => '2026-10-26', 'quantity' => 10]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        $service = $this->service($products, ['SKU-A'], null, ['SKU-A'], 0, ['SKU-A' => 9]);

        $first = $service->sync(false);
        self::assertSame('read_only', $first['status']);
        self::assertSame($first['snapshot_id'], $service->sync(false)['snapshot_id']);

        // Historical P9 shipment: gross lot and remote OMS total remain
        // unchanged, only its separately captured consumption changes.
        $this->p9DirectConsumption($warehouse, $product, $lot, 1);
        $afterConsumption = $service->sync(false);
        self::assertNotSame($first['snapshot_id'], $afterConsumption['snapshot_id']);
        self::assertNotSame($first['checksum'], $afterConsumption['checksum']);
        self::assertSame('read_only', $afterConsumption['status']);
        self::assertSame(10, (int) $lot->fresh()->quantity);
        self::assertSame($afterConsumption['snapshot_id'], $service->sync(false)['snapshot_id']);

        // With the same OMS and local lot gross, a later ledger correction
        // also needs a NEW snapshot, which must fail closed on the mismatch.
        $consumption = WarehouseInventoryLotConsumption::query()->where('product_id', $product->id)->firstOrFail();
        $consumption->forceFill(['quantity' => 2])->save();
        $bad = $service->sync(false);
        self::assertNotSame($afterConsumption['snapshot_id'], $bad['snapshot_id']);
        self::assertSame('blocked', $bad['status']);
        self::assertContains('LOT_NET_PROVIDER_MISMATCH', array_column($bad['mismatches'], 'reason'));
        self::assertSame(10, (int) $lot->fresh()->quantity);
        self::assertSame(10, (int) WarehouseInventory::where('product_id', $product->id)->value('quantity_on_hand'));
    }

    public function test_v2_preserves_gross_p9_lot_and_consumption_when_net_matches_oms(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        $product = $products[0];
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity_on_hand' => 10, 'quantity_reserved' => 0]);
        $lot = WarehouseInventoryLot::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'stock_status' => 'sellable', 'putaway_date' => '2026-10-26', 'quantity' => 10]);
        $this->p9DirectConsumption($warehouse, $product, $lot, 1);
        $service = $this->service($products, ['SKU-A'], null, ['SKU-A'], 0, ['SKU-A' => 9]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        $preview = $service->sync(false);
        self::assertSame('read_only', $preview['status']);
        config()->set('xlwms.inventory_first_apply_approved_checksum', $preview['checksum']);
        $applied = $service->sync(true);
        self::assertSame('applied', $applied['status']);
        self::assertSame(9, (int) WarehouseInventory::query()->where('product_id', $product->id)->value('quantity_on_hand'));
        self::assertSame(10, (int) $lot->fresh()->quantity);
        self::assertSame(1, (int) WarehouseInventoryLotConsumption::query()->where('product_id', $product->id)->sum('quantity'));
        self::assertSame(0, (int) DB::table('xlwms_inventory_unverified_ages')->where('product_id', $product->id)->value('unknown_age_quantity'));
        self::assertSame('applied', $service->sync(true)['status']);
        self::assertSame(10, (int) $lot->fresh()->quantity);
        self::assertSame(1, (int) WarehouseInventoryLotConsumption::query()->where('product_id', $product->id)->sum('quantity'));
    }

    public function test_v2_p9_net_mismatch_remains_blocked_and_preserves_every_ledger(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        $product = $products[0];
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity_on_hand' => 6, 'quantity_reserved' => 0]);
        $lot = WarehouseInventoryLot::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'stock_status' => 'sellable', 'putaway_date' => '2026-10-26', 'quantity' => 6]);
        $this->p9DirectConsumption($warehouse, $product, $lot, 2);
        $service = $this->service($products, ['SKU-A'], null, ['SKU-A'], 0, ['SKU-A' => 3]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        $result = $service->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertContains('LOT_NET_PROVIDER_MISMATCH', array_column($result['mismatches'], 'reason'));
        self::assertSame(6, (int) WarehouseInventory::query()->where('product_id', $product->id)->value('quantity_on_hand'));
        self::assertSame(6, (int) $lot->fresh()->quantity);
        self::assertSame(2, (int) WarehouseInventoryLotConsumption::query()->where('product_id', $product->id)->sum('quantity'));
        self::assertSame(0, DB::table('xlwms_inventory_lot_reconciliations')->count());
    }

    public function test_v2_missing_canonical_zero_stock_row_can_be_initialized_to_zero_only(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        $service = $this->service($products, ['SKU-A'], null, ['SKU-A'], 0, ['SKU-A' => 0]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        $preview = $service->sync(false);
        self::assertSame('read_only', $preview['status']);
        self::assertSame(0, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $products[0]->id)->count());
        config()->set('xlwms.inventory_first_apply_approved_checksum', $preview['checksum']);
        self::assertSame('applied', $service->sync(true)['status']);
        self::assertSame(0, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(1, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $products[0]->id)->count());
        self::assertSame('applied', $service->sync(true)['status']);
        self::assertSame(1, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $products[0]->id)->count());
    }

    public function test_v2_unverified_zero_sku_and_missing_positive_row_still_block(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        $service = $this->service($products, ['SKU-A', 'NOT-VERIFIED'], ['SKU-A'], ['SKU-A', 'NOT-VERIFIED'], 0, ['SKU-A' => 0, 'NOT-VERIFIED' => 0]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        self::assertSame('blocked', $service->sync(true)['status']);
        self::assertSame(0, WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $products[0]->id)->count());
        // Canonical identity is not sufficient for previously absent POSITIVE stock.
        $missingPositive = $this->service($products, ['SKU-A'], null, ['SKU-A'], 0, ['SKU-A' => 5]);
        $result = $missingPositive->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertContains('ERP_INVENTORY_ROW_MISSING', array_column($result['mismatches'], 'reason'));
    }

    public function test_v2_orphan_p9_consumption_source_stays_blocked(): void
    {
        [$warehouse, , $products] = $this->fixture(['SKU-A']);
        $product = $products[0];
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity_on_hand' => 10, 'quantity_reserved' => 0]);
        $lot = WarehouseInventoryLot::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'stock_status' => 'sellable', 'putaway_date' => '2026-10-26', 'quantity' => 10]);
        $this->p9DirectConsumption($warehouse, $product, $lot, 1, (int) $lot->id + 9999);
        $service = $this->service($products, ['SKU-A'], null, ['SKU-A'], 0, ['SKU-A' => 9]);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        $result = $service->sync(true);
        self::assertSame('blocked', $result['status']);
        self::assertContains('LOT_CONSUMPTION_SOURCE_UNVERIFIED', array_column($result['mismatches'], 'reason'));
        self::assertSame(10, (int) $lot->fresh()->quantity);
    }

    private function p9DirectConsumption(Warehouse $warehouse, Product $product, WarehouseInventoryLot $lot, int $quantity, ?int $overrideLotId = null): void
    {
        $reference = uniqid('P9-NET-', true);
        $order = Order::query()->create([
            'internal_order_number' => $reference, 'erp_order_id' => $reference,
            'source_type' => 'manual_other', 'order_kind' => 'customer',
            'external_order_number' => $reference, 'order_date' => '2026-11-14',
            'order_status' => 'pending_shipment',
        ]);
        $item = $order->items()->create(['product_id' => $product->id, 'sku' => $product->sku,
            'product_summary' => $product->sku, 'quantity' => $quantity,
            'unit_price' => 0, 'line_revenue' => 0]);
        $shipment = $order->shipment()->create(['warehouse_id' => $warehouse->id,
            'shipment_status' => 'shipped', 'carrier' => 'USPS', 'shipped_at' => '2026-11-14 12:00:00']);
        WarehouseInventoryLotConsumption::query()->create([
            'shipment_id' => $shipment->id, 'order_id' => $order->id,
            'order_item_id' => $item->id, 'warehouse_id' => $warehouse->id,
            'product_id' => $product->id, 'stock_status' => 'sellable',
            'putaway_date' => $lot->putaway_date->toDateString(),
            'source_sync_batch_id' => null, 'source_inventory_lot_id' => $overrideLotId ?? $lot->id,
            'quantity' => $quantity, 'aging_months_charged' => 0,
            'unit_storage_cost_cny' => 0, 'allocated_storage_cost_cny' => 0,
            'consumed_at' => '2026-11-14 12:00:00',
            'lot_business_key' => hash('sha256', $reference.':'.$lot->id),
            'source_reference' => $reference, 'captured_at' => '2026-11-14 12:01:00',
        ]);
    }

    public function test_readonly_new_sku_gate_cannot_inherit_preexisting_legacy_v2_approval(): void
    {
        [$warehouse, , $products] = $this->fixture(['READY-GIFT']);
        $product = $products[0];
        WarehouseInventory::query()->create([
            'warehouse_id'=>$warehouse->id,'product_id'=>$product->id,
            'quantity_on_hand'=>10,'quantity_reserved'=>0,
        ]);
        WarehouseInventoryLot::query()->create([
            'warehouse_id'=>$warehouse->id,'product_id'=>$product->id,
            'stock_status'=>'sellable','putaway_date'=>'2026-09-01','quantity'=>10,
        ]);
        // Legacy V2 reconciliation was applied before SKU-level isolation
        // existed. It is not a valid first approval for the new isolated mode.
        $legacy=XlwmsInventorySnapshot::query()->create([
            'warehouse_id'=>$warehouse->id,'wh_code'=>'US-SM',
            'checksum'=>hash('sha256','LEGACY_V2_APPLIED_NO_PER_SKU_WRITE_PROOF'),
            'status'=>'applied','fetched_at'=>now(),'applied_at'=>now(),
            'provider_sku_count'=>1,'mapped_sku_count'=>1,'blocked_sku_count'=>0,
            'summary'=>['v2'=>true,'v2_applied'=>true],
        ]);
        $legacy->rows()->create([
            'provider_sku'=>'READY-GIFT','product_id'=>$product->id,
            'resolution_status'=>'matched','oms_total'=>9,'oms_available'=>9,'oms_locked'=>0,
        ]);
        config()->set('inventory_sku_gate.enabled',true);
        config()->set('xlwms.lot_reconciliation_v2_enabled',true);
        config()->set('xlwms.inventory_apply_enabled',true);
        $service=$this->service($products,['READY-GIFT','UNRECEIVED-FUTURE'],
            ['READY-GIFT'],['READY-GIFT','UNRECEIVED-FUTURE'],0,
            ['READY-GIFT'=>9,'UNRECEIVED-FUTURE'=>0]);

        $observed=$service->sync(false);
        self::assertSame('blocked',$observed['status']);
        self::assertNotSame($legacy->id,$observed['snapshot_id']);
        $row=XlwmsInventorySnapshot::findOrFail($observed['snapshot_id']);
        self::assertNull($row->applied_at);
        self::assertFalse((bool)($row->summary['sku_isolation_write_proof']??false));
        self::assertSame([],app(\App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage::class)
            ->providerAvailableByProductId($warehouse->id));
        self::assertSame(10,(int)WarehouseInventory::where('product_id',$product->id)->value('quantity_on_hand'));

        $unapproved=$service->sync(true);
        self::assertSame('blocked',$unapproved['status']);
        self::assertSame(10,(int)WarehouseInventory::where('product_id',$product->id)->value('quantity_on_hand'));
        config()->set('xlwms.inventory_first_apply_approved_checksum',$observed['checksum']);
        $authorized=$service->sync(true);
        self::assertSame('partial_applied',$authorized['status']);
        self::assertTrue(XlwmsInventorySnapshot::findOrFail($authorized['snapshot_id'])
            ->summary['sku_isolation_write_proof']);
        self::assertSame(9,(int)WarehouseInventory::where('product_id',$product->id)->value('quantity_on_hand'));
        self::assertSame(9,app(\App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage::class)
            ->providerAvailableByProductId($warehouse->id)[$product->id]);
    }

    public function test_fake_partial_applied_snapshot_without_write_proof_can_never_unlock_stock(): void
    {
        [$warehouse, , $products] = $this->fixture(['READY-GIFT']);
        $product=$products[0];
        WarehouseInventory::query()->create([
            'warehouse_id'=>$warehouse->id,'product_id'=>$product->id,
            'quantity_on_hand'=>10,'quantity_reserved'=>0,
        ]);
        config()->set('inventory_sku_gate.enabled',true);
        $fake=XlwmsInventorySnapshot::query()->create([
            'warehouse_id'=>$warehouse->id,'wh_code'=>'US-SM',
            'checksum'=>hash('sha256','READ_ONLY_INCORRECTLY_FLAGGED_AS_APPLIED'),
            'status'=>'partial_applied','fetched_at'=>now(),'applied_at'=>now(),
            'provider_sku_count'=>2,'mapped_sku_count'=>1,
            'unmatched_sku_count'=>1,'blocked_sku_count'=>1,
            'summary'=>['v2'=>true,'v2_applied'=>true,'sku_isolation'=>true,
                'applied_product_ids'=>[$product->id]],
        ]);
        $fake->rows()->create([
            'provider_sku'=>'READY-GIFT','product_id'=>$product->id,
            'resolution_status'=>'matched','oms_total'=>10,'oms_available'=>9,'oms_locked'=>1,
        ]);
        $fake->rows()->create([
            'provider_sku'=>'UNKNOWN-UNRECEIVED','product_id'=>null,
            'resolution_status'=>'unmatched','oms_total'=>0,'oms_available'=>0,'oms_locked'=>0,
        ]);
        self::assertSame([],app(\App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage::class)
            ->providerAvailableByProductId($warehouse->id));
        self::assertSame(10,(int)WarehouseInventory::where('product_id',$product->id)->value('quantity_on_hand'));
    }

    public function test_global_sku_gate_allows_healthy_sku_when_unreceived_oms_zero_sku_is_unverified(): void
    {
        [$warehouse, , $products] = $this->fixture(['READY-GIFT']);
        $ready = $products[0];
        WarehouseInventory::query()->create([
            'warehouse_id' => $warehouse->id, 'product_id' => $ready->id,
            'quantity_on_hand' => 10, 'quantity_reserved' => 0,
        ]);
        WarehouseInventoryLot::query()->create(['warehouse_id'=>$warehouse->id,
            'product_id'=>$ready->id,'stock_status'=>'sellable',
            'putaway_date'=>'2026-10-01','quantity'=>10]);
        // The zero-stock OMS SKU is a future inbound, not a verified product.
        config()->set('inventory_sku_gate.enabled', true);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        $service = $this->service($products, ['READY-GIFT', 'UNRECEIVED-FUTURE'],
            ['READY-GIFT'], ['READY-GIFT', 'UNRECEIVED-FUTURE'], 0,
            ['READY-GIFT' => 9, 'UNRECEIVED-FUTURE' => 0]);

        $preflight = $service->sync(false);
        self::assertSame('blocked', $preflight['status']);
        self::assertSame(1, $preflight['unmatched_sku_count']);
        self::assertContains('OMS_UNMATCHED_STOCK_SKUS', array_column($preflight['mismatches'], 'reason'));
        self::assertSame(10, (int) WarehouseInventory::where('product_id', $ready->id)->value('quantity_on_hand'));
        // No first-apply approval means NOTHING may write, even a healthy SKU.
        self::assertSame('blocked', $service->sync(true)['status']);
        self::assertSame(10, (int) WarehouseInventory::where('product_id', $ready->id)->value('quantity_on_hand'));
        config()->set('xlwms.inventory_first_apply_approved_checksum', $preflight['checksum']);
        $applied = $service->sync(true);
        self::assertSame('partial_applied', $applied['status']);
        self::assertSame(1, $applied['unmatched_sku_count']);
        self::assertSame(9, (int) WarehouseInventory::where('product_id', $ready->id)->value('quantity_on_hand'));
        $snapshot = XlwmsInventorySnapshot::findOrFail($applied['snapshot_id']);
        self::assertSame([$ready->id], $snapshot->summary['applied_product_ids']);
        self::assertSame('unmatched', $snapshot->rows()->where('provider_sku', 'UNRECEIVED-FUTURE')
            ->value('resolution_status'));
        self::assertSame(0, $snapshot->rows()->where('provider_sku', 'UNRECEIVED-FUTURE')
            ->value('oms_total'));
        $coverage = app(\App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage::class)
            ->providerAvailableByProductId($warehouse->id);
        self::assertSame(9, $coverage[$ready->id]);
        self::assertCount(1, $coverage);
        $row = collect(app(EloquentInventoryAvailabilityReader::class)->forProductIds([$ready->id])[$ready->id])
            ->firstWhere('warehouse_id', $warehouse->id);
        self::assertSame(9, $row['quantity_available']);
        self::assertNull($row['stock_gate_reason']);
        $reobserved = $service->sync(false);
        self::assertNotSame($applied['snapshot_id'], $reobserved['snapshot_id']);
        self::assertSame('blocked', $reobserved['status']);
        self::assertNull(XlwmsInventorySnapshot::findOrFail($reobserved['snapshot_id'])->applied_at);
        // A read-only observation cannot silently become a new provider
        // fulfillment authorization, even if the OMS values did not change.
        self::assertSame([], app(\App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage::class)
            ->providerAvailableByProductId($warehouse->id));
        $reapplied = $service->sync(true);
        self::assertSame('partial_applied', $reapplied['status']);
        self::assertTrue(XlwmsInventorySnapshot::findOrFail($reapplied['snapshot_id'])
            ->summary['sku_isolation_write_proof']);
        self::assertSame(9, app(\App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage::class)
            ->providerAvailableByProductId($warehouse->id)[$ready->id]);
    }

    public function test_global_sku_gate_quarantines_positive_unknown_without_blocking_verified_sku(): void
    {
        [$warehouse, , $products] = $this->fixture(['READY-GIFT']);
        WarehouseInventory::query()->create([
            'warehouse_id' => $warehouse->id, 'product_id' => $products[0]->id,
            'quantity_on_hand' => 8, 'quantity_reserved' => 0,
        ]);
        config()->set('inventory_sku_gate.enabled', true);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        $svc = $this->service($products, ['READY-GIFT', 'UNKNOWN-POSITIVE'],
            ['READY-GIFT'], ['READY-GIFT', 'UNKNOWN-POSITIVE'], 0,
            ['READY-GIFT' => 8, 'UNKNOWN-POSITIVE' => 10]);
        $first=$svc->sync(false);
        config()->set('xlwms.inventory_first_apply_approved_checksum',$first['checksum']);
        $result=$svc->sync(true);
        self::assertSame('partial_applied', $result['status']);
        self::assertSame(1, $result['unmatched_sku_count']);
        self::assertSame(8, (int) WarehouseInventory::where('product_id',$products[0]->id)->value('quantity_on_hand'));
        self::assertCount(1, app(\App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage::class)
            ->providerAvailableByProductId($warehouse->id));
        self::assertSame(0, WarehouseInventory::query()->where('warehouse_id',$warehouse->id)
            ->whereNotIn('product_id',[$products[0]->id])->count());
    }

    public function test_global_sku_gate_isolates_unreconciled_product_lot_from_clean_sibling_sku(): void
    {
        [$warehouse, , $products] = $this->fixture(['CLEAN', 'BROKEN']);
        foreach($products as $p) {
            WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id,
                'product_id'=>$p->id,'quantity_on_hand'=>10,'quantity_reserved'=>0]);
        }
        // A historical unidentified lot is not a reason to block CLEAN.
        WarehouseInventoryLot::query()->create(['warehouse_id'=>$warehouse->id,
            'product_id'=>$products[1]->id,'stock_status'=>'sellable',
            'putaway_date'=>null,'quantity'=>10]);
        config()->set('inventory_sku_gate.enabled',true);
        config()->set('xlwms.lot_reconciliation_v2_enabled',true);
        config()->set('xlwms.inventory_apply_enabled',true);
        $svc=$this->service($products,['CLEAN','BROKEN'],null,['CLEAN','BROKEN'],
            0,['CLEAN'=>9,'BROKEN'=>10]);
        $pre=$svc->sync(false);
        self::assertSame('blocked',$pre['status']);
        config()->set('xlwms.inventory_first_apply_approved_checksum',$pre['checksum']);
        $applied=$svc->sync(true);
        self::assertSame('partial_applied',$applied['status']);
        self::assertSame(9,(int)WarehouseInventory::query()->where('product_id',$products[0]->id)->value('quantity_on_hand'));
        self::assertSame(10,(int)WarehouseInventory::query()->where('product_id',$products[1]->id)->value('quantity_on_hand'));
        $coverage=app(\App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage::class)
            ->providerAvailableByProductId($warehouse->id);
        self::assertSame(9,$coverage[$products[0]->id]);
        self::assertArrayNotHasKey($products[1]->id,$coverage);
        self::assertContains('LEGACY_SELLABLE_LOT_DATE_MISSING',array_column($applied['mismatches'],'reason'));
    }

    public function test_global_sku_gate_does_not_allow_large_delta_of_one_sku_to_block_another(): void
    {
        [$warehouse, , $products] = $this->fixture(['SAFE', 'LARGE-DELTA']);
        foreach($products as $p) WarehouseInventory::query()->create([
            'warehouse_id'=>$warehouse->id,'product_id'=>$p->id,
            'quantity_on_hand'=>10,'quantity_reserved'=>0]);
        config()->set('inventory_sku_gate.enabled',true);
        config()->set('xlwms.lot_reconciliation_v2_enabled',true);
        config()->set('xlwms.inventory_apply_enabled',true);
        $svc=$this->service($products,['SAFE','LARGE-DELTA'],null,
            ['SAFE','LARGE-DELTA'],0,['SAFE'=>9,'LARGE-DELTA'=>1]);
        $first=$svc->sync(false);
        config()->set('xlwms.inventory_first_apply_approved_checksum',$first['checksum']);
        $res=$svc->sync(true);
        self::assertSame('partial_applied',$res['status']);
        self::assertSame(9,(int)WarehouseInventory::where('product_id',$products[0]->id)->value('quantity_on_hand'));
        self::assertSame(10,(int)WarehouseInventory::where('product_id',$products[1]->id)->value('quantity_on_hand'));
        self::assertContains('OMS_SKU_DELTA_EXCEEDS_AUTO_LIMIT',array_column($res['mismatches'],'reason'));
        $map=app(\App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage::class)
            ->providerAvailableByProductId($warehouse->id);
        self::assertArrayHasKey($products[0]->id,$map);
        self::assertArrayNotHasKey($products[1]->id,$map);
    }

    public function test_de_hannover_read_only_snapshot_never_changes_either_warehouse_inventory(): void
    {
        [$de, , $products] = $this->fixture(['DE-SKU-A'], 'DE', 'Hannover');
        $us = Warehouse::query()->where('code', 'US-SM')->firstOrFail();
        WarehouseInventory::query()->create(['warehouse_id' => $us->id, 'product_id' => $products[0]->id, 'quantity_on_hand' => 80, 'quantity_reserved' => 0]);
        WarehouseInventory::query()->create(['warehouse_id' => $de->id, 'product_id' => $products[0]->id, 'quantity_on_hand' => 3, 'quantity_reserved' => 0]);
        $service = $this->service($products, ['DE-SKU-A'], omsWarehouseCode: 'Hannover');

        $result = $service->sync(false, 'DE');

        self::assertContains($result['status'], ['read_only', 'blocked']);
        $snapshot = XlwmsInventorySnapshot::query()->findOrFail($result['snapshot_id']);
        self::assertSame((int) $de->id, (int) $snapshot->warehouse_id);
        self::assertSame(3, (int) WarehouseInventory::query()->where('warehouse_id', $de->id)->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(80, (int) WarehouseInventory::query()->where('warehouse_id', $us->id)->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        config()->set('xlwms.inventory_apply_enabled', true);
        $this->expectExceptionMessage('XLWMS_DE_INVENTORY_APPLY_NOT_AUTHORIZED');
        $service->sync(true, 'DE');
    }

    public function test_de_rejects_wrong_oms_code_before_reading_inventory(): void
    {
        [, , $products] = $this->fixture(['DE-SKU-B'], 'DE', 'US-SM');
        $service = $this->service($products, ['DE-SKU-B']);
        $this->expectExceptionMessage('OMS_DE_WAREHOUSE_CODE_MISMATCH');
        $service->sync(false, 'DE');
    }

    public function test_de_apply_requires_independent_dev_gate_and_v2_sku_isolation(): void
    {
        [$de, , $products] = $this->fixture(['DE-EXISTING'], 'DE', 'Hannover');
        WarehouseInventory::query()->create(['warehouse_id' => $de->id,
            'product_id' => $products[0]->id, 'quantity_on_hand' => 7, 'quantity_reserved' => 0]);
        $service = $this->service($products, ['DE-EXISTING'], omsWarehouseCode: 'Hannover');
        config()->set('xlwms.inventory_apply_enabled', true);

        try {
            $service->sync(true, 'DE');
            self::fail('DE apply must require its own flag');
        } catch (\RuntimeException $e) {
            self::assertSame('XLWMS_DE_INVENTORY_APPLY_NOT_AUTHORIZED', $e->getMessage());
        }
        config()->set('xlwms.de_inventory_dev_apply_enabled', true);
        self::assertTrue(app()->environment('local', 'testing'), 'Current test environment: '.app()->environment());
        self::assertTrue((bool) config('xlwms.de_inventory_dev_apply_enabled'), 'DE flag failed to set');
        try {
            $service->sync(true, 'DE');
            self::fail('V2 and SKU isolation must be mandatory');
        } catch (\RuntimeException $e) {
            self::assertSame('XLWMS_DE_REQUIRES_V2_SKU_ISOLATION', $e->getMessage());
        }
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        try {
            $service->sync(true, 'DE');
            self::fail('SKU quarantine must be mandatory');
        } catch (\RuntimeException $e) {
            self::assertSame('XLWMS_DE_REQUIRES_V2_SKU_ISOLATION', $e->getMessage());
        }
        self::assertSame(7, (int) WarehouseInventory::query()->where('warehouse_id', $de->id)
            ->where('product_id', $products[0]->id)->value('quantity_on_hand'));
    }

    public function test_de_dev_first_approved_snapshot_syncs_existing_sku_only_and_never_us_sm(): void
    {
        [$de, , $products] = $this->fixture(['DE-MATCHED'], 'DE', 'Hannover');
        $us = Warehouse::query()->where('code', 'US-SM')->firstOrFail();
        WarehouseInventory::query()->create(['warehouse_id' => $de->id,
            'product_id' => $products[0]->id, 'quantity_on_hand' => 7, 'quantity_reserved' => 0]);
        WarehouseInventory::query()->create(['warehouse_id' => $us->id,
            'product_id' => $products[0]->id, 'quantity_on_hand' => 80, 'quantity_reserved' => 0]);
        config()->set('xlwms.de_inventory_dev_apply_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('inventory_sku_gate.enabled', true);
        $service = $this->service($products, ['DE-MATCHED', 'DE-UNKNOWN'],
            ['DE-MATCHED'], ['DE-MATCHED', 'DE-UNKNOWN'], 0,
            ['DE-MATCHED' => 10, 'DE-UNKNOWN' => 4], 'Hannover');
        $preview = $service->sync(false, 'DE');
        self::assertSame('blocked', $preview['status']);
        self::assertSame(1, $preview['unmatched_sku_count']);
        self::assertSame(7, (int) WarehouseInventory::where('warehouse_id', $de->id)
            ->where('product_id', $products[0]->id)->value('quantity_on_hand'));

        self::assertSame('blocked', $service->sync(true, 'DE')['status']);
        // A US-SM approval cannot authorize DE/Hannover, even for the same digest.
        config()->set('xlwms.inventory_first_apply_approved_checksum', $preview['checksum']);
        self::assertSame('blocked', $service->sync(true, 'DE')['status']);
        config()->set('xlwms.de_inventory_first_apply_approved_checksum', $preview['checksum']);
        $applied = $service->sync(true, 'DE');
        self::assertSame('partial_applied', $applied['status']);
        self::assertSame(10, (int) WarehouseInventory::where('warehouse_id', $de->id)
            ->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(80, (int) WarehouseInventory::where('warehouse_id', $us->id)
            ->where('product_id', $products[0]->id)->value('quantity_on_hand'));
        self::assertSame(1, WarehouseInventory::where('warehouse_id', $de->id)->count());
        self::assertSame('unmatched', XlwmsInventorySnapshot::findOrFail($applied['snapshot_id'])->rows()
            ->where('provider_sku', 'DE-UNKNOWN')->value('resolution_status'));
        // The first post-apply observation has a new ERP baseline in its checksum.
        $stable = $service->sync(true, 'DE');
        self::assertSame('partial_applied', $stable['status']);
        self::assertSame($stable['snapshot_id'], $service->sync(true, 'DE')['snapshot_id']);
    }

    public function test_de_flag_never_allows_production_inventory_apply(): void
    {
        [, , $products] = $this->fixture(['DE-PROD-GUARD'], 'DE', 'Hannover');
        config()->set('xlwms.de_inventory_dev_apply_enabled', true);
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('inventory_sku_gate.enabled', true);
        $service = $this->service($products, ['DE-PROD-GUARD'], omsWarehouseCode: 'Hannover');
        $this->app->detectEnvironment(static fn (): string => 'production');
        try {
            $service->sync(true, 'DE');
            self::fail('Production must never use the Dev apply gate');
        } catch (\RuntimeException $e) {
            self::assertSame('XLWMS_DE_INVENTORY_APPLY_NOT_AUTHORIZED', $e->getMessage());
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
        }
        self::assertSame(0, WarehouseInventory::query()->where('product_id', $products[0]->id)->count());
    }

    public function test_us_ny_requires_warehouse_mapping_and_never_applies_stock(): void
    {
        [$ny, , $products] = $this->fixture(['NY-SKU-A', 'NY-SKU-B'], 'US-NY', 'US01');
        $other = Warehouse::query()->where('code', 'US-SM')->firstOrFail();
        $mapping = \App\Modules\Products\Infrastructure\Models\ProductWarehouseSku::class;
        $mapping::query()->create(['product_id' => $products[0]->id, 'warehouse_id' => $ny->id,
            'sku' => 'NY-PHYSICAL-A', 'is_active' => true, 'verified_at' => now()]);
        $mapping::query()->create(['product_id' => $products[1]->id, 'warehouse_id' => $other->id,
            'sku' => 'NY-SKU-B', 'is_active' => true, 'verified_at' => now()]);
        WarehouseInventory::query()->create(['warehouse_id' => $ny->id, 'product_id' => $products[0]->id,
            'quantity_on_hand' => 3, 'quantity_reserved' => 0]);
        $service = $this->service($products, ['NY-PHYSICAL-A', 'NY-SKU-B'], omsWarehouseCode: 'US01');
        $result = $service->sync(false, 'US-NY');
        self::assertSame(1, $result['unmatched_sku_count']);
        $snapshot = XlwmsInventorySnapshot::findOrFail($result['snapshot_id']);
        self::assertSame('matched', $snapshot->rows()->where('provider_sku', 'NY-PHYSICAL-A')->value('resolution_status'));
        self::assertSame('unmatched', $snapshot->rows()->where('provider_sku', 'NY-SKU-B')->value('resolution_status'));
        config()->set('xlwms.inventory_apply_enabled', true);
        try {
            $service->sync(true, 'US-NY');
            self::fail('NY apply must stay disabled');
        } catch (\RuntimeException $e) {
            self::assertSame('XLWMS_US_NY_APPLY_NOT_AUTHORIZED', $e->getMessage());
        }
        self::assertSame(3, (int) WarehouseInventory::where('warehouse_id', $ny->id)->value('quantity_on_hand'));
    }

    public function test_us_ny_dev_apply_needs_independent_exact_checksum_and_never_changes_other_warehouse(): void
    {
        [$ny, , $products] = $this->fixture(['NY-APPLY'], 'US-NY', 'US01');
        $other = Warehouse::query()->where('code', 'US-SM')->firstOrFail();
        \App\Modules\Products\Infrastructure\Models\ProductWarehouseSku::query()->create([
            'product_id' => $products[0]->id, 'warehouse_id' => $ny->id,
            'sku' => 'NY-PHYSICAL', 'is_active' => true, 'verified_at' => now(),
        ]);
        foreach ([[$ny, 3], [$other, 80]] as [$warehouse, $quantity]) {
            WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id,
                'product_id' => $products[0]->id, 'quantity_on_hand' => $quantity, 'quantity_reserved' => 0]);
        }
        config()->set('xlwms.inventory_apply_enabled', true);
        config()->set('xlwms.us_ny_inventory_dev_apply_enabled', true);
        config()->set('xlwms.lot_reconciliation_v2_enabled', true);
        config()->set('inventory_sku_gate.enabled', true);
        $service = $this->service($products, ['NY-PHYSICAL'], totals: ['NY-PHYSICAL' => 4], omsWarehouseCode: 'US01');
        $preview = $service->sync(false, 'US-NY');
        config()->set('xlwms.de_inventory_first_apply_approved_checksum', $preview['checksum']);
        config()->set('xlwms.inventory_first_apply_approved_checksum', $preview['checksum']);
        self::assertSame('blocked', $service->sync(true, 'US-NY')['status']);
        config()->set('xlwms.us_ny_inventory_first_apply_approved_checksum', $preview['checksum']);
        self::assertSame('applied', $service->sync(true, 'US-NY')['status']);
        self::assertSame(4, (int) WarehouseInventory::where('warehouse_id', $ny->id)->value('quantity_on_hand'));
        self::assertSame(80, (int) WarehouseInventory::where('warehouse_id', $other->id)->value('quantity_on_hand'));
        $this->app->detectEnvironment(static fn (): string => 'production');
        try {
            $this->expectExceptionMessage('XLWMS_US_NY_APPLY_NOT_AUTHORIZED');
            $service->sync(true, 'US-NY');
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
        }
    }

    public function test_us_ny_rejects_wrong_warehouse_binding(): void
    {
        [, , $products] = $this->fixture(['NY-WRONG'], 'US-NY', 'Hannover');
        $service = $this->service($products, ['NY-WRONG']);
        $this->expectExceptionMessage('OMS_US_NY_WAREHOUSE_CODE_MISMATCH');
        $service->sync(false, 'US-NY');
    }

    /** @return array{0:Warehouse,1:WarehouseOpenApiConnection,2:list<Product>} */
    private function fixture(array $skus, string $warehouseCode = 'US-SM', string $omsWarehouseCode = 'US-SM'): array
    {
        $warehouse = Warehouse::query()->where('code', $warehouseCode)->firstOrFail();
        $connection = WarehouseOpenApiConnection::query()->updateOrCreate(['warehouse_id' => $warehouse->id, 'provider' => 'xlwms'], ['app_key_encrypted' => 'KEY', 'app_secret_encrypted' => 'SECRET', 'oms_warehouse_code' => $omsWarehouseCode]);
        $products = array_map(fn (string $sku): Product => Product::query()->firstOrCreate(['sku' => $sku], ['name' => $sku]), $skus);
        return [$warehouse, $connection, $products];
    }

    private function service(array $products, array $catalogSkus, ?array $canonicalSkus = null, ?array $inventorySkus = null, int $locked = 0, array $totals = [], string $omsWarehouseCode = 'US-SM'): XlwmsInventorySyncService
    {
        $gateway = Mockery::mock(XlwmsInventoryGateway::class);
        $gateway->shouldReceive('productPage')->andReturnUsing(fn (): array => ['code' => 200, 'data' => ['records' => array_map(fn (string $sku): array => ['sku' => $sku, 'productName' => $sku], $catalogSkus), 'total' => count($catalogSkus), 'page' => 1, 'pageSize' => 10, 'pages' => 1], 'msg' => 'OK']);
        $gateway->shouldReceive('integratedInventoryPage')->andReturnUsing(function (WarehouseOpenApiConnection $connection, array $request) use ($catalogSkus, $inventorySkus, $locked, $totals, $omsWarehouseCode): array {
            self::assertSame($connection->oms_warehouse_code, $request['whCodeList'] ?? null);
            self::assertArrayNotHasKey('whCode', $request);
            self::assertSame(0, $request['stockType'] ?? null);
            $records = [];
            foreach (($inventorySkus ?? $catalogSkus) as $index => $sku) { $total = $totals[$sku] ?? ($index === 0 ? 10 : 5); $records[] = ['sku' => $sku, 'whCode' => $omsWarehouseCode, 'stockType' => 0, 'productTotalAmount' => $total, 'productStockDtl' => ['availableAmount' => $total - $locked, 'lockAmount' => $locked, 'transportAmount' => 0]]; }
            return ['code' => 200, 'data' => ['records' => $records, 'total' => count($records), 'page' => 1, 'pageSize' => 10, 'pages' => 1], 'msg' => 'OK'];
        });
        $resolver = $this->app->make(VerifiedOmsProductIdentityResolver::class);
        $audit = Mockery::mock(AuditRecorder::class);
        $audit->shouldReceive('record')->zeroOrMoreTimes();
        $this->app->instance(AuditRecorder::class, $audit);
        return new XlwmsInventorySyncService($gateway, $resolver, new XlwmsInventoryPageParser(), $this->app->make(AuditRecorder::class));
    }
}
