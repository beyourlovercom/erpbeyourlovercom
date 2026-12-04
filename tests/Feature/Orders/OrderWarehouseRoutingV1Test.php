<?php

namespace Tests\Feature\Orders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Application\InventoryService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Application\OrderProgressResolver;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Application\OrderWarehouseRouting;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class OrderWarehouseRoutingV1Test extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $warehouses = [];
        foreach ([
            'US-NY' => ['us-ny', '美东纽约仓'],
            'US-SM' => ['us-3sm', '美国3世迈仓'],
            'US-LA' => ['us-la', '美西 MorePlus 仓'],
            'US-AMZ' => ['us-amz', '亚马逊仓·美'],
            'FACTORY' => ['factory', '中国工厂'],
            'TINGON' => ['tingon', '合作-Tingon'],
            '007' => ['007', '007 本地仓库'],
        ] as $code => [$slug, $name]) {
            $warehouses[$code] = Warehouse::query()->updateOrCreate(['code' => $code], [
                'slug' => $slug, 'name' => $name, 'type' => 'warehouse', 'is_active' => true, 'priority' => 1,
            ]);
        }
        $role = Role::create(['key' => 'route-editor-'.uniqid(), 'label' => 'Route Editor']);
        foreach (['orders.view', 'orders.edit', 'logistics.view', 'procurement.view'] as $key) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(
                ['key' => $key], ['label' => $key],
            )->id]);
        }
        $actor = User::factory()->create(['is_active' => true]);
        $actor->roles()->attach($role);
        $order = Order::query()->create([
            'erp_order_id' => 'UAT-ROUTE-'.uniqid(), 'internal_order_number' => 'INT-'.uniqid(),
            'external_order_number' => 'EXT-'.uniqid(),
            'source_type' => 'manual', 'order_kind' => 'customer',
            'order_status' => 'pending_shipment', 'order_date' => '2026-11-15',
        ]);

        return [$order, $actor, $warehouses];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
    }

    public function test_explicit_physical_warehouse_selection_releases_allocation_freeze(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->forceFill(['allocation_frozen' => true])->save();
        $url = '/orders/'.$order->id.'/warehouse-route';
        $this->actingAs($actor)->patchJson($url, [
            'warehouse_code' => 'INVALID', 'expected_routing_revision' => 0,
        ])->assertStatus(422);
        self::assertTrue($order->fresh()->allocation_frozen);
        $this->patchJson($url, [
            'warehouse_code' => 'FACTORY', 'expected_routing_revision' => 0,
        ])->assertOk();
        self::assertFalse($order->fresh()->allocation_frozen);
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $warehouses['FACTORY']->id]);
        $this->assertDatabaseHas('audit_records', [
            'entity_id' => (string) $order->id, 'action' => 'order.allocation_unfrozen',
            'actor_id' => $actor->id,
        ]);
    }

    public function test_physical_reallocation_advances_old_pending_allocation_status(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->forceFill([
            'workflow_status' => 'pending_allocation', 'workflow_revision' => 1,
            'routing_warehouse_code' => 'UNASSIGNED', 'routing_revision' => 1,
        ])->save();

        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-SM', 'expected_routing_revision' => 1,
        ])->assertOk()->assertJsonPath('routing_warehouse.code', 'US-SM');

        $order->refresh();
        self::assertSame('pending_review', $order->workflow_status);
        self::assertSame(2, (int) $order->workflow_revision);
        self::assertSame((int) $warehouses['US-SM']->id, (int) $order->shipment->warehouse_id);
        self::assertSame('pending_review', app(OrderProgressResolver::class)->resolve($order));
        self::assertSame(0, app(OrderProgressQuery::class)
            ->pendingAllocation(Order::query())->whereKey($order->id)->count());
        $this->assertDatabaseHas('order_workflow_status_histories', [
            'order_id' => $order->id, 'actor_id' => $actor->id,
            'from_status' => 'pending_allocation', 'to_status' => 'pending_review',
        ]);
    }

    public function test_master_current_warehouse_search_ignores_stale_physical_warehouse(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->forceFill(['routing_warehouse_code' => 'US-LA'])->save();
        $order->shipment()->create([
            'warehouse_id' => $warehouses['US-SM']->id,
            'shipment_status' => 'pending',
        ]);
        $this->actingAs($actor)->get('/orders?grid_warehouse=MorePlus')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('orders.total', 1)
                ->where('orders.data.0.warehouse', '美西 MorePlus 仓'));
        $this->get('/orders?grid_warehouse='.rawurlencode('世迈'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('orders.total', 0));

        $order->forceFill(['routing_warehouse_code' => 'UNASSIGNED'])->save();
        $this->get('/orders?grid_warehouse='.rawurlencode('世迈'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('orders.total', 0));
        $this->get('/orders?grid_warehouse='.rawurlencode('未分仓'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('orders.total', 1)
                ->where('orders.data.0.warehouse', '未分仓'));
    }

    public function test_stale_allocation_repair_requires_newer_matching_route_and_explicit_preview(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $role = $actor->roles()->firstOrFail();
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(
            ['key' => 'system.permissions.manage'], ['label' => 'Manage'],
        )->id]);
        $order->forceFill([
            'workflow_status' => 'pending_allocation', 'workflow_revision' => 1,
            'routing_warehouse_code' => 'US-SM', 'routing_revision' => 2,
        ])->save();
        $shipment = $order->shipment()->create([
            'warehouse_id' => $warehouses['US-SM']->id,
            'shipment_status' => 'pending',
        ]);
        $order->fulfillmentAllocation()->create(['status' => 'submitted', 'decision_source' => 'manual']);
        $order->workflowStatusHistory()->create([
            'actor_id' => $actor->id, 'from_status' => 'allocated', 'to_status' => 'pending_allocation',
            'revision' => 1, 'created_at' => '2026-11-20 08:00:00',
        ]);
        DB::table('order_warehouse_route_histories')->insert([
            'order_id' => $order->id, 'actor_id' => $actor->id,
            'from_code' => 'UNASSIGNED', 'to_code' => 'US-SM', 'revision' => 2,
            'created_at' => '2026-11-20 09:00:00',
        ]);
        $token = $order->id.':2:1';
        $before = $shipment->fresh()->getAttributes();
        $this->artisan('erp:repair-stale-allocation-workflow')
            ->expectsOutputToContain('"expect":"'.$token.'"')->assertSuccessful();
        self::assertSame('pending_allocation', $order->fresh()->workflow_status);
        $this->artisan('erp:repair-stale-allocation-workflow', [
            '--apply' => true, '--expect' => [$order->id.':1:1'], '--actor' => $actor->id,
        ])->assertFailed();
        self::assertSame('pending_allocation', $order->fresh()->workflow_status);
        $order->forceFill(['routing_warehouse_code' => 'UNASSIGNED'])->save();
        $this->artisan('erp:repair-stale-allocation-workflow', [
            '--apply' => true, '--expect' => [$token], '--actor' => $actor->id,
        ])->assertFailed();
        $order->forceFill(['routing_warehouse_code' => 'US-SM'])->save();
        $this->artisan('erp:repair-stale-allocation-workflow', [
            '--apply' => true, '--expect' => [$token], '--actor' => $actor->id,
        ])->assertSuccessful();
        self::assertSame('pending_review', $order->fresh()->workflow_status);
        self::assertSame($before, $shipment->fresh()->getAttributes());
        self::assertSame('submitted', $order->fresh()->fulfillmentAllocation->status);
        $this->assertDatabaseHas('order_workflow_status_histories', [
            'order_id' => $order->id, 'actor_id' => $actor->id,
            'from_status' => 'pending_allocation', 'to_status' => 'pending_review', 'revision' => 2,
        ]);
        $this->artisan('erp:repair-stale-allocation-workflow', [
            '--apply' => true, '--expect' => [$token], '--actor' => $actor->id,
        ])->assertFailed();
    }

    public function test_dispatch_fence_never_uses_an_old_physical_warehouse_for_a_new_route(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->forceFill(['routing_warehouse_code' => 'US-LA', 'workflow_status' => 'sending'])->save();
        $order->shipment()->create([
            'warehouse_id' => $warehouses['US-SM']->id,
            'shipment_status' => 'pending',
        ]);
        $claim = fn () => DB::transaction(fn () => AllocationDispatchFence::lock(
            $order->id, [(int) $order->workflow_revision, (int) $order->routing_revision]
        ));
        try {
            $claim();
            self::fail('The stale warehouse cannot be used for dispatch.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }
        $order->forceFill(['routing_warehouse_code' => 'US-SM'])->save();
        self::assertSame($order->id, $claim()->id);
        $order->forceFill(['routing_warehouse_code' => null])->save();
        self::assertSame($order->id, $claim()->id);
    }

    public function test_unallocated_child_does_not_inherit_the_parent_warehouse(): void
    {
        [$parent, $actor] = $this->fixture();
        [$child] = $this->fixture();
        $parent->forceFill(['routing_warehouse_code' => 'US-SM'])->save();
        $child->forceFill(['order_kind' => 'fulfillment_derived', 'fulfillment_parent_id' => $parent->id])->save();
        self::assertSame('UNASSIGNED', app(OrderWarehouseRouting::class)->project($child)['code']);
    }

    public function test_legacy_lowercase_moreplus_is_visible_and_selectable_by_canonical_code(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $moreplus = $warehouses['US-LA'];
        $moreplus->forceFill(['code' => 'us-la'])->save();

        $routing = app(OrderWarehouseRouting::class);
        $options = collect($routing->options());
        self::assertSame(1, $options->where('code', 'US-LA')->count());
        self::assertSame('美西 MorePlus 仓', $options->firstWhere('code', 'US-LA')['name']);

        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'sending', 'expected_workflow_revision' => 0,
        ])->assertOk();
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-LA', 'expected_routing_revision' => 0,
        ])->assertOk()->assertJsonPath('routing_warehouse.code', 'US-LA');
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $moreplus->id,
            'shipment_status' => 'pending',
        ]);

        $moreplus->forceFill(['is_active' => false])->save();
        self::assertNotContains('US-LA', collect($routing->options())->pluck('code')->all());
    }

    public function test_canonical_code_migration_preserves_historical_shipment_and_prevents_repeat_on_manual_save(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $warehouse = $warehouses['US-LA'];
        $warehouse->forceFill(['code' => 'us-la'])->save();
        $order->shipment()->create([
            'warehouse_id' => $warehouse->id, 'shipment_status' => 'shipped',
            'tracking_number' => 'VERIFIED-HISTORICAL', 'shipped_at' => now(),
        ]);
        $beforeOrder = $order->fresh()->getAttributes();
        $beforeShipment = $order->fresh()->shipment->getAttributes();
        $migration = require database_path('migrations/2026_12_01_160000_canonicalize_moreplus_warehouse_code.php');
        $migration->up();
        $migration->up();
        self::assertSame('US-LA', $warehouse->fresh()->code);
        self::assertSame('us-la', $warehouse->fresh()->slug);
        self::assertSame($beforeOrder, $order->fresh()->getAttributes());
        self::assertSame($beforeShipment, $order->fresh()->shipment->getAttributes());
        self::assertSame('美西 MorePlus 仓', app(OrderWarehouseRouting::class)->project($order->fresh())['name']);
        app(InventoryService::class)->updateWarehouse(
            $warehouse->fresh(), ['code' => 'us-la'], $actor
        );
        self::assertSame('US-LA', $warehouse->fresh()->code);
    }

    public function test_staff_route_and_pending_physical_warehouse_change_together(): void
    {
        [$order, $actor, $warehouse] = $this->fixture();
        $routing = app(OrderWarehouseRouting::class);
        self::assertSame('UNASSIGNED', $routing->project($order)['code']);
        $codes = collect($routing->options())->pluck('code')->all();
        foreach (['US-SM', 'US-LA', 'FACTORY', 'TINGON', 'OUTSOURCE', 'UNASSIGNED'] as $code) {
            self::assertContains($code, $codes);
        }
        self::assertNotContains('007', $codes);

        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'sending', 'expected_workflow_revision' => 0,
        ])->assertOk();
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-SM', 'expected_routing_revision' => 0,
        ])->assertOk()->assertJsonPath('routing_warehouse.code', 'US-SM')
            ->assertJsonPath('routing_warehouse.revision', 1);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $warehouse['US-SM']->id, 'shipment_status' => 'pending',
            'tracking_number' => null, 'warehouse_selection_source' => 'manual',
        ]);
        self::assertSame('sending', $order->fresh()->workflow_status);
        self::assertSame(1, (int) $order->fresh()->workflow_revision);
        self::assertSame(1, Shipment::query()->where('order_id', $order->id)->count());
        // Changing the warehouse does not bypass the normal overseas review gate.
        try {
            app(ShipmentService::class)->markShipped(
                $order->fresh(), ['tracking_number' => 'SHOULD_NOT_DISPATCH', 'shipped_at' => now()], $actor
            );
            self::fail('Unreviewed warehouse must not authorize physical shipment.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }

        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-LA', 'expected_routing_revision' => 1,
        ])->assertOk()->assertJsonPath('routing_warehouse.code', 'US-LA');
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $warehouse['US-LA']->id]);
        self::assertSame(0, OrderWarehouseRouting::shipmentIn(Shipment::query(), 'US-SM',
            (int) $warehouse['US-SM']->id)->where('order_id', $order->id)->count());
        self::assertSame(1, OrderWarehouseRouting::shipmentIn(Shipment::query(), 'US-LA',
            (int) $warehouse['US-LA']->id)->where('order_id', $order->id)->count());

        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'FACTORY', 'expected_routing_revision' => 2,
        ])->assertOk();
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $warehouse['FACTORY']->id]);
        self::assertSame(1, OrderWarehouseRouting::orderIn(Order::query(), 'FACTORY',
            (int) $warehouse['FACTORY']->id)->whereKey($order->id)->count());
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'TINGON', 'expected_routing_revision' => 3,
        ])->assertOk();
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'warehouse_id' => $warehouse['TINGON']->id]);
        self::assertSame(1, OrderWarehouseRouting::shipmentIn(Shipment::query(), 'TINGON',
            (int) $warehouse['TINGON']->id)->where('order_id', $order->id)->count());
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'OUTSOURCE', 'expected_routing_revision' => 4,
        ])->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'routing_warehouse_code' => 'OUTSOURCE',
            'routing_revision' => 5, 'workflow_status' => 'sending']);
        $this->assertDatabaseCount('order_warehouse_route_histories', 5);
        $this->assertDatabaseHas('audit_records', [
            'entity_id' => (string) $order->id, 'action' => 'order.warehouse_route_changed',
        ]);
        $this->assertDatabaseCount('shipments', 1);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
    }

    public function test_route_already_us_sm_repairs_factory_shipment_and_removes_old_4px_carrier(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->address()->create([
            'recipient_name' => 'Synthetic Recipient', 'country' => 'US',
            'province_state' => 'CA', 'city' => 'Test', 'postal_code' => '90210',
            'address_line_1' => 'Example Street', 'phone' => '5550100',
        ]);
        $order->shipment()->create([
            'warehouse_id' => $warehouses['FACTORY']->id,
            'shipment_status' => 'pending', 'carrier' => '4PX',
            'service' => '普通', 'carrier_selection_source' => 'manual',
        ]);
        $order->forceFill(['routing_warehouse_code' => 'US-SM', 'routing_revision' => 1])->save();
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-SM', 'expected_routing_revision' => 1,
        ])->assertOk()->assertJsonPath('routing_warehouse.code', 'US-SM');
        $shipment = $order->fresh()->shipment;
        self::assertSame($warehouses['US-SM']->id, (int) $shipment->warehouse_id);
        self::assertSame('USPS', $shipment->carrier);
        self::assertNotSame('4PX', $shipment->carrier);
        self::assertSame('pending', $shipment->shipment_status);
        self::assertNull($shipment->tracking_number);
    }

    public function test_shipped_order_cannot_change_logical_or_physical_warehouse(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->shipment()->create([
            'warehouse_id' => $warehouses['US-SM']->id, 'shipment_status' => 'shipped',
            'tracking_number' => 'REAL123', 'shipped_at' => now(),
        ]);
        $routing = app(OrderWarehouseRouting::class);
        self::assertSame('US-SM', $routing->project($order->fresh())['code']);
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-LA', 'expected_routing_revision' => 0,
        ])->assertStatus(409);
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id,
            'warehouse_id' => $warehouses['US-SM']->id, 'tracking_number' => 'REAL123',
            'shipment_status' => 'shipped']);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'routing_warehouse_code' => null, 'routing_revision' => 0,
        ]);
    }

    public function test_route_plus_status_drives_tingon_partner_and_outsource_lists(): void
    {
        [$order, $actor] = $this->fixture();
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'sending', 'expected_workflow_revision' => 0,
        ])->assertOk();

        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'TINGON', 'expected_routing_revision' => 0,
        ])->assertOk();
        $this->get('/logistics/tingon?view=pending')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.total', 1)
                ->where('orders.data.0.routing_warehouse.code', 'TINGON')
                ->where('orders.data.0.can_edit', true));
        $this->get('/orders/collaboration')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.total', 1)
                ->where('orders.data.0.routing_warehouse.code', 'TINGON'));

        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'OUTSOURCE', 'expected_routing_revision' => 1,
        ])->assertOk();
        $this->get('/logistics/tingon?view=pending')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.total', 0));
        $this->get('/orders/collaboration')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.total', 0));
        $this->get('/orders/procurement')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.total', 1)
                ->where('orders.data.0.routing_warehouse.code', 'OUTSOURCE'));
        $this->get('/purchase/external')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.routing_warehouse.code', 'OUTSOURCE'));
        $this->assertDatabaseHas('shipments', ['order_id' => $order->id,
            'warehouse_id' => null, 'shipment_status' => 'pending', 'tracking_number' => null]);
    }

    public function test_oms_filter_matches_manual_warehouse_and_excludes_stale_physical_warehouse(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->shipment()->create([
            'warehouse_id' => $warehouses['US-SM']->id,
            'shipment_status' => 'pending',
        ]);
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-LA', 'expected_routing_revision' => 0,
        ])->assertOk();
        $service = app(OrderService::class);
        self::assertSame(1, $service->list(['oms_grid_columns' => ['grid_warehouse' => 'MorePlus']])->total());
        self::assertSame(0, $service->list(['oms_grid_columns' => ['grid_warehouse' => '世迈']])->total());
        self::assertSame(1, $service->list(['warehouse_route_code' => 'US-LA'])->total());
        self::assertSame(0, $service->list(['warehouse_route_code' => 'US-SM'])->total());
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-AMZ', 'expected_routing_revision' => 1,
        ])->assertOk()->assertJsonPath('target_url',
            '/orders?warehouse_route_code=US-AMZ&view=pending_review');
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'routing_warehouse_code' => 'US-AMZ',
        ]);
        self::assertSame(1, $service->list(['warehouse_route_code' => 'US-AMZ'])->total());
        self::assertSame(0, $service->list(['warehouse_route_code' => 'US-LA'])->total());
    }

    public function test_manual_route_moves_real_shipment_and_keeps_other_details(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->shipment()->create([
            'warehouse_id' => $warehouses['US-SM']->id,
            'shipment_status' => 'pending', 'warehouse_selection_source' => 'manual',
        ]);
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-NY', 'expected_routing_revision' => 0,
        ])->assertOk();

        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $warehouses['US-NY']->id,
            'warehouse_selection_source' => 'manual', 'shipment_status' => 'pending',
        ]);
    }

    public function test_warehouse_dropdown_targets_exact_new_warehouse_and_status_workbench(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->shipment()->create(['warehouse_id' => $warehouses['US-SM']->id,
            'shipment_status' => 'pending', 'warehouse_selection_source' => 'manual']);
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'sending', 'expected_workflow_revision' => 0,
        ])->assertOk();
        $route = $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-NY', 'expected_routing_revision' => 0,
        ])->assertOk()->assertJsonPath('routing_warehouse.code', 'US-NY')
            ->assertJsonPath('target_url', '/logistics/oversea/us-ny?view=review&global_grid=1');
        self::assertSame('US-NY', $route->json('routing_warehouse.code'));
        $this->get('/logistics/oversea/us-3sm?view=pending')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 0)->where('viewCounts.pending', 0));
        $this->get('/logistics/oversea/us-ny?view=review')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)->where('viewCounts.review', 1)
            ->where('rows.data.0.routing_warehouse.code', 'US-NY'));

        foreach ([
            ['out_of_stock', 'stockout', 1],
            ['exception', 'exceptions', 2],
            ['renew', 'exceptions', 3],
            ['sending', 'review', 4],
        ] as [$status, $bucket, $revision]) {
            $this->patchJson('/orders/'.$order->id.'/workflow-status', [
                'workflow_status' => $status, 'expected_workflow_revision' => $revision,
            ])->assertOk()
                ->assertJsonPath('target_url', '/logistics/oversea/us-ny?view='.$bucket.'&global_grid=1');
            $this->get('/logistics/oversea/us-ny?view='.$bucket)
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1));
            if ($bucket !== 'pending') {
                $this->get('/logistics/oversea/us-ny?view=pending')
                    ->assertOk()->assertInertia(fn (Assert $page) => $page
                    ->where('rows.total', 0));
            }
        }
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $warehouses['US-NY']->id,
            'shipment_status' => 'pending',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'routing_warehouse_code' => 'US-NY',
            'workflow_status' => 'sending',
        ]);
    }

    public function test_warehouse_and_exception_state_route_to_real_domestic_and_tingon_buckets(): void
    {
        [$order, $actor] = $this->fixture();
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'exception', 'expected_workflow_revision' => 0,
        ])->assertOk();
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'FACTORY', 'expected_routing_revision' => 0,
        ])->assertOk()->assertJsonPath('target_url', '/logistics/china?view=exceptions&global_grid=1');
        $this->get('/logistics/china?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'TINGON', 'expected_routing_revision' => 1,
        ])->assertOk()->assertJsonPath('target_url', '/logistics/tingon?view=exceptions');
        $this->get('/logistics/tingon?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('orders.total', 1));
        $this->get('/logistics/china?view=exceptions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));
        $this->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'out_of_stock', 'expected_workflow_revision' => 1,
        ])->assertOk()->assertJsonPath('target_url', '/logistics/tingon?view=stockout');
        $this->get('/logistics/tingon?view=stockout')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('orders.total', 1));
        $this->patchJson('/orders/'.$order->id.'/workflow-status', [
            'workflow_status' => 'pending_allocation', 'expected_workflow_revision' => 2,
        ])->assertOk()->assertJsonPath('target_url', '/logistics/wait-stock?global_grid=1');
        $this->get('/logistics/tingon?view=stockout')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('orders.total', 0));
    }

    public function test_same_route_repairs_legacy_mismatch_and_restores_domestic_pending(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->forceFill(['routing_warehouse_code' => 'FACTORY', 'routing_revision' => 1])->save();
        $order->shipment()->create([
            'warehouse_id' => $warehouses['US-SM']->id, 'shipment_status' => 'pending',
        ]);
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'FACTORY', 'expected_routing_revision' => 1,
        ])->assertOk()->assertJsonPath('routing_warehouse.revision', 2);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $warehouses['FACTORY']->id,
            'shipment_status' => 'pending',
        ]);
        $this->get('/logistics/china?view=pending')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
        $this->assertDatabaseHas('order_warehouse_route_histories', [
            'order_id' => $order->id, 'from_code' => 'FACTORY', 'to_code' => 'FACTORY', 'revision' => 2,
        ]);
    }

    public function test_reassign_one_leg_updates_allocation_and_invalidates_prior_overseas_approval(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->shipment()->create([
            'warehouse_id' => $warehouses['US-SM']->id, 'shipment_status' => 'pending',
            'carrier' => 'MyCarrier', 'service' => 'Custom', 'carrier_selection_source' => 'manual',
        ]);
        $order->fulfillmentAllocation()->create([
            'status' => 'submitted', 'decision_source' => 'manual',
            'plan_snapshot' => [
                'is_split' => false, 'plan_type' => 'single',
                'segments' => [['source_code' => 'US-SM', 'warehouse_id' => $warehouses['US-SM']->id,
                    'warehouse_name' => 'Old', 'procurement_required' => false, 'items' => []]],
                'derived_orders' => [['order_id' => $order->id, 'warehouse_id' => $warehouses['US-SM']->id]],
            ],
            'manual_assignments' => [['order_item_id' => 91, 'source_code' => 'US-SM']],
        ]);
        $order->overseaWarehouseReview()->create([
            'status' => 'approved', 'progress' => 'sending_pending',
            'submitted_warehouse_id' => $warehouses['US-SM']->id,
            'reviewed_warehouse_id' => $warehouses['US-SM']->id,
            'reviewed_by' => $actor->id, 'reviewed_at' => now(),
        ]);

        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-NY', 'expected_routing_revision' => 0,
        ])->assertOk();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $warehouses['US-NY']->id,
            'carrier' => 'USPS', 'service' => 'USPS Priority Mail', 'carrier_selection_source' => 'automatic',
        ]);
        $allocation = $order->fresh()->fulfillmentAllocation;
        self::assertSame('US-NY', $allocation->plan_snapshot['segments'][0]['source_code']);
        self::assertSame($warehouses['US-NY']->id, $allocation->plan_snapshot['segments'][0]['warehouse_id']);
        self::assertSame('US-NY', $allocation->manual_assignments[0]['source_code']);
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id, 'status' => 'pending',
            'submitted_warehouse_id' => $warehouses['US-NY']->id,
            'reviewed_warehouse_id' => null,
        ]);
    }

    public function test_pending_shipment_with_tracking_cannot_be_rerouted(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $order->shipment()->create([
            'warehouse_id' => $warehouses['US-SM']->id,
            'shipment_status' => 'pending', 'tracking_number' => 'EXTERNAL123',
        ]);
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'FACTORY', 'expected_routing_revision' => 0,
        ])->assertStatus(409);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'warehouse_id' => $warehouses['US-SM']->id,
            'tracking_number' => 'EXTERNAL123',
        ]);
        $this->assertDatabaseCount('order_warehouse_route_histories', 0);
    }

    public function test_split_order_cannot_be_rerouted_from_order_dropdown(): void
    {
        [$order, $actor, $warehouses] = $this->fixture();
        $child = Order::query()->create([
            'erp_order_id' => 'CHILD-'.uniqid(), 'internal_order_number' => 'CHILD-'.uniqid(),
            'external_order_number' => 'CHILD-'.uniqid(),
            'source_type' => 'manual', 'order_kind' => 'customer', 'order_status' => 'pending_shipment',
            'order_date' => '2026-11-17', 'fulfillment_parent_id' => $order->id, 'fulfillment_role' => 'original',
        ]);
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'FACTORY', 'expected_routing_revision' => 0,
        ])->assertStatus(409);
        $this->assertDatabaseMissing('shipments', ['order_id' => $order->id]);
    }

    public function test_version_permissions_bad_options_and_archived_routes_are_rejected_without_mutation(): void
    {
        [$order, $actor] = $this->fixture();
        $viewer = User::factory()->create(['is_active' => true]);
        $this->actingAs($viewer)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-SM', 'expected_routing_revision' => 0,
        ])->assertForbidden();
        $this->actingAs($actor)->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => '007', 'expected_routing_revision' => 0,
        ])->assertStatus(422);
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-SM', 'expected_routing_revision' => 1,
        ])->assertStatus(409);
        $this->assertDatabaseCount('order_warehouse_route_histories', 0);
        $order->forceFill(['archived_at' => now()])->save();
        $this->patchJson('/orders/'.$order->id.'/warehouse-route', [
            'warehouse_code' => 'US-SM', 'expected_routing_revision' => 0,
        ])->assertStatus(409);
    }
}
