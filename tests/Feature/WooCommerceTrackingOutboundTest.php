<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingBatchInspector;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingGateway;
use App\Modules\Sync\Application\OrderSyncProgressSnapshot;
use App\Modules\Sync\Application\SyncOrchestrationService;
use App\Modules\Sync\Application\SyncOutboxService;
use App\Modules\Sync\Application\SyncOutboxWriteException;
use App\Modules\Sync\Application\WooCommerceOrderStatusUnsupportedException;
use App\Modules\Sync\Application\WooCommerceTrackingConflictException;
use App\Modules\Sync\Application\WooCommerceTrackingOutboundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

final class WooCommerceTrackingOutboundTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.woocommerce.url' => 'https://shop.test',
            'services.woocommerce.consumer_key' => 'ck_test',
            'services.woocommerce.consumer_secret' => 'cs_test',
            'services.woocommerce.connection_key' => 'shop-a',
        ]);
    }

    public function test_verified_tracking_completes_outbox_and_manual_sync_idempotently(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario();

        $first = app(WooCommerceTrackingOutboundService::class)->pushOne($order, $user);
        $second = app(WooCommerceTrackingOutboundService::class)->pushOne($order->fresh(), $user);

        $this->assertSame('completed', $first['status']);
        $this->assertSame('completed', $second['status']);
        $this->assertSame(1, $gateway->calls);
        $this->assertDatabaseCount('sync_outbox', 2);
        $this->assertSame(1, $gateway->statusCalls);
        $this->assertDatabaseHas('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
            'status' => 'completed',
            'attempts' => 1,
        ]);
        $this->assertDatabaseHas('manual_syncs', [
            'order_id' => $order->id,
            'website_sync_status' => 'completed',
        ]);
        $this->assertDatabaseHas('audit_records', [
            'action' => 'manual_sync.completed',
            'reason' => 'woocommerce_tracking_updated_automatically',
        ]);
    }

    public function test_overseas_completion_tracks_only_a_verified_bound_order_and_stops_if_refunded_locally(): void
    {
        config(['tracking_sync_v2.oversea_erp_completion_enabled'=>true]);
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario();
        $warehouse = \App\Modules\Inventory\Infrastructure\Models\Warehouse::where('code','DE')->firstOrFail();
        $order->shipment()->update(['warehouse_id'=>$warehouse->id]);
        $order->shipment()->firstOrFail()->overseaReview()->create([
            'status'=>'approved','reviewed_warehouse_id'=>$warehouse->id,'reviewed_at'=>now(),
        ]);
        app(\App\Modules\Logistics\Application\ShipmentAggregateStatusService::class)
            ->reconcile($order->fresh(),$user,promoteOversea:true);
        $this->assertDatabaseHas('orders',['id'=>$order->id,'order_status'=>'completed']);
        $service = app(WooCommerceTrackingOutboundService::class);
        $first = $service->pushOne($order->fresh(),$user);
        $second = $service->pushOne($order->fresh(),$user);
        $this->assertSame('completed',$first['order_status_sync']);
        $this->assertSame('completed',$second['order_status_sync']);
        $this->assertSame(1,$gateway->calls);
        $this->assertSame(1,$gateway->statusCalls);
        $this->assertDatabaseCount('sync_outbox',2);
        $order->forceFill(['workflow_status'=>'refunded'])->save();
        $result = app(\App\Modules\Sync\Application\WooCommerceOrderStatusOutboundService::class)->pushOne($order->fresh());
        $this->assertSame('conflict',$result['status']);
        try {
            $service->pushOne($order->fresh(),$user);
            self::fail('Protected order should not enqueue tracking');
        } catch (\DomainException $error) {
            $this->assertStringContainsString('受保护',$error->getMessage());
        }
        $this->assertSame(1,$gateway->calls);
        $this->assertSame(1,$gateway->statusCalls);
        $this->assertDatabaseCount('sync_outbox',2);
    }

    public function test_explicit_manual_rechecks_completed_outbox_and_restores_remote_processing(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario();
        app(WooCommerceTrackingOutboundService::class)->pushOne($order, $user);
        $gateway->currentStatus = 'processing';

        $verified = app(WooCommerceTrackingOutboundService::class)->pushOne($order->fresh(), $user, verifyRemote: true);
        $this->assertSame('completed', $verified['status']);
        $this->assertTrue($verified['remote_tracking_verified']);
        $this->assertTrue($verified['remote_status_written']);
        $this->assertSame('completed', $gateway->currentStatus);
        $this->assertSame(2, $gateway->calls);
        $this->assertSame(2, $gateway->statusCalls);
        $this->assertDatabaseCount('sync_outbox', 2);

        $again = app(WooCommerceTrackingOutboundService::class)->pushOne($order->fresh(), $user, verifyRemote: true);
        $this->assertSame('completed', $again['status']);
        $this->assertFalse($again['remote_status_written']);
        $this->assertDatabaseCount('sync_outbox', 2);
    }

    public function test_explicit_manual_does_not_override_refunded_remote_order(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [, $order] = $this->scenario();
        app(WooCommerceTrackingOutboundService::class)->pushOne($order, null);
        $gateway->currentStatus = 'refunded';
        $result = app(WooCommerceTrackingOutboundService::class)->pushOne($order->fresh(), null, verifyRemote: true);
        $this->assertSame('conflict', $result['status']);
        $this->assertSame(1, $gateway->calls);
        $this->assertSame(1, $gateway->statusCalls);
        $this->assertSame('refunded', $gateway->currentStatus);
    }

    public function test_manual_reverify_reports_tracking_conflict_without_claiming_success(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [, $order] = $this->scenario();
        app(WooCommerceTrackingOutboundService::class)->pushOne($order, null);
        $gateway->conflict = true;
        $result = app(WooCommerceTrackingOutboundService::class)->pushOne($order->fresh(), null, verifyRemote: true);
        $this->assertSame('conflict', $result['status']);
        $this->assertSame(1, $gateway->statusCalls);
    }

    public function test_manual_reverify_reports_remote_status_failure_without_claiming_success(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [, $order] = $this->scenario();
        app(WooCommerceTrackingOutboundService::class)->pushOne($order, null);
        $gateway->currentStatus = 'processing';
        $gateway->statusFail = true;
        $result = app(WooCommerceTrackingOutboundService::class)->pushOne($order->fresh(), null, verifyRemote: true);
        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseCount('sync_outbox', 2);
    }

    public function test_remote_conflict_is_terminal_and_never_completes_manual_sync(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $gateway->conflict = true;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [, $order] = $this->scenario();

        $result = app(WooCommerceTrackingOutboundService::class)->pushOne($order, null);

        $this->assertSame('conflict', $result['status']);
        $this->assertDatabaseHas('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
            'status' => 'failed',
            'last_error_code' => 'remote_tracking_conflict',
        ]);
        $this->assertDatabaseHas('manual_syncs', [
            'order_id' => $order->id,
            'website_sync_status' => 'pending',
        ]);
    }

    public function test_transient_failure_schedules_retry_and_does_not_call_gateway_again_before_backoff(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $gateway->fail = true;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [, $order] = $this->scenario();

        $first = app(WooCommerceTrackingOutboundService::class)->pushOne($order, null);
        $second = app(WooCommerceTrackingOutboundService::class)->pushOne($order->fresh(), null);

        $this->assertSame('retry_scheduled', $first['status']);
        $this->assertSame('retry_wait', $second['status']);
        $this->assertSame(1, $gateway->calls);
        $this->assertDatabaseHas('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
            'status' => 'pending',
            'attempts' => 1,
            'last_error_code' => 'woocommerce_tracking_write_failed',
        ]);
    }

    public function test_postnl_international_uses_official_slug_and_verifies_remote_tracking(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario(carrier: 'POSTNL international');
        $service = app(WooCommerceTrackingOutboundService::class);

        $this->assertSame('postnl-international', $service->describeOrder($order)['provider_slug']);
        $this->assertSame('completed', $service->pushOne($order, $user)['status']);
        $this->assertSame('postnl-international', $gateway->publishedPackages[7001][0]['provider']);
        $this->assertSame('completed', $gateway->currentStatus);
        $this->assertSame(1, $gateway->calls);
        $this->assertSame('completed', $service->pushOne($order->fresh(), $user)['status']);
        $this->assertSame(1, $gateway->calls);
    }

    public function test_unknown_carrier_uses_other_and_missing_line_item_identity_does_not_block_tracking(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario(carrier: 'Mystery Logistics');
        $order->items()->update(['woocommerce_line_item_id' => null]);

        $service = app(WooCommerceTrackingOutboundService::class);
        $this->assertSame('other', $service->describeOrder($order->fresh())['provider_slug']);
        $this->assertSame([], $service->describeOrder($order->fresh())['line_items']);
        $this->assertSame('completed', $service->pushOne($order->fresh(), $user)['status']);
        $this->assertSame('other', $gateway->publishedPackages[7001][0]['provider']);
        $shipmentId = $order->fresh()->shipment->id;
        $actual = app(\App\Modules\Logistics\Application\LogisticsTrackingListStatus::class)->forShipments([$shipmentId], true);
        $this->assertTrue($actual[$shipmentId]['verified_remote_tracking']);

    }

    public function test_manual_button_reconciles_legacy_metadata_only_intent_without_500_or_duplicate_outbox(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario();

        $intent = app(WooCommerceTrackingOutboundService::class)->describeOrder($order)['intent'];
        unset($intent['payload']['shipped_at_contract']);
        $old = app(SyncOutboxService::class)->enqueue($intent);

        $this->actingAs($user)
            ->post('/sync/orders/'.$order->id.'/tracking-outbound')
            ->assertRedirect()
            ->assertSessionHas('success', 'WooCommerce Tracking 已写回并验证');

        $this->assertSame(1, $gateway->calls);
        $this->assertDatabaseHas('sync_outbox', [
            'id' => $old->id,
            'status' => 'completed',
            'attempts' => 1,
        ]);
        $this->assertArrayNotHasKey('shipped_at_contract', $old->fresh()->payload);
        $this->assertSame(1, \DB::table('sync_outbox')
            ->where('operation', 'woocommerce.tracking_outbound')->count());
        $this->assertSame('completed', $order->manualSync()->first()->website_sync_status->value);
    }

    public function test_periodic_path_remains_strict_and_does_not_replay_legacy_intent(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [, $order] = $this->scenario();

        $intent = app(WooCommerceTrackingOutboundService::class)->describeOrder($order)['intent'];
        unset($intent['payload']['shipped_at_contract']);
        $old = app(SyncOutboxService::class)->enqueue($intent);

        try {
            app(WooCommerceTrackingOutboundService::class)->pushOne($order, null);
            $this->fail('The periodic path must not bypass strict outbox identity.');
        } catch (SyncOutboxWriteException) {
            $this->assertSame(0, $gateway->calls);
            $this->assertSame('pending', $old->fresh()->status->value);
        }
    }

    public function test_manual_button_cannot_override_changed_legacy_payload_and_shows_actionable_error(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario();

        $intent = app(WooCommerceTrackingOutboundService::class)->describeOrder($order)['intent'];
        unset($intent['payload']['shipped_at_contract']);
        $intent['payload']['tracking_number'] = 'UNTRUSTED-OLD-TRACKING';
        $old = app(SyncOutboxService::class)->enqueue($intent);

        $this->actingAs($user)
            ->post('/sync/orders/'.$order->id.'/tracking-outbound')
            ->assertRedirect()
            ->assertSessionHas('error', '已有内容不同的同步任务，系统未覆盖历史任务或官网物流。请联系管理员核对。');

        $this->assertSame(0, $gateway->calls);
        $this->assertSame('pending', $old->fresh()->status->value);
    }

    public function test_manual_legacy_replay_blocks_refunded_remote_before_claim_or_website_write(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $gateway->currentStatus = 'refunded';
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario();
        $intent = app(WooCommerceTrackingOutboundService::class)->describeOrder($order)['intent'];
        unset($intent['payload']['shipped_at_contract']);
        $old = app(SyncOutboxService::class)->enqueue($intent);

        $this->actingAs($user)
            ->post('/sync/orders/'.$order->id.'/tracking-outbound')
            ->assertRedirect()
            ->assertSessionHas('error', 'WooCommerce 已存在不同 Tracking，ERP 未覆盖远端数据');

        $this->assertSame(0, $gateway->calls);
        $this->assertSame('pending', $old->fresh()->status->value);
    }

    public function test_manual_legacy_replay_requires_sync_operate_permission(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [, $order] = $this->scenario();
        $reader = $this->userWith(['sync.view']);
        $intent = app(WooCommerceTrackingOutboundService::class)->describeOrder($order)['intent'];
        unset($intent['payload']['shipped_at_contract']);
        $old = app(SyncOutboxService::class)->enqueue($intent);

        $this->actingAs($reader)
            ->post('/sync/orders/'.$order->id.'/tracking-outbound')
            ->assertForbidden();

        $this->assertSame(0, $gateway->calls);
        $this->assertSame('pending', $old->fresh()->status->value);
    }

    public function test_controller_action_surfaces_global_success_flash(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario();

        $this->actingAs($user)
            ->post('/sync/orders/'.$order->id.'/tracking-outbound')
            ->assertRedirect()
            ->assertSessionHas('success', 'WooCommerce Tracking 已写回并验证');

        $this->assertSame(1, $gateway->calls);
    }

    public function test_derived_child_resolves_root_woo_order_and_keeps_exact_child_line_items(): void
    {
        $parent = Order::create([
            'internal_order_number' => 'WOO-ROOT-8001',
            'source_type' => 'woocommerce',
            'order_kind' => 'customer',
            'external_order_number' => 'WC-8001',
            'order_date' => '2026-09-15',
            'order_status' => 'pending_shipment',
            'currency' => 'USD',
        ]);
        $parent->externalReferences()->create([
            'provider' => 'woocommerce',
            'connection_key' => 'shop-a',
            'reference' => '8001',
        ]);
        $child = Order::create([
            'fulfillment_parent_id' => $parent->id,
            'fulfillment_suffix' => 'A',
            'internal_order_number' => 'FULF-8001-A',
            'source_type' => 'manual_other',
            'order_kind' => 'fulfillment_derived',
            'order_date' => '2026-09-15',
            'order_status' => 'shipped',
            'currency' => 'USD',
        ]);
        $child->items()->create([
            'woocommerce_line_item_id' => 88001,
            'product_summary' => 'Package A item',
            'sku' => 'PKG-A',
            'quantity' => 2,
            'unit_price' => '10.00',
            'line_revenue' => '20.00',
        ]);
        $child->shipment()->create([
            'shipment_status' => 'shipped',
            'carrier' => 'USPS',
            'tracking_number' => 'TRACK-8001-A',
            'shipped_at' => '2026-09-15T01:00:00Z',
        ]);

        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        $prepared = app(WooCommerceTrackingOutboundService::class)
            ->describeOrder($child->fresh(['shipment', 'items', 'fulfillmentParent.externalReferences']));

        $this->assertSame(8001, $prepared['provider_order_id']);
        $this->assertSame([['id' => 88001, 'quantity' => 2]], $prepared['line_items']);
        $this->assertSame($parent->id, $prepared['root_order']->id);
    }

    public function test_composite_tracking_binds_original_woo_quantity_once_and_partial_child_uses_order_level(): void
    {
        [, $root] = $this->scenario();
        $root->items()->delete();
        foreach ([1, 2, 3] as $index) {
            $root->items()->create([
                'woocommerce_line_item_id' => 1001, 'woocommerce_component_index' => $index,
                'sku' => 'SKU-'.$index, 'product_summary' => 'Component', 'quantity' => 2,
                'unit_price' => '2.00', 'line_revenue' => '4.00',
            ]);
        }
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        $service = app(WooCommerceTrackingOutboundService::class);
        $root = $root->fresh();
        $this->assertSame([['id' => 1001, 'quantity' => 2]], $service->describeOrder($root)['line_items']);

        $child = Order::create([
            'fulfillment_parent_id' => $root->id, 'fulfillment_suffix' => 'A',
            'internal_order_number' => 'COMPOSITE-CHILD-A', 'source_type' => 'manual_other',
            'order_kind' => 'fulfillment_derived', 'order_date' => '2026-11-30',
            'order_status' => 'shipped', 'currency' => 'USD',
        ]);
        $child->items()->create([
            'woocommerce_line_item_id' => 1001, 'woocommerce_component_index' => 1,
            'sku' => 'SKU-1', 'product_summary' => 'Component', 'quantity' => 2,
            'unit_price' => '2.00', 'line_revenue' => '4.00',
        ]);
        $child->shipment()->create([
            'shipment_status' => 'shipped', 'carrier' => 'USPS',
            'tracking_number' => 'COMPOSITE-A', 'shipped_at' => '2026-11-30T01:00:00Z',
        ]);
        $prepared = $service->describeOrder($child->fresh());
        $this->assertSame(7001, $prepared['provider_order_id']);
        $this->assertSame([], $prepared['line_items']);
        $this->assertSame($root->id, $prepared['root_order']->id);
    }

    public function test_shipment_recovery_finds_remote_gap_despite_local_success_and_rechecks_before_write(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario();
        $order->update(['order_status' => 'completed']);
        $order->financials()->create(['currency' => 'USD', 'provider_order_status' => 'processing', 'paid_at' => now()]);
        $order->manualSync()->update(['website_sync_status' => 'completed', 'synced_at' => now(),
            'sync_note' => 'verified_tracking_sha256:'.hash('sha256', 'TRACK-7001').'; verified.']);
        $order->operationalMarkers()->create(['marker' => 'woo_manual_tracking_verified', 'marked_at' => now()]);
        $this->withoutVite();
        $snapshot = app(OrderSyncProgressSnapshot::class);
        $this->assertSame([$order->id], $snapshot->refresh()['shipment_recovery_ids']);
        $this->actingAs($user)->get('/sync/orders?shipment_recovery=1')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pagination.total', 1)->where('orders.0.id', $order->id)
                ->where('orders.0.progress.code', 'unsynced'));
        $this->actingAs($user)->get('/sync/orders?grid_progress=recovery')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pagination.total', 1)->where('orders.0.shipment_recovery', true)
                ->where('filters.grid_progress', 'recovery'));
        $this->actingAs($user)->get('/sync/orders')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('orders.0.shipment_recovery', true));
        $this->actingAs($user)->get('/sync/orders?grid_progress=unsynced')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pagination.total', 0));
        $service = app(SyncOrchestrationService::class);
        $order->financials()->update(['provider_order_status' => 'pending']);
        $service->trackingSelected([$order->id], $user, recoveryOnly: true);
        $this->assertSame(0, $gateway->calls);
        $order->financials()->update(['provider_order_status' => 'processing']);
        $gateway->currentStatus = 'refunded';
        $service->trackingSelected([$order->id], $user, recoveryOnly: true);
        $this->assertSame(0, $gateway->calls);
        $gateway->currentStatus = 'processing';
        $service->trackingSelected([$order->id], $user, recoveryOnly: true);
        $this->assertSame(1, $gateway->calls);
        $this->assertSame('completed', $gateway->currentStatus);
        $this->assertSame([], $snapshot->snapshot()['shipment_recovery_ids']);
        $service->trackingSelected([$order->id], $user, recoveryOnly: true);
        $this->assertSame(1, $gateway->calls);
        $this->actingAs($user)->get('/sync/orders?shipment_recovery=1')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pagination.total', 0));
    }

    public function test_sync_grid_uses_website_tracking_presence_not_status_or_match(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $order] = $this->scenario();
        $order->update(['order_status' => 'completed_delivered']);
        $order->financials()->create(['currency' => 'USD', 'provider_order_status' => 'processing', 'paid_at' => now()]);
        $this->withoutVite();
        $snapshot = app(OrderSyncProgressSnapshot::class);
        $gateway->publishedPackages[7001] = [['tracking_number' => 'OTHER-NUMBER', 'provider' => 'other-provider']];
        foreach (['processing', 'completed', 'completed-delivered', 'refunded'] as $status) {
            $gateway->currentStatus = $status;
            cache()->flush();
            $index = $snapshot->refresh();
            $this->assertSame([], $index['shipment_recovery_ids']);
            $this->assertSame('synced', $index['non_unsynced'][$order->id]);
            $this->actingAs($user)->get('/sync/orders?grid_progress=synced')->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('pagination.total', 1)
                    ->where('orders.0.progress.code', 'synced')->where('orders.0.can_sync', false));
        }
        app(SyncOrchestrationService::class)->trackingSelected([$order->id], $user, recoveryOnly: true);
        $this->assertSame(0, $gateway->calls);
        $this->assertSame(0, $gateway->statusCalls);
        $gateway->publishedPackages[7001] = [];
        $gateway->currentStatus = 'completed';
        cache()->flush();
        $this->assertSame([$order->id], $snapshot->refresh()['shipment_recovery_ids']);
    }

    public function test_shipment_recovery_filters_full_database_and_excludes_non_completed_or_unpaid_orders(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $seed] = $this->scenario();
        $ids = [];
        for ($i = 1; $i <= 24; $i++) {
            $order = Order::create([
                'internal_order_number' => 'RECOVERY-'.$i, 'source_type' => 'woocommerce',
                'order_kind' => 'customer', 'external_order_number' => 'WC-'.(8000 + $i),
                'order_date' => now()->toDateString(), 'order_status' => $i === 23 ? 'pending_shipment' : 'completed', 'currency' => 'USD',
            ]);
            $order->externalReferences()->create(['provider' => 'woocommerce', 'connection_key' => 'shop-a', 'reference' => (string) (8000 + $i)]);
            $order->financials()->create(['currency' => 'USD', 'provider_order_status' => $i === 24 ? 'pending' : 'processing', 'paid_at' => $i === 24 ? null : now()]);
            $order->shipment()->create(['shipment_status' => 'shipped', 'carrier' => 'DHL', 'tracking_number' => 'RECOVERY-'.$i, 'shipped_at' => now()]);
            if ($i <= 22) {
                $ids[] = $order->id;
            }
        }
        $this->withoutVite();
        $snapshot = app(OrderSyncProgressSnapshot::class)->refresh();
        $this->assertEqualsCanonicalizing($ids, $snapshot['shipment_recovery_ids']);
        $this->actingAs($user)->get('/sync/orders?shipment_recovery=1&per_page=20&page=2')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pagination.total', 22)->where('pagination.current_page', 2)->has('orders', 2));
        $this->assertSame(0, $gateway->calls);
    }

    public function test_shipment_recovery_excludes_partially_shipped_family_even_if_root_says_completed(): void
    {
        $gateway = new FakeWooCommerceTrackingGateway;
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        [$user, $root] = $this->scenario();
        $root->update(['order_status' => 'completed']);
        $root->financials()->create(['currency' => 'USD', 'provider_order_status' => 'processing', 'paid_at' => now()]);
        $children = [];
        foreach (['A', 'B'] as $suffix) {
            $child = Order::create([
                'fulfillment_parent_id' => $root->id, 'fulfillment_suffix' => $suffix,
                'internal_order_number' => 'RECOVERY-SPLIT-'.$suffix, 'source_type' => 'manual_other',
                'order_kind' => 'fulfillment_derived', 'order_date' => now()->toDateString(),
                'order_status' => $suffix === 'A' ? 'shipped' : 'pending_shipment', 'currency' => 'USD',
            ]);
            $children[] = $child;
            if ($suffix === 'A') {
                $child->shipment()->create(['shipment_status' => 'shipped', 'carrier' => 'DHL', 'tracking_number' => 'SPLIT-A', 'shipped_at' => now()]);
            }
        }
        $snapshot = app(OrderSyncProgressSnapshot::class);
        $this->assertSame([], $snapshot->refresh()['shipment_recovery_ids']);
        app(SyncOrchestrationService::class)
            ->trackingSelected([$children[0]->id], $user, recoveryOnly: true);
        $this->assertSame(0, $gateway->calls);
    }

    private function scenario(string $carrier = 'DHL'): array
    {
        $user = $this->userWith(['sync.view', 'sync.operate']);
        $order = Order::create([
            'internal_order_number' => 'WOO-OUT-'.uniqid(),
            'source_type' => 'woocommerce',
            'order_kind' => 'customer',
            'external_order_number' => 'WC-7001',
            'order_date' => '2026-08-28',
            'order_status' => 'shipped',
            'currency' => 'USD',
        ]);
        $order->externalReferences()->create([
            'provider' => 'woocommerce',
            'connection_key' => 'shop-a',
            'reference' => '7001',
        ]);
        $order->items()->create([
            'woocommerce_line_item_id' => 1001,
            'product_summary' => 'Camera',
            'sku' => 'CAMERA',
            'quantity' => 1,
            'unit_price' => '10.00',
            'line_revenue' => '10.00',
        ]);
        $order->shipment()->create([
            'shipment_status' => 'shipped',
            'carrier' => $carrier,
            'service' => 'Express',
            'tracking_number' => 'TRACK-7001',
            'shipped_at' => '2026-08-28T00:30:00Z',
        ]);
        $order->manualSync()->create(['website_sync_status' => 'pending']);

        return [$user, $order->fresh(['shipment', 'items', 'externalReferences', 'manualSync'])];
    }

    private function userWith(array $permissions): User
    {
        $role = Role::create(['key' => 'woo-out-'.uniqid(), 'label' => 'Woo Tracking Outbound']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}

final class FakeWooCommerceTrackingGateway implements WooCommerceTrackingBatchInspector, WooCommerceTrackingGateway
{
    public int $calls = 0;

    public int $statusCalls = 0;

    public bool $conflict = false;

    public bool $fail = false;

    public bool $statusFail = false;

    public string $currentStatus = 'processing';

    public array $publishedPackages = [];

    public function inspectTrackingBatch(array $providerOrderIds): array
    {
        $result = [];
        foreach ($providerOrderIds as $id) {
            $result[$id] = [
                'order_status' => $this->currentStatus,
                'tracking_items' => $this->publishedPackages[$id] ?? [],
                'has_tracking' => ! empty($this->publishedPackages[$id]),
                'checked_at' => now()->toIso8601String(),
            ];
        }

        return $result;
    }

    public function descriptor(): array
    {
        return [
            'configured' => true,
            'url' => 'https://shop.test',
            'connection_key' => 'shop-a',
        ];
    }

    public function inspectOrderStatus(int $providerOrderId): string
    {
        return $this->currentStatus;
    }

    public function inspectTracking(int $providerOrderId): array
    {
        return ['tracking_number' => '', 'provider' => '', 'has_tracking' => false];
    }

    public function syncTracking(
        int $providerOrderId,
        string $providerSlug,
        string $trackingNumber,
        string $shipDate,
        array $lineItems = [],
    ): array {
        $this->calls++;

        if ($this->conflict) {
            throw new WooCommerceTrackingConflictException('remote conflict');
        }
        if ($this->fail) {
            throw new RuntimeException('temporary remote failure');
        }
        $this->publishedPackages[$providerOrderId][] = [
            'tracking_number' => $trackingNumber, 'provider' => $providerSlug, 'ship_date' => $shipDate,
        ];

        return ['written' => true, 'verified' => true];
    }

    public function syncOrderStatus(int $providerOrderId, string $status): array
    {
        $this->statusCalls++;
        if ($this->statusFail) {
            throw new RuntimeException('temporary Woo status error');
        }
        if (in_array($this->currentStatus, ['cancelled', 'refunded', 'failed', 'on-hold', 'trash'], true)) {
            throw new WooCommerceOrderStatusUnsupportedException('protected');
        }
        $written = $this->currentStatus !== $status;
        $this->currentStatus = $status;

        return ['written' => $written, 'verified' => true, 'status' => $status];
    }
}
