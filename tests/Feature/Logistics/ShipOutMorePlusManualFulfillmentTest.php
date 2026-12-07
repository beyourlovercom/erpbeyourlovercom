<?php

namespace Tests\Feature\Logistics;

use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Application\WarehouseLastReadStockService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\ShipOut\ShipOutPeriodicTrackingStage;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\CarrierService;
use App\Modules\Logistics\Infrastructure\Models\OverseaWarehouseReview;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingBatchInspector;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingGateway;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ShipOutMorePlusManualFulfillmentTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): array
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create(['key' => 'test-moreplus-dede-'.uniqid(), 'label' => 'Dede Logistics Test']);
        foreach (['logistics.view', 'logistics.operate'] as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user->roles()->attach($role);
        $warehouse = Warehouse::query()->firstOrCreate(['code' => 'US-LA'], [
            'slug' => 'us-la', 'name' => 'MorePlus US-LA',
            'type' => 'warehouse', 'is_active' => true, 'priority' => 10,
        ]);
        $carrier = Carrier::query()->firstOrCreate(['name' => 'USPS'], ['name_en' => 'USPS', 'is_active' => true]);
        $service = CarrierService::query()->firstOrCreate([
            'carrier_id' => $carrier->id, 'service_key' => 'priority',
        ], [
            'service_value' => 'Priority', 'name_en' => 'Priority', 'is_active' => true, 'sort_order' => 1,
        ]);
        $carrier->update(['default_service_id' => $service->id]);
        $product = Product::query()->create([
            'sku' => 'MOREPLUS-MANUAL-TEST', 'name' => 'QA product',
            'product_type' => 'simple', 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'internal_order_number' => 'MANUAL-QA-1',
            'erp_order_id' => '007-1110-c42141',
            'source_type' => 'manual_other',
            'order_kind' => 'customer',
            'external_order_number' => 'SYNTHETIC-MANUAL-1',
            'order_date' => now()->toDateString(),
            'order_status' => 'pending_shipment',
        ]);
        $order->address()->create([
            'recipient_name' => 'Synthetic QA', 'country' => 'US',
            'province_state' => 'CA', 'city' => 'Test',
            'address_line_1' => '100 Test Rd', 'postal_code' => '90210',
            'phone' => '5550199',
        ]);
        $order->items()->create([
            'product_id' => $product->id, 'sku' => 'MOREPLUS-MANUAL-TEST',
            'product_summary' => 'QA product', 'quantity' => 1,
            'unit_price' => '12.00', 'line_revenue' => '12.00',
        ]);
        $order->shipment()->create([
            'warehouse_id' => $warehouse->id, 'shipment_status' => 'pending',
            'warehouse_selection_source' => 'manual', 'carrier' => 'USPS',
        ]);
        OverseaWarehouseReview::query()->create([
            'order_id' => $order->id,
            'submitted_warehouse_id' => $warehouse->id,
            'reviewed_warehouse_id' => $warehouse->id,
            'reviewed_by' => $user->id, 'reviewed_at' => now(),
            'status' => 'approved',
        ]);

        return [$user, $order];
    }

    private function attempt(Order $order): void
    {
        DB::table('shipout_dispatch_attempts')->insert([
            'order_id' => $order->id,
            'order_no' => 'C42141-007',
            'provider_warehouse_id' => '1265864414750314497',
            'payload_hash' => str_repeat('a', 64),
            'status' => 'acknowledged',
            'provider_order_id' => 'OMS-EXISTING-ONE-ONLY',
            'result_code' => 'ASYNC_ACCEPTED_QUERY_REQUIRED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function data(int $id): array
    {
        return [
            'tracking_number' => '9400111899223856928501',
            'outbound_reference' => 'MP-MANUAL-OUT-001',
            'confirmation' => 'CONFIRM_MOREPLUS_MANUAL_SHIPPED_'.$id,
        ];
    }

    public function test_dede_manual_completion_uses_real_tracking_and_queues_website_sync_without_any_provider_post(): void
    {
        [$user, $order] = $this->prepare();
        $this->attempt($order);
        $order->shipment()->update(['logistics_note' => 'Dede 原始审核备注']);
        Http::preventStrayRequests();
        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/orders/'.$order->id.'/manual-ship',
            $this->data($order->id))->assertRedirect('/logistics/oversea/us-moreplus?view=shipped');
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'shipment_status' => 'shipped',
            'tracking_number' => '9400111899223856928501',
        ]);
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id, 'progress' => 'shipped',
        ]);
        $this->assertSame('pending', $order->fresh()->manualSync?->website_sync_status?->value);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        $this->assertStringContainsString('MP-MANUAL-OUT-001',
            (string) $order->fresh()->shipment->logistics_note);
        $this->assertStringContainsString('Dede 原始审核备注',
            (string) $order->fresh()->shipment->logistics_note);
        Http::assertNothingSent();
    }

    #[DataProvider('overseaSyncModes')]
    public function test_manual_woo_confirmation_queues_or_immediately_syncs_only_when_enabled(bool $immediate, string $failure = ''): void
    {
        [$user, $order] = $this->prepare();
        $this->attempt($order);
        $order->forceFill([
            'source_type' => 'woocommerce',
            'external_order_number' => 'WC-99001',
        ])->save();
        $order->externalReferences()->create([
            'provider' => 'woocommerce', 'connection_key' => 'shop-a', 'reference' => '99001',
        ]);
        // The actual fulfillment payment gate must remain enforced for Woo
        // orders; our synthetic fixture supplies real paid-provider semantics.
        $order->financials()->create([
            'currency' => 'USD',
            'provider' => 'woocommerce',
            'provider_reference' => '99001',
            'provider_order_status' => 'processing',
            'provider_modified_at' => now(),
            'payment_method' => 'woocommerce_payments',
            'payment_transaction_id' => 'SYNTHETIC-R9-PAY-99001',
            'paid_at' => now(),
            'provider_order_total' => '12.00',
            'revenue_provenance' => 'provider_import',
            'completeness_status' => 'INCOMPLETE',
        ]);
        $order->items()->first()->forceFill(['woocommerce_line_item_id' => 990011])->save();
        config([
            'services.woocommerce.url' => 'https://shop.test',
            'services.woocommerce.consumer_key' => 'ck_test',
            'services.woocommerce.consumer_secret' => 'cs_test',
            'services.woocommerce.connection_key' => 'shop-a',
        ]);
        config()->set('tracking_sync_v2.oversea_immediate_enabled', $immediate);
        $gateway = \Mockery::mock(WooCommerceTrackingGateway::class.', '.WooCommerceTrackingBatchInspector::class);
        $gateway->shouldReceive('descriptor')->andReturn([
            'configured' => true, 'url' => 'https://shop.test', 'connection_key' => 'shop-a',
        ]);
        if ($immediate) {
            $gateway->shouldReceive('syncTracking')->once()->andReturn(['written' => true, 'verified' => true]);
            $evidence = [99001 => ['tracking_items' => [['tracking_number' => $this->data($order->id)['tracking_number'], 'provider' => 'usps']]]];
            if ($failure === 'evidence') {
                $gateway->shouldReceive('inspectTrackingBatch')->once()->with([99001])->andReturn([99001 => ['tracking_items' => []]]);
                $gateway->shouldReceive('inspectTrackingBatch')->once()->with([99001])->andReturn($evidence);
            } else {
                $gateway->shouldReceive('inspectTrackingBatch')->times($failure === 'status' ? 2 : 1)->with([99001])->andReturn($evidence);
            }
            if ($failure === 'status') {
                $gateway->shouldReceive('syncOrderStatus')->once()->with(99001, 'completed')
                    ->andThrow(new \RuntimeException('Synthetic temporary status transport failure'));
            }
            $gateway->shouldReceive('syncOrderStatus')->once()->with(99001, 'completed')
                ->andReturn(['written' => true, 'verified' => true, 'status' => 'completed']);
        }
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);

        Http::preventStrayRequests();
        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/orders/'.$order->id.'/manual-ship',
            $this->data($order->id))->assertRedirect('/logistics/oversea/us-moreplus?view=shipped');

        $this->assertDatabaseHas('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
            'aggregate_id' => (string) $order->fresh()->shipment->id,
            'status' => $immediate ? 'completed' : 'pending', 'attempts' => $immediate ? 1 : 0,
        ]);
        $this->assertDatabaseHas('manual_syncs', [
            'order_id' => $order->id, 'website_sync_status' => $immediate ? 'completed' : 'pending',
        ]);
        if ($failure !== '') {
            $this->assertDatabaseHas('sync_outbox', ['operation' => 'woocommerce.order_status_outbound',
                'aggregate_id' => (string) $order->id, 'status' => 'pending', 'attempts' => 1]);
            $this->travel(31)->minutes();
            config()->set('tracking_sync_v2.oversea_status_min_outbox_id', '0');
            $old = $this->app['env'];
            $this->app->instance('env', 'production');
            try {
                $this->artisan('tracking:retry-oversea-status')->assertExitCode(0);
                $this->assertDatabaseHas('sync_outbox', ['operation' => 'woocommerce.order_status_outbound', 'status' => 'pending']);
                $this->artisan('tracking:retry-oversea-status --apply')->assertExitCode(0);
                $this->assertDatabaseHas('sync_outbox', ['operation' => 'woocommerce.order_status_outbound', 'status' => 'completed', 'attempts' => 2]);
                $this->artisan('tracking:retry-oversea-status --apply')->assertExitCode(0);
            } finally {
                $this->app->instance('env', $old);
            }
        }
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        Http::assertNothingSent();
    }

    public static function overseaSyncModes(): array
    {
        return ['periodic only' => [false], 'overseas immediate enabled' => [true],
            'remote evidence lag' => [true, 'evidence'], 'temporary status write failure' => [true, 'status']];
    }

    public function test_duplicate_provider_order_is_not_eligible_for_manual_reshipment(): void
    {
        [$user, $order] = $this->prepare();
        $this->attempt($order);
        $bid = '00000000-0000-4000-8000-000000000133';
        DB::table('shipout_production_batches')->insert([
            'id' => $bid, 'operator_user_id' => $user->id,
            'status' => 'completed_partial', 'dry_run' => false, 'total' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => $bid, 'order_id' => $order->id,
            'order_no' => $order->erp_order_id, 'status' => 'provider_cancelled',
            'result_code' => 'PROVIDER_DUPLICATE_ORDER',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Http::preventStrayRequests();
        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/orders/'.$order->id.'/manual-ship',
            $this->data($order->id))->assertStatus(409);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending', 'tracking_number' => null,
        ]);
        Http::assertNothingSent();
    }

    public function test_direct_single_order_oms_duplicate_readback_blocks_manual_fulfillment(): void
    {
        [$user, $order] = $this->prepare();
        $this->attempt($order);
        DB::table('shipout_oms_readbacks')->insert([
            'order_id' => $order->id,
            'provider_order_id' => 'OMS-EXISTING-ONE-ONLY',
            'provider_status' => 6, 'state' => 'cancelled',
            'reason_code' => 'PROVIDER_DUPLICATE_ORDER',
            'checked_at' => now(), 'created_at' => now(),
        ]);
        Http::preventStrayRequests();
        $this->actingAs($user)
            ->post('/logistics/oversea/us-moreplus/orders/'.$order->id.'/manual-ship',
                $this->data($order->id))
            ->assertStatus(409);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending',
            'tracking_number' => null,
        ]);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        Http::assertNothingSent();
    }

    public function test_manual_confirm_without_existing_attempt_is_blocked(): void
    {
        [$user, $order] = $this->prepare();
        Http::preventStrayRequests();
        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/orders/'.$order->id.'/manual-ship',
            $this->data($order->id))->assertStatus(409);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_manual_confirm_requires_explicit_confirmation_and_outbound_evidence(): void
    {
        [$user, $order] = $this->prepare();
        $this->attempt($order);
        Http::preventStrayRequests();
        $data = $this->data($order->id);
        $data['confirmation'] = 'NO';
        $this->actingAs($user)->post('/logistics/oversea/us-moreplus/orders/'.$order->id.'/manual-ship',
            $data)->assertStatus(422);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending',
        ]);
        Http::assertNothingSent();
    }

    private function setupVerifiedAutoShip(Order $order): void
    {
        $this->attempt($order);
        DB::table('shipout_oms_readbacks')->insert([
            'order_id' => $order->id,
            'provider_order_id' => 'OMS-EXISTING-ONE-ONLY',
            'provider_status' => 4,
            'state' => 'provider_shipped',
            'reason_code' => null,
            'checked_at' => now(),
            'created_at' => now(),
        ]);
        config()->set('shipout.production_read_enabled', true);
        config()->set('shipout.production_app_key', 'fake-app-key');
        config()->set('shipout.production_app_secret', 'fake-secret');
        config()->set('shipout.production_bearer', 'bearer fake-token');
        config()->set('shipout.production_warehouse_id', '1265864414750314497');
        config()->set('shipout.production_client_org_id', '57893');
        config()->set('shipout.production_v1_batch_enabled', false);
    }

    public static function periodicTrackingStatuses(): array
    {
        return ['processing label' => [2, 'warehouse_awaiting'], 'final outbound' => [4, 'provider_shipped']];
    }

    #[DataProvider('periodicTrackingStatuses')]
    public function test_periodic_tracking_stage_preserves_pending_and_never_overwrites(int $status, string $state): void
    {
        [, $order] = $this->prepare();
        $this->setupVerifiedAutoShip($order);
        DB::table('shipout_oms_readbacks')->where('order_id', $order->id)->update(['state' => $state, 'provider_status' => $status]);
        $order->shipment->warehouse()->update(['code' => 'us-la']);
        $tracking = '9434650105794040132223';
        Http::preventStrayRequests();
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => [
                'orderId' => 'OMS-EXISTING-ONE-ONLY', 'orderNO' => 'C42141-007',
                'warehouseId' => '1265864414750314497', 'status' => $status,
                'orderShipments' => [[
                    'outboundNO' => 'OUTBOUND-123', 'outboundStatus' => $status === 4 ? 4 : 0,
                    'trackingNumber' => $tracking, 'shippedTime' => now('UTC')->subHour()->format('Y-m-d H:i:s'),
                    'packageList' => [['trackingNumber' => $tracking]],
                ]],
            ],
        ], 200)]);
        $old = $this->app['env'];
        $this->app->instance('env', 'production');
        try {
            $stage = app(ShipOutPeriodicTrackingStage::class);
            self::assertTrue($stage->stage($order->id));
            self::assertSame($tracking, $order->fresh()->shipment->tracking_number);
            self::assertSame('pending', $order->fresh()->shipment->shipment_status);
            self::assertSame('pending_shipment', $order->fresh()->order_status->value);
            $order->shipment()->update(['tracking_number' => '9434650105794040139999']);
            self::assertFalse($stage->stage($order->id));
            self::assertSame('9434650105794040139999', $order->fresh()->shipment->tracking_number);
            config()->set('shipout.oms_reconciliation_enabled', true);
            $before = count(Http::recorded());
            $this->artisan('shipout:reconcile-oms --apply')->assertExitCode(0);
            self::assertGreaterThan($before, count(Http::recorded()));
            self::assertSame('pending', $order->fresh()->shipment->shipment_status);
            Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        } finally {
            $this->app->instance('env', $old);
        }
    }

    public function test_periodic_final_status_without_tracking_retries_and_preserves_evidence(): void
    {
        [, $order] = $this->prepare();
        $this->setupVerifiedAutoShip($order);
        config()->set('shipout.oms_reconciliation_enabled', true);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'queryListV2')) {
                return Http::response(['result' => 'OK', 'data' => ['total' => 1, 'records' => [[
                    'orderNO' => 'C42141-007', 'orderId' => 'OMS-EXISTING-ONE-ONLY',
                    'warehouseId' => '1265864414750314497', 'status' => 4,
                ]]]]);
            }

            return Http::response(['result' => 'OK', 'data' => [
                'orderNO' => 'C42141-007', 'orderId' => 'OMS-EXISTING-ONE-ONLY',
                'warehouseId' => '1265864414750314497', 'status' => 4,
                'orderShipments' => [['outboundStatus' => 4, 'trackingNumber' => null, 'packageList' => []]],
            ]]);
        });
        $old = $this->app['env'];
        $this->app->instance('env', 'production');
        try {
            $this->artisan('shipout:reconcile-oms --apply')->assertExitCode(0);
            self::assertNull($order->fresh()->shipment->tracking_number);
            self::assertSame('pending', $order->fresh()->shipment->shipment_status);
            $this->assertDatabaseHas('shipout_oms_readbacks', ['order_id' => $order->id, 'state' => 'provider_shipped', 'reason_code' => 'TERMINAL_TRACKING_REVIEW']);
            $this->assertDatabaseCount('shipout_oms_readbacks', 3);
            Http::assertSentCount(2);
            $this->artisan('shipout:reconcile-oms --apply')->assertExitCode(0);
            Http::assertSentCount(4);
            Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        } finally {
            $this->app->instance('env', $old);
        }
    }

    public static function periodicTrackingWithCostStatuses(): array
    {
        return [...self::periodicTrackingStatuses(),
            'verified outbound with missing FIFO cost evidence' => [4, 'provider_shipped', true],
            'processing label with missing FIFO cost evidence' => [2, 'warehouse_awaiting', true],
        ];
    }

    #[DataProvider('periodicTrackingWithCostStatuses')]
    public function test_periodic_reconciliation_keeps_polling_existing_tracking_and_only_ships_on_outbound_proof(int $status, string $state, bool $missingCost = false): void
    {
        [, $order] = $this->prepare();
        $this->setupVerifiedAutoShip($order);
        $tracking = '9434650105794040132223';
        $order->shipment()->update(['tracking_number' => $tracking]);
        DB::table('shipout_oms_readbacks')->where('order_id', $order->id)->update(['state' => $state, 'provider_status' => $status]);
        config()->set('shipout.oms_reconciliation_enabled', true);
        config()->set('warehouse_storage_aging.fifo_consumption_enabled', $missingCost);
        $time = now('UTC')->subHour()->format('Y-m-d H:i:s');
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($status, $tracking, $time) {
            if (str_contains($request->url(), 'queryListV2')) {
                return Http::response(['result' => 'OK', 'data' => ['total' => 1, 'records' => [[
                    'orderNO' => 'C42141-007', 'orderId' => 'OMS-EXISTING-ONE-ONLY',
                    'warehouseId' => '1265864414750314497', 'status' => $status,
                ]]]]);
            }

            return Http::response(['result' => 'OK', 'data' => [
                'orderNO' => 'C42141-007', 'orderId' => 'OMS-EXISTING-ONE-ONLY',
                'warehouseId' => '1265864414750314497', 'status' => $status,
                'orderShipments' => [[
                    'outboundNO' => 'OUTBOUND-123', 'outboundStatus' => $status === 4 ? 4 : 0,
                    'trackingNumber' => $tracking, 'shippedTime' => $time,
                    'packageList' => [['trackingNumber' => $tracking]],
                ]],
            ]]);
        });
        $old = $this->app['env'];
        $this->app->instance('env', 'production');
        try {
            $this->artisan('shipout:reconcile-oms --apply')->assertExitCode(0);
            self::assertSame($status === 4 ? 'shipped' : 'pending', $order->fresh()->shipment->shipment_status);
            self::assertSame($tracking, $order->fresh()->shipment->tracking_number);
            Http::assertSentCount($status === 4 ? 2 : 1);
            Http::assertNotSent(fn ($r) => $r->method() === 'POST');
            if ($missingCost && $status === 4) {
                $this->assertDatabaseHas('audit_records', [
                    'entity_id' => $order->fresh()->shipment->id,
                    'action' => 'shipment.warehouse_cost_reconciliation_pending',
                    'actor_id' => null,
                ]);
                $this->assertDatabaseCount('warehouse_inventory_lot_consumptions', 0);
                self::assertSame('shipped', $order->fresh()->order_status->value);
                self::assertSame('pending', $order->fresh()->manualSync?->website_sync_status?->value);
            }
            if ($status === 4) {
                self::assertSame($time, $order->fresh()->shipment->shipped_at->utc()->format('Y-m-d H:i:s'));
                $this->artisan('shipout:reconcile-oms --apply')->assertExitCode(0);
                Http::assertSentCount(2);
            }
        } finally {
            $this->app->instance('env', $old);
        }
    }

    public function test_moreplus_bulk_staff_confirmation_uses_tracking_without_oms_query_or_provider_post(): void
    {
        [$user, $order] = $this->prepare();
        $this->setupVerifiedAutoShip($order);
        $tracking = '9434650105794040132223';
        $order->shipment()->update(['tracking_number' => $tracking, 'service' => 'Priority']);
        DB::table('shipout_oms_readbacks')->where('order_id', $order->id)
            ->update(['state' => 'visible', 'provider_status' => 3]);
        Http::preventStrayRequests();
        Http::fake();
        $preview = $this->actingAs($user)->postJson('/logistics/oversea/bulk-ship/preview', [
            'order_ids' => [$order->id],
        ])->assertOk()->assertJsonPath('eligible_count', 1)->json();
        $this->actingAs($user)->postJson('/logistics/oversea/bulk-ship/apply', [
            'token' => $preview['token'], 'confirmation' => 'CONFIRM_REAL_WAREHOUSE_DISPATCH',
        ])->assertOk()->assertJsonPath('success_count', 1);
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        self::assertSame($tracking, $order->fresh()->shipment->tracking_number);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        Http::assertNothingSent();
    }

    public function test_moreplus_staff_tracking_save_and_manual_confirm_need_no_oms_attempt(): void
    {
        [$user, $order] = $this->prepare();
        $order->shipment()->update(['service' => 'Priority']);
        Http::preventStrayRequests();
        Http::fake();
        $this->actingAs($user)->patchJson('/logistics/oversea/orders/'.$order->id.'/draft', [
            'tracking_number' => '9434650105794040132223', 'confirm_shipped' => true,
        ])->assertOk()->assertJsonPath('auto_shipped', true);
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
        Http::assertNothingSent();
    }

    public static function historicalRepairModes(): array
    {
        return ['standalone' => [false], 'partially shipped Woo split' => [true]];
    }

    #[DataProvider('historicalRepairModes')]
    public function test_explicit_historical_repair_preserves_completed_order_without_inventory_or_provider_replay(bool $split): void
    {
        [, $order] = $this->prepare();
        $this->setupVerifiedAutoShip($order);
        $order->forceFill(['order_status' => 'completed'])->save();
        if ($split) {
            $root = Order::query()->create(['internal_order_number' => 'HIST-ROOT', 'erp_order_id' => 'HIST-ROOT',
                'source_type' => 'woocommerce', 'order_kind' => 'customer', 'order_date' => now()->toDateString(),
                'order_status' => 'completed', 'currency' => 'USD']);
            $root->externalReferences()->create(['provider' => 'woocommerce', 'connection_key' => 'shop-a', 'reference' => '99002']);
            $order->forceFill(['fulfillment_parent_id' => $root->id, 'fulfillment_role' => 'original',
                'fulfillment_suffix' => 'A', 'order_kind' => 'fulfillment_derived'])->save();
            $order->items()->first()->forceFill(['woocommerce_line_item_id' => 990021])->save();
            $sibling = Order::query()->create(['internal_order_number' => 'HIST-B', 'erp_order_id' => 'HIST-B',
                'source_type' => 'manual_other', 'order_kind' => 'fulfillment_derived', 'order_date' => now()->toDateString(),
                'order_status' => 'pending_shipment', 'currency' => 'USD', 'fulfillment_parent_id' => $root->id,
                'fulfillment_role' => 'original', 'fulfillment_suffix' => 'B']);
            $sibling->shipment()->create(['shipment_status' => 'pending']);
            $gateway = \Mockery::mock(WooCommerceTrackingGateway::class);
            $gateway->shouldReceive('descriptor')->andReturn(['configured' => true, 'url' => 'https://shop.test', 'connection_key' => 'shop-a']);
            $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        }
        $tracking = '9434650105794040132223';
        $order->shipment()->update(['tracking_number' => $tracking, 'service' => 'Priority']);
        $time = now('UTC')->subDays(2)->format('Y-m-d H:i:s');
        Http::preventStrayRequests();
        Http::fake(['https://open.shipout.com/api/*' => Http::response(['result' => 'OK', 'data' => [
            'orderNO' => 'C42141-007', 'orderId' => 'OMS-EXISTING-ONE-ONLY',
            'warehouseId' => '1265864414750314497', 'status' => 4,
            'orderShipments' => [[
                'outboundNO' => 'OUTBOUND-123', 'outboundStatus' => 4,
                'trackingNumber' => $tracking, 'shippedTime' => $time,
                'packageList' => [['trackingNumber' => $tracking]],
            ]],
        ]])]);
        $old = $this->app['env'];
        $this->app->instance('env', 'production');
        try {
            $this->artisan('shipout:repair-completed-shipment', ['ids' => [$order->id]])->assertExitCode(0);
            self::assertSame('pending', $order->fresh()->shipment->shipment_status);
            $this->artisan('shipout:repair-completed-shipment', ['ids' => [$order->id], '--apply' => true])->assertExitCode(0);
            self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
            self::assertSame('completed', $order->fresh()->order_status->value);
            if ($split) {
                self::assertSame('pending_shipment', $root->fresh()->order_status->value);
                self::assertSame('pending', $sibling->fresh()->shipment->shipment_status);
                $this->assertDatabaseHas('sync_outbox', ['operation' => 'woocommerce.tracking_outbound', 'status' => 'pending']);
            }
            self::assertSame($time, $order->fresh()->shipment->shipped_at->utc()->format('Y-m-d H:i:s'));
            $this->assertDatabaseHas('audit_records', ['action' => 'shipment.moreplus_completed_history_repaired']);
            $this->assertDatabaseHas('oversea_warehouse_reviews', ['order_id' => $order->id, 'progress' => 'shipped']);
            $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
            $this->artisan('shipout:repair-completed-shipment', ['ids' => [$order->id], '--apply' => true])->assertExitCode(1);
            Http::assertSentCount(2);
            Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        } finally {
            $this->app->instance('env', $old);
        }
    }

    public function test_json_tracking_save_auto_completes_only_after_exact_signed_oms_shipped_proof(): void
    {
        [$user, $order] = $this->prepare();
        $this->setupVerifiedAutoShip($order);
        // Independent reference from a signed source read four hours earlier:
        // provider's later exact Shipped proof should decrement this cache.
        app(WarehouseLastReadStockService::class)->captureMorePlus(
            $order->shipment->warehouse,
            ['stock_rows' => [[
                'provider_sku' => 'MOREPLUS-MANUAL-TEST',
                'canonical_sku' => 'MOREPLUS-MANUAL-TEST',
                'sku_alias_status' => 'verified',
                'standard_quantity' => 80, 'available_quantity' => 80,
            ]]],
            CarbonImmutable::now('UTC')->subHours(4),
        );
        $tracking = '9434650105794040132223';
        $time = now('UTC')->subHours(2)->format('Y-m-d H:i:s');
        Http::preventStrayRequests();
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK',
            'data' => [
                'orderId' => 'OMS-EXISTING-ONE-ONLY', 'orderNO' => 'C42141-007',
                'status' => 4, 'warehouseId' => '1265864414750314497',
                'orderRecipient' => ['phone' => 'PRIVATE_DO_NOT_LEAK'],
                'orderShipments' => [[
                    'outboundNO' => 'OUTBOUND-123', 'outboundStatus' => 4,
                    'trackingNumber' => $tracking, 'shippedTime' => $time,
                    'packageList' => [['trackingNumber' => $tracking]],
                ]],
            ],
        ], 200)]);
        $this->withSession(['_token' => str_repeat('c', 40)])
            ->withHeader('X-CSRF-TOKEN', str_repeat('c', 40));
        $oldEnv = $this->app['env'];
        $this->app->instance('env', 'production');
        try {
            $this->actingAs($user)
                ->patchJson("/logistics/oversea/orders/{$order->id}/draft", [
                    'tracking_number' => $tracking,
                ])->assertOk()
                ->assertJsonPath('order_id', $order->id)
                ->assertJsonPath('shipment_status', 'shipped')
                ->assertJsonPath('auto_shipped', true)
                ->assertJsonPath('tracking_number', $tracking)
                ->assertJsonPath('website_sync', 'not_required');
        } finally {
            $this->app->instance('env', $oldEnv);
        }
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'shipped',
            'tracking_number' => $tracking,
        ]);
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id, 'progress' => 'shipped',
        ]);
        $this->assertSame('shipped', $order->fresh()->order_status->value);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        $this->assertSame($time, $order->fresh()->shipment->shipped_at->utc()->format('Y-m-d H:i:s'));
        $ref = DB::table('warehouse_stock_read_references')->where('provider_sku', 'MOREPLUS-MANUAL-TEST')->firstOrFail();
        $this->assertSame(80, (int) $ref->last_read_raw_qty);
        $this->assertSame(79, (int) $ref->last_read_stock_qty);
        $this->assertSame(1, (int) $ref->post_read_adjustment_qty);
        $this->assertDatabaseHas('warehouse_stock_read_adjustments', [
            'product_id' => $order->items->first()->product_id,
            'quantity' => 1, 'outcome' => 'applied',
        ]);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_tracking_saved_but_provider_not_shipped_does_not_auto_advance_or_sync(): void
    {
        [$user, $order] = $this->prepare();
        $this->setupVerifiedAutoShip($order);
        app(WarehouseLastReadStockService::class)->captureMorePlus(
            $order->shipment->warehouse,
            ['stock_rows' => [[
                'provider_sku' => 'MOREPLUS-MANUAL-TEST',
                'canonical_sku' => 'MOREPLUS-MANUAL-TEST',
                'sku_alias_status' => 'verified',
                'standard_quantity' => 80, 'available_quantity' => 80,
            ]]],
            CarbonImmutable::now('UTC')->subHours(4),
        );
        $tracking = '9434650105794040132223';
        Http::preventStrayRequests();
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK',
            'data' => [
                'orderId' => 'OMS-EXISTING-ONE-ONLY',
                'orderNO' => 'C42141-007',
                'status' => 2,
                'orderShipments' => [[
                    'outboundStatus' => 0,
                    'trackingNumber' => null,
                    'shippedTime' => null,
                    'packageList' => [],
                ]],
            ],
        ], 200)]);
        $this->withSession(['_token' => str_repeat('c', 40)])
            ->withHeader('X-CSRF-TOKEN', str_repeat('c', 40));
        $oldEnv = $this->app['env'];
        $this->app->instance('env', 'production');
        try {
            $this->actingAs($user)
                ->patchJson("/logistics/oversea/orders/{$order->id}/draft", [
                    'tracking_number' => $tracking,
                ])->assertOk()
                ->assertJsonPath('shipment_status', 'pending')
                ->assertJsonPath('auto_shipped', false)
                ->assertJsonPath('tracking_number', $tracking);
        } finally {
            $this->app->instance('env', $oldEnv);
        }
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id, 'shipment_status' => 'pending',
            'tracking_number' => $tracking,
        ]);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        $this->assertDatabaseCount('warehouse_stock_read_adjustments', 0);
        $this->assertSame(80, (int) DB::table('warehouse_stock_read_references')
            ->where('provider_sku', 'MOREPLUS-MANUAL-TEST')->value('last_read_stock_qty'));
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_plain_json_remark_save_returns_one_row_and_does_not_query_oms(): void
    {
        [$user, $order] = $this->prepare();
        Http::preventStrayRequests();
        $this->actingAs($user)
            ->patchJson("/logistics/oversea/orders/{$order->id}/draft", [
                'note' => '仓库正在处理中',
            ])->assertOk()
            ->assertJsonPath('note', '仓库正在处理中')
            ->assertJsonPath('auto_shipped', false)
            ->assertJsonPath('shipment_status', 'pending');
        $this->assertDatabaseHas('oversea_warehouse_reviews', [
            'order_id' => $order->id, 'note' => '仓库正在处理中',
        ]);
        Http::assertNothingSent();
    }
}
