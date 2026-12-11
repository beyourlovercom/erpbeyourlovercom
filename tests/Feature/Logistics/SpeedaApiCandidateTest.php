<?php

namespace Tests\Feature\Logistics;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Speeda\HualeiGateway;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SpeedaApiCandidateTest extends TestCase
{
    use RefreshDatabase;

    private function setupGateway(): void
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
            'https://speeda.example.test/getOrderTrackingNumber.htm' => Http::response(['status' => '200', 'order_id' => '12345', 'order_customerinvoicecode' => 'C99999-007', 'order_serveinvoicecode' => 'TEST123456']),
            'https://print.example.test/order/FastRpt/PDF_NEW.aspx' => Http::response("%PDF-1.4\n%%EOF", 200, ['Content-Type' => 'application/pdf']),
        ]);
    }

    private function order(string $carrier = '4PX'): Order
    {
        $c = Carrier::query()->where('name', '4PX')->firstOrFail();
        $s = $c->services()->where('service_value', 'SD标准挂号-带电')->firstOrFail();
        $o = Order::create(['internal_order_number' => 'SPEEDA-SYNTHETIC', 'erp_order_id' => 'C99999-007',
            'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => now()->toDateString(),
            'order_status' => 'pending_shipment', 'currency' => 'USD']);
        $o->address()->create(['country' => 'US', 'recipient_name' => 'Synthetic', 'phone' => '000',
            'city' => 'Test City', 'postal_code' => '99999', 'address_line_1' => 'Test Road']);
        $p = Product::create(['sku' => 'SYNTHETIC', 'name' => 'Synthetic', 'source_type' => 'manual', 'product_type' => 'simple']);
        $o->items()->create(['sku' => 'SYNTHETIC', 'product_id' => $p->id, 'product_summary' => 'Synthetic', 'quantity' => 2, 'unit_price' => 10, 'line_revenue' => 20]);
        $o->shipment()->create(['warehouse_id' => Warehouse::query()->where('code', 'FACTORY')->firstOrFail()->id,
            'shipment_status' => 'pending', 'carrier' => $carrier, 'service' => $s->service_value, 'carrier_service_id' => $s->id]);

        return $o;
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
        $this->setupGateway();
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
}
