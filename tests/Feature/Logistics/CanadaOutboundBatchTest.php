<?php

namespace Tests\Feature\Logistics;

use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Logistics\Application\OverseaWarehouseReviewService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use App\Modules\Logistics\Application\OverseaWarehouseQueueQuery;
use App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch;
use App\Modules\Logistics\Application\Wlwy\CanadaTrackingRefresh;
use App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation;
use App\Modules\Logistics\Experience\Jobs\ProcessCanadaOutboundBatch;
use App\Modules\Logistics\Infrastructure\Wlwy\CanadaReadGateway;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class CanadaOutboundBatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['wlwy.ca_inventory_apply_enabled' => true, 'wlwy.ca_customer_code' => 'CA-FIXTURE',
            'wlwy.ca_batch_read_enabled' => true, 'warehouse_final_sku.require_verified_mapping' => true]);
    }

    private function operator(bool $write = true): User
    {
        $user = User::factory()->create(['is_active' => true, 'permission_mode' => 'role']);
        $role = Role::create(['key' => 'ca-fixture-'.uniqid(), 'label' => 'CA test']);
        foreach ($write ? ['logistics.view', 'logistics.operate'] : ['logistics.view'] as $key) {
            $role->permissions()->firstOrCreate(['key' => $key], ['label' => $key]);
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function order(User $actor, string $suffix, bool $reviewed = true): Order
    {
        $w = Warehouse::where('code', 'CA')->firstOrFail();
        $p = Product::create(['sku' => 'CA-TEST-'.$suffix, 'name' => 'Synthetic SKU', 'is_active' => true]);
        ProductWarehouseSku::create(['product_id' => $p->id, 'warehouse_id' => $w->id, 'sku' => 'CA-PHYSICAL-'.$suffix, 'is_active' => true, 'verified_at' => now()]);
        UsNyStockClock::utc(fn () => WarehouseInventory::create(['warehouse_id' => $w->id, 'product_id' => $p->id,
            'quantity_on_hand' => 25, 'quantity_reserved' => 0, 'provider_available_quantity' => 25, 'provider_stock_synced_at' => now()]));
        $o = Order::create(['internal_order_number' => 'CA-BATCH-'.$suffix, 'erp_order_id' => 'C999'.$suffix.'-007',
            'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => now()->toDateString(), 'order_status' => 'pending_shipment']);
        $o->address()->create(['recipient_name' => 'Synthetic recipient', 'phone' => '10000000000', 'country' => 'CA', 'province_state' => 'ON',
            'city' => 'Toronto', 'address_line_1' => '1 Test St', 'postal_code' => 'M5V 1A1']);
        $o->items()->create(['product_id' => $p->id, 'sku' => $p->sku, 'product_summary' => 'Synthetic', 'quantity' => 1, 'unit_price' => 10, 'line_revenue' => 10]);
        $s = $o->shipment()->create(['warehouse_id' => $w->id, 'shipment_status' => 'pending', 'warehouse_selection_source' => 'manual', 'carrier' => 'Canada Post']);
        if ($reviewed) {
            $s->overseaReview()->create(['status' => 'approved', 'reviewed_warehouse_id' => $w->id, 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
        }
        DB::transaction(fn () => app(UsNyAllocationReservation::class)->sync($o, $w->id, $actor, 'CA'));
        WarehouseOpenApiConnection::updateOrCreate(['warehouse_id' => $w->id, 'provider' => 'wlwy'], [
            'oms_warehouse_code' => 'CA02', 'app_key_encrypted' => 'synthetic-key', 'app_secret_encrypted' => 'synthetic-secret']);

        return $o->fresh();
    }

    private function start(User $actor, array $orders): string
    {
        $ids = implode(',', array_map(fn ($o) => $o->id, $orders));
        $this->actingAs($actor)->withSession(['_token' => 'ca-test-token'])->withHeader('X-CSRF-TOKEN', 'ca-test-token');
        $p = $this->getJson('/logistics/oversea/ca/wlwy/batch/preview?scope=selected&order_ids='.$ids)
            ->assertOk()->assertJsonPath('count', count($orders))->json();

        return $this->postJson('/logistics/oversea/ca/wlwy/batch/start', [
            'scope' => 'selected', 'order_ids' => $ids, 'fingerprint' => $p['fingerprint'], 'confirmation' => 'CONFIRM_CA_BATCH_'.count($orders)])
            ->assertStatus(202)->json('batch_id');
    }

    private function productionFixture(): void
    {
        $this->app->instance('env', 'production');
        config(['wlwy.ca_dispatch_enabled' => true, 'wlwy.ca_dispatch_owner_approved' => true,
            'wlwy.ca_duplicate_contract_verified' => true, 'wlwy.ca_batch_contract_verified' => true,
            'wlwy.ca_operator_batch_enabled' => true, 'wlwy.ca_min_order_id' => 1]);
    }

    public function test_selected_dev_batch_runs_sequentially_no_provider_io_and_denies_viewer(): void
    {
        $actor = $this->operator();
        $first = $this->order($actor, '01');
        $second = $this->order($actor, '02');
        $other = $this->order($actor, '03');
        Http::fake();
        Queue::fake();
        $id = $this->start($actor, [$first, $second]);
        Queue::assertPushed(ProcessCanadaOutboundBatch::class, fn ($job) => $job->batchId === $id);
        app(CanadaOutboundBatch::class)->drain(1);
        $this->getJson('/logistics/oversea/ca/wlwy/batch/'.$id.'/status')->assertOk()->assertJsonPath('processed', 1);
        app(CanadaOutboundBatch::class)->drain(1);
        $this->getJson('/logistics/oversea/ca/wlwy/batch/'.$id.'/status')->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('items.0.status', 'simulated')->assertJsonPath('items.1.status', 'simulated');
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $other->id]);
        $this->actingAs($this->operator(false))->postJson('/logistics/oversea/ca/wlwy/batch/start', [])->assertForbidden();
        $this->getJson('/logistics/oversea/ca/wlwy/batch/'.$id.'/status')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_dev_job_executes_only_its_own_simulation(): void
    {
        $actor = $this->operator();
        $order = $this->order($actor, '31');
        Http::fake();
        Queue::fake();
        $id = $this->start($actor, [$order]);
        (new ProcessCanadaOutboundBatch($id))->handle(app(CanadaOutboundBatch::class));
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $order->id, 'status' => 'simulated']);
        Http::assertNothingSent();
    }

    public function test_fake_live_batch_skips_existing_order_and_recovers_valid_tracking_without_resend(): void
    {
        $actor = $this->operator();
        $duplicate = $this->order($actor, '11');
        $good = $this->order($actor, '12');
        $this->assertSame('Ontario', $good->address->province_state);
        $this->productionFixture();
        $creates = 0;
        $visible = false;
        Http::fake(['https://api.wlwytech.com/router/api/service*' => function (Request $req) use (&$creates, &$visible) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $b = $req->data();
            $method = $q['method'];
            if ($method === 'fu.wms.sku.getlist') {
                return Http::response(['result' => '1', 'data' => ['skulist' => array_map(fn ($sku) => ['sku_code' => $sku, 'sku_id' => 'SKU-ID', 'customer_code' => 'CA-FIXTURE', 'include_batch' => 'N', 'expired_date' => 'N'], $b['lstsku'])], 'errors' => null]);
            }
            if ($method === 'fu.wms.outbound.create') {
                $creates++;
                $this->assertSame('C99912', $b['ref_no']);
                $this->assertSame('CA02', $b['from_warehouse_code']);
                $this->assertSame('ON', $b['oconsignment_desc']['state']);
                $this->assertSame('CAPOST', $b['logistics_service_info']['logistics_product_code']);
                $this->assertSame('CA-PHYSICAL-12', $b['oconsignment_sku'][0]['sku_code']);

                return Http::response(['result' => '1', 'data' => ['consignment_no' => 'OMS-12'], 'errors' => null]);
            }
            $ref = $b['ref_no'][0];
            $rows = ($ref === 'C99911' || ($ref === 'C99912' && $visible)) ? [
                ['ref_no' => strtolower($ref), 'from_warehouse_code' => 'CA02', 'consignment_no' => $ref === 'C99911' ? 'OMS-11' : 'OMS-12',
                    'status' => 'C', 'logistics_product_code' => 'CAPOST', 'shipping_no' => '1234567890123456']] : [];

            return Http::response(['result' => '1', 'data' => ['consignmentlist' => $rows], 'errors' => null]);
        }]);
        $id = $this->start($actor, [$duplicate, $good]);
        $this->assertTrue(CanadaOutboundBatch::guarded($good->id));
        app(CanadaOutboundBatch::class)->drain();
        $this->assertSame(1, $creates);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $duplicate->id, 'status' => 'exception', 'result_code' => 'CA_EXISTING_NO_CREATE']);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $good->id, 'status' => 'accepted']);
        $this->assertNull($good->fresh()->shipment->tracking_number);
        $this->assertSame('exceptions', app(OverseaWarehouseQueueQuery::class)->destination($duplicate->id));
        $visible = true;
        $this->assertSame(1, app(CanadaTrackingRefresh::class)->run()['staged']);
        $this->assertSame('1234567890123456', $good->fresh()->shipment->tracking_number);
        $this->assertSame('pending', $good->fresh()->shipment->shipment_status);
        $this->assertSame('issued', app(OverseaWarehouseQueueQuery::class)->destination($good->id));
        $this->assertSame(0, app(CanadaTrackingRefresh::class)->run()['staged']);
        app(CanadaOutboundBatch::class)->drain();
        $this->assertSame(1, $creates);
    }

    public function test_status_lookup_rejects_case_collisions_before_network_and_unrelated_references(): void
    {
        $actor = $this->operator();
        $this->order($actor, '41');
        $connection = WarehouseOpenApiConnection::where('provider', 'wlwy')->firstOrFail();
        $gateway = app(CanadaReadGateway::class);
        Http::fake(['https://api.wlwytech.com/router/api/service*' => Http::response([
            'result' => '1', 'data' => ['consignmentlist' => [
                ['ref_no' => 'c99942', 'from_warehouse_code' => 'CA02', 'consignment_no' => 'OTHER'],
            ]], 'errors' => null,
        ])]);
        try {
            $gateway->exactStatuses($connection, ['C99941', 'c99941']);
            $this->fail('Ambiguous reference normalization must fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('CA_REFERENCE_INVALID', $e->getMessage());
        }
        Http::assertNothingSent();
        $this->expectExceptionMessage('CA_STATUS_IDENTITY_CONFLICT');
        $gateway->exactStatus($connection, 'C99941');
    }

    public function test_operator_releases_only_precreate_failure_for_selected_second_push(): void
    {
        $actor = $this->operator();
        $o = $this->order($actor, '31');
        $this->productionFixture();
        $fails = true;
        $creates = 0;
        Http::fake(['https://api.wlwytech.com/router/api/service*' => function (Request $req) use (&$fails, &$creates) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            if ($q['method'] === 'fu.wms.outbound.getorderstatus') {
                if ($fails) {
                    throw new ConnectionException('synthetic preflight failure');
                }

                return Http::response(['result' => '1', 'data' => ['consignmentlist' => []], 'errors' => null]);
            }
            if ($q['method'] === 'fu.wms.sku.getlist') {
                return Http::response(['result' => '1', 'data' => ['skulist' => array_map(fn ($sku) => ['sku_code' => $sku, 'sku_id' => 'SKU-ID', 'customer_code' => 'CA-FIXTURE', 'include_batch' => 'N', 'expired_date' => 'N'], $req->data()['lstsku'])], 'errors' => null]);
            }
            if ($q['method'] === 'fu.wms.outbound.create') {
                $creates++;

                return Http::response(['result' => '1', 'data' => ['consignment_no' => 'OMS-31'], 'errors' => null]);
            }
            throw new RuntimeException('Unexpected synthetic request');
        }]);
        $this->start($actor, [$o]);
        app(CanadaOutboundBatch::class)->drain();
        self::assertSame(0, $creates);
        $prior = DB::table('wlwy_ca_batch_items')->where('order_id', $o->id)->first();
        self::assertSame('blocked', $prior->status);
        $this->postJson('/logistics/orders/'.$o->id.'/resolve-workbench-exception', [
            'expected_workflow_revision' => $o->fresh()->workflow_revision,
        ])->assertOk()->assertJsonPath('destination', 'pending');
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['id' => $prior->id, 'status' => 'retry_released', 'result_code' => 'CA_TRANSPORT_UNCERTAIN']);
        self::assertSame(0, app(CanadaOutboundBatch::class)->preview(null)['count']);
        $fails = false;
        $this->start($actor, [$o]);
        app(CanadaOutboundBatch::class)->drain();
        self::assertSame(1, $creates);
        self::assertSame(2, DB::table('wlwy_ca_batch_items')->where('order_id', $o->id)->count());
        self::assertSame(0, app(CanadaOutboundBatch::class)->preview([$o->id])['count']);
    }


    public function test_legacy_id_cutoff_is_not_a_gate_and_true_shortage_is_isolated(): void
    {
        $actor = $this->operator();
        $old = $this->order($actor, '61');
        $bad = $this->order($actor, '62');
        $this->productionFixture();
        config(['wlwy.ca_min_order_id' => 8501]);
        self::assertLessThan(8501, $old->id);
        self::assertTrue(CanadaOutboundBatch::liveAllowed($old->id));
        config(['wlwy.ca_canary_order_id' => $bad->id]);
        self::assertFalse(CanadaOutboundBatch::liveAllowed($old->id));
        config(['wlwy.ca_canary_order_id' => 0, 'wlwy.ca_dispatch_owner_approved' => false]);
        self::assertFalse(CanadaOutboundBatch::liveAllowed($old->id));
        config(['wlwy.ca_dispatch_owner_approved' => true]);
        $this->releaseHold($bad, $actor);
        WarehouseInventory::where('product_id', $bad->items()->first()->product_id)->update(['quantity_on_hand' => 0, 'provider_available_quantity' => 0]);
        Http::fake();
        $ids = implode(',', [$old->id, $bad->id]);
        $this->actingAs($actor)->withSession(['_token' => 'ca-test-token'])->withHeader('X-CSRF-TOKEN', 'ca-test-token');
        $p = $this->getJson('/logistics/oversea/ca/wlwy/batch/preview?scope=selected&order_ids='.$ids)
            ->assertOk()->assertJsonPath('count', 1)->assertJsonPath('excluded_count', 1)
            ->assertJsonPath('items.1.blockers.0', 'CA_STOCK_RESERVED_OR_INSUFFICIENT')->json();
        $this->postJson('/logistics/oversea/ca/wlwy/batch/start', [
            'scope' => 'selected', 'order_ids' => $ids, 'fingerprint' => $p['fingerprint'], 'confirmation' => 'CONFIRM_CA_BATCH_1',
        ])->assertStatus(202)->assertJsonPath('total', 1)->assertJsonPath('excluded_items.0.order_id', $bad->id);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $old->id, 'status' => 'queued']);
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $bad->id]);
        $this->assertDatabaseHas('audit_records', ['action' => 'logistics.ca_batch_exclusions', 'actor_id' => $actor->id]);
        Http::assertNothingSent();
    }

    private function releaseHold(Order $order, User $actor): void
    {
        DB::transaction(function () use ($order, $actor) {
            $repo = app(InventoryReservationRepository::class);
            $hold = $repo->activeForOrder($order->id);
            if ($hold) $repo->release($hold['id'], $actor->id, 'synthetic_restock_fixture');
        });
    }

    public function test_restock_recreates_stock_hold_but_does_not_block_human_review_when_unavailable(): void
    {
        $actor = $this->operator();
        $good = $this->order($actor, '81');
        $bad = $this->order($actor, '82');
        foreach ([$good, $bad] as $order) {
            $this->releaseHold($order, $actor);
            $order->shipment->overseaReview()->update(['status' => 'stockout']);
        }
        WarehouseInventory::where('product_id', $bad->items()->first()->product_id)
            ->update(['quantity_on_hand' => 0, 'provider_available_quantity' => 0]);
        Http::fake();
        app(OverseaWarehouseReviewService::class)->restock($good, $actor);
        app(OverseaWarehouseReviewService::class)->restock($bad, $actor);
        $this->assertDatabaseHas('inventory_reservations', ['order_id' => $good->id, 'status' => 'reserved']);
        $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $bad->id, 'status' => 'reserved']);
        $this->assertSame('approved', $good->fresh()->shipment->overseaReview->status);
        $this->assertSame('approved', $bad->fresh()->shipment->overseaReview->status);
        $p = app(CanadaOutboundBatch::class)->preview([$good->id, $bad->id]);
        $this->assertSame(1, $p['count']);
        $this->assertSame('CA_STOCK_RESERVED_OR_INSUFFICIENT', $p['items'][1]['blockers'][0]);
        $this->assertSame(0, $p['items'][1]['stock_details'][0]['available']);
        $this->assertSame(1, $p['items'][1]['stock_details'][0]['required']);
        $this->assertNotEmpty($p['items'][1]['stock_details'][0]['sku']);
        Http::assertNothingSent();
    }

    public function test_missing_hold_repaired_only_on_confirm_and_shared_stock_excludes_one_order(): void
    {
        $actor = $this->operator();
        $first = $this->order($actor, '83');
        $second = $this->order($actor, '84');
        $this->releaseHold($first, $actor);
        $this->releaseHold($second, $actor);
        $pid = $first->items()->first()->product_id;
        $second->items()->update(['product_id' => $pid, 'sku' => $first->items()->first()->sku]);
        WarehouseInventory::where('product_id', $pid)->update(['quantity_on_hand' => 1, 'provider_available_quantity' => 1]);
        $this->productionFixture();
        Http::fake(); Queue::fake();
        $ids = [$first->id, $second->id];
        $preview = app(CanadaOutboundBatch::class)->preview($ids, $actor->id);
        $this->assertSame(2, $preview['count']);
        $this->assertTrue($preview['items'][0]['will_restore_hold']);
        $this->assertTrue($preview['items'][1]['will_restore_hold']);
        $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $first->id, 'status' => 'reserved']);
        $result = app(CanadaOutboundBatch::class)->start($actor->id, $preview['fingerprint'], $ids, 'CONFIRM_CA_BATCH_2');
        $this->assertSame(1, $result['total']);
        $this->assertSame($second->id, $result['excluded_items'][0]['order_id']);
        $this->assertSame(['CA_STOCK_RESERVED_OR_INSUFFICIENT'], $result['excluded_items'][0]['blockers']);
        $this->assertDatabaseHas('inventory_reservations', ['order_id' => $first->id, 'status' => 'reserved']);
        $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $second->id, 'status' => 'reserved']);
        $this->assertDatabaseHas('warehouse_inventory', ['product_id' => $pid, 'quantity_reserved' => 1]);
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $second->id]);
        Http::assertNothingSent();
    }

    private function split(User $actor, string $suffix): array
    {
        $parent = $this->order($actor, $suffix);
        $this->releaseHold($parent, $actor);
        $parent->shipment()->delete();
        $child = $this->order($actor, $suffix.'0');
        $child->forceFill(['fulfillment_parent_id' => $parent->id, 'fulfillment_role' => 'original',
            'fulfillment_suffix' => 'B', 'erp_order_id' => $parent->erp_order_id.'B', 'order_kind' => 'fulfillment_derived'])->save();
        return [$parent->fresh(), $child->fresh()];
    }

    public function test_split_child_has_independent_reference_and_whole_parent_cannot_be_replayed(): void
    {
        $actor = $this->operator();
        [$parent, $child] = $this->split($actor, '85');
        [$already, $blocked] = $this->split($actor, '86');
        $sibling = $this->order($actor, '8501');
        $sibling->forceFill(['fulfillment_parent_id' => $parent->id, 'fulfillment_role' => 'original',
            'fulfillment_suffix' => 'A', 'erp_order_id' => $parent->erp_order_id.'A', 'order_kind' => 'fulfillment_derived',
            'order_status' => 'shipped'])->save();
        $sibling->shipment()->update(['shipment_status' => 'shipped', 'tracking_number' => 'SYNTHETIC-SIBLING', 'shipped_at' => now()]);
        $this->releaseHold($child, $actor);
        $beforeParent = $parent->getAttributes();
        $beforeSibling = $sibling->fresh()->shipment->getAttributes();
        $this->productionFixture();
        Queue::fake();
        $creates = [];
        Http::fake(['https://api.wlwytech.com/router/api/service*' => function (Request $req) use (&$creates) {
            parse_str((string)parse_url($req->url(), PHP_URL_QUERY), $q);
            $b = $req->data();
            if ($q['method'] === 'fu.wms.sku.getlist') {
                return Http::response(['result' => '1', 'data' => ['skulist' => array_map(fn ($sku) => ['sku_code' => $sku, 'sku_id' => 'SKU-ID', 'customer_code' => 'CA-FIXTURE', 'include_batch' => 'N', 'expired_date' => 'N'], $b['lstsku'])], 'errors' => null]);
            }
            if ($q['method'] === 'fu.wms.outbound.create') {
                $creates[] = $b['ref_no'];
                return Http::response(['result' => '1', 'data' => ['consignment_no' => 'OMS-CHILD'], 'errors' => null]);
            }
            $rows = in_array('C99986', $b['ref_no'], true) ? [['ref_no' => 'c99986', 'from_warehouse_code' => 'CA02', 'consignment_no' => 'OMS-PARENT', 'status' => 'S']] : [];
            return Http::response(['result' => '1', 'data' => ['consignmentlist' => $rows], 'errors' => null]);
        }]);
        $id = $this->start($actor, [$child, $blocked]);
        app(CanadaOutboundBatch::class)->drain(5);
        $this->assertSame(['C99985B'], $creates);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $child->id, 'reference' => 'C99985B', 'status' => 'accepted']);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $blocked->id, 'status' => 'blocked', 'result_code' => 'CA_SPLIT_PARENT_ALREADY_SUBMITTED']);
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $parent->id]);
        $this->assertEquals($beforeParent, $parent->fresh()->getAttributes());
        $this->assertEquals($beforeSibling, $sibling->fresh()->shipment->getAttributes());
        $this->assertSame('completed_partial', DB::table('wlwy_ca_batches')->where('id', $id)->value('status'));
        app(CanadaOutboundBatch::class)->drain(5);
        $this->assertSame(['C99985B'], $creates);
    }

    public function test_nine_order_restaudit_six_recover_one_stale_and_two_already_tracking_are_never_replayed(): void
    {
        $actor = $this->operator();
        [$parent, $child] = $this->split($actor, '87');
        $good = [$child];
        for ($i = 90; $i < 95; $i++) $good[] = $this->order($actor, (string) $i);
        $missing = $this->order($actor, '95');
        $done = [$this->order($actor, '96'), $this->order($actor, '97')];
        $product = $child->items()->first()->product_id;
        foreach ($good as $o) {
            $this->releaseHold($o, $actor);
            $o->items()->update(['product_id' => $product, 'sku' => $child->items()->first()->sku]);
        }
        WarehouseInventory::where('product_id', $product)->update(['quantity_on_hand' => 12, 'provider_available_quantity' => 10]);
        $this->releaseHold($missing, $actor);
        WarehouseInventory::where('product_id', $missing->items()->first()->product_id)
            ->update(['quantity_on_hand' => 0, 'provider_available_quantity' => null, 'provider_stock_synced_at' => null]);
        foreach ($done as $o) $o->shipment()->update(['tracking_number' => 'ALREADY-TRACKED-'.$o->id]);
        $this->productionFixture();
        Queue::fake();
        $created = [];
        Http::fake(['https://api.wlwytech.com/router/api/service*' => function (Request $req) use (&$created) {
            parse_str((string)parse_url($req->url(), PHP_URL_QUERY), $q);
            $b = $req->data();
            if ($q['method'] === 'fu.wms.sku.getlist') {
                return Http::response(['result' => '1', 'data' => ['skulist' => array_map(fn ($sku) => ['sku_code' => $sku, 'sku_id' => 'SKU-ID', 'customer_code' => 'CA-FIXTURE', 'include_batch' => 'N', 'expired_date' => 'N'], $b['lstsku'])], 'errors' => null]);
            }
            if ($q['method'] === 'fu.wms.outbound.create') {
                $created[] = $b['ref_no'];
                return Http::response(['result' => '1', 'data' => ['consignment_no' => 'OMS-'.$b['ref_no']], 'errors' => null]);
            }
            return Http::response(['result' => '1', 'data' => ['consignmentlist' => []], 'errors' => null]);
        }]);
        $ids = array_map(fn ($o) => $o->id, [...$good, $missing, ...$done]);
        $preview = app(CanadaOutboundBatch::class)->preview($ids, $actor->id);
        $this->assertSame(6, $preview['count']);
        $this->assertSame(3, $preview['excluded_count']);
        $rows = array_column($preview['items'], null, 'order_id');
        $this->assertSame(['CA_OMS_SKU_NOT_FRESH'], $rows[$missing->id]['blockers']);
        $this->assertNull($rows[$missing->id]['stock_details'][0]['available']);
        $result = app(CanadaOutboundBatch::class)->start($actor->id, $preview['fingerprint'], $ids, 'CONFIRM_CA_BATCH_6');
        $this->assertSame(6, $result['total']);
        app(CanadaOutboundBatch::class)->drain(20);
        $this->assertCount(6, $created);
        $this->assertCount(6, array_unique($created));
        $this->assertContains('C99987B', $created);
        $this->assertNotContains('C99987', $created);
        foreach ($good as $o) {
            $this->assertDatabaseHas('inventory_reservations', ['order_id' => $o->id, 'status' => 'reserved']);
            $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $o->id, 'status' => 'accepted']);
        }
        foreach ([$missing, ...$done] as $o) $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $o->id]);
        $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $missing->id, 'status' => 'reserved']);
        $this->assertDatabaseHas('warehouse_inventory', ['product_id' => $product, 'quantity_reserved' => 6]);
        app(CanadaOutboundBatch::class)->drain(20);
        $this->assertCount(6, $created);
    }

    public function test_invalid_split_and_mismatched_hold_never_overwrite_or_block_healthy_order(): void
    {
        $actor = $this->operator();
        [$parent, $badSplit] = $this->split($actor, '98');
        $badSplit->forceFill(['fulfillment_suffix' => 'C'])->save();
        $badHold = $this->order($actor, '99');
        $badHold->items()->update(['quantity' => 2]);
        $good = $this->order($actor, '100');
        $this->productionFixture();
        Http::fake(); Queue::fake();
        $ids = [$badSplit->id, $badHold->id, $good->id];
        $preview = app(CanadaOutboundBatch::class)->preview($ids, $actor->id);
        $this->assertSame(1, $preview['count']);
        $rows = array_column($preview['items'], null, 'order_id');
        $this->assertSame(['CA_SPLIT_IDENTITY_INVALID'], $rows[$badSplit->id]['blockers']);
        $this->assertSame(['CA_HOLD_MISMATCH'], $rows[$badHold->id]['blockers']);
        $this->assertFalse($rows[$good->id]['will_restore_hold']);
        $result = app(CanadaOutboundBatch::class)->start($actor->id, $preview['fingerprint'], $ids, 'CONFIRM_CA_BATCH_1');
        $this->assertSame(1, $result['total']);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $good->id, 'status' => 'queued']);
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $badSplit->id]);
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $badHold->id]);
        $hold = app(InventoryReservationRepository::class)->activeForOrder($badHold->id);
        $this->assertSame(1, (int)$hold['items'][0]['quantity']);
        Http::assertNothingSent();
    }

    public function test_missing_hold_dry_run_does_not_reserve_or_contact_oms(): void
    {
        $actor = $this->operator();
        $order = $this->order($actor, '101');
        $this->releaseHold($order, $actor);
        Http::fake(); Queue::fake();
        $id = $this->start($actor, [$order]);
        app(CanadaOutboundBatch::class)->drain();
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['batch_id' => $id, 'order_id' => $order->id, 'status' => 'simulated']);
        $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $order->id, 'status' => 'reserved']);
        Http::assertNothingSent();
    }

    public function test_changed_order_does_not_rollback_unchanged_orders_or_include_newly_ready_orders(): void
    {
        $actor = $this->operator();
        $changed = $this->order($actor, '63');
        $good = $this->order($actor, '64');
        Http::fake();
        Queue::fake();
        $this->actingAs($actor);
        $p = $this->getJson('/logistics/oversea/ca/wlwy/batch/preview?scope=all')
            ->assertOk()->assertJsonPath('count', 2)->json();
        $changed->address()->update(['address_line_1' => '2 Changed St']);
        $new = $this->order($actor, '65');
        $response = $this->postJson('/logistics/oversea/ca/wlwy/batch/start', [
            'scope' => 'all', 'order_ids' => '', 'fingerprint' => $p['fingerprint'], 'confirmation' => 'CONFIRM_CA_BATCH_2',
        ])->assertStatus(202)->assertJsonPath('total', 1)->assertJsonPath('excluded_items.0.order_id', $changed->id)
            ->assertJsonPath('excluded_items.0.blockers.0', 'CA_ORDER_CHANGED')->json();
        app(CanadaOutboundBatch::class)->drain(5);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $good->id, 'status' => 'simulated']);
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $changed->id]);
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $new->id]);
        $this->assertDatabaseHas('wlwy_ca_batches', ['id' => $response['batch_id'], 'status' => 'completed']);
        $this->getJson('/logistics/oversea/ca/wlwy/batch/'.$response['batch_id'].'/status')
            ->assertOk()->assertJsonPath('excluded_items.0.order_id', $changed->id);
        $this->postJson('/logistics/oversea/ca/wlwy/batch/start', [
            'scope' => 'all', 'order_ids' => '', 'fingerprint' => $p['fingerprint'], 'confirmation' => 'CONFIRM_CA_BATCH_2',
        ])->assertConflict()->assertJsonPath('error_code', 'CA_BATCH_STALE');
        Http::assertNothingSent();
    }

    public function test_existing_reference_isolated_and_distinct_batch_can_queue_while_first_is_queued(): void
    {
        $actor = $this->operator();
        $prior = $this->order($actor, '66');
        $conflicting = $this->order($actor, '67');
        $good = $this->order($actor, '68');
        $this->productionFixture();
        Http::fake();
        $firstBatch = $this->start($actor, [$prior]);
        // A separate claim for the physical reference must block only that
        // reference, never another intact order in the same selection.
        DB::table('wlwy_ca_batch_items')->where('batch_id', $firstBatch)
            ->update(['reference' => app(\App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference::class)->canada($conflicting)]);
        $ids = implode(',', [$conflicting->id, $good->id]);
        $p = $this->getJson('/logistics/oversea/ca/wlwy/batch/preview?scope=selected&order_ids='.$ids)
            ->assertOk()->assertJsonPath('count', 2)->json();
        $this->postJson('/logistics/oversea/ca/wlwy/batch/start', [
            'scope' => 'selected', 'order_ids' => $ids, 'fingerprint' => $p['fingerprint'], 'confirmation' => 'CONFIRM_CA_BATCH_2',
        ])->assertStatus(202)->assertJsonPath('total', 1)
            ->assertJsonPath('excluded_items.0.order_id', $conflicting->id)
            ->assertJsonPath('excluded_items.0.blockers.0', 'CA_REFERENCE_ALREADY_CLAIMED');
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $conflicting->id]);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $good->id, 'status' => 'queued']);
        self::assertSame(2, DB::table('wlwy_ca_batches')->where('status', 'queued')->count());
        Http::assertNothingSent();
    }

    public function test_preview_cannot_be_used_by_another_operator_and_zero_eligible_no_job(): void
    {
        $actor = $this->operator();
        $other = $this->operator();
        $o = $this->order($actor, '69');
        Http::fake();
        Queue::fake();
        $this->actingAs($actor);
        $p = $this->getJson('/logistics/oversea/ca/wlwy/batch/preview?scope=selected&order_ids='.$o->id)
            ->assertOk()->assertJsonPath('count', 1)->json();
        $body = ['scope' => 'selected', 'order_ids' => (string) $o->id, 'fingerprint' => $p['fingerprint'],
            'confirmation' => 'CONFIRM_CA_BATCH_1'];
        $this->actingAs($other)->postJson('/logistics/oversea/ca/wlwy/batch/start', $body)
            ->assertConflict()->assertJsonPath('error_code', 'CA_BATCH_STALE');
        $o->address()->update(['address_line_1' => '3 Updated St']);
        $this->actingAs($actor)->postJson('/logistics/oversea/ca/wlwy/batch/start', $body)
            ->assertStatus(202)->assertJsonPath('total', 0)->assertJsonPath('status', 'completed_partial')
            ->assertJsonPath('excluded_items.0.order_id', $o->id);
        Queue::assertNotPushed(ProcessCanadaOutboundBatch::class);
        $this->assertDatabaseMissing('wlwy_ca_batch_items', ['order_id' => $o->id]);
        Http::assertNothingSent();
    }


    public function test_worker_keeps_specific_precreate_failure_and_continues_other_order(): void
    {
        $actor = $this->operator();
        $bad = $this->order($actor, '71');
        $good = $this->order($actor, '72');
        Http::fake();
        Queue::fake();
        $id = $this->start($actor, [$bad, $good]);
        $bad->address()->update(['postal_code' => '']);
        app(CanadaOutboundBatch::class)->drain(5);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $bad->id, 'status' => 'blocked', 'result_code' => 'CA_ADDRESS_INCOMPLETE']);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $good->id, 'status' => 'simulated']);
        $this->assertDatabaseHas('wlwy_ca_batches', ['id' => $id, 'status' => 'completed_partial']);
        Http::assertNothingSent();
    }

    public function test_fake_live_create_timeout_stays_uncertain_and_never_retries(): void
    {
        $actor = $this->operator();
        $o = $this->order($actor, '21');
        $this->productionFixture();
        $creates = 0;
        Http::fake(['https://api.wlwytech.com/router/api/service*' => function (Request $req) use (&$creates) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            if ($q['method'] === 'fu.wms.sku.getlist') {
                return Http::response(['result' => '1', 'data' => ['skulist' => array_map(fn ($sku) => ['sku_code' => $sku, 'sku_id' => 'SKU-ID', 'customer_code' => 'CA-FIXTURE', 'include_batch' => 'N', 'expired_date' => 'N'], $req->data()['lstsku'])], 'errors' => null]);
            }
            if ($q['method'] === 'fu.wms.outbound.create') {
                $creates++;
                throw new ConnectionException('synthetic timeout');
            }

            return Http::response(['result' => '1', 'data' => ['consignmentlist' => []], 'errors' => null]);
        }]);
        $this->start($actor, [$o]);
        app(CanadaOutboundBatch::class)->drain();
        app(CanadaOutboundBatch::class)->drain();
        app(CanadaTrackingRefresh::class)->run();
        $this->assertSame(1, $creates);
        $this->assertDatabaseHas('wlwy_ca_batch_items', ['order_id' => $o->id, 'status' => 'uncertain']);
        $this->assertNull($o->fresh()->shipment->tracking_number);
        $this->assertSame('exceptions', app(OverseaWarehouseQueueQuery::class)->destination($o->id));
        $this->assertSame(0, app(CanadaOutboundBatch::class)->preview([$o->id])['count']);
        $this->postJson('/logistics/orders/'.$o->id.'/resolve-workbench-exception', [
            'expected_workflow_revision' => $o->fresh()->workflow_revision,
        ])->assertConflict();
        self::assertSame(1, $creates);
    }
}
