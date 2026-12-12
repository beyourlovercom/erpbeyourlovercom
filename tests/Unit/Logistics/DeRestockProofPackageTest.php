<?php

namespace Tests\Unit\Logistics;

use App\Modules\Inventory\Application\IndependentRestock\RestockWorkbook;
use App\Modules\Logistics\Application\Xlwms\DeRestockBoxProof;
use App\Modules\Logistics\Application\Xlwms\DeRestockContract;
use App\Modules\Logistics\Application\Xlwms\DeRestockPdfVerifier;
use App\Modules\Logistics\Application\Xlwms\DeRestockPreviewPackage;
use App\Modules\Logistics\Application\Xlwms\DeRestockSkuPlan;
use Tests\TestCase;
use ZipArchive;

final class DeRestockProofPackageTest extends TestCase
{
    private function fixture(): array
    {
        $s = ['warehouse_id' => 77, 'reference' => 'TEST-DE-1', 'transport_mode' => 'sea', 'document_date' => '2026-12-12', 'warehouse' => ['country_code' => 'DE'], 'lines' => [
            ['product_id' => 101, 'sku' => 'TEST-A', 'warehouse_sku' => 'TEST-A', 'warehouse_sku_verified' => true, 'actual_qty' => 7],
            ['product_id' => 102, 'sku' => 'TEST-B', 'warehouse_sku' => 'TEST-B', 'warehouse_sku_verified' => true, 'actual_qty' => 3]],
            'cartons' => [['carton_no' => 1, 'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 10, 'weight_kg' => 1.125, 'lines' => [['product_id' => 101, 'qty' => 5]]],
                ['carton_no' => 2, 'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 10, 'weight_kg' => 2, 'lines' => [['product_id' => 101, 'qty' => 2], ['product_id' => 102, 'qty' => 3]]]]];
        $d = ['whCode' => 'Hannover', 'inboundOrderNo' => 'IB-TEST', 'inboundType' => 1, 'forecastType' => 1, 'referOrderNo' => 'TEST-DE-1', 'thirdOrderNo' => 'TEST-DE-1', 'status' => 1, 'inboundSkuVOList' => [
            ['sku' => 'TEST-A', 'quantity' => 7, 'receivedQuantity' => 0], ['sku' => 'TEST-B', 'quantity' => 3, 'receivedQuantity' => 0]]];
        $row = fn ($sku, $q) => ['sku' => $sku, 'barcode' => $sku, 'productName' => 'Fixture '.$sku, 'quantity' => $q];
        $r = [['boxNo' => 1, 'shippingMark' => 'TEST-PACK-X', 'skuKind' => 1, 'quantity' => 5, 'productList' => [$row('TEST-A', 5)]],
            ['boxNo' => 1, 'shippingMark' => 'TEST-PACK-Y', 'skuKind' => 2, 'quantity' => 5, 'productList' => [$row('TEST-A', 2), $row('TEST-B', 3)]]];

        return [$s, $d, $r, DeRestockContract::payload($s, 77, ['TEST-A', 'TEST-B'])];
    }

    public function test_exact_shipping_marks_not_box_no_and_mixed_contents(): void
    {
        [$s,$d,$r,$b] = $this->fixture();
        $p = DeRestockBoxProof::build($d, $r, 'IB-TEST', $b);
        self::assertTrue($p['binding_eligible']);
        self::assertSame('TEST-PACK-Y', $p['carton']['boxes'][1]['pack_id']);
        self::assertSame(['TEST-A' => 7, 'TEST-B' => 3], $p['sku']['sku_quantities']);
        self::assertFalse(DeRestockBoxProof::build($d, $r, 'IB-TEST')['binding_eligible']);
    }

    public function test_wrong_carton_allocation_even_when_total_equal_is_rejected(): void
    {
        [$s,$d,$r,$b] = $this->fixture();
        $r[0]['productList'][0]['quantity'] = 4;
        $r[0]['quantity'] = 4;
        $r[1]['productList'][0]['quantity'] = 3;
        $r[1]['quantity'] = 6;
        $this->expectExceptionMessage('DE_RESTOCK_BOX_CONTENTS');
        DeRestockBoxProof::build($d, $r, 'IB-TEST', $b);
    }

    public function test_wrong_barcode_rejected(): void
    {
        [$s,$d,$r,$b] = $this->fixture();
        $r[0]['productList'][0]['barcode'] = 'test-a';
        $this->expectExceptionMessage('DE_RESTOCK_BOX_SKU');
        DeRestockBoxProof::build($d, $r, 'IB-TEST', $b);
    }

    public function test_duplicate_mark_rejected(): void
    {
        [$s,$d,$r,$b] = $this->fixture();
        $r[1]['shippingMark'] = $r[0]['shippingMark'];
        $this->expectExceptionMessage('DE_RESTOCK_BOX_IDENTITY');
        DeRestockBoxProof::build($d, $r, 'IB-TEST', $b);
    }

    public function test_registration_profile_preserves_erp_data_and_no_dangerous_goods_inference(): void
    {
        $d = DeRestockSkuPlan::defaults((object) ['sku' => 'TEST-A', 'name' => 'Fixture', 'shipping_weight_kg' => 0.673, 'length_cm' => 25, 'width_cm' => 18, 'height_cm' => 10, 'has_battery' => true]);
        self::assertSame(['dangerousCargo'], DeRestockSkuPlan::missing($d));
        $p = DeRestockSkuPlan::payload($d, ['dangerousCargo' => 2]);
        self::assertSame('0.673', $p['weight']);
        self::assertSame(2, $p['dangerousCargo']);
        $this->expectExceptionMessage('DE_RESTOCK_SKU_OVERRIDE');
        DeRestockSkuPlan::payload($d, ['sku' => 'OTHER', 'dangerousCargo' => 2]);
    }

    public function test_complete_preview_retains_both_original_pdfs_and_no_duplicate_copies(): void
    {
        [$s,$d,$r,$b] = $this->fixture();
        $p = DeRestockBoxProof::build($d, $r, 'IB-TEST', $b);
        $v = $this->createMock(DeRestockPdfVerifier::class);
        $v->expects($this->exactly(4))->method('verify');
        $svc = new DeRestockPreviewPackage(new RestockWorkbook, $v);
        $carton = "%PDF-1.4\n% synthetic carton\n%%EOF";
        $sku = "%PDF-1.4\n% synthetic expanded labels\n%%EOF";
        $blue = [];
        foreach (['TEST-A' => 7, 'TEST-B' => 3] as $k => $q) {
            $pdf = "%PDF-1.4\n%%EOF";
            $btw = 'Document: CompatibleVersion=9.4; ArchiveVersion=88411 fixture';
            $blue[$k] = ['quantity' => $q, 'pdf' => $pdf, 'pdf_sha256' => hash('sha256', $pdf), 'btw' => $btw, 'btw_sha256' => hash('sha256', $btw)];
        }
        $bytes = $svc->build($s, $p, $carton, $sku, $blue);
        $tmp = tempnam(sys_get_temp_dir(), 'de-test-');
        file_put_contents($tmp, $bytes);
        try {
            $z = new ZipArchive;
            self::assertTrue($z->open($tmp));
            self::assertSame($carton, $z->getFromName('箱唛.pdf'));
            self::assertSame($sku, $z->getFromName('SKU标签-已按数量展开.pdf'));
            $m = json_decode($z->getFromName('manifest.json'), true);
            self::assertTrue($m['sku_pdf_already_expanded']);
            self::assertSame('test-only', $m['scope']);
            foreach ($m['files'] as $name => $hash) {
                self::assertSame($hash, hash('sha256', $z->getFromName($name)));
            }$z->close();
        } finally {
            @unlink($tmp);
        }
    }

    public function test_historical_package_and_missing_blue_rejected(): void
    {
        [$s,$d,$r,$b] = $this->fixture();
        $v = $this->createMock(DeRestockPdfVerifier::class);
        $v->expects($this->never())->method('verify');
        $svc = new DeRestockPreviewPackage(new RestockWorkbook, $v);
        try {
            $svc->build($s, DeRestockBoxProof::build($d, $r, 'IB-TEST'), '', '', []);
            self::fail('historical cannot bind');
        } catch (\RuntimeException $e) {
            self::assertSame('DE_RESTOCK_NOT_BOUND',$e->getMessage());
        }
        $this->expectExceptionMessage('DE_RESTOCK_INCOMPLETE_PACKAGE');
        $svc->build($s,DeRestockBoxProof::build($d,$r,'IB-TEST',$b),'','',[]);
    }
}
