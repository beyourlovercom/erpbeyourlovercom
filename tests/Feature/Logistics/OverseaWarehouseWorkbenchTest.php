<?php

namespace Tests\Feature\Logistics;

use App\Models\Role;
use App\Models\User;
use App\Modules\Audit\Infrastructure\Models\AuditRecord;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Infrastructure\Models\InventorySyncBatch;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Application\OverseaFiles\ProviderXlsxWriter;
use App\Modules\Logistics\Application\OverseaWarehouseQueueQuery;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionBatchService;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionDispatchState;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionOmsReadbackService;
use App\Modules\Logistics\Application\WarehouseDispatchStatus;
use App\Modules\Logistics\Application\Xlwms\SingleOrderPreview;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsDispatchAttempt;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Application\OrderWorkflowStatusProjection;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use App\Modules\Shell\Application\UserUiPreferenceService;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingGateway;
use App\Modules\Sync\Application\ManualSyncStatus;
use App\Modules\Sync\Application\SyncOrchestrationService;
use App\Modules\Sync\Application\WooCommerceTrackingOutboundService;
use App\Modules\Sync\Infrastructure\Models\SyncRun;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

final class OverseaWarehouseWorkbenchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests assert Inertia props and authorization, not static Vite
        // build output. The Vue app is independently built/tested in CI.
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
    }

    public function test_unallocated_order_manual_route_assigns_physical_warehouse_without_fake_approval(): void
    {
        $actor = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-SM'], 'UAT-ROUTE-ONLY-NO-PHYSICAL');
        $order->shipment()->delete();

        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'sending', 'expected_workflow_revision' => 0,
        ])->assertOk();
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-SM', 'expected_routing_revision' => 0,
        ])->assertOk();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $warehouses['US-SM']->id,
            'shipment_status' => 'pending', 'tracking_number' => null,
        ]);
        $this->get('/logistics/oversea/us-3sm?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('viewCounts.review', 1)
            ->where('viewCounts.pending', 0)
            ->where('rows.data.0.routing_warehouse.code', 'US-SM'));
        $this->get('/logistics/oversea/us-moreplus?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 0)->where('viewCounts.review', 0));

        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-LA', 'expected_routing_revision' => 1,
        ])->assertOk();
        $this->get('/logistics/oversea/us-moreplus?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('viewCounts.review', 1)
            ->where('rows.data.0.routing_warehouse.code', 'US-LA'));
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $warehouses['US-LA']->id,
            'shipment_status' => 'pending', 'tracking_number' => null,
        ]);
        $this->assertDatabaseCount('shipments', 1);
    }

    public function test_manual_status_plus_route_moves_physical_warehouse_with_exact_workbench(): void
    {
        $actor = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate', 'procurement.view']);
        $warehouses = $this->warehouses();
        Warehouse::query()->updateOrCreate(['code' => 'TINGON'], [
            'slug' => 'tingon', 'name' => '合作-Tingon',
            'type' => 'warehouse', 'is_active' => true, 'priority' => 75,
        ]);
        $order = $this->orderAt($warehouses['US-SM'], 'UAT-ROUTE-PLUS-STATUS');
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'sending', 'expected_workflow_revision' => 0,
        ])->assertOk();

        $targets = [
            ['US-SM', '/logistics/oversea/us-3sm?view=review', 1],
            ['US-LA', '/logistics/oversea/us-moreplus?view=review', 1],
            ['FACTORY', '/logistics/china?view=pending', 1],
            ['TINGON', '/logistics/tingon?view=pending', 1],
            ['OUTSOURCE', '/purchase/external', 1],
        ];
        foreach ($targets as $index => [$code, $url, $count]) {
            $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
                'warehouse_code' => $code, 'expected_routing_revision' => $index,
            ])->assertOk()->assertJsonPath('routing_warehouse.code', $code);

            $totalPath = str_contains($url, '/logistics/tingon') ? 'orders.total' : 'rows.total';
            $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where($totalPath, $count));
            if ($code !== 'US-SM') {
                $this->get('/logistics/oversea/us-3sm?view=review')
                    ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
            }
            $this->assertDatabaseHas('shipments', [
                'order_id' => $order->id,
                'warehouse_id' => $code === 'OUTSOURCE' ? null
                    : (int) Warehouse::query()->where('code', $code)->value('id'),
                'shipment_status' => 'pending', 'tracking_number' => null,
            ]);
            $this->assertDatabaseHas('orders', [
                'id' => $order->id, 'workflow_status' => 'sending',
                'routing_warehouse_code' => $code,
            ]);
        }
        $this->assertDatabaseCount('order_warehouse_route_histories', 5);
    }

    public function test_order_field_registry_uses_same_catalog_and_preserves_warehouse_scope(): void
    {
        config()->set('order_field_registry.pilot', true);
        $actor = $this->userWith(['orders.view', 'logistics.view']);
        $warehouses = $this->warehouses();
        $ny = $this->orderAt($warehouses['US-NY'], '007-REGISTRY-NY');
        $de = $this->orderAt($warehouses['DE'], '007-REGISTRY-DE', 'DE');
        $master = null;
        $this->actingAs($actor)->get('/orders')->assertInertia(function ($page) use (&$master) {
            $page->where('orderFields.catalog', function ($catalog) use (&$master) {
                $master = $catalog->all();

                return true;
            });
        });
        $this->get('/logistics/oversea/us-ny?view=review&order_fields=of__orders__erp_order_id')->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows.total', 1)->where('orderFields.catalog', $master)
                ->where('orderFields.values.'.$ny->id.'.of__orders__erp_order_id', '007-REGISTRY-NY')
                ->missing('orderFields.values.'.$de->id));
    }

    public function test_oversea_global_grid_is_default_with_explicit_legacy_fallback(): void
    {
        $user = $this->userWith(['logistics.view']);
        $this->warehouses();

        $this->actingAs($user)->get('/logistics/oversea?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('globalGridEnabled', true)
            ->where('gridSearch', '')
            ->where('gridSort.colId', 'line')
            ->where('gridSort.direction', 'desc'));
        $this->actingAs($user)->get('/logistics/oversea?view=review&global_grid=0')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('globalGridEnabled', false));
    }

    public function test_overseas_archive_permission_is_exposed_only_to_authorized_staff(): void
    {
        $viewer = $this->userWith(['logistics.view']);
        $incomplete = $this->userWith(['logistics.view', 'orders.archive']);
        $archiver = $this->userWith(['logistics.view', 'orders.view', 'orders.archive']);
        $this->warehouses();

        $this->actingAs($viewer)->get('/logistics/oversea?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('canArchive', false));
        $this->actingAs($incomplete)->get('/logistics/oversea?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('canArchive', false));
        $this->actingAs($archiver)->get('/logistics/oversea?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('canArchive', true));
    }

    public function test_overseas_batch_archive_reuses_audited_order_endpoint_and_removes_orders_from_active_lists(): void
    {
        $archiver = $this->userWith(['logistics.view', 'orders.view', 'orders.archive']);
        $viewer = $this->userWith(['logistics.view', 'orders.view']);
        $warehouses = $this->warehouses();
        $first = $this->orderAt($warehouses['US-NY'], '007-OVERSEA-ARCHIVE-NY');
        $second = $this->orderAt($warehouses['DE'], '007-OVERSEA-ARCHIVE-DE');
        $payload = ['order_ids' => [$first->id, $second->id]];

        $this->actingAs($viewer)->postJson('/orders/archive/batch', $payload)->assertForbidden();
        $this->assertDatabaseHas('orders', ['id' => $first->id, 'operational_archived_at' => null]);
        $this->actingAs($archiver)->get('/logistics/oversea?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 2));
        foreach (['exceptions', 'stockout'] as $view) {
            $this->actingAs($viewer)->get('/logistics/oversea?view='.$view)
                ->assertOk()->assertInertia(fn (Assert $page) => $page->where('canArchive', false));
            $this->actingAs($archiver)->get('/logistics/oversea?view='.$view)
                ->assertOk()->assertInertia(fn (Assert $page) => $page->where('canArchive', true));
        }
        $confirmation = $this->actingAs($archiver)->postJson('/orders/archive/batch', $payload)->assertStatus(409)->json('confirmation');
        $this->assertNull($first->fresh()->operational_archived_at);
        $this->actingAs($archiver)->postJson('/orders/archive/batch', $payload + ['risk_confirmation' => $confirmation])
            ->assertOk()->assertJsonPath('success_count', 2)->assertJsonPath('failed_count', 0);
        self::assertNotNull($first->fresh()->operational_archived_at);
        self::assertNotNull($second->fresh()->operational_archived_at);
        $this->assertDatabaseHas('audit_records', ['action' => 'order.operational_archived', 'entity_id' => $first->id]);
        $this->assertDatabaseHas('shipments', ['order_id' => $first->id, 'shipment_status' => 'pending']);
        $this->assertDatabaseHas('shipments', ['order_id' => $second->id, 'shipment_status' => 'pending']);
        foreach (['review', 'pending', 'stockout', 'all'] as $view) {
            $this->actingAs($archiver)->get('/logistics/oversea?view='.$view)
                ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        }
        $this->actingAs($archiver)->postJson('/orders/archive/batch', $payload)
            ->assertOk()->assertJsonPath('success_count', 0)->assertJsonPath('failed_count', 2);
    }

    public function test_oversea_grid_search_filters_canonical_orders_and_ignores_unapproved_sort_fields(): void
    {
        $user = $this->userWith(['logistics.view']);
        $warehouses = $this->warehouses();
        $matching = $this->orderAt($warehouses['US-NY'], '007-GRID-FINDME');
        $this->orderAt($warehouses['US-NY'], '007-GRID-HIDDEN');

        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=review&search=FINDME&sort_col=unsafe_column')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('globalGridEnabled', true)
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $matching->id)
            ->where('gridSort.colId', 'line'));
        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=review&filter_carrier=NONEXISTENT')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        // The explicit fallback does not acquire new filter semantics.
        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=review&global_grid=0&search=FINDME')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 2));
    }

    public function test_manual_exception_is_only_main_queue_even_with_unresolved_warehouse_stockout(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view', 'orders.edit']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-SM'], 'UAT-CORE-GRID-OVERSEA-BOTH');

        // Staff selecting "异常" must move the existing order into the
        // overseas exception queue, not merely change its visible pill.
        $this->actingAs($actor)->patchJson("/orders/{$order->id}/workflow-status", [
            'workflow_status' => 'exception',
            'expected_workflow_revision' => 0,
        ])->assertOk()->assertJsonPath('workflow_status.code', 'exception');

        $this->get('/logistics/oversea/us-3sm?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $order->id)
            ->where('rows.data.0.workflow_status_projection.code', 'exception')
            ->where('viewCounts.exceptions', 1)
            ->where('viewCounts.stockout', 0)
            ->where('viewCounts.review', 0)
            ->where('viewCounts.pending', 0));

        // Dede's physical stockout remains in its audit ledger, but staff
        // explicitly selected Exception as the ONLY main classification.
        $this->post("/logistics/oversea/orders/{$order->id}/stockout")->assertRedirect();
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id,
            'status' => 'stockout',
            'reviewed_warehouse_id' => $warehouses['US-SM']->id,
        ]);
        $this->get('/logistics/oversea/us-3sm?view=stockout')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 0)
            ->where('viewCounts.stockout', 0)
            ->where('viewCounts.exceptions', 1));
        $this->get('/logistics/oversea/us-3sm?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $order->id));
        $this->get('/logistics/oversea/us-3sm?view=all')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('viewCounts.all', 1)
            ->where('viewCounts.stockout', 0)
            ->where('viewCounts.exceptions', 1));
        $this->get('/logistics/oversea/us-3sm?view=pending')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'shipment_status' => 'pending',
            'tracking_number' => null,
        ]);

        // Restocking leaves the staff-selected Exception unchanged.
        $this->post("/logistics/oversea/orders/{$order->id}/restock")->assertRedirect();
        $this->get('/logistics/oversea/us-3sm?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('viewCounts.stockout', 0)
            ->where('viewCounts.exceptions', 1)
            ->where('viewCounts.pending', 0));
    }

    public function test_manual_primary_status_selects_one_queue_and_reopens_stockout_without_approving(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view', 'orders.edit']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-SM'], 'UAT-MANUAL-PRIMARY-ONE-QUEUE');

        $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/stockout")->assertRedirect();
        $this->get('/logistics/oversea/us-3sm?view=stockout')->assertInertia(fn (Assert $p) => $p
            ->where('rows.total', 1)->where('viewCounts.exceptions', 0));

        foreach ([
            ['exception', 'exceptions', 1],
            ['out_of_stock', 'stockout', 2],
            ['sending', 'review', 3],
            ['pending_allocation', null, 4],
        ] as [$chosen, $expectedView, $revision]) {
            $this->actingAs($actor)->patchJson("/orders/{$order->id}/workflow-status", [
                'workflow_status' => $chosen, 'expected_workflow_revision' => $revision - 1,
            ])->assertOk()->assertJsonPath('workflow_status.code', $chosen);
            $counts = [];
            foreach (['review', 'stockout', 'pending', 'issued', 'shipped', 'exceptions', 'all'] as $view) {
                $response = $this->get('/logistics/oversea/us-3sm?view='.$view)->assertOk();
                $response->assertInertia(function (Assert $page) use ($view, $expectedView): Assert {
                    // Returning to allocation removes the unshipped physical warehouse;
                    // the order then belongs to Vita, not an overseas workbench.
                    return $page->where('rows.total', ($expectedView !== null && ($view === 'all' || $view === $expectedView)) ? 1 : 0);
                });
            }
            if ($chosen === 'pending_allocation') {
                $this->assertDatabaseHas('oversea_warehouse_reviews', [
                    'order_id' => $order->id, 'status' => 'pending',
                    'reviewed_warehouse_id' => null,
                ]);
                $this->assertDatabaseHas('shipments', [
                    'order_id' => $order->id, 'shipment_status' => 'pending',
                    'tracking_number' => null, 'warehouse_id' => null,
                ]);
            } else {
                $this->assertDatabaseHas('oversea_warehouse_reviews', [
                    'order_id' => $order->id, 'status' => $chosen === 'sending' ? 'pending' : 'stockout',
                    'reviewed_warehouse_id' => $chosen === 'sending' ? null : $warehouses['US-SM']->id,
                ]);
                $this->assertDatabaseHas('shipments', [
                    'order_id' => $order->id, 'shipment_status' => 'pending',
                    'tracking_number' => null, 'warehouse_id' => $warehouses['US-SM']->id,
                ]);
            }
        }
        self::assertSame(1, app(OrderProgressQuery::class)
            ->applyPhase(Order::query(), 'pending_allocation')->whereKey($order->id)->count());
        // The operator's label remains distinct from actual dispatch proof.
        self::assertSame(1, Order::query()->whereKey($order->id)->count());
    }

    public function test_missing_info_is_rejected_overseas_but_generic_exception_preserves_warehouse_filter(): void
    {
        $actor = $this->userWith(['logistics.view', 'orders.view', 'orders.edit']);
        $warehouses = $this->warehouses();
        $sm = $this->orderAt($warehouses['US-SM'], 'UAT-CORE-GRID-OVERSEA-MISSING');
        $this->orderAt($warehouses['US-NY'], 'UAT-CORE-GRID-OVERSEA-OTHER-WAREHOUSE');

        $this->actingAs($actor)->patchJson("/orders/{$sm->id}/workflow-status", [
            'workflow_status' => 'missing_info',
            'expected_workflow_revision' => 0,
        ])->assertStatus(409);
        self::assertNull($sm->fresh()->workflow_status);
        $this->actingAs($actor)->patchJson("/orders/{$sm->id}/workflow-status", [
            'workflow_status' => 'exception',
            'expected_workflow_revision' => 0,
        ])->assertOk()->assertJsonPath('workflow_status.code', 'exception');

        $this->get('/logistics/oversea/us-3sm?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $sm->id)
            ->where('rows.data.0.workflow_status_projection.zh', '异常')
            ->where('viewCounts.exceptions', 1)
            ->where('viewCounts.review', 0));
        $this->get('/logistics/oversea/us-ny?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->get('/logistics/oversea?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('viewCounts.exceptions', 1));
    }

    public function test_known_shortage_warns_but_allows_manual_review_in_every_overseas_warehouse(): void
    {
        Http::preventStrayRequests();
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        foreach ($this->warehouses() as $code => $warehouse) {
            $order = $this->orderAt($warehouse, 'STOCK-GATE-'.$code);
            $product = $order->items()->first()->product_id;
            WarehouseInventory::query()->where('warehouse_id', $warehouse->id)
                ->where('product_id', $product)->update(['quantity_on_hand' => 1]);
            $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $review = $order->fresh()->shipment->overseaReview;
            $this->assertSame('approved', $review->status);
            $audit = AuditRecord::query()->where('action', 'oversea.review_approve')->where('entity_id', (string) $review->id)->latest('id')->firstOrFail();
            $this->assertNotEmpty($audit->after['stock_warnings']);
            $this->assertFalse($audit->after['stock_certified']);
            $this->assertDatabaseHas('warehouse_inventory', ['warehouse_id' => $warehouse->id, 'product_id' => $product, 'quantity_on_hand' => 1, 'quantity_reserved' => 0]);
            $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'shipment_status' => 'pending', 'tracking_number' => null]);
        }
        Http::assertNothingSent();
    }

    public function test_review_never_creates_overseas_holds_and_legacy_reserve_is_noop(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouse = $this->warehouses()['US-NY'];
        $own = $this->orderAt($warehouse, 'OWN-HOLD');
        $other = $this->orderAt($warehouse, 'OTHER-HOLD');
        $product = $own->items()->first()->product_id;
        WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product)->update(['quantity_on_hand' => 2, 'provider_available_quantity' => 1, 'provider_stock_synced_at' => now()]);
        app(InventoryReservationRepository::class)->reserve($own->id, $warehouse->id, 'test-own-hold', null, $actor->id);
        $this->actingAs($actor)->post("/logistics/oversea/orders/{$other->id}/approve")->assertRedirect();
        $otherReview = $other->fresh()->shipment->overseaReview;
        $audit = AuditRecord::query()->where('action', 'oversea.review_approve')->where('entity_id', (string) $otherReview->id)->firstOrFail();
        $this->assertNotEmpty($audit->after['stock_warnings']);
        $this->assertNull(app(InventoryReservationRepository::class)->activeForOrder($other->id));
        $this->post("/logistics/oversea/orders/{$own->id}/approve")->assertRedirect();
        $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $own->id, 'status' => 'approved']);
        $this->assertDatabaseHas('warehouse_inventory', ['warehouse_id' => $warehouse->id, 'product_id' => $product, 'quantity_on_hand' => 2, 'quantity_reserved' => 0, 'provider_available_quantity' => 1]);
        $this->assertNull(app(InventoryReservationRepository::class)->activeForOrder($own->id));
    }

    public function test_german_alias_collision_warns_on_review_without_borrowing_other_product_stock(): void
    {
        Http::preventStrayRequests();
        config()->set('warehouse_final_sku.require_verified_mapping', true);
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouse = $this->warehouses()['DE'];
        $order = $this->orderAt($warehouse, 'DE-ALIAS-COLLISION', 'DE');
        $item = $order->items()->firstOrFail();
        $other = Product::query()->create(['sku' => 'PHYSICAL-B', 'name' => 'Separate product B', 'is_active' => true]);
        ProductWarehouseSku::query()->create([
            'warehouse_id' => $warehouse->id, 'product_id' => $item->product_id,
            'sku' => $other->sku, 'is_active' => true, 'verified_at' => now(),
        ]);
        $item->update(['sku' => $other->sku, 'final_sku' => $other->sku, 'resolved_fulfillment_sku' => $other->sku, 'quantity' => 1]);
        WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $item->product_id)->update(['quantity_on_hand' => 0]);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $other->id,
            'quantity_on_hand' => 2, 'quantity_reserved' => 0, 'provider_available_quantity' => 2, 'provider_stock_synced_at' => now()]);
        $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $review = $order->fresh()->shipment->overseaReview;
        $audit = AuditRecord::query()->where('action', 'oversea.review_approve')->where('entity_id', (string) $review->id)->firstOrFail();
        $this->assertStringContainsString('REVIEW-SKU', implode(' ', $audit->after['stock_warnings']));
        $this->assertStringContainsString('#'.$other->id, implode(' ', $audit->after['stock_warnings']));
        $this->assertSame($item->product_id, $item->fresh()->product_id);
        $this->assertDatabaseHas('warehouse_inventory', ['warehouse_id' => $warehouse->id, 'product_id' => $other->id, 'quantity_on_hand' => 2, 'quantity_reserved' => 0]);
        $preview = app(SingleOrderPreview::class)->forOrder($order->fresh(), true, false, 'DE');
        $this->assertFalse($preview['ready_for_remote_check']);
        $this->assertNotEmpty($preview['blockers']);
        $this->assertNotContains('insufficient_warehouse_stock:PHYSICAL-B', $preview['blockers']);
        Http::assertNothingSent();
    }

    public function test_local_preflight_stockout_can_be_reconciled_and_restocked_without_post(): void
    {
        Http::preventStrayRequests();
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouse = $this->warehouses()['US-LA'];
        $order = $this->orderAt($warehouse, 'LOCAL-STOCKOUT');
        $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $product = $order->items()->first()->product_id;
        WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product)->update(['quantity_on_hand' => 0, 'provider_available_quantity' => 0, 'provider_stock_synced_at' => now()]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => '00000000-0000-4000-8000-000000000833', 'order_id' => $order->id,
            'order_no' => 'LOCAL-STOCKOUT', 'status' => 'skipped',
            'result_code' => 'SHIPOUT_R10_PHYSICAL_SKU_NOT_AVAILABLE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->post("/logistics/oversea/orders/{$order->id}/stockout")->assertRedirect();
        $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $order->id, 'status' => 'stockout']);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $order->id, 'status' => 'local_stockout']);
        $this->assertSame('stockout', app(OverseaWarehouseQueueQuery::class)->destination($order->id));
        $this->post("/logistics/oversea/orders/{$order->id}/restock")->assertRedirect();
        $this->assertDatabaseHas('warehouse_inventory', ['warehouse_id' => $warehouse->id, 'product_id' => $product, 'quantity_on_hand' => 0]);
        $this->assertSame('pending', app(OverseaWarehouseQueueQuery::class)->destination($order->id));
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_overseas_review_stockout_holds_shipping_and_restock_reuses_approval_gate(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007-OVERSEA-GRID-STOCKOUT');

        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.data.0.order_date', '2026-09-10'));
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/stockout", [])->assertRedirect();
        $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $order->id, 'status' => 'stockout']);
        $this->assertDatabaseHas('audit_records', ['action' => 'oversea.review_stockout']);
        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=pending')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=stockout')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('rows.data.0.review_status', 'stockout')
            ->where('rows.data.0.workflow_status_projection.zh', '缺货'));
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve", [])->assertStatus(409);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending', 'tracking_number' => null,
        ]);

        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/restock", [])->assertRedirect();
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id, 'status' => 'approved', 'reviewed_warehouse_id' => $warehouses['US-NY']->id,
        ]);
        $this->assertDatabaseHas('audit_records', ['action' => 'oversea.review_restock']);
        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=stockout')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=pending')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
    }

    public function test_manual_stockout_syncs_all_oversea_warehouses_and_restock_uses_real_review(): void
    {
        $actor = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate']);
        foreach ($this->warehouses() as $code => $warehouse) {
            if (! in_array(strtoupper($code), ['US-LA', 'US-NY', 'US-SM', 'DE', 'CA'], true)) {
                continue;
            }
            $order = $this->orderAt($warehouse, 'MANUAL-STOCKOUT-'.$code);
            $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/workflow-status', [
                'workflow_status' => 'out_of_stock', 'expected_workflow_revision' => 0,
            ])->assertOk()->assertJsonPath('workflow_status.code', 'out_of_stock');
            $this->assertDatabaseHas('oversea_warehouse_reviews', [
                'order_id' => $order->id, 'status' => 'stockout', 'reviewed_warehouse_id' => $warehouse->id,
            ]);
            $this->assertSame('out_of_stock', $order->fresh()->workflow_status);
            $this->patchJson('/orders/'.$order->id.'/workflow-status', [
                'workflow_status' => 'resolve_stockout', 'expected_workflow_revision' => $order->fresh()->workflow_revision,
            ])->assertOk();
            $this->assertDatabaseHas('oversea_warehouse_reviews', [
                'order_id' => $order->id, 'status' => 'approved', 'reviewed_warehouse_id' => $warehouse->id,
            ]);
            $this->assertSame('sending', $order->fresh()->workflow_status);
        }
    }

    public function test_legacy_split_stockout_without_review_returns_only_child_to_review(): void
    {
        $actor = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $root = $this->orderAt($w['US-NY'], 'LEGACY-STOCKOUT-ROOT');
        $root->shipment()->delete();
        $a = $this->orderAt($w['US-LA'], 'LEGACY-STOCKOUT-A');
        $b = $this->orderAt($w['US-NY'], 'LEGACY-STOCKOUT-B');
        foreach (['A' => $a, 'B' => $b] as $suffix => $leg) {
            $leg->forceFill(['fulfillment_parent_id' => $root->id, 'fulfillment_suffix' => $suffix,
                'fulfillment_role' => 'original', 'order_kind' => 'fulfillment_derived'])->save();
        }
        $a->forceFill(['workflow_status' => 'sending', 'order_status' => 'shipped'])->save();
        $a->shipment()->update(['shipment_status' => 'shipped', 'tracking_number' => 'LEGACY-TRACK-A', 'shipped_at' => now()]);
        $b->forceFill(['workflow_status' => 'out_of_stock'])->save();
        $beforeRoot = $root->fresh()->getAttributes();
        $beforeA = $a->fresh()->getAttributes();
        $beforeShipment = $a->fresh()->shipment->getAttributes();
        $this->actingAs($actor)->get('/logistics/oversea/us-ny?view=stockout')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
            ->where('rows.data.0.order_id', $b->id)->where('rows.data.0.review_status', 'stockout'));
        $this->actingAs($actor)->patchJson('/orders/'.$b->id.'/workflow-status', [
            'workflow_status' => 'resolve_stockout', 'expected_workflow_revision' => 0,
        ])->assertOk()->assertJsonPath('workflow_status.code', 'pending_review');
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $b->id, 'status' => 'pending', 'submitted_warehouse_id' => $w['US-NY']->id,
            'reviewed_warehouse_id' => null,
        ]);
        $this->assertFalse(app(OrderProgressQuery::class)->readyForShipment(Order::query())->whereKey($b->id)->exists());
        $this->assertSame($beforeRoot, $root->fresh()->getAttributes());
        $this->assertSame($beforeA, $a->fresh()->getAttributes());
        $this->assertSame($beforeShipment, $a->fresh()->shipment->getAttributes());
    }

    public function test_split_restock_restores_only_selected_child_and_never_parent_or_shipped_sibling(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $root = $this->orderAt($warehouses['US-LA'], '007-SPLIT-SAFETY');
        $root->shipment()->delete();
        $root->forceFill(['workflow_status' => 'pending_allocation'])->save();
        $a = $this->orderAt($warehouses['US-LA'], '007-SPLIT-SAFETY-A');
        $b = $this->orderAt($warehouses['US-LA'], '007-SPLIT-SAFETY-B');
        $c = $this->orderAt($warehouses['US-LA'], '007-SPLIT-SAFETY-C');
        foreach (['A' => $a, 'B' => $b, 'C' => $c] as $suffix => $leg) {
            $leg->forceFill(['fulfillment_parent_id' => $root->id, 'fulfillment_suffix' => $suffix,
                'fulfillment_role' => 'original', 'order_kind' => 'fulfillment_derived',
                'workflow_status' => 'pending_review'])->save();
        }
        $c->forceFill(['workflow_status' => 'sending', 'order_status' => 'shipped'])->save();
        $c->shipment()->update(['shipment_status' => 'shipped', 'tracking_number' => 'TRACK-C', 'shipped_at' => now()]);
        $this->actingAs($user)->post("/logistics/oversea/orders/{$a->id}/approve")->assertRedirect();
        $this->post("/logistics/oversea/orders/{$b->id}/stockout")->assertRedirect();
        $beforeRoot = $root->fresh()->getAttributes();
        $beforeA = $a->fresh()->getAttributes();
        $beforeC = $c->fresh()->getAttributes();
        $beforeCShipment = $c->fresh()->shipment->getAttributes();
        $this->post("/logistics/oversea/orders/{$b->id}/restock")->assertRedirect();
        self::assertSame('sending', $b->fresh()->workflow_status);
        self::assertSame($beforeRoot, $root->fresh()->getAttributes());
        self::assertSame($beforeA, $a->fresh()->getAttributes());
        self::assertSame($beforeC, $c->fresh()->getAttributes());
        self::assertSame($beforeCShipment, $c->fresh()->shipment->getAttributes());
        $query = app(OrderProgressQuery::class);
        self::assertFalse($query->pendingAllocation(Order::query())->whereKey($root->id)->exists());
        self::assertFalse($query->readyForShipment(Order::query())->whereKey($root->id)->exists());
        self::assertFalse($query->readyForShipment(Order::query())->whereKey($c->id)->exists());
        self::assertTrue($query->readyForShipment(Order::query())->whereKey($b->id)->exists());
        self::assertSame('partially_shipped', app(OrderWorkflowStatusProjection::class)->for($root->fresh())['code']);
    }

    public function test_overseas_batch_review_applies_independently_and_never_bypasses_review_role(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $warehouses = $this->warehouses();
        $first = $this->orderAt($warehouses['US-SM'], '007-OVERSEA-BULK-A');
        $second = $this->orderAt($warehouses['US-SM'], '007-OVERSEA-BULK-B');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$second->id}/approve")->assertRedirect();

        $payload = ['order_ids' => [$first->id, $second->id], 'action' => 'stockout'];
        $this->actingAs($viewer)->postJson('/logistics/oversea/batch-review', $payload)->assertForbidden();
        $this->actingAs($user)->postJson('/logistics/oversea/batch-review', $payload)
            ->assertOk()->assertJsonPath('success_count', 1)->assertJsonPath('failed_count', 1)
            ->assertJsonPath('results.0.order_id', $first->id)
            ->assertJsonPath('results.0.ok', true)
            ->assertJsonPath('results.1.ok', false);
        $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $first->id, 'status' => 'stockout']);
        $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $second->id, 'status' => 'approved']);
        $this->actingAs($user)->postJson('/logistics/oversea/batch-review', [
            'order_ids' => [$first->id], 'action' => 'reject',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');
    }

    public function test_warehouse_page_is_isolated_and_uses_frozen_carrier_mapping(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $ny = $this->orderAt($warehouses['US-NY'], '007-OVERSEA-NY');
        Product::query()->where('sku', 'REVIEW-SKU')->update(['material_full_name' => '闹钟']);
        $this->orderAt($warehouses['DE'], '007-OVERSEA-DE', 'DE');

        $this->actingAs($user)->get('/logistics/oversea/us-ny?view=review')->assertInertia(fn (Assert $page) => $page
            ->component('Logistics/Oversea/Show')
            ->where('warehouse.label', '美东纽约仓')
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $ny->id)
            ->where('rows.data.0.items.0.sku', 'REVIEW-SKU')
            ->where('rows.data.0.items.0.sku_display', 'REVIEW-SKU')
            ->where('rows.data.0.line', 1)
            ->where('rows.data.0.carrier', 'USPS')
            ->where('rows.data.0.review_status', 'pending'));
    }

    public function test_overseas_review_list_renders_row_with_enum_manual_sync_status(): void
    {
        $viewer = $this->userWith(['logistics.view']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007-OVERSEA-ENUM-STATUS');
        $order->manualSync()->create(['website_sync_status' => ManualSyncStatus::Failed]);

        $this->actingAs($viewer)->get('/logistics/oversea/us-ny?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Logistics/Oversea/Show')
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $order->id)
            ->where('rows.data.0.tracking_sync_status', 'pending'));
    }

    public function test_three_sm_uses_canonical_us_3sm_url_and_legacy_keys_still_resolve(): void
    {
        $user = $this->userWith(['logistics.view']);
        $warehouses = $this->warehouses();
        $this->orderAt($warehouses['US-SM'], '007-OVERSEA-SJ');

        $this->actingAs($user)->get('/logistics/oversea/us-3sm')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('warehouseKey', 'us-3sm')
            ->where('warehouse.code', 'US-SM')
            ->where('warehouse.label', '美国3世迈仓'));
        $this->actingAs($user)->get('/logistics/oversea/us-sm')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('warehouseKey', 'us-3sm')
            ->where('warehouse.code', 'US-SM'));
    }

    public function test_existing_us_sm_workbench_shows_verified_oms_row_without_network_or_production_send(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-SM'], '007-OMS-INLINE-TEST');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        XlwmsDispatchAttempt::query()->create([
            'order_id' => $order->id, 'warehouse_id' => $warehouses['US-SM']->id,
            'third_order_no' => 'BYL-ERP-'.$order->id, 'state' => 'submitted_oms',
            'request_fingerprint' => str_repeat('f', 64),
            'oms_order_no' => 'OBS-CANCELLED-1', 'oms_status_code' => '4',
            'oms_status_checked_at' => now(), 'oms_tracking_no' => null,
        ]);
        Http::preventStrayRequests();
        Http::fake();
        $this->actingAs($user)->get('/logistics/oversea/us-3sm?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Logistics/Oversea/Show')
            ->where('xlwmsAuthorizedOrderId', 0)
            ->where('rows.data.0.order_id', $order->id)
            ->where('rows.data.0.xlwms.oms_order_no', 'OBS-CANCELLED-1')
            ->where('rows.data.0.xlwms.oms_status_code', '4'));
        Http::assertNothingSent();
    }

    public function test_r12_3sm_oms_draft_is_pending_processing_is_issued_cancelled_is_exception(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        foreach ([
            ['007-3SM-R12-DRAFT', '0', 'OBS-R12-DRAFT'],
            ['007-3SM-R12-PROCESSING', '2', 'OBS-R12-PROCESSING'],
            ['007-3SM-R12-CANCELLED', '4', 'OBS-R12-CANCELLED'],
        ] as [$no, $status, $omsNo]) {
            $order = $this->orderAt($w['US-SM'], $no);
            $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/approve")
                ->assertRedirect();
            XlwmsDispatchAttempt::query()->create([
                'order_id' => $order->id, 'warehouse_id' => $w['US-SM']->id,
                'third_order_no' => 'BYL-ERP-'.$order->id,
                'state' => $status === '0' ? 'oms_draft_created' : 'submitted_oms',
                'request_fingerprint' => str_repeat('f', 64),
                'oms_order_no' => $omsNo, 'oms_status_code' => $status,
                'oms_status_checked_at' => now(),
            ]);
        }
        $this->actingAs($actor)->get('/logistics/oversea/us-3sm?view=pending')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.xlwms.oms_status_code', '0'));
        $this->get('/logistics/oversea/us-3sm?view=issued')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.xlwms.oms_status_code', '2')
                ->where('rows.data.0.warehouse_dispatch.status', 'oms_processing'));
        $this->get('/logistics/oversea/us-3sm?view=exceptions')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.xlwms.oms_status_code', '4'));
    }

    public function test_explicit_sending_preserves_real_provider_queues_and_review_gate(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view', 'orders.edit']);
        $w = $this->warehouses();
        Http::preventStrayRequests();
        foreach (['DE' => 'de-tianyun', 'US-NY' => 'us-ny', 'US-SM' => 'us-3sm', 'US-LA' => 'us-moreplus', 'CA' => 'ca'] as $code => $route) {
            $order = $this->orderAt($w[$code], 'QUEUE-REVIEW-'.$code);
            $this->actingAs($actor)->patchJson("/orders/{$order->id}/workflow-status", [
                'workflow_status' => 'sending', 'expected_workflow_revision' => 0,
            ])->assertOk();
            $this->get('/logistics/oversea/'.$route.'?view=review')->assertOk()
                ->assertInertia(fn (Assert $p) => $p->where('rows.total', 1)->where('viewCounts.pending', 0));
            $this->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $this->get('/logistics/oversea/'.$route.'?view=pending')->assertOk()
                ->assertInertia(fn (Assert $p) => $p->where('rows.total', 1)->where('viewCounts.review', 0));
        }
        foreach (['DE' => 'de-tianyun', 'US-NY' => 'us-ny', 'US-SM' => 'us-3sm'] as $code => $route) {
            foreach ([['2', 'oms_create_confirmed', null, 'issued'], ['4', 'oms_create_confirmed', null, 'exceptions'],
                [null, 'blocked_preflight_error', 'PREFLIGHT_FAILED', 'exceptions']] as [$omsStatus, $state, $failure, $view]) {
                $order = $this->orderAt($w[$code], 'QUEUE-'.$code.'-'.str_replace('_', '-', $state).'-'.$omsStatus);
                $order->forceFill(['workflow_status' => 'pending_review'])->save();
                $this->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
                XlwmsDispatchAttempt::query()->create([
                    'order_id' => $order->id, 'warehouse_id' => $w[$code]->id,
                    'third_order_no' => 'BYL-ERP-'.$order->id,
                    'state' => $state, 'request_fingerprint' => str_repeat('f', 64),
                    'oms_order_no' => $omsStatus ? 'OMS-'.$order->id : null,
                    'oms_status_code' => $omsStatus, 'failure_code' => $failure,
                ]);
                self::assertSame('sending', $order->fresh()->workflow_status);
                self::assertSame($view, app(OverseaWarehouseQueueQuery::class)->destination($order->id));
                foreach (['review', 'stockout', 'pending', 'issued', 'shipped', 'exceptions'] as $candidate) {
                    $response = $this->get('/logistics/oversea/'.$route.'?view='.$candidate.'&search='.$order->erp_order_id)->assertOk();
                    self::assertSame($candidate === $view ? 1 : 0, $response->viewData('page')['props']['rows']['total'], $code.' '.$state.' '.$omsStatus.' '.$candidate);
                }
            }
        }
        Http::assertNothingSent();
    }

    public function test_operator_can_restore_manual_exception_across_all_overseas_warehouses(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view', 'orders.edit']);
        $w = $this->warehouses();
        $this->actingAs($actor);
        Http::preventStrayRequests();
        foreach (['DE', 'US-NY', 'US-SM', 'US-LA', 'CA'] as $code) {
            $o = $this->orderAt($w[$code], 'RESOLVE-'.$code);
            $this->post('/logistics/oversea/orders/'.$o->id.'/approve')->assertRedirect();
            $o->fresh()->forceFill(['workflow_status' => 'exception'])->save();
            self::assertSame('exceptions', app(OverseaWarehouseQueueQuery::class)->destination($o->id));
            $this->postJson('/logistics/orders/'.$o->id.'/resolve-workbench-exception', [
                'expected_workflow_revision' => $o->fresh()->workflow_revision,
            ])->assertOk()->assertJsonPath('destination', 'pending');
            self::assertSame('pending', app(OverseaWarehouseQueueQuery::class)->destination($o->id));
            self::assertSame('pending', $o->fresh()->shipment->shipment_status);
            self::assertNull($o->fresh()->shipment->tracking_number);
        }
        Http::assertNothingSent();
    }

    public function test_manual_takeover_preserves_identity_and_blocks_dispatch_claim_across_warehouses(): void
    {
        config(['shipout.production_retry_enabled' => false, 'shipout.production_retry_contract_verified' => false,
            'shipout.production_retry_canary_order_id' => 0, 'shipout.production_read_enabled' => false,
            'shipout.production_dispatch_enabled' => false, 'shipout.production_v1_read_enabled' => false,
            'shipout.production_v1_dispatch_enabled' => false]);
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view']);
        $viewer = $this->userWith(['logistics.view', 'orders.view']);
        $w = $this->warehouses();
        Http::fake();
        foreach (['DE', 'US-NY', 'US-SM', 'US-LA', 'CA'] as $code) {
            $o = $this->orderAt($w[$code], 'TAKEOVER-'.$code);
            $this->actingAs($actor)->post('/logistics/oversea/orders/'.$o->id.'/approve')->assertRedirect();
            $o->fresh()->forceFill(['workflow_status' => 'exception'])->save();
            $before = $o->fresh()->getAttributes();
            $shipment = $o->fresh()->shipment->getAttributes();
            $url = '/logistics/orders/'.$o->id.'/manual-takeover';
            $body = ['expected_workflow_revision' => $o->fresh()->workflow_revision];
            $this->actingAs($viewer)->postJson($url, $body)->assertForbidden();
            $this->actingAs($actor)->postJson($url, $body)->assertOk()->assertJsonPath('provider_post', false);
            $this->assertSame($before, $o->fresh()->getAttributes());
            $this->assertSame($shipment, $o->fresh()->shipment->getAttributes());
            $this->assertDatabaseHas('order_operational_markers', ['order_id' => $o->id, 'marker' => 'warehouse_manual_takeover']);
            $this->assertSame('exceptions', app(OverseaWarehouseQueueQuery::class)->destination($o->id));
            try {
                DB::transaction(fn () => AllocationDispatchFence::lock($o->id,
                    AllocationDispatchFence::revision($o->fresh())));
                self::fail('manual takeover must block dispatch claim');
            } catch (HttpException $e) {
                self::assertSame(409, $e->getStatusCode());
            }
        }
        Http::assertNothingSent();
    }

    public function test_cross_branch_cost_hold_and_takeover_are_independent_for_all_warehouses(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view']);
        $w = $this->warehouses();
        Http::fake();
        foreach (['DE', 'US-NY', 'US-SM', 'US-LA', 'CA'] as $i => $code) {
            $o = $this->orderAt($w[$code], 'JOINT-'.$code);
            $this->actingAs($actor)->post('/logistics/oversea/orders/'.$o->id.'/approve')->assertRedirect();
            $carrier = Carrier::query()->firstOrCreate(['name' => 'JointCarrier'], ['name_en' => 'JointCarrier', 'is_active' => true]);
            $carrier->services()->firstOrCreate(['service_value' => 'JointService'], ['service_key' => 'joint-service', 'is_active' => true, 'sort_order' => 1]);
            $o->shipment()->update(['carrier' => 'JointCarrier', 'service' => 'JointService']);
            $o->operationalMarkers()->create(['marker' => 'warehouse_manual_takeover', 'marked_by' => $actor->id, 'marked_at' => now()]);
            $hold = FulfillmentAllocation::query()->create(['order_id' => $o->id, 'status' => 'cost_review_pending', 'decision_source' => 'manual', 'plan_snapshot' => []]);
            $url = '/logistics/oversea/orders/'.$o->id.'/manual-takeover-ship';
            $body = ['tracking_number' => 'JOINT-TRACK-'.$i, 'outbound_reference' => 'JOINT-OUT-'.$i, 'confirmed' => true, 'expected_workflow_revision' => $o->fresh()->workflow_revision];
            $this->postJson($url, $body)->assertConflict();
            $this->assertDatabaseHas('shipments', ['order_id' => $o->id, 'shipment_status' => 'pending', 'tracking_number' => null]);
            $hold->update(['status' => 'submitted']);
            try {
                DB::transaction(fn () => AllocationDispatchFence::lock($o->id, AllocationDispatchFence::revision($o->fresh())));
                self::fail('takeover must still block automatic claim after cost approval');
            } catch (HttpException $e) {
                self::assertSame(409, $e->getStatusCode());
                self::assertStringContainsString('人工接管', $e->getMessage());
            }
            $this->postJson($url, $body)->assertOk()->assertJsonPath('order_id', $o->id);
            $this->assertDatabaseHas('shipments', ['order_id' => $o->id, 'shipment_status' => 'shipped', 'tracking_number' => $body['tracking_number']]);
            $this->postJson($url, $body)->assertConflict();
        }
        Http::assertNothingSent();
    }

    public function test_taken_over_order_can_confirm_real_shipment_on_same_identity_for_all_warehouses(): void
    {
        config(['shipout.production_retry_enabled' => false, 'shipout.production_retry_contract_verified' => false,
            'shipout.production_retry_canary_order_id' => 0, 'shipout.production_read_enabled' => false,
            'shipout.production_dispatch_enabled' => false, 'shipout.production_v1_read_enabled' => false,
            'shipout.production_v1_dispatch_enabled' => false]);
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view']);
        $viewer = $this->userWith(['logistics.view', 'orders.view']);
        $w = $this->warehouses();
        Http::fake();
        foreach (['DE', 'US-NY', 'US-SM', 'US-LA', 'CA'] as $i => $code) {
            $o = $this->orderAt($w[$code], 'TAKEOVER-SHIP-'.$code);
            $this->actingAs($actor)->post('/logistics/oversea/orders/'.$o->id.'/approve')->assertRedirect();
            $carrier = Carrier::query()->firstOrCreate(['name' => 'UATCarrier'], ['name_en' => 'UATCarrier', 'is_active' => true]);
            $carrier->services()->firstOrCreate(['service_value' => 'UATService'], ['service_key' => 'uat-service', 'is_active' => true, 'sort_order' => 1]);
            $o->shipment()->update(['carrier' => 'UATCarrier', 'service' => 'UATService']);
            $o->operationalMarkers()->create(['marker' => 'warehouse_manual_takeover', 'marked_by' => $actor->id, 'marked_at' => now()]);
            $url = '/logistics/oversea/orders/'.$o->id.'/manual-takeover-ship';
            $body = ['tracking_number' => 'UATTRACKING1234'.$i, 'outbound_reference' => 'OUTBOUND-'.$i,
                'confirmed' => true, 'expected_workflow_revision' => $o->fresh()->workflow_revision];
            $this->actingAs($viewer)->postJson($url, $body)->assertForbidden();
            $this->actingAs($actor)->postJson($url, array_replace($body, ['confirmed' => false]))->assertUnprocessable();
            $this->postJson($url, array_replace($body, ['expected_workflow_revision' => $body['expected_workflow_revision'] + 1]))->assertConflict();
            $this->postJson($url, $body)->assertOk()->assertJsonPath('status', 'shipped')->assertJsonPath('order_id', $o->id)->assertJsonPath('provider_post', false);
            $this->assertDatabaseHas('shipments', ['order_id' => $o->id, 'shipment_status' => 'shipped', 'tracking_number' => $body['tracking_number']]);
            $this->assertStringContainsString($body['outbound_reference'], $o->fresh()->shipment->logistics_note);
            $this->assertDatabaseHas('orders', ['id' => $o->id, 'erp_order_id' => 'TAKEOVER-SHIP-'.$code]);
            $this->postJson($url, $body)->assertConflict();
        }
        Http::assertNothingSent();
    }

    public function test_authorized_manual_shipment_persists_without_fifo_lots_in_both_entrypoints(): void
    {
        config(['warehouse_storage_aging.fifo_consumption_enabled' => true]);
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view']);
        $viewer = $this->userWith(['logistics.view', 'orders.view']);
        $warehouses = $this->warehouses();
        Http::fake();
        foreach (['DE', 'US-NY', 'US-SM', 'US-LA', 'CA'] as $i => $code) {
            foreach ([false, true] as $takeover) {
                $o = $this->orderAt($warehouses[$code], 'FIFO-MANUAL-'.$code.'-'.(int) $takeover);
                $this->actingAs($actor)->post('/logistics/oversea/orders/'.$o->id.'/approve')->assertRedirect();
                $carrier = Carrier::query()->firstOrCreate(['name' => 'FifoCarrier'], ['name_en' => 'FifoCarrier', 'is_active' => true]);
                $carrier->services()->firstOrCreate(['service_value' => 'FifoService'], ['service_key' => 'fifo-service', 'is_active' => true, 'sort_order' => 1]);
                $o->shipment()->update(['carrier' => 'FifoCarrier', 'service' => 'FifoService']);
                $tracking = 'FIFO-TRACK-'.$i.'-'.(int) $takeover;
                if ($takeover) {
                    $o->operationalMarkers()->create(['marker' => 'warehouse_manual_takeover', 'marked_by' => $actor->id, 'marked_at' => now()]);
                    $url = '/logistics/oversea/orders/'.$o->id.'/manual-takeover-ship';
                    $body = ['tracking_number' => $tracking, 'outbound_reference' => 'FIFO-OUT-'.$i, 'confirmed' => true, 'expected_workflow_revision' => $o->fresh()->workflow_revision];
                    $this->actingAs($viewer)->postJson($url, $body)->assertForbidden();
                    $this->actingAs($actor)->postJson($url, $body)->assertOk()->assertJsonPath('provider_post', false);
                } else {
                    $url = '/logistics/orders/'.$o->id.'/ship';
                    $body = ['warehouse_id' => $warehouses[$code]->id, 'carrier' => 'FifoCarrier', 'service' => 'FifoService', 'tracking_number' => $tracking, 'shipped_at' => '2026-12-04T01:40:00Z'];
                    $this->actingAs($viewer)->post($url, $body)->assertForbidden();
                    $this->actingAs($actor)->post($url, $body)->assertRedirect();
                }
                $this->assertDatabaseHas('orders', ['id' => $o->id, 'order_status' => 'shipped']);
                $this->assertDatabaseHas('shipments', ['order_id' => $o->id, 'shipment_status' => 'shipped', 'tracking_number' => $tracking]);
                $audit = AuditRecord::query()->where('action', 'shipment.warehouse_cost_reconciliation_pending')->where('entity_id', $o->shipment->id)->sole();
                $this->assertStringContainsString('sellable_fifo_lot_missing', json_encode($audit));
            }
        }
        $this->assertDatabaseCount('warehouse_inventory_lots', 0);
        $this->assertDatabaseCount('warehouse_inventory_lot_consumptions', 0);
        $this->assertDatabaseCount('warehouse_storage_aging_accruals', 0);
        Http::assertNothingSent();
    }

    public function test_us_sm_proven_local_precreate_exception_can_be_restored_by_employee(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view']);
        $w = $this->warehouses();
        $o = $this->orderAt($w['US-SM'], 'SM-LOCAL-RECOVERY');
        $this->actingAs($actor)->post('/logistics/oversea/orders/'.$o->id.'/approve')->assertRedirect();
        $a = XlwmsDispatchAttempt::query()->create([
            'order_id' => $o->id, 'warehouse_id' => $w['US-SM']->id,
            'third_order_no' => 'BYL-ERP-'.$o->id, 'state' => 'batch_blocked',
            'request_fingerprint' => str_repeat('f', 64), 'failure_code' => 'preflight_blocked',
        ]);
        $q = app(OverseaWarehouseQueueQuery::class);
        $this->assertSame('exceptions', $q->destination($o->id));
        $url = '/logistics/orders/'.$o->id.'/resolve-workbench-exception';
        $body = ['expected_workflow_revision' => $o->fresh()->workflow_revision, 'risk_protocol' => true];
        Http::fake();
        $token = $this->postJson($url, $body)->assertConflict()->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
        $this->assertSame('exceptions', $q->destination($o->id));
        $this->postJson($url, $body + ['risk_confirmation' => $token])->assertOk()->assertJsonPath('destination', 'pending');
        $this->assertSame('pending', $q->destination($o->id));
        $this->assertDatabaseHas('xlwms_dispatch_attempts', ['id' => $a->id, 'state' => 'batch_blocked', 'failure_code' => 'preflight_blocked']);
        $this->assertDatabaseHas('order_operational_markers', ['order_id' => $o->id, 'marker' => 'warehouse_retry_released']);
        $a->forceFill(['oms_order_no' => 'REAL-OMS-DO-NOT-RESET', 'oms_status_code' => '4'])->save();
        $this->assertSame('exceptions', $q->destination($o->id));
        $this->assertFalse(WarehouseDispatchStatus::canRetryLocalBlock($a));
        Http::assertNothingSent();
    }

    public function test_resolve_exception_requires_operator_and_refuses_uncertain_create(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view']);
        $viewer = $this->userWith(['logistics.view', 'orders.view']);
        $w = $this->warehouses();
        $o = $this->orderAt($w['DE'], 'RESOLVE-UNSAFE');
        $this->actingAs($actor)->post('/logistics/oversea/orders/'.$o->id.'/approve')->assertRedirect();
        XlwmsDispatchAttempt::query()->create([
            'order_id' => $o->id, 'warehouse_id' => $w['DE']->id,
            'third_order_no' => 'BYL-ERP-'.$o->id, 'state' => 'uncertain_manual_reconcile',
            'request_fingerprint' => str_repeat('f', 64), 'failure_code' => 'DE_OMS_CREATE_UNCERTAIN',
        ]);
        $url = '/logistics/orders/'.$o->id.'/resolve-workbench-exception';
        $body = ['expected_workflow_revision' => $o->fresh()->workflow_revision];
        Http::fake();
        $this->actingAs($viewer)->postJson($url, $body)->assertForbidden();
        $this->actingAs($actor)->postJson($url, $body)->assertConflict();
        self::assertSame('exceptions', app(OverseaWarehouseQueueQuery::class)->destination($o->id));
        $this->assertDatabaseMissing('order_operational_markers', ['order_id' => $o->id, 'marker' => 'warehouse_retry_released']);
        Http::assertNothingSent();
    }

    public function test_ny_auto_submit_draft_waits_in_issued_then_times_out_or_surfaces_label_error(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view', 'orders.edit']);
        $w = $this->warehouses();
        $this->actingAs($actor);
        $o = $this->orderAt($w['US-NY'], 'NY-LABEL-WAIT');
        $this->post('/logistics/oversea/orders/'.$o->id.'/approve')->assertRedirect();
        $a = XlwmsDispatchAttempt::query()->create([
            'order_id' => $o->id, 'warehouse_id' => $w['US-NY']->id,
            'third_order_no' => 'BYL-ERP-'.$o->id, 'state' => 'oms_create_confirmed',
            'request_fingerprint' => str_repeat('f', 64), 'oms_order_no' => 'NY-LABEL-001', 'oms_status_code' => '0',
        ]);
        $q = app(OverseaWarehouseQueueQuery::class);
        self::assertSame('issued', $q->destination($o->id));
        $a->forceFill(['created_at' => now()->subMinutes(31)])->save();
        self::assertSame('exceptions', $q->destination($o->id));
        $a->forceFill(['created_at' => now(), 'oms_status_code' => '7'])->save();
        self::assertSame('exceptions', $q->destination($o->id));
        $a->forceFill(['oms_status_code' => '2'])->save();
        self::assertSame('issued', $q->destination($o->id));
        self::assertNull($o->fresh()->shipment->tracking_number);
    }

    public function test_provider_failure_cannot_disappear_behind_warehouse_stockout(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view', 'orders.edit']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['DE'], 'QUEUE-STOCKOUT-CONFLICT');
        $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/stockout")->assertRedirect();
        XlwmsDispatchAttempt::query()->create([
            'order_id' => $order->id, 'warehouse_id' => $w['DE']->id,
            'third_order_no' => 'BYL-ERP-'.$order->id, 'state' => 'blocked_preflight_error',
            'request_fingerprint' => str_repeat('f', 64), 'failure_code' => 'PREFLIGHT_FAILED',
        ]);
        Http::preventStrayRequests();
        foreach (['review', 'stockout', 'pending', 'issued', 'shipped', 'exceptions'] as $view) {
            $this->get('/logistics/oversea/de-tianyun?view='.$view)->assertOk()
                ->assertInertia(fn (Assert $p) => $p->where('rows.total', $view === 'exceptions' ? 1 : 0));
        }
        $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $order->id, 'status' => 'stockout']);
        $this->assertDatabaseHas('xlwms_dispatch_attempts', ['order_id' => $order->id, 'state' => 'blocked_preflight_error']);
        Http::assertNothingSent();
    }

    public function test_exact_allowlist_exposed_only_to_real_logistics_operator_and_other_warehouses_unchanged(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-SM'], '007-OMS-SEND-ALLOWLIST');
        config()->set('xlwms.live_dispatch_enabled', true);
        config()->set('xlwms.live_order_id', $order->id);
        $this->actingAs($operator)->get('/logistics/oversea/us-3sm?view=review')
            ->assertInertia(fn (Assert $page) => $page->where('xlwmsAuthorizedOrderId', $order->id));
        $this->actingAs($viewer)->get('/logistics/oversea/us-3sm?view=review')
            ->assertInertia(fn (Assert $page) => $page->where('xlwmsAuthorizedOrderId', 0));
        $this->actingAs($operator)->get('/logistics/oversea/us-moreplus?view=review')
            ->assertInertia(fn (Assert $page) => $page->where('xlwmsAuthorizedOrderId', 0));
    }

    public function test_historical_cancelled_oms_attempt_does_not_block_erp_manual_ship(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-SM'], '007-OMS-CANCELLED-NO-MANUAL');
        $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        XlwmsDispatchAttempt::query()->create([
            'order_id' => $order->id, 'warehouse_id' => $warehouses['US-SM']->id,
            'third_order_no' => 'BYL-ERP-'.$order->id, 'state' => 'draft_cancelled_confirmed',
            'request_fingerprint' => str_repeat('e', 64),
            'oms_order_no' => 'OBS-CANCELLED-2', 'oms_status_code' => '4',
        ]);
        Http::preventStrayRequests();
        Http::fake();
        $this->actingAs($operator)->post(
            "/logistics/oversea/us-3sm/orders/{$order->id}/manual-ship",
            ['tracking_number' => '9400111899223856928501']
        )->assertRedirect('/logistics/oversea/us-3sm?view=shipped')->assertSessionHas('success');
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'shipped', 'tracking_number' => '9400111899223856928501',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'order_status' => 'shipped',
        ]);
        // No Woo reference: ERP still ships, AfterShip reports attention.
        // Neither historical OMS state nor the confirmation makes any OMS request.
        Http::assertNothingSent();
        $this->assertDatabaseMissing('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
        ]);
    }

    public function test_legacy_lowercase_us_la_code_is_normalized_across_page_approval_and_reopen(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $warehouses['US-LA']->forceFill(['code' => 'us-la'])->save();
        $order = $this->orderAt($warehouses['US-LA']->fresh(), '007-OVERSEA-USLA-LEGACY');

        $this->actingAs($user)->get('/logistics/oversea/us-moreplus?view=review')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('warehouse.code', 'US-LA')
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $order->id)
            ->where('rows.data.0.carrier', 'USPS'));

        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'warehouse_id' => $warehouses['US-LA']->id,
            'carrier' => 'USPS',
            'shipment_status' => 'pending',
        ]);
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id,
            'status' => 'approved',
            'reviewed_warehouse_id' => $warehouses['US-LA']->id,
        ]);

        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/reopen-review")
            ->assertRedirect('/logistics/oversea/us-moreplus?view=review');
    }

    public function test_reallocated_pending_order_advances_through_real_overseas_review(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-SM'], 'UAT-STALE-ALLOCATION', 'US');
        $order->shipment->forceFill(['warehouse_id' => null])->save();
        $order->forceFill([
            'workflow_status' => 'pending_allocation', 'workflow_revision' => 1,
            'routing_warehouse_code' => 'UNASSIGNED', 'routing_revision' => 1,
        ])->save();

        $this->actingAs($user)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-SM', 'expected_routing_revision' => 1,
        ])->assertOk();
        self::assertSame('pending_review', $order->fresh()->workflow_status);
        $this->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $order->refresh();
        self::assertSame('sending', $order->workflow_status);
        self::assertSame('approved', $order->shipment->overseaReview->status);
        self::assertSame('pending', $order->shipment->shipment_status);
        self::assertNull($order->shipment->tracking_number);
        self::assertSame('pending', app(OverseaWarehouseQueueQuery::class)->destination($order->id));
    }

    public function test_approval_moves_order_from_review_to_pending_and_persists_default_carrier(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['DE'], '007-OVERSEA-APPROVE', 'DE');

        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();

        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id,
            'status' => 'approved',
            'reviewed_warehouse_id' => $warehouses['DE']->id,
        ]);
        $this->assertDatabaseHas('audit_records', [
            'action' => 'oversea.review_approve', 'actor_id' => $user->id,
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'warehouse_id' => $warehouses['DE']->id,
            'carrier' => 'DHL',
            'shipment_status' => 'pending',
        ]);

        $this->actingAs($user)->get('/logistics/oversea/de-tianyun?view=pending')->assertInertia(
            fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.order_id', $order->id)
                ->where('rows.data.0.reviewer_name', $user->name)
                ->where('rows.data.0.reviewed_at', fn ($date) => is_string($date) && $date !== '')
        );
        $this->actingAs($user)->get('/logistics/oversea/de-tianyun?view=review')->assertInertia(
            fn (Assert $page) => $page->where('rows.total', 0)
        );
    }

    public function test_approved_order_can_be_reopened_for_review_and_reassignment(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007-OVERSEA-REOPEN');

        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve", ['note' => '审核通过'])->assertRedirect();
        $response = $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/reopen-review");
        $response->assertRedirect('/logistics/oversea/us-moreplus?view=review');

        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id, 'status' => 'pending', 'progress' => 'pending_review',
            'reviewed_warehouse_id' => null, 'reviewed_by' => null, 'reviewed_at' => null,
        ]);
        $this->assertDatabaseHas('audit_records', [
            'action' => 'oversea.review_reopen', 'actor_id' => $user->id,
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $warehouses['US-LA']->id, 'carrier' => 'USPS',
        ]);
    }

    public function test_dede_can_change_warehouse_and_carrier_follows_the_new_warehouse(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007-OVERSEA-CHANGE');

        $this->actingAs($user)->patch("/logistics/oversea/orders/{$order->id}/draft", [
            'warehouse_id' => $warehouses['CA']->id,
            'note' => 'Vita 仓库选择错误',
        ])->assertRedirect();

        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'warehouse_id' => $warehouses['CA']->id,
            'carrier' => 'Canada Post',
        ]);
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id,
            'submitted_warehouse_id' => $warehouses['US-LA']->id,
            'status' => 'pending',
            'note' => 'Vita 仓库选择错误',
        ]);
    }

    public function test_inline_review_warehouse_change_returns_persisted_route_and_keeps_review(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], 'INLINE-REVIEW-CHANGE');
        $order->forceFill(['routing_warehouse_code' => 'US-LA', 'routing_revision' => 1, 'workflow_status' => 'pending_review'])->save();
        Http::fake();
        $url = "/logistics/oversea/orders/{$order->id}/draft";
        $this->actingAs($actor)->patchJson($url, [
            'warehouse_id' => $w['CA']->id, 'expected_warehouse_id' => $w['US-LA']->id,
        ])->assertOk()->assertJsonPath('warehouse_id', $w['CA']->id)
            ->assertJsonPath('routing_warehouse.code', 'CA')->assertJsonPath('routing_warehouse.revision', 2)
            ->assertJsonPath('review_status', 'pending')->assertJsonPath('carrier', 'Canada Post')
            ->assertJsonPath('auto_shipped', false);
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $w['CA']->id]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'routing_warehouse_code' => 'CA']);
        $this->get('/logistics/oversea?view=review')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)->where('rows.data.0.warehouse_id', $w['CA']->id));
        $this->patchJson($url, ['warehouse_id' => $w['US-NY']->id, 'expected_warehouse_id' => $w['US-LA']->id])
            ->assertStatus(409);
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $w['CA']->id]);
        Http::assertNothingSent();
    }

    public function test_local_exception_can_change_warehouse_and_returns_to_review_without_provider_write(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], 'INLINE-EXCEPTION-CHANGE');
        $order->forceFill(['workflow_status' => 'exception', 'routing_warehouse_code' => 'US-LA'])->save();
        Http::fake();
        $this->actingAs($actor)->patchJson("/logistics/oversea/orders/{$order->id}/draft", [
            'warehouse_id' => $w['US-NY']->id, 'expected_warehouse_id' => $w['US-LA']->id,
        ])->assertOk()->assertJsonPath('warehouse_id', $w['US-NY']->id)
            ->assertJsonPath('review_status', 'pending')->assertJsonPath('auto_shipped', false);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'workflow_status' => 'pending_review', 'routing_warehouse_code' => 'US-NY']);
        $this->assertSame('review', app(OverseaWarehouseQueueQuery::class)->destination($order->id));
        Http::assertNothingSent();
    }

    public function test_inline_warehouse_change_cannot_bypass_enabled_cost_review_or_pending_hold(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], 'JOINT-INLINE-COST-REVIEW');
        $url = "/logistics/oversea/orders/{$order->id}/draft";
        $payload = ['warehouse_id' => $w['US-NY']->id, 'expected_warehouse_id' => $w['US-LA']->id];
        Http::fake();
        DB::table('allocation_cost_review_settings')->where('id', 1)->update(['enabled' => true]);
        $this->actingAs($actor)->patchJson($url, $payload)->assertConflict();
        DB::table('allocation_cost_review_settings')->where('id', 1)->update(['enabled' => false]);
        FulfillmentAllocation::query()->create(['order_id' => $order->id, 'status' => 'cost_review_pending', 'decision_source' => 'manual', 'plan_snapshot' => []]);
        $this->patchJson($url, $payload)->assertConflict();
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $w['US-LA']->id, 'shipment_status' => 'pending']);
        $this->assertDatabaseHas('fulfillment_allocations', ['order_id' => $order->id, 'status' => 'cost_review_pending']);
        Http::assertNothingSent();
    }

    public function test_inline_warehouse_change_cannot_overwrite_tracking(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], 'INLINE-TRACKING-GUARD');
        $order->shipment()->update(['tracking_number' => 'TRACKING-EXISTS']);
        $this->actingAs($actor)->patchJson("/logistics/oversea/orders/{$order->id}/draft", [
            'warehouse_id' => $w['CA']->id, 'expected_warehouse_id' => $w['US-LA']->id,
        ])->assertStatus(409);
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $w['US-LA']->id, 'tracking_number' => 'TRACKING-EXISTS']);
    }

    public function test_manual_carrier_override_survives_approval(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007-OVERSEA-MANUAL-CARRIER');

        $this->actingAs($user)->patch("/logistics/oversea/orders/{$order->id}/draft", [
            'carrier' => 'FedEx',
        ])->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'carrier' => 'FedEx', 'carrier_selection_source' => 'manual',
        ]);

        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'carrier' => 'FedEx', 'carrier_selection_source' => 'manual',
        ]);
    }

    public function test_all_overseas_pending_allows_authorized_shipping_actions_without_unlocking_other_views(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['DE'], '007-OVERSEA-ALL-PENDING-OPERATE', 'DE');
        $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->actingAs($operator)->get('/logistics/oversea?view=pending')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canOperate', true)
                ->where('rows.data.0.warehouse_code', 'DE'));
        $this->actingAs($operator)->get('/logistics/oversea?view=all')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canOperate', false));
        $this->actingAs($viewer)->get('/logistics/oversea?view=pending')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canOperate', false));
    }

    public function test_amazon_column_preferences_are_account_and_view_scoped_without_overwriting_legacy_warehouse_layout(): void
    {
        config(['order_field_registry.pilot' => true]);
        $operator = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view']);
        $viewer = $this->userWith(['logistics.view', 'orders.view']);
        $this->warehouses();
        $amazon = Warehouse::query()->where('code', 'US-AMZ')->firstOrFail();
        $this->orderAt($amazon, '007-AMZ-COLUMNS-UAT');
        $preferences = app(UserUiPreferenceService::class);
        $legacyKey = 'grid.logistics.oversea.review.global.v1';
        $amazonKey = 'grid.logistics.oversea.us-amz.review.global.v1';
        $legacy = ['version' => 1, 'columns' => [
            ['colId' => 'dispatch', 'hide' => false], ['colId' => 'oms_order', 'hide' => false], ['colId' => 'of__orders__currency', 'hide' => false],
        ], 'pinnedLeft' => 1, 'pinnedRight' => 1, 'density' => 'compact', 'pageSize' => 50];
        $preferences->put($operator, $legacyKey, $legacy);
        $storedLegacy = $preferences->get($operator, $legacyKey);
        $this->actingAs($operator)->get('/logistics/oversea/us-amz?view=review')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('gridPreferenceNamespace', $amazonKey)->where('orderFields.selected', []));
        $this->assertSame($storedLegacy, $preferences->get($operator, $legacyKey));
        $this->assertNull($preferences->get($operator, $amazonKey));
        $revision = $this->actingAs($operator)->getJson('/ui/preferences/'.$amazonKey)->assertOk()->json('revision');
        $amazonLayout = ['version' => 1, 'columns' => [['colId' => 'of__orders__order_date', 'hide' => false]],
            'pinnedLeft' => 0, 'pinnedRight' => 0, 'fixedLeftIds' => [], 'fixedRightIds' => [], 'density' => 'compact', 'pageSize' => 50];
        $this->putJson('/ui/preferences/'.$amazonKey, ['value' => $amazonLayout, 'baseRevision' => $revision])->assertOk();
        $storedAmazonLayout = $preferences->get($operator, $amazonKey);
        $this->get('/logistics/oversea/us-amz?view=review')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('gridPreferenceNamespace', $amazonKey)
                ->where('orderFields.selected', ['of__orders__order_date']));
        $this->get('/logistics/oversea/us-amz?view=pending')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('gridPreferenceNamespace', 'grid.logistics.oversea.us-amz.pending.global.v1')->where('orderFields.selected', []));
        foreach (['', '/us-ny', '/us-moreplus', '/us-3sm', '/de-tianyun', '/ca'] as $scope) {
            $this->get('/logistics/oversea'.$scope.'?view=review')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('gridPreferenceNamespace', $legacyKey)
                    ->where('orderFields.selected', ['of__orders__currency']));
        }
        $this->assertSame($storedLegacy, $preferences->get($operator, $legacyKey));
        $this->actingAs($viewer)->get('/logistics/oversea/us-amz?view=review')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('gridPreferenceNamespace', $amazonKey)->where('orderFields.selected', []));
        $this->assertNull($preferences->get($viewer, $amazonKey));
        $this->assertSame($storedAmazonLayout, $preferences->get($operator, $amazonKey));
    }

    public function test_amazon_manual_warehouse_workbench_reviews_legacy_and_manually_ships_without_stock_or_provider_dispatch(): void
    {
        Http::fake();
        config(['warehouse_final_sku.require_verified_mapping' => true]);
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $this->warehouses();
        $amazon = Warehouse::query()->where('code', 'US-AMZ')->firstOrFail();
        $order = $this->orderAt($amazon, '007-AMZ-MANUAL-UAT');
        $order->forceFill(['routing_warehouse_code' => 'US-AMZ'])->save();
        $this->assertDatabaseMissing('oversea_warehouse_reviews', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('warehouse_inventory', ['warehouse_id' => $amazon->id]);
        $this->assertDatabaseMissing('product_warehouse_skus', ['warehouse_id' => $amazon->id]);
        $this->actingAs($viewer)->get('/logistics/oversea/us-amz?view=review')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('warehouseKey', 'us-amz')
                ->where('warehouse.code', 'US-AMZ')->where('warehouse.label', '亚马逊仓库发货')
                ->where('rows.data.0.order_id', $order->id)->where('rows.data.0.review_status', 'pending')
                ->where('canOperate', false)->where('canReview', false));
        $this->actingAs($operator)->get('/logistics/oversea?view=review')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.0.warehouse_code', 'US-AMZ'));
        $url = "/logistics/oversea/orders/{$order->id}/manual-ship";
        $this->actingAs($viewer)->post($url, ['tracking_number' => 'AMZ-UAT-TRACKING'])->assertForbidden();
        $this->actingAs($operator)->post($url, ['tracking_number' => 'AMZ-UAT-TRACKING'])->assertStatus(409);
        $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $order->id, 'status' => 'approved', 'reviewed_warehouse_id' => $amazon->id]);
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'carrier' => null, 'shipment_status' => 'pending']);
        $this->actingAs($operator)->get('/logistics/oversea/us-amz?view=pending')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.0.order_id', $order->id)->where('canOperate', true));
        $this->actingAs($operator)->post($url, ['tracking_number' => 'AMZ-UAT-TRACKING'])->assertStatus(422);
        $this->actingAs($operator)->patchJson("/logistics/oversea/orders/{$order->id}/draft", [
            'tracking_number' => 'AMZ-UAT-TRACKING', 'confirm_shipped' => true,
        ])->assertStatus(409);
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'tracking_number' => null, 'shipment_status' => 'pending']);

        $carrier = Carrier::query()->firstOrCreate(['name' => 'USPS'], ['name_en' => 'USPS', 'name_zh' => '美国邮政', 'is_active' => true]);
        $carrier->services()->firstOrCreate(['service_value' => 'USPS Priority Mail'], ['service_key' => 'amz-uat-priority', 'is_active' => true, 'sort_order' => 1]);
        $this->actingAs($operator)->patch("/logistics/oversea/orders/{$order->id}/draft", ['carrier' => 'USPS', 'service' => 'USPS Priority Mail'])->assertRedirect();
        $this->actingAs($operator)->get('/logistics/oversea/us-amz/export')->assertNotFound();
        $this->actingAs($operator)->post('/logistics/oversea/us-amz/tracking-import/preview')->assertNotFound();
        $this->actingAs($operator)->post($url, ['tracking_number' => 'AMZ-UAT-TRACKING'])->assertRedirect();
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $amazon->id, 'shipment_status' => 'shipped', 'tracking_number' => 'AMZ-UAT-TRACKING']);
        $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('warehouse_inventory', ['warehouse_id' => $amazon->id]);
        $this->assertDatabaseMissing('xlwms_dispatch_attempts', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('shipout_dispatch_attempts', ['order_id' => $order->id]);
        $this->actingAs($operator)->post($url, ['tracking_number' => 'AMZ-UAT-TRACKING'])->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_non_oms_overseas_pending_quick_ship_enforces_approval_and_uses_canonical_tracking_handoff(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $warehouses = $this->warehouses();
        $carrier = Carrier::query()->firstOrCreate(
            ['name' => 'DHL'], ['name_en' => 'DHL', 'name_zh' => '敦豪', 'is_active' => true]);
        $carrier->services()->firstOrCreate(['service_value' => 'DHL PAKET International'], [
            'service_key' => 'uat-paket', 'is_active' => true, 'sort_order' => 1,
        ]);
        $pending = $this->orderAt($warehouses['DE'], '007-OVERSEA-QUICKSHIP-UNAPPROVED', 'DE');
        $url = "/logistics/oversea/orders/{$pending->id}/manual-ship";
        $payload = ['tracking_number' => 'CF123456789DE'];
        $this->actingAs($viewer)->post($url, $payload)->assertForbidden();
        $this->actingAs($operator)->post($url, $payload)->assertStatus(409);
        $this->assertDatabaseHas('shipments', ['order_id' => $pending->id, 'shipment_status' => 'pending']);

        $this->actingAs($operator)->post("/logistics/oversea/orders/{$pending->id}/approve")->assertRedirect();
        // An incomplete warehouse service must never mark this order as shipped.
        $pending->shipment()->update(['service' => null]);
        $this->actingAs($operator)->post($url, $payload)->assertStatus(422);
        $this->assertDatabaseHas('shipments', ['order_id' => $pending->id, 'shipment_status' => 'pending']);

        $this->actingAs($operator)->patch("/logistics/oversea/orders/{$pending->id}/draft", [
            'carrier' => 'DHL', 'service' => 'DHL PAKET International',
        ])->assertRedirect();
        $this->actingAs($operator)->post($url, $payload)->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $pending->id, 'tracking_number' => 'CF123456789DE', 'shipment_status' => 'shipped',
        ]);
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $pending->id, 'status' => 'approved', 'progress' => 'shipped',
        ]);
        $this->assertDatabaseHas('audit_records', ['action' => 'shipment.marked_shipped']);
        $this->actingAs($operator)->post($url, $payload)->assertStatus(409);
    }

    public function test_overseas_quick_ship_includes_moreplus_and_keeps_three_sm_specific_route(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        foreach (['US-LA', 'US-SM'] as $code) {
            $order = $this->orderAt($warehouses[$code], '007-OVERSEA-QUICKSHIP-BLOCK-'.str_replace('-', '', $code));
            $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/manual-ship", [
                'tracking_number' => 'TRACKING12345',
            ])->assertStatus($code === 'US-LA' ? 302 : 409);
            $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'shipment_status' => $code === 'US-LA' ? 'shipped' : 'pending']);
        }
    }

    public function test_all_overseas_pending_rows_preserve_warehouse_code_for_safe_per_warehouse_actions(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['DE'], '007-OVERSEA-ALL-WAREHOUSE-ROUTE', 'DE');
        $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->actingAs($operator)->get('/logistics/oversea?view=pending')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.data.0.order_id', $order->id)
                ->where('rows.data.0.warehouse_code', 'DE'));
    }

    public function test_tracking_number_can_be_entered_before_shipping(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007-OVERSEA-TRACKING');

        $this->actingAs($user)->patch("/logistics/oversea/orders/{$order->id}/draft", [
            'tracking_number' => '9400111899223856928499',
        ])->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'tracking_number' => '9400111899223856928499', 'shipment_status' => 'pending',
        ]);
    }

    public function test_moreplus_usps_tracking_entered_as_remark_is_routed_to_draft_tracking_without_shipping(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], '007-MOREPLUS-MISPLACED-TRACKING');
        $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/approve")
            ->assertRedirect();
        Http::preventStrayRequests();

        $number = '9434650105794040132223';
        $this->actingAs($actor)
            ->patch("/logistics/oversea/orders/{$order->id}/draft", ['note' => $number])
            ->assertRedirect()
            ->assertSessionHas('success', fn ($value) => str_contains($value, 'Tracking No.'));
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'tracking_number' => $number,
            'shipment_status' => 'pending',
        ]);
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id, 'note' => null,
        ]);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_moreplus_tracking_in_remark_cannot_overwrite_existing_or_duplicate_other_order(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $first = $this->orderAt($w['US-LA'], '007-TRACKING-SAFE-1');
        $second = $this->orderAt($w['US-LA'], '007-TRACKING-SAFE-2');
        $number = '9434650105794040132223';
        Http::preventStrayRequests();
        $this->actingAs($actor)
            ->patch("/logistics/oversea/orders/{$first->id}/draft", ['note' => $number])
            ->assertRedirect();
        $this->patch("/logistics/oversea/orders/{$second->id}/draft", ['note' => $number])
            ->assertStatus(409);
        $this->patch("/logistics/oversea/orders/{$first->id}/draft", [
            'note' => '9235990416420904220003',
        ])->assertStatus(409);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $first->id, 'tracking_number' => $number, 'shipment_status' => 'pending',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $second->id, 'tracking_number' => null, 'shipment_status' => 'pending',
        ]);
        Http::assertNothingSent();
    }

    public function test_review_only_operator_cannot_smuggle_tracking_through_moreplus_note(): void
    {
        $viewer = $this->userWith(['logistics.view']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], '007-MOREPLUS-TRACKING-PERMISSION');
        Http::preventStrayRequests();
        $this->actingAs($viewer)
            ->patch("/logistics/oversea/orders/{$order->id}/draft", [
                'note' => '9434650105794040132223',
            ])->assertForbidden();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'tracking_number' => null,
            'shipment_status' => 'pending',
        ]);
        $this->assertDatabaseMissing('oversea_warehouse_reviews', [
            'order_id' => $order->id,
            'note' => '9434650105794040132223',
        ]);
        Http::assertNothingSent();
    }

    public function test_moreplus_human_note_and_other_warehouse_number_remain_notes(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $moreplus = $this->orderAt($w['US-LA'], '007-MOREPLUS-NOTE');
        $other = $this->orderAt($w['US-NY'], '007-NY-NOTE');
        Http::preventStrayRequests();
        $this->actingAs($actor)
            ->patch("/logistics/oversea/orders/{$moreplus->id}/draft", [
                'note' => '等海运 / 缺货',
            ])->assertRedirect();
        $this->patch("/logistics/oversea/orders/{$other->id}/draft", [
            'note' => '9434650105794040132223',
        ])->assertRedirect();
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $moreplus->id, 'note' => '等海运 / 缺货',
        ]);
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $other->id, 'note' => '9434650105794040132223',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $other->id, 'tracking_number' => null,
        ]);
        Http::assertNothingSent();
    }

    public function test_rejection_requires_reason_clears_assignment_and_notifies_all_operations_users(): void
    {
        $dede = $this->userWith(['logistics.view', 'logistics.operate']);
        $opsA = $this->operationsUser('vita-a@example.test');
        $opsB = $this->operationsUser('vita-b@example.test');
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007-OVERSEA-REJECT');

        $this->actingAs($dede)->post("/logistics/oversea/orders/{$order->id}/reject", [])->assertSessionHasErrors('note');
        $this->actingAs($dede)->post("/logistics/oversea/orders/{$order->id}/reject", ['note' => '太贵，退回重新分仓'])->assertRedirect();

        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id,
            'status' => 'rejected',
            'note' => '太贵，退回重新分仓',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'warehouse_id' => null,
            'warehouse_selection_source' => null,
            'carrier' => null,
            'carrier_selection_source' => null,
        ]);

        foreach ([$opsA, $opsB] as $ops) {
            $notification = $ops->notifications()->first();
            $this->assertNotNull($notification);
            $this->assertSame('海外仓分配被驳回', $notification->data['title']);
            $this->assertSame('/logistics/wait-stock', $notification->data['action_url']);
            $this->assertStringContainsString('太贵，退回重新分仓', $notification->data['message']);
        }
    }

    public function test_rejected_oversea_order_can_be_reallocated_and_returns_to_dede_review(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007-OVERSEA-RETRY');
        $this->markAsPaidWooOrder($order, 'WC-OVERSEA-RETRY');
        // Reproduce actual Production: initial Vita allocation was already
        // submitted before Dede rejected the overseas warehouse assignment.
        $order->fulfillmentAllocation()->create([
            'status' => 'submitted', 'decision_source' => 'manual', 'submitted_by' => $operator->id,
        ]);

        $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/reject", [
            'note' => '收件资料有误，请重新核对',
        ])->assertRedirect();
        $this->assertDatabaseHas('audit_records', ['action' => 'oversea.review_reject']);
        $audit = AuditRecord::query()
            ->where('action', 'oversea.review_reject')->firstOrFail();
        $this->assertSame($operator->id, $audit->actor_id);
        $this->assertSame('收件资料有误，请重新核对', $audit->after['reason']);

        $this->actingAs($operator)->get('/logistics/wait-stock?rejected=1')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rejectionCount', 1)
            ->where('orders.total', 1)
            ->where('orders.data.0.allocation_rejection.reason', '收件资料有误，请重新核对')
            ->etc());

        $item = $order->items()->firstOrFail();
        $this->actingAs($operator)->postJson("/logistics/orders/{$order->id}/fulfillment-allocation/manual", [
            'assignments' => [[
                'order_item_id' => $item->id,
                'source_code' => 'US-NY',
                'carrier' => 'USPS',
            ]],
            'decision_note' => 'Vita 确认修改后重新分仓',
        ])->assertOk();

        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id,
            'status' => 'pending',
            'note' => null,
            'reviewed_at' => null,
            'reviewed_by' => null,
        ]);
        $this->actingAs($operator)->get('/logistics/wait-stock?rejected=1')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rejectionCount', 0)
            ->where('orders.total', 0)
            ->etc());
        $this->actingAs($operator)->get('/logistics/oversea/us-ny?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $order->id)
            ->where('rows.data.0.review_status', 'pending')
            ->etc());
    }

    public function test_export_accepts_compatible_noncanonical_order_reference(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], 'LEGACY-NONCANONICAL-ID');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();

        $response = $this->actingAs($user)->get('/logistics/oversea/us-moreplus/export')->assertOk();
        $this->assertSame('LEGACY-NONCANONICAL-ID', $this->xlsxRows($response->getContent())[1][0]);
        $this->assertDatabaseHas('warehouse_order_references', ['order_id' => $order->id, 'reference' => 'LEGACY-NONCANONICAL-ID']);
    }

    public function test_moreplus_export_fails_closed_when_recipient_phone_is_missing(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007erp-0920-c40760');
        $order->address()->update(['phone' => '']);
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();

        $this->actingAs($user)->get('/logistics/oversea/us-moreplus/export')->assertStatus(422);
    }

    public function test_pending_moreplus_orders_download_real_xlsx_block_rows(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007erp-0920-c40761');
        $order->address()->update(['province_state' => 'Colorado', 'city' => 'Boulder', 'postal_code' => '80302']);
        $second = Product::query()->create(['sku' => 'SECOND-SKU', 'name' => 'Second Product', 'product_type' => 'simple', 'is_active' => true]);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouses['US-LA']->id, 'product_id' => $second->id, 'quantity_on_hand' => 100, 'quantity_reserved' => 0]);
        $order->items()->create([
            'product_id' => $second->id,
            'product_summary' => 'Second Product', 'sku' => 'SECOND-SKU', 'quantity' => 3,
            'unit_price' => '10.00', 'line_revenue' => '30.00',
        ]);
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();

        $response = $this->actingAs($user)->get('/logistics/oversea/us-moreplus/export');
        $response->assertOk();
        $this->assertStringContainsString('attachment; filename="007-us-moreplus-orders-', (string) $response->headers->get('content-disposition'));
        $this->assertStringEndsWith('.xlsx"', (string) $response->headers->get('content-disposition'));
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('content-type'));

        $rows = $this->xlsxRows($response->getContent());
        $this->assertSame('Order NO', $rows[0][0]);
        $this->assertSame('C40761-007', $rows[1][0]);
        $this->assertSame('REVIEW-SKU', $rows[1][1]);
        $this->assertSame('Review Company', $rows[1][6]);
        $this->assertSame('CO', $rows[1][9]);
        $this->assertSame('+1 555 0100', $rows[1][13]);
        $this->assertSame('review.recipient@example.test', $rows[1][14]);
        $this->assertSame('Selected by Warehouse', $rows[1][15]);
        $this->assertSame('', $rows[2][0]);
        $this->assertSame('SECOND-SKU', $rows[2][1]);
        $this->assertSame('3', $rows[2][2]);
    }

    public function test_oversea_mixed_export_isolates_invalid_provider_fields_across_five_warehouses(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        foreach ([
            ['US-LA', 'us-moreplus', 'US'], ['US-NY', 'us-ny', 'US'],
            ['US-SM', 'us-3sm', 'US'], ['DE', 'de-tianyun', 'NL'], ['CA', 'ca', 'CA'],
        ] as $index => [$code, $key, $country]) {
            $good = $this->orderAt($warehouses[$code], 'C'.(54000 + $index * 2).'-007', $country);
            $bad = $this->orderAt($warehouses[$code], 'C'.(54001 + $index * 2).'-007', $country);
            foreach ([$good, $bad] as $order) {
                $this->actingAs($user)->post('/logistics/oversea/orders/'.$order->id.'/approve')->assertRedirect();
            }
            $bad->address()->update(['phone' => '']);
            $url = '/logistics/oversea/'.$key.'/export';
            foreach ([$url, $url.'?'.http_build_query(['order_ids' => [$good->id, $bad->id]])] as $endpoint) {
                $file = $this->get($endpoint)->assertOk()
                    ->assertHeader('X-BYL-Exported-Orders', '1')->assertHeader('X-BYL-Blocked-Orders', '1');
                $this->assertStringContainsString($bad->erp_order_id, rawurldecode($file->headers->get('X-BYL-Blocked-Details')));
                $this->assertCount(2, $this->xlsxRows($file->getContent()));
            }
            $this->assertSame('pending', $good->fresh()->shipment->shipment_status);
            $this->assertSame('pending', $bad->fresh()->shipment->shipment_status);
        }
    }

    public function test_oversea_selected_export_is_exact_and_warehouse_scoped(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $first = $this->orderAt($warehouses['US-LA'], '007erp-1120-c53011');
        $second = $this->orderAt($warehouses['US-LA'], '007erp-1120-c53012');
        $foreign = $this->orderAt($warehouses['US-NY'], '007erp-1120-c53013');
        foreach ([$first, $second, $foreign] as $order) {
            $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        }
        $url = '/logistics/oversea/us-moreplus/export';
        $full = $this->actingAs($user)->get($url)->assertOk();
        $this->assertCount(3, $this->xlsxRows($full->getContent()));

        $selected = $this->actingAs($user)->get($url.'?order_ids[0]='.$second->id)
            ->assertOk();
        $rows = $this->xlsxRows($selected->getContent());
        $this->assertCount(2, $rows);
        $this->assertSame('C53012-007', $rows[1][0]);
        $this->actingAs($user)->get($url.'?order_ids[0]='.$first->id.'&order_ids[1]='.$foreign->id)->assertStatus(422);
        $this->actingAs($user)->get($url.'?order_ids[0]=999999')->assertStatus(422);
        $this->actingAs($user)->getJson($url.'?order_ids=invalid')->assertUnprocessable();
        $this->assertSame('pending', $second->fresh()->shipment->shipment_status);
    }

    public function test_usny_selected_collaboration_orders_export_exact_references(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $references = ['CY90004-007', 'CY36399-007', 'CY39702-007', 'CY78973-007', 'CY63002-007',
            'CY40772-007', 'CY24016-007', 'CY44898-007', 'CY49494-007', 'CY01265-007'];
        $ids = [];
        foreach ($references as $reference) {
            $order = $this->orderAt($warehouses['US-NY'], $reference);
            $order->update(['source_type' => 'collaboration']);
            $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $ids[] = $order->id;
        }
        $other = $this->orderAt($warehouses['US-NY'], 'C42137-007A');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$other->id}/approve")->assertRedirect();
        $url = '/logistics/oversea/us-ny/export';
        $response = $this->actingAs($user)->get($url.'?'.http_build_query(['order_ids' => $ids]))->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $rows = $this->xlsxRows($response->getContent());
        $this->assertCount(11, $rows);
        $this->assertEqualsCanonicalizing($references, array_column(array_slice($rows, 1), 3));
        $full = $this->actingAs($user)->get($url)->assertOk();
        $this->assertCount(12, $this->xlsxRows($full->getContent()));
        $this->assertSame('pending', $other->fresh()->shipment->shipment_status);
    }

    public function test_wms_family_exports_real_usny_us3sm_and_de_profiles(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $cases = [
            ['US-NY', '007erp-0920-c40801', 'US', '/logistics/oversea/us-ny/export', ['US01', 'C40801-007', 'USPS-NJ', '']],
            ['US-SM', '007erp-0920-c40802', 'US', '/logistics/oversea/us-3sm/export', ['Yangfan', 'C40802-007', 'Upload_Shipping_Label', 'USPS']],
            ['DE', '007erp-0920-c40803', 'NL', '/logistics/oversea/de-tianyun/export', ['Hannover', 'C40803-007', 'DHL PAKET International N', '']],
        ];

        foreach ($cases as [$code, $erp, $country, $url, $expected]) {
            $order = $this->orderAt($warehouses[$code], $erp, $country);
            if ($country === 'US') {
                $order->address()->update(['province_state' => 'Colorado', 'city' => 'Boulder', 'postal_code' => '80302']);
            }
            $this->markAsPaidWooOrder($order, 'WC-'.$code);
            $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $response = $this->actingAs($user)->get($url)->assertOk();
            $rows = $this->xlsxRows($response->getContent());
            $this->assertSame('Warehouse Code/仓库代码', $rows[0][0]);
            $this->assertSame($expected[0], $rows[1][0]);
            $this->assertSame('Woocommerce', $rows[1][1]);
            if ($code === 'US-SM') {
                $this->assertSame($expected[1], $rows[1][3]);
                $this->assertSame($rows[1][3], $rows[1][4]);
            } else {
                $this->assertSame($expected[1], $rows[1][3]);
                $this->assertSame('WC-'.$code, $rows[1][4]);
            }
            $this->assertSame($expected[2], $rows[1][5]);
            $this->assertSame($expected[3], $rows[1][6] ?? '');
            $this->assertSame('+1 555 0100', $rows[1][11]);
            $this->assertSame('review.recipient@example.test', $rows[1][12]);
            $this->assertSame('Review Company', $rows[1][14]);
            if ($country === 'US') {
                $this->assertSame('CO', $rows[1][16]);
            }
            $this->assertSame('REVIEW-SKU', $rows[1][24]);
            $this->assertSame('2', $rows[1][25]);
            $rawXml = $this->xlsxXml($response->getContent());
            if ($code === 'US-SM') {
                $this->assertStringContainsString(
                    '<c r="Z2" t="inlineStr"><is><t xml:space="preserve">2</t></is></c>',
                    $rawXml
                );
            } else {
                // Do not alter established quantity cell types for other warehouses.
                $this->assertStringContainsString('<c r="Z2"><v>2</v></c>', $rawXml);
            }
        }
    }

    public function test_canada_export_matches_real_reference_and_provider_profile(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['CA'], '007erp-0920-k26011301', 'CA');
        $order->address()->firstOrFail()->update(['province_state' => 'ON']);
        $this->assertSame('Ontario', $order->address()->firstOrFail()->province_state);
        $this->markAsPaidWooOrder($order, 'WC-CA-26011301');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();

        $response = $this->actingAs($user)->get('/logistics/oversea/ca/export')->assertOk();
        $rows = $this->xlsxRows($response->getContent());
        $this->assertSame('客户参考号', $rows[0][0]);
        $this->assertSame('KOL26011301', $rows[1][0]);
        $this->assertSame('CA02_多伦多仓', $rows[1][1]);
        $this->assertSame('CAPOST[加拿大邮政多伦多]', $rows[1][2]);
        $this->assertSame('Woocommerce', $rows[1][13]);
        $this->assertSame('WC-CA-26011301', $rows[1][14]);
        $this->assertSame('CA', $rows[1][16]);
        $this->assertSame('ON', $rows[1][17]);
        $this->assertSame('+1 555 0100', $rows[1][23]);
        $this->assertSame('review.recipient@example.test', $rows[1][24]);
        $this->assertSame('Review Company', $rows[1][25]);
        $this->assertSame('REVIEW-SKU', $rows[1][39]);
        $this->assertSame('2', $rows[1][40]);
        $this->assertSame('G  良好', $rows[1][42]);
    }

    public function test_moreplus_export_fails_closed_when_address_line_1_exceeds_provider_limit(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007erp-0920-c40762');
        $order->address()->update(['address_line_1' => str_repeat('A', 36)]);
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();

        $this->actingAs($user)->get('/logistics/oversea/us-moreplus/export')->assertStatus(422);
    }

    public function test_wms_export_fails_closed_above_confirmed_ten_sku_limit(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007erp-0920-c40811');
        $productId = Product::query()->where('sku', 'REVIEW-SKU')->value('id');
        for ($i = 2; $i <= 11; $i++) {
            $order->items()->create([
                'product_id' => $productId, 'product_summary' => "Product {$i}", 'sku' => "SKU-{$i}", 'quantity' => 1,
                'unit_price' => '10.00', 'line_revenue' => '10.00',
            ]);
        }
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();

        $this->actingAs($user)->get('/logistics/oversea/us-ny/export')->assertStatus(422);
    }

    public function test_wms_and_canada_exports_fail_closed_when_recipient_phone_is_missing(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        foreach ([
            [$warehouses['US-NY'], '007erp-0920-c40812', 'US', '/logistics/oversea/us-ny/export'],
            [$warehouses['CA'], '007erp-0920-k26011302', 'CA', '/logistics/oversea/ca/export'],
        ] as [$warehouse, $erp, $country, $url]) {
            $order = $this->orderAt($warehouse, $erp, $country);
            $order->address()->update(['phone' => '']);
            $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $this->actingAs($user)->get($url)->assertStatus(422);
        }
    }

    public function test_moreplus_historical_temporary_exception_uses_latest_matching_oms_and_queue(): void
    {
        Http::preventStrayRequests();
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouse = $this->warehouses()['US-LA'];
        $order = $this->orderAt($warehouse, 'OMS-RECOVERED');
        $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->storeSignedShipOutAttempt($order, 'acknowledged', 'OMS-RECOVERED-ID');
        $batchId = '00000000-0000-4000-8000-000000000834';
        DB::table('shipout_production_batches')->insert([
            'id' => $batchId, 'operator_user_id' => $actor->id, 'status' => 'completed_partial', 'dry_run' => false,
            'total' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => $batchId, 'order_id' => $order->id, 'order_no' => 'OMS-RECOVERED', 'status' => 'needs_review',
            'result_code' => ShipOutProductionDispatchState::TEMPORARY_READBACK_ERROR, 'provider_order_id' => 'OMS-RECOVERED-ID',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_oms_readbacks')->insert([
            'order_id' => $order->id, 'provider_order_id' => 'OMS-RECOVERED-ID', 'provider_status' => 3,
            'state' => 'confirmed', 'checked_at' => now(), 'created_at' => now(),
        ]);
        $order->shipment()->update(['tracking_number' => '9214490424544306802054']);
        $this->assertSame('issued', app(OverseaWarehouseQueueQuery::class)->destination($order->id));
        $this->get('/logistics/oversea/us-moreplus?view=issued')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)->where('rows.data.0.shipout_production.status', 'oms_confirmed')
            ->where('rows.data.0.shipment_status', 'pending'));
        $this->get('/logistics/oversea/us-moreplus?view=exceptions')->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $projection = app(ShipOutProductionBatchService::class)->status($batchId);
        $this->assertSame('completed', $projection['status']);
        $this->assertSame('oms_visible', $projection['items']->first()->status);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $order->id, 'status' => 'needs_review']);
        Http::assertNothingSent();
    }

    public function test_moreplus_cancelled_batch_is_exception_while_other_ack_remains_pending_not_issued(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $bad = $this->orderAt($warehouses['US-LA'], '007erp-1110-c42149');
        $good = $this->orderAt($warehouses['US-LA'], '007erp-1110-c42150');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$bad->id}/approve")->assertRedirect();
        $this->actingAs($user)->post("/logistics/oversea/orders/{$good->id}/approve")->assertRedirect();

        $wh = ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID;
        foreach ([$bad, $good] as $order) {
            DB::table('shipout_dispatch_attempts')->insert([
                'order_id' => $order->id,
                'order_no' => 'C'.$order->id.'-007',
                'provider_warehouse_id' => $wh,
                'payload_hash' => str_repeat('a', 64),
                'status' => 'acknowledged', 'provider_order_id' => 'OMS-ACK-'.$order->id,
                'result_code' => 'ASYNC_ACCEPTED_QUERY_REQUIRED',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $batchId = '00000000-0000-4000-8000-000000000124';
        DB::table('shipout_production_batches')->insert([
            'id' => $batchId, 'operator_user_id' => $user->id,
            'status' => 'completed_partial', 'dry_run' => false, 'total' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => $batchId, 'order_id' => $bad->id,
            'order_no' => $bad->erp_order_id, 'status' => 'provider_cancelled',
            'result_code' => 'PROVIDER_DUPLICATE_ORDER',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Http::preventStrayRequests();
        $this->actingAs($user)->get('/logistics/oversea/us-moreplus?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $bad->id)
            ->where('rows.data.0.shipout_production.status', 'oms_quarantined')
            ->where('rows.data.0.warehouse_dispatch.failure_code', 'PROVIDER_DUPLICATE_ORDER'));
        $this->actingAs($user)->get('/logistics/oversea/us-moreplus?view=issued')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->actingAs($user)->get('/logistics/oversea/us-moreplus?view=pending')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $good->id)
            ->where('rows.data.0.shipout_production.status', 'oms_ack_pending'));
        $this->assertDatabaseCount('shipout_dispatch_attempts', 2);
        $this->assertDatabaseHas('shipments', ['order_id' => $bad->id, 'shipment_status' => 'pending', 'tracking_number' => null]);
        $this->assertDatabaseHas('shipments', ['order_id' => $good->id, 'shipment_status' => 'pending', 'tracking_number' => null]);
        $url = '/logistics/orders/'.$bad->id.'/manual-takeover';
        $body = ['expected_workflow_revision' => $bad->fresh()->workflow_revision, 'risk_protocol' => true];
        $warning = $this->postJson($url, $body)->assertConflict()->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED');
        $this->assertStringContainsString('重复订单', implode(' ', $warning->json('warnings')));
        $this->postJson($url, $body + ['risk_confirmation' => $warning->json('confirmation')])->assertOk()->assertJsonPath('provider_post', false);
        $this->assertDatabaseHas('order_operational_markers', ['order_id' => $bad->id, 'marker' => 'warehouse_manual_takeover']);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 2);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $bad->id, 'result_code' => 'PROVIDER_DUPLICATE_ORDER']);
        Http::assertNothingSent();
    }

    public function test_moreplus_preflight_block_without_post_is_only_in_exception_list(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007erp-1110-c42151');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $batchId = '00000000-0000-4000-8000-000000000125';
        DB::table('shipout_production_batches')->insert([
            'id' => $batchId, 'operator_user_id' => $user->id,
            'status' => 'completed_partial', 'dry_run' => false, 'total' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => $batchId, 'order_id' => $order->id,
            'order_no' => $order->erp_order_id, 'status' => 'skipped',
            'result_code' => 'SHIPOUT_SKU_NOT_VERIFIED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Http::preventStrayRequests();
        $this->actingAs($user)->get('/logistics/oversea/us-moreplus?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)
            ->where('rows.data.0.order_id', $order->id)
            ->where('rows.data.0.shipout_production.status', 'oms_quarantined'));
        $this->actingAs($user)->get('/logistics/oversea/us-moreplus?view=pending')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->actingAs($user)->get('/logistics/oversea/us-moreplus?view=pending_dispatch')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending', 'tracking_number' => null,
        ]);
        Http::assertNothingSent();
    }

    public function test_moreplus_lowercase_warehouse_precreate_address_exception_can_be_released(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate', 'orders.view']);
        $warehouses = $this->warehouses();
        $warehouse = $warehouses['US-LA'];
        $order = $this->orderAt($warehouse, '007erp-1130-c42152');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $warehouse->update(['code' => 'us-la']);
        $order->address()->update(['province_state' => 'Colorado', 'city' => 'Boulder', 'postal_code' => '80302']);
        $batchId = '00000000-0000-4000-8000-000000000126';
        DB::table('shipout_production_batches')->insert([
            'id' => $batchId, 'operator_user_id' => $user->id,
            'status' => 'completed_partial', 'dry_run' => false, 'total' => 1,
            'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => $batchId, 'order_id' => $order->id,
            'order_no' => $order->erp_order_id, 'status' => 'skipped',
            'result_code' => 'SHIPOUT_R10_US_ADDRESS_INVALID',
            'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute(),
        ]);
        Http::fake();
        self::assertSame('exceptions', app(OverseaWarehouseQueueQuery::class)->destination($order->id));
        $this->postJson("/logistics/orders/{$order->id}/resolve-workbench-exception", [
            'expected_workflow_revision' => $order->fresh()->workflow_revision,
        ])->assertOk()->assertJsonPath('destination', 'pending');
        self::assertSame('pending', app(OverseaWarehouseQueueQuery::class)->destination($order->id));
        $this->assertDatabaseHas('order_operational_markers', ['order_id' => $order->id, 'marker' => 'warehouse_retry_released']);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $order->id, 'status' => 'skipped', 'result_code' => 'SHIPOUT_R10_US_ADDRESS_INVALID']);
        $this->get('/logistics/oversea/us-moreplus?view=pending')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
            ->where('rows.data.0.shipout_production.attempted', false)
            ->where('rows.data.0.shipout_production.status', 'pending_dispatch')
            ->where('rows.data.0.warehouse_dispatch.failure_code', null));
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
        // A new skip supersedes the old release marker; it must not be hidden.
        DB::table('shipout_production_batch_items')->where('order_id', $order->id)->update(['updated_at' => now()->addMinute()]);
        self::assertSame('exceptions', app(OverseaWarehouseQueueQuery::class)->destination($order->id));
        $this->get('/logistics/oversea/us-moreplus?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
            ->where('rows.data.0.shipout_production.status', 'oms_quarantined'));
        Http::assertNothingSent();
    }

    public function test_moreplus_outbound_roundtrip_return_previews_real_tracking_without_apply(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007erp-0920-c40762');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('moreplus-roundtrip-return.xlsx', 'Template',
            ['Order NO', 'SKU', 'SKU Qty', 'Tag', 'Request Ship Date', 'Recipient Name', 'Recipient Company', 'Recipient Address Line 1', 'Recipient Address Line 2', 'Recipient State', 'Recipient City', 'Recipient ZipCode', 'Recipient Country', 'Recipient Phone', 'Recipient Email', 'Request Shipping Service', 'Warehouse Customized Service Name', 'Signature Option', 'Tracking Number', 'Shipping Carrier', 'Insurance', 'Cod', 'Notes'],
            [['C40762-007', 'REVIEW-SKU', 1, '', '', 'Review Recipient', '', '1 Main St', '', 'CA', 'City', '90001', 'US', '+1 555 0100', 'review@example.test', 'Selected by Warehouse', '', '', '9434650105794034942869', '', '', '', '']]);

        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/preview', ['file' => $file])
            ->assertRedirect('/logistics/oversea/us-moreplus?view=pending');
        $stored = session('logistics.oversea_tracking_return.us-moreplus');
        $this->assertSame(1, $stored['apply_count']);
        $this->assertSame(0, $stored['blocked_count']);
        $this->assertSame('9434650105794034942869', $stored['rows'][0]['tracking_number']);
        $this->assertSame('Selected by Warehouse', $stored['rows'][0]['provider_service']);
        $this->assertSame('9434650105794034942869', $stored['rows'][0]['provider_evidence']['Tracking Number']);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'shipment_status' => 'pending',
            'tracking_number' => null,
        ]);
    }

    public function test_moreplus_real_xlsx_return_matches_provider_reference_and_is_idempotent_without_shipped_time(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007erp-0920-c40761');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('moreplus-return.xlsx', '0',
            ['Outbound Order#', 'Order#', 'Shipped Time', 'Master Tracking#', 'Tracking#', 'Requested via', 'Ship Via', 'Carrier'],
            [['MP-1', 'C40761-007', '', '92144904245461009999', '92144904245461009999', 'Selected by warehouse', 'USPS Ground Advantage', 'usps']]);

        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/preview', ['file' => $file])
            ->assertRedirect('/logistics/oversea/us-moreplus?view=pending');
        $stored = session('logistics.oversea_tracking_return.us-moreplus');
        $this->assertSame(1, $stored['apply_count']);
        $this->assertSame(0, $stored['blocked_count']);
        $this->assertSame('USPS Ground Advantage', $stored['rows'][0]['provider_service']);
        $this->assertSame('USPS', $stored['rows'][0]['carrier']);

        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/apply', ['token' => $stored['token']])
            ->assertRedirect('/logistics/oversea/us-moreplus?view=shipped');
        $shipment = $order->fresh('shipment')->shipment;
        $this->assertSame('shipped', $shipment->shipment_status);
        $this->assertSame('92144904245461009999', $shipment->tracking_number);
        $this->assertNotNull($shipment->shipped_at);

        $fileAgain = $this->providerXlsx('moreplus-return.xlsx', '0',
            ['Outbound Order#', 'Order#', 'Shipped Time', 'Master Tracking#', 'Tracking#', 'Requested via', 'Ship Via', 'Carrier'],
            [['MP-1', 'C40761-007', '', '92144904245461009999', '92144904245461009999', 'Selected by warehouse', 'USPS Ground Advantage', 'usps']]);
        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/preview', ['file' => $fileAgain])->assertRedirect();
        $again = session('logistics.oversea_tracking_return.us-moreplus');
        $this->assertSame(0, $again['apply_count']);
        $this->assertSame(1, $again['noop_count']);
        $this->assertSame(0, $again['blocked_count']);
    }

    public function test_moreplus_real_xlsx_return_blocks_master_tracking_conflict(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007erp-0920-c40755');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('moreplus-return.xlsx', '0',
            ['Outbound Order#', 'Order#', 'Shipped Time', 'Master Tracking#', 'Tracking#', 'Ship Via', 'Carrier'],
            [['MP-2', 'C40755-007', '', '92144904245461009344', '92144904245461009343', 'USPS Ground Advantage', 'usps']]);

        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/preview', ['file' => $file])->assertRedirect();
        $stored = session('logistics.oversea_tracking_return.us-moreplus');
        $this->assertSame(0, $stored['apply_count']);
        $this->assertSame(1, $stored['blocked_count']);
        $this->assertStringContainsString('Master Tracking# 与 Tracking# 不一致', $stored['rows'][0]['message']);
    }

    public function test_usny_real_xlsx_return_uses_reference_tracking_and_ignores_provider_pending_status(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007erp-0920-c40801');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('usny-return.xlsx', 'Sheet1',
            ['Outbound Order No./出库单号', 'Reference order No./参考单号', 'Status/状态', 'Shipping service/物流渠道', 'Tracking No./物流跟踪号', 'Tracking Status/物流状态', 'OutboundTime/出库时间', 'Carrier/承运商', 'Email/邮箱'],
            [['OB-40801', 'C40801-007', '仓库处理中', 'USPS-NJ(USPS-NJ)', '9214490416421805721875', 'Pending', '', 'usps', 'provider.echo@example.test']]);

        $this->actingAs($user)->post('/logistics/oversea/us-ny/tracking-import/preview', ['file' => $file])->assertRedirect();
        $stored = session('logistics.oversea_tracking_return.us-ny');
        $this->assertSame(1, $stored['apply_count']);
        $this->assertSame(0, $stored['blocked_count']);
        $this->assertSame('仓库处理中', $stored['rows'][0]['provider_status']);
        $this->assertSame('Pending', $stored['rows'][0]['tracking_status']);
        $this->assertSame('USPS-NJ(USPS-NJ)', $stored['rows'][0]['provider_service']);
        $this->assertSame('provider.echo@example.test', $stored['rows'][0]['provider_evidence']['Email/邮箱']);
    }

    public function test_wms_real_full_headers_keep_primary_tracking_and_outbound_reference(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007erp-0920-c40801');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('usny-real-full-header-return.xlsx', '出库单',
            [
                'Outbound Order No./出库单号',
                'Reference order No./参考单号',
                'Tracking No./物流跟踪号',
                'Return Tracking No./回邮单号',
                'Related Outbound Order No./关联出库单号',
                "Package 1\nTracking No./子物流跟踪号",
                'Status/状态',
                'Shipping service/物流渠道',
                'OutboundTime/出库时间',
                'Carrier/承运商',
            ],
            [[
                'OB-PRIMARY',
                'C40801-007',
                '9214490416421805721875',
                'RETURN-TRACKING-DECOY',
                'RELATED-OUTBOUND-DECOY',
                'PACKAGE-TRACKING-DECOY',
                '仓库处理中',
                'USPS-NJ(USPS-NJ)',
                '',
                'usps',
            ]]);

        $this->actingAs($user)->post('/logistics/oversea/us-ny/tracking-import/preview', ['file' => $file])->assertRedirect();
        $stored = session('logistics.oversea_tracking_return.us-ny');
        $this->assertSame(0, $stored['apply_count']);
        $this->assertSame(1, $stored['blocked_count']);
        $this->assertSame('9214490416421805721875', $stored['rows'][0]['tracking_number']);
        $this->assertSame('OB-PRIMARY', $stored['rows'][0]['provider_order_reference']);
        $this->assertStringContainsString('主 Tracking No. 与 Package Tracking No. 不一致', $stored['rows'][0]['message']);
    }

    public function test_wms_return_blocks_explicit_cancellation_even_with_valid_tracking(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007erp-0920-c40821');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('usny-cancelled-return.xlsx', 'Sheet1',
            ['Reference order No./参考单号', 'Status/状态', 'Tracking No./物流跟踪号', 'Cancel time/取消时间', 'Carrier/承运商'],
            [['C40821-007', 'Cancelled', '9214490416421805721801', '2026-09-23 08:00:00', 'usps']]);

        $this->actingAs($user)->post('/logistics/oversea/us-ny/tracking-import/preview', ['file' => $file])->assertRedirect();
        $stored = session('logistics.oversea_tracking_return.us-ny');
        $this->assertSame(0, $stored['apply_count']);
        $this->assertSame(1, $stored['blocked_count']);
        $this->assertStringContainsString('Provider 回传显示订单已取消', $stored['rows'][0]['message']);
    }

    public function test_wms_return_blocks_clear_known_provider_warehouse_mismatch(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-NY'], '007erp-0920-c40822');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('usny-wrong-warehouse-return.xlsx', 'Sheet1',
            ['Reference order No./参考单号', 'Warehouse/仓库', 'Tracking No./物流跟踪号', 'Carrier/承运商'],
            [['C40822-007', '德国仓(Hannover)', '9214490416421805721802', 'usps']]);

        $this->actingAs($user)->post('/logistics/oversea/us-ny/tracking-import/preview', ['file' => $file])->assertRedirect();
        $stored = session('logistics.oversea_tracking_return.us-ny');
        $this->assertSame(0, $stored['apply_count']);
        $this->assertSame(1, $stored['blocked_count']);
        $this->assertStringContainsString('Provider 回传仓库与当前 ERP 仓库明确不一致', $stored['rows'][0]['message']);
    }

    public function test_moreplus_return_blocks_explicit_cancelled_status(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007erp-0920-c40771');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('moreplus-cancelled-return.xlsx', '0',
            ['Order#', 'Master Tracking#', 'Tracking#', 'Status', 'Reason for Cancellation', 'Carrier'],
            [['C40771-007', '92144904245461009771', '92144904245461009771', 'Cancelled', 'Customer requested cancellation', 'usps']]);

        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/preview', ['file' => $file])->assertRedirect();
        $stored = session('logistics.oversea_tracking_return.us-moreplus');
        $this->assertSame(0, $stored['apply_count']);
        $this->assertSame(1, $stored['blocked_count']);
        $this->assertSame('Customer requested cancellation', $stored['rows'][0]['cancellation_reason']);
        $this->assertStringContainsString('Provider 回传显示订单已取消', $stored['rows'][0]['message']);
    }

    public function test_canada_real_seven_column_return_previews_tracking_by_customer_reference(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['CA'], '007erp-0920-k26011301', 'CA');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('ca-real-return.xlsx', 'SHEET',
            ['订单号', '包裹序号', 'com_lab_3015', '长(cm)', '宽(cm)', '高(cm)', '重量(kg)'],
            [['KOL26011301', '1', '1030896460840281', '0', '0', '0', '1.2']]);

        $this->actingAs($user)->post('/logistics/oversea/ca/tracking-import/preview', ['file' => $file])
            ->assertRedirect('/logistics/oversea/ca?view=pending');
        $stored = session('logistics.oversea_tracking_return.ca');
        $this->assertSame(1, $stored['apply_count']);
        $this->assertSame(0, $stored['noop_count']);
        $this->assertSame(0, $stored['blocked_count']);
        $this->assertSame('KOL26011301', $stored['rows'][0]['order_number']);
        $this->assertSame('1030896460840281', $stored['rows'][0]['tracking_number']);
        $this->assertSame('1', $stored['rows'][0]['provider_evidence']['包裹序号']);
        $this->assertCount(7, $stored['rows'][0]['provider_evidence']);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'shipment_status' => 'pending',
            'tracking_number' => null,
        ]);
    }

    public function test_canada_real_provider_sample_shape_blocks_when_customer_reference_is_unknown(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $file = $this->providerXlsx('ca-real-unknown-reference.xlsx', 'SHEET',
            ['订单号', '包裹序号', 'com_lab_3015', '长(cm)', '宽(cm)', '高(cm)', '重量(kg)'],
            [['99632-260915-0002', '1', '1030896460840281', '0', '0', '0', '1.2']]);

        $this->actingAs($user)->post('/logistics/oversea/ca/tracking-import/preview', ['file' => $file])
            ->assertRedirect('/logistics/oversea/ca?view=pending');
        $stored = session('logistics.oversea_tracking_return.ca');
        $this->assertSame(0, $stored['apply_count']);
        $this->assertSame(1, $stored['blocked_count']);
        $this->assertSame('99632-260915-0002', $stored['rows'][0]['order_number']);
        $this->assertSame('1030896460840281', $stored['rows'][0]['tracking_number']);
        $this->assertStringContainsString('ERP 找不到该订单号', $stored['rows'][0]['message']);
    }

    public function test_canada_order_only_export_file_is_fail_closed_as_tracking_return(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['CA'], '007erp-0920-k26011301', 'CA');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('ca-order-only-export.xlsx', 'SHEET',
            ['订单号'],
            [['KOL26011301']]);

        $this->actingAs($user)->post('/logistics/oversea/ca/tracking-import/preview', ['file' => $file])
            ->assertStatus(422);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'shipment_status' => 'pending',
            'tracking_number' => null,
        ]);
    }

    public function test_three_sm_xlsx_return_is_fail_closed_until_real_template_exists(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-SM'], '007erp-0920-c40802');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $file = $this->providerXlsx('3sm-return.xlsx', 'Sheet1', ['Order', 'Tracking'], [['C40802-007', '9400111']]);

        $this->actingAs($user)->post('/logistics/oversea/us-3sm/tracking-import/preview', ['file' => $file])
            ->assertStatus(422);
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'shipment_status' => 'pending', 'tracking_number' => null]);
    }

    public function test_tracking_return_preview_is_read_only_and_does_not_require_provider_shipped_time(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007-OVERSEA-RETURN-PREVIEW');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $csv = "订单号,Carrier,Tracking No.,发货时间(ISO8601含时区)\n007-OVERSEA-RETURN-PREVIEW,USPS,9400111899223856928499,2026-09-15 10:30:00\n";

        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/preview', [
            'file' => UploadedFile::fake()->createWithContent('return.csv', $csv),
        ])->assertRedirect('/logistics/oversea/us-moreplus?view=pending');

        $this->actingAs($user)->get('/logistics/oversea/us-moreplus?view=pending')->assertInertia(fn (Assert $page) => $page
            ->where('trackingImportPreview.apply_count', 1)
            ->where('trackingImportPreview.blocked_count', 0)
            ->where('trackingImportPreview.rows.0.status', 'apply'));
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'shipment_status' => 'pending', 'tracking_number' => null]);
    }

    public function test_oversea_batch_stockout_risk_confirms_actual_shipment_without_new_warehouse_order(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouse = $this->warehouses()['US-LA'];
        $normal = $this->orderAt($warehouse, 'C56201-007');
        $risk = $this->orderAt($warehouse, 'C56202-007');
        foreach ([$normal, $risk] as $order) {
            $this->actingAs($user)->post('/logistics/oversea/orders/'.$order->id.'/approve')->assertRedirect();
        }
        $risk->forceFill(['workflow_status' => 'out_of_stock'])->save();
        $csv = "订单号,Carrier,Tracking No.,发货时间(ISO8601含时区)\n"
            ."C56201-007,USPS,REAL-56201,2026-09-15T10:30:00-07:00\n"
            ."C56202-007,USPS,REAL-56202,2026-09-15T10:30:00-07:00\n";
        $base = '/logistics/oversea/us-moreplus/tracking-import';
        $this->post($base.'/preview', ['file' => UploadedFile::fake()->createWithContent('return.csv', $csv)])->assertRedirect();
        $stored = session('logistics.oversea_tracking_return.us-moreplus');
        $this->assertSame(2, $stored['apply_count']);
        $this->assertSame(1, $stored['risk_count']);
        $payload = ['token' => $stored['token']];
        $token = $this->postJson($base.'/apply', $payload)->assertConflict()
            ->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
        $this->assertSame('pending', $normal->fresh()->shipment->shipment_status);
        $this->assertSame('pending', $risk->fresh()->shipment->shipment_status);
        $this->postJson($base.'/apply', $payload + ['risk_confirmation' => $token])->assertOk()
            ->assertJsonPath('applied_count', 2)->assertJsonPath('failed_count', 0);
        $this->assertSame('shipped', $normal->fresh()->shipment->shipment_status);
        $this->assertSame('shipped', $risk->fresh()->shipment->shipment_status);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
        $this->assertDatabaseHas('audit_records', ['action' => 'logistics.manual_business_risk_confirmed', 'entity_id' => (string) $risk->id]);
    }

    public function test_mixed_tracking_return_isolates_blocked_duplicate_and_changed_rows(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouse = $this->warehouses()['US-LA'];
        $orders = [];
        foreach (range(55001, 55005) as $number) {
            $order = $this->orderAt($warehouse, 'C'.$number.'-007');
            $this->actingAs($user)->post('/logistics/oversea/orders/'.$order->id.'/approve')->assertRedirect();
            $orders[] = $order;
        }
        $csv = "订单号,Carrier,Tracking No.,发货时间(ISO8601含时区)\n"
            ."C55001-007,USPS,VALID-55001,2026-09-15T10:30:00-07:00\n"
            ."C55002-007,USPS,,2026-09-15T10:30:00-07:00\n"
            ."C55003-007,USPS,DUPLICATE-A,2026-09-15T10:30:00-07:00\n"
            ."C55003-007,USPS,DUPLICATE-B,2026-09-15T10:30:00-07:00\n"
            ."C55004-007,USPS,STALE-55004,2026-09-15T10:30:00-07:00\n"
            ."C55005-007,USPS,VALID-55005,2026-09-15T10:30:00-07:00\n";
        $base = '/logistics/oversea/us-moreplus/tracking-import';
        $this->post($base.'/preview', ['file' => UploadedFile::fake()->createWithContent('return.csv', $csv)])->assertRedirect();
        $stored = session('logistics.oversea_tracking_return.us-moreplus');
        $this->assertSame(3, $stored['apply_count']);
        $this->assertSame(3, $stored['blocked_count']);
        $orders[3]->shipment()->update(['tracking_number' => 'OTHER-TRACK']);
        $this->post($base.'/apply', ['token' => $stored['token']])->assertRedirect('/logistics/oversea/us-moreplus?view=shipped')
            ->assertSessionHas('warning', fn ($message) => str_contains($message, '登记 2 单') && str_contains($message, '阻断 4 单'));
        foreach ([0, 4] as $index) {
            $this->assertSame('shipped', $orders[$index]->fresh()->shipment->shipment_status);
        }
        foreach ([1, 2, 3] as $index) {
            $this->assertSame('pending', $orders[$index]->fresh()->shipment->shipment_status);
        }
        $this->assertSame('OTHER-TRACK', $orders[3]->fresh()->shipment->tracking_number);
        $this->assertNull($orders[2]->fresh()->shipment->tracking_number);
    }

    public function test_tracking_return_apply_marks_shipped_with_exact_evidence_and_updates_review_progress(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007-OVERSEA-RETURN-APPLY');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $csv = "订单号,Carrier,Tracking No.,发货时间(ISO8601含时区)\n007-OVERSEA-RETURN-APPLY,USPS,9400111899223856928500,2026-09-15T10:30:00-07:00\n";

        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/preview', [
            'file' => UploadedFile::fake()->createWithContent('return.csv', $csv),
        ])->assertRedirect('/logistics/oversea/us-moreplus?view=pending');
        $stored = session('logistics.oversea_tracking_return.us-moreplus');
        $this->assertIsArray($stored);
        $this->assertSame(1, $stored['apply_count']);
        $this->assertSame(0, $stored['blocked_count']);

        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/apply', [
            'token' => $stored['token'],
        ])->assertRedirect('/logistics/oversea/us-moreplus?view=shipped');

        $shipment = $order->fresh('shipment')->shipment;
        $this->assertSame('shipped', $shipment->shipment_status);
        $this->assertSame('USPS', $shipment->carrier);
        $this->assertSame('9400111899223856928500', $shipment->tracking_number);
        $this->assertSame('2026-09-15T17:30:00+00:00', $shipment->shipped_at->utc()->toIso8601String());
        $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $order->id, 'status' => 'approved', 'progress' => 'shipped']);
        $this->assertDatabaseHas('manual_syncs', ['order_id' => $order->id, 'website_sync_status' => 'pending']);
    }

    public function test_tracking_return_apply_stages_woo_tracking_for_sync_module(): void
    {
        config([
            'services.woocommerce.url' => 'https://shop.test',
            'services.woocommerce.consumer_key' => 'ck_test',
            'services.woocommerce.consumer_secret' => 'cs_test',
            'services.woocommerce.connection_key' => 'shop-a',
        ]);
        $gateway = new TrackingReturnFakeWooGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();

        $root = Order::query()->create([
            'internal_order_number' => 'ROOT-RETURN-WOO',
            'erp_order_id' => '007-OVERSEA-RETURN-WOO',
            'source_type' => 'woocommerce',
            'order_kind' => 'customer',
            'external_order_number' => 'WC-99001',
            'order_date' => '2026-09-15',
            'order_status' => 'pending_shipment',
            'currency' => 'USD',
        ]);
        $root->externalReferences()->create([
            'provider' => 'woocommerce', 'connection_key' => 'shop-a', 'reference' => '99001',
        ]);
        $this->markAsPaidWooOrder($root, 'WC-99001');
        $child = Order::query()->create([
            'fulfillment_parent_id' => $root->id,
            'fulfillment_suffix' => 'B',
            'internal_order_number' => 'CHILD-RETURN-WOO-B',
            'erp_order_id' => '007-OVERSEA-RETURN-WOOB',
            'source_type' => 'manual_other',
            'order_kind' => 'fulfillment_derived',
            'order_date' => '2026-09-15',
            'order_status' => 'pending_shipment',
            'currency' => 'USD',
        ]);
        $child->items()->create([
            'woocommerce_line_item_id' => 990011,
            'product_id' => Product::query()->where('sku', 'REVIEW-SKU')->value('id'),
            'product_summary' => 'Woo package B',
            'sku' => 'REVIEW-SKU',
            'quantity' => 1,
            'unit_price' => '10.00',
            'line_revenue' => '10.00',
        ]);
        $child->shipment()->create([
            'shipment_status' => 'pending',
            'warehouse_id' => $warehouses['US-LA']->id,
            'warehouse_selection_source' => 'manual',
        ]);
        $this->actingAs($user)->post("/logistics/oversea/orders/{$child->id}/approve")->assertRedirect();
        $csv = "订单号,Carrier,Tracking No.,发货时间(ISO8601含时区)\n007-OVERSEA-RETURN-WOOB,USPS,9400111899223856928511,2026-09-15T10:30:00-07:00\n";

        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/preview', [
            'file' => UploadedFile::fake()->createWithContent('woo-return.csv', $csv),
        ])->assertRedirect('/logistics/oversea/us-moreplus?view=pending');
        $stored = session('logistics.oversea_tracking_return.us-moreplus');
        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/tracking-import/apply', [
            'token' => $stored['token'],
        ])->assertRedirect('/logistics/oversea/us-moreplus?view=shipped');

        // The operator HTTP request must never write WooCommerce.
        $this->assertSame(0, $gateway->trackingCalls);
        $this->assertSame(0, $gateway->orderStatusCalls);
        $this->assertDatabaseHas('manual_syncs', ['order_id' => $child->id, 'website_sync_status' => 'pending']);
        $this->assertDatabaseHas('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
            'aggregate_id' => (string) $child->fresh()->shipment->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);
        // The independent Sync OS runner performs the remote write later.
        $run = app(SyncOrchestrationService::class)->retryPending(null, 50, 0);
        $this->assertSame(1, $run->succeeded_items);
        $this->assertSame(1, $gateway->trackingCalls);
        $this->assertSame(99001, $gateway->providerOrderId);
        $this->assertSame('9400111899223856928511', $gateway->trackingNumber);
        $this->assertSame([['id' => 990011, 'quantity' => 1]], $gateway->lineItems);
        $this->assertDatabaseHas('manual_syncs', ['order_id' => $child->id, 'website_sync_status' => 'completed']);
        $this->assertDatabaseHas('sync_outbox', ['operation' => 'woocommerce.tracking_outbound', 'status' => 'completed']);
    }

    public function test_us_sm_manual_confirm_records_tracking_for_sync_module_without_network(): void
    {
        config([
            'services.woocommerce.url' => 'https://shop.test',
            'services.woocommerce.consumer_key' => 'ck_test',
            'services.woocommerce.consumer_secret' => 'cs_test',
            'services.woocommerce.connection_key' => 'shop-a',
        ]);
        $gateway = new TrackingReturnFakeWooGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();

        $root = Order::query()->create([
            'internal_order_number' => 'ROOT-USSM-MANUAL',
            'erp_order_id' => '007-OVERSEA-USSM-MANUAL',
            'source_type' => 'woocommerce',
            'order_kind' => 'customer',
            'external_order_number' => 'WC-99101',
            'order_date' => '2026-09-24',
            'order_status' => 'pending_shipment',
            'currency' => 'USD',
        ]);
        $root->externalReferences()->create([
            'provider' => 'woocommerce', 'connection_key' => 'shop-a', 'reference' => '99101',
        ]);
        $this->markAsPaidWooOrder($root, 'WC-99101');

        $child = Order::query()->create([
            'fulfillment_parent_id' => $root->id,
            'fulfillment_suffix' => 'B',
            'internal_order_number' => 'CHILD-USSM-MANUAL-B',
            'erp_order_id' => '007-OVERSEA-USSM-MANUALB',
            'source_type' => 'manual_other',
            'order_kind' => 'fulfillment_derived',
            'order_date' => '2026-09-24',
            'order_status' => 'pending_shipment',
            'currency' => 'USD',
        ]);
        $child->items()->create([
            'woocommerce_line_item_id' => 991011,
            'product_id' => Product::query()->where('sku', 'REVIEW-SKU')->value('id'),
            'product_summary' => 'US-SM package B',
            'sku' => 'REVIEW-SKU',
            'quantity' => 1,
            'unit_price' => '10.00',
            'line_revenue' => '10.00',
        ]);
        $child->shipment()->create([
            'shipment_status' => 'pending',
            'warehouse_id' => $warehouses['US-SM']->id,
            'warehouse_selection_source' => 'manual',
        ]);

        $this->actingAs($user)->post("/logistics/oversea/orders/{$child->id}/approve")->assertRedirect();
        // An older OMS attempt is historical evidence, not a gate for ERP shipment.
        XlwmsDispatchAttempt::query()->create([
            'order_id' => $child->id, 'warehouse_id' => $warehouses['US-SM']->id,
            'third_order_no' => 'BYL-ERP-'.$child->id, 'state' => 'draft_cancelled_confirmed',
            'request_fingerprint' => str_repeat('c', 64),
            'oms_order_no' => 'OBS-HISTORICAL-CANCELLED', 'oms_status_code' => '4',
        ]);
        $this->actingAs($user)->post("/logistics/oversea/us-3sm/orders/{$child->id}/manual-ship", [
            'tracking_number' => '9400111899223856928599',
        ])->assertRedirect('/logistics/oversea/us-3sm?view=shipped');

        $shipment = $child->fresh('shipment')->shipment;
        $this->assertSame('shipped', $shipment->shipment_status);
        $this->assertSame('USPS', $shipment->carrier);
        $this->assertSame('9400111899223856928599', $shipment->tracking_number);
        $this->assertNotNull($shipment->shipped_at);
        $this->assertSame($user->id, $shipment->handled_by);
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $child->id,
            'status' => 'approved',
            'progress' => 'shipped',
        ]);

        $this->assertSame(0, $gateway->trackingCalls);
        $this->assertSame(0, $gateway->orderStatusCalls);
        $this->assertDatabaseHas('manual_syncs', ['order_id' => $child->id, 'website_sync_status' => 'pending']);
        $this->assertDatabaseHas('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
            'aggregate_id' => (string) $shipment->id,
            'status' => 'pending', 'attempts' => 0,
        ]);
        // Only Sync OS's 30-minute runner is allowed to contact Woo.
        $run = app(SyncOrchestrationService::class)->retryPending(null, 50, 0);
        $this->assertSame(1, $run->succeeded_items);
        $this->assertSame(1, $gateway->trackingCalls);
        $this->assertSame(99101, $gateway->providerOrderId);
        $this->assertSame('9400111899223856928599', $gateway->trackingNumber);
        $this->assertSame([['id' => 991011, 'quantity' => 1]], $gateway->lineItems);
        $this->assertDatabaseHas('manual_syncs', ['order_id' => $child->id, 'website_sync_status' => 'completed']);
        $this->assertDatabaseHas('sync_outbox', ['operation' => 'woocommerce.tracking_outbound', 'status' => 'completed']);

        // Replaying the verified Tracking intent must never add a duplicate package.
        $again = app(WooCommerceTrackingOutboundService::class)
            ->pushOne($child->fresh(), $user, syncOrderStatus: false);
        $this->assertSame('completed', $again['status']);
        $this->assertSame(1, $gateway->trackingCalls);
        $this->actingAs($user)->post("/logistics/oversea/us-3sm/orders/{$child->id}/manual-ship", [
            'tracking_number' => '9400111899223856928599',
        ])->assertStatus(409);
    }

    public function test_us_sm_manual_confirm_is_fail_closed_for_other_warehouses(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007-OVERSEA-NOT-USSM');

        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->actingAs($user)->post("/logistics/oversea/us-3sm/orders/{$order->id}/manual-ship", [
            'tracking_number' => '9400111899223856928501',
        ])->assertStatus(422);

        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'shipment_status' => 'pending',
            'tracking_number' => null,
        ]);
    }

    public function test_super_admin_can_review_without_frontline_fulfillment_edit_access(): void
    {
        $role = Role::query()->create(['key' => 'super_admin', 'label' => 'Super Admin']);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);
        $this->assertTrue($user->hasPermission('logistics.operate'));
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007-OVERSEA-OWNER-REVIEW');

        $this->actingAs($user)->get('/logistics/oversea?view=review')
            ->assertInertia(fn (Assert $page) => $page
                ->where('warehouseKey', 'all')
                ->where('canReview', true)
                ->where('canOperate', false)
            );

        $this->actingAs($user)
            ->patch("/logistics/oversea/orders/{$order->id}/draft", ['tracking_number' => 'OWNER-MUST-NOT-EDIT'])
            ->assertForbidden();

        $this->actingAs($user)
            ->patch("/logistics/oversea/orders/{$order->id}/draft", ['note' => 'Owner review note'])
            ->assertRedirect();

        $this->actingAs($user)
            ->post("/logistics/oversea/orders/{$order->id}/approve", ['note' => 'Owner review note'])
            ->assertRedirect();

        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id,
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'tracking_number' => null,
        ]);
    }

    public function test_all_warehouse_review_allows_operations_and_uses_canonical_pagination(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $this->orderAt($warehouses['US-LA'], '007-OVERSEA-ALL-REVIEW');

        $this->actingAs($user)->get('/logistics/oversea?view=review')
            ->assertInertia(fn (Assert $page) => $page
                ->where('warehouseKey', 'all')
                ->where('canReview', true)
                ->where('canOperate', false)
                ->where('rows.per_page', 50)
                ->where('rows.current_page', 1)
            );

        $this->actingAs($user)->get('/logistics/oversea?view=review&per_page=20')
            ->assertInertia(fn (Assert $page) => $page->where('rows.per_page', 20));

        $this->actingAs($user)->get('/logistics/oversea?view=review&per_page=999')
            ->assertInertia(fn (Assert $page) => $page->where('rows.per_page', 50));
    }

    public function test_view_only_user_sees_page_but_not_operate_flag(): void
    {
        $user = $this->userWith(['logistics.view']);
        $warehouses = $this->warehouses();
        $this->orderAt($warehouses['US-NY'], '007-OVERSEA-VIEW');
        $this->actingAs($user)->get('/logistics/oversea/us-ny')->assertInertia(fn (Assert $page) => $page->where('canOperate', false));
    }

    /** @param list<string> $headers @param list<list<mixed>> $rows */
    private function providerXlsx(string $filename, string $sheet, array $headers, array $rows): UploadedFile
    {
        $bytes = app(ProviderXlsxWriter::class)->write($sheet, $headers, $rows);

        return UploadedFile::fake()->createWithContent($filename, $bytes);
    }

    private function xlsxXml(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'oversea-raw-xml-');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($path);
        $this->assertIsString($xml);

        return $xml;
    }

    /** @return list<list<string>> */
    private function xlsxRows(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'oversea-export-test-');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($path);
        $this->assertIsString($xml);

        $doc = new DOMDocument;
        $this->assertTrue($doc->loadXML($xml));
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $rows = [];
        foreach ($xp->query('//m:sheetData/m:row') as $rowNode) {
            $row = [];
            foreach ($xp->query('./m:c', $rowNode) as $cell) {
                preg_match('/^([A-Z]+)/', $cell->getAttribute('r'), $match);
                $index = $this->columnIndex($match[1] ?? 'A');
                $value = $cell->getAttribute('t') === 'inlineStr'
                    ? ($xp->query('./m:is/m:t', $cell)->item(0)?->textContent ?? '')
                    : ($xp->query('./m:v', $cell)->item(0)?->textContent ?? '');
                $row[$index] = $value;
            }
            if ($row !== []) {
                ksort($row);
                $max = max(array_keys($row));
                $rows[] = array_map(fn ($i) => (string) ($row[$i] ?? ''), range(0, $max));
            }
        }

        return $rows;
    }

    private function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private function storeSignedShipOutAttempt(Order $order, string $status = 'acknowledged', ?string $providerId = 'SYNTHETIC-OMS-ACK'): void
    {
        DB::table('shipout_dispatch_attempts')->insert([
            'order_id' => $order->id,
            'order_no' => 'C-SYNTH-'.$order->id,
            'provider_warehouse_id' => '1265864414750314497',
            'payload_hash' => str_repeat('a', 64),
            'status' => $status,
            'provider_order_id' => $providerId,
            'result_code' => 'ASYNC_ACCEPTED_QUERY_REQUIRED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_shipout_oms_ack_remains_pending_until_two_signed_gets_without_marking_shipped(): void
    {
        $user = $this->userWith(['logistics.view']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], '007-1030-c41941');
        $other = $this->orderAt($w['US-LA'], '007-1030-c41948');
        $this->actingAs($this->userWith(['logistics.view', 'logistics.operate']))
            ->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->post("/logistics/oversea/orders/{$other->id}/approve")->assertRedirect();
        $this->storeSignedShipOutAttempt($order);
        Http::preventStrayRequests();
        Http::fake();

        $this->actingAs($user)->get('/logistics/oversea/us-moreplus?view=pending')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('viewCounts.pending', 2)
            ->where('viewCounts.issued', 0)
            ->where('rows.total', 2));

        $this->get('/logistics/oversea/us-moreplus?view=issued')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->get('/logistics/oversea/us-moreplus?view=pending')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('rows.data', 2)
            ->where('viewCounts.issued', 0));

        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending',
            'tracking_number' => null, 'shipped_at' => null,
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'order_status' => 'pending_shipment',
        ]);
        $this->assertDatabaseHas('shipout_dispatch_attempts', [
            'order_id' => $order->id, 'status' => 'acknowledged',
            'provider_order_id' => 'SYNTHETIC-OMS-ACK',
        ]);
        Http::assertNothingSent();
    }

    public function test_r13_official_status_four_is_issued_tracking_pending_not_red_exception_or_erp_shipped(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $order = $this->orderAt($warehouses['US-LA'], '007-R13-OMS-STATUS4');
        $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/approve")
            ->assertRedirect();
        $this->storeSignedShipOutAttempt($order);
        $observer = app(ShipOutProductionOmsReadbackService::class);
        $observer->recordResult((int) $order->id, [
            'order_id' => $order->id,
            'attempt_status' => 'acknowledged',
            'provider_order_id' => 'SYNTHETIC-OMS-ACK',
            'provider_status' => 4,
            'reconciliation' => 'ORDER_VISIBLE_MANUAL_REVIEW_ONLY',
            'shipped' => false,
            'tracking_apply' => false,
        ]);
        Http::preventStrayRequests();
        $this->actingAs($actor)->get('/logistics/oversea/us-moreplus?view=exceptions')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->get('/logistics/oversea/us-moreplus?view=issued')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.order_id', $order->id)
                ->where('rows.data.0.shipout_production.status', 'oms_shipped_pending_tracking')
                ->where('rows.data.0.shipment_status', 'pending')
                ->where('rows.data.0.tracking_number', null));
        $this->get('/logistics/oversea/us-moreplus?view=shipped')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending', 'tracking_number' => null,
        ]);
        Http::assertNothingSent();
    }

    public function test_r12_two_oms_readbacks_enter_issued_and_later_cancel_moves_to_exception_without_shipment_write(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], '007-R12-OMS-TRANSITIONS');
        $this->actingAs($actor)->post("/logistics/oversea/orders/{$order->id}/approve")
            ->assertRedirect();
        $this->storeSignedShipOutAttempt($order);
        $observer = app(ShipOutProductionOmsReadbackService::class);
        $provider = [
            'order_id' => $order->id, 'attempt_status' => 'acknowledged',
            'provider_order_id' => 'SYNTHETIC-OMS-ACK',
            'provider_status' => 3,
            'reconciliation' => 'ORDER_VISIBLE_MANUAL_REVIEW_ONLY',
            'shipped' => false, 'tracking_apply' => false,
        ];
        Http::preventStrayRequests();
        $observer->recordResult($order->id, $provider);
        $this->get('/logistics/oversea/us-moreplus?view=issued')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        DB::table('shipout_oms_readbacks')->where('order_id', $order->id)
            ->update(['checked_at' => now()->subMinutes(3)]);
        $observer->recordResult($order->id, $provider);
        $this->get('/logistics/oversea/us-moreplus?view=issued')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.order_id', $order->id)
                ->where('rows.data.0.shipout_production.status', 'oms_confirmed')
                ->where('rows.data.0.tracking_number', null));
        $this->get('/logistics/oversea/us-moreplus?view=pending')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending',
            'tracking_number' => null,
        ]);

        $cancelled = $provider;
        $cancelled['provider_status'] = 6;
        $cancelled['reconciliation'] = 'PROVIDER_CANCELLED_OR_ABORTED_MANUAL_REVIEW';
        $cancelled['provider_failure_code'] = 'PROVIDER_EZEESHIP_SHIPPING_ERROR';
        $observer->recordResult($order->id, $cancelled);
        $this->get('/logistics/oversea/us-moreplus?view=issued')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->get('/logistics/oversea/us-moreplus?view=exceptions')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.shipout_production.status', 'oms_quarantined')
                ->where('rows.data.0.warehouse_dispatch.failure_code', 'PROVIDER_EZEESHIP_SHIPPING_ERROR'));
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        $this->assertDatabaseCount('shipout_oms_readbacks', 3);
        Http::assertNothingSent();
    }

    public function test_shipout_unknown_or_unconfirmed_attempt_appears_only_in_exception_workbench(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], '007-OMS-UNKNOWN');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->storeSignedShipOutAttempt($order, 'uncertain', null);
        Http::preventStrayRequests();
        Http::fake();

        $this->get('/logistics/oversea/us-moreplus?view=pending')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 0)
                ->where('viewCounts.issued', 0)
                ->where('viewCounts.exceptions', 1));
        $this->get('/logistics/oversea/us-moreplus?view=exceptions')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.shipout_production.attempted', true)
                ->where('rows.data.0.shipout_production.is_oms_created', false)
                ->where('rows.data.0.warehouse_dispatch.label', '提交结果待核对 · 禁止重发'));
        Http::assertNothingSent();
    }

    public function test_shipout_ack_without_provider_order_id_cannot_enter_oms_created(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-LA'], '007-OMS-MISSING-ID');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->storeSignedShipOutAttempt($order, 'acknowledged', null);
        $this->get('/logistics/oversea/us-moreplus?view=dispatched')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->get('/logistics/oversea/us-moreplus?view=exceptions')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
    }

    public function test_shipout_oms_ack_does_not_affect_other_warehouses_or_shipout_fulfillment_state(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $morePlus = $this->orderAt($w['US-LA'], '007-OMS-LA-ACK');
        $usNy = $this->orderAt($w['US-NY'], '007-OMS-NY-PENDING');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$morePlus->id}/approve")->assertRedirect();
        $this->post("/logistics/oversea/orders/{$usNy->id}/approve")->assertRedirect();
        $this->storeSignedShipOutAttempt($morePlus);

        $this->get('/logistics/oversea/us-ny?view=pending')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.order_id', $usNy->id));
        $this->get('/logistics/oversea/us-ny?view=dispatched')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->get('/logistics/oversea?view=issued')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->get('/logistics/oversea?view=pending')
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 2));
        $this->assertDatabaseHas('shipments', [
            'order_id' => $morePlus->id, 'shipment_status' => 'pending',
            'tracking_number' => null,
        ]);
        $this->assertDatabaseMissing('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
        ]);
    }

    /** @return array<string,Warehouse> */
    public function test_staff_tracking_risk_confirmation_is_scoped_and_preserves_warehouse_history(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $other = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        Http::fake();
        $warehouses = $this->warehouses();
        foreach (['US-NY', 'CA'] as $code) {
            $order = $this->orderAt($warehouses[$code], 'RISK-'.$code, $code === 'CA' ? 'CA' : 'US');
            $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $batch = (string) Str::uuid();
            $common = ['id' => $batch, 'operator_user_id' => $operator->id, 'status' => 'completed_partial', 'dry_run' => false, 'created_at' => now(), 'updated_at' => now()];
            $item = ['batch_id' => $batch, 'order_id' => $order->id, 'order_no' => $order->erp_order_id, 'payload_hash' => str_repeat('a', 64), 'status' => 'uncertain', 'created_at' => now(), 'updated_at' => now()];
            if ($code === 'CA') {
                $table = 'wlwy_ca_batch_items';
                DB::table('wlwy_ca_batches')->insert($common);
                DB::table($table)->insert($item + ['shipment_id' => $order->shipment->id, 'reference' => 'RISK-CA', 'dry_run' => false]);
            } else {
                $table = 'xlwms_ny_dispatch_batch_items';
                DB::table('xlwms_ny_dispatch_batches')->insert($common + ['total' => 1]);
                DB::table($table)->insert($item);
            }
            $original = (array) DB::table($table)->where('batch_id', $batch)->first();
            $url = "/logistics/oversea/orders/{$order->id}/draft";
            $payload = ['tracking_number' => 'TRACK-RISK-'.$code];
            $challenge = $this->patchJson($url, $payload)->assertConflict()
                ->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
            $this->assertNull($order->fresh()->shipment->tracking_number);
            $this->actingAs($viewer)->patchJson($url, $payload + ['risk_confirmation' => $challenge])->assertForbidden();
            $this->actingAs($other)->patchJson($url, $payload + ['risk_confirmation' => $challenge])->assertConflict();
            $this->actingAs($operator)->patchJson($url, ['tracking_number' => 'DIFFERENT', 'risk_confirmation' => $challenge])->assertConflict();
            $this->patchJson($url, $payload + ['confirm_shipped' => true, 'risk_confirmation' => $challenge])->assertConflict();
            DB::table($table)->where('batch_id', $batch)->update(['status' => $code === 'CA' ? 'in_flight' : 'processing']);
            $this->patchJson($url, $payload + ['risk_confirmation' => $challenge])->assertConflict()
                ->assertJsonMissing(['error_code' => 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED']);
            DB::table($table)->where('batch_id', $batch)->update(['status' => 'uncertain', 'updated_at' => $original['updated_at']]);
            $this->patchJson($url, $payload + ['risk_confirmation' => $challenge])->assertOk()
                ->assertJsonPath('tracking_number', $payload['tracking_number'])->assertJsonPath('shipment_status', 'pending');
            $this->assertSame($original, (array) DB::table($table)->where('batch_id', $batch)->first());
            $this->assertDatabaseHas('audit_records', ['action' => 'logistics.manual_business_risk_confirmed', 'entity_id' => (string) $order->id]);
        }
        Http::assertNothingSent();
    }

    public function test_operator_tracking_save_with_explicit_confirm_shipped_intent_reuses_shipment_service(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $warehouse = $this->warehouses()['US-SM'];
        $order = $this->orderAt($warehouse, '007-G-TRACKING-CONFIRM-SM');
        $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $order->shipment()->update(['carrier' => 'USPS']);
        $url = "/logistics/oversea/orders/{$order->id}/draft";
        $payload = ['tracking_number' => '9400111899223856988123', 'confirm_shipped' => true];
        $this->actingAs($viewer)->patchJson($url, $payload)->assertForbidden();
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'shipment_status' => 'pending']);
        $this->actingAs($operator)->patchJson($url, $payload)->assertOk()
            ->assertJsonPath('auto_shipped', true)->assertJsonPath('shipment_status', 'shipped');
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'shipment_status' => 'shipped', 'tracking_number' => $payload['tracking_number']]);
        $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $order->id, 'progress' => 'shipped']);
    }

    public function test_gated_new_tracking_authorized_confirmation_completes_erp_and_keeps_moreplus_draft_without_proof(): void
    {
        Http::fake();
        config(['tracking_sync_v2.oversea_erp_completion_enabled' => true]);
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $warehouses = $this->warehouses();
        $plain = $this->orderAt($warehouses['US-SM'], '007-G-AUTO-FINISH-SM');
        $draft = $this->orderAt($warehouses['US-SM'], '007-G-AUTO-DRAFT-SM');
        $moreplus = $this->orderAt($warehouses['US-LA'], '007-G-AUTO-PROOF-LA');
        foreach ([$plain, $draft, $moreplus] as $order) {
            $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $order->shipment()->update(['carrier' => 'USPS']);
        }
        $url = "/logistics/oversea/orders/{$plain->id}/draft";
        $payload = ['tracking_number' => '9400111899223856988123', 'confirm_shipped' => true];
        $this->actingAs($viewer)->patchJson($url, $payload)->assertForbidden();
        $this->actingAs($operator)->patchJson($url, $payload)->assertOk()->assertJsonPath('auto_shipped', true);
        $this->assertDatabaseHas('orders', ['id' => $plain->id, 'order_status' => 'completed']);
        $this->assertDatabaseHas('shipments', ['order_id' => $plain->id, 'shipment_status' => 'shipped', 'tracking_number' => $payload['tracking_number']]);
        $this->assertDatabaseHas('audit_records', ['action' => 'order.oversea_tracking_completed', 'entity_id' => (string) $plain->id]);
        $this->patchJson("/logistics/oversea/orders/{$draft->id}/draft", ['tracking_number' => '9400111899223856988124'])
            ->assertOk()->assertJsonPath('auto_shipped', false);
        $this->assertDatabaseHas('shipments', ['order_id' => $draft->id, 'shipment_status' => 'pending', 'shipped_at' => null]);
        $this->patchJson("/logistics/oversea/orders/{$moreplus->id}/draft", ['tracking_number' => '9400111899223856988125', 'confirm_shipped' => true])
            ->assertOk()->assertJsonPath('auto_shipped', false);
        $this->assertDatabaseHas('shipments', ['order_id' => $moreplus->id, 'shipment_status' => 'pending', 'shipped_at' => null]);
        $this->assertDatabaseCount('sync_outbox', 0);
        Http::assertNothingSent();
    }

    public function test_bulk_ship_requires_operator_and_previews_without_writes_then_is_one_use(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $warehouses = $this->warehouses();
        $carrier = Carrier::query()->firstOrCreate(['name' => 'DHL'], [
            'name_en' => 'DHL', 'name_zh' => '敦豪', 'is_active' => true,
        ]);
        $carrier->services()->firstOrCreate(['service_value' => 'DHL PAKET International'], [
            'service_key' => 'uat-g-bulk', 'is_active' => true, 'sort_order' => 1,
        ]);
        $usps = Carrier::query()->firstOrCreate(['name' => 'USPS'], ['name_en' => 'USPS', 'is_active' => true]);
        $usps->services()->firstOrCreate(['service_value' => 'Priority'], [
            'service_key' => 'uat-moreplus-priority', 'is_active' => true, 'sort_order' => 1,
        ]);
        $germany = $this->orderAt($warehouses['DE'], '007-G-BULK-DE', 'DE');
        $moreplus = $this->orderAt($warehouses['US-LA'], '007-G-BULK-LA');
        $this->actingAs($operator)->post("/logistics/oversea/orders/{$germany->id}/approve")->assertRedirect();
        $this->actingAs($operator)->post("/logistics/oversea/orders/{$moreplus->id}/approve")->assertRedirect();
        $germany->shipment()->update([
            'carrier' => 'DHL', 'service' => 'DHL PAKET International',
            'tracking_number' => 'CF123456789DE',
        ]);
        $moreplus->shipment()->update([
            'carrier' => 'USPS', 'service' => 'Priority', 'tracking_number' => '9400111899223856929999',
        ]);
        $ids = [$germany->id, $moreplus->id];
        $url = '/logistics/oversea/bulk-ship';
        $this->actingAs($viewer)->postJson($url.'/preview', ['order_ids' => $ids])->assertForbidden();
        $preview = $this->actingAs($operator)->postJson($url.'/preview', ['order_ids' => $ids])
            ->assertOk()
            ->assertJsonPath('eligible_count', 2)
            ->assertJsonPath('blocked_count', 0)
            ->assertJsonPath('results.0.eligible', true)
            ->assertJsonPath('results.1.eligible', true)
            ->assertJsonPath('results.1.warehouse', 'US-LA')
            ->json();
        $this->assertDatabaseHas('shipments', ['order_id' => $germany->id, 'shipment_status' => 'pending']);
        $this->assertDatabaseHas('shipments', ['order_id' => $moreplus->id, 'shipment_status' => 'pending']);
        $this->actingAs($viewer)->postJson($url.'/apply', [
            'token' => $preview['token'], 'confirmation' => 'CONFIRM_REAL_WAREHOUSE_DISPATCH',
        ])->assertForbidden();
        $this->actingAs($operator)->postJson($url.'/apply', [
            'token' => $preview['token'], 'confirmation' => 'CONFIRM_REAL_WAREHOUSE_DISPATCH',
        ])->assertOk()->assertJsonPath('success_count', 2)->assertJsonPath('failed_count', 0)
            ->assertJsonPath('results.0.status', 'shipped')
            ->assertJsonPath('results.1.status', 'shipped')
            ->assertJsonPath('auto_retry', false)->assertJsonPath('woo_completed', false);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $germany->id, 'shipment_status' => 'shipped', 'tracking_number' => 'CF123456789DE',
        ]);
        $this->assertDatabaseHas('shipments', ['order_id' => $moreplus->id, 'shipment_status' => 'shipped']);
        $shipment = $germany->shipment()->firstOrFail();
        $this->assertDatabaseHas('audit_records', ['entity_type' => get_class($shipment), 'entity_id' => $shipment->getKey(), 'action' => 'shipment.marked_shipped']);
        $shipment = $moreplus->shipment()->firstOrFail();
        $this->assertDatabaseHas('audit_records', ['entity_type' => get_class($shipment), 'entity_id' => $shipment->getKey(), 'action' => 'shipment.marked_shipped']);
        $this->actingAs($operator)->postJson($url.'/apply', [
            'token' => $preview['token'], 'confirmation' => 'CONFIRM_REAL_WAREHOUSE_DISPATCH',
        ])->assertStatus(409);
        $this->assertDatabaseCount('shipments', 2);
    }

    public function test_bulk_ship_stale_preview_does_not_ship_and_missing_tracking_isolated(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $carrier = Carrier::query()->firstOrCreate(['name' => 'DHL'], [
            'name_en' => 'DHL', 'name_zh' => '敦豪', 'is_active' => true,
        ]);
        $carrier->services()->firstOrCreate(['service_value' => 'DHL PAKET International'], [
            'service_key' => 'uat-g-bulk-stale', 'is_active' => true, 'sort_order' => 1,
        ]);
        $first = $this->orderAt($warehouses['DE'], '007-G-BULK-STALE-DE', 'DE');
        $second = $this->orderAt($warehouses['DE'], '007-G-BULK-NO-TRACKING', 'DE');
        foreach ([$first, $second] as $order) {
            $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $order->shipment()->update(['carrier' => 'DHL', 'service' => 'DHL PAKET International']);
        }
        $first->shipment()->update(['tracking_number' => 'CF123456789DE']);
        $url = '/logistics/oversea/bulk-ship';
        $data = $this->actingAs($operator)->postJson($url.'/preview', [
            'order_ids' => [$first->id, $second->id],
        ])->assertOk()->assertJsonPath('eligible_count', 1)
            ->assertJsonPath('blocked_count', 1)->json();
        // Warehouse changes Tracking after preflight: do not confirm the stale number.
        $first->shipment()->update(['tracking_number' => 'CF123456780DE']);
        $this->actingAs($operator)->postJson($url.'/apply', [
            'token' => $data['token'], 'confirmation' => 'CONFIRM_REAL_WAREHOUSE_DISPATCH',
        ])->assertOk()->assertJsonPath('success_count', 0)
            ->assertJsonPath('failed_count', 2)->assertJsonPath('results.0.status', 'skipped');
        $this->assertDatabaseHas('shipments', ['order_id' => $first->id, 'shipment_status' => 'pending']);
        $this->assertDatabaseHas('shipments', ['order_id' => $second->id, 'shipment_status' => 'pending']);
    }

    public function test_bulk_ship_uses_existing_us_sm_contract_and_rejects_duplicate_tracking_or_invalid_confirmation(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $warehouses = $this->warehouses();
        $first = $this->orderAt($warehouses['US-SM'], '007-G-BULK-USSM');
        $second = $this->orderAt($warehouses['US-SM'], '007-G-BULK-USSM-DUP');
        foreach ([$first, $second] as $order) {
            $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
            $order->shipment()->update(['carrier' => 'USPS']);
        }
        $first->shipment()->update(['tracking_number' => '9400111899223856988123']);
        $second->shipment()->update(['tracking_number' => '9400111899223856988123']);
        $url = '/logistics/oversea/bulk-ship';
        $this->actingAs($operator)->postJson($url.'/preview', [
            'order_ids' => [$first->id, $second->id],
        ])->assertOk()->assertJsonPath('eligible_count', 0);
        $second->shipment()->update(['tracking_number' => null]);
        $preview = $this->actingAs($operator)->postJson($url.'/preview', [
            'order_ids' => [$first->id],
        ])->assertOk()->assertJsonPath('eligible_count', 1)->json();
        $this->actingAs($operator)->postJson($url.'/apply', [
            'token' => $preview['token'],
        ])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->assertDatabaseHas('shipments', ['order_id' => $first->id, 'shipment_status' => 'pending']);
        $this->actingAs($operator)->postJson($url.'/apply', [
            'token' => $preview['token'], 'confirmation' => 'CONFIRM_REAL_WAREHOUSE_DISPATCH',
        ])->assertOk()->assertJsonPath('success_count', 1);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $first->id, 'shipment_status' => 'shipped', 'tracking_number' => '9400111899223856988123',
        ]);
    }

    private function warehouses(): array
    {
        $rows = [
            'US-NY' => ['us-ny', '美东纽约仓'],
            'US-LA' => ['us-la', '美西 MorePlus 仓'],
            'US-SM' => ['us-3sm', '美国3世迈仓'],
            'DE' => ['de', '德国天运仓'],
            'CA' => ['ca', '加拿大仓'],
        ];
        $result = [];
        foreach ($rows as $code => [$slug, $name]) {
            $result[$code] = Warehouse::query()->updateOrCreate(['code' => $code], [
                'slug' => $slug,
                'name' => $name,
                'type' => 'warehouse',
                'is_active' => true,
                'priority' => 10,
            ]);
        }
        Warehouse::query()->updateOrCreate(['code' => '007'], ['slug' => '007', 'name' => '007 本地仓库', 'type' => 'warehouse', 'is_active' => true, 'priority' => 99]);
        Warehouse::query()->updateOrCreate(['code' => 'FACTORY'], ['slug' => 'factory', 'name' => '中国工厂', 'type' => 'warehouse', 'is_active' => true, 'priority' => 98]);
        $product = Product::query()->firstOrCreate(['sku' => 'REVIEW-SKU'], ['name' => 'Review Product', 'product_type' => 'simple', 'is_active' => true]);
        foreach ($result as $warehouse) {
            InventorySyncBatch::query()->create(['warehouse_id' => $warehouse->id, 'source_type' => 'api', 'sync_mode' => 'full', 'status' => 'confirmed', 'confirmed_at' => now()]);
            WarehouseInventory::query()->updateOrCreate(['warehouse_id' => $warehouse->id, 'product_id' => $product->id], ['quantity_on_hand' => 100, 'quantity_reserved' => 0]);
        }

        return $result;
    }

    private function markAsPaidWooOrder(Order $order, string $externalOrderNumber): void
    {
        config(['services.woocommerce.order_sync_enabled' => true]);
        SyncRun::create([
            'run_type' => 'woocommerce_order_incremental', 'provider_key' => 'woocommerce',
            'connection_key' => config('services.woocommerce.connection_key', 'beyourlover.com') ?: 'beyourlover.com',
            'status' => 'completed', 'started_at' => now()->subMinutes(5), 'completed_at' => now(),
        ]);
        $order->update([
            'source_type' => 'woocommerce',
            'external_order_number' => $externalOrderNumber,
        ]);
        $order->financials()->create([
            'currency' => 'USD',
            'provider' => 'woocommerce',
            'provider_reference' => $externalOrderNumber,
            'provider_order_status' => 'processing',
            'provider_modified_at' => now(),
            'payment_method' => 'woocommerce_payments',
            'payment_transaction_id' => 'TEST-'.strtoupper(str_replace(['-', ' '], '', $externalOrderNumber)).'-'.uniqid(),
            'paid_at' => now(),
            'provider_order_total' => '20.00',
            'revenue_provenance' => 'provider_import',
            'completeness_status' => 'INCOMPLETE',
        ]);
    }

    private function orderAt(Warehouse $warehouse, string $erpOrderId, string $country = 'US'): Order
    {
        $order = Order::query()->create([
            'internal_order_number' => 'INT-'.uniqid(),
            'erp_order_id' => $erpOrderId,
            'source_type' => 'manual_other',
            'order_kind' => 'customer',
            'external_order_number' => 'SOURCE-'.uniqid(),
            'order_date' => '2026-09-10',
            'order_status' => 'pending_shipment',
        ]);
        $order->address()->create([
            'recipient_name' => 'Review Recipient', 'phone' => '+1 555 0100',
            'email' => 'review.recipient@example.test', 'company' => 'Review Company', 'country' => $country,
            'province_state' => 'CA', 'city' => 'City', 'address_line_1' => '1 Main St', 'postal_code' => '90001',
        ]);
        $order->items()->create([
            'product_id' => Product::query()->where('sku', 'REVIEW-SKU')->value('id'),
            'product_summary' => 'Review Product', 'sku' => 'REVIEW-SKU', 'quantity' => 2,
            'unit_price' => '10.00', 'line_revenue' => '20.00',
        ]);
        $order->shipment()->create([
            'shipment_status' => 'pending', 'warehouse_id' => $warehouse->id,
            'warehouse_selection_source' => 'manual',
        ]);

        return $order->fresh(['address', 'items', 'shipment.warehouse']);
    }

    private function userWith(array $permissions): User
    {
        $role = Role::query()->create([
            'key' => 'oversea-test-'.uniqid(),
            'label' => 'Oversea Test',
        ]);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(
                ['key' => $permission],
                ['label' => $permission],
            );
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function operationsUser(string $email): User
    {
        $role = Role::query()->firstOrCreate([
            'key' => 'role_preset_operations',
        ], ['label' => '运营']);
        $user = User::factory()->create(['email' => $email, 'is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    public function test_us_sm_single_manual_download_is_repeatable_with_stable_ref_and_no_oms_write(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-SM'], '007erp-1031-c41863');
        $this->markAsPaidWooOrder($order, 'WC-US-SM');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        Http::preventStrayRequests();
        Http::fake();
        $url = "/logistics/oversea/us-3sm/orders/{$order->id}/manual-export";
        $first = $this->actingAs($user)->get($url)->assertOk();
        $second = $this->actingAs($user)->get($url)->assertOk();
        $rows1 = $this->xlsxRows($first->getContent());
        $rows2 = $this->xlsxRows($second->getContent());
        $this->assertCount(2, $rows1);
        $this->assertCount(2, $rows2);
        $this->assertSame('Yangfan', $rows1[1][0]);
        $this->assertSame('Upload_Shipping_Label', $rows1[1][5]);
        $this->assertSame('USPS', $rows1[1][6]);
        $this->assertSame('REVIEW-SKU', $rows1[1][24]);
        $this->assertSame('2', $rows1[1][25]);
        // OMS import requires clean integer digits, not a numerical Excel cell
        // which its returned error report reserializes as text '2.0'.
        $this->assertStringContainsString(
            '<c r="Z2" t="inlineStr"><is><t xml:space="preserve">2</t></is></c>',
            $this->xlsxXml($first->getContent())
        );
        $this->assertSame($rows1[1][3], $rows1[1][4]);
        $this->assertSame($rows2[1][3], $rows2[1][4]);
        $this->assertSame($rows1[1][3], $rows2[1][3]);
        $this->assertDatabaseCount('warehouse_order_references', 1);
        $this->assertStringContainsString('DO NOT SHIP', $rows1[1][23]);
        $this->assertStringContainsString('current drafts', $rows1[1][23]);
        $this->assertStringContainsString('private', $first->headers->get('Cache-Control'));
        $this->assertSame('pending', $order->fresh()->shipment->shipment_status);
        Http::assertNothingSent();
    }

    public function test_us_sm_invalid_outbound_quantities_fail_before_excel_export(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-SM'], '007erp-1031-c41867');
        $this->markAsPaidWooOrder($order, 'WC-US-SM-GUARD');
        $this->actingAs($user)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $url = "/logistics/oversea/us-3sm/orders/{$order->id}/manual-export";

        foreach ([0, 100000] as $badQuantity) {
            $order->items()->firstOrFail()->update(['quantity' => $badQuantity]);
            $this->actingAs($user)->get($url)->assertStatus(422);
        }
    }

    public function test_us_sm_manual_download_needs_review_and_operator_role_and_is_warehouse_isolated(): void
    {
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-SM'], '007erp-1031-c41864');
        $ny = $this->orderAt($w['US-NY'], '007erp-1031-c41865');
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $this->actingAs($operator)->get("/logistics/oversea/us-3sm/orders/{$order->id}/manual-export")
            ->assertStatus(422);
        $this->actingAs($operator)->post("/logistics/oversea/orders/{$order->id}/approve")->assertRedirect();
        $this->actingAs($viewer)->get("/logistics/oversea/us-3sm/orders/{$order->id}/manual-export")
            ->assertForbidden();
        $this->actingAs($operator)->get("/logistics/oversea/us-3sm/orders/{$ny->id}/manual-export")
            ->assertNotFound();
    }

    public function test_us_sm_previous_automatic_create_http_routes_permanently_disabled(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $w = $this->warehouses();
        $order = $this->orderAt($w['US-SM'], '007erp-1031-c41866');
        Http::preventStrayRequests();
        Http::fake();
        $paths = [
            '/logistics/oversea/us-3sm/xlwms/sync',
            "/logistics/oversea/us-3sm/orders/{$order->id}/xlwms/send",
            "/logistics/oversea/us-3sm/orders/{$order->id}/xlwms/web-draft",
            "/logistics/oversea/us-3sm/orders/{$order->id}/xlwms/reship-create",
        ];
        foreach ($paths as $path) {
            $response = $this->actingAs($operator)->postJson($path, []);
            $response->assertStatus(410)->assertJsonPath('code', 'XLWMS_MANUAL_ORDER_ONLY');
        }
        $viewer = $this->userWith(['logistics.view']);
        $this->actingAs($viewer)->postJson(
            "/logistics/oversea/us-3sm/orders/{$order->id}/xlwms/web-draft", []
        )->assertForbidden();
        Http::assertNothingSent();
    }
}

final class TrackingReturnFakeWooGateway implements WooCommerceTrackingGateway
{
    public int $trackingCalls = 0;

    public int $orderStatusCalls = 0;

    public int $providerOrderId = 0;

    public string $trackingNumber = '';

    public array $lineItems = [];

    public function descriptor(): array
    {
        return ['configured' => true, 'url' => 'https://shop.test', 'connection_key' => 'shop-a'];
    }

    public function inspectOrderStatus(int $providerOrderId): string
    {
        return 'processing';
    }

    public function inspectTracking(int $providerOrderId): array
    {
        return ['tracking_number' => $this->trackingNumber, 'provider' => 'usps', 'ship_date' => '2026-09-15', 'has_tracking' => $this->trackingNumber !== ''];
    }

    public function syncTracking(int $providerOrderId, string $providerSlug, string $trackingNumber, string $shipDate, array $lineItems = []): array
    {
        $this->trackingCalls++;
        $this->providerOrderId = $providerOrderId;
        $this->trackingNumber = $trackingNumber;
        $this->lineItems = $lineItems;

        return ['written' => true, 'verified' => true];
    }

    public function syncOrderStatus(int $providerOrderId, string $status): array
    {
        $this->orderStatusCalls++;

        return ['written' => true, 'verified' => true, 'status' => $status];
    }
}
