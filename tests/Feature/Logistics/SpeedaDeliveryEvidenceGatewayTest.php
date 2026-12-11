<?php

namespace Tests\Feature\Logistics;

use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Logistics\Infrastructure\SpeedaDeliveryEvidenceGateway;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SpeedaDeliveryEvidenceGatewayTest extends TestCase
{
    use RefreshDatabase;

    private function enable(): void
    {
        config(['speeda.tracking_enabled' => true, 'speeda.allow_cleartext_tracking' => true, 'speeda.apply_enabled' => true]);
        Http::preventStrayRequests();
    }

    private function fake(string $message = 'Delivered', string $number = 'TEST00001'): void
    {
        Http::fake(['http://1.116.252.239:8082/selectTrack.htm' => Http::response([[
            'ack' => 'true', 'data' => [[
                'trackingNumber' => $number, 'referenceNumber' => 'TEST-007',
                'trackContent' => $message, 'trackDate' => '2026-12-10 12:00:00',
                'trackDetails' => [['track_signperson' => 'PRIVATE PERSON']],
            ]],
        ]])]);
    }

    public function test_classifier_handles_real_patterns_and_negatives(): void
    {
        foreach ([
            'Arrived to HU HUB' => 'InTransit',
            '【Perth Center】Delivered.' => 'Delivered',
            'SHIPMENT DELIVERED: WITH SIGNATURE' => 'Delivered',
            'Not delivered' => 'Exception',
            'Will be delivered tomorrow' => null,
            'Delivered to carrier' => null,
            'Delivery attempt unsuccessful' => 'Exception',
            'Out for delivery' => 'OutForDelivery',
            'Label created' => 'InfoReceived',
            'Unknown' => null,
        ] as $text => $tag) {
            $this->assertSame($tag, SpeedaDeliveryEvidenceGateway::classify($text));
        }
    }

    public function test_exact_identity_no_signer_retention_and_form_request(): void
    {
        $this->enable();
        $this->fake();
        $gateway = app(SpeedaDeliveryEvidenceGateway::class);
        $result = $gateway->inspect('4px', 'TEST00001');
        $this->assertSame('Delivered', $result['tag']);
        $this->assertSame(1, $result['checkpoint']['event_count']);
        $this->assertStringNotContainsString('PRIVATE PERSON', json_encode($result));
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['documentCode'] === 'TEST00001');
        $this->assertFalse($gateway->inspect('4px', 'TEST00002')['found']);
    }

    public function test_disabled_by_default(): void
    {
        config(['speeda.tracking_enabled' => false]);
        Http::fake();
        $this->assertFalse(app(SpeedaDeliveryEvidenceGateway::class)->descriptor()['configured']);
        Http::assertNothingSent();
    }

    private function shipment(): Shipment
    {
        $order = Order::create([
            'internal_order_number' => 'SPEEDA-TEST', 'erp_order_id' => 'SPEEDA-TEST-1',
            'source_type' => 'woocommerce', 'order_kind' => 'customer',
            'external_order_number' => 'SPEEDA-EXT', 'order_date' => '2026-12-01',
            'order_status' => 'shipped', 'currency' => 'USD',
        ]);

        return $order->shipment()->create([
            'shipment_status' => 'shipped', 'carrier' => '4PX',
            'tracking_number' => 'TEST00001', 'shipped_at' => '2026-12-01 00:00:00',
        ]);
    }

    public function test_canary_preserves_order_status_and_cost_and_is_idempotent(): void
    {
        $this->enable();
        $this->fake();
        $shipment = $this->shipment();
        $status = $shipment->order->getRawOriginal('order_status');
        $shipment->billingEvidence()->create(['actual_cost' => '12.3400', 'currency' => 'USD', 'data_source' => 'carrier_bill']);
        $args = ['--shipment-id' => [$shipment->id]];
        $this->artisan('logistics:sync-speeda-delivery', $args)->assertExitCode(0);
        $this->assertNull($shipment->billingEvidence()->firstOrFail()->delivery_status);
        $this->artisan('logistics:sync-speeda-delivery', $args + ['--apply' => true])->assertExitCode(0);
        $billing = $shipment->billingEvidence()->firstOrFail();
        $this->assertSame('delivered', $billing->delivery_status);
        $this->assertSame('12.3400', $billing->actual_cost);
        $this->assertSame('carrier_bill', $billing->data_source);
        $this->assertSame($status, $shipment->order->fresh()->getRawOriginal('order_status'));
        $this->assertSame('shipped', $shipment->fresh()->shipment_status);
        $this->artisan('logistics:sync-speeda-delivery', $args + ['--apply' => true])->assertExitCode(0);
        $this->assertDatabaseCount('audit_records', 1);
    }

    public function test_delivered_evidence_cannot_regress(): void
    {
        $this->enable();
        $this->fake('Arrived to HU HUB');
        $shipment = $this->shipment();
        $shipment->billingEvidence()->create([
            'delivery_status' => 'delivered',
            'raw_evidence' => ['delivery_evidence' => ['source' => 'speeda_hualei_api', 'provider_updated_at' => '2026-12-09 12:00:00']],
        ]);
        $this->artisan('logistics:sync-speeda-delivery', ['--shipment-id' => [$shipment->id], '--apply' => true])->assertExitCode(1);
        $this->assertSame('delivered', $shipment->billingEvidence()->firstOrFail()->delivery_status);
        $this->assertDatabaseCount('audit_records', 0);
    }

    public function test_manual_evidence_cannot_be_overwritten(): void
    {
        $this->enable();
        $this->fake('Delivered');
        $shipment = $this->shipment();
        $shipment->billingEvidence()->create([
            'delivery_status' => 'exception', 'raw_evidence' => ['delivery_evidence' => ['source' => 'carrier_manual_evidence']],
        ]);
        $this->artisan('logistics:sync-speeda-delivery', ['--shipment-id' => [$shipment->id], '--apply' => true])->assertExitCode(1);
        $this->assertSame('exception', $shipment->billingEvidence()->firstOrFail()->delivery_status);
    }

    public function test_scheduler_and_apply_have_independent_default_off_gates(): void
    {
        $this->enable();
        config(['speeda.apply_enabled' => false, 'speeda.schedule_enabled' => false]);
        Http::fake();
        $shipment = $this->shipment();
        $this->artisan('logistics:sync-speeda-delivery', ['--shipment-id' => [$shipment->id], '--apply' => true])->assertExitCode(1);
        $this->artisan('logistics:sync-speeda-delivery', ['--scheduled' => true])->assertExitCode(1);
        Http::assertNothingSent();
        $this->assertDatabaseMissing('shipment_carrier_billing', ['shipment_id' => $shipment->id]);
    }
}
