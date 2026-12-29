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
            'Delivery not confirmed; delivered label requested' => null,
            'Successfully delivered to warehouse' => null,
            'Expect delivered by Friday' => null,
            '等待签收' => null,
            '待妥投' => null,
            '已签收' => 'Delivered',
            '已妥投' => 'Delivered',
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

    public function test_history_is_deduplicated_validated_and_redacts_signer(): void
    {
        $this->enable();
        $e=['track_content'=>'Out for delivery','track_date'=>'2026-12-10 09:00:00','track_location'=>'Synthetic hub'];
        Http::fake(['http://1.116.252.239:8082/selectTrack.htm'=>Http::response([['ack'=>true,'data'=>[[
            'trackingNumber'=>'TEST00001','trackContent'=>'Delivered signed by PRIVATE PERSON','trackDate'=>'2026-12-10 12:00:00',
            'trackSignperson'=>'PRIVATE PERSON','trackLocation'=>'Synthetic city',
            'trackDetails'=>[$e,$e,['track_content'=>'Delivered signed by PRIVATE PERSON','track_date'=>'2026-12-10 12:00:00','track_signperson'=>'PRIVATE PERSON'],
                ['track_content'=>'Invalid','track_date'=>'2026-02-31 00:00:00']]
        ]]]])]);
        $result=app(SpeedaDeliveryEvidenceGateway::class)->inspect('4px','TEST00001');
        $this->assertSame('Delivered',$result['tag']);
        $this->assertCount(2,$result['checkpoint']['events']);
        $this->assertSame('OutForDelivery',$result['checkpoint']['events'][1]['stage']);
        $this->assertStringNotContainsString('PRIVATE PERSON',json_encode($result));
        $this->assertSame('Synthetic city',$result['checkpoint']['location']);
    }

    public function test_transport_gate_requires_explicit_fixed_http_or_verified_https_configuration(): void
    {
        config(['speeda.tracking_enabled'=>true,'speeda.allow_cleartext_tracking'=>false]);
        $this->assertFalse(SpeedaDeliveryEvidenceGateway::transportAllowed());
        config(['speeda.tracking_endpoint'=>'https://carrier.example.invalid/selectTrack.htm']);
        $this->assertTrue(SpeedaDeliveryEvidenceGateway::transportAllowed());
        config(['speeda.allow_cleartext_tracking'=>true,'speeda.tracking_endpoint'=>'http://other.example.invalid/selectTrack.htm']);
        $this->assertFalse(SpeedaDeliveryEvidenceGateway::transportAllowed());
    }

    public function test_scheduled_due_cache_is_identity_bound_and_does_not_repeat_recent_queries(): void
    {
        $this->enable();
        config(['speeda.schedule_enabled'=>true]);
        Http::fake(fn ($request) => Http::response([['ack'=>true,'data'=>[['trackingNumber'=>$request['documentCode'],'trackContent'=>'Out for delivery','trackDate'=>'2026-12-10 12:00:00','trackDetails'=>[]]]]]));
        $shipment=$this->shipment();
        $shipment->update(['shipped_at'=>now()->subDay()]);
        $args=['--scheduled'=>true,'--apply'=>true];
        $this->artisan('logistics:sync-speeda-delivery',$args)->assertExitCode(0);
        Http::assertSentCount(2);
        $this->artisan('logistics:sync-speeda-delivery',$args)->assertExitCode(0);
        Http::assertSentCount(2);
        $shipment->update(['tracking_number'=>'TEST00002']);
        $this->artisan('logistics:sync-speeda-delivery',$args)->assertExitCode(0);
        $this->assertSame('TEST00002',$shipment->billingEvidence()->firstOrFail()->raw_evidence['delivery_evidence']['tracking_number']);
    }

    public function test_unknown_invalid_date_and_non_delivery_are_distinct_non_evidence(): void
    {
        $this->enable();
        $gateway = app(SpeedaDeliveryEvidenceGateway::class);
        $cases = [['Unknown', '2026-12-10 12:00:00', 'speeda_unknown_status'],
            ['Delivered', '2026-02-31 12:00:00', 'speeda_invalid_date'],
            ['Delivered to warehouse', '2026-12-10 12:00:00', 'speeda_non_delivery_status']];
        $sequence = Http::fakeSequence('http://1.116.252.239:8082/selectTrack.htm');
        foreach ($cases as [$status, $date, $reason]) {
            $sequence->push([['ack'=>true,'data'=>[[
                'trackingNumber'=>'TEST00001','trackContent'=>$status,'trackDate'=>$date,'trackDetails'=>[]
            ]]]]);
        }
        foreach ($cases as [$status,$date,$reason]) {
            $this->assertSame(['found'=>false,'reason'=>$reason], $gateway->inspect('4px','TEST00001'));
        }
    }

    public function test_scheduled_partial_poll_isolated_and_safe_aggregate_log(): void
    {
        $this->enable();
        config(['speeda.schedule_enabled'=>true]);
        $logger=\Mockery::spy(\Psr\Log\LoggerInterface::class);
        \Illuminate\Support\Facades\Log::shouldReceive('channel')->with('daily')->once()->andReturn($logger);
        $shipments = [];
        foreach (['TEST00001','TEST00002','TEST00003','TEST00004','TEST00005','TEST00006'] as $number) {
            $shipment = $this->shipment($number);
            $shipment->update(['shipped_at'=>now()->subDay()]);
            $shipments[] = $shipment;
        }
        Http::fake(function ($request) {
            $number = $request['documentCode'];
            if ($number === 'TEST00005') return Http::response([], 503);
            $messages = ['TEST00001'=>'Unknown','TEST00002'=>'Delivered','TEST00003'=>'Delivered to carrier',
                'TEST00004'=>'Out for delivery','TEST00006'=>'Delivered'];
            return Http::response([['ack'=>true,'data'=>[[
                'trackingNumber'=>$number,'trackContent'=>$messages[$number],
                'trackDate'=>$number === 'TEST00002' ? '2026-02-31 12:00:00' : '2026-12-10 12:00:00','trackDetails'=>[]
            ]]]]);
        });
        $this->artisan('logistics:sync-speeda-delivery',['--scheduled'=>true,'--apply'=>true])->assertExitCode(1);
        foreach ([0,1,2,4] as $i) $this->assertNull($shipments[$i]->billingEvidence()->first());
        $this->assertSame('in_transit',$shipments[3]->billingEvidence()->firstOrFail()->delivery_status);
        $this->assertSame('delivered',$shipments[5]->billingEvidence()->firstOrFail()->delivery_status);
        $this->assertDatabaseCount('audit_records',2);
        $logger->shouldHaveReceived('log')->withArgs(function ($level,$event,$counts) {
            return $level==='warning' && $event==='speeda.delivery_evidence.poll'
                && $counts['selected']===6 && $counts['applied']===2 && $counts['unknown_status']===1
                && $counts['invalid_date']===1 && $counts['non_delivery']===1 && $counts['failed']===1
                && $counts['reasons']['tracking_http_failed']===1 && $counts['outcome']==='partial_failure'
                && ! str_contains(json_encode($counts),'TEST000');
        })->once();
    }

    public function test_scheduled_unknown_is_an_observable_unresolved_result_not_fake_delivery(): void
    {
        $this->enable(); config(['speeda.schedule_enabled'=>true]);
        $logger=\Mockery::spy(\Psr\Log\LoggerInterface::class);
        \Illuminate\Support\Facades\Log::shouldReceive('channel')->with('daily')->once()->andReturn($logger);
        $this->fake('Unknown');
        $shipment=$this->shipment(); $shipment->update(['shipped_at'=>now()->subDay()]);
        $this->artisan('logistics:sync-speeda-delivery',['--scheduled'=>true,'--apply'=>true])->assertExitCode(0);
        $this->assertNull($shipment->billingEvidence()->first());
        $this->assertDatabaseCount('audit_records',0);
        $logger->shouldHaveReceived('log')->withArgs(fn ($level,$event,$counts) =>
            $level==='warning' && $event==='speeda.delivery_evidence.poll' && $counts['outcome']==='unresolved_evidence'
            && $counts['unknown_status']===1 && $counts['applied']===0)->once();
    }

    public function test_scheduled_total_transport_failure_remains_failure(): void
    {
        $this->enable();
        config(['speeda.schedule_enabled'=>true]);
        Http::fake(fn () => Http::response([],503));
        $shipment=$this->shipment(); $shipment->update(['shipped_at'=>now()->subDay()]);
        $this->artisan('logistics:sync-speeda-delivery',['--scheduled'=>true,'--apply'=>true])->assertExitCode(1);
        $this->assertNull($shipment->billingEvidence()->first());
        $this->assertDatabaseCount('audit_records',0);
    }

    private function shipment(string $number = 'TEST00001'): Shipment
    {
        $order = Order::create([
            'internal_order_number' => 'SPEEDA-'.$number, 'erp_order_id' => 'SPEEDA-'.$number.'-1',
            'source_type' => 'woocommerce', 'order_kind' => 'customer',
            'external_order_number' => 'SPEEDA-EXT-'.$number, 'order_date' => '2026-12-01',
            'order_status' => 'shipped', 'currency' => 'USD',
        ]);

        return $order->shipment()->create([
            'shipment_status' => 'shipped', 'carrier' => '4PX',
            'tracking_number' => $number, 'shipped_at' => '2026-12-01 00:00:00',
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
        // JSON object ordering is not evidence; emulate a database round trip in SQLite too.
        $raw=$billing->raw_evidence;
        $payload=array_reverse($raw['delivery_evidence'],true);
        $payload['checkpoint']=array_reverse($payload['checkpoint'],true);
        $raw['delivery_evidence']=$payload;
        $billing->update(['raw_evidence'=>$raw]);
        $this->artisan('logistics:sync-speeda-delivery', $args + ['--apply' => true])->assertExitCode(0);
        $this->assertDatabaseCount('audit_records', 1);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('audit_records')->where('action','shipment.delivery_evidence_ingested')->where('entity_type',get_class($billing))->where('entity_id',(string)$billing->getKey())->count());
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
