<?php

namespace Tests\Feature\Logistics;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Audit\Infrastructure\Models\AuditRecord;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\Domestic\DomesticDispatchEligibility;
use App\Modules\Logistics\Application\Email\ShippingEmailCenter;
use App\Modules\Logistics\Application\Email\ShippingNoticeTemplate;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Application\OrderWorkflowStatusPolicy;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class DomesticInlineTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
    }

    public function test_approved_domestic_row_saves_tracking_as_draft_then_explicitly_confirms_shipping(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(true);
        $draftUrl = '/logistics/china/orders/'.$order->id.'/tracking-draft';
        $shipUrl = '/logistics/china/orders/'.$order->id.'/quick-ship';

        $this->actingAs($actor)->get('/logistics/china?view=pending')->assertOk()->assertInertia(
            fn ($page) => $page->where('canOperate', true)->where('rows.total', 1)
                ->where('rows.data.0.review_status', 'approved')
        );

        $this->actingAs($actor)->post($draftUrl, ['tracking_number' => '4PX0123456789'])
            ->assertRedirect();
        self::assertSame('pending_shipment', $order->fresh()->order_status->value);
        self::assertSame('pending', $order->fresh()->shipment->shipment_status);
        self::assertSame('4PX0123456789', $order->fresh()->shipment->tracking_number);
        self::assertNull($order->fresh()->shipment->shipped_at);
        self::assertNull($order->manualSync()->first());

        $this->actingAs($actor)->post($shipUrl, ['tracking_number' => '4PX0123456789'])
            ->assertRedirect();
        self::assertSame('shipped', $order->fresh()->order_status->value);
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        self::assertSame('4PX0123456789', $order->fresh()->shipment->tracking_number);
        self::assertNotNull($order->fresh()->shipment->shipped_at);
        $this->actingAs($actor)->get('/logistics/china?view=pending')->assertInertia(
            fn ($page) => $page->where('rows.total', 0)
        );
        $this->actingAs($actor)->get('/logistics/china?view=today')->assertInertia(
            fn ($page) => $page->where('rows.total', 1)
        );
    }

    public function test_explicit_tracking_save_is_first_notice_before_physical_confirmation_and_no_second_event(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(true);
        $order->address()->update(['email' => 'synthetic@example.test']);
        config(['shipping_email.enabled' => true, 'shipping_email.sender_identity_verified' => true, 'shipping_email.verified_senders'=>['shipping@beyourlover.com'], 'shipping_email.duplicate_channels_reviewed' => true, 'shipping_mail_transport.enabled' => true]);
        $center = app(ShippingEmailCenter::class);
        $center->save([...ShippingNoticeTemplate::defaults(), 'enabled' => false, 'scope_rules' => ['customer' => ['4px'], 'kol_fulfillment' => []]], $actor->id);
        $center->save([...ShippingNoticeTemplate::defaults(), 'enabled' => true], $actor->id);
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/tracking-draft', ['tracking_number' => '4PX0123456789'])->assertRedirect();
        self::assertSame('pending', $order->fresh()->shipment->shipment_status);
        self::assertSame(1, $center->materialize());
        self::assertSame('pending', DB::table('shipping_email_tasks')->value('status'), (string) DB::table('shipping_email_tasks')->value('result_code'));
        $this->post('/logistics/china/orders/'.$order->id.'/quick-ship', ['tracking_number' => '4PX0123456789'])->assertRedirect();
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        self::assertSame(0, $center->materialize());
        $this->assertDatabaseCount('shipping_email_tasks', 1);
    }

    public function test_prior_manual_tracking_save_while_off_is_not_historically_backfilled(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(true);
        $order->address()->update(['email' => 'synthetic@example.test']);
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/tracking-draft', ['tracking_number' => '4PX0123456789'])->assertRedirect();
        config(['shipping_email.enabled' => true, 'shipping_email.sender_identity_verified' => true, 'shipping_email.verified_senders'=>['shipping@beyourlover.com'], 'shipping_email.duplicate_channels_reviewed' => true, 'shipping_mail_transport.enabled' => true]);
        $center = app(ShippingEmailCenter::class);
        $center->save([...ShippingNoticeTemplate::defaults(), 'enabled' => false, 'scope_rules' => ['customer' => ['4px'], 'kol_fulfillment' => []]], $actor->id);
        $center->save([...ShippingNoticeTemplate::defaults(), 'enabled' => true], $actor->id);
        $this->post('/logistics/china/orders/'.$order->id.'/quick-ship', ['tracking_number' => '4PX0123456789'])->assertRedirect();
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        self::assertSame(0, $center->materialize());
        $this->assertDatabaseCount('shipping_email_tasks', 0);
    }

    public function test_stale_allocation_freeze_does_not_block_tracking_draft_or_confirmed_shipment(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $order = $this->factoryOrder(true);
        $order->forceFill(['allocation_frozen' => true, 'workflow_status' => 'sending'])->save();
        $url = '/logistics/china/orders/'.$order->id.'/tracking-draft';
        $this->actingAs($viewer)->post($url, ['tracking_number' => 'STALE-FREEZE-1'])->assertForbidden();
        self::assertTrue($order->fresh()->allocation_frozen);
        $this->actingAs($actor)->post($url, ['tracking_number' => 'STALE-FREEZE-1'])->assertRedirect();
        $fresh = $order->fresh();
        self::assertFalse($fresh->allocation_frozen);
        self::assertSame('STALE-FREEZE-1', $fresh->shipment->tracking_number);
        self::assertSame('pending_shipment', $fresh->order_status->value);
        self::assertNull($fresh->shipment->shipped_at);
        self::assertNull($fresh->manualSync()->first());
        $this->assertDatabaseHas('audit_records', [
            'entity_id' => (string) $order->id, 'action' => 'order.allocation_unfrozen',
            'actor_id' => $actor->id,
        ]);

        $fresh->forceFill(['allocation_frozen' => true])->save();
        $this->post('/logistics/china/orders/'.$order->id.'/quick-ship', [
            'tracking_number' => 'STALE-FREEZE-1',
        ])->assertRedirect();
        self::assertFalse($order->fresh()->allocation_frozen);
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
    }

    public function test_actual_pending_allocation_freeze_cannot_be_released_by_tracking(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(true);
        $order->forceFill(['allocation_frozen' => true, 'workflow_status' => 'pending_allocation'])->save();
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/tracking-draft', [
            'tracking_number' => 'REAL-FREEZE-BLOCKED',
        ])->assertConflict();
        self::assertTrue($order->fresh()->allocation_frozen);
        self::assertNull($order->fresh()->shipment->tracking_number);
    }

    public function test_woocommerce_factory_quick_ship_stages_outbox_without_immediate_network(): void
    {
        $gateway = Mockery::mock(WooCommerceTrackingGateway::class);
        $gateway->shouldReceive('descriptor')->andReturn([
            'configured' => true, 'connection_key' => 'shop-domestic',
        ]);
        $gateway->shouldNotReceive('syncTracking');
        $gateway->shouldNotReceive('syncOrderStatus');
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);

        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(true);
        $order->update(['source_type' => 'woocommerce']);
        $order->items()->update(['woocommerce_line_item_id' => 54321]);
        $order->externalReferences()->create([
            'provider' => 'woocommerce',
            'connection_key' => 'shop-domestic',
            'reference' => '987654',
            'provider_modified_at' => now(),
        ]);
        $order->financials()->create([
            'currency' => 'USD',
            'provider' => 'woocommerce',
            'provider_reference' => '987654',
            'provider_order_status' => 'processing',
            'provider_modified_at' => now(),
            'paid_at' => now(),
            'provider_order_total' => '10.00',
            'revenue_provenance' => 'provider_import',
            'completeness_status' => 'INCOMPLETE',
        ]);

        $this->actingAs($actor)
            ->post('/logistics/china/orders/'.$order->id.'/quick-ship', [
                'tracking_number' => '4PX-PERIODIC-1',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', '已确认 ERP 发货，官网物流由同步模块每 30 分钟处理，请查看同步状态。');

        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        $this->assertDatabaseHas('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
            'aggregate_id' => (string) $order->fresh()->shipment->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);
        $this->assertDatabaseHas('manual_syncs', [
            'order_id' => $order->id,
            'website_sync_status' => 'pending',
        ]);
    }

    public function test_country_default_route_is_ready_but_invalid_manual_service_is_blocked(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $order = $this->factoryOrder(true);
        $order->shipment()->update([
            'carrier_selection_source' => 'automatic',
            'carrier' => '4PX',
            'service' => 'SD经济挂号-带电',
        ]);
        $route = '/logistics/china/orders/'.$order->id.'/carrier-service';
        $ship = '/logistics/china/orders/'.$order->id.'/quick-ship';

        $this->actingAs($operator)->get('/logistics/china?view=pending')
            ->assertInertia(fn ($page) => $page
                ->where('rows.data.0.carrier_selection_source', 'automatic')
                ->where('rows.data.0.carrier_ready', true)
                ->has('carrierOptions'));
        $this->actingAs($viewer)->post($route, [
            'carrier' => '4PX', 'service' => 'SD经济挂号-带电',
        ])->assertForbidden();
        self::assertSame('automatic', $order->fresh()->shipment->carrier_selection_source);
        $this->actingAs($operator)->post($route, [
            'carrier' => '4PX', 'service' => 'NOT-A-REAL-SERVICE',
        ])->assertStatus(422);
        self::assertSame('automatic', $order->fresh()->shipment->carrier_selection_source);

        $this->actingAs($operator)->post($route, [
            'carrier' => '4PX', 'service' => 'SD经济挂号-带电',
        ])->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'carrier' => '4PX', 'service' => 'SD经济挂号-带电',
            'carrier_selection_source' => 'manual', 'shipment_status' => 'pending',
        ]);
        $this->actingAs($operator)->get('/logistics/china?view=pending')->assertInertia(
            fn ($page) => $page->where('rows.data.0.carrier', '4PX')
                ->where('rows.data.0.service', 'SD经济挂号-带电')
                ->where('rows.data.0.carrier_selection_source', 'manual'),
        );
        $this->actingAs($operator)->post($ship, ['tracking_number' => '4PX-CONFIRMED'])
            ->assertRedirect();
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        $auto = $this->factoryOrder(true);
        $auto->shipment()->update(['carrier_selection_source' => 'automatic']);
        $this->actingAs($operator)->post('/logistics/china/orders/'.$auto->id.'/quick-ship', [
            'tracking_number' => '4PX-AUTO-READY',
        ])->assertRedirect();
        self::assertSame('shipped', $auto->fresh()->shipment->shipment_status);
    }

    public function test_factory_warehouse_only_draft_never_infers_a_provider_or_service(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(true);
        $order->shipment()->update([
            'carrier' => null, 'service' => null, 'carrier_service_id' => null, 'carrier_selection_source' => null,
        ]);
        app(ShipmentService::class)
            ->saveDraft($order->fresh(), ['warehouse_id' => $order->shipment->warehouse_id], $actor);
        $shipment = $order->fresh()->shipment;
        self::assertNull($shipment->carrier);
        self::assertNull($shipment->service);
        self::assertNull($shipment->carrier_selection_source);
    }

    public function test_unreviewed_factory_order_stays_in_kaven_queue_but_can_ship_directly(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(false);
        self::assertFalse($order->operationalMarkers()->where('marker', 'domestic_reviewed')->exists());

        $this->actingAs($actor)->get('/logistics/china?view=review')->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows.total', 1)
                ->where('rows.data.0.review_status', 'pending'));
        $this->actingAs($actor)->get('/logistics/china?view=pending')->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows.total', 1)
                ->where('rows.data.0.review_status', 'pending')
                ->where('canOperate', true));

        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/carrier-service', [
            'carrier' => '4PX', 'service' => 'SD经济挂号-带电',
        ])->assertRedirect();
        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/tracking-draft', [
            'tracking_number' => '4PX-UNREVIEWED-READY',
        ])->assertRedirect();
        self::assertSame('pending', $order->fresh()->shipment->shipment_status);

        $this->actingAs($actor)->post('/logistics/china/orders/'.$order->id.'/quick-ship', [
            'tracking_number' => '4PX-UNREVIEWED-READY',
        ])->assertRedirect();
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        self::assertSame('4PX-UNREVIEWED-READY', $order->fresh()->shipment->tracking_number);
        self::assertFalse($order->operationalMarkers()->where('marker', 'domestic_reviewed')->exists());
        $this->actingAs($actor)->get('/logistics/china?view=review')->assertInertia(
            fn ($page) => $page->where('rows.total', 0)
        );
    }

    public function test_confirmed_domestic_stockout_risk_permits_local_tracking_and_actual_shipment(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['logistics.view']);
        $order = $this->factoryOrder(true);
        $order->forceFill(['workflow_status' => 'out_of_stock'])->save();
        $order->operationalMarkers()->create(['marker' => 'domestic_stockout', 'marked_at' => now()]);
        $draft = '/logistics/china/orders/'.$order->id.'/tracking-draft';
        $ship = '/logistics/china/orders/'.$order->id.'/quick-ship';
        $data = ['tracking_number' => 'REAL-DISPATCH-001'];
        $this->actingAs($viewer)->postJson($draft, $data)->assertForbidden();
        $token = $this->actingAs($actor)->postJson($draft, $data)->assertConflict()
            ->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
        self::assertNull($order->fresh()->shipment->tracking_number);
        $this->postJson($draft, ['tracking_number' => 'OTHER-TRACK', 'risk_confirmation' => $token])->assertConflict();
        $this->postJson($draft, $data + ['risk_confirmation' => $token])->assertOk()->assertJsonPath('status', 'saved');
        self::assertSame('pending', $order->fresh()->shipment->shipment_status);
        self::assertSame('out_of_stock', $order->fresh()->workflow_status);
        $shipToken = $this->postJson($ship, $data + ['risk_confirmation' => $token])->assertConflict()
            ->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
        self::assertSame('pending', $order->fresh()->shipment->shipment_status);
        $this->postJson($ship, $data + ['risk_confirmation' => $shipToken])->assertOk()->assertJsonPath('status', 'shipped');
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        self::assertSame($data['tracking_number'], $order->fresh()->shipment->tracking_number);
        self::assertFalse($order->operationalMarkers()->where('marker', 'domestic_stockout')->exists());
        $this->assertDatabaseHas('audit_records', ['action' => 'logistics.manual_business_risk_confirmed', 'entity_id' => (string) $order->id, 'actor_id' => $actor->id]);
    }

    public function test_stockout_still_cannot_save_or_ship(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(true);
        $order->forceFill(['workflow_status' => 'out_of_stock'])->save();
        $order->operationalMarkers()->create(['marker' => 'domestic_stockout', 'marked_at' => now()]);

        $this->actingAs($actor)
            ->post('/logistics/china/orders/'.$order->id.'/tracking-draft', ['tracking_number' => 'TRACKME'])
            ->assertSessionHasErrors('tracking_number');
        $this->actingAs($actor)
            ->post('/logistics/china/orders/'.$order->id.'/quick-ship', ['tracking_number' => 'TRACKME'])
            ->assertSessionHasErrors('tracking_number');
        self::assertNull($order->fresh()->shipment->tracking_number);
        self::assertSame('pending', $order->fresh()->shipment->shipment_status);
    }

    public function test_readonly_permissions_and_validation_block_tracking_mutation(): void
    {
        $order = $this->factoryOrder(true);
        $url = '/logistics/china/orders/'.$order->id.'/tracking-draft';
        $ship = '/logistics/china/orders/'.$order->id.'/quick-ship';
        $this->post($url, ['tracking_number' => 'ABC123'])->assertRedirect('/login');
        $viewer = $this->userWith(['logistics.view']);
        $this->actingAs($viewer)->post($url, ['tracking_number' => 'ABC123'])->assertForbidden();
        $this->actingAs($viewer)->post($ship, ['tracking_number' => 'ABC123'])->assertForbidden();
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $this->actingAs($actor)->post($ship, ['tracking_number' => ''])->assertSessionHasErrors('tracking_number');
        $this->actingAs($actor)->post($url, ['tracking_number' => '中文备注 含空格'])->assertSessionHasErrors('tracking_number');
        $records = AuditRecord::query()
            ->where('action', 'order.operation_not_completed')
            ->where('entity_type', Order::class)->where('entity_id', (string) $order->id)->get();
        self::assertCount(2, $records);
        self::assertSame([$actor->id], $records->pluck('actor_id')->unique()->values()->all());
        self::assertSame([422], $records->map(fn ($record) => $record->after['http_status'])->unique()->values()->all());
        self::assertSame(['not_completed'], $records->map(fn ($record) => $record->after['outcome'])->unique()->values()->all());

        self::assertNull($order->fresh()->shipment->tracking_number);
        self::assertSame('pending', $order->fresh()->shipment->shipment_status);
    }

    public function test_approved_split_child_can_be_confirmed_without_shipping_the_original_parent(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $parent = $this->factoryOrder(false);
        $parent->shipment()->delete();
        $child = $this->factoryOrder(true);
        $child->forceFill([
            'order_kind' => 'fulfillment_derived',
            'fulfillment_parent_id' => $parent->id,
            'fulfillment_role' => 'original',
            'fulfillment_suffix' => 'A',
        ])->save();

        $this->actingAs($actor)->post('/logistics/china/orders/'.$child->id.'/quick-ship', [
            'tracking_number' => '4PX-SPLIT-CHILD-1',
        ])->assertRedirect();

        self::assertSame('shipped', $child->fresh()->shipment->shipment_status);
        self::assertSame('4PX-SPLIT-CHILD-1', $child->fresh()->shipment->tracking_number);
        self::assertNotEquals('shipped', $parent->fresh()->order_status->value);
    }

    /**
     * Regression fixture from Production order 8255 (only synthetic IDs and SQLite).
     * A split child is allocated to FACTORY and pending shipment, while its parent
     * is still in the staff queue pending_allocation. Parent queue state alone
     * must not block the already-allocated child's physical dispatch.
     */
    public function test_8255_simulated_allocated_domestic_child_can_ship_despite_parent_pending_allocation(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $parent = $this->factoryOrder(false);
        $parent->shipment()->delete();
        $parent->forceFill(['workflow_status' => 'pending_allocation'])->save();

        $child = $this->factoryOrder(true);
        $child->forceFill([
            'erp_order_id' => '007-1115-c42445B',
            'order_kind' => 'fulfillment_derived',
            'fulfillment_parent_id' => $parent->id,
            'fulfillment_role' => 'original',
            'fulfillment_suffix' => 'B',
            'routing_warehouse_code' => 'FACTORY',
            'workflow_status' => 'sending',
        ])->save();
        $child->shipment()->update([
            'tracking_number' => '4PX3003428844833CN',
            'warehouse_selection_source' => 'allocation',
        ]);

        $this->actingAs($actor)->post('/logistics/china/orders/'.$child->id.'/quick-ship', [
            'tracking_number' => '4PX3003428844833CN',
        ])->assertRedirect();

        self::assertSame('shipped', $child->fresh()->order_status->value);
        self::assertSame('shipped', $child->fresh()->shipment->shipment_status);
        self::assertSame('4PX3003428844833CN', $child->fresh()->shipment->tracking_number);
        self::assertSame('pending_allocation', $parent->fresh()->workflow_status);
    }

    public function test_domestic_child_parent_exception_still_blocks_confirm_shipping(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $parent = $this->factoryOrder(false);
        $parent->shipment()->delete();
        $parent->forceFill(['workflow_status' => 'exception'])->save();
        $child = $this->factoryOrder(true);
        $child->forceFill([
            'order_kind' => 'fulfillment_derived',
            'fulfillment_parent_id' => $parent->id,
            'fulfillment_role' => 'original',
            'fulfillment_suffix' => 'B',
            'routing_warehouse_code' => 'FACTORY',
            'workflow_status' => 'sending',
        ])->save();
        $this->actingAs($actor)->post('/logistics/china/orders/'.$child->id.'/quick-ship', [
            'tracking_number' => '4PX-PARENT-EXCEPTION',
        ])->assertStatus(409);
        self::assertSame('pending', $child->fresh()->shipment->shipment_status);
    }

    public function test_confirmed_parent_stockout_does_not_modify_the_parent_or_other_child(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $parent = $this->factoryOrder(false);
        $parent->shipment()->delete();
        $parent->forceFill(['workflow_status' => 'out_of_stock'])->save();
        $children = [];
        foreach (['A', 'B'] as $suffix) {
            $child = $this->factoryOrder(true);
            $child->forceFill([
                'order_kind' => 'fulfillment_derived',
                'fulfillment_parent_id' => $parent->id,
                'fulfillment_role' => 'original',
                'fulfillment_suffix' => $suffix,
                'routing_warehouse_code' => 'FACTORY',
            ])->save();
            $children[] = $child;
        }
        [$child, $sibling] = $children;
        $url = '/logistics/china/orders/'.$child->id.'/quick-ship';
        $data = ['tracking_number' => 'ACTUAL-CHILD-001'];
        $confirmation = $this->actingAs($actor)->postJson($url, $data)->assertConflict()
            ->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
        $this->postJson('/logistics/china/orders/'.$sibling->id.'/quick-ship', $data + ['risk_confirmation' => $confirmation])->assertConflict();
        $this->postJson($url, $data + ['risk_confirmation' => $confirmation])->assertOk()->assertJsonPath('status', 'shipped');
        self::assertSame('shipped', $child->fresh()->shipment->shipment_status);
        self::assertSame('pending', $sibling->fresh()->shipment->shipment_status);
        self::assertSame('out_of_stock', $parent->fresh()->workflow_status);
    }

    public function test_domestic_child_parent_stockout_still_blocks_confirm_shipping(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $parent = $this->factoryOrder(false);
        $parent->shipment()->delete();
        $parent->forceFill(['workflow_status' => 'out_of_stock'])->save();
        $child = $this->factoryOrder(true);
        $child->forceFill([
            'order_kind' => 'fulfillment_derived',
            'fulfillment_parent_id' => $parent->id,
            'fulfillment_role' => 'original',
            'fulfillment_suffix' => 'B',
            'routing_warehouse_code' => 'FACTORY',
        ])->save();
        $this->actingAs($actor)->post('/logistics/china/orders/'.$child->id.'/quick-ship', [
            'tracking_number' => '4PX-PARENT-STOCKOUT',
        ])->assertStatus(409);
        self::assertSame('pending', $child->fresh()->shipment->shipment_status);
    }

    public function test_domestic_child_own_pending_allocation_still_blocks_confirm_shipping(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $parent = $this->factoryOrder(false);
        $parent->shipment()->delete();
        $parent->forceFill(['workflow_status' => 'pending_allocation'])->save();
        $child = $this->factoryOrder(true);
        $child->forceFill([
            'order_kind' => 'fulfillment_derived',
            'fulfillment_parent_id' => $parent->id,
            'fulfillment_role' => 'original',
            'fulfillment_suffix' => 'B',
            'routing_warehouse_code' => 'FACTORY',
            'workflow_status' => 'pending_allocation',
        ])->save();
        $this->actingAs($actor)->post('/logistics/china/orders/'.$child->id.'/quick-ship', [
            'tracking_number' => '4PX-CHILD-NOT-ALLOCATED',
        ])->assertStatus(409);
        self::assertSame('pending', $child->fresh()->shipment->shipment_status);
    }

    public function test_cross_warehouse_and_duplicate_tracking_are_rejected(): void
    {
        $actor = $this->userWith(['logistics.view', 'logistics.operate']);
        $first = $this->factoryOrder(true);
        $second = $this->factoryOrder(true);
        $this->actingAs($actor)->post('/logistics/china/orders/'.$first->id.'/tracking-draft', [
            'tracking_number' => '4PX-DUPLICATE',
        ])->assertRedirect();
        $this->actingAs($actor)->post('/logistics/china/orders/'.$second->id.'/quick-ship', [
            'tracking_number' => '4PX-DUPLICATE',
        ])->assertSessionHasErrors('tracking_number');
        self::assertSame('pending', $second->fresh()->shipment->shipment_status);

        $second->shipment()->update(['warehouse_id' => Warehouse::where('code', 'US-LA')->firstOrFail()->id]);
        $this->actingAs($actor)->post('/logistics/china/orders/'.$second->id.'/tracking-draft', [
            'tracking_number' => 'NEW0123',
        ])->assertStatus(409);
        self::assertNull($second->fresh()->shipment->tracking_number);
    }

    public function test_missing_info_is_only_selectable_on_approved_domestic_pending_orders(): void
    {
        $actor = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(false);
        $url = '/orders/'.$order->id.'/workflow-status';
        $this->actingAs($actor)->patchJson($url, ['workflow_status' => 'missing_info', 'expected_workflow_revision' => 0])->assertStatus(409);
        $this->actingAs($actor)->patchJson($url, ['workflow_status' => 'domestic_hold_tracking_stockout', 'expected_workflow_revision' => 0])->assertStatus(409);
        $this->assertNull($order->fresh()->workflow_status);
        $policy = app(OrderWorkflowStatusPolicy::class)->for($order->fresh(), $actor);
        self::assertFalse(collect($policy['options'])->firstWhere('code', 'missing_info')['mutable']);
        self::assertNull(collect($policy['options'])->firstWhere('code', 'domestic_hold_missing_info'));
    }

    public function test_domestic_shipping_hold_and_resume_preserve_physical_state(): void
    {
        $actor = $this->userWith(['orders.view', 'logistics.view', 'logistics.operate']);
        $order = $this->factoryOrder(true);
        $url = '/orders/'.$order->id.'/workflow-status';
        $this->actingAs($actor)->patchJson($url, [
            'workflow_status' => 'missing_info', 'expected_workflow_revision' => 0,
        ])->assertOk();
        self::assertSame('missing_info', $order->fresh()->workflow_status);
        self::assertFalse(app(DomesticDispatchEligibility::class)->allows($order->fresh()));
        $this->get('/logistics/china?view=today')->assertInertia(fn ($page) => $page->where('rows.total', 0));
        $this->get('/logistics/china?view=exceptions')->assertInertia(fn ($page) => $page->where('rows.total', 0));
        $this->get('/logistics/china?view=all')->assertInertia(fn ($page) => $page->where('rows.total', 1));
        $viewer = $this->userWith(['orders.view', 'logistics.view']);
        $this->actingAs($viewer)->patchJson($url, ['workflow_status' => 'resume_domestic_hold', 'expected_workflow_revision' => 1])->assertForbidden();
        $this->actingAs($actor);
        $this->get('/logistics/china?view=frozen')->assertOk()->assertInertia(
            fn ($page) => $page->where('rows.total', 1)->where('rows.data.0.order_id', $order->id)
        );
        $this->get('/logistics/china?view=pending')->assertInertia(fn ($page) => $page->where('rows.total', 0));
        $order->fresh()->forceFill(['workflow_status' => 'domestic_hold_missing_info'])->save();
        $this->get('/logistics/china?view=frozen&status=missing_info')->assertOk()->assertInertia(
            fn ($page) => $page->where('rows.total', 1)->where('rows.data.0.workflow_status_projection.code', 'missing_info')
        );
        $this->patchJson($url, ['workflow_status' => 'domestic_hold_missing_info', 'expected_workflow_revision' => 1])->assertStatus(422);
        $service = app(OrderService::class);
        self::assertSame(1, $service->list(['workflow_status' => 'missing_info', 'order_kind' => 'customer'])->total());
        self::assertSame(1, $service->list(['oms_grid_columns' => ['grid_status' => '信息缺失'], 'order_kind' => 'customer'])->total());
        $editor = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate']);
        $this->actingAs($editor)->deleteJson('/orders/'.$order->id.'/auxiliary-status/missing_info', ['expected_workflow_revision' => 1])->assertStatus(422);
        self::assertSame('domestic_hold_missing_info', $order->fresh()->workflow_status);
        $this->actingAs($actor);
        $this->post('/logistics/china/orders/'.$order->id.'/quick-ship', [
            'tracking_number' => '4PX-FROZEN-TEST',
        ])->assertSessionHasErrors('tracking_number');
        self::assertNull($order->fresh()->shipment->shipped_at);
        self::assertSame('pending_shipment', $order->fresh()->order_status->value);
        $this->patchJson($url, ['workflow_status' => 'resume_domestic_hold', 'expected_workflow_revision' => 0])->assertStatus(409);
        $this->patchJson($url, ['workflow_status' => 'sending', 'expected_workflow_revision' => 1])->assertStatus(409);
        $this->patchJson($url, ['workflow_status' => 'resume_domestic_hold', 'expected_workflow_revision' => 1])->assertOk();
        self::assertSame('sending', $order->fresh()->workflow_status);
        $this->get('/logistics/china?view=frozen')->assertInertia(fn ($page) => $page->where('rows.total', 0));
        $this->get('/logistics/china?view=pending')->assertInertia(fn ($page) => $page->where('rows.total', 1));
        $this->post('/logistics/china/orders/'.$order->id.'/tracking-draft', [
            'tracking_number' => '4PX-HELD-DRAFT',
        ])->assertRedirect();
        $this->patchJson($url, ['workflow_status' => 'domestic_hold_tracking_stockout', 'expected_workflow_revision' => 2])->assertOk();
        $this->patchJson($url, ['workflow_status' => 'resume_domestic_hold', 'expected_workflow_revision' => 3])->assertOk();
        self::assertSame('4PX-HELD-DRAFT', $order->fresh()->shipment->tracking_number);
        self::assertSame('pending', $order->fresh()->shipment->shipment_status);
        self::assertNull($order->fresh()->shipment->shipped_at);
        self::assertNull($order->manualSync()->first());
        self::assertSame(4, $order->fresh()->workflow_revision);
        self::assertTrue($order->fresh()->operationalMarkers->contains('marker', 'domestic_reviewed'));
        $this->post('/logistics/china/orders/'.$order->id.'/quick-ship', [
            'tracking_number' => '4PX-HELD-DRAFT',
        ])->assertRedirect();
        $this->patchJson($url, ['workflow_status' => 'missing_info', 'expected_workflow_revision' => 4])->assertStatus(409);
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
    }

    public function test_every_order_kind_can_be_frozen_and_resumed_by_logistics_operators(): void
    {
        $liang = $this->userWith(['orders.view', 'logistics.view', 'logistics.operate']);
        $dede = $this->userWith(['orders.view', 'logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['orders.view', 'logistics.view']);
        foreach ([$liang, $dede] as $actor) {
            foreach (OrderKind::cases() as $kind) {
                $order = $this->factoryOrder(true);
                $order->forceFill(['order_kind' => $kind, 'workflow_status' => 'sending'])->save();
                $url = '/orders/'.$order->id.'/workflow-status';
                $policy = app(OrderWorkflowStatusPolicy::class);
                self::assertTrue(collect($policy->for($order->fresh(), $actor)['options'])->firstWhere('code', 'missing_info')['mutable']);
                $this->actingAs($viewer)->patchJson($url, [
                    'workflow_status' => 'missing_info', 'expected_workflow_revision' => 0,
                ])->assertForbidden();
                $this->actingAs($actor)->patchJson($url, [
                    'workflow_status' => 'missing_info', 'expected_workflow_revision' => 0,
                ])->assertOk();
                self::assertSame('missing_info', $order->fresh()->workflow_status);
                self::assertTrue(collect($policy->for($order->fresh(), $actor)['options'])->firstWhere('code', 'resume_domestic_hold')['mutable']);
                $this->get('/logistics/china?view=frozen')->assertInertia(fn ($page) => $page
                    ->where('rows.total', 1)->where('rows.data.0.order_id', $order->id)
                    ->where('rows.data.0.workflow_status_projection.code', 'missing_info'));
                self::assertFalse(app(DomesticDispatchEligibility::class)->allows($order->fresh()));
                $this->patchJson($url, ['workflow_status' => 'resume_domestic_hold', 'expected_workflow_revision' => 1])->assertOk();
                self::assertNull($order->fresh()->shipment->tracking_number);
                self::assertTrue(collect($policy->for($order->fresh(), $actor)['options'])->firstWhere('code', 'domestic_hold_tracking_stockout')['mutable']);
                $this->patchJson($url, ['workflow_status' => 'domestic_hold_tracking_stockout', 'expected_workflow_revision' => 2])->assertOk();
                $this->get('/logistics/china?view=frozen')->assertInertia(fn ($page) => $page
                    ->where('rows.total', 1)->where('rows.data.0.order_id', $order->id)
                    ->where('rows.data.0.workflow_status_projection.code', 'domestic_hold_tracking_stockout')
                    ->where('rows.data.0.workflow_status_projection.zh', '待发-缺货'));
                self::assertFalse(app(DomesticDispatchEligibility::class)->allows($order->fresh()));
                self::assertNull($order->fresh()->shipment->tracking_number);
                $this->patchJson($url, ['workflow_status' => 'resume_domestic_hold', 'expected_workflow_revision' => 3])->assertOk();
                $order->shipment()->update(['tracking_number' => 'HOLD-'.$order->id]);
                $this->patchJson($url, ['workflow_status' => 'domestic_hold_tracking_stockout', 'expected_workflow_revision' => 4])->assertOk();
                $this->patchJson($url, ['workflow_status' => 'resume_domestic_hold', 'expected_workflow_revision' => 5])->assertOk();
                self::assertSame('sending', $order->fresh()->workflow_status);
                self::assertSame('HOLD-'.$order->id, $order->fresh()->shipment->tracking_number);
                self::assertSame('pending_shipment', $order->fresh()->order_status->value);
                self::assertNull($order->fresh()->shipment->shipped_at);
                self::assertTrue($order->fresh()->operationalMarkers->contains('marker', 'domestic_reviewed'));
                $this->get('/logistics/china?view=frozen')->assertInertia(fn ($page) => $page->where('rows.total', 0));
            }
        }
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['key' => 'domestic-inline-'.uniqid(), 'label' => 'Domestic Inline Test']);
        foreach ($permissions as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function factoryOrder(bool $reviewed): Order
    {
        $order = Order::query()->create([
            'erp_order_id' => '007-UAT-'.uniqid(), 'internal_order_number' => 'INT-'.uniqid(),
            'source_type' => 'manual', 'order_kind' => 'customer', 'external_order_number' => 'EXT-'.uniqid(),
            'order_date' => '2026-11-03', 'order_status' => 'pending_shipment', 'currency' => 'USD',
        ]);
        $order->address()->create([
            'recipient_name' => 'Test Recipient', 'country' => 'US', 'province_state' => 'CA',
            'city' => 'Los Angeles', 'address_line_1' => '10 Test St', 'postal_code' => '90001', 'phone' => '1234567890',
        ]);
        $order->items()->create([
            'product_summary' => 'Test Product', 'sku' => 'MF414A', 'quantity' => 1, 'unit_price' => '10.00',
            'line_revenue' => '10.00',
        ]);
        $order->shipment()->create([
            'warehouse_id' => Warehouse::where('code', 'FACTORY')->firstOrFail()->id,
            'shipment_status' => 'pending', 'carrier' => '4PX', 'service' => 'SD经济挂号-带电',
            'warehouse_selection_source' => 'manual', 'carrier_selection_source' => 'manual',
        ]);
        if ($reviewed) {
            $order->operationalMarkers()->create(['marker' => 'domestic_reviewed', 'marked_at' => now()]);
        }

        return $order->fresh(['shipment', 'operationalMarkers']);
    }
}
