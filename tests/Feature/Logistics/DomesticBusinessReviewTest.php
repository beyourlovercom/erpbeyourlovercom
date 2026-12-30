<?php

namespace Tests\Feature\Logistics;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Identity\Application\RolePreset;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\Domestic\DomesticCarrierDefaults;
use App\Modules\Logistics\Application\LogisticsStatusSummary;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Application\OrderSourceType;
use App\Modules\Orders\Application\OrderStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DomesticBusinessReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_copies_only_exact_published_storefront_product_links(): void
    {
        $this->withoutVite();
        config()->set('services.woocommerce.url', 'https://www.beyourlover.com');
        config()->set('services.woocommerce.connection_key', 'beyourlover.com');
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $order = $this->order();
        foreach ([
            ['LINK-A', 'product', 'publish', null, 'https://www.beyourlover.com/lippy/'],
            ['LINK-B', 'product', 'publish', 'LINK-B', 'https://www.beyourlover.com/rugos/'],
            ['LINK-VARIANT', 'variation', 'publish', null, 'https://www.beyourlover.com/parent/'],
            ['LINK-DRAFT', 'product', 'draft', null, 'https://www.beyourlover.com/draft/'],
            ['LINK-OTHER', 'product', 'publish', 'OTHER-SKU', 'https://www.beyourlover.com/other/'],
            ['LINK-ADMIN', 'product', 'publish', null, 'https://www.beyourlover.com/wp-admin/edit.php'],
            ['LINK-EXTERNAL', 'product', 'publish', null, 'https://example.com/product/'],
        ] as $i => [$sku, $type, $status, $providerSku, $url]) {
            $product = Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>$sku,'name'=>$sku]);
            $remote = (string) (10000 + $i);
            DB::table('product_external_references')->insert(['product_id'=>$product->id,'provider'=>'woocommerce',
                'connection_key'=>'beyourlover.com','reference_type'=>$type,'reference'=>$remote]);
            DB::table('product_provider_snapshots')->insert(['product_id'=>$product->id,'provider'=>'woocommerce',
                'connection_key'=>'beyourlover.com','remote_product_id'=>$remote,'provider_sku'=>$providerSku,
                'provider_status'=>$status,'permalink'=>$url,'payload_hash'=>str_repeat('a',64)]);
            $order->items()->create(['sku'=>$sku,'product_summary'=>$sku,'quantity'=>1,'unit_price'=>'1.00','line_revenue'=>'1.00']);
        }
        $before = $order->items()->get()->toArray();
        $this->actingAs($actor)->get('/logistics/china?view=review')->assertOk()->assertInertia(
            fn ($page) => $page->where('rows.total',1)->where('rows.data.0.items',function ($items) {
                $bySku = collect($items)->keyBy('sku');
                return $bySku['LINK-A']['sales_url']==='https://www.beyourlover.com/lippy/'
                    && $bySku['LINK-B']['sales_url']==='https://www.beyourlover.com/rugos/'
                    && collect(['LINK-VARIANT','LINK-DRAFT','LINK-OTHER','LINK-ADMIN','LINK-EXTERNAL','REVIEW-TEST'])
                        ->every(fn ($sku) => $bySku[$sku]['sales_url']===null);
            })
        );
        $this->assertSame($before,$order->items()->get()->toArray());
    }

    public function test_order_field_registry_uses_same_catalog_and_preserves_domestic_queue(): void
    {
        $this->withoutVite();
        config()->set('order_field_registry.pilot',true);
        $actor=$this->userWith(['orders.view','logistics.view','domestic.review']);
        $order=$this->order();
        $order->forceFill(['order_note'=>'Synthetic domestic note'])->save();
        $this->actingAs($actor)->get('/orders?order_fields=of__orders__order_note')->assertOk();
        $master=null;
        $this->get('/orders')->assertInertia(function ($page) use (&$master){$page->where('orderFields.catalog',function ($catalog) use (&$master){$master=$catalog->all();return true;});});
        $response=$this->get('/logistics/china?view=review&order_fields=of__orders__order_note')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('rows.total',1)->where('orderFields.catalog',$master)
                ->where('orderFields.values.'.$order->id.'.of__orders__order_note','Synthetic domestic note'));
    }

    public function test_pending_mixed_order_has_persistent_liquid_flag_and_material_name_from_sku_fallback(): void
    {
        $this->withoutVite();
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $product = Product::create([
            'source_type' => 'manual', 'product_type' => 'simple',
            'sku' => 'BY489A', 'name' => 'Liquid Product',
            'has_liquid' => true, 'material_full_name' => 'BEYOURLOVER  35毫升软管润滑油',
            'barcode_69' => '0697729139053',
        ]);
        $order = $this->order();
        $order->items()->create([
            'sku' => 'BY489A', 'product_summary' => 'Liquid tube',
            'quantity' => 1, 'unit_price' => '10.00', 'line_revenue' => '10.00',
        ]);
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/approve')->assertRedirect();
        $this->get('/logistics/china?view=pending')->assertOk()->assertInertia(
            fn ($page) => $page->component('Logistics/Domestic/Index')
                ->where('rows.total', 1)
                ->where('rows.data.0.has_liquid', true)
                ->where('rows.data.0.liquid_skus.0', 'BY489A')
                ->where('rows.data.0.items', fn ($items) => collect($items)
                    ->contains(fn ($item) => $item['sku'] === 'BY489A'
                        && $item['has_liquid'] === true
                        && $item['material_full_name'] === $product->material_full_name
                        && $item['sku_display'] === 'BY489A'
                        && $item['barcode_69'] === '0697729139053')
                    && collect($items)->contains(fn ($item) => $item['has_liquid'] === false && $item['barcode_69'] === null))
        );
    }

    public function test_domestic_grid_barcode_is_read_only_and_never_uses_mismatched_product(): void
    {
        $this->withoutVite();
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $product = Product::create(['source_type'=>'manual','product_type'=>'simple',
            'sku'=>'BARCODE-EXACT','name'=>'Barcode Test','barcode_69'=>'0697729139053']);
        $order = $this->order();
        $order->items()->create(['product_id'=>$product->id,'sku'=>'BARCODE-EXACT','quantity'=>2,
            'product_summary'=>'Correct','unit_price'=>'1.00','line_revenue'=>'2.00']);
        $order->items()->create(['product_id'=>$product->id,'sku'=>'DIFFERENT-SKU','quantity'=>1,
            'product_summary'=>'Mismatch','unit_price'=>'1.00','line_revenue'=>'1.00']);
        $order->items()->create(['sku'=>'gift','quantity'=>1,'product_summary'=>'Unresolved gift',
            'unit_price'=>'0.00','line_revenue'=>'0.00']);
        $before = $order->items()->get()->toArray();
        $this->actingAs($actor)->get('/logistics/china?view=review')->assertOk()->assertInertia(
            fn ($page) => $page->where('rows.total',1)->where('rows.data.0.items', function ($items) {
                $bySku=collect($items)->keyBy('sku');
                return $bySku['BARCODE-EXACT']['barcode_69']==='0697729139053'
                    && $bySku['DIFFERENT-SKU']['barcode_69']===null
                    && $bySku['REVIEW-TEST']['barcode_69']===null
                    && $bySku['实际礼品SKU未登记']['barcode_69']===null;
            })
        );
        $this->assertSame($before, $order->items()->get()->toArray());
    }

    public function test_review_split_child_uses_parent_payment_date_in_real_inertia_response(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $root = $this->order();
        $root->forceFill(['source_type' => OrderSourceType::WooCommerce])->save();
        $root->financials()->create(['paid_at' => '2026-10-18 12:00:00', 'provider_order_total' => '145.68', 'currency' => 'EUR']);
        $root->shipment()->delete();
        $child = Order::query()->create([
            'fulfillment_parent_id' => $root->id,
            'fulfillment_suffix' => 'A',
            'fulfillment_role' => 'original',
            'erp_order_id' => $root->erp_order_id.'A',
            'internal_order_number' => 'FULF-'.$root->id.'-A',
            'source_type' => OrderSourceType::ManualOther,
            'order_kind' => OrderKind::FulfillmentDerived,
            'order_date' => '2026-11-09',
            'order_status' => OrderStatus::PendingShipment,
            'currency' => 'USD',
        ]);
        $factory = Warehouse::query()->where('code', 'FACTORY')->firstOrFail();
        $child->shipment()->create(['warehouse_id' => $factory->id, 'shipment_status' => 'pending']);
        $child->items()->create(['product_summary' => 'Split test SKU', 'sku' => 'SPLIT-DATE', 'quantity' => 2, 'unit_price' => '0.00', 'line_revenue' => '0.00']);
        $this->actingAs($actor)->get('/logistics/china?view=review')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Logistics/Domestic/Index')
                ->where('rows.total', 1)
                ->where('rows.data.0.paid_date', '10-18')
                ->where('rows.data.0.paid_date_source', '母订单支付日期')
                ->where('rows.data.0.amount', '145.68')
                ->where('rows.data.0.amount_currency', 'EUR')
                ->where('rows.data.0.amount_source', '母订单总金额 · 分仓不重复计收'));
        $this->assertNull($child->financials, 'split fulfillment never invents its own payment fact');
    }

    public function test_r4_bulk_review_reuses_original_domestic_gates_and_reports_mixed_rows(): void
    {
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $first = $this->order();
        $second = $this->order();
        $this->actingAs($actor)->postJson('/logistics/china/batch-review', [
            'order_ids' => [$first->id, $second->id, 987654321],
            'action' => 'stockout',
        ])->assertOk()->assertJsonPath('success_count', 2)
            ->assertJsonPath('failed_count', 1);
        $this->assertDatabaseHas('orders', ['id' => $first->id, 'workflow_status' => 'out_of_stock']);
        $this->assertDatabaseHas('orders', ['id' => $second->id, 'workflow_status' => 'out_of_stock']);
        $this->actingAs($actor)->postJson('/logistics/china/batch-review', [
            'order_ids' => [$first->id, $second->id],
            'action' => 'restock',
        ])->assertOk()->assertJsonPath('success_count', 2);
        $this->actingAs($actor)->postJson('/logistics/china/batch-review', [
            'order_ids' => [$first->id],
            'action' => 'reject', 'reason' => 'a',
        ])->assertUnprocessable();
        $unauthorized = $this->userWith(['logistics.view']);
        $this->actingAs($unauthorized)->postJson('/logistics/china/batch-review', [
            'order_ids' => [$first->id], 'action' => 'approve',
        ])->assertForbidden();
    }

    public function test_manual_domestic_stockout_syncs_marker_and_legacy_restock_does_not_invent_approval(): void
    {
        $actor = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate', 'domestic.review']);
        $order = $this->order();
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'out_of_stock', 'expected_workflow_revision' => 0,
        ])->assertOk()->assertJsonPath('workflow_status.code', 'out_of_stock');
        $this->assertDatabaseHas('order_operational_markers', ['order_id' => $order->id, 'marker' => 'domestic_stockout']);
        $this->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'resolve_stockout', 'expected_workflow_revision' => $order->fresh()->workflow_revision,
        ])->assertOk()->assertJsonPath('workflow_status.code', 'sending');
        $legacy = $this->order();
        $legacy->forceFill(['workflow_status' => 'out_of_stock'])->save();
        $this->patchJson('/orders/'.$legacy->id.'/workflow-status', [
            'workflow_status' => 'resolve_stockout', 'expected_workflow_revision' => 0,
        ])->assertOk()->assertJsonPath('workflow_status.code', 'pending_review');
        $this->assertDatabaseMissing('order_operational_markers', ['order_id' => $legacy->id, 'marker' => 'domestic_reviewed']);
    }

    public function test_stockout_return_to_allocation_is_not_a_business_rejection(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $order = $this->order();
        $warehouse = $order->shipment->warehouse_id;
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/stockout')->assertRedirect();
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/return-allocation')->assertRedirect();
        $order->refresh();
        $this->assertNull($order->shipment->warehouse_id);
        $this->assertNotEquals($warehouse, $order->shipment->warehouse_id);
        $this->assertNull($order->workflow_status);
        $this->assertNull($order->domestic_reject_reason);
        $this->assertDatabaseMissing('order_operational_markers', ['order_id' => $order->id, 'marker' => 'domestic_stockout']);
        $this->actingAs($actor)->get('/logistics/wait-stock')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Logistics/FulfillmentAllocation')
                ->where('orders.total', 1));
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/return-allocation')->assertStatus(409);
    }

    public function test_bulk_stockout_return_to_allocation_isolates_bad_rows(): void
    {
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $first = $this->order();
        $second = $this->order();
        $this->actingAs($actor)->post('/logistics/china/orders/'.$first->id.'/stockout')->assertRedirect();
        $this->actingAs($actor)->postJson('/logistics/china/batch-review', [
            'order_ids' => [$first->id, $second->id], 'action' => 'return_allocation',
        ])->assertOk()->assertJsonPath('success_count', 1)->assertJsonPath('failed_count', 1);
        $this->assertNull($first->fresh()->shipment->warehouse_id);
        $this->assertNotNull($second->fresh()->shipment->warehouse_id);
    }

    public function test_stockout_goes_to_own_tab_and_approval_returns_to_pending(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $order = $this->order();

        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/stockout')->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'workflow_status' => 'out_of_stock']);
        $this->assertDatabaseMissing('order_operational_markers', [
            'order_id' => $order->id, 'marker' => 'domestic_reviewed',
        ]);
        $this->actingAs($actor)->get('/logistics/china?view=stockout')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Logistics/Domestic/Index')
                ->where('viewCounts.stockout', 1)->where('viewCounts.pending', 0));

        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/approve')->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'workflow_status' => 'sending']);
        $this->assertDatabaseHas('order_operational_markers', [
            'order_id' => $order->id, 'marker' => 'domestic_reviewed',
        ]);
        $this->actingAs($actor)->get('/logistics/china?view=pending')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Logistics/Domestic/Index')
                ->where('viewCounts.stockout', 0)->where('viewCounts.pending', 1));
    }

    public function test_derived_factory_auxiliary_stockout_uses_domestic_business_workflow(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $actor = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'domestic.review']);
        $root = $this->order();
        $root->shipment()->delete();
        $child = Order::query()->create([
            'fulfillment_parent_id' => $root->id, 'fulfillment_suffix' => 'A', 'fulfillment_role' => 'original',
            'erp_order_id' => $root->erp_order_id.'A', 'internal_order_number' => 'AUX-'.$root->id,
            'source_type' => OrderSourceType::ManualOther, 'order_kind' => OrderKind::FulfillmentDerived,
            'order_date' => '2026-11-10', 'order_status' => OrderStatus::PendingShipment, 'currency' => 'USD',
        ]);
        $child->shipment()->create([
            'warehouse_id' => Warehouse::query()->where('code', 'FACTORY')->firstOrFail()->id,
            'shipment_status' => 'pending',
        ]);

        $this->actingAs($actor)->get('/customers/orders/'.$child->id)->assertOk()->assertInertia(
            fn ($page) => $page->component('Orders/Show')
                ->where('canMarkOperational', false)
                ->where('isDomesticFactory', true)
                ->where('canMarkDomesticStockout', true)
        );
        // Direct/legacy marker URL must also use the canonical domestic review gate.
        $this->actingAs($actor)->post('/orders/'.$child->id.'/operational-markers/stockout', [
            'active' => true,
        ])->assertRedirect()->assertSessionHas('success', '已标记缺货，订单进入国内「缺货单」。');

        $this->assertDatabaseHas('orders', [
            'id' => $child->id, 'workflow_status' => 'out_of_stock',
        ]);
        $this->assertDatabaseHas('order_operational_markers', [
            'order_id' => $child->id, 'marker' => 'domestic_stockout', 'marked_by' => $actor->id,
        ]);
        $this->assertDatabaseMissing('order_operational_markers', [
            'order_id' => $child->id, 'marker' => 'stockout',
        ]);
        $this->assertDatabaseMissing('order_operational_markers', [
            'order_id' => $child->id, 'marker' => 'domestic_reviewed',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $child->id, 'shipment_status' => 'pending', 'tracking_number' => null, 'shipped_at' => null,
        ]);
        $this->actingAs($actor)->get('/logistics/china?view=stockout')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Logistics/Domestic/Index')
                ->where('viewCounts.stockout', 1)->where('viewCounts.pending', 0));

        // Do not let a second click silently clear the fulfillment shortage gate.
        $this->actingAs($actor)->post('/orders/'.$child->id.'/operational-markers/stockout', [
            'active' => false,
        ])->assertStatus(409);
        $this->actingAs($actor)->post('/logistics/china/orders/'.$child->id.'/restock')
            ->assertRedirect('/logistics/china?view=pending');
        $this->actingAs($actor)->get('/logistics/china?view=pending')->assertInertia(
            fn ($page) => $page->where('viewCounts.pending', 1)->where('viewCounts.stockout', 0)
        );
    }

    public function test_factory_auxiliary_stockout_permission_and_shipment_gate_remain_enforced(): void
    {
        $order = $this->order();
        $editor = $this->userWith(['orders.view', 'orders.edit']);
        $reviewer = $this->userWith(['orders.view', 'orders.edit', 'domestic.review']);
        $this->actingAs($editor)->post('/orders/'.$order->id.'/operational-markers/stockout', [
            'active' => true,
        ])->assertForbidden();
        $this->assertDatabaseMissing('order_operational_markers', [
            'order_id' => $order->id, 'marker' => 'domestic_stockout',
        ]);
        $order->shipment()->update(['shipment_status' => 'shipped', 'shipped_at' => now(), 'tracking_number' => 'LIVE-GATE-1']);
        $this->actingAs($reviewer)->post('/orders/'.$order->id.'/operational-markers/stockout', [
            'active' => true,
        ])->assertStatus(409);
        $this->assertDatabaseMissing('order_operational_markers', [
            'order_id' => $order->id, 'marker' => 'domestic_stockout',
        ]);
    }

    public function test_overseas_stockout_requires_review_authority_and_never_creates_a_cosmetic_marker(): void
    {
        $order = $this->order();
        $order->shipment()->update(['warehouse_id' => Warehouse::query()->where('code', 'US-LA')->firstOrFail()->id]);
        $editor = $this->userWith(['orders.view', 'orders.edit']);
        $this->actingAs($editor)->post('/orders/'.$order->id.'/operational-markers/stockout', [
            'active' => true,
        ])->assertForbidden();
        $this->assertDatabaseMissing('order_operational_markers', [
            'order_id' => $order->id, 'marker' => 'stockout',
        ]);
        self::assertNull($order->fresh()->workflow_status);
        $reviewer = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        $this->actingAs($reviewer)->post('/orders/'.$order->id.'/operational-markers/stockout', [
            'active' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id, 'status' => 'stockout',
        ]);
        $this->assertDatabaseMissing('order_operational_markers', [
            'order_id' => $order->id, 'marker' => 'stockout',
        ]);
    }

    public function test_restock_moves_only_out_of_stock_order_into_pending_without_shipping(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $order = $this->order();

        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/stockout')->assertRedirect();
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/restock')
            ->assertRedirect('/logistics/china?view=pending')
            ->assertSessionHas('success', '已确认到货，订单已进入待发货。');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'workflow_status' => 'sending', 'order_status' => 'pending_shipment']);
        $this->assertDatabaseMissing('order_operational_markers', ['order_id' => $order->id, 'marker' => 'domestic_stockout']);
        $this->assertDatabaseHas('order_operational_markers', ['order_id' => $order->id, 'marker' => 'domestic_reviewed', 'marked_by' => $actor->id]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending', 'tracking_number' => null, 'shipped_at' => null,
        ]);
        $this->assertDatabaseHas('audit_records', [
            'entity_id' => $order->id, 'action' => 'domestic.review_restock',
        ]);
        $this->actingAs($actor)->get('/logistics/china?view=pending')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Logistics/Domestic/Index')
                ->where('viewCounts.stockout', 0)->where('viewCounts.pending', 1)
                ->where('rows.data.0.order_id', $order->id));
    }

    public function test_restock_requires_business_permission_and_actual_stockout_state(): void
    {
        $order = $this->order();
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $logisticsOnly = $this->userWith(['logistics.view', 'logistics.operate']);

        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/restock')->assertStatus(409);
        $this->assertDatabaseMissing('order_operational_markers', ['order_id' => $order->id, 'marker' => 'domestic_reviewed']);
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/stockout')->assertRedirect();
        $this->actingAs($logisticsOnly)->post('/logistics/china/orders/'.$order->id.'/restock')->assertForbidden();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'workflow_status' => 'out_of_stock']);
        $this->assertDatabaseHas('order_operational_markers', ['order_id' => $order->id, 'marker' => 'domestic_stockout']);
    }

    public function test_approval_persists_existing_country_default_without_manual_confirmation(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $reviewer = $this->userWith(['domestic.review', 'logistics.view']);
        $order = $this->order();
        $order->shipment()->update([
            'carrier' => '4PX', 'service' => 'SD经济挂号-带电',
            'carrier_selection_source' => 'automatic',
        ]);
        self::assertNotNull(app(DomesticCarrierDefaults::class)->recommended($order));
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$order->id.'/approve')
            ->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'carrier' => '4PX', 'service' => 'SD经济挂号-带电',
            'carrier_selection_source' => 'automatic', 'shipment_status' => 'pending',
        ]);
        $this->actingAs($reviewer)->get('/logistics/china?view=pending')->assertInertia(
            fn ($page) => $page->where('rows.total', 1)
                ->where('rows.data.0.carrier', '4PX')
                ->where('rows.data.0.service', 'SD经济挂号-带电')
                ->where('rows.data.0.carrier_ready', true)
        );
    }

    public function test_factory_country_override_selects_weship_and_preserves_staff_choice(): void
    {
        $reviewer = $this->userWith(['domestic.review', 'logistics.view']);
        $mexico = $this->order();
        $mexico->address()->update(['country' => 'MX']);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$mexico->id.'/approve')->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $mexico->id, 'carrier' => 'Weship', 'service' => 'Standard',
            'carrier_selection_source' => 'automatic', 'shipment_status' => 'pending',
        ]);

        $custom = $this->order();
        $custom->address()->update(['country' => 'MX']);
        $custom->shipment()->update([
            'carrier' => '4PX', 'service' => 'SD标准挂号-带电', 'carrier_selection_source' => 'manual',
        ]);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$custom->id.'/approve')->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $custom->id, 'carrier' => '4PX', 'service' => 'SD标准挂号-带电',
            'carrier_selection_source' => 'manual',
        ]);
    }

    public function test_country_rules_apply_to_new_approval_and_targeted_pending_correction(): void
    {
        $reviewer = $this->userWith(['domestic.review', 'logistics.view']);
        $hk = $this->order();
        $hk->address()->update(['country' => 'HK']);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$hk->id.'/approve')->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $hk->id, 'carrier' => 'SF Express', 'carrier_selection_source' => 'automatic',
        ]);
        $hk->shipment()->update(['carrier' => '4PX', 'service' => 'SD经济挂号-带电']);
        $mo = $this->order();
        $mo->address()->update(['country' => 'MO']);
        $mo->shipment()->update([
            'carrier' => '4PX', 'service' => 'SD标准挂号-带电', 'carrier_selection_source' => 'manual',
        ]);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$mo->id.'/approve')->assertRedirect();
        $other = $this->order();
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$other->id.'/approve')->assertRedirect();
        $other->shipment()->update(['carrier' => null, 'service' => null, 'carrier_service_id' => null, 'carrier_selection_source' => null]);
        $this->artisan('domestic:backfill-carrier-defaults', ['--country' => ['HK', 'MO']])->assertExitCode(0);
        self::assertSame('4PX', $hk->fresh()->shipment->carrier);
        $this->artisan('domestic:backfill-carrier-defaults', ['--country' => ['HK', 'MO'], '--apply' => true])->assertExitCode(0);
        self::assertSame('SF Express', $hk->fresh()->shipment->carrier);
        self::assertSame('4PX', $mo->fresh()->shipment->carrier);
        self::assertNull($other->fresh()->shipment->carrier);
    }

    public function test_china_destination_defaults_to_existing_zto_master_and_preserves_manual_choice(): void
    {
        $carrier = \App\Modules\Logistics\Infrastructure\Models\Carrier::create([
            'name' => '中通快递', 'name_zh' => '中通快递', 'display_name' => '中通快递', 'is_active' => true,
        ]);
        $service = $carrier->services()->create([
            'service_key' => 'default', 'service_value' => '默认', 'name_zh' => '默认', 'is_active' => true,
        ]);
        $carrier->update(['default_service_id' => $service->id]);
        $reviewer = $this->userWith(['domestic.review', 'logistics.view']);
        $order = $this->order();
        $order->address()->update(['country' => 'CN']);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$order->id.'/approve')->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'carrier' => '中通快递', 'service' => '默认',
            'carrier_service_id' => $service->id, 'carrier_selection_source' => 'automatic',
        ]);
        $manual = $this->order();
        $manual->address()->update(['country' => 'CN']);
        $manual->shipment()->update([
            'carrier' => '4PX', 'service' => 'SD标准挂号-带电', 'carrier_selection_source' => 'manual',
        ]);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$manual->id.'/approve')->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $manual->id, 'carrier' => '4PX', 'service' => 'SD标准挂号-带电',
            'carrier_selection_source' => 'manual',
        ]);
    }

    public function test_missing_destination_cannot_be_automatically_committed(): void
    {
        $reviewer = $this->userWith(['domestic.review', 'logistics.view']);
        $order = $this->order();
        $order->address()->update(['country' => null]);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$order->id.'/approve')->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'carrier' => null, 'service' => null,
            'carrier_selection_source' => null,
        ]);
    }

    public function test_existing_pending_routes_backfill_is_dry_run_by_default_and_keeps_manual_overrides(): void
    {
        $reviewer = $this->userWith(['domestic.review', 'logistics.view']);
        $automatic = $this->order();
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$automatic->id.'/approve')->assertRedirect();
        $automatic->shipment()->update([
            'carrier' => null, 'service' => null, 'carrier_service_id' => null, 'carrier_selection_source' => null,
        ]);
        $manual = $this->order();
        $manual->shipment()->update([
            'carrier' => '4PX', 'service' => 'SD标准挂号-带电', 'carrier_selection_source' => 'manual',
        ]);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$manual->id.'/approve')->assertRedirect();
        $unreviewed = $this->order();
        $this->artisan('domestic:backfill-carrier-defaults')->assertExitCode(0);
        self::assertNull($automatic->fresh()->shipment->carrier);
        $this->artisan('domestic:backfill-carrier-defaults', ['--apply' => true])->assertExitCode(0);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $automatic->id, 'carrier' => '4PX', 'service' => 'SD经济挂号-带电',
            'carrier_selection_source' => 'automatic',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $manual->id, 'carrier' => '4PX', 'service' => 'SD标准挂号-带电',
            'carrier_selection_source' => 'manual',
        ]);
        self::assertNull($unreviewed->fresh()->shipment->carrier_selection_source);
        $this->artisan('domestic:backfill-carrier-defaults', ['--apply' => true])->assertExitCode(0);
        self::assertSame('automatic', $automatic->fresh()->shipment->carrier_selection_source);
    }

    public function test_rejection_returns_to_vita_with_a_persisted_reason_and_cleared_warehouse(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $actor = $this->userWith(['orders.view', 'logistics.view', 'domestic.review']);
        $order = $this->order();
        $order->fulfillmentAllocation()->create([
            'status' => 'submitted', 'decision_source' => 'manual', 'submitted_by' => $actor->id,
        ]);

        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/reject', [
            'reason' => '收件人地址有误，需要 Vita 核对',
        ])->assertRedirect('/logistics/china?view=review');
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'domestic_reject_reason' => '收件人地址有误，需要 Vita 核对',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => null, 'carrier' => null,
        ]);
        $this->assertDatabaseHas('fulfillment_allocations', [
            'order_id' => $order->id, 'status' => 'rejected',
        ]);
        self::assertSame(1, app(LogisticsStatusSummary::class)->pendingAllocationQuery()
            ->whereKey($order->id)->count());
        $this->actingAs($actor)->get('/customers/orders/'.$order->id)->assertOk()
            ->assertInertia(fn ($page) => $page->component('Orders/Show')
                ->where('order.domestic_reject_reason', '收件人地址有误，需要 Vita 核对'));
    }

    public function test_unreviewed_pending_order_with_staged_tracking_can_be_rejected_and_audited(): void
    {
        $actor = $this->userWith(['logistics.view', 'domestic.review']);
        $order = $this->order();
        $order->shipment()->update(['tracking_number' => 'STAGED-TRACK-20261117']);

        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/reject', [
            'reason' => '客户地址需要 Vita 重新核对', 'return_view' => 'pending',
        ])->assertRedirect('/logistics/china?view=pending');
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id,
            'shipment_status' => 'pending', 'warehouse_id' => null, 'tracking_number' => null, 'carrier' => null]);
        $this->assertDatabaseHas('orders', ['id' => $order->id,
            'domestic_reject_reason' => '客户地址需要 Vita 重新核对',
            'domestic_rejected_by' => $actor->id]);
        self::assertSame(1, app(LogisticsStatusSummary::class)->pendingAllocationQuery()->whereKey($order->id)->count());
        $record = DB::table('audit_records')->where('entity_id', $order->id)
            ->where('action', 'domestic.review_reject')->latest('id')->first();
        self::assertNotNull($record);
        $before = json_decode((string) $record->before, true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode((string) $record->after, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('STAGED-TRACK-20261117', $before['cleared_staged_tracking'][0]['tracking_number']);
        self::assertSame(1, $after['staged_tracking_cleared_count']);
    }

    public function test_reject_never_clears_actual_shipment_or_allows_logistics_only_actor(): void
    {
        $reviewer = $this->userWith(['domestic.review']);
        $logistics = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->order();
        $warehouseId = $order->shipment->warehouse_id;
        $order->shipment()->update(['tracking_number' => 'REAL-TRACK-1',
            'shipment_status' => 'shipped', 'shipped_at' => now()]);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$order->id.'/reject', [
            'reason' => '不能撤销真实出库',
        ])->assertStatus(409);
        $this->actingAs($logistics)->post('/logistics/china/orders/'.$order->id.'/reject', [
            'reason' => '物流无商务权限',
        ])->assertForbidden();
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $warehouseId,
            'tracking_number' => 'REAL-TRACK-1', 'shipment_status' => 'shipped']);
        $this->assertDatabaseMissing('audit_records', [
            'entity_id' => $order->id, 'action' => 'domestic.review_reject']);
    }

    public function test_domestic_rejection_notifies_operations_and_opens_rejected_queue(): void
    {
        $reviewer = $this->userWith(['orders.view', 'logistics.view', 'domestic.review']);
        $operationsRole = Role::query()->firstOrCreate(
            ['key' => RolePreset::Operations->roleKey()],
            ['label' => '运营人员'],
        );
        $vita = User::factory()->create(['is_active' => true]);
        $vita->roles()->attach($operationsRole);
        $order = $this->order();

        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$order->id.'/reject', [
            'reason' => '请运营重新确认收件地址',
        ])->assertRedirect('/logistics/china?view=review');
        $notification = $vita->notifications()->first();
        $this->assertNotNull($notification);
        $this->assertSame('国内商务分仓被驳回', $notification->data['title']);
        $this->assertSame('/logistics/wait-stock?rejected=1', $notification->data['action_url']);
        $this->assertStringContainsString('请运营重新确认收件地址', $notification->data['message']);
    }

    public function test_rejection_requires_reason_and_logistics_role_alone_cannot_review(): void
    {
        $order = $this->order();
        $reviewer = $this->userWith(['logistics.view', 'domestic.review']);
        $this->actingAs($reviewer)->post('/logistics/china/orders/'.$order->id.'/reject', [
            'reason' => '',
        ])->assertSessionHasErrors('reason');
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id,
            'warehouse_id' => $order->shipment->warehouse_id]);

        $logisticsOnly = $this->userWith(['logistics.view', 'logistics.operate']);
        $this->actingAs($logisticsOnly)->post('/logistics/china/orders/'.$order->id.'/stockout')->assertForbidden();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'workflow_status' => null]);
    }

    public function test_domestic_shipping_without_business_approval_keeps_kaven_review_optional(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->order();

        app(ShipmentService::class)->markShipped($order, [
            'warehouse_id' => $order->shipment->warehouse_id,
            'carrier' => '4PX', 'tracking_number' => 'TEST123', 'shipped_at' => now()->toIso8601String(),
        ], $actor);
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        self::assertFalse($order->operationalMarkers()->where('marker', 'domestic_reviewed')->exists());
    }

    public function test_split_order_rejection_unassigns_only_selected_child_and_preserves_siblings(): void
    {
        $actor = $this->userWith(['domestic.review']);
        $parent = $this->order();
        $parent->shipment()->delete();
        $factory = Warehouse::query()->where('code', 'FACTORY')->firstOrFail();
        $overseas = Warehouse::query()->where('code', 'US-LA')->firstOrFail();
        foreach (['A' => $factory, 'B' => $overseas] as $suffix => $warehouse) {
            $child = Order::query()->create([
                'fulfillment_parent_id' => $parent->id, 'fulfillment_suffix' => $suffix,
                'fulfillment_role' => 'original', 'erp_order_id' => $parent->erp_order_id.$suffix,
                'internal_order_number' => 'FULF-'.$parent->id.'-'.$suffix,
                'source_type' => OrderSourceType::ManualOther,
                'order_kind' => OrderKind::FulfillmentDerived,
                'order_date' => '2026-11-04', 'order_status' => OrderStatus::PendingShipment,
                'currency' => 'USD',
            ]);
            $child->shipment()->create(['warehouse_id' => $warehouse->id, 'shipment_status' => 'pending']);
        }
        $domestic = $parent->originalFulfillmentChildren()->where('fulfillment_suffix', 'A')->firstOrFail();
        $sibling = $parent->originalFulfillmentChildren()->where('fulfillment_suffix', 'B')->firstOrFail();
        $sibling->shipment()->update(['tracking_number' => 'STAGED-B']);
        $this->actingAs($actor)->post('/logistics/china/orders/'.$domestic->id.'/reject', [
            'reason' => '收件人税号需重新核对',
        ])->assertRedirect();
        $this->assertDatabaseHas('orders', [
            'id' => $domestic->id, 'domestic_reject_reason' => '收件人税号需重新核对',
        ]);
        self::assertNull($domestic->fresh()->shipment->warehouse_id);
        self::assertSame('pending_allocation', $domestic->fresh()->workflow_status);
        self::assertSame($overseas->id, $sibling->fresh()->shipment->warehouse_id);
        self::assertSame('STAGED-B', $sibling->fresh()->shipment->tracking_number);
        self::assertNull($parent->fresh()->domestic_reject_reason);
        $record = DB::table('audit_records')->where('entity_id', $domestic->id)
            ->where('action', 'domestic.review_reject')->latest('id')->first();
        self::assertCount(0, json_decode((string) $record->before, true)['cleared_staged_tracking']);
        self::assertSame(0, app(LogisticsStatusSummary::class)->pendingAllocationQuery()
            ->whereKey($parent->id)->count());
        self::assertTrue(app(OrderProgressQuery::class)
            ->unassignedSplitLeg(Order::query())->whereKey($domestic->id)->exists());
    }

    public function test_split_reject_with_shipped_sibling_aborts_without_partial_unassignment(): void
    {
        $actor = $this->userWith(['domestic.review']);
        $parent = $this->order();
        $parent->shipment()->delete();
        $factory = Warehouse::query()->where('code', 'FACTORY')->firstOrFail();
        $overseas = Warehouse::query()->where('code', 'US-LA')->firstOrFail();
        $children = [];
        foreach (['A' => $factory, 'B' => $overseas] as $suffix => $warehouse) {
            $child = Order::query()->create([
                'fulfillment_parent_id' => $parent->id, 'fulfillment_suffix' => $suffix,
                'fulfillment_role' => 'original', 'erp_order_id' => $parent->erp_order_id.$suffix,
                'internal_order_number' => 'FULF-'.$parent->id.'-'.$suffix,
                'source_type' => OrderSourceType::ManualOther, 'order_kind' => OrderKind::FulfillmentDerived,
                'order_date' => '2026-11-17', 'order_status' => OrderStatus::PendingShipment, 'currency' => 'USD',
            ]);
            $child->shipment()->create(['warehouse_id' => $warehouse->id,
                'shipment_status' => $suffix === 'B' ? 'shipped' : 'pending',
                'tracking_number' => 'STAGED-'.$suffix,
                'shipped_at' => $suffix === 'B' ? now() : null]);
            $children[$suffix] = $child;
        }
        $this->actingAs($actor)->post('/logistics/china/orders/'.$children['A']->id.'/reject', [
            'reason' => '收件地址需要重新核对',
        ])->assertStatus(409);
        self::assertSame($factory->id, $children['A']->fresh()->shipment->warehouse_id);
        self::assertSame('STAGED-A', $children['A']->fresh()->shipment->tracking_number);
        self::assertSame($overseas->id, $children['B']->fresh()->shipment->warehouse_id);
        self::assertSame('STAGED-B', $children['B']->fresh()->shipment->tracking_number);
        self::assertNull($parent->fresh()->domestic_reject_reason);
    }

    public function test_super_admin_can_review_domestic_orders(): void
    {
        $order = $this->order();
        $role = Role::query()->firstOrCreate(['key' => 'super_admin'], ['label' => 'Super Admin']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach($role);
        $this->actingAs($admin)->post('/logistics/china/orders/'.$order->id.'/approve')->assertRedirect();
        $this->assertDatabaseHas('order_operational_markers', [
            'order_id' => $order->id, 'marker' => 'domestic_reviewed',
        ]);
    }

    public function test_domestic_grid_kol_order_uses_kind_aware_detail_route(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $actor = $this->userWith(['logistics.view', 'orders.view', 'kol.view', 'kol.views.manage']);
        $order = $this->order();
        $order->forceFill(['order_kind' => OrderKind::KolFulfillment])->save();

        $this->actingAs($actor)->get('/logistics/china?view=review')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.order_url', '/orders/'.$order->id));
        $this->actingAs($actor)->get('/orders/'.$order->id)
            ->assertRedirect('/kol/orders/'.$order->id);
    }

    private function userWith(array $permissions): User
    {
        $role = Role::query()->create(['key' => 'review-test-'.uniqid(), 'label' => 'Review Test']);
        foreach ($permissions as $key) {
            $permission = Permission::query()->firstOrCreate(['key' => $key], ['label' => $key]);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function order(): Order
    {
        $order = Order::query()->create([
            'erp_order_id' => '007-1103-'.uniqid(), 'internal_order_number' => 'INT-'.uniqid(),
            'source_type' => OrderSourceType::Manual, 'order_kind' => OrderKind::Customer,
            'external_order_number' => 'EXT-'.uniqid(), 'order_date' => '2026-11-04',
            'order_status' => OrderStatus::PendingShipment, 'currency' => 'USD',
        ]);
        $order->address()->create([
            'recipient_name' => 'Test Recipient', 'country' => 'DE',
            'province_state' => 'Berlin', 'city' => 'Berlin', 'address_line_1' => 'Sample Street 1',
            'postal_code' => '10115', 'phone' => '1234567',
        ]);
        $order->items()->create([
            'product_summary' => 'Test SKU', 'sku' => 'REVIEW-TEST', 'quantity' => 1,
            'unit_price' => '10.00', 'line_revenue' => '10.00',
        ]);
        $warehouse = Warehouse::query()->where('code', 'FACTORY')->firstOrFail();
        $order->shipment()->create([
            'warehouse_id' => $warehouse->id, 'shipment_status' => 'pending',
            'carrier' => '4PX', 'warehouse_selection_source' => 'manual',
        ]);

        return $order->fresh('shipment');
    }
}
