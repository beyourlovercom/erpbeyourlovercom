<?php

namespace Tests\Unit\Logistics;

use App\Modules\Logistics\Application\Xlwms\DeRestockContract as C;
use PHPUnit\Framework\TestCase;

final class DeRestockContractTest extends TestCase
{
    private function fixture(): array
    {
        return ['warehouse_id' => 77, 'reference' => 'TEST-DE-1', 'lines' => [
            ['product_id' => 1, 'sku' => 'TEST-A', 'warehouse_sku' => 'TEST-A', 'warehouse_sku_verified' => true, 'actual_qty' => 7],
            ['product_id' => 2, 'sku' => 'TEST-B', 'warehouse_sku' => 'TEST-B', 'warehouse_sku_verified' => true, 'actual_qty' => 3]],
            'cartons' => [
                ['carton_no' => 1, 'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 10, 'weight_kg' => 1.125, 'lines' => [['product_id' => 1, 'qty' => 5]]],
                ['carton_no' => 2, 'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 10, 'weight_kg' => 2, 'lines' => [['product_id' => 1, 'qty' => 2], ['product_id' => 2, 'qty' => 3]]]]];
    }

    private function detail(): array
    {
        return ['whCode' => 'Hannover', 'inboundOrderNo' => 'IB-TEST', 'inboundType' => 1, 'forecastType' => 1, 'referOrderNo' => 'TEST-DE-1', 'thirdOrderNo' => 'TEST-DE-1',
            'inboundBoxTypeVOList' => [], 'inboundSkuVOList' => [
                ['sku' => 'TEST-A', 'quantity' => 7, 'receivedQuantity' => 0], ['sku' => 'TEST-B', 'quantity' => 3, 'receivedQuantity' => 0]]];
    }

    public function test_exact_case_mode_and_mixed_carton_payload(): void
    {
        $p = C::payload($this->fixture(), 77, ['TEST-A', 'TEST-B']);
        self::assertSame('Hannover', $p['whCode']);
        self::assertSame(1, $p['inboundType']);
        self::assertSame(1, $p['forecastType']);
        self::assertSame(0, $p['isSubmit']);
        self::assertSame(1, $p['boxMarkIncrementType']);
        self::assertCount(2, $p['boxTypeList']);
        self::assertSame(1, $p['boxTypeList'][1]['ctns']);
        self::assertSame(1.125, $p['boxTypeList'][0]['weight']);
        self::assertSame([['sku' => 'TEST-A', 'quantity' => 2], ['sku' => 'TEST-B', 'quantity' => 3]], $p['boxTypeList'][1]['productList']);
        $r = C::requireBinding($p, $this->detail(), 'IB-TEST');
        self::assertFalse($r['carton_verified']);
        self::assertFalse($r['box_details_present']);
        self::assertSame(0, $r['received_units']);
    }

    public function test_reject_case_only_match(): void
    {
        $this->expectExceptionMessage('DE_RESTOCK_SKU');
        C::payload($this->fixture(), 77, ['test-a', 'TEST-B']);
    }

    public function test_reject_alias(): void
    {
        $s = $this->fixture();
        $s['lines'][0]['warehouse_sku'] = 'TEST-A New';
        $this->expectExceptionMessage('DE_RESTOCK_SKU');
        C::payload($s, 77, ['TEST-A', 'TEST-B']);
    }

    public function test_reject_missing_quantity(): void
    {
        $s = $this->fixture();
        $s['cartons'][0]['lines'][0]['qty'] = 4;
        $this->expectExceptionMessage('DE_RESTOCK_TOTAL');
        C::payload($s, 77, ['TEST-A', 'TEST-B']);
    }

    public function test_reject_missing_dimensions(): void
    {
        $s = $this->fixture();
        $s['cartons'][0]['weight_kg'] = null;
        $this->expectExceptionMessage('DE_RESTOCK_DIMENSIONS');
        C::payload($s, 77, ['TEST-A', 'TEST-B']);
    }

    public function test_historical_without_reference_is_not_a_binding(): void
    {
        $r = $this->detail();
        $r['referOrderNo'] = '';
        $r['thirdOrderNo'] = '';
        self::assertSame(['TEST-A' => 7, 'TEST-B' => 3], C::totals($r, 'IB-TEST')['sku_totals']);
        $this->expectExceptionMessage('DE_RESTOCK_REFERENCE_MISMATCH');
        C::requireBinding(C::payload($this->fixture(), 77, ['TEST-A', 'TEST-B']), $r, 'IB-TEST');
    }

    public function test_label_parameters_match_documented_100x100_and_70x30_sku(): void
    {
        self::assertSame(['inboundOrderNo' => 'IB-TEST', 'inboundType' => 1, 'page' => 1, 'pageSize' => 100], C::boxPageRequest('IB-TEST'));
        $p = C::cartonRequest('IB-TEST', 7);
        self::assertSame(2, $p['sizeType']);
        self::assertSame(7, $p['boxNoMax']);
        self::assertArrayNotHasKey('needPackingList', $p);
        $p = C::skuRequest('IB-TEST', 96);
        self::assertSame(2, $p['sizeType']);
        self::assertSame(1, $p['codeType']);
        self::assertFalse($p['isNew']);
    }

    public function test_original_pdf_is_preserved_and_zip_rejected(): void
    {
        $p = "%PDF-1.4\n% synthetic fixture only\n%%EOF\n";
        self::assertSame($p, C::originalPdf(['code' => 200, 'data' => base64_encode($p)]));
        $this->expectExceptionMessage('DE_RESTOCK_OFFICIAL_PDF');
        C::originalPdf(['code' => 200, 'data' => base64_encode("PK\x03\x04")]);
    }

    public function test_wrong_warehouse_rejected(): void
    {
        $r = $this->detail();
        $r['whCode'] = 'OTHER';
        $this->expectExceptionMessage('DE_RESTOCK_IDENTITY');
        C::totals($r,'IB-TEST');
    }
}
