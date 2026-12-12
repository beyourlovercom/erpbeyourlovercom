<?php

namespace Tests\Feature\Logistics;

use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventoryReadOnlyGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class DeRestockDocumentGatewayTest extends TestCase
{
    private function connection(string $warehouse = 'Hannover'): WarehouseOpenApiConnection
    {
        return new WarehouseOpenApiConnection(['provider' => 'xlwms', 'oms_warehouse_code' => $warehouse, 'app_key_encrypted' => 'fixture', 'app_secret_encrypted' => 'fixture']);
    }

    private function detail(): array
    {
        return ['inboundOrderNo' => 'IB-TEST', 'whCode' => 'Hannover', 'inboundType' => 1, 'forecastType' => 1, 'inboundSkuVOList' => [['sku' => 'TEST-A', 'quantity' => 7, 'receivedQuantity' => 0]]];
    }

    public function test_default_off_and_wrong_warehouse_make_no_http_requests(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        foreach ([[false, 'Hannover'], [true, 'US-SM']] as [$enabled,$warehouse]) {
            config(['xlwms.de_restock_documents_read_enabled' => $enabled]);
            try {
                (new XlwmsInventoryReadOnlyGateway)->deRestockCartonPdf($this->connection($warehouse), 'IB-TEST', 1);
                self::fail('must reject');
            } catch (\RuntimeException $e) {
                self::assertSame('DE_RESTOCK_DOCUMENT_READ_DISABLED', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_exact_readback_then_official_pdf_and_box_page(): void
    {
        config(['xlwms.de_restock_documents_read_enabled' => true]);
        $pdf = "%PDF-1.4\n% synthetic fixture\n%%EOF\n";
        Http::preventStrayRequests();
        Http::fake([
            'https://api.xlwms.com/openapi/v1/inboundOrder/detail*' => Http::response(['code' => 200, 'data' => [$this->detail()]]),
            'https://api.xlwms.com/openapi/v1/inboundOrder/pageBoxSkuList*' => Http::response(['code' => 200, 'data' => ['records' => []]]),
            'https://api.xlwms.com/openapi/v1/inboundOrder/printBoxMark*' => Http::response(['code' => 200, 'data' => base64_encode($pdf)]),
            'https://api.xlwms.com/openapi/v1/inboundOrder/printSkuBarcode*' => Http::response(['code' => 200, 'data' => base64_encode($pdf)]),
        ]);
        $g = new XlwmsInventoryReadOnlyGateway;
        self::assertSame($pdf, $g->deRestockCartonPdf($this->connection(), 'IB-TEST', 1));
        self::assertSame($pdf, $g->deRestockSkuPdf($this->connection(), 'IB-TEST'));
        self::assertSame(['records' => []], $g->deRestockBoxPage($this->connection(), 'IB-TEST')['data']);
        Http::assertSentCount(6);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/printBoxMark?') && ((array) $r['data'])['sizeType'] === 2 && ((array) $r['data'])['boxNoMax'] === 1 && ! isset(((array) $r['data'])['printType']));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/printSkuBarcode?') && ((array) $r['data'])['codeType'] === 1 && ((array) $r['data'])['sizeType'] === 2);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/create') || str_contains($r->url(), '/batchCancel'));
    }

    public function test_sku_forecast_cannot_request_carton_pdf(): void
    {
        config(['xlwms.de_restock_documents_read_enabled' => true]);
        $d = $this->detail();
        $d['forecastType'] = 2;
        Http::preventStrayRequests();
        Http::fake(['https://api.xlwms.com/openapi/v1/inboundOrder/detail*' => Http::response(['code' => 200, 'data' => [$d]])]);
        $this->expectExceptionMessage('DE_RESTOCK_IDENTITY');
        try {
            (new XlwmsInventoryReadOnlyGateway)->deRestockCartonPdf($this->connection(), 'IB-TEST', 1);
        } finally {
            Http::assertSentCount(1);
        }
    }
}
