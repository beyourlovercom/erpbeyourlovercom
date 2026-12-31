<?php

namespace Tests\Feature\Logistics;

use App\Models\User;
use App\Modules\Inventory\Application\InventoryBatchSyncService;
use App\Modules\Inventory\Application\Sync\NormalizedRow;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\AutoExactWarehouseSkuMapping;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AutoExactWarehouseSkuMappingTest extends TestCase
{
    use RefreshDatabase;

    private function warehouse(string $code): Warehouse
    {
        return Warehouse::query()->updateOrCreate(['code' => $code], [
            'name' => $code, 'slug' => strtolower($code), 'type' => 'warehouse',
            'is_active' => true, 'priority' => 1,
        ]);
    }

    private function product(string $sku): Product
    {
        return Product::query()->create(['sku' => $sku, 'name' => $sku, 'is_active' => false]);
    }

    public function test_matching_is_scoped_idempotent_and_does_not_invent_inventory(): void
    {
        config()->set('warehouse_final_sku.require_verified_mapping', true);
        config()->set('warehouse_final_sku.auto_exact_mapping_enabled', true);
        $service = app(AutoExactWarehouseSkuMapping::class);
        $de = $this->warehouse('DE');
        $ca = $this->warehouse('CA');
        $product = $this->product('SF036C');
        self::assertSame(1, $service->reconcile($de, ['sf036c', 'unknown'], 'Signed fixture'));
        self::assertSame(0, $service->reconcile($de, ['sf036c'], 'Signed fixture'));
        self::assertSame('sf036c', app(WarehouseFinalSkuResolver::class)->expected($product->id, $de->id));
        self::assertNull(app(WarehouseFinalSkuResolver::class)->expected($product->id, $ca->id));
        self::assertFalse($product->fresh()->is_active);
        $this->assertDatabaseMissing('warehouse_inventory', ['warehouse_id' => $de->id, 'product_id' => $product->id]);
        self::assertSame(1, $service->reconcile($ca, ['SF036C'], 'Signed fixture'));
        self::assertSame(2, ProductWarehouseSku::query()->where('product_id', $product->id)->count());
    }

    public function test_preserves_aliases_deactivations_and_conflicts(): void
    {
        config()->set('warehouse_final_sku.require_verified_mapping', true);
        config()->set('warehouse_final_sku.auto_exact_mapping_enabled', true);
        $service = app(AutoExactWarehouseSkuMapping::class);
        $de = $this->warehouse('DE');
        $alias = $this->product('MF414A');
        $conflict = $this->product('MF414');
        $disabled = $this->product('DISABLED');
        $ambiguous = $this->product('AMBIGUOUS');
        ProductWarehouseSku::query()->create(['product_id' => $alias->id, 'warehouse_id' => $de->id,
            'sku' => 'MF414', 'is_active' => true, 'verified_at' => now()]);
        ProductWarehouseSku::query()->create(['product_id' => $disabled->id, 'warehouse_id' => $de->id,
            'sku' => 'DISABLED', 'is_active' => false, 'verified_at' => null]);
        self::assertSame(0, $service->reconcile($de, ['MF414', 'MF414A', 'DISABLED', 'AMBIGUOUS', 'ambiguous', 'gift'], 'Signed fixture'));
        self::assertSame('MF414', app(WarehouseFinalSkuResolver::class)->expected($alias->id, $de->id));
        self::assertNull(app(WarehouseFinalSkuResolver::class)->expected($conflict->id, $de->id));
        self::assertNull(app(WarehouseFinalSkuResolver::class)->expected($disabled->id, $de->id));
        self::assertNull(app(WarehouseFinalSkuResolver::class)->expected($ambiguous->id, $de->id));
        self::assertSame(2, ProductWarehouseSku::query()->where('warehouse_id', $de->id)->count());
    }

    public function test_cached_catalogue_matches_new_product_without_inventing_stock(): void
    {
        config(['warehouse_final_sku.require_verified_mapping' => true, 'warehouse_final_sku.auto_exact_mapping_enabled' => true]);
        $service = app(AutoExactWarehouseSkuMapping::class);
        $de = $this->warehouse('DE');
        $ca = $this->warehouse('CA');
        $service->observe($de, ['NEW-KNOWN'], 'Signed fixture DE');
        $service->observe($ca, ['NEW-KNOWN'], 'Signed fixture CA');
        $p = $this->product('NEW-KNOWN');
        self::assertSame('NEW-KNOWN', app(WarehouseFinalSkuResolver::class)->expected($p->id, $de->id));
        self::assertSame('NEW-KNOWN', app(WarehouseFinalSkuResolver::class)->expected($p->id, $ca->id));
        $this->assertDatabaseMissing('warehouse_inventory', ['product_id' => $p->id]);
    }

    public function test_manual_warehouse_preview_does_not_create_mapping_until_confirmation(): void
    {
        config(['warehouse_final_sku.require_verified_mapping' => true, 'warehouse_final_sku.auto_exact_mapping_enabled' => true]);
        $w = $this->warehouse('US-AMZ');
        $p = $this->product('MANUAL-SKU');
        $actor = User::factory()->create();
        $row = new NormalizedRow(1, 'MANUAL-SKU', 'sellable', null, null, 2);
        $svc = app(InventoryBatchSyncService::class);
        $batch = $svc->preview($w, [$row], 'xlsx', 'partial', 'fixture.xlsx', null, $actor);
        self::assertSame(1, $batch->preview_warning_rows);
        self::assertSame(0, $batch->preview_error_rows);
        // Manual Amazon may use the exact ERP canonical SKU, but that is not a provider mapping.
        self::assertNull(app(WarehouseFinalSkuResolver::class)->mapped($p->id, $w->id));
        self::assertSame('MANUAL-SKU', app(WarehouseFinalSkuResolver::class)->expected($p->id, $w->id));
        $svc->confirm($batch, $actor);
        self::assertSame('MANUAL-SKU', app(WarehouseFinalSkuResolver::class)->mapped($p->id, $w->id));
        $this->assertDatabaseHas('warehouse_inventory', ['product_id' => $p->id, 'warehouse_id' => $w->id, 'quantity_on_hand' => 2]);
    }

    public function test_manual_confirmed_source_before_product_creation_does_not_replay_skipped_stock(): void
    {
        config(['warehouse_final_sku.require_verified_mapping' => true, 'warehouse_final_sku.auto_exact_mapping_enabled' => true]);
        $w = $this->warehouse('TINGON');
        $this->product('KNOWN-MANUAL');
        $actor = User::factory()->create();
        $svc = app(InventoryBatchSyncService::class);
        $rows = [
            new NormalizedRow(1, 'KNOWN-MANUAL', 'sellable', null, null, 2),
            new NormalizedRow(2, 'LATER-MANUAL', 'sellable', null, null, 9),
            new NormalizedRow(3, 'BAD-MANUAL', 'sellable', null, null, -1),
        ];
        $batch = $svc->preview($w, $rows, 'xlsx', 'partial', 'fixture.xlsx', null, $actor);
        $this->assertDatabaseHas('inventory_sync_rows', ['sync_batch_id' => $batch->id, 'raw_sku' => 'BAD-MANUAL', 'raw_quantity' => '-1', 'quantity' => null, 'validation_status' => 'error']);
        $before = $this->product('UNCONFIRMED-ONLY');
        self::assertNull(app(WarehouseFinalSkuResolver::class)->expected($before->id, $w->id));
        $svc->confirm($batch, $actor);
        $p = $this->product('LATER-MANUAL');
        $bad = $this->product('BAD-MANUAL');
        self::assertSame('LATER-MANUAL', app(WarehouseFinalSkuResolver::class)->expected($p->id, $w->id));
        self::assertNull(app(WarehouseFinalSkuResolver::class)->expected($bad->id, $w->id));
        $this->assertDatabaseMissing('warehouse_inventory', ['product_id' => $p->id, 'warehouse_id' => $w->id]);
    }

    public function test_new_product_is_matched_on_next_provider_read_and_flag_is_off_by_default(): void
    {
        config()->set('warehouse_final_sku.require_verified_mapping', true);
        $de = $this->warehouse('DE');
        $service = app(AutoExactWarehouseSkuMapping::class);
        self::assertSame(0, $service->reconcile($de, ['NEW-SKU'], 'Signed fixture'));
        $product = $this->product('NEW-SKU');
        self::assertSame(0, $service->reconcile($de, ['NEW-SKU'], 'Signed fixture'));
        config()->set('warehouse_final_sku.auto_exact_mapping_enabled', true);
        self::assertSame(1, $service->reconcile($de, ['NEW-SKU'], 'Signed fixture'));
        self::assertSame('NEW-SKU', app(WarehouseFinalSkuResolver::class)->expected($product->id, $de->id));
    }
}
