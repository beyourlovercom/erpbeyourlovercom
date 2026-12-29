<?php

namespace Tests\Feature\Logistics;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\Domestic\DomesticDispatchEligibility;
use App\Modules\Logistics\Application\Domestic\DomesticPendingBatchExporter;
use App\Modules\Logistics\Application\Domestic\SpeedaCustomsRules;
use App\Modules\Logistics\Application\Domestic\SpeedaFullFulfillment;
use App\Modules\Logistics\Application\Domestic\SpeedaOutboundExporter;
use App\Modules\Logistics\Application\Domestic\SpeedaPendingDispatch;
use App\Modules\Logistics\Application\Domestic\SpeedaReadbackApply;
use App\Modules\Logistics\Application\Domestic\SpeedaReadbackPoll;
use App\Modules\Logistics\Application\Domestic\SpeedaReadbackPreview;
use App\Modules\Logistics\Experience\Jobs\ProcessSpeedaPendingOrder;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Speeda\HualeiGateway;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Application\ProductCustomsProfile;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingGateway;
use App\Modules\Sync\Infrastructure\Models\SyncRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class SpeedaApiCandidateTest extends TestCase
{
    use RefreshDatabase;

    private function setupGateway(bool $existing = false): void
    {
        config([
            'speeda_outbound.base_url' => 'https://speeda.example.test',
            'speeda_outbound.print_url' => 'https://print.example.test',
            'speeda_outbound.username' => 'synthetic',
            'speeda_outbound.password' => 'synthetic-secret',
            'speeda_outbound.create_enabled' => true,
            'speeda_outbound.label_enabled' => true,
            'warehouse_final_sku.require_verified_mapping' => false,
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://speeda.example.test/getProductList.htm' => Http::response([['product_id' => '2902', 'product_shortname' => 'SD标准挂号-带电']]),
            'https://speeda.example.test/selectAuth.htm' => Http::response(['ack' => 'true', 'customer_id' => '1', 'customer_userid' => '2']),
            'https://speeda.example.test/createOrderApi.htm' => Http::response(['ack' => 'true', 'order_id' => '12345', 'reference_number' => 'C99999-007', 'tracking_number' => 'TEST123456']),
            'https://speeda.example.test/getOrderTrackingNumber.htm' => fn () => ($existing || Http::recorded(fn ($request) => str_ends_with($request->url(), '/createOrderApi.htm'))->isNotEmpty())
                ? Http::response(['status' => '200', 'order_id' => '12345', 'order_customerinvoicecode' => 'C99999-007', 'order_serveinvoicecode' => 'TEST123456'])
                : Http::response(['status' => false, 'msg' => '单号不存在', 'order_id' => '', 'order_customerinvoicecode' => '']),
            'https://print.example.test/order/FastRpt/PDF_NEW.aspx' => Http::response("%PDF-1.4\n%%EOF", 200, ['Content-Type' => 'application/pdf']),
        ]);
    }

    private function order(string $carrier = '4PX', int $number = 99999): Order
    {
        $c = Carrier::query()->where('name', '4PX')->firstOrFail();
        $s = $c->services()->where('service_value', 'SD标准挂号-带电')->firstOrFail();
        $o = Order::create(['internal_order_number' => 'SPEEDA-SYNTHETIC-'.$number, 'erp_order_id' => 'C'.$number.'-007',
            'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => now()->toDateString(),
            'order_status' => 'pending_shipment', 'currency' => 'USD']);
        $o->address()->create(['country' => 'US', 'recipient_name' => 'Synthetic', 'phone' => '000',
            'city' => 'Test City', 'postal_code' => '99999', 'address_line_1' => 'Test Road']);
        $p = Product::firstOrCreate(['sku' => 'SYNTHETIC'], ['name' => 'Synthetic', 'source_type' => 'manual', 'product_type' => 'simple']);
        $p->update(['customs_us_title' => 'Synthetic item', 'customs_us_chinese_title' => '测试商品',
            'customs_us_unit_usd' => '10.00', 'customs_us_evidence' => 'Synthetic valuation record']);
        $o->items()->create(['sku' => 'SYNTHETIC', 'product_id' => $p->id, 'product_summary' => 'Synthetic', 'quantity' => 2, 'unit_price' => 10, 'line_revenue' => 20]);
        $o->shipment()->create(['warehouse_id' => Warehouse::query()->where('code', 'FACTORY')->firstOrFail()->id,
            'shipment_status' => 'pending', 'carrier_selection_source' => 'manual', 'carrier' => $carrier, 'service' => $s->service_value, 'carrier_service_id' => $s->id]);

        $o->operationalMarkers()->create(['marker' => 'domestic_reviewed', 'marked_at' => now()]);

        return $o;
    }

    public function test_batch_readback_matches_by_reference_not_response_position(): void
    {
        config(['speeda_outbound.base_url' => 'https://speeda.example.test']);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => 'C90003-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST003'],
                ['status' => 'false', 'msg' => '单号不存在', 'order_customerinvoicecode' => 'C90001-007,C90002-007,C90003-007'],
                ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1235', 'order_serveinvoicecode' => 'TEST001'],
            ],
        ])]);
        $rows = app(HualeiGateway::class)->batchLookup(['C90001-007', 'C90002-007', 'C90003-007']);
        $this->assertSame('TEST001', $rows['C90001-007']['tracking_number']);
        $this->assertSame('not_confirmed', $rows['C90002-007']['status']);
        $this->assertSame('TEST003', $rows['C90003-007']['tracking_number']);
        $this->assertFalse($rows['C90003-007']['account_verified']);
        Http::assertSentCount(1);
    }

    public function test_partial_provider_failure_and_distinct_transfer_numbers_do_not_abort_siblings(): void
    {
        $orders = [];
        for ($i = 1; $i <= 13; $i++) $orders[$i] = $this->order('4PX', 90000 + $i);
        config([
            'speeda_outbound.base_url' => 'https://speeda.example.test',
            'speeda_outbound.readback_poll_enabled' => true,
            'speeda_outbound.readback_auto_enabled' => true,
            'speeda_outbound.tracking_confirmation_enabled' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => function ($request) {
            $rows = [];
            foreach (explode(',', $request['documentCode']) as $ref) {
                $n = (int) substr($ref, 1, 5) - 90000;
                $row = ['status' => $n === 4 ? '402' : '200', 'order_customerinvoicecode' => $ref,
                    'order_id' => (string) (10000 + $n), 'order_serveinvoicecode' => $n === 4 ? '' : 'TRACK'.$n];
                if ($n !== 4 && $n <= 8) $row['order_transfercode'] = 'TRANSFER'.$n;
                if ($n !== 4) $row['childno'] = ['CHILD'.$n];
                $rows[] = $row;
            }
            return Http::response(['success' => true, 'code' => 200, 'data' => array_reverse($rows)]);
        }]);
        $poll = app(SpeedaReadbackPoll::class);
        $this->assertSame('ok', $poll->run()['status']);
        foreach ($orders as $n => $order) {
            $s = $order->shipment()->firstOrFail();
            $cached = $poll->cached($order->id);
            if ($n === 4) {
                $this->assertSame('provider_error', $cached['status']);
                $this->assertSame('402', $cached['provider_status_code']);
                $this->assertNull($s->tracking_number);
                $this->assertSame('pending', $s->shipment_status);
            } else {
                $this->assertSame('TRACK'.$n, $s->tracking_number);
                $this->assertSame('tracking_confirmed', $cached['status']);
                $this->assertSame('shipped', $s->shipment_status);
                $this->assertSame($n <= 8 ? 'TRANSFER'.$n : '', $cached['transfer_number']);
            }
        }
        $this->assertSame(12, DB::table('order_operational_markers')->where('marker', 'speeda_tracking_policy_confirmed')->count());
        $this->assertSame('ok', $poll->run()['status']);
        $this->assertSame(12, DB::table('order_operational_markers')->where('marker', 'speeda_tracking_policy_confirmed')->count());
        $this->assertDatabaseCount('sync_outbox', 0);
    }

    public function test_exact_recovery_receipt_hash_change_refuses_before_any_write(): void
    {
        $order = $this->order('4PX', 90001);
        config(['speeda_outbound.base_url' => 'https://speeda.example.test',
            'speeda_outbound.readback_poll_enabled' => true, 'speeda_outbound.readback_auto_enabled' => true,
            'speeda_outbound.tracking_confirmation_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [[
                'status' => '200', 'order_customerinvoicecode' => 'C90001-007',
                'order_id' => '1234', 'order_serveinvoicecode' => 'NEW-TRACK',
            ]],
        ])]);
        $apply = app(SpeedaReadbackApply::class);
        $before = $order->shipment()->firstOrFail()->getAttributes();
        $this->assertSame('auto_receipt_changed', $apply->applyAutomatic($order->id, hash('sha256', 'OLD-TRACK'))['status']);
        $this->assertSame($before, $order->shipment()->firstOrFail()->getAttributes());
        $this->assertDatabaseMissing('order_operational_markers', ['order_id' => $order->id, 'marker' => 'speeda_auto_readback_applied']);
        $this->assertDatabaseCount('sync_outbox', 0);
        $this->assertSame('tracking_confirmed', $apply->applyAutomatic($order->id, hash('sha256', 'NEW-TRACK'))['status']);
        $this->assertSame('NEW-TRACK', $order->shipment()->firstOrFail()->tracking_number);
    }

    public function test_batch_empty_response_and_multi_parcel_remain_non_actionable(): void
    {
        config(['speeda_outbound.base_url' => 'https://speeda.example.test']);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::sequence()
            ->push(['success' => true, 'code' => 200, 'data' => []])
            ->push(['success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1234',
                    'order_serveinvoicecode' => 'TEST001', 'childno' => ['A', 'B']],
            ]])]);
        $gateway = app(HualeiGateway::class);
        $this->assertSame('not_confirmed', $gateway->batchLookup(['C90001-007'])['C90001-007']['status']);
        $this->assertSame('manual_review', $gateway->batchLookup(['C90001-007'])['C90001-007']['status']);
    }

    public function test_batch_readback_rejects_unrequested_reference(): void
    {
        config(['speeda_outbound.base_url' => 'https://speeda.example.test']);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => 'OTHER-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST003'],
            ],
        ])]);
        $this->expectExceptionMessage('SPEEDA_BATCH_SCOPE_MISMATCH');
        app(HualeiGateway::class)->batchLookup(['C90001-007']);
    }

    public function test_batch_readback_rejects_duplicate_tracking(): void
    {
        config(['speeda_outbound.base_url' => 'https://speeda.example.test']);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST001'],
                ['status' => '200', 'order_customerinvoicecode' => 'C90002-007', 'order_id' => '1235', 'order_serveinvoicecode' => 'TEST001'],
            ],
        ])]);
        $this->expectExceptionMessage('SPEEDA_BATCH_DUPLICATE_TRACKING');
        app(HualeiGateway::class)->batchLookup(['C90001-007', 'C90002-007']);
    }

    public function test_readback_preview_is_only_for_4px_and_never_writes_tracking(): void
    {
        $o = $this->order('4PX', 90001);
        $other = $this->order('Weship', 90002);
        config(['speeda_outbound.base_url' => 'https://speeda.example.test']);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST001'],
            ],
        ])]);
        $r = app(SpeedaReadbackPreview::class)->preview([$o->id, $other->id]);
        $this->assertTrue($r['preview']);
        $this->assertCount(1, $r['rows']);
        $this->assertSame('matched', $r['rows'][0]['status']);
        $this->assertSame($o->id, $r['rows'][0]['order_id']);
        $this->assertSame('1234', $r['rows'][0]['provider_order_id']);
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
        $this->assertNull($other->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['documentCode'] === 'C90001-007');
    }

    public function test_readback_route_requires_logistics_execution_and_preserves_pending(): void
    {
        $o = $this->order('4PX', 90001);
        $other = $this->order('Weship', 90002);
        config(['speeda_outbound.base_url' => 'https://speeda.example.test']);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST001'],
            ],
        ])]);
        $this->actingAs($this->operator(false))->postJson('/logistics/china/speeda/readback', ['order_ids' => [$o->id]])->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($this->operator())->postJson('/logistics/china/speeda/readback', ['order_ids' => [$o->id, $other->id]])
            ->assertOk()->assertJsonPath('preview', true)->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.order_id', $o->id)->assertJsonPath('rows.0.tracking_number', 'TEST001');
        Http::assertSentCount(1);
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
    }

    public function test_readback_apply_requires_confirmation_rechecks_and_saves_only_pending_tracking(): void
    {
        $o = $this->order('4PX', 90001);
        config(['speeda_outbound.base_url' => 'https://speeda.example.test', 'speeda_outbound.readback_apply_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST001'],
            ],
        ])]);
        $actor = $this->operator();
        $row = app(SpeedaReadbackPreview::class)->preview([$o->id])['rows'][0];
        $url = '/logistics/china/orders/'.$o->id.'/speeda-readback-apply';
        $body = ['review_token' => $row['review_token'], 'verified_tracking' => 'TEST001', 'account_reviewed' => true];
        $this->actingAs($this->operator(false))->postJson($url, $body)->assertForbidden();
        $this->actingAs($actor)->postJson($url, $body + [])->assertOk()->assertJsonPath('status', 'saved');
        $this->assertSame('TEST001', $o->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertNull($o->shipment()->firstOrFail()->shipped_at);
        $this->assertSame('pending_shipment', $o->fresh()->order_status->value);
        $this->postJson($url, $body)->assertConflict();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/getOrderTrackingNumberBatch.htm'));
        $this->assertDatabaseHas('shipments', ['order_id' => $o->id, 'tracking_number' => 'TEST001', 'carrier' => '4PX']);
    }

    public function test_tracking_confirmation_policy_reuses_authorized_manual_readback_route(): void
    {
        $o = $this->order('4PX', 90001);
        $o->update(['order_kind' => 'kol_fulfillment']);
        $this->autoReadbackFixture($o);
        config(['speeda_outbound.readback_apply_enabled' => true,
            'speeda_outbound.tracking_confirmation_enabled' => true]);
        $row = app(SpeedaReadbackPreview::class)->preview([$o->id])['rows'][0];
        $url = '/logistics/china/orders/'.$o->id.'/speeda-readback-apply';
        $body = ['review_token' => $row['review_token'], 'verified_tracking' => 'TEST001', 'account_reviewed' => true];
        $this->actingAs($this->operator(false))->postJson($url, $body)->assertForbidden();
        $this->actingAs($this->operator())->postJson($url, $body)->assertOk()
            ->assertJsonPath('status', 'tracking_confirmed')->assertJsonPath('website_sync', 'not_required');
        $this->assertSame('shipped', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertDatabaseHas('order_operational_markers', ['order_id' => $o->id, 'marker' => 'speeda_tracking_policy_confirmed']);
    }

    public function test_readback_apply_rejects_stale_carrier_and_existing_conflicting_tracking(): void
    {
        $o = $this->order('4PX', 90001);
        config(['speeda_outbound.base_url' => 'https://speeda.example.test', 'speeda_outbound.readback_apply_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST001'],
            ],
        ])]);
        $row = app(SpeedaReadbackPreview::class)->preview([$o->id])['rows'][0];
        $url = '/logistics/china/orders/'.$o->id.'/speeda-readback-apply';
        $body = ['review_token' => $row['review_token'], 'verified_tracking' => 'TEST001', 'account_reviewed' => true];
        $this->actingAs($this->operator())->postJson($url, array_replace($body, ['account_reviewed' => false]))->assertUnprocessable();
        $o->shipment()->update(['tracking_number' => 'ORIGINAL']);
        $this->postJson($url, $body)->assertConflict();
        $this->assertSame('ORIGINAL', $o->shipment()->firstOrFail()->tracking_number);
        $o->shipment()->update(['carrier' => 'Weship', 'tracking_number' => null]);
        $this->postJson($url, $body)->assertConflict();
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
    }

    public function test_readback_poll_is_gated_and_only_caches_preview(): void
    {
        $o = $this->order('4PX', 90001);
        $other = $this->order('Weship', 90002);
        config(['speeda_outbound.base_url' => 'https://speeda.example.test']);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST001'],
            ],
        ])]);
        $poll = app(SpeedaReadbackPoll::class);
        $this->assertSame('disabled', $poll->run()['status']);
        Http::assertNothingSent();
        config(['speeda_outbound.readback_poll_enabled' => true]);
        $this->assertSame(['status' => 'ok', 'count' => 1], $poll->run());
        $this->assertSame('matched', $poll->cached($o->id)['status']);
        $this->assertNull($poll->cached($other->id));
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
        Http::assertSentCount(1);
    }

    public function test_tracking_only_poll_prioritizes_blank_orders_without_changing_manual_lookup_scope(): void
    {
        $filled = $this->order('4PX', 90001);
        $filled->shipment()->update(['tracking_number' => 'EXISTING001']);
        $blank = $this->order('4PX', 90002);
        config(['speeda_outbound.base_url' => 'https://speeda.example.test',
            'speeda_outbound.readback_poll_enabled' => true,
            'speeda_outbound.readback_auto_enabled' => false,
            'speeda_outbound.full_fulfillment_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => function ($request) {
            $refs = explode(',', $request['documentCode']);

            return Http::response(['success' => true, 'code' => 200, 'data' => array_map(fn ($ref) => [
                'status' => '200', 'order_customerinvoicecode' => $ref,
                'order_id' => $ref === 'C90001-007' ? '1234' : '1235',
                'order_serveinvoicecode' => $ref === 'C90001-007' ? 'EXISTING001' : 'NEW002',
            ], $refs)]);
        }]);
        $poll = app(SpeedaReadbackPoll::class);
        $this->assertSame(['status' => 'ok', 'count' => 1], $poll->run());
        Http::assertSent(fn ($request) => $request['documentCode'] === 'C90002-007');
        $this->assertNull($poll->cached($filled->id));
        $this->assertSame('matched', $poll->cached($blank->id)['status']);
        $this->assertNull($blank->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('EXISTING001', $filled->shipment()->firstOrFail()->tracking_number);
        $this->assertCount(2, app(SpeedaReadbackPreview::class)->preview()['rows']);
        Http::assertSent(fn ($request) => $request['documentCode'] === 'C90001-007,C90002-007');
    }

    public function test_manual_readback_label_requires_matching_saved_tracking_and_permission(): void
    {
        $o = $this->order('4PX', 90001);
        $o->shipment()->update(['tracking_number' => 'TEST001']);
        config(['speeda_outbound.base_url' => 'https://speeda.example.test',
            'speeda_outbound.print_url' => 'https://print.example.test',
            'speeda_outbound.readback_label_enabled' => true, 'speeda_outbound.label_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake([
            'https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
                'success' => true, 'code' => 200, 'data' => [
                    ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST001'],
                ],
            ]),
            'https://print.example.test/order/FastRpt/PDF_NEW.aspx' => Http::response("%PDF-1.4\n%%EOF", 200, ['Content-Type' => 'application/pdf']),
        ]);
        $url = '/logistics/china/orders/'.$o->id.'/speeda-label';
        $this->actingAs($this->operator(false))->getJson($url)->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($this->operator())->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'PDF_NEW.aspx') && $request['order_id'] === '1234');
        $o->shipment()->update(['tracking_number' => 'DIFFERENT']);
        $this->getJson($url)->assertConflict();
        $this->assertCount(1, Http::recorded(fn ($request) => str_contains($request->url(), 'PDF_NEW.aspx')));
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
    }

    private function autoReadbackFixture(Order $o, string $providerId = '1234', string $reference = 'C90001-007'): void
    {
        config([
            'speeda_outbound.base_url' => 'https://speeda.example.test',
            'speeda_outbound.customer_id' => '123',
            'speeda_outbound.readback_poll_enabled' => true,
            'speeda_outbound.readback_auto_enabled' => true,
            'speeda_outbound.readback_auto_canary_order_id' => $o->id,
            'speeda_outbound.readback_auto_canary_provider_id' => $providerId,
        ]);
        config(['speeda_outbound.readback_auto_canary_identity' => app(SpeedaReadbackApply::class)->identityFingerprint($o->fresh(), $providerId)]);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
            'success' => true, 'code' => 200, 'data' => [
                ['status' => '200', 'order_customerinvoicecode' => $reference, 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST001'],
            ],
        ])]);
    }

    public function test_tracking_confirmation_policy_automatically_confirms_verified_kol_without_physical_scan(): void
    {
        $o = $this->order('4PX', 90001);
        $o->update(['order_kind' => 'kol_fulfillment']);
        $this->autoReadbackFixture($o);
        config(['speeda_outbound.tracking_confirmation_enabled' => true]);
        $poll = app(SpeedaReadbackPoll::class);
        $this->assertSame('ok', $poll->run()['status']);
        $this->assertSame('tracking_confirmed', $poll->cached($o->id)['status']);
        $this->assertSame('not_required', $poll->cached($o->id)['website_sync']);
        $this->assertSame('TEST001', $o->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('shipped', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertDatabaseHas('order_operational_markers', ['order_id' => $o->id, 'marker' => 'speeda_tracking_policy_confirmed']);
        $this->assertDatabaseCount('sync_outbox', 0);
        $this->assertSame(0, $poll->run()['count']);
    }

    public function test_exact_reference_policy_confirms_multiple_reviewed_orders_without_account_canary(): void
    {
        $one = $this->order('4PX', 90001);
        $two = $this->order('4PX', 90002);
        $three = $this->order('4PX', 90003);
        $other = $this->order('Weship', 90004);
        $unreviewed = $this->order('4PX', 90005);
        $unreviewed->operationalMarkers()->where('marker', 'domestic_reviewed')->delete();
        $three->shipment()->update(['tracking_number' => 'TEST003']);
        $three->operationalMarkers()->create(['marker' => 'speeda_auto_readback_applied', 'marked_at' => now()]);
        config([
            'speeda_outbound.base_url' => 'https://speeda.example.test',
            'speeda_outbound.readback_poll_enabled' => true,
            'speeda_outbound.readback_auto_enabled' => true,
            'speeda_outbound.tracking_confirmation_enabled' => true,
            'speeda_outbound.customer_id' => '',
            'speeda_outbound.readback_auto_canary_order_id' => 0,
            'speeda_outbound.readback_auto_canary_provider_id' => '',
            'speeda_outbound.readback_auto_canary_identity' => '',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://speeda.example.test/getOrderTrackingNumberBatch.htm' => function ($request) {
            $refs = explode(',', $request['documentCode']);
            $rows = [];
            foreach ($refs as $ref) {
                $n = (int) substr($ref, 1, 5);
                $rows[] = ['status' => '200', 'order_customerinvoicecode' => $ref,
                    'order_id' => (string) $n, 'order_serveinvoicecode' => 'TEST00'.($n - 90000)];
            }

            return Http::response(['success' => true, 'code' => 200, 'data' => array_reverse($rows)]);
        }]);
        $poll = app(SpeedaReadbackPoll::class);
        $this->assertSame('ok', $poll->run()['status']);
        foreach ([$one, $two, $three] as $i => $order) {
            $this->assertSame('tracking_confirmed', $poll->cached($order->id)['status']);
            $this->assertSame('TEST00'.($i + 1), $order->shipment()->firstOrFail()->tracking_number);
            $this->assertSame('shipped', $order->shipment()->firstOrFail()->shipment_status);
            $this->assertDatabaseHas('order_operational_markers', ['order_id' => $order->id, 'marker' => 'speeda_tracking_policy_confirmed', 'marked_by' => null]);
        }
        $this->assertNull($other->shipment()->firstOrFail()->tracking_number);
        $this->assertNull($unreviewed->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('pending', $unreviewed->shipment()->firstOrFail()->shipment_status);
        $this->assertSame('auto_blocked', $poll->cached($unreviewed->id)['status']);
        $this->assertDatabaseCount('sync_outbox', 0);
        $this->assertSame('ok', $poll->run()['status']);
        $this->assertSame(3, DB::table('order_operational_markers')->where('marker', 'speeda_tracking_policy_confirmed')->count());
    }

    public function test_exact_reference_policy_rejects_mismatched_response_without_writing(): void
    {
        $o = $this->order('4PX', 90001);
        $this->autoReadbackFixture($o, '1234', 'C90099-007');
        config(['speeda_outbound.tracking_confirmation_enabled' => true]);
        $this->assertSame('unverified', app(SpeedaReadbackPoll::class)->run()['status']);
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
    }

    public function test_auto_readback_default_off_no_network_or_write(): void
    {
        $o = $this->order('4PX', 90001);
        $this->autoReadbackFixture($o);
        config(['speeda_outbound.readback_auto_enabled' => false]);
        $apply = app(SpeedaReadbackApply::class);
        $this->assertSame('auto_not_authorized', $apply->applyAutomatic($o->id)['status']);
        Http::assertNothingSent();
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
    }

    public function test_auto_readback_only_scoped_verified_canary_and_never_resurrects_staff_cleared_number(): void
    {
        $o = $this->order('4PX', 90001);
        $other = $this->order('Weship', 90002);
        $employee = $this->operator();
        $o->shipment()->update(['handled_by' => $employee->id, 'logistics_note' => 'Keep staff notes']);
        $shipmentBefore = collect($o->shipment()->firstOrFail()->getAttributes())->except(['tracking_number', 'updated_at'])->all();
        $itemsBefore = $o->items()->orderBy('id')->get()->map(fn ($item) => $item->getAttributes())->all();
        $packagingBefore = DB::table('shipment_item_packaging_snapshots')->where('shipment_id', $o->shipment()->firstOrFail()->id)->get()->toArray();
        $this->autoReadbackFixture($o);
        $apply = app(SpeedaReadbackApply::class);
        $poll = app(SpeedaReadbackPoll::class);
        $this->assertSame('auto_not_authorized', $apply->applyAutomatic($other->id)['status']);
        Http::assertNothingSent();
        $this->assertSame('ok', $poll->run()['status']);
        $this->assertSame('auto_saved', $poll->cached($o->id)['status']);
        $this->assertSame('TEST001', $o->shipment()->firstOrFail()->tracking_number);
        $this->assertSame($shipmentBefore, collect($o->shipment()->firstOrFail()->getAttributes())->except(['tracking_number', 'updated_at'])->all());
        $this->assertSame($itemsBefore, $o->items()->orderBy('id')->get()->map(fn ($item) => $item->getAttributes())->all());
        $this->assertEquals($packagingBefore, DB::table('shipment_item_packaging_snapshots')->where('shipment_id', $o->shipment()->firstOrFail()->id)->get()->toArray());
        $this->assertNull($o->shipment()->firstOrFail()->shipped_at);
        $this->assertSame('pending_shipment', $o->fresh()->order_status->value);
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertNull($other->shipment()->firstOrFail()->tracking_number);
        $this->assertDatabaseHas('order_operational_markers', ['order_id' => $o->id, 'marker' => 'speeda_auto_readback_applied', 'marked_by' => null]);
        $this->assertSame('auto_already_applied', $apply->applyAutomatic($o->id)['status']);
        $o->shipment()->update(['tracking_number' => null]);
        $this->assertSame('auto_already_applied', $apply->applyAutomatic($o->id)['status']);
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
        Http::assertSent(fn ($request) => $request['documentCode'] === 'C90001-007');
    }

    public function test_auto_readback_preserves_created_instant_across_mysql_session_timezone_change(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL session timezone regression');
        }
        $old = DB::selectOne('SELECT @@session.time_zone AS tz')->tz;
        try {
            DB::statement("SET time_zone = '-08:00'");
            $o = $this->order('4PX', 90001);
            $s = $o->shipment()->firstOrFail();
            $before = DB::table('shipments')->where('id', $s->id)->selectRaw('UNIX_TIMESTAMP(created_at) AS epoch')->first()->epoch;
            $this->autoReadbackFixture($o);
            $result = app(SpeedaReadbackApply::class)->applyAutomatic($o->id);
            $this->assertSame('saved', $result['status']);
            $this->assertSame('TEST001', $o->shipment()->firstOrFail()->tracking_number);
            $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
            $this->assertSame((string) $before, (string) DB::table('shipments')->where('id', $s->id)->selectRaw('UNIX_TIMESTAMP(created_at) AS epoch')->first()->epoch);
        } finally {
            DB::statement('SET time_zone = ?', [$old]);
        }
    }

    public function test_auto_readback_rejects_mismatched_independent_identity(): void
    {
        $o = $this->order('4PX', 90001);
        $this->autoReadbackFixture($o, '4321');
        $apply = app(SpeedaReadbackApply::class);
        $this->assertSame('auto_identity_unverified', $apply->applyAutomatic($o->id)['status']);
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
        $this->assertDatabaseMissing('order_operational_markers', ['order_id' => $o->id, 'marker' => 'speeda_auto_readback_applied']);
    }

    public function test_auto_readback_is_blocked_if_local_facts_change_or_existing_number_conflicts(): void
    {
        $o = $this->order('4PX', 90001);
        $this->autoReadbackFixture($o);
        $poll = app(SpeedaReadbackPoll::class);
        $o->address()->update(['city' => 'Changed City']);
        $this->assertSame('ok', $poll->run()['status']);
        $this->assertSame('auto_blocked', $poll->cached($o->id)['status']);
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
        $o->shipment()->update(['tracking_number' => 'STAFF-TRACK']);
        $this->assertSame('ok', $poll->run()['status']);
        $this->assertSame('tracking_conflict', $poll->cached($o->id)['status']);
        $this->assertSame('STAFF-TRACK', $o->shipment()->firstOrFail()->tracking_number);
    }

    public function test_auto_readback_rejects_duplicate_number_and_non_speeda_after_scope_changes(): void
    {
        $o = $this->order('4PX', 90001);
        $other = $this->order('Weship', 90002);
        $this->autoReadbackFixture($o);
        $other->shipment()->update(['tracking_number' => 'TEST001']);
        $apply = app(SpeedaReadbackApply::class);
        $this->assertSame('auto_identity_unverified', $apply->applyAutomatic($o->id)['status']);
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('TEST001', $other->shipment()->firstOrFail()->tracking_number);
        $other->shipment()->update(['tracking_number' => null]);
        $o->shipment()->update(['carrier' => 'Weship']);
        $this->assertSame('auto_identity_unverified', $apply->applyAutomatic($o->id)['status']);
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
        Http::assertSentCount(1);
    }

    private function fullFulfillmentFixture(Order $o, string $message, string $ref = 'C90001-007'): void
    {
        $o->update(['order_date' => now()->subDay()->toDateString()]);
        $o->shipment()->update(['tracking_number' => 'TEST001']);
        config([
            'speeda_outbound.base_url' => 'https://speeda.example.test',
            'speeda_outbound.customer_id' => '123',
            'speeda_outbound.readback_poll_enabled' => true,
            'speeda_outbound.readback_auto_canary_order_id' => $o->id,
            'speeda_outbound.readback_auto_canary_provider_id' => '1234',
            'speeda_outbound.full_fulfillment_enabled' => true,
            'speeda_outbound.handoff_timezone' => 'UTC',
            'speeda_outbound.handoff_checkpoint_messages' => ['Carrier received parcel at origin hub'],
            'speeda.tracking_enabled' => true,
            'speeda.tracking_endpoint' => 'https://speeda.example.test/selectTrack.htm',
        ]);
        config(['speeda_outbound.full_fulfillment_canary_identity' => app(SpeedaFullFulfillment::class)->handoffIdentity($o->fresh(), '1234', 'TEST001')]);
        Http::preventStrayRequests();
        Http::fake([
            'https://speeda.example.test/getOrderTrackingNumberBatch.htm' => Http::response([
                'success' => true, 'code' => 200, 'data' => [
                    ['status' => '200', 'order_customerinvoicecode' => 'C90001-007', 'order_id' => '1234', 'order_serveinvoicecode' => 'TEST001'],
                ],
            ]),
            'https://speeda.example.test/selectTrack.htm' => Http::response([['ack' => 'true', 'data' => [
                ['referenceNumber' => $ref, 'trackingNumber' => 'TEST001', 'trackContent' => $message,
                    'trackDate' => now('UTC')->subMinutes(5)->format('Y-m-d H:i:s'), 'trackDetails' => []],
            ]]]),
        ]);
    }

    public function test_full_fulfillment_waits_for_real_handoff_not_label_or_generic_transit(): void
    {
        $o = $this->order('4PX', 90001);
        $this->fullFulfillmentFixture($o, 'Shipment information received');
        $f = app(SpeedaFullFulfillment::class);
        $this->assertSame('awaiting_handoff', $f->apply($o->id)['status']);
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertNull($o->shipment()->firstOrFail()->shipped_at);
        $this->assertDatabaseCount('sync_outbox', 0);
        config(['speeda_outbound.full_fulfillment_enabled' => false]);
        $this->assertSame('fulfillment_disabled', $f->apply($o->id)['status']);
        Http::assertSentCount(2);
    }

    public function test_full_fulfillment_blocks_wrong_reference_even_with_pickup_event(): void
    {
        $o = $this->order('4PX', 90001);
        $this->fullFulfillmentFixture($o, 'Carrier received parcel at origin hub', 'OTHER-007');
        $f = app(SpeedaFullFulfillment::class);
        $this->assertSame('handoff_identity_conflict', $f->apply($o->id)['status']);
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertDatabaseCount('sync_outbox', 0);
    }

    public function test_full_fulfillment_requires_verified_checkpoint_contract_and_account_identity(): void
    {
        $o = $this->order('4PX', 90001);
        $this->fullFulfillmentFixture($o, 'Carrier received parcel at origin hub');
        $f = app(SpeedaFullFulfillment::class);
        config(['speeda_outbound.handoff_timezone' => '']);
        $this->assertSame('handoff_contract_unverified', $f->apply($o->id)['status']);
        config(['speeda_outbound.handoff_timezone' => 'UTC', 'speeda_outbound.full_fulfillment_canary_identity' => str_repeat('0', 64)]);
        $this->assertSame('handoff_account_unverified', $f->apply($o->id)['status']);
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertDatabaseCount('sync_outbox', 0);
    }

    public function test_full_fulfillment_uses_actual_handoff_time_and_skips_independent_kol_website(): void
    {
        $o = $this->order('4PX', 90001);
        $o->update(['order_kind' => 'kol_fulfillment']);
        $this->fullFulfillmentFixture($o, 'Carrier received parcel at origin hub');
        $f = app(SpeedaFullFulfillment::class);
        $p = $f->preview($o->id);
        $this->assertSame('handoff_verified', $p['status']);
        $this->assertSame(['status' => 'shipped', 'website_sync' => 'not_required'], $f->apply($o->id));
        $this->assertSame('shipped', $o->fresh()->order_status->value);
        $this->assertSame('shipped', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertDatabaseCount('sync_outbox', 0);
        $this->assertSame('tracking_unverified', $f->apply($o->id)['status']);
    }

    public function test_full_fulfillment_woocommerce_stages_existing_sync_outbox_without_remote_write(): void
    {
        $gateway = \Mockery::mock(WooCommerceTrackingGateway::class);
        $gateway->shouldReceive('descriptor')->andReturn(['configured' => true, 'connection_key' => 'shop-domestic']);
        $gateway->shouldNotReceive('syncTracking');
        $gateway->shouldNotReceive('syncOrderStatus');
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        $o = $this->order('4PX', 90001);
        $o->update(['source_type' => 'woocommerce']);
        $o->externalReferences()->create(['provider' => 'woocommerce', 'connection_key' => 'shop-domestic', 'reference' => '90001', 'provider_modified_at' => now()]);
        $o->financials()->create(['currency' => 'USD', 'provider' => 'woocommerce', 'provider_reference' => '90001',
            'provider_order_status' => 'processing', 'provider_modified_at' => now(), 'paid_at' => now(),
            'provider_order_total' => '20.00', 'revenue_provenance' => 'provider_import', 'completeness_status' => 'INCOMPLETE']);
        config(['services.woocommerce.order_sync_enabled' => true, 'services.woocommerce.connection_key' => 'shop-domestic']);
        SyncRun::create([
            'run_type' => 'woocommerce_order_incremental', 'provider_key' => 'woocommerce', 'connection_key' => 'shop-domestic',
            'status' => 'completed', 'requested_items' => 1, 'processed_items' => 1, 'succeeded_items' => 1,
            'failed_items' => 0, 'conflict_items' => 0, 'retrying_items' => 0, 'skipped_items' => 0,
            'started_at' => now()->subMinutes(10), 'completed_at' => now()->subMinutes(9),
        ]);
        $this->fullFulfillmentFixture($o, 'Carrier received parcel at origin hub');
        $f = app(SpeedaFullFulfillment::class);
        $this->assertSame(['status' => 'shipped', 'website_sync' => 'pending'], $f->apply($o->id));
        $this->assertDatabaseHas('sync_outbox', ['operation' => 'woocommerce.tracking_outbound',
            'aggregate_id' => (string) $o->shipment()->firstOrFail()->id, 'status' => 'pending', 'attempts' => 0]);
        $this->assertDatabaseHas('manual_syncs', ['order_id' => $o->id, 'website_sync_status' => 'pending']);
    }

    public function test_tracking_confirmation_policy_enqueues_paid_woo_tracking_with_existing_sync_os(): void
    {
        $gateway = \Mockery::mock(WooCommerceTrackingGateway::class);
        $gateway->shouldReceive('descriptor')->andReturn(['configured' => true, 'connection_key' => 'shop-domestic']);
        $gateway->shouldNotReceive('syncTracking');
        $gateway->shouldNotReceive('syncOrderStatus');
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        $o = $this->order('4PX', 90001);
        $o->update(['source_type' => 'woocommerce']);
        $o->externalReferences()->create(['provider' => 'woocommerce', 'connection_key' => 'shop-domestic', 'reference' => '90001', 'provider_modified_at' => now()]);
        $o->financials()->create(['currency' => 'USD', 'provider' => 'woocommerce', 'provider_reference' => '90001',
            'provider_order_status' => 'processing', 'provider_modified_at' => now(), 'paid_at' => now(),
            'provider_order_total' => '20.00', 'revenue_provenance' => 'provider_import', 'completeness_status' => 'INCOMPLETE']);
        config(['services.woocommerce.order_sync_enabled' => true, 'services.woocommerce.connection_key' => 'shop-domestic']);
        SyncRun::create([
            'run_type' => 'woocommerce_order_incremental', 'provider_key' => 'woocommerce', 'connection_key' => 'shop-domestic',
            'status' => 'completed', 'requested_items' => 1, 'processed_items' => 1, 'succeeded_items' => 1,
            'failed_items' => 0, 'conflict_items' => 0, 'retrying_items' => 0, 'skipped_items' => 0,
            'started_at' => now()->subMinutes(10), 'completed_at' => now()->subMinutes(9),
        ]);
        $this->autoReadbackFixture($o);
        config(['speeda_outbound.tracking_confirmation_enabled' => true,
            'speeda_outbound.customer_id' => '',
            'speeda_outbound.readback_auto_canary_order_id' => 0,
            'speeda_outbound.readback_auto_canary_provider_id' => '',
            'speeda_outbound.readback_auto_canary_identity' => '']);
        $result = app(SpeedaReadbackApply::class)->applyAutomatic($o->id);
        $this->assertSame('tracking_confirmed', $result['status']);
        $this->assertSame('pending', $result['website_sync']);
        $this->assertSame('shipped', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertDatabaseHas('sync_outbox', ['operation' => 'woocommerce.tracking_outbound',
            'aggregate_id' => (string) $o->shipment()->firstOrFail()->id, 'status' => 'pending', 'attempts' => 0]);
        $this->assertDatabaseHas('manual_syncs', ['order_id' => $o->id, 'website_sync_status' => 'pending']);
    }

    public function test_full_fulfillment_poll_joins_tracking_and_handoff_in_one_tick_only_when_both_gates_are_verified(): void
    {
        $o = $this->order('4PX', 90001);
        $o->update(['order_kind' => 'kol_fulfillment']);
        $this->fullFulfillmentFixture($o, 'Carrier received parcel at origin hub');
        $o->shipment()->update(['tracking_number' => null]);
        config([
            'speeda_outbound.readback_auto_enabled' => true,
            'speeda_outbound.readback_auto_canary_identity' => app(SpeedaReadbackApply::class)->identityFingerprint($o->fresh(), '1234'),
        ]);
        $poll = app(SpeedaReadbackPoll::class);
        $this->assertSame('ok', $poll->run()['status']);
        $this->assertSame('auto_shipped', $poll->cached($o->id)['status']);
        $this->assertSame('not_required', $poll->cached($o->id)['website_sync']);
        $this->assertSame('TEST001', $o->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('shipped', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertDatabaseCount('sync_outbox', 0);
        $this->assertSame(0, $poll->run()['count']);
    }

    public function test_legacy_warehouse_reference_auto_readback_preserves_original_order_id(): void
    {
        $o = $this->order('4PX', 90001);
        $o->update(['erp_order_id' => '007-1119-k90001', 'order_kind' => 'kol_fulfillment']);
        $this->autoReadbackFixture($o, '1234', 'KOL90001-007');
        $apply = app(SpeedaReadbackApply::class);
        $this->assertTrue($apply->hasUniqueWarehouseReference($o->fresh(), 'KOL90001-007'));
        $this->assertSame('saved', $apply->applyAutomatic($o->id)['status']);
        $this->assertSame('007-1119-k90001', $o->fresh()->erp_order_id);
        $this->assertSame('TEST001', $o->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
    }

    public function test_legacy_reference_collision_including_soft_deleted_is_blocked(): void
    {
        $o = $this->order('4PX', 90001);
        $o->update(['erp_order_id' => '007-1119-k90001', 'order_kind' => 'kol_fulfillment']);
        $other = $this->order('Weship', 90002);
        $other->update(['erp_order_id' => 'KOL90001-007']);
        $other->delete();
        $apply = app(SpeedaReadbackApply::class);
        $this->assertFalse($apply->hasUniqueWarehouseReference($o->fresh(), 'KOL90001-007'));
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
    }

    private function declarations(Order $o): array
    {
        return [$o->items()->firstOrFail()->id => ['title' => 'Synthetic item', 'total_amount' => '12.00', 'currency' => 'USD']];
    }

    public function test_create_contract_uses_exact_existing_channel_and_reference(): void
    {
        $this->setupGateway();
        $o = $this->order();
        $r = app(HualeiGateway::class)->createCandidate($o->id, $this->declarations($o), 'DDU', 1);
        $this->assertSame('12345', $r['order_id']);
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/createOrderApi.htm')) {
                return false;
            }
            $p = json_decode($request['param'], true);

            return $p['product_id'] === '2902' && $p['order_customerinvoicecode'] === 'C99999-007'
                && $p['customer_id'] === '1' && $p['orderInvoiceParam'][0]['invoice_pcs'] === '2';
        });
        $this->assertSame('pending', $o->shipment()->firstOrFail()->shipment_status);
        $this->assertNull($o->shipment()->firstOrFail()->tracking_number);
    }

    public function test_non_speeda_cannot_call_any_remote_endpoint(): void
    {
        $this->setupGateway();
        $o = $this->order('Weship');
        try {
            app(HualeiGateway::class)->createCandidate($o->id, $this->declarations($o), 'DDU', 1);
            $this->fail('Non-Speeda accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_CARRIER_OR_WAREHOUSE_MISMATCH', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_existing_tracking_blocks_create_before_network(): void
    {
        $this->setupGateway();
        $o = $this->order();
        $o->shipment()->update(['tracking_number' => 'TEST123456']);
        try {
            app(HualeiGateway::class)->createCandidate($o->id, $this->declarations($o), 'DDU', 1);
            $this->fail('Duplicate accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_EXISTING_DISPATCH_RECONCILE_FIRST', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_label_is_bound_to_matching_current_shipment(): void
    {
        $this->setupGateway(true);
        $o = $this->order();
        $o->shipment()->update(['tracking_number' => 'TEST123456']);
        $pdf = app(HualeiGateway::class)->labelForOrder($o->id);
        $this->assertStringStartsWith('%PDF-', $pdf);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'PDF_NEW.aspx') && $r['order_id'] === '12345' && $r['PrintType'] === 'lab10_10');
    }

    public function test_credentials_never_sent_over_http(): void
    {
        $this->setupGateway();
        config(['speeda_outbound.base_url' => 'http://1.116.252.239:8082']);
        try {
            app(HualeiGateway::class)->authenticate();
            $this->fail('HTTP accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_SECURE_ENDPOINT_REQUIRED', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_same_order_cannot_create_twice_after_ack(): void
    {
        $this->setupGateway();
        $o = $this->order();
        $g = app(HualeiGateway::class);
        $g->createCandidate($o->id, $this->declarations($o), 'DDU', 1);
        $this->assertDatabaseHas('warehouse_dispatch_states', ['shipment_id' => $o->shipment()->firstOrFail()->id, 'provider_order_no' => '12345', 'provider' => 'speeda']);
        try {
            $g->createCandidate($o->id, $this->declarations($o), 'DDU', 1);
            $this->fail('Second create accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_EXISTING_DISPATCH_RECONCILE_FIRST', $e->getMessage());
        }
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/createOrderApi.htm')));
    }

    public function test_unknown_outcome_persists_fence(): void
    {
        $this->setupGateway();
        Http::fake(['https://speeda.example.test/createOrderApi.htm' => Http::response([], 503)]);
        // Override the fake sequence by resetting the factory, with all endpoints explicit.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://speeda.example.test/getProductList.htm' => Http::response([['product_id' => '2902', 'product_shortname' => 'SD标准挂号-带电']]),
            'https://speeda.example.test/selectAuth.htm' => Http::response(['ack' => 'true', 'customer_id' => '1', 'customer_userid' => '2']),
            'https://speeda.example.test/createOrderApi.htm' => Http::response([], 503),
            'https://speeda.example.test/getOrderTrackingNumber.htm' => Http::response(['status' => false, 'msg' => '单号不存在', 'order_id' => '', 'order_customerinvoicecode' => '']),
        ]);
        $o = $this->order();
        try {
            app(HualeiGateway::class)->createCandidate($o->id, $this->declarations($o), 'DDU', 1);
            $this->fail('Unexpected success');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_CREATE_RECONCILE_REQUIRED', $e->getMessage());
        }
        $this->assertDatabaseHas('warehouse_dispatch_states', ['shipment_id' => $o->shipment()->firstOrFail()->id, 'status' => 'exception', 'failure_code' => 'speeda_create_outcome_unknown']);
        try {
            app(HualeiGateway::class)->createCandidate($o->id, $this->declarations($o), 'DDU', 1);
            $this->fail('Blind retry accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_EXISTING_DISPATCH_RECONCILE_FIRST', $e->getMessage());
        }
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/createOrderApi.htm')));
    }

    private function pendingPolicy(): void
    {
        $this->setupGateway();
        config([
            'speeda_outbound.pending_enabled' => true,
            'speeda_outbound.parcel_policies' => ['SD标准挂号-带电' => ['duty_type' => 'DDU', 'pieces' => 1]],
        ]);
    }

    private function operator(bool $operate = true): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['key' => 'speeda-test-'.uniqid(), 'label' => 'Synthetic logistics']);
        foreach ($operate ? ['logistics.view', 'logistics.operate'] : ['logistics.view'] as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    public function test_pending_page_mixed_batch_only_enqueues_exact_speeda(): void
    {
        $this->pendingPolicy();
        Queue::fake();
        $a = $this->order();
        $b = $this->order('Weship', 99998);
        $c = $this->order('DHL', 99997);
        $d = $this->order('中通', 99996);
        $e = $this->order('USPS', 99995);
        $f = $this->order('', 99994);
        $actor = $this->operator();
        $this->actingAs($actor)->postJson('/logistics/china/speeda/pending', ['order_ids' => [$a->id, $b->id, $c->id, $d->id, $e->id, $f->id], 'preview' => false])
            ->assertOk()->assertJsonPath('rows.0.status', 'queued')->assertJsonPath('rows.1.status', 'skipped')
            ->assertJsonPath('rows.2.status', 'skipped')->assertJsonPath('rows.3.status', 'skipped')
            ->assertJsonPath('rows.4.status', 'skipped')->assertJsonPath('rows.5.status', 'skipped');
        Queue::assertPushed(ProcessSpeedaPendingOrder::class, 1);
        Queue::assertPushed(ProcessSpeedaPendingOrder::class, fn ($j) => $j->orderId === $a->id && $j->actorId === $actor->id);
        Http::assertNothingSent();
        $this->assertDatabaseCount('warehouse_dispatch_states', 0);
    }

    public function test_disabled_and_readonly_user_cannot_queue_or_print(): void
    {
        $this->pendingPolicy();
        Queue::fake();
        $a = $this->order();
        $this->actingAs($this->operator(false))->postJson('/logistics/china/speeda/pending', ['order_ids' => [$a->id], 'preview' => false])->assertForbidden();
        $this->getJson('/logistics/china/orders/'.$a->id.'/speeda-label')->assertForbidden();
        config(['speeda_outbound.pending_enabled' => false]);
        $this->actingAs($this->operator())->postJson('/logistics/china/speeda/pending', ['order_ids' => [$a->id], 'preview' => false])
            ->assertOk()->assertJsonPath('preview', true)->assertJsonPath('rows.0.status', 'ready');
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_worker_rechecks_carrier_after_queue_and_does_not_call_speeda(): void
    {
        $this->pendingPolicy();
        $a = $this->order();
        $dispatch = app(SpeedaPendingDispatch::class);
        $plan = $dispatch->plan($a->id);
        $this->assertSame('ready', $plan['status']);
        $a->shipment()->update(['carrier' => 'Weship']);
        $r = $dispatch->process($a->id, $plan['fingerprint'], $this->operator()->id);
        $this->assertSame('blocked', $r['status']);
        Http::assertNothingSent();
        $this->assertDatabaseCount('warehouse_dispatch_states', 0);
    }

    public function test_worker_creates_only_selected_order_without_marking_shipped(): void
    {
        $this->pendingPolicy();
        $a = $this->order();
        $dispatch = app(SpeedaPendingDispatch::class);
        $plan = $dispatch->plan($a->id);
        $this->assertSame('ready', $plan['status']);
        $r = $dispatch->process($a->id, $plan['fingerprint'], $this->operator()->id);
        $this->assertSame('accepted', $r['status']);
        $this->assertSame('tracking_verified', $r['readback']);
        $this->assertSame('TEST123456', $a->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('pending', $a->shipment()->firstOrFail()->shipment_status);
        $this->assertNull($a->shipment()->firstOrFail()->shipped_at);
        $this->assertDatabaseHas('warehouse_dispatch_states', ['shipment_id' => $a->shipment()->firstOrFail()->id, 'provider' => 'speeda', 'status' => 'tracking_verified']);
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/createOrderApi.htm')));
    }

    public function test_auto_scan_has_explicit_cutover_and_skips_other_carriers(): void
    {
        $this->pendingPolicy();
        Queue::fake();
        $this->order('4PX', 99998);
        $a = $this->order();
        $this->order('Weship', 99997);
        $dispatch = app(SpeedaPendingDispatch::class);
        $this->assertSame([], $dispatch->scan());
        config(['speeda_outbound.auto_enabled' => true, 'speeda_outbound.auto_min_shipment_id' => $a->shipment()->firstOrFail()->id]);
        $result = $dispatch->scan();
        $this->assertSame([$a->id], array_column($result, 'order_id'));
        Queue::assertPushed(ProcessSpeedaPendingOrder::class, 1);
        Http::assertNothingSent();
    }

    public function test_missing_declaration_policy_does_not_guess_values_or_enqueue(): void
    {
        $this->pendingPolicy();
        Queue::fake();
        $a = $this->order();
        $a->items()->firstOrFail()->product->update(['customs_us_evidence' => null]);
        $r = app(SpeedaPendingDispatch::class)->submit([$a->id], $this->operator()->id, false);
        $this->assertSame('blocked', $r[0]['status']);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_pending_page_uses_same_view_and_exposes_safe_status(): void
    {
        $this->pendingPolicy();
        $this->withoutVite();
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->order();
        $this->actingAs($this->operator())->get('/logistics/china?view=pending')->assertOk()->assertInertia(
            fn ($page) => $page->component('Logistics/Domestic/Index')->where('view', 'pending')->where('speedaDispatch.enabled', true)
                ->where('rows.data.0.speeda_dispatch', null)
        );
        Http::assertNothingSent();
    }

    public function test_remote_reference_already_exists_blocks_create(): void
    {
        $this->setupGateway(true);
        $a = $this->order();
        try {
            app(HualeiGateway::class)->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
            $this->fail('Existing remote reference accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_CREATE_RECONCILE_REQUIRED', $e->getMessage());
        }
        $this->assertCount(0, Http::recorded(fn ($request) => str_ends_with($request->url(), '/createOrderApi.htm')));
        $this->assertDatabaseHas('warehouse_dispatch_states', ['shipment_id' => $a->shipment()->firstOrFail()->id, 'failure_code' => 'speeda_reference_exists_or_unknown']);
    }

    public function test_verified_readback_only_saves_tracking_draft(): void
    {
        $this->setupGateway();
        $a = $this->order();
        $g = app(HualeiGateway::class);
        $g->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
        $this->assertSame('tracking_verified', $g->reconcileCandidate($a->id));
        $this->assertSame('TEST123456', $a->shipment()->firstOrFail()->tracking_number);
        $this->assertSame('pending', $a->shipment()->firstOrFail()->shipment_status);
        $this->assertNull($a->shipment()->firstOrFail()->shipped_at);
        $this->assertNull($a->manualSync()->first());
        $this->assertSame('tracking_verified', $g->reconcileCandidate($a->id));
        $this->assertDatabaseHas('warehouse_dispatch_states', ['shipment_id' => $a->shipment()->firstOrFail()->id, 'status' => 'tracking_verified']);
        $this->assertDatabaseCount('warehouse_dispatch_events', 3);
    }

    public function test_readback_refuses_to_overwrite_an_existing_different_tracking(): void
    {
        $this->setupGateway();
        $a = $this->order();
        $g = app(HualeiGateway::class);
        $g->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
        $a->shipment()->update(['tracking_number' => 'MANUAL-OTHER']);
        try {
            $g->reconcileCandidate($a->id);
            $this->fail('Existing tracking overwritten');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_TRACKING_CONFLICT', $e->getMessage());
        }
        $this->assertSame('MANUAL-OTHER', $a->shipment()->firstOrFail()->tracking_number);
    }

    public function test_delayed_readback_reconciles_existing_ack_without_creating_again(): void
    {
        $this->pendingPolicy();
        $a = $this->order();
        $g = app(HualeiGateway::class);
        $g->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
        $rows = app(SpeedaPendingDispatch::class)->refreshAccepted();
        $this->assertSame('tracking_verified', $rows[0]['status']);
        $this->assertSame('TEST123456', $a->shipment()->firstOrFail()->tracking_number);
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/createOrderApi.htm')));
        $this->assertSame([], app(SpeedaPendingDispatch::class)->refreshAccepted());
    }

    public function test_readback_refuses_changed_carrier_before_request(): void
    {
        $this->pendingPolicy();
        $a = $this->order();
        $g = app(HualeiGateway::class);
        $g->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
        $a->shipment()->update(['carrier' => 'Weship']);
        $count = Http::recorded()->count();
        $rows = app(SpeedaPendingDispatch::class)->refreshAccepted();
        $this->assertSame('waiting_readback', $rows[0]['status']);
        $this->assertCount($count, Http::recorded());
        $this->assertNull($a->shipment()->firstOrFail()->tracking_number);
    }

    public function test_excel_fallback_cannot_duplicate_claimed_speeda_order(): void
    {
        $this->pendingPolicy();
        $a = $this->order();
        app(HualeiGateway::class)->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
        $eligibility = app(DomesticDispatchEligibility::class);
        $this->assertSame([], $eligibility->blockers($a->fresh()));
        $this->assertNotEmpty($eligibility->exportBlockers($a->fresh()));
        $this->assertNotEmpty(app(SpeedaOutboundExporter::class)->blockers($a->fresh()));
        $partition = app(DomesticPendingBatchExporter::class)->partition(collect([$a->fresh()]));
        $this->assertCount(0, $partition['ready']);
        $this->assertCount(1, $partition['blocked']);
    }

    public function test_claimed_speeda_order_cannot_change_carrier_via_pending_editor(): void
    {
        $this->pendingPolicy();
        $a = $this->order();
        app(HualeiGateway::class)->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
        $actor = $this->operator();
        $weship = Carrier::query()->where('name', 'Weship')->firstOrFail();
        $service = $weship->services()->where('is_active', true)->firstOrFail()->service_value;
        $this->actingAs($actor)->postJson('/logistics/china/orders/'.$a->id.'/carrier-service', ['carrier' => 'Weship', 'service' => $service])->assertConflict();
        $this->assertSame('4PX', $a->shipment()->firstOrFail()->carrier);
    }

    public function test_configured_identity_avoids_password_authentication(): void
    {
        $this->setupGateway();
        config(['speeda_outbound.customer_id' => '101', 'speeda_outbound.customer_userid' => '202',
            'speeda_outbound.username' => '', 'speeda_outbound.password' => '']);
        $a = $this->order();
        app(HualeiGateway::class)->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/selectAuth.htm'));
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/createOrderApi.htm')) {
                return false;
            }
            $p = json_decode($request['param'], true);

            return $p['customer_id'] === '101' && $p['customer_userid'] === '202';
        });
    }

    public function test_incomplete_fixed_identity_does_not_fall_back_to_password_or_create(): void
    {
        $this->setupGateway();
        config(['speeda_outbound.customer_id' => '101', 'speeda_outbound.customer_userid' => '']);
        $a = $this->order();
        try {
            app(HualeiGateway::class)->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
            $this->fail('Incomplete identity accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_IDENTITY_CONFIG_INVALID', $e->getMessage());
        }
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/selectAuth.htm') || str_ends_with($request->url(), '/createOrderApi.htm'));
    }

    public function test_owner_approved_legacy_http_uses_only_exact_carrier_endpoint_and_fixed_ids(): void
    {
        $this->setupGateway();
        config(['speeda_outbound.base_url' => 'http://1.116.252.239:8082',
            'speeda_outbound.print_url' => 'http://1.116.252.239:8089',
            'speeda_outbound.allow_legacy_http' => true,
            'speeda_outbound.customer_id' => '101', 'speeda_outbound.customer_userid' => '202']);
        Http::fake([
            'http://1.116.252.239:8082/getProductList.htm' => Http::response([['product_id' => '2902', 'product_shortname' => 'SD标准挂号-带电']]),
            'http://1.116.252.239:8082/getOrderTrackingNumber.htm' => fn () => Http::recorded(fn ($request) => str_ends_with($request->url(), '/createOrderApi.htm'))->isNotEmpty()
                ? Http::response(['status' => '200', 'order_id' => '12345', 'order_customerinvoicecode' => 'C99999-007', 'order_serveinvoicecode' => 'TEST123456'])
                : Http::response(['status' => false, 'msg' => '单号不存在']),
            'http://1.116.252.239:8082/createOrderApi.htm' => Http::response(['ack' => 'true', 'order_id' => '12345', 'reference_number' => 'C99999-007', 'tracking_number' => 'TEST123456']),
            'http://1.116.252.239:8089/order/FastRpt/PDF_NEW.aspx' => Http::response("%PDF-1.4\n%%EOF", 200, ['Content-Type' => 'application/pdf']),
        ]);
        $a = $this->order();
        $g = app(HualeiGateway::class);
        $g->createCandidate($a->id, $this->declarations($a), 'DDU', 1);
        $this->assertSame('tracking_verified', $g->reconcileCandidate($a->id));
        $this->assertStringStartsWith('%PDF-', $g->labelForOrder($a->id));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/selectAuth.htm'));
        try {
            $g->authenticate();
            $this->fail('Password authentication permitted over HTTP');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_SECURE_ENDPOINT_REQUIRED', $e->getMessage());
        }
        config(['speeda_outbound.base_url' => 'http://1.116.252.239:8089']);
        try {
            $g->productId('SD标准挂号-带电');
            $this->fail('Wrong port accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('SPEEDA_SECURE_ENDPOINT_REQUIRED', $e->getMessage());
        }
    }

    public function test_payload_preserves_existing_email_and_verified_product_declaration_fields(): void
    {
        $this->setupGateway();
        $o = $this->order();
        $o->address()->update(['email' => 'synthetic@example.test']);
        $o->items()->firstOrFail()->product->update(['weight_kg' => '0.496', 'hs_code' => '901910']);
        $facts = $this->declarations($o);
        $facts[array_key_first($facts)]['chinese_title'] = '测试商品';
        app(HualeiGateway::class)->createCandidate($o->id, $facts, 'DDU', 1);
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/createOrderApi.htm')) {
                return false;
            }
            $p = json_decode($request['param'], true);
            $invoice = $p['orderInvoiceParam'][0];

            return $p['consignee_email'] === 'synthetic@example.test'
                && ! isset($p['shipper_taxno'])
                && (float) $invoice['invoice_weight'] === 0.496
                && $invoice['hs_code'] === '901910' && $invoice['sku'] === '测试商品'
                && $invoice['invoice_amount'] === '12.00';
        });
    }

    public function test_profile_country_selection_and_mismatch_blocking(): void
    {
        $this->pendingPolicy();
        $a = $this->order();
        $p = $a->items()->firstOrFail()->product;
        $p->update(['customs_other_title' => 'Other synthetic item', 'customs_other_chinese_title' => '测试商品',
            'customs_other_unit_usd' => '10.00', 'customs_other_evidence' => 'TEST-OTHER']);
        $a->address()->update(['country' => 'CA']);
        $d = ProductCustomsProfile::orderDeclarations($a->fresh(['items.product', 'address']));
        $this->assertSame('Other synthetic item', array_values($d)[0]['title']);
        $this->assertSame('20.00', array_values($d)[0]['total_amount']);
        $p->update(['customs_other_unit_usd' => '1.00']);
        $r = app(SpeedaPendingDispatch::class)->plan($a->id);
        $this->assertSame('blocked', $r['status']);
        Http::assertNothingSent();
    }

    public function test_central_verified_classification_uses_actual_order_value_and_completes_fake_api(): void
    {
        $this->pendingPolicy();
        $o = $this->order();
        $p = $o->items()->firstOrFail()->product;
        $p->update(['customs_us_title' => null, 'customs_us_chinese_title' => null, 'customs_us_unit_usd' => null, 'customs_us_evidence' => null]);
        $rule = ['region' => 'us', 'product_ids' => [$p->id], 'title' => 'Synthetic classified item',
            'chinese_title' => '测试分类商品', 'evidence' => 'Synthetic verified classification'];
        $this->actingAs($this->operator())->patch('/logistics/carriers/4PX/customs-rules', ['rules' => [$rule]])->assertSessionHasNoErrors()->assertRedirect();
        $plan = app(SpeedaPendingDispatch::class)->plan($o->id);
        $this->assertSame('ready', $plan['status']);
        $result = app(SpeedaPendingDispatch::class)->process($o->id, $plan['fingerprint'], auth()->id());
        $this->assertSame('tracking_verified', $result['readback']);
        $this->assertStringStartsWith('%PDF-', app(HualeiGateway::class)->labelForOrder($o->id));
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/createOrderApi.htm')) {
                return false;
            }
            $i = json_decode($request['param'], true)['orderInvoiceParam'][0];

            return $i['invoice_title'] === 'Synthetic classified item' && $i['invoice_amount'] === '20.00';
        });
        $this->assertNull($p->fresh()->customs_us_unit_usd);
    }

    public function test_central_rules_reject_fixed_amount_and_other_carriers_and_readonly_users(): void
    {
        $this->pendingPolicy();
        $o = $this->order();
        $p = $o->items()->firstOrFail()->product;
        $rule = ['region' => 'us', 'product_ids' => [$p->id], 'title' => 'Synthetic item',
            'chinese_title' => '测试商品', 'evidence' => 'Synthetic classification'];
        $this->actingAs($this->operator())->patch('/logistics/carriers/4PX/customs-rules', ['rules' => [$rule + ['unit_usd' => 1]]])->assertSessionHasErrors();
        $this->patch('/logistics/carriers/Weship/customs-rules', ['rules' => [$rule]])->assertNotFound();
        $this->actingAs($this->operator(false))->patch('/logistics/carriers/4PX/customs-rules', ['rules' => [$rule]])->assertForbidden();
        $this->assertSame([], SpeedaCustomsRules::current());
        Http::assertNothingSent();
    }

    public function test_central_rules_do_not_override_explicit_profile_or_gift_currency_constraints(): void
    {
        $this->pendingPolicy();
        $o = $this->order();
        $p = $o->items()->firstOrFail()->product;
        $rule = ['region' => 'us', 'product_ids' => [$p->id], 'title' => 'Synthetic alternative',
            'chinese_title' => '测试分类', 'evidence' => 'Synthetic classification'];
        $this->actingAs($this->operator())->patch('/logistics/carriers/4PX/customs-rules', ['rules' => [$rule]])->assertRedirect();
        $facts = SpeedaCustomsRules::declarations($o->fresh(['items.product', 'address', 'shipment']));
        $this->assertSame('Synthetic item', array_values($facts)[0]['title']);
        $p->update(['customs_us_unit_usd' => '1.00']);
        $this->assertSame('blocked', app(SpeedaPendingDispatch::class)->plan($o->id)['status']);
        $p->update(['customs_us_title' => null, 'customs_us_chinese_title' => null, 'customs_us_unit_usd' => null]);
        $o->items()->update(['line_revenue' => 0]);
        $this->assertSame('blocked', app(SpeedaPendingDispatch::class)->plan($o->id)['status']);
        $o->items()->update(['line_revenue' => 20]);
        $o->update(['currency' => 'EUR']);
        $this->assertSame('blocked', app(SpeedaPendingDispatch::class)->plan($o->id)['status']);
        Http::assertNothingSent();
    }
}
