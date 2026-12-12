<?php

namespace Tests\Feature\Logistics;

use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ShipOutProductionReadOnlyGatewayTest extends TestCase
{
    private mixed $oldEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->oldEnv = $this->app['env'];
        $this->app->instance('env', 'production');
        config()->set('shipout.production_read_enabled', false);
        config()->set('shipout.production_app_key', 'fake-app-key');
        config()->set('shipout.production_app_secret', 'fake-secret');
        config()->set('shipout.production_bearer', 'bearer fake-token');
        config()->set('shipout.production_warehouse_id', 'PROD-W-1');
        config()->set('shipout.production_client_org_id', 'PROD-ORG-1');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->app->instance('env', $this->oldEnv);
        parent::tearDown();
    }

    private function gateway(): ShipOutProductionReadOnlyGateway
    {
        return new ShipOutProductionReadOnlyGateway;
    }

    public function test_read_disabled_by_default_even_with_credentials(): void
    {
        $this->expectExceptionMessage('SHIPOUT_PROD_READ_DISABLED');
        try {
            $this->gateway()->warehouses();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_production_gateway_denies_nonproduction_environment(): void
    {
        config()->set('shipout.production_read_enabled', true);
        $this->app->instance('env', 'testing');
        $this->expectExceptionMessage('SHIPOUT_PROD_ENVIRONMENT_DENIED');
        try {
            $this->gateway()->warehouses();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_credentials_missing_never_egress(): void
    {
        config()->set('shipout.production_read_enabled', true);
        config()->set('shipout.production_bearer', '');
        $this->expectExceptionMessage('SHIPOUT_PROD_CREDENTIAL_MISSING');
        try {
            $this->gateway()->warehouses();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_warehouse_get_uses_fixed_production_host_signed_headers(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => [
                ['warehouseId' => 'PROD-W-1', 'warehouseName' => 'West'],
            ],
        ], 200)]);
        $this->assertSame('PROD-W-1', $this->gateway()->warehouses()[0]['warehouseId']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://open.shipout.com/api/open-api/oms/info/warehouse/list'
            && $request->hasHeader('Authorization', 'bearer fake-token')
            && $request->hasHeader('appKey', 'fake-app-key')
            && $request->hasHeader('sign')
            && $request->hasHeader('version', '1.0.0'));
    }

    public function test_warehouse_duplicate_is_rejected(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => [
                ['warehouseId' => 'A'], ['warehouseId' => 'A'],
            ],
        ], 200)]);
        $this->expectExceptionMessage('SHIPOUT_PROD_WAREHOUSE_UNTRUSTED');
        $this->gateway()->warehouses();
    }

    public function test_stock_reads_only_available_quantity_from_bound_organization_and_warehouse(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => ['total' => 1, 'records' => [
                ['omsSku' => 'REAL-SKU', 'warehouseId' => 'PROD-W-1',
                    'availableQuantity' => 2, 'standardQuantity' => 99,
                    'recipientPhone' => 'DO_NOT_LEAK'],
            ]],
        ], 200)]);
        $stock = $this->gateway()->stock();
        $this->assertSame(2, $stock['records'][0]['availableQuantity']);
        $this->assertStringNotContainsString('DO_NOT_LEAK', json_encode($stock));
        $this->assertArrayNotHasKey('standardQuantity', $stock['records'][0]);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_contains($request->url(), 'clientOrgId=PROD-ORG-1')
            && str_contains($request->url(), 'warehouseId=PROD-W-1'));
    }

    public function test_stock_never_queries_without_exact_organization_binding(): void
    {
        config()->set('shipout.production_read_enabled', true);
        config()->set('shipout.production_client_org_id', '');
        $this->expectExceptionMessage('SHIPOUT_PROD_IDENTITY_UNBOUND');
        try {
            $this->gateway()->stock();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_stock_from_other_warehouse_rejected(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => ['total' => 1, 'records' => [
                ['omsSku' => 'SKU-A', 'warehouseId' => 'WRONG-W',
                    'availableQuantity' => 10],
            ]],
        ], 200)]);
        $this->expectExceptionMessage('SHIPOUT_PROD_STOCK_UNTRUSTED');
        $this->gateway()->stock();
    }

    public function test_incomplete_page_rejected(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => ['total' => 5, 'records' => []],
        ], 200)]);
        $this->expectExceptionMessage('SHIPOUT_PROD_PAGE_INCOMPLETE');
        $this->gateway()->products();
    }

    public function test_provider_auth_errors_do_not_leak_response(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response(['message' => 'SECRET_FROM_PROVIDER'], 401)]);
        $this->expectExceptionMessage('SHIPOUT_PROD_HTTP_REJECTED');
        $this->gateway()->warehouses();
    }

    public function test_redirect_does_not_follow(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response('', 302, ['Location' => 'https://other.example.invalid'])]);
        $this->expectExceptionMessage('SHIPOUT_PROD_HTTP_REJECTED');
        $this->gateway()->warehouses();
    }

    public function test_official_utc_source_and_owner_shanghai_display_never_enable_tracking_apply(): void
    {
        $this->assertSame('UTC', config('shipout.production_shipped_time_source_timezone'));
        $this->assertSame('Asia/Shanghai', config('shipout.production_shipped_time_display_timezone_preview'));
        $this->assertFalse((bool) config('shipout.production_shipped_time_timezone_verified'));
        $this->assertFalse((bool) config('shipout.production_tracking_apply_enabled'));
        $local = new \DateTimeImmutable('2026-10-30 10:00:00', new \DateTimeZone('UTC'));
        $this->assertSame('2026-10-30 18:00:00', $local->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s'));
        Http::assertNothingSent();
    }

    public function test_r10_production_order_page_uses_only_fixed_signed_get_and_redacts_pii(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => ['total' => 1, 'records' => [[
                'orderNO' => 'C99999-007', 'orderId' => 'ORDER-123',
                'warehouseId' => 'PROD-W-1', 'status' => 2,
                'recipientPhone' => 'NEVER_EXPOSE_PHONE', 'addressLine1' => 'NEVER_EXPOSE_ADDRESS',
            ]],
            ],
        ], 200)]);
        $orders = $this->gateway()->orderPage('PROD-W-1', 'C99999-007');
        $this->assertSame(1, $orders['total']);
        $this->assertSame([['orderNO' => 'C99999-007', 'orderId' => 'ORDER-123', 'status' => 2]], $orders['records']);
        $this->assertStringNotContainsString('NEVER_EXPOSE', json_encode($orders));
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req->method() === 'GET'
            && str_contains($req->url(), '/open-api/oms/order/queryListV2')
            && str_contains($req->url(), 'warehouseId=PROD-W-1')
            && str_contains($req->url(), 'orderNO=C99999-007'));
    }

    public function test_r10_cancel_reason_is_classified_without_exposing_original_text(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => ['total' => 1, 'records' => [[
                'orderNO' => 'C99999-007', 'orderId' => 'ORDER-123',
                'warehouseId' => 'PROD-W-1', 'status' => 6,
                'cancelReason' => 'C99999-007 has been detected as duplicated order PRIVATE CUSTOMER TEXT',
            ]]],
        ], 200)]);
        $result = $this->gateway()->orderPage('PROD-W-1', 'C99999-007');
        $this->assertSame('PROVIDER_DUPLICATE_ORDER', $result['records'][0]['cancel_category']);
        $this->assertStringNotContainsString('PRIVATE CUSTOMER', json_encode($result));
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_balance_cancellation_reason_is_specific_and_redacted(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => ['total' => 1, 'records' => [[
                'orderNO' => 'C99999-007', 'orderId' => 'ORDER-123',
                'warehouseId' => 'PROD-W-1', 'status' => 6,
                'cancelReason' => 'Account Balance or Credit insufficient PRIVATE CUSTOMER TEXT',
            ]]],
        ], 200)]);
        $result = $this->gateway()->orderPage('PROD-W-1', 'C99999-007');
        $this->assertSame('PROVIDER_ACCOUNT_BALANCE_INSUFFICIENT', $result['records'][0]['cancel_category']);
        $this->assertStringNotContainsString('PRIVATE CUSTOMER', json_encode($result));
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_cancelled_retry_requires_fresh_exact_unshipped_detail(): void
    {
        config()->set('shipout.production_read_enabled', true);
        $data = ['orderNO' => 'C99999-007', 'orderId' => 'ORDER-123',
            'warehouseId' => 'PROD-W-1', 'status' => 6,
            'orderShipments' => [['outboundStatus' => 0, 'trackingNumber' => null]]];
        Http::fake(['https://open.shipout.com/api/*' => Http::sequence()
            ->push(['result' => 'OK', 'data' => $data])
            ->push(['result' => 'OK', 'data' => array_replace($data, ['status' => 4])])
            ->push(['result' => 'OK', 'data' => array_replace($data, ['orderShipments' => [['outboundStatus' => 0, 'trackingNumber' => 'TEST-TRACKING']]])])]);
        $this->gateway()->assertCancelledUnshipped('PROD-W-1', 'ORDER-123', 'C99999-007');
        foreach (['SHIPOUT_RETRY_CANCEL_NOT_VERIFIED', 'SHIPOUT_RETRY_OUTBOUND_EVIDENCE'] as $code) {
            try {
                $this->gateway()->assertCancelledUnshipped('PROD-W-1', 'ORDER-123', 'C99999-007');
                $this->fail('Unsafe retry allowed');
            } catch (\RuntimeException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_r10_missing_or_cross_warehouse_order_identity_never_egresses(): void
    {
        config()->set('shipout.production_read_enabled', true);
        foreach ([['WRONG-W', 'C99999-007'], ['PROD-W-1', ''], ['PROD-W-1', 'C 99999']] as [$wh, $ref]) {
            try {
                $this->gateway()->orderPage($wh, $ref);
                $this->fail('Untrusted duplicate query identity must fail');
            } catch (\RuntimeException $e) {
                $this->assertSame('SHIPOUT_PROD_ORDER_IDENTITY_UNBOUND', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_r10_provider_mismatched_order_ref_is_blocked(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => ['total' => 1, 'records' => [[
                'orderNO' => 'DIFFERENT-REFERENCE', 'orderId' => 'ORDER-X',
            ]]],
        ], 200)]);
        $this->expectExceptionMessage('SHIPOUT_PROD_ORDER_ROW_UNTRUSTED');
        $this->gateway()->orderPage('PROD-W-1', 'C99999-007');
    }

    public function test_r10_order_duplicate_get_is_disabled_by_default(): void
    {
        $this->expectExceptionMessage('SHIPOUT_PROD_READ_DISABLED');
        try {
            $this->gateway()->orderPage('PROD-W-1', 'C99999-007');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_official_detail_get_proves_exact_real_outbound_without_exposing_recipient_pii(): void
    {
        config()->set('shipout.production_read_enabled', true);
        $tracking = '9434650105794040132223';
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => [
                'orderId' => 'ORDER-123', 'orderNO' => 'C99999-007',
                'warehouseId' => 'PROD-W-1', 'status' => 4,
                'orderRecipient' => ['phone' => 'DO_NOT_LEAK_PHONE'],
                'orderShipments' => [[
                    'outboundNO' => 'OUTBOUND-123', 'outboundStatus' => 4,
                    'trackingNumber' => $tracking,
                    'shippedTime' => now('UTC')->subDay()->format('Y-m-d H:i:s'),
                    'packageList' => [['trackingNumber' => $tracking,
                        'recipient' => 'DO_NOT_LEAK_ADDRESS']],
                ]],
            ],
        ], 200)]);
        $proof = $this->gateway()->verifiedShippedEvidence(
            'PROD-W-1', 'ORDER-123', 'C99999-007', $tracking,
        );
        $this->assertSame('OUTBOUND-123', $proof['outbound_reference']);
        $this->assertArrayHasKey('shipped_time_utc', $proof);
        $this->assertStringNotContainsString('DO_NOT_LEAK', json_encode($proof));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->method() === 'GET'
            && str_contains($r->url(), '/open-api/oms/order/query?')
            && str_contains($r->url(), 'orderId=ORDER-123'));
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_provider_detail_missing_exact_tracking_is_never_authoritative(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/*' => Http::response([
            'result' => 'OK', 'data' => [
                'orderId' => 'ORDER-123', 'orderNO' => 'C99999-007', 'status' => 4,
                'orderShipments' => [[
                    'outboundNO' => 'OUTBOUND-123', 'outboundStatus' => 4,
                    'trackingNumber' => '9434650105794040139999',
                    'shippedTime' => now('UTC')->subDay()->format('Y-m-d H:i:s'),
                    'packageList' => [['trackingNumber' => '9434650105794040139999']],
                ]],
            ],
        ], 200)]);
        $this->expectExceptionMessage('SHIPOUT_PROD_OUTBOUND_NOT_VERIFIED');
        try {
            $this->gateway()->verifiedShippedEvidence(
                'PROD-W-1', 'ORDER-123', 'C99999-007', '9434650105794040132223',
            );
        } finally {
            Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        }
    }

    public function test_detail_api_is_denied_without_signed_get_permission(): void
    {
        $this->expectExceptionMessage('SHIPOUT_PROD_READ_DISABLED');
        try {
            $this->gateway()->verifiedShippedEvidence(
                'PROD-W-1', 'ORDER-123', 'C99999-007', '9434650105794040132223',
            );
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_carton_document_requires_separate_gate(): void
    {
        config()->set('shipout.production_read_enabled', true);
        config()->set('shipout.production_carton_read_enabled', false);
        $this->expectExceptionMessage('SHIPOUT_CARTON_READ_DISABLED');
        try {
            $this->gateway()->cartonMarkByReference('IB-TEST-1', '90002');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_carton_document_rechecks_identity_and_preserves_binary(): void
    {
        config()->set('shipout.production_read_enabled', true);
        config()->set('shipout.production_carton_read_enabled', true);
        $pdf = "%PDF-1.4\n% synthetic envelope test only\n%%EOF\n";
        Http::fake([
            'https://open.shipout.com/api/open-api/oms/inbound/list*' => Http::response(['result' => 'OK', 'data' => ['total' => 1, 'records' => [
                ['warehouseId' => 'PROD-W-1', 'inboundOrderNO' => 'IB-TEST-1', 'inboundingId' => '90002', 'status' => '2'],
            ]]]),
            'https://open.shipout.com/api/open-api/oms/inbound/cartonMark*' => Http::response(['result' => 'OK', 'data' => ['cartonMarkBase64' => base64_encode($pdf)]]),
        ]);
        $this->assertSame($pdf, $this->gateway()->cartonMarkByReference('IB-TEST-1', '90002'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->url() === 'https://open.shipout.com/api/open-api/oms/inbound/cartonMark?inboundId=90002');
    }

    public function test_carton_document_refuses_wrong_inbound_before_post(): void
    {
        config()->set('shipout.production_read_enabled', true);
        config()->set('shipout.production_carton_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/open-api/oms/inbound/list*' => Http::response(['result' => 'OK', 'data' => ['total' => 1, 'records' => [
            ['warehouseId' => 'PROD-W-1', 'inboundOrderNO' => 'IB-TEST-1', 'inboundingId' => '90003', 'status' => '2'],
        ]]])]);
        $this->expectExceptionMessage('SHIPOUT_CARTON_IDENTITY_MISMATCH');
        try {
            $this->gateway()->cartonMarkByReference('IB-TEST-1', '90002');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_business_reference_uses_documented_exact_query_key(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/open-api/oms/inbound/list*' => Http::response(['result' => 'OK', 'data' => ['total' => 1, 'records' => [
            ['warehouseId' => 'PROD-W-1', 'inboundBizUniqueNO' => 'TEST-REF', 'inboundOrderNO' => 'IB-TEST-1'],
        ]]])]);
        self::assertSame('IB-TEST-1', $this->gateway()->inboundByBusinessReference('TEST-REF')['records'][0]['inboundOrderNO']);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), 'inboundBizUniqueNOs=TEST-REF') && str_contains($r->url(), 'warehouseId=PROD-W-1'));
        Http::assertSentCount(1);
    }

    public function test_business_reference_rejects_nonmatching_remote_record(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/open-api/oms/inbound/list*' => Http::response(['result' => 'OK', 'data' => ['total' => 1, 'records' => [
            ['warehouseId' => 'PROD-W-1', 'inboundBizUniqueNO' => 'OTHER', 'inboundOrderNO' => 'IB-TEST-1'],
        ]]])]);
        $this->expectExceptionMessage('SHIPOUT_INBOUND_IDENTITY_MISMATCH');
        $this->gateway()->inboundByBusinessReference('TEST-REF');
    }

    public function test_moreplus_catalog_audit_evidence_does_not_change_default_projection(): void
    {
        config()->set('shipout.production_read_enabled', true);
        Http::fake(['https://open.shipout.com/api/open-api/oms/product/queryList*' => Http::response(['result' => 'OK', 'data' => ['total' => 2, 'records' => [
            ['omsSku' => 'TEST-A', 'skuId' => '10001', 'status' => 1, 'warehouseIds' => [], 'orgId' => 'PROD-ORG-1', 'wmsSkus' => [['omsSku' => 'TEST-A', 'warehouseId' => 'PROD-W-1', 'auditStatus' => 2]]],
            ['omsSku' => 'TEST-B', 'skuId' => '10002', 'status' => 1, 'warehouseIds' => ['PROD-W-1'], 'orgId' => 'PROD-ORG-1', 'wmsSkus' => [['omsSku' => 'TEST-B', 'warehouseId' => 'PROD-W-1', 'auditStatus' => 1]]],
        ]]])]);
        self::assertArrayNotHasKey('warehouse_approved', $this->gateway()->products()['records'][0]);
        $rows = $this->gateway()->products(1, 100, true)['records'];
        self::assertTrue($rows[0]['warehouse_approved']);
        self::assertFalse($rows[1]['warehouse_approved']);
    }
}
