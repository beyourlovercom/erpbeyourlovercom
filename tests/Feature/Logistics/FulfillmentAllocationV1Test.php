<?php

namespace Tests\Feature\Logistics;

use App\Models\Role;
use App\Models\User;
use App\Modules\Finance\Application\FxReferenceSettingsService;
use App\Modules\Inventory\Application\InventoryAvailabilityProjection;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Application\AutomaticAllocationService;
use App\Modules\Logistics\Application\Domestic\DomesticReviewDecisionService;
use App\Modules\Logistics\Application\FulfillmentAllocationSubmissionService;
use App\Modules\Logistics\Application\LogisticsStatusSummary;
use App\Modules\Logistics\Application\MorePlusPhysicalStockReader;
use App\Modules\Logistics\Application\OverseaWarehouseReviewService;
use App\Modules\Logistics\Application\ParentFulfillmentReallocationService;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Application\OrderWorkflowStatusProjection;
use App\Modules\Orders\Application\OrderWorkflowStatusService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class FulfillmentAllocationV1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
    }

    public function test_destination_allowlist_blocks_new_us_germany_allocation_and_preserves_eligible_manual_routes(): void
    {
        [$user, $order] = $this->scenario(1);
        $item = $order->items->first();
        $de = Warehouse::where('code', 'DE')->firstOrFail();
        $assignments = [['order_item_id' => $item->id, 'source_code' => 'DE']];
        $base = '/logistics/orders/'.$order->id.'/fulfillment-allocation';
        $this->actingAs($user)->get('/logistics/wait-stock')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.germany_warehouse_eligible', false)
            ->where('orders.data.0.country_display', 'US-美国/北美')
            ->where('orders.data.0.items.0.availability', fn ($rows) => ! collect($rows)->contains('warehouse_id', $de->id)));
        $this->postJson($base.'/preflight', ['assignments' => $assignments])->assertOk()->assertJsonPath('can_submit', false);
        $this->postJson($base.'/cost-preview', ['mode' => 'manual', 'assignments' => $assignments])->assertStatus(422);
        $this->postJson($base.'/manual', ['assignments' => $assignments, 'stock_exception_acknowledged' => true])->assertStatus(422);
        $this->postJson($base.'/quick', ['assignments' => [['order_item_id' => $item->id, 'warehouse_id' => $de->id]], 'stock_exception_acknowledged' => true])->assertStatus(422);
        $this->assertDatabaseMissing('fulfillment_allocations', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);
        $order->address()->update(['country' => 'GB']);
        $this->get('/logistics/wait-stock')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.germany_warehouse_eligible', true)
            ->where('orders.data.0.country_display', 'GB-英国/欧洲（非欧盟）'));
        $this->postJson($base.'/manual', ['assignments' => $assignments, 'stock_exception_acknowledged' => true])->assertOk();
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $de->id]);
    }

    public function test_allocation_freeze_is_an_isolated_queue_and_only_explicit_single_submission_releases_it(): void
    {
        [$user, $order] = $this->scenario(1);
        $viewer = $this->userWith(['logistics.view']);
        $base = '/logistics/orders/'.$order->id.'/fulfillment-allocation';
        $originalStatus = $order->order_status;
        $this->actingAs($viewer)->postJson($base.'/freeze')->assertForbidden();
        $this->actingAs($user)->postJson($base.'/freeze')->assertOk()->assertJsonPath('status', 'frozen');
        $this->assertTrue($order->fresh()->allocation_frozen);
        $this->assertSame($originalStatus, $order->fresh()->order_status);
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);
        $this->get('/logistics/wait-stock')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('pendingTotal', 0)->where('frozenTotal', 1)->has('orders.data', 0));
        $this->get('/logistics/wait-stock?allocation_view=frozen')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('allocationView', 'frozen')->where('orders.data.0.id', $order->id));
        $this->postJson('/logistics/wait-stock/batch-allocation', [
            'order_ids' => [$order->id], 'action' => 'warehouse', 'warehouse_code' => 'FACTORY', 'confirmed' => true,
        ])->assertOk()->assertJsonPath('results.0.ok', false);
        $this->assertSame('allocation_frozen', app(AutomaticAllocationService::class)->preview($order->fresh())['reason_code']);
        $payload = ['assignments' => [['order_item_id' => $order->items->first()->id, 'source_code' => 'FACTORY']], 'stock_exception_acknowledged' => true];
        $this->postJson($base.'/manual', $payload)->assertConflict();
        $this->assertTrue($order->fresh()->allocation_frozen);
        $factory = Warehouse::query()->where('code', 'FACTORY')->firstOrFail();
        $this->postJson('/logistics/orders/'.$order->id.'/draft', ['warehouse_id' => $factory->id])->assertConflict();
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);
        $this->postJson($base.'/manual', ['assignments' => [['order_item_id' => $order->items->first()->id, 'source_code' => 'INVALID']], 'confirm_frozen_allocation' => true])->assertStatus(422);
        $this->assertTrue($order->fresh()->allocation_frozen);
        $this->postJson($base.'/manual', $payload + ['confirm_frozen_allocation' => true])->assertOk();
        $this->assertFalse($order->fresh()->allocation_frozen);
        $this->postJson($base.'/freeze')->assertConflict();
        $this->get('/logistics/wait-stock?allocation_view=frozen')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('frozenTotal', 0)->has('orders.data', 0));
    }

    public function test_wait_stock_page_is_vita_assisted_allocation_surface_and_excludes_007(): void
    {
        [$user, $order] = $this->scenario(1);
        self::assertTrue($user->fresh('roles.permissions')->can('logistics.view'));

        $this->actingAs($user)->get('/logistics/wait-stock')->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->component('Logistics/FulfillmentAllocation')
                ->where('orders.data.0.id', $order->id)
                ->where('globalGridPilotAvailable', true)
                ->where('globalGridPilotEnabled', true)
                ->where('orders.data.0.allocation_decision.status', 'manual_review')
                ->where('orders.data.0.allocation_decision.policy.system_is_advisory', true)
                ->where('orders.data.0.allocation_decision.policy.human_confirmation_required', true)
                ->where('warehouses', function ($rows): bool {
                    $codes = collect($rows)->pluck('code')->all();

                    return ! in_array('007', $codes, true)
                        && in_array('FACTORY', $codes, true)
                        && collect($codes)->diff(['FACTORY', 'US-NY', 'US-LA', 'US-SM', 'US-AMZ', 'DE', 'CA', 'TINGON'])->isEmpty();
                })
        );
    }

    public function test_wait_stock_legacy_is_an_explicit_opt_out_and_default_restores_global_grid(): void
    {
        [$user, $order] = $this->scenario(1);
        $this->actingAs($user)->get('/logistics/wait-stock?global_grid=0')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Logistics/FulfillmentAllocation')
            ->where('globalGridPilotEnabled', false)
            ->where('orders.data.0.id', $order->id));

        $this->actingAs($user)->get('/logistics/wait-stock?global_grid=1')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Logistics/FulfillmentAllocation')
            ->where('globalGridPilotEnabled', true));
    }

    public function test_wait_stock_archive_only_operator_uses_existing_audited_batch_and_suppresses_archived_order(): void
    {
        [, $order] = $this->scenario(1);
        $viewer = $this->userWith(['logistics.view', 'orders.view']);
        $archiver = $this->userWith(['logistics.view', 'orders.view', 'orders.archive']);

        $this->actingAs($viewer)->get('/logistics/wait-stock')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Logistics/FulfillmentAllocation')
                ->where('canArchive', false)
                ->where('canOperate', false));
        $this->actingAs($archiver)->get('/logistics/wait-stock')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Logistics/FulfillmentAllocation')
                ->where('canArchive', true)
                ->where('canOperate', false));

        $this->actingAs($viewer)->postJson('/orders/archive/batch', [
            'order_ids' => [$order->id],
        ])->assertForbidden();
        $payload = ['order_ids' => [$order->id]];
        $confirmation = $this->actingAs($archiver)->postJson('/orders/archive/batch', $payload)->assertStatus(409)->json('confirmation');
        $this->assertNull($order->fresh()->operational_archived_at);
        $this->actingAs($archiver)->postJson('/orders/archive/batch', $payload + ['risk_confirmation' => $confirmation])->assertOk()->assertJsonPath('success_count', 1)
            ->assertJsonPath('failed_count', 0);
        $this->assertNotNull($order->fresh()->operational_archived_at);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'deleted_at' => null, 'operational_archived_by' => $archiver->id,
        ]);

        $this->actingAs($archiver)->get('/logistics/wait-stock')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Logistics/FulfillmentAllocation')
                ->where('orders.total', 0));
        $this->actingAs($archiver)->postJson('/orders/archive/batch', [
            'order_ids' => [$order->id],
        ])->assertOk()->assertJsonPath('success_count', 0)
            ->assertJsonPath('failed_count', 1);
    }

    public function test_batch_allocation_requires_operate_permission_and_explicit_confirmation(): void
    {
        [$owner, $order] = $this->scenario(1);
        $viewer = $this->userWith(['logistics.view']);
        $this->actingAs($viewer)->postJson('/logistics/wait-stock/batch-allocation', [
            'order_ids' => [$order->id],
            'action' => 'warehouse',
            'warehouse_code' => 'US-LA',
            'confirmed' => true,
        ])->assertForbidden();

        $this->actingAs($owner)->postJson('/logistics/wait-stock/batch-allocation', [
            'order_ids' => [$order->id],
            'action' => 'warehouse',
            'warehouse_code' => 'US-LA',
        ])->assertUnprocessable();

        $this->actingAs($owner)->postJson('/logistics/wait-stock/batch-allocation', [
            'order_ids' => [$order->id, $order->id],
            'action' => 'warehouse',
            'warehouse_code' => 'US-LA',
            'confirmed' => true,
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('fulfillment_allocations', ['order_id' => $order->id]);
    }

    public function test_batch_manual_isolates_gift_failures_and_never_repeats_a_submitted_order(): void
    {
        [$owner, $eligible] = $this->scenario(1);
        [, $gift] = $this->scenario(1);
        $gift->items()->firstOrFail()->forceFill(['sku' => 'gift'])->save();

        $warehouse = Warehouse::query()->where('code', 'US-LA')->firstOrFail();
        $productId = (int) $eligible->items()->firstOrFail()->product_id;
        WarehouseInventory::query()->create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $productId,
            'quantity_on_hand' => 20,
            'quantity_reserved' => 0,
            'inbound_at' => now()->subDays(3),
            'location' => 'BATCH-UAT-001',
        ]);

        $payload = [
            'order_ids' => [$eligible->id, $gift->id],
            'action' => 'warehouse',
            'warehouse_code' => 'US-LA',
            'confirmed' => true,
        ];
        $response = $this->actingAs($owner)->postJson('/logistics/wait-stock/batch-allocation', $payload)
            ->assertOk()->assertJsonPath('results.1.ok', false);
        $this->assertDatabaseMissing('fulfillment_allocations', ['order_id' => $gift->id]);

        // Confirm one real warehouse allocation and one isolated gift rejection.
        $response->assertJsonPath('succeeded', 1)->assertJsonPath('failed', 1)
            ->assertJsonPath('results.0.ok', true);
        $this->assertDatabaseHas('fulfillment_allocations', [
            'order_id' => $eligible->id, 'status' => 'submitted',
        ]);
        $retry = $this->actingAs($owner)->postJson('/logistics/wait-stock/batch-allocation', $payload)
            ->assertOk()->assertJsonPath('succeeded', 0)
            ->assertJsonPath('results.0.ok', false)
            ->assertJsonPath('results.1.ok', false);
        self::assertSame(2, count((array) $response->json('results')));
    }

    public function test_batch_recommend_requires_matching_per_order_plan_key(): void
    {
        [$owner, $order] = $this->scenario(1);
        $this->actingAs($owner)->postJson('/logistics/wait-stock/batch-allocation', [
            'order_ids' => [$order->id],
            'action' => 'recommend',
            'confirmed' => true,
            'plan_keys' => [],
        ])->assertOk()->assertJsonPath('succeeded', 0)
            ->assertJsonPath('results.0.ok', false);
        $this->assertDatabaseMissing('fulfillment_allocations', ['order_id' => $order->id]);
    }

    public function test_legacy_unassigned_route_with_rejected_allocation_can_submit_one_us_sm_shipment(): void
    {
        [$user, $order] = $this->scenario(2);
        $items = $order->items()->orderBy('id')->get();
        $usSm = Warehouse::query()->where('code', 'US-SM')->firstOrFail();
        $order->forceFill([
            'routing_warehouse_code' => 'UNASSIGNED',
            'routing_revision' => 1,
            'workflow_status' => 'pending_allocation',
        ])->save();
        $order->shipment()->create([
            'warehouse_id' => null,
            'shipment_status' => 'pending',
        ]);
        FulfillmentAllocation::query()->create([
            'order_id' => $order->id,
            'status' => 'rejected',
            'decision_source' => 'manual',
        ]);

        $this->actingAs($user)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual', [
            'assignments' => [
                ['order_item_id' => $items[0]->id, 'source_code' => 'US-SM'],
                ['order_item_id' => $items[1]->id, 'source_code' => 'US-SM'],
            ],
            'decision_note' => 'Legacy routing fix UAT: preserve source SKU and select actual warehouse',
            'stock_exception_acknowledged' => true,
        ])->assertOk()->assertJsonPath('status', 'submitted');

        $fresh = $order->fresh(['shipment', 'items']);
        self::assertSame('US-SM', $fresh->routing_warehouse_code);
        self::assertSame(2, $fresh->routing_revision);
        self::assertSame((int) $usSm->id, (int) $fresh->shipment->warehouse_id);
        self::assertSame('allocation', $fresh->shipment->warehouse_selection_source);
        self::assertSame('pending_review', $fresh->workflow_status);
        self::assertSame(1, $fresh->workflow_revision);
        self::assertCount(0, $fresh->originalFulfillmentChildren);
        self::assertSame($items->pluck('sku')->all(), $fresh->items->sortBy('id')->pluck('source_sku')->values()->all());
        $this->assertDatabaseHas('order_warehouse_route_histories', [
            'order_id' => $order->id,
            'actor_id' => $user->id,
            'from_code' => 'UNASSIGNED',
            'to_code' => 'US-SM',
            'revision' => 2,
        ]);
        $this->assertDatabaseHas('fulfillment_allocations', [
            'order_id' => $order->id,
            'status' => 'submitted',
        ]);
    }

    public function test_factory_allocation_waits_for_liang_review_before_ready_queue(): void
    {
        config()->set('warehouse_final_sku.require_verified_mapping', true);
        [$user, $order] = $this->scenario(1);
        $item = $order->items()->firstOrFail();
        app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $item->id, 'source_code' => 'FACTORY'],
        ], null, $user, true);

        $fresh = $order->fresh();
        self::assertSame('pending_shipment', $fresh->order_status->value);
        self::assertSame('pending_review', $fresh->workflow_status);
        $progress = app(OrderProgressQuery::class);
        self::assertSame(1, $progress->domesticReview(Order::query())->whereKey($order->id)->count());
        self::assertSame(0, $progress->domesticReady(Order::query())->whereKey($order->id)->count());
        $this->assertDatabaseMissing('order_operational_markers', ['order_id' => $order->id, 'marker' => 'domestic_reviewed']);

        app(DomesticReviewDecisionService::class)
            ->decide($fresh, 'approve', null, $user);
        self::assertSame('sending', $order->fresh()->workflow_status);
        self::assertSame(0, $progress->domesticReview(Order::query())->whereKey($order->id)->count());
        self::assertSame(1, $progress->domesticReady(Order::query())->whereKey($order->id)->count());
    }

    public function test_ca_manual_allocation_preserves_provider_stock_across_mysql_session_zones(): void
    {
        config()->set('wlwy.ca_inventory_apply_enabled', true);
        [$user, $order] = $this->scenario(1);
        $order->address()->update(['country' => 'CA', 'province_state' => 'ON', 'city' => 'Toronto', 'postal_code' => 'M5V 1A1']);
        $item = $order->items()->firstOrFail();
        $ca = Warehouse::query()->where('code', 'CA')->firstOrFail();
        ProductWarehouseSku::query()->create(['product_id' => $item->product_id,
            'warehouse_id' => $ca->id, 'sku' => 'CA-ACTUAL', 'is_active' => true, 'verified_at' => now()]);
        $clock = UsNyStockClock::class;
        $stock = $clock::utc(fn () => WarehouseInventory::query()->create([
            'warehouse_id' => $ca->id, 'product_id' => $item->product_id,
            'quantity_on_hand' => 25, 'quantity_reserved' => 0,
            'provider_available_quantity' => 25, 'provider_stock_synced_at' => now()]));
        $mysql = \DB::connection()->getDriverName() === 'mysql';
        $original = $mysql ? \DB::scalar('SELECT @@session.time_zone') : null;
        try {
            if ($mysql) {
                \DB::statement("SET time_zone = '-08:00'");
            }
            $projection = app(InventoryAvailabilityProjection::class);
            $this->assertSame(25, $projection->forRows(collect([$stock->fresh()]))[$stock->id]);
            $this->actingAs($user)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual', [
                'assignments' => [['order_item_id' => $item->id, 'source_code' => 'CA']],
            ])->assertSuccessful();
            $this->assertSame('pending_review', $order->fresh()->workflow_status);
            $this->assertSame('CA-ACTUAL', $item->fresh()->final_sku);
            $this->assertSame(0, $stock->fresh()->quantity_reserved);
            $this->assertSame(25, $projection->forRows(collect([$stock->fresh()]))[$stock->id]);
            if ($mysql) {
                $this->assertSame('+00:00', \DB::scalar('SELECT @@session.time_zone'));
            }
        } finally {
            if ($mysql) {
                \DB::statement('SET time_zone = ?', [$original]);
            }
        }
    }

    public function test_us_ny_split_allocation_reserves_only_actual_physical_sku(): void
    {
        config()->set('xlwms.us_ny_inventory_physical_apply_enabled', true);
        [$user, $order] = $this->scenario(2);
        $items = $order->items()->orderBy('id')->get();
        $ny = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        ProductWarehouseSku::query()->create(['product_id' => $items[0]->product_id,
            'warehouse_id' => $ny->id, 'sku' => 'NY-ACTUAL', 'is_active' => true, 'verified_at' => now()]);
        $stock = UsNyStockClock::utc(fn () => WarehouseInventory::query()->create([
            'warehouse_id' => $ny->id, 'product_id' => $items[0]->product_id,
            'quantity_on_hand' => 10, 'quantity_reserved' => 0,
            'provider_available_quantity' => 10, 'provider_stock_synced_at' => now()]));
        app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $items[0]->id, 'source_code' => 'US-NY'],
            ['order_item_id' => $items[1]->id, 'source_code' => 'FACTORY'],
        ], null, $user, true);
        $nyChild = $order->fresh()->originalFulfillmentChildren()->with('shipment.warehouse', 'items')->get()
            ->first(fn ($child) => $child->shipment->warehouse->code === 'US-NY');
        self::assertNotNull($nyChild);
        self::assertSame('NY-ACTUAL', $nyChild->items->first()->final_sku);
        self::assertSame(0, $stock->fresh()->quantity_reserved);
        $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $nyChild->id, 'warehouse_id' => $ny->id, 'status' => 'reserved']);
        $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $order->id]);
        self::assertSame(10, app(InventoryAvailabilityProjection::class)->forRows(collect([$stock->fresh()]))[$stock->id]);
    }

    public function test_overseas_allocation_waits_for_dede_review_before_sending(): void
    {
        [$user, $order] = $this->scenario(1);
        $item = $order->items()->firstOrFail();
        app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $item->id, 'source_code' => 'US-SM'],
        ], null, $user, true);

        $fresh = $order->fresh();
        self::assertSame('pending_review', $fresh->workflow_status);
        $progress = app(OrderProgressQuery::class);
        self::assertSame(1, $progress->applyPhase(Order::query(), 'pending_review')->whereKey($order->id)->count());
        self::assertSame(0, $progress->readyForShipment(Order::query())->whereKey($order->id)->count());

        // The allocation acknowledgement is not stock evidence. Provide the
        // physical warehouse's stock before testing successful Dede approval.
        WarehouseInventory::query()->create([
            'warehouse_id' => Warehouse::query()->where('code', 'US-SM')->value('id'),
            'product_id' => $item->product_id, 'quantity_on_hand' => 10, 'quantity_reserved' => 0,
        ]);
        app(OverseaWarehouseReviewService::class)->approve($fresh, $user);
        self::assertSame('sending', $order->fresh()->workflow_status);
        self::assertSame(0, $progress->applyPhase(Order::query(), 'pending_review')->whereKey($order->id)->count());
        self::assertSame(1, $progress->readyForShipment(Order::query())->whereKey($order->id)->count());
    }

    public function test_explicit_manual_sending_override_is_still_available_after_allocation(): void
    {
        [$user, $order] = $this->scenario(1);
        app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $order->items()->firstOrFail()->id, 'source_code' => 'FACTORY'],
        ], null, $user, true);
        self::assertSame('pending_review', $order->fresh()->workflow_status);
        app(OrderWorkflowStatusService::class)
            ->set($order->fresh(), 'sending', (int) $order->fresh()->workflow_revision, $user);

        self::assertSame('sending', $order->fresh()->workflow_status);
        self::assertSame(1, app(OrderProgressQuery::class)
            ->domesticReady(Order::query())->whereKey($order->id)->count());
        $this->assertDatabaseMissing('order_operational_markers', [
            'order_id' => $order->id, 'marker' => 'domestic_reviewed',
        ]);
    }

    public function test_amazon_joins_overseas_review_while_tingon_remains_non_review(): void
    {
        foreach (['TINGON', 'US-AMZ'] as $warehouseCode) {
            [$user, $order] = $this->scenario(1);
            app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
                ['order_item_id' => $order->items()->firstOrFail()->id, 'source_code' => $warehouseCode],
            ], null, $user, true);

            self::assertSame($warehouseCode, $order->fresh('shipment.warehouse')->shipment?->warehouse?->code);
            self::assertSame($warehouseCode === 'US-AMZ' ? 'pending_review' : null, $order->fresh()->workflow_status);
            self::assertSame($warehouseCode === 'US-AMZ' ? 1 : 0, (int) $order->fresh()->workflow_revision);
        }
    }

    public function test_direct_shipment_draft_still_forbids_real_warehouse_mismatch(): void
    {
        [$user, $order] = $this->scenario(1);
        $usSm = Warehouse::query()->where('code', 'US-SM')->firstOrFail();
        $order->forceFill([
            'routing_warehouse_code' => 'US-NY',
            'routing_revision' => 3,
        ])->save();

        try {
            app(ShipmentService::class)->saveDraft($order, [
                'warehouse_id' => $usSm->id,
                'warehouse_selection_source' => 'manual',
            ], $user);
            self::fail('A direct cross-warehouse shipment draft must remain blocked');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }

        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);
        self::assertSame('US-NY', $order->fresh()->routing_warehouse_code);
        self::assertSame(3, $order->fresh()->routing_revision);
        $this->assertDatabaseMissing('order_warehouse_route_histories', ['order_id' => $order->id]);
    }

    public function test_manual_split_materializes_a_b_derived_orders_and_downstream_logistics_only_sees_children(): void
    {
        [$user, $order] = $this->scenario(2);
        $items = $order->items()->orderBy('id')->get();
        app(OrderWorkflowStatusService::class)
            ->set($order, 'pending_allocation', (int) $order->workflow_revision, $user);

        $this->actingAs($user)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual', [
            'assignments' => [
                ['order_item_id' => $items[0]->id, 'source_code' => 'US-LA'],
                ['order_item_id' => $items[1]->id, 'source_code' => 'FACTORY'],
            ],
            'decision_note' => '人工确认拆分更适合本单',
            'stock_exception_acknowledged' => true,
        ])->assertOk()->assertJsonPath('decision_source', 'manual');

        $allocation = FulfillmentAllocation::query()->where('order_id', $order->id)->firstOrFail();
        self::assertSame('submitted', $allocation->status);
        self::assertSame('manual', $allocation->decision_source);
        self::assertTrue((bool) ($allocation->plan_snapshot['is_split'] ?? false));
        self::assertSame(2, $allocation->plan_snapshot['shipment_count']);
        self::assertSame(['FACTORY', 'US-LA'], collect($allocation->plan_snapshot['segments'])->pluck('source_code')->sort()->values()->all());
        self::assertNull($order->fresh()->workflow_status);
        self::assertSame(2, $order->fresh()->workflow_revision);
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);

        $children = $order->fresh()->fulfillmentChildren()->with(['items', 'shipment.warehouse'])->orderBy('fulfillment_suffix')->get();
        self::assertCount(2, $children);
        self::assertSame([$order->erp_order_id.'A', $order->erp_order_id.'B'], $children->pluck('erp_order_id')->all());
        self::assertSame(['A', 'B'], $children->pluck('fulfillment_suffix')->all());
        self::assertSame([$order->order_date->toDateString(), $order->order_date->toDateString()], $children->map(fn ($child) => $child->order_date->toDateString())->all());
        self::assertSame([$order->owner_id, $order->owner_id], $children->pluck('owner_id')->all());
        self::assertSame(['fulfillment_derived', 'fulfillment_derived'], $children->map(fn ($child) => $child->order_kind?->value)->all());
        self::assertSame(['US-LA', 'FACTORY'], $children->map(fn ($child) => $child->shipment?->warehouse?->code)->all());
        self::assertSame(['US-LA', 'FACTORY'], $children->pluck('routing_warehouse_code')->all());
        self::assertSame(['pending_review', 'pending_review'], $children->pluck('workflow_status')->all());
        self::assertSame([1, 1], $children->pluck('workflow_revision')->all());
        self::assertSame([1, 1], $children->pluck('routing_revision')->all());
        self::assertSame(['USPS', null], $children->map(fn ($child) => $child->shipment?->carrier)->all());
        self::assertSame(['automatic', null], $children->map(fn ($child) => $child->shipment?->carrier_selection_source)->all());
        self::assertNull($children[1]->shipment?->service);
        self::assertNull(collect($allocation->plan_snapshot['derived_orders'])->last()['carrier'] ?? null);
        self::assertSame([$items[0]->sku, $items[1]->sku], $children->map(fn ($child) => $child->items->first()?->sku)->all());
        self::assertSame([$order->erp_order_id.'A', $order->erp_order_id.'B'], collect($allocation->fresh()->plan_snapshot['derived_orders'])->pluck('erp_order_id')->all());

        $this->actingAs($user)->get('/logistics/pending')->assertRedirect('/logistics/wait-stock');
    }

    public function test_verified_mapping_materializes_distinct_final_skus_for_each_split_shipping_warehouse(): void
    {
        [$user, $order] = $this->scenario(2);
        $items = $order->items()->orderBy('id')->get();
        config()->set('warehouse_final_sku.require_verified_mapping', true);
        foreach ([0 => ['US-LA', 'MP-PHYSICAL'], 1 => ['FACTORY', 'CN-PHYSICAL']] as $index => [$code, $sku]) {
            $warehouse = Warehouse::query()->where('code', $code)->firstOrFail();
            ProductWarehouseSku::query()->create([
                'product_id' => $items[$index]->product_id,
                'warehouse_id' => $warehouse->id,
                'sku' => $sku, 'is_active' => true, 'verified_at' => now(),
                'verification_note' => 'Physical warehouse identity verified for split order',
            ]);
        }

        app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $items[0]->id, 'source_code' => 'US-LA'],
            ['order_item_id' => $items[1]->id, 'source_code' => 'FACTORY'],
        ], 'Independent per-line fulfillment SKU verification', $user, true);

        $children = $order->fresh()->originalFulfillmentChildren()
            ->with(['items', 'shipment.warehouse'])->orderBy('fulfillment_suffix')->get();
        self::assertSame(['US-LA', 'FACTORY'], $children->map(fn ($c) => $c->shipment->warehouse->code)->all());
        self::assertSame(['MP-PHYSICAL', 'CN-PHYSICAL'], $children->map(fn ($c) => $c->items->first()->final_sku)->all());
        self::assertSame($items->pluck('sku')->all(), $children->map(fn ($c) => $c->items->first()->source_sku)->all());
    }

    public function test_split_children_inherit_woo_line_item_identity_from_parent_items(): void
    {
        [$user, $order] = $this->scenario(2);
        $items = $order->items()->orderBy('id')->get();
        $items[0]->forceFill(['woocommerce_line_item_id' => 91001])->save();
        $items[1]->forceFill(['woocommerce_line_item_id' => 91002])->save();

        $this->actingAs($user)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual', [
            'assignments' => [
                ['order_item_id' => $items[0]->id, 'source_code' => 'US-LA'],
                ['order_item_id' => $items[1]->id, 'source_code' => 'FACTORY'],
            ],
            'decision_note' => '验证 Woo line item identity 继承',
            'stock_exception_acknowledged' => true,
        ])->assertOk();

        $children = $order->fresh()->fulfillmentChildren()->with('items')->orderBy('fulfillment_suffix')->get();
        self::assertCount(2, $children);
        self::assertSame([91001, 91002], $children->map(fn ($child) => $child->items->first()?->woocommerce_line_item_id)->all());
    }

    public function test_composite_components_keep_woo_identity_across_independent_warehouse_allocation(): void
    {
        [$user, $order] = $this->scenario(2);
        $items = $order->items()->orderBy('id')->get();
        foreach ($items as $index => $item) {
            $item->forceFill(['woocommerce_line_item_id' => 91003, 'woocommerce_component_index' => $index + 1])->save();
        }
        $this->actingAs($user)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual', [
            'assignments' => [
                ['order_item_id' => $items[0]->id, 'source_code' => 'US-LA'],
                ['order_item_id' => $items[1]->id, 'source_code' => 'FACTORY'],
            ],
            'decision_note' => 'Verify separate physical bundle components',
            'stock_exception_acknowledged' => true,
        ])->assertOk();

        $children = $order->fresh()->fulfillmentChildren()->with('items')->orderBy('fulfillment_suffix')->get();
        self::assertCount(2, $children);
        self::assertSame([91003, 91003], $children->map(fn ($child) => $child->items->first()->woocommerce_line_item_id)->all());
        self::assertSame([1, 2], $children->map(fn ($child) => $child->items->first()->woocommerce_component_index)->all());
        self::assertSame($items->pluck('sku')->all(), $children->map(fn ($child) => $child->items->first()->source_sku)->all());
    }

    public function test_manual_multi_source_materializes_a_b_c_from_three_overseas_sources(): void
    {
        [$user, $order] = $this->scenario(3);
        $items = $order->items()->orderBy('id')->get();

        $allocation = app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
            ['order_item_id' => $items[0]->id, 'source_code' => 'US-LA'],
            ['order_item_id' => $items[1]->id, 'source_code' => 'US-NY'],
            ['order_item_id' => $items[2]->id, 'source_code' => 'US-SM'],
        ], 'ABC multi-warehouse fulfillment', $user, true);

        self::assertSame(3, $allocation->plan_snapshot['shipment_count']);
        self::assertTrue((bool) $allocation->plan_snapshot['is_split']);
        self::assertSame(['US-LA', 'US-NY', 'US-SM'], collect($allocation->plan_snapshot['segments'])->pluck('source_code')->all());

        $children = $order->fresh()->originalFulfillmentChildren()->with(['items', 'shipment.warehouse'])->orderBy('fulfillment_suffix')->get();
        self::assertCount(3, $children);
        self::assertSame(['A', 'B', 'C'], $children->pluck('fulfillment_suffix')->all());
        self::assertSame([
            $order->erp_order_id.'A',
            $order->erp_order_id.'B',
            $order->erp_order_id.'C',
        ], $children->pluck('erp_order_id')->all());
        self::assertSame(['US-LA', 'US-NY', 'US-SM'], $children->map(fn ($child) => $child->shipment?->warehouse?->code)->all());
        self::assertSame(['pending_review', 'pending_review', 'pending_review'], $children->pluck('workflow_status')->all());
        self::assertSame(['USPS', 'USPS', 'USPS'], $children->map(fn ($child) => $child->shipment?->carrier)->all());
        self::assertSame(['A', 'B', 'C'], collect($allocation->fresh()->plan_snapshot['derived_orders'])->pluck('suffix')->all());
    }

    public function test_split_source_shows_allocated_and_only_overseas_child_requires_warehouse_review(): void
    {
        [$user, $root] = $this->scenario(2);
        $items = $root->items()->orderBy('id')->get();

        $this->actingAs($user)->postJson('/logistics/orders/'.$root->id.'/fulfillment-allocation/manual', [
            'assignments' => [
                ['order_item_id' => $items[0]->id, 'source_code' => 'US-SM'],
                ['order_item_id' => $items[1]->id, 'source_code' => 'FACTORY'],
            ],
            'stock_exception_acknowledged' => true,
        ])->assertOk();

        $freshRoot = $root->fresh(['fulfillmentAllocation']);
        self::assertSame('pending_shipment', $freshRoot->order_status->value);
        self::assertSame('allocated', app(OrderWorkflowStatusProjection::class)->for($freshRoot)['code']);
        self::assertFalse(app(LogisticsStatusSummary::class)->pendingAllocationQuery()->whereKey($root->id)->exists());
        self::assertNotContains($root->id, app(OrderService::class)->list(['view' => 'pending'])
            ->getCollection()->pluck('id')->all());

        $children = $root->originalFulfillmentChildren()->with('shipment.warehouse')->orderBy('fulfillment_suffix')->get();
        self::assertSame(['US-SM', 'FACTORY'], $children->map(fn ($child) => $child->shipment->warehouse->code)->all());
        self::assertSame(['pending', 'pending'], $children->map(fn ($child) => $child->shipment->shipment_status)->all());

        foreach ($children as $child) {
            $attributes = [
                'warehouse_id' => (int) $child->shipment->warehouse_id,
                'carrier' => $child->shipment->carrier,
                'service' => $child->shipment->service,
                'tracking_number' => 'UAT-SPLIT-'.$child->fulfillment_suffix,
                'shipped_at' => now()->toIso8601String(),
            ];
            if ($child->shipment->warehouse->code === 'FACTORY') {
                app(ShipmentService::class)->markShipped($child, $attributes, $user);
                self::assertSame('shipped', $child->fresh()->order_status->value);
                self::assertSame('shipped', $child->fresh()->shipment->shipment_status);
                self::assertSame('UAT-SPLIT-'.$child->fulfillment_suffix, $child->fresh()->shipment->tracking_number);
                self::assertFalse($child->fresh()->operationalMarkers()->where('marker', 'domestic_reviewed')->exists());

                continue;
            }
            try {
                app(ShipmentService::class)->markShipped($child, $attributes, $user);
                self::fail('An overseas split segment bypassed warehouse review.');
            } catch (HttpException $exception) {
                self::assertSame(409, $exception->getStatusCode());
                self::assertMatchesRegularExpression('/审核|商务确认/u', $exception->getMessage());
            }
            self::assertSame('pending_shipment', $child->fresh()->order_status->value);
            self::assertSame('pending', $child->fresh()->shipment->shipment_status);
            self::assertNull($child->fresh()->shipment->shipped_at);
        }
        $this->assertDatabaseHas('audit_records', ['action' => 'shipment.marked_shipped']);
    }

    public function test_manual_v1_requires_every_order_item_and_forbids_duplicate_item_split(): void
    {
        [$user, $order] = $this->scenario(2);
        $items = $order->items()->orderBy('id')->get();

        $service = app(FulfillmentAllocationSubmissionService::class);
        try {
            $service->submitManual($order, [
                ['order_item_id' => $items[0]->id, 'source_code' => 'FACTORY'],
                ['order_item_id' => $items[0]->id, 'source_code' => 'US-LA'],
            ], null, $user);
            self::fail('Expected duplicate order item allocation to be rejected.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
            self::assertSame('同一个订单商品不能拆数量到多个仓库', $exception->getMessage());
        }

        try {
            $service->submitManual($order, [
                ['order_item_id' => $items[0]->id, 'source_code' => 'FACTORY'],
            ], null, $user);
            self::fail('Expected incomplete order item allocation to be rejected.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
            self::assertSame('必须为订单中的每个 SKU 完成分仓', $exception->getMessage());
        }
    }

    public function test_manual_sku_preflight_allows_unverified_moreplus_sku_without_mutating_order(): void
    {
        [$user, $order] = $this->scenario(1);
        $item = $order->items()->firstOrFail();
        config()->set('shipout.production_read_enabled', true);
        config()->set('shipout.production_warehouse_id', '1265864414750314497');
        $this->mock(MorePlusPhysicalStockReader::class)->shouldReceive('snapshot')->once()->andReturn([
            'warehouse_id' => '1265864414750314497',
            'stock_rows' => [],
        ]);

        $this->actingAs($user)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/preflight', [
            'assignments' => [['order_item_id' => $item->id, 'source_code' => 'US-LA']],
        ])->assertOk()->assertJsonPath('can_submit', true)
            ->assertJsonCount(0, 'issues');
        $this->assertDatabaseMissing('fulfillment_allocations', ['order_id' => $order->id]);
        self::assertNull($order->fresh()->shipment);
    }

    public function test_preflight_and_status_readback_do_not_submit_and_report_matching_saved_assignments(): void
    {
        [$user, $order] = $this->scenario(1);
        $item = $order->items()->firstOrFail();
        $url = '/logistics/orders/'.$order->id.'/fulfillment-allocation';
        $this->actingAs($user)->getJson($url.'/status')
            ->assertOk()->assertJsonPath('status', 'none');
        $this->actingAs($user)->postJson($url.'/preflight', [
            'assignments' => [['order_item_id' => $item->id, 'source_code' => 'FACTORY']],
        ])->assertOk()->assertJsonPath('can_submit', true)->assertJsonCount(0, 'issues');
        $this->assertDatabaseMissing('fulfillment_allocations', ['order_id' => $order->id]);

        $this->actingAs($user)->postJson($url.'/manual', [
            'assignments' => [['order_item_id' => $item->id, 'source_code' => 'FACTORY']],
            'stock_exception_acknowledged' => true,
        ])->assertOk();
        $this->actingAs($user)->getJson($url.'/status')->assertOk()
            ->assertJsonPath('status', 'submitted')
            ->assertJsonPath('decision_source', 'manual')
            ->assertJsonPath('assignments.0.order_item_id', $item->id)
            ->assertJsonPath('assignments.0.source_code', 'FACTORY');
    }

    public function test_read_only_allocation_endpoints_require_operator_access(): void
    {
        [, $order] = $this->scenario(1);
        $viewer = $this->userWith(['logistics.view']);
        $item = $order->items()->firstOrFail();
        $url = '/logistics/orders/'.$order->id.'/fulfillment-allocation';
        $this->actingAs($viewer)->postJson($url.'/preflight', [
            'assignments' => [['order_item_id' => $item->id, 'source_code' => 'FACTORY']],
        ])->assertForbidden();
        $this->actingAs($viewer)->getJson($url.'/status')->assertForbidden();
    }

    public function test_view_only_user_cannot_submit_allocation(): void
    {
        [, $order] = $this->scenario(1);
        $viewer = $this->userWith(['logistics.view']);
        $item = $order->items()->firstOrFail();

        $this->actingAs($viewer)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual', [
            'assignments' => [['order_item_id' => $item->id, 'source_code' => 'FACTORY']],
        ])->assertForbidden();
    }

    /** @return array{User,Order} */
    public function test_parent_reset_archives_original_children_and_can_materialize_fresh_generation(): void
    {
        [$actor, $parent] = $this->scenario(2);
        $parent->forceFill(['erp_order_id' => 'C99001-007'])->save();
        $assignments = [
            ['order_item_id' => $parent->items[0]->id, 'source_code' => 'US-LA'],
            ['order_item_id' => $parent->items[1]->id, 'source_code' => 'FACTORY'],
        ];
        $submit = '/logistics/orders/'.$parent->id.'/fulfillment-allocation/manual';
        $reset = '/logistics/orders/'.$parent->id.'/fulfillment-allocation/reset';
        $this->actingAs($actor)->postJson($submit, [
            'assignments' => $assignments, 'stock_exception_acknowledged' => true,
        ])->assertOk();
        $children = $parent->originalFulfillmentChildren()->orderBy('fulfillment_suffix')->get();
        $this->assertSame(['A', 'B'], $children->pluck('fulfillment_suffix')->all());
        $oldShipments = $children->map(fn ($c) => $c->shipment()->firstOrFail()->getAttributes())->all();
        $parent->refresh();
        $oldRevision = (int) $parent->workflow_revision;
        $token = ParentFulfillmentReallocationService::token($parent, $parent->fulfillmentAllocation);
        $this->actingAs($actor)->get('/logistics/wait-stock')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 0));
        $this->get('/logistics/wait-stock?allocation_view=processed')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.id', $parent->id)->where('orders.data.0.read_only_parent', true)
            ->where('orders.data.0.reallocation_token', $token)->where('pendingTotal', 0));
        $this->get('/logistics/wait-stock?allocation_view=all')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.id', $parent->id)->where('orders.data.0.read_only_parent', true));
        $viewer = $this->userWith(['logistics.view']);
        $this->actingAs($viewer)->postJson($reset, ['confirmed' => true, 'token' => $token])->assertForbidden();
        $this->actingAs($actor)->postJson($reset, ['token' => $token])->assertUnprocessable();
        $this->actingAs($actor)->postJson($reset, ['confirmed' => true, 'token' => str_repeat('0', 64)])->assertConflict();
        $this->assertCount(2, $parent->originalFulfillmentChildren()->get());
        $factory = $children->last();
        $inventory = WarehouseInventory::query()->create([
            'warehouse_id' => $factory->shipment->warehouse_id, 'product_id' => $factory->items()->firstOrFail()->product_id,
            'quantity_on_hand' => 10, 'quantity_reserved' => 1,
        ]);
        $reservationId = DB::table('inventory_reservations')->insertGetId([
            'reservation_key' => 'synthetic-reallocation-reservation', 'payload_hash' => str_repeat('a', 64),
            'order_id' => $factory->id, 'warehouse_id' => $inventory->warehouse_id,
            'status' => 'reserved', 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inventory_reservation_items')->insert([
            'inventory_reservation_id' => $reservationId, 'warehouse_inventory_id' => $inventory->id,
            'product_id' => $inventory->product_id, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($actor)->postJson($reset, ['confirmed' => true, 'token' => $token])
            ->assertOk()->assertJsonPath('archived_count', 2);
        $parent->refresh();
        $this->assertSame('pending_allocation', $parent->workflow_status);
        $this->assertDatabaseHas('inventory_reservations', ['id' => $reservationId, 'status' => 'released']);
        $this->assertSame(0, (int) $inventory->fresh()->quantity_reserved);
        $this->assertSame(10, (int) $inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('audit_records', ['action' => 'inventory.reservation.released', 'entity_id' => (string) $reservationId]);
        $this->assertSame('UNASSIGNED', $parent->routing_warehouse_code);
        $this->assertSame('rejected', $parent->fulfillmentAllocation->status);
        $this->assertNull($parent->fulfillmentAllocation->plan_snapshot);
        $this->assertCount(0, $parent->originalFulfillmentChildren()->get());
        $this->assertCount(2, $parent->fulfillmentChildren()->get());
        $this->actingAs($actor)->get('/logistics/wait-stock')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.id', $parent->id)->where('orders.data.0.reallocation_generation', 2)
            ->where('orders.data.0.reallocation_token', null));
        foreach ($children as $index => $old) {
            $old->refresh();
            $this->assertSame(Order::SUPERSEDED_FULFILLMENT_ROLE, $old->fulfillment_role);
            $this->assertNotNull($old->operational_archived_at);
            $this->assertSame($actor->id, $old->operational_archived_by);
            $this->assertSame($oldShipments[$index], $old->shipment()->firstOrFail()->getAttributes());
            $this->assertFalse(Order::query()->eligibleForOperations()->whereKey($old->id)->exists());
        }
        $this->assertDatabaseHas('audit_records', ['action' => 'fulfillment.parent_reallocation_reset', 'entity_id' => (string) $parent->id, 'actor_id' => $actor->id]);
        $administrator = $this->userWith(['orders.view', 'system.permissions.manage']);
        $this->actingAs($administrator)->post('/orders/archive/'.$children->first()->id.'/restore')->assertConflict();
        $this->actingAs($actor)->postJson($reset, ['confirmed' => true, 'token' => $token])->assertConflict();
        $this->actingAs($actor)->postJson($submit, [
            'assignments' => $assignments, 'stock_exception_acknowledged' => true,
            'expected_workflow_revision' => $oldRevision,
        ])->assertConflict();
        $this->actingAs($actor)->postJson($submit, [
            'assignments' => $assignments, 'stock_exception_acknowledged' => true,
            'expected_workflow_revision' => $parent->workflow_revision,
        ])->assertOk();
        $this->assertSame(['A-2', 'B-2'], $parent->originalFulfillmentChildren()->orderBy('fulfillment_suffix')->pluck('fulfillment_suffix')->all());
        $this->assertCount(4, $parent->fulfillmentChildren()->get());
        $this->assertSame(['C99001-007A-2', 'C99001-007B-2'], $parent->originalFulfillmentChildren()->orderBy('fulfillment_suffix')->pluck('erp_order_id')->all());

        // A further reset must not touch the already archived generation.
        $parent->refresh();
        $token2 = ParentFulfillmentReallocationService::token($parent, $parent->fulfillmentAllocation);
        $archivedBefore = $parent->fulfillmentChildren()->where('fulfillment_role', Order::SUPERSEDED_FULFILLMENT_ROLE)->orderBy('id')->get()->map->getAttributes()->all();
        $this->actingAs($actor)->postJson($reset, ['confirmed' => true, 'token' => $token2])
            ->assertOk()->assertJsonPath('archived_count', 2);
        $parent->refresh();
        $this->assertCount(0, $parent->originalFulfillmentChildren()->get());
        foreach ($archivedBefore as $old) {
            $this->assertSame($old, Order::query()->findOrFail($old['id'])->getAttributes());
        }
        $this->actingAs($actor)->postJson($submit, [
            'assignments' => $assignments, 'stock_exception_acknowledged' => true,
            'expected_workflow_revision' => $parent->workflow_revision,
        ])->assertOk();
        $this->assertSame(['A-3', 'B-3'], $parent->originalFulfillmentChildren()->orderBy('fulfillment_suffix')->pluck('fulfillment_suffix')->all());
        $this->assertCount(6, $parent->fulfillmentChildren()->get());

        // A later single-warehouse allocation can use the root identity safely.
        $parent->refresh();
        $token3 = ParentFulfillmentReallocationService::token($parent, $parent->fulfillmentAllocation);
        $this->actingAs($actor)->postJson($reset, ['confirmed' => true, 'token' => $token3])->assertOk();
        $parent->refresh();
        $this->actingAs($actor)->postJson($submit, [
            'assignments' => array_map(fn ($row) => [...$row, 'source_code' => 'FACTORY'], $assignments),
            'stock_exception_acknowledged' => true,
            'expected_workflow_revision' => $parent->workflow_revision,
        ])->assertOk();
        $this->assertSame('FACTORY', $parent->fresh()->shipment->warehouse->code);
        $this->assertCount(0, $parent->originalFulfillmentChildren()->get());
        $this->assertCount(6, $parent->fulfillmentChildren()->get());
    }

    public function test_order_detail_revoke_allocation_returns_pending_and_requires_current_revision(): void
    {
        [, $root] = $this->scenario(1);
        $actor = $this->userWith(['orders.view', 'logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['orders.view', 'logistics.view']);
        $url = '/customers/orders/'.$root->id;
        $base = '/logistics/orders/'.$root->id.'/fulfillment-allocation';
        $assignments = [['order_item_id' => $root->items[0]->id, 'source_code' => 'FACTORY']];
        $this->actingAs($actor)->postJson($base.'/manual', ['assignments' => $assignments, 'stock_exception_acknowledged' => true])->assertOk();
        $root->refresh();
        $token = ParentFulfillmentReallocationService::token($root, $root->fulfillmentAllocation);
        $revision = $root->workflow_revision;
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('allocationUi.reallocation_token', $token)->where('allocationUi.status', 'submitted'));
        $this->get('/logistics/wait-stock?allocation_view=processed')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.id', $root->id)->where('orders.data.0.reallocation_token', $token)
            ->where('orders.data.0.assigned_history', true)->where('processedTotal', 1)->where('pendingTotal', 0)->where('allTotal', 1));
        $this->actingAs($viewer)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('allocationUi.reallocation_token', null));
        $this->postJson($base.'/reset', ['confirmed' => true, 'token' => $token])->assertForbidden();
        $this->actingAs($actor)->postJson($base.'/reset', ['confirmed' => true, 'token' => $token])->assertOk()->assertJsonPath('archived_count', 0);
        $this->assertNull($root->fresh()->shipment->warehouse_id);
        $this->assertSame('pending_allocation', $root->fresh()->workflow_status);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('allocationUi.reallocation_token', null)->where('allocationUi.status', 'pending')->where('allocationUi.can_operate', true));
        $this->postJson($base.'/reset', ['confirmed' => true, 'token' => $token])->assertConflict();
        $this->postJson($base.'/manual', ['assignments' => $assignments, 'expected_workflow_revision' => $revision])->assertConflict();
        $this->postJson($base.'/manual', ['assignments' => $assignments])->assertConflict();
        $this->postJson($base.'/manual', ['assignments' => $assignments, 'expected_workflow_revision' => $root->fresh()->workflow_revision])->assertOk();
        $this->assertSame('FACTORY', $root->fresh()->shipment->warehouse->code);
        $this->assertSame(0, $root->fulfillmentChildren()->count());
    }

    public function test_confirmed_root_transfer_preserves_original_order_and_shipment(): void
    {
        [$actor, $root] = $this->scenario(1);
        $factory = Warehouse::where('code', 'FACTORY')->firstOrFail();
        $ny = Warehouse::where('code', 'US-NY')->firstOrFail();
        $root->shipment()->create(['warehouse_id' => $factory->id, 'shipment_status' => 'pending']);
        $root->forceFill(['routing_warehouse_code' => 'FACTORY', 'workflow_status' => 'sending'])->save();
        $root->refresh();
        $shipmentId = $root->shipment->id;
        $number = $root->erp_order_id;
        $url = '/logistics/orders/'.$root->id.'/transfer-unsubmitted-fulfillment';
        $payload = ['warehouse_id' => $ny->id, 'expected_workflow_revision' => $root->workflow_revision,
            'expected_routing_revision' => $root->routing_revision, 'confirmed' => true, 'note' => '核实原仓未建单'];
        $token = $this->actingAs($actor)->postJson($url, $payload)->assertConflict()
            ->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
        $this->assertSame($factory->id, $root->fresh()->shipment->warehouse_id);
        $this->postJson($url, $payload + ['risk_confirmation' => $token])->assertOk()->assertJsonPath('status', 'reallocated');
        $this->assertSame($ny->id, $root->fresh()->shipment->warehouse_id);
        $this->assertSame($shipmentId, $root->fresh()->shipment->id);
        $this->assertSame($number, $root->fresh()->erp_order_id);
        $this->assertSame(0, $root->fulfillmentChildren()->count());
        $this->assertSame('US-NY', $root->fresh()->fulfillmentAllocation->plan_snapshot['segments'][0]['source_code']);
        $this->assertFalse(ParentFulfillmentReallocationService::requiresFreshIdentity($root));
    }

    public function test_confirmed_root_transfer_cost_review_preserves_source_until_approved_or_rejected(): void
    {
        [$actor, $root] = $this->scenario(1);
        $root->forceFill(['source_type' => 'woocommerce'])->save();
        $root->financials()->create(['currency' => 'USD', 'provider_order_total' => '20.00', 'paid_at' => now(), 'provider_order_status' => 'processing']);
        $factory = Warehouse::where('code', 'FACTORY')->firstOrFail();
        $ny = Warehouse::where('code', 'US-NY')->firstOrFail();
        $base = '/logistics/orders/'.$root->id.'/fulfillment-allocation';
        $this->actingAs($actor)->postJson($base.'/manual', ['assignments' => [
            ['order_item_id' => $root->items[0]->id, 'source_code' => 'FACTORY'],
        ]])->assertOk();
        $root->refresh();
        $priorPlan = $root->fulfillmentAllocation->plan_snapshot;
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        config(['allocation_cost_review.integration_ready' => true]);
        app(FxReferenceSettingsService::class)->save(['USD' => 7], ['USD' => false], null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertOk();
        $url = '/logistics/orders/'.$root->id.'/transfer-unsubmitted-fulfillment';
        $body = ['warehouse_id' => $ny->id, 'expected_workflow_revision' => $root->workflow_revision,
            'expected_routing_revision' => $root->routing_revision, 'confirmed' => true, 'note' => '原仓未建单'];
        foreach (['reject', 'approve'] as $decision) {
            $token = $this->actingAs($actor)->postJson($url, $body)->assertConflict()
                ->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
            $this->postJson($url, $body + ['risk_confirmation' => $token])->assertOk()->assertJsonPath('status', 'cost_review_pending');
            $this->assertSame($factory->id, $root->fresh()->shipment->warehouse_id);
            $fingerprint = $root->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['fingerprint'];
            $this->actingAs($admin)->postJson('/logistics/allocation-cost-review/'.$root->id.'/decide', [
                'decision' => $decision, 'note' => '实际费用审核', 'fingerprint' => $fingerprint,
            ])->assertOk();
            if ($decision === 'reject') {
                $this->assertSame($factory->id, $root->fresh()->shipment->warehouse_id);
                $this->assertEquals($priorPlan, $root->fresh()->fulfillmentAllocation->plan_snapshot);
            }
        }
        $this->assertSame($ny->id, $root->fresh()->shipment->warehouse_id);
        $this->assertSame(0, $root->fulfillmentChildren()->count());
        $this->assertFalse(ParentFulfillmentReallocationService::requiresFreshIdentity($root));
    }

    public function test_legacy_single_warehouse_without_allocation_row_can_be_reset(): void
    {
        [, $root] = $this->scenario(1);
        $actor = $this->userWith(['orders.view', 'logistics.view', 'logistics.operate']);
        $factory = Warehouse::where('code', 'FACTORY')->firstOrFail();
        $root->shipment()->create(['warehouse_id' => $factory->id, 'shipment_status' => 'pending',
            'carrier' => '4PX', 'service' => '普通', 'logistics_note' => 'old allocation']);
        $root->refresh();
        $token = ParentFulfillmentReallocationService::token($root, null);
        $this->actingAs($actor)->get('/logistics/wait-stock?allocation_view=processed')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.id', $root->id)->where('orders.data.0.reallocation_token', $token)
            ->where('orders.data.0.assigned_history', true)->where('processedTotal', 1)->where('pendingTotal', 0));
        $this->get('/customers/orders/'.$root->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('allocationUi.reallocation_token', $token));
        $base = '/logistics/orders/'.$root->id.'/fulfillment-allocation';
        $root->shipment()->update(['tracking_number' => 'SYNTHETIC-TRACK']);
        $this->postJson($base.'/reset', ['confirmed' => true, 'token' => $token])->assertOk()->assertJsonPath('archived_count', 0);
        $this->assertDatabaseHas('shipment_attempts', ['order_id' => $root->id, 'tracking_number' => 'SYNTHETIC-TRACK']);
        $this->assertTrue(ParentFulfillmentReallocationService::requiresFreshIdentity($root));
        $this->assertNull($root->fresh()->shipment->warehouse_id);
        $this->assertNull($root->fresh()->shipment->carrier);
        $this->assertNull($root->fresh()->shipment->logistics_note);
        $this->assertSame('pending_allocation', $root->fresh()->workflow_status);
        $this->get('/logistics/wait-stock')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.id', $root->id)->where('orders.data.0.reallocation_token', null)
            ->where('pendingTotal', 1)->where('processedTotal', 0)->where('allTotal', 1));
    }

    public function test_dispatch_fence_rejects_old_single_warehouse_snapshot_after_reset_and_reassignment(): void
    {
        [$actor, $root] = $this->scenario(1);
        $base = '/logistics/orders/'.$root->id.'/fulfillment-allocation';
        $assignments = [['order_item_id' => $root->items[0]->id, 'source_code' => 'FACTORY']];
        $this->actingAs($actor)->postJson($base.'/manual', ['assignments' => $assignments, 'stock_exception_acknowledged' => true])->assertOk();
        $root->refresh();
        $oldRevision = AllocationDispatchFence::revision($root);
        $oldWarehouse = (int) $root->shipment->warehouse_id;
        DB::transaction(fn () => AllocationDispatchFence::lock($root->id, $oldRevision, $oldWarehouse));
        $token = ParentFulfillmentReallocationService::token($root, $root->fulfillmentAllocation);
        $this->postJson($base.'/reset', ['confirmed' => true, 'token' => $token])->assertOk();
        $this->postJson($base.'/manual', ['assignments' => $assignments,
            'expected_workflow_revision' => $root->fresh()->workflow_revision, 'stock_exception_acknowledged' => true])->assertOk();
        try {
            DB::transaction(fn () => AllocationDispatchFence::lock($root->id, $oldRevision, $oldWarehouse));
            $this->fail('Stale claim survived reset/reassign to same warehouse');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $fresh = $root->fresh();
        DB::transaction(fn () => AllocationDispatchFence::lock($fresh->id,
            AllocationDispatchFence::revision($fresh), $oldWarehouse));
        $this->assertDatabaseMissing('shipout_dispatch_attempts', ['order_id' => $root->id]);
    }

    public function test_revoke_retires_queued_provider_batch_and_archives_children(): void
    {
        [$actor, $root] = $this->scenario(2);
        $base = '/logistics/orders/'.$root->id.'/fulfillment-allocation';
        $this->actingAs($actor)->postJson($base.'/manual', ['assignments' => [
            ['order_item_id' => $root->items[0]->id, 'source_code' => 'US-LA'],
            ['order_item_id' => $root->items[1]->id, 'source_code' => 'FACTORY'],
        ], 'stock_exception_acknowledged' => true])->assertOk();
        $root->refresh();
        $child = $root->originalFulfillmentChildren()->firstOrFail();
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => (string) Str::uuid(), 'order_id' => $child->id,
            'order_no' => $child->erp_order_id, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $token = ParentFulfillmentReallocationService::token($root, $root->fulfillmentAllocation);
        $this->postJson($base.'/reset', ['confirmed' => true, 'token' => $token])->assertOk();
        $this->assertCount(0, $root->originalFulfillmentChildren()->get());
        $this->assertSame('rejected', $root->fresh()->fulfillmentAllocation->status);
        $this->assertNotNull($child->fresh()->operational_archived_at);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $child->id, 'status' => 'skipped', 'result_code' => 'ALLOCATION_WITHDRAWN']);
        $this->assertTrue(app(LogisticsStatusSummary::class)->pendingAllocationQuery()->whereKey($root->id)->exists());
    }

    public function test_revoke_preserves_cancelled_provider_and_tracking_evidence_and_creates_fresh_generation(): void
    {
        [$actor, $parent] = $this->scenario(2);
        $base = '/logistics/orders/'.$parent->id.'/fulfillment-allocation';
        $assignments = [
            ['order_item_id' => $parent->items[0]->id, 'source_code' => 'US-LA'],
            ['order_item_id' => $parent->items[1]->id, 'source_code' => 'FACTORY'],
        ];
        $this->actingAs($actor)->postJson($base.'/manual', ['assignments' => $assignments, 'stock_exception_acknowledged' => true])->assertOk();
        $children = $parent->originalFulfillmentChildren()->orderBy('fulfillment_suffix')->get();
        $child = $children->first();
        $attemptId = DB::table('shipout_dispatch_attempts')->insertGetId([
            'order_id' => $child->id, 'order_no' => $child->erp_order_id,
            'provider_warehouse_id' => 'synthetic', 'payload_hash' => str_repeat('0', 64),
            'status' => 'acknowledged', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => (string) Str::uuid(), 'order_id' => $child->id,
            'order_no' => $child->erp_order_id, 'status' => 'provider_cancelled', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $children->last()->shipment()->update(['tracking_number' => 'HISTORICAL-TRACKING']);
        $parent->refresh();
        $token = ParentFulfillmentReallocationService::token($parent, $parent->fulfillmentAllocation);
        $this->postJson($base.'/reset', ['confirmed' => true, 'token' => $token])->assertOk()->assertJsonPath('archived_count', 2);
        $this->assertCount(0, $parent->originalFulfillmentChildren()->get());
        $this->assertDatabaseHas('shipout_dispatch_attempts', ['id' => $attemptId, 'status' => 'acknowledged']);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $child->id, 'status' => 'provider_cancelled']);
        $this->assertSame('HISTORICAL-TRACKING', $children->last()->fresh()->shipment->tracking_number);
        $this->postJson($base.'/manual', ['assignments' => $assignments, 'stock_exception_acknowledged' => true,
            'expected_workflow_revision' => $parent->fresh()->workflow_revision])->assertOk();
        $this->assertSame(['A-2', 'B-2'], $parent->originalFulfillmentChildren()->orderBy('fulfillment_suffix')->pluck('fulfillment_suffix')->all());
        $this->assertCount(4, $parent->fulfillmentChildren()->get());
    }

    public function test_revoke_single_order_with_provider_history_never_reuses_old_dispatch_identity(): void
    {
        [$actor, $root] = $this->scenario(1);
        $base = '/logistics/orders/'.$root->id.'/fulfillment-allocation';
        $assignments = [['order_item_id' => $root->items[0]->id, 'source_code' => 'FACTORY']];
        $this->actingAs($actor)->postJson($base.'/manual', ['assignments' => $assignments, 'stock_exception_acknowledged' => true])->assertOk();
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => (string) Str::uuid(), 'order_id' => $root->id,
            'order_no' => $root->erp_order_id, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $root->refresh();
        $token = ParentFulfillmentReallocationService::token($root, $root->fulfillmentAllocation);
        $this->postJson($base.'/reset', ['confirmed' => true, 'token' => $token])->assertOk();
        $this->assertTrue(ParentFulfillmentReallocationService::requiresFreshIdentity($root));
        $this->postJson($base.'/manual', ['assignments' => $assignments, 'stock_exception_acknowledged' => true,
            'expected_workflow_revision' => $root->fresh()->workflow_revision])->assertOk();
        $this->assertNull($root->fresh()->shipment->warehouse_id);
        $child = $root->originalFulfillmentChildren()->sole();
        $this->assertNotSame($root->id, $child->id);
        $this->assertSame('FACTORY', $child->shipment->warehouse->code);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $root->id, 'status' => 'skipped']);
    }

    public function test_revoke_completed_root_restores_allocation_without_erasing_physical_shipment(): void
    {
        [$actor, $root] = $this->scenario(1);
        $base = '/logistics/orders/'.$root->id.'/fulfillment-allocation';
        $assignments = [['order_item_id' => $root->items[0]->id, 'source_code' => 'FACTORY']];
        $this->actingAs($actor)->postJson($base.'/manual', ['assignments' => $assignments, 'stock_exception_acknowledged' => true])->assertOk();
        $root->shipment()->update(['tracking_number' => 'SYNTHETIC-SHIPPED', 'shipment_status' => 'shipped', 'shipped_at' => now()]);
        $root->forceFill(['order_status' => 'completed'])->save();
        $root->refresh();
        $this->assertTrue(ParentFulfillmentReallocationService::hasAllocation($root, $root->fulfillmentAllocation, false));
        $token = ParentFulfillmentReallocationService::token($root, $root->fulfillmentAllocation);
        $this->postJson($base.'/reset', ['confirmed' => true, 'token' => $token])->assertOk();
        $this->assertSame('pending_shipment', $root->fresh()->order_status->value);
        $this->assertSame('pending_allocation', $root->fresh()->workflow_status);
        $this->assertDatabaseHas('shipment_attempts', ['order_id' => $root->id, 'tracking_number' => 'SYNTHETIC-SHIPPED', 'shipment_status' => 'shipped']);
        $this->assertTrue(app(LogisticsStatusSummary::class)->pendingAllocationQuery()->whereKey($root->id)->exists());
        $this->assertTrue(ParentFulfillmentReallocationService::requiresFreshIdentity($root));
    }

    public function test_cost_scope_exclusion_preserves_staff_hold_on_transfer(): void
    {
        [$operator, $order] = $this->scenario(1);
        $base = '/logistics/orders/'.$order->id;
        config(['allocation_cost_review.integration_ready' => true]);
        \Illuminate\Support\Facades\DB::table('allocation_cost_review_settings')->where('id', 1)->update(['enabled' => true]);
        $this->actingAs($operator)->postJson($base.'/fulfillment-allocation/manual', [
            'assignments' => [['order_item_id' => $order->items[0]->id, 'source_code' => 'FACTORY']],
        ])->assertOk()->assertJsonPath('status', 'submitted');
        $order->refresh()->forceFill(['workflow_status' => 'exception'])->save();
        $this->postJson($base.'/transfer-unsubmitted-fulfillment', [
            'warehouse_id' => Warehouse::where('code', 'US-NY')->firstOrFail()->id,
            'expected_workflow_revision' => $order->workflow_revision, 'expected_routing_revision' => $order->routing_revision,
            'confirmed' => true, 'note' => 'Synthetic transfer',
        ])->assertConflict();
        $this->assertSame('exception', $order->fresh()->workflow_status);
        $this->assertSame('FACTORY', $order->fresh()->shipment->warehouse->code);
    }

    public function test_cost_scope_cannot_bypass_unpaid_woo_or_release_existing_manual_order_review(): void
    {
        config(['allocation_cost_review.integration_ready' => true]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', [
            'enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0,
        ])->assertOk();
        [$operator, $order] = $this->scenario(1);
        $url = '/logistics/orders/'.$order->id.'/fulfillment-allocation/manual';
        $body = ['assignments' => [['order_item_id' => $order->items[0]->id, 'source_code' => 'FACTORY']]];
        $order->forceFill(['source_type' => 'woocommerce'])->save();
        $this->actingAs($operator)->postJson($url, $body)->assertConflict();
        $this->assertDatabaseMissing('fulfillment_allocations', ['order_id' => $order->id]);
        $order->forceFill(['source_type' => 'manual', 'workflow_status' => 'exception'])->save();
        $this->postJson($url, $body)->assertConflict();
        $this->assertDatabaseMissing('fulfillment_allocations', ['order_id' => $order->id]);
        $order->forceFill(['workflow_status' => 'pending_allocation'])->save();
        $prior = $order->fulfillmentAllocation()->create(['status' => 'cost_review_pending', 'decision_source' => 'manual',
            'selected_plan_key' => 'legacy', 'plan_snapshot' => ['cost_review' => ['state' => 'pending', 'fingerprint' => 'original']]]);
        $this->postJson($url, $body)->assertConflict();
        $this->assertSame('cost_review_pending', $prior->fresh()->status);
        $this->assertSame($prior->plan_snapshot, $prior->fresh()->plan_snapshot);
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);
    }

    public function test_cost_review_configuration_is_admin_only_and_fenced_before_release(): void
    {
        [$operator] = $this->scenario(1);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        $url = '/logistics/allocation-cost-review/settings';
        $this->actingAs($operator)->patchJson($url, ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertForbidden();
        $this->get('/logistics/allocation-cost-review')->assertForbidden();
        $this->actingAs($admin)->patchJson($url, ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertStatus(409);
        $this->patchJson($url, ['enabled' => false, 'threshold_usd' => 25.5, 'expected_revision' => 0])->assertOk()->assertJsonPath('threshold_usd', 25.5)->assertJsonPath('revision', 1);
        $this->patchJson($url, ['enabled' => false, 'threshold_usd' => 21, 'expected_revision' => 0])->assertStatus(409);
        $this->assertDatabaseHas('allocation_cost_review_settings', ['id' => 1, 'enabled' => false, 'threshold_usd' => 25.5, 'revision' => 1]);
        $this->assertDatabaseHas('audit_records', ['action' => 'allocation.cost_review_settings_updated']);
    }

    public function test_cost_review_split_is_held_until_admin_approval_then_materialized_once(): void
    {
        [$operator,$order] = $this->scenario(2);
        $order->forceFill(['source_type' => 'website', 'order_kind' => 'customer', 'workflow_status' => 'pending_allocation'])->save();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        config(['allocation_cost_review.integration_ready' => true]);
        app(FxReferenceSettingsService::class)->save(['USD' => 7], ['USD' => false], null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertOk();
        $assignments = [['order_item_id' => $order->items[0]->id, 'source_code' => 'US-LA'], ['order_item_id' => $order->items[1]->id, 'source_code' => 'FACTORY']];
        $base = '/logistics/orders/'.$order->id.'/fulfillment-allocation';
        $this->actingAs($operator)->postJson($base.'/manual', ['assignments' => $assignments])->assertOk()->assertJsonPath('status', 'cost_review_pending');
        $review = $order->fresh()->fulfillmentAllocation->plan_snapshot['cost_review'];
        $this->assertContains('multiple_warehouses', $review['reasons']);
        $this->assertSame(0, $order->originalFulfillmentChildren()->count());
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);
        $this->assertFalse(app(LogisticsStatusSummary::class)->pendingAllocationQuery()->whereKey($order->id)->exists());
        $this->postJson($base.'/manual', ['assignments' => $assignments])->assertStatus(409);
        $url = '/logistics/allocation-cost-review/'.$order->id.'/decide';
        $payload = ['decision' => 'approve', 'fingerprint' => $review['fingerprint']];
        $this->postJson($url, $payload)->assertForbidden();
        $alt = '/logistics/allocation-cost-review/'.$order->id.'/alternatives?fingerprint='.$review['fingerprint'];
        $this->getJson($alt)->assertForbidden();
        $context = '/logistics/allocation-cost-review/'.$order->id.'/context?fingerprint='.$review['fingerprint'];
        $this->getJson($context)->assertForbidden();
        $this->actingAs($admin)->getJson($context)->assertOk()
            ->assertJsonPath('order.id', $order->id)
            ->assertJsonPath('order.items.0.review_selection.source_code', 'US-LA')
            ->assertJsonPath('order.items.1.review_selection.source_code', 'FACTORY')
            ->assertJsonPath('order.can_edit_items', false)
            ->assertJsonPath('order.reallocation_token', null)
            ->assertJsonStructure(['order' => ['country', 'items' => [['availability', 'review_selection' => ['sku', 'quantity', 'service', 'availability']]], 'allocation_decision', 'fulfillment_allocation' => ['plan_snapshot' => ['cost_confirmation']]], 'warehouses', 'carrierOptions']);
        $this->getJson('/logistics/allocation-cost-review/'.$order->id.'/context?fingerprint='.str_repeat('0', 64))->assertConflict();
        $this->getJson('/logistics/allocation-cost-review/'.$order->id.'/rate-preview?fingerprint='.$review['fingerprint'])->assertOk();
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);

        $this->actingAs($admin)->getJson($alt)->assertOk()->assertJsonPath('selected_estimated_usd', null)->assertJsonPath('estimate_only', true);
        $this->get('/logistics/allocation-cost-review')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Logistics/AllocationCostReview')->where('reviews.total', 1)->where('reviews.data.0.order_id', $order->id)
            ->where('reviews.data.0.order_number', $order->erp_order_id));
        $this->assertNotSame($order->external_order_number, $order->erp_order_id);
        // Registry uses the actual order key, not the allocation record key.
        config(['order_field_registry.pilot' => true]);
        $admin->roles()->first()->permissions()->firstOrCreate(['key' => 'orders.view'], ['label' => '订单查看']);
        $admin->unsetRelation('roles');
        $this->actingAs($admin->fresh());
        $this->get('/logistics/allocation-cost-review?'.http_build_query(['order_fields' => 'of__orders__erp_order_id,of__order_addresses__country,of__order_items__quantity']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Logistics/AllocationCostReview')
                ->where('reviews.data.0.order_number', $order->erp_order_id)
                ->where('reviews.data.0.original_number', $order->external_order_number)
                ->where('reviews.data.0.country', 'US')
                ->where('reviews.data.0.quantity', '1 / 1')
                ->has('reviews.data.0.sku')
                ->has('reviews.data.0.material_full_name')
                ->has('orderFields.catalog')
                ->where('orderFields.values.'.$order->id.'.of__orders__erp_order_id', $order->erp_order_id)
                ->where('orderFields.values.'.$order->id.'.of__order_addresses__country', 'US'));
        $this->actingAs($operator)->get('/logistics/allocation-cost-review?order_fields=of__orders__erp_order_id')->assertForbidden();
        $this->actingAs($admin->fresh());
        foreach ([$order->erp_order_id, $order->external_order_number] as $term) {
            $this->get('/logistics/allocation-cost-review?'.http_build_query(['search' => $term]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Logistics/AllocationCostReview')
                ->where('reviews.total', 1)->where('reviews.data.0.order_number', $order->erp_order_id));
        }

        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => false, 'threshold_usd' => 20, 'expected_revision' => 1])->assertStatus(409);
        $this->postJson($url, [...$payload, 'fingerprint' => str_repeat('0', 64)])->assertStatus(409);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('status', 'submitted');
        $this->assertSame(2, $order->originalFulfillmentChildren()->count());
        $this->assertSame('approved', $order->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['state']);
        $this->postJson($url, $payload)->assertStatus(409);
        $this->assertSame(2, $order->originalFulfillmentChildren()->count());
    }

    public function test_cost_review_reject_returns_order_and_old_fingerprint_cannot_decide_new_plan(): void
    {
        [$operator,$order] = $this->scenario(1);
        $order->forceFill(['source_type' => 'website', 'order_kind' => 'customer', 'workflow_status' => 'pending_allocation'])->save();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        config(['allocation_cost_review.integration_ready' => true]);
        app(FxReferenceSettingsService::class)->save(['USD' => 7], ['USD' => false], null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertOk();
        $base = '/logistics/orders/'.$order->id.'/fulfillment-allocation';
        $payload = ['assignments' => [['order_item_id' => $order->items[0]->id, 'source_code' => 'FACTORY']]];
        $this->actingAs($operator)->postJson($base.'/manual', $payload)->assertOk()->assertJsonPath('status', 'cost_review_pending');
        $fingerprint = $order->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['fingerprint'];
        $url = '/logistics/allocation-cost-review/'.$order->id.'/decide';
        $this->actingAs($admin)->postJson($url, ['decision' => 'reject', 'fingerprint' => $fingerprint])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson($url, ['decision' => 'reject', 'note' => '   ', 'fingerprint' => $fingerprint])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->assertSame('cost_review_pending', $order->fresh()->fulfillmentAllocation->status);
        $decision = ['decision' => 'reject', 'note' => '请核实较便宜仓库', 'fingerprint' => $fingerprint];
        $this->actingAs($admin)->postJson($url, $decision)->assertOk()->assertJsonPath('status', 'cost_review_rejected');
        $this->assertTrue(app(LogisticsStatusSummary::class)->pendingAllocationQuery()->whereKey($order->id)->exists());
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);
        $this->actingAs($operator)->postJson($base.'/manual', $payload)->assertOk()->assertJsonPath('status', 'cost_review_pending');
        $this->actingAs($admin)->postJson($url, $decision)->assertStatus(409);
        $this->assertSame('cost_review_pending', $order->fresh()->fulfillmentAllocation->status);
        $this->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => false, 'threshold_usd' => 20, 'expected_revision' => 1, 'return_pending' => true])->assertOk()->assertJsonPath('enabled', false);
        $this->assertSame('cancelled_on_disable', $order->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['state']);
        $this->assertTrue(app(LogisticsStatusSummary::class)->pendingAllocationQuery()->whereKey($order->id)->exists());
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);
        $this->actingAs($operator)->postJson($base.'/manual', $payload)->assertOk()->assertJsonPath('status', 'submitted');
        $this->assertSame('FACTORY', $order->fresh()->shipment->warehouse->code);
    }

    public function test_cost_review_quick_batch_and_legacy_draft_cannot_bypass_pending_review(): void
    {
        [$operator,$quick] = $this->scenario(1);
        $quick->forceFill(['source_type' => 'website', 'order_kind' => 'customer', 'workflow_status' => 'pending_allocation'])->save();
        [, $batch] = $this->scenario(1);
        $batch->forceFill(['source_type' => 'website', 'order_kind' => 'customer', 'workflow_status' => 'pending_allocation'])->save();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        config(['allocation_cost_review.integration_ready' => true]);
        app(FxReferenceSettingsService::class)->save(['USD' => 7], ['USD' => false], null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertOk();
        $factory = Warehouse::where('code', 'FACTORY')->firstOrFail();
        $this->actingAs($operator)->postJson('/logistics/orders/'.$quick->id.'/draft', ['warehouse_id' => $factory->id])->assertStatus(409);
        $this->assertDatabaseMissing('shipments', ['order_id' => $quick->id]);
        $this->post('/logistics/orders/'.$quick->id.'/fulfillment-allocation/quick', ['assignments' => [['order_item_id' => $quick->items[0]->id, 'warehouse_id' => $factory->id]]])->assertRedirect();
        $this->assertSame('cost_review_pending', $quick->fresh()->fulfillmentAllocation->status);
        $this->postJson('/logistics/wait-stock/batch-allocation', ['order_ids' => [$batch->id], 'action' => 'warehouse', 'warehouse_code' => 'FACTORY', 'confirmed' => true])->assertOk()->assertJsonPath('results.0.status', 'cost_review_pending');
        $this->assertSame('cost_review_pending', $batch->fresh()->fulfillmentAllocation->status);
        $this->assertDatabaseMissing('shipments', ['order_id' => $batch->id]);
        $this->expectException(HttpException::class);
        app(ShipmentService::class)->saveDraft($quick, ['warehouse_id' => $factory->id], $operator);
    }

    public function test_manual_allocation_without_inventory_or_mapping_is_advisory_across_all_routable_warehouses(): void
    {
        config()->set('warehouse_final_sku.require_verified_mapping', true);
        config()->set('xlwms.us_ny_inventory_physical_apply_enabled', true);
        config()->set('wlwy.ca_inventory_apply_enabled', true);
        foreach (['FACTORY', 'US-NY', 'US-LA', 'US-SM', 'US-AMZ', 'DE', 'CA', 'TINGON'] as $code) {
            [$actor, $order] = $this->scenario(1);
            $item = $order->items->first();
            $item->product()->update(['is_active' => false]);
            $order->address()->update(['country' => $code === 'DE' ? 'DE' : 'US']);
            $this->actingAs($actor)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual', [
                'assignments' => [['order_item_id' => $item->id, 'source_code' => $code]],
            ])->assertOk()->assertJsonPath('status', 'submitted');
            self::assertSame($code, $order->fresh()->shipment->warehouse->code);
            self::assertSame($item->product_id, $item->fresh()->product_id);
            self::assertSame('pending', $order->fresh()->shipment->shipment_status);
            if (! in_array($code, ['FACTORY', 'US-AMZ'], true)) {
                self::assertNull($item->fresh()->final_sku);
                self::assertNotEmpty(app(WarehouseFinalSkuResolver::class)->blockers($order->fresh()));
            }
        }
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('warehouse_inventory', 0);
    }

    public function test_durable_batch_46_decisions_resumes_receipts_after_disconnect_and_never_replays(): void
    {
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        $other=User::factory()->create(['is_active'=>true]);
        $other->roles()->attach(Role::query()->where('key','role_preset_administrator')->first());
        config(['allocation_cost_review.integration_ready'=>true]);
        app(FxReferenceSettingsService::class)->save(['USD'=>7],['USD'=>false],null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $items=[];$orders=[];
        for($i=0;$i<46;$i++){
            [$operator,$order]=$this->scenario(1);
            $order->forceFill(['source_type'=>'website','order_kind'=>'customer','workflow_status'=>'pending_allocation'])->save();
            $this->actingAs($operator)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual',[
                'assignments'=>[['order_item_id'=>$order->items[0]->id,'source_code'=>'FACTORY']],
            ])->assertOk()->assertJsonPath('status','cost_review_pending');
            $a=$order->fresh()->fulfillmentAllocation;
            $items[]=['order_id'=>$order->id,'allocation_id'=>$a->id,'fingerprint'=>$a->plan_snapshot['cost_review']['fingerprint']];
            $orders[]=$order;
        }
        $id=(string)Str::uuid();$url='/logistics/allocation-cost-review/batches';
        $payload=['id'=>$id,'decision'=>'approve','items'=>$items];
        $this->postJson($url,$payload)->assertForbidden();
        $this->actingAs($admin)->postJson($url,$payload)->assertStatus(202)->assertJsonPath('state','pending');
        $this->assertDatabaseCount('allocation_review_batch_items',46);
        $this->assertDatabaseCount('shipments',0);
        // Lost first response: same key/body returns the same admitted operation and no writes.
        $this->postJson($url,$payload)->assertStatus(202);
        $this->assertDatabaseCount('allocation_review_batches',1);
        $this->postJson($url,[...$payload,'items'=>array_slice($items,0,45)])->assertConflict();
        $this->actingAs($other)->getJson($url.'/'.$id)->assertNotFound();
        $this->postJson($url,$payload)->assertNotFound();
        $this->actingAs($admin)->getJson($url.'/latest')->assertJsonPath('batch.id',$id);
        // Simulate a second operator decision, refund, address change and item quantity change after admission.
        $this->postJson('/logistics/allocation-cost-review/'.$orders[0]->id.'/decide',['decision'=>'approve','fingerprint'=>$items[0]['fingerprint']])->assertOk();
        $orders[1]->forceFill(['order_status'=>'cancelled'])->save();
        $orders[2]->address()->update(['address_line_2'=>'Suite UAT']);
        $orders[3]->items()->first()->update(['quantity'=>2]);
        // Harmless touched timestamp and revision do not invalidate a semantic review.
        $orders[4]->address()->update(['updated_at'=>now()->addSeconds(30)]);
        $orders[4]->forceFill(['workflow_revision'=>1])->save();
        $service=app(\App\Modules\Logistics\Application\AllocationReviewBatch::class);
        $this->assertTrue($service->work($id,7,90));
        $first=$this->getJson($url.'/'.$id)->assertOk()->json();
        $this->assertSame('pending',$first['state']);
        $this->assertSame('already_processed',$first['items'][0]['state']);
        foreach([1,2,3] as $idx)$this->assertSame('conflict',$first['items'][$idx]['state']);
        $this->assertSame('succeeded',$first['items'][4]['state']);
        $this->assertSame('pending',$first['items'][7]['state']);
        // Recreate service, simulating worker/browser restart, no original request required.
        for($i=0;$i<10 && app(\App\Modules\Logistics\Application\AllocationReviewBatch::class)->work($id,7,90);$i++){}
        $receipt=$this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('state','complete')->json();
        $counts=array_count_values(array_column($receipt['items'],'state'));
        $this->assertSame(42,$counts['succeeded']);$this->assertSame(1,$counts['already_processed']);$this->assertSame(3,$counts['conflict']);
        $this->assertDatabaseCount('shipments',43);
        $this->assertFalse($service->work($id,100,90));
        $this->postJson($url,$payload)->assertStatus(202)->assertJsonPath('state','complete');
        $this->assertDatabaseCount('shipments',43);
        $this->assertSame(43,DB::table('audit_records')->where('action','order.allocation_cost_review_approved')->count());
    }

    public function test_manual_review_refresh_preserves_selected_warehouse_and_requires_current_explicit_evidence(): void
    {
        [$operator,$order]=$this->scenario(1);
        $order->forceFill(['source_type'=>'website','order_kind'=>'customer','workflow_status'=>'pending_allocation'])->save();
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        config(['allocation_cost_review.integration_ready'=>true]);
        app(FxReferenceSettingsService::class)->save(['USD'=>7],['USD'=>false],null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $this->actingAs($operator)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual',[
            'assignments'=>[['order_item_id'=>$order->items[0]->id,'source_code'=>'FACTORY']],
        ])->assertOk()->assertJsonPath('status','cost_review_pending');
        $fingerprint=$order->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['fingerprint'];
        $url='/logistics/allocation-cost-review/'.$order->id.'/decide';
        $order->address()->update(['address_line_2'=>'Suite New']);
        $this->actingAs($admin)->postJson($url,['decision'=>'approve','fingerprint'=>$fingerprint])->assertConflict();
        $first=$this->postJson($url,['decision'=>'revalidate','fingerprint'=>$fingerprint])->assertOk()->assertJsonPath('requires_confirmation',true)->assertJsonPath('changed_fields.0','address_line_2')->assertJsonPath('segments.0.warehouse_name',Warehouse::where('code','FACTORY')->value('name'))->json();
        $this->assertDatabaseMissing('shipments',['order_id'=>$order->id]);
        $order->address()->update(['address_line_2'=>'Suite Changed Again']);
        $this->postJson($url,['decision'=>'approve','fingerprint'=>$fingerprint,'refresh_token'=>$first['confirmation_token']])->assertConflict();
        $current=$this->postJson($url,['decision'=>'revalidate','fingerprint'=>$fingerprint])->assertOk()->json();
        $this->postJson($url,['decision'=>'approve','fingerprint'=>$fingerprint,'refresh_token'=>$current['confirmation_token']])->assertOk()->assertJsonPath('status','submitted');
        $this->assertSame('FACTORY',$order->fresh()->shipment->warehouse->code);
        $this->assertSame('pending',$order->fresh()->shipment->shipment_status);
        $this->assertNotEmpty($order->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['manual_refresh_evidence']);
    }

    public function test_legacy_pending_manual_review_revalidates_without_fabricating_original_address_fields(): void
    {
        [$operator,$order]=$this->scenario(1);
        $order->forceFill(['source_type'=>'website','order_kind'=>'customer','workflow_status'=>'pending_allocation'])->save();
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        config(['allocation_cost_review.integration_ready'=>true]);
        app(FxReferenceSettingsService::class)->save(['USD'=>7],['USD'=>false],null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $this->actingAs($operator)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual',[
            'assignments'=>[['order_item_id'=>$order->items[0]->id,'source_code'=>'FACTORY']],
        ])->assertOk()->assertJsonPath('status','cost_review_pending');
        $allocation=$order->fresh()->fulfillmentAllocation;$p=$allocation->plan_snapshot;
        unset($p['cost_review']['order_business_facts']);
        $allocation->update(['plan_snapshot'=>$p]);
        $fingerprint=$p['cost_review']['fingerprint'];
        $order->address()->update(['address_line_2'=>'Legacy UAT Suite']);
        $url='/logistics/allocation-cost-review/'.$order->id.'/decide';
        $this->actingAs($admin)->postJson($url,['decision'=>'approve','fingerprint'=>$fingerprint])->assertConflict();
        $evidence=$this->postJson($url,['decision'=>'revalidate','fingerprint'=>$fingerprint])->assertOk()->assertJsonPath('changed_fields.0','legacy_order_fields')->assertJsonPath('current_address.address_line_2','Legacy UAT Suite')->json();
        $this->postJson($url,['decision'=>'approve','fingerprint'=>$fingerprint,'refresh_token'=>$evidence['confirmation_token']])->assertOk();
        $this->assertSame('FACTORY',$order->fresh()->shipment->warehouse->code);
        $this->assertArrayNotHasKey('current_address',$order->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['manual_refresh_evidence']);
    }

    public function test_manual_review_stock_drift_is_advisory_on_confirmation_but_shipping_remains_gated(): void
    {
        [$operator,$order]=$this->scenario(1);
        $order->forceFill(['source_type'=>'website','order_kind'=>'customer','workflow_status'=>'pending_allocation'])->save();
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        config(['allocation_cost_review.integration_ready'=>true]);
        app(FxReferenceSettingsService::class)->save(['USD'=>7],['USD'=>false],null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $warehouse=Warehouse::where('code','US-SM')->firstOrFail();
        $stock=WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id,'product_id'=>$order->items[0]->product_id,'quantity_on_hand'=>10,'quantity_reserved'=>0,'provider_available_quantity'=>10,'provider_stock_synced_at'=>now()]);
        $this->actingAs($operator)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual',[
            'assignments'=>[['order_item_id'=>$order->items[0]->id,'source_code'=>'US-SM']],
        ])->assertOk()->assertJsonPath('status','cost_review_pending');
        $fingerprint=$order->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['fingerprint'];
        $url='/logistics/allocation-cost-review/'.$order->id.'/decide';
        $stock->update(['quantity_on_hand'=>0,'provider_available_quantity'=>0]);
        $this->actingAs($admin)->postJson($url,['decision'=>'approve','fingerprint'=>$fingerprint])->assertConflict();
        $evidence=$this->postJson($url,['decision'=>'revalidate','fingerprint'=>$fingerprint])->assertOk()->assertJsonPath('stock_changed',true)->assertJsonPath('stock_warnings.0.available_quantity',0)->json();
        $this->postJson($url,['decision'=>'approve','fingerprint'=>$fingerprint,'refresh_token'=>$evidence['confirmation_token']])->assertOk();
        $fresh=$order->fresh();
        $this->assertSame('US-SM',$fresh->shipment->warehouse->code);
        $this->assertSame('pending_review',$fresh->workflow_status);
        $this->assertSame('pending',$fresh->shipment->shipment_status);
        $this->assertDatabaseCount('inventory_reservations',0);
        $this->assertSame(0,(int)$stock->fresh()->quantity_on_hand);
        // Existing warehouse review also treats stock as advisory; actual dispatch remains independent.
        $this->assertNotEmpty(app(OverseaWarehouseReviewService::class)->stockShortages($fresh));
        app(OverseaWarehouseReviewService::class)->approve($fresh,$admin);
        $this->assertSame('sending',$order->fresh()->workflow_status);
        $this->assertSame('pending',$order->fresh()->shipment->shipment_status);
        $this->assertNull($order->fresh()->shipment->tracking_number);
        $this->assertDatabaseCount('inventory_reservations',0);
    }

    public function test_bulk_review_receipt_and_decision_rollback_together_then_recover_once(): void
    {
        [$operator,$order]=$this->scenario(1);
        $order->forceFill(['source_type'=>'website','order_kind'=>'customer','workflow_status'=>'pending_allocation'])->save();
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        config(['allocation_cost_review.integration_ready'=>true]);
        app(FxReferenceSettingsService::class)->save(['USD'=>7],['USD'=>false],null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $this->actingAs($operator)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual',[
            'assignments'=>[['order_item_id'=>$order->items[0]->id,'source_code'=>'FACTORY']],
        ])->assertOk()->assertJsonPath('status','cost_review_pending');
        $a=$order->fresh()->fulfillmentAllocation;
        $id=(string)Str::uuid();$url='/logistics/allocation-cost-review/batches';
        $payload=['id'=>$id,'decision'=>'approve','items'=>[['order_id'=>$order->id,'allocation_id'=>$a->id,'fingerprint'=>$a->plan_snapshot['cost_review']['fingerprint']]]];
        $this->actingAs($admin)->postJson($url,$payload)->assertStatus(202);
        $throw=true;
        DB::listen(function(\Illuminate\Database\Events\QueryExecuted $query)use(&$throw){
            if($throw && preg_match('/update [`"]allocation_review_batch_items[`"]/i',$query->sql) && in_array('succeeded',$query->bindings,true)){
                $throw=false;throw new \RuntimeException('synthetic crash before transaction commit');
            }
        });
        $service=app(\App\Modules\Logistics\Application\AllocationReviewBatch::class);
        $this->assertTrue($service->work($id));
        $this->assertDatabaseMissing('shipments',['order_id'=>$order->id]);
        $this->assertDatabaseHas('allocation_review_batch_items',['batch_id'=>$id,'state'=>'pending','attempts'=>1]);
        $this->assertFalse($service->work($id));
        $this->assertDatabaseHas('allocation_review_batch_items',['batch_id'=>$id,'state'=>'succeeded']);
        $this->assertDatabaseHas('shipments',['order_id'=>$order->id]);
        $this->assertSame(1,DB::table('audit_records')->where('entity_id',$order->id)->where('action','order.allocation_cost_review_approved')->count());
        $this->assertFalse($service->work($id));
    }

    public function test_batch_worker_rechecks_actor_permission_at_execution(): void
    {
        [$operator,$order]=$this->scenario(1);
        $order->forceFill(['source_type'=>'website','order_kind'=>'customer','workflow_status'=>'pending_allocation'])->save();
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        config(['allocation_cost_review.integration_ready'=>true]);
        app(FxReferenceSettingsService::class)->save(['USD'=>7],['USD'=>false],null);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $this->actingAs($operator)->postJson('/logistics/orders/'.$order->id.'/fulfillment-allocation/manual',[
            'assignments'=>[['order_item_id'=>$order->items[0]->id,'source_code'=>'FACTORY']],
        ])->assertOk()->assertJsonPath('status','cost_review_pending');
        $a=$order->fresh()->fulfillmentAllocation;$id=(string)Str::uuid();$url='/logistics/allocation-cost-review/batches';
        $this->actingAs($admin)->postJson($url,['id'=>$id,'decision'=>'approve','items'=>[['order_id'=>$order->id,'allocation_id'=>$a->id,'fingerprint'=>$a->plan_snapshot['cost_review']['fingerprint']]]])->assertStatus(202);
        $admin->roles()->detach();
        $this->assertFalse(app(\App\Modules\Logistics\Application\AllocationReviewBatch::class)->work($id));
        $this->assertDatabaseHas('allocation_review_batch_items',['batch_id'=>$id,'state'=>'blocked']);
        $this->assertDatabaseMissing('shipments',['order_id'=>$order->id]);
        $this->actingAs($admin->fresh())->getJson($url.'/'.$id)->assertForbidden();
    }

    private function scenario(int $itemCount): array
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = Order::query()->create([
            'internal_order_number' => 'ALLOC-'.uniqid(),
            'erp_order_id' => sprintf('007-0911-%05d', 10000 + (int) Order::query()->max('id')),
            'source_type' => 'manual',
            'order_kind' => 'customer',
            'external_order_number' => 'EXT-'.uniqid(),
            'order_date' => '2026-11-04',
            'order_status' => 'pending_shipment',
            'currency' => 'USD',
        ]);
        $order->address()->create([
            'recipient_name' => 'Vita Allocation UAT',
            'phone' => '10000000000',
            'country' => 'US',
            'province_state' => 'CA',
            'city' => 'Los Angeles',
            'address_line_1' => '123 Test Ave',
            'address_line_2' => null,
            'postal_code' => '90001',
        ]);
        for ($i = 0; $i < $itemCount; $i++) {
            $product = Product::query()->create([
                'sku' => 'ALLOC-SKU-'.$i.'-'.uniqid(),
                'name' => 'Allocation Product '.$i,
                'product_type' => 'simple',
                'source_type' => 'manual',
                'is_active' => true,
            ]);
            $order->items()->create([
                'product_id' => $product->id,
                'product_summary' => $product->name,
                'sku' => $product->sku,
                'quantity' => 1,
                'unit_price' => '19.99',
                'line_revenue' => '19.99',
            ]);
        }

        return [$user, $order->fresh(['items', 'address'])];
    }

    private function userWith(array $permissions): User
    {
        $role = Role::query()->create(['key' => 'allocation-'.uniqid(), 'label' => 'Allocation Test']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
