<?php

namespace Tests\Unit\Logistics;

use App\Modules\Inventory\Application\IndependentRestock\RestockWorkbook;
use App\Modules\Logistics\Application\ShipOut\MorePlusExistingInbound;
use App\Modules\Logistics\Application\ShipOut\MorePlusPdfVerifier;
use App\Modules\Logistics\Application\ShipOut\MorePlusRestockContract as C;
use App\Modules\Logistics\Application\ShipOut\MorePlusRestockPreviewPackage;
use App\Modules\Logistics\Application\ShipOut\MorePlusSkuLabels;
use PHPUnit\Framework\TestCase;

final class MorePlusRestockContractTest extends TestCase
{
    private function fixture(): array
    {
        $s = ['warehouse_id' => 1, 'reference' => 'TEST-ONLY-MP-1', 'transport_mode' => 'sea', 'lines' => [
            ['product_id' => 1, 'sku' => 'TEST-A', 'warehouse_sku' => 'TEST-A', 'warehouse_sku_verified' => true, 'actual_qty' => 7],
            ['product_id' => 2, 'sku' => 'TEST-B', 'warehouse_sku' => 'TEST-B', 'warehouse_sku_verified' => true, 'actual_qty' => 3],
        ], 'cartons' => [
            ['carton_no' => 1, 'weight_kg' => 1.25, 'length_cm' => 20, 'width_cm' => 15, 'height_cm' => 10, 'lines' => [['product_id' => 1, 'qty' => 5]]],
            ['carton_no' => 2, 'weight_kg' => 2.01, 'length_cm' => 25, 'width_cm' => 15, 'height_cm' => 12, 'lines' => [['product_id' => 1, 'qty' => 2], ['product_id' => 2, 'qty' => 3]]],
        ]];
        $ids = ['TEST-A' => '10001', 'TEST-B' => '10002'];
        $b = C::payload($s, '90001', $ids);
        $created = ['sid' => 1, 'status' => 1, 'inboundBizUniqueNO' => $b['inboundBizUniqueNO'], 'inboundingId' => '90002', 'inboundOrderNO' => 'IB-TEST-1', 'caseCount' => 2, 'skuCount' => 10, 'packageDetail' => [
            ['packageCode' => 'BOX-2', 'quantity' => 1, 'cartonMark' => [['cartonLabelNO' => 'TEST-PACK-2']]],
            ['packageCode' => 'BOX-1', 'quantity' => 1, 'cartonMark' => [['cartonLabelNO' => 'TEST-PACK-1']]],
        ]];
        $r = ['warehouseId' => '90001', 'inboundBizUniqueNO' => $b['inboundBizUniqueNO'], 'inboundingId' => '90002', 'inboundOrderNO' => 'IB-TEST-1', 'status' => '2', 'inboundingShortBizNO' => 'TEST-SHORT',
            'inboundItemCount' => [['omsSku' => 'TEST-A', 'skuId' => '10001', 'shortCode' => 'TEST-SHORT-A', 'quantity' => 7], ['omsSku' => 'TEST-B', 'skuId' => '10002', 'shortCode' => 'TEST-SHORT-B', 'quantity' => 3]],
            'receiveCount' => [['caseName' => 'T1', 'totalCount' => 1], ['caseName' => 'T2', 'totalCount' => 1]]];

        return [$s, $ids, $b, $created, $r];
    }

    public function test_one_physical_carton_per_package_and_metric_units(): void
    {
        [,, $b,$created,$r] = $this->fixture();
        self::assertSame('Ocean', $b['carrier']);
        self::assertSame(1, $b['arrivalType']);
        self::assertCount(2, $b['packages']);
        self::assertSame(1, $b['packages'][0]['quantity']);
        self::assertSame(1, $b['packages'][0]['weight1']);
        self::assertSame(250, $b['packages'][0]['weight2']);
        self::assertSame(10, $b['packages'][1]['weight2']);
        $p = C::cartonProof($b, $created, $r);
        self::assertSame(['BOX-2' => 'TEST-PACK-2', 'BOX-1' => 'TEST-PACK-1'], $p['carton_marks']);
    }

    public function test_no_alias_override(): void
    {
        [$s,$ids] = $this->fixture();
        $s['lines'][0]['warehouse_sku'] = 'TEST-A-OLD';
        $this->expectExceptionMessage('MP_RESTOCK_SKU');
        C::payload($s, '90001', $ids);
    }

    public function test_no_non_moreplus_order(): void
    {
        [$s,$ids] = $this->fixture();
        $s['warehouse_id'] = 7;
        $this->expectExceptionMessage('MP_RESTOCK_WAREHOUSE');
        C::payload($s, '90001', $ids);
    }

    public function test_no_unapproved_or_missing_sku(): void
    {
        [$s,$ids] = $this->fixture();
        unset($ids['TEST-A']);
        $this->expectExceptionMessage('MP_RESTOCK_SKU');
        C::payload($s, '90001', $ids);
    }

    public function test_no_partial_carton_total(): void
    {
        [$s,$ids] = $this->fixture();
        $s['cartons'][0]['lines'][0]['qty'] = 4;
        $this->expectExceptionMessage('MP_RESTOCK_TOTAL');
        C::payload($s, '90001', $ids);
    }

    public function test_no_reused_carton_code(): void
    {
        [,, $b,$c,$r] = $this->fixture();
        $c['packageDetail'][1]['cartonMark'][0]['cartonLabelNO'] = 'TEST-PACK-2';
        $this->expectExceptionMessage('MP_RESTOCK_CARTON_MARK');
        C::cartonProof($b, $c, $r);
    }

    public function test_no_wrong_warehouse_readback(): void
    {
        [,, $b,$c,$r] = $this->fixture();
        $r['warehouseId'] = '99999';
        $this->expectExceptionMessage('MP_RESTOCK_IDENTITY');
        C::cartonProof($b, $c, $r);
    }

    public function test_no_mismatched_quantity_readback(): void
    {
        [,, $b,$c,$r] = $this->fixture();
        $r['inboundItemCount'][0]['quantity'] = 6;
        $this->expectExceptionMessage('MP_RESTOCK_READBACK');
        C::cartonProof($b, $c, $r);
    }

    public function test_preserves_official_binary_exactly(): void
    {
        // Deliberately only envelope/magic fixture. Actual PDF decode is a separate gate.
        $s = "%PDF-1.4\n% synthetic envelope test only\n%%EOF\n";
        self::assertSame($s, C::officialPdf(['result' => 'OK', 'data' => ['cartonMarkBase64' => base64_encode($s)]]));
    }

    public function test_rejects_non_pdf_and_missing_response(): void
    {
        $this->expectExceptionMessage('MP_RESTOCK_OFFICIAL_PDF');
        C::officialPdf(['result' => 'OK', 'data' => ['cartonMarkBase64' => base64_encode('<html>error</html>')]]);
    }

    private function sampleFiles(array $ids): array
    {
        $out = [];
        foreach ($ids as $sku => $id) {
            $p = "%PDF-1.4\n% synthetic test fixture\n%%EOF\n";
            $btw = "Document: CompatibleVersion=9.4; ArchiveVersion=88411\nTEST FIXTURE";
            $out[$sku] = ['sku_id' => $id, 'barcode_value' => $sku, 'quantity' => $sku === 'TEST-A' ? 7 : 3, 'sample_sha256' => hash('sha256', 'test-only'),
                'sku_pdf' => $p, 'sku_pdf_sha256' => hash('sha256', $p), 'blue_pdf' => $p, 'blue_pdf_sha256' => hash('sha256', $p), 'btw' => $btw, 'btw_sha256' => hash('sha256', $btw)];
        }

        return $out;
    }

    public function test_preview_zip_only_contains_complete_artifacts_and_preserves_input_pdf(): void
    {
        [$s,$ids,,$created,$r] = $this->fixture();
        $s['warehouse'] = ['country_code' => 'US'];
        $s['document_date'] = '2026-12-12';
        $pdf = "%PDF-1.4\n% synthetic test envelope, not actual warehouse PDF\n%%EOF\n";
        $v = $this->createMock(MorePlusPdfVerifier::class);
        $v->expects($this->exactly(5))->method('verify');
        $p = new MorePlusRestockPreviewPackage(new RestockWorkbook, $v);
        $bytes = $p->build($s, $ids, '90001', $created, $r, ['result' => 'OK', 'data' => ['cartonMarkBase64' => base64_encode($pdf)]], $this->sampleFiles($ids));
        $tmp = tempnam(sys_get_temp_dir(), 'mp-test-');
        file_put_contents($tmp, $bytes);
        try {
            $z = new \ZipArchive;
            self::assertTrue($z->open($tmp));
            self::assertSame($pdf, $z->getFromName('箱唛.pdf'));
            self::assertNotFalse($z->getFromName('PI-PL.xlsx'));
            self::assertNotFalse($z->getFromName('TEST-ONLY.txt'));
            $m = json_decode($z->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('test-only', $m['scope']);
            foreach ($m['files'] as $name => $sha) {
                self::assertSame($sha, hash('sha256', $z->getFromName($name)));
            }
            self::assertSame(11, $z->numFiles);
            $z->close();
        } finally {
            @unlink($tmp);
        }
    }

    public function test_preview_refuses_incomplete_sku_artifacts(): void
    {
        [$s,$ids,,$created,$r] = $this->fixture();
        $samples = $this->sampleFiles($ids);
        unset($samples['TEST-B']);
        $v = $this->createMock(MorePlusPdfVerifier::class);
        $v->expects($this->never())->method('verify');
        $p = new MorePlusRestockPreviewPackage(new RestockWorkbook, $v);
        $this->expectExceptionMessage('MP_RESTOCK_SKU_LABEL_EVIDENCE');
        $p->build($s, $ids, '90001', $created, $r, ['result' => 'OK', 'data' => ['cartonMarkBase64' => base64_encode("%PDF-1.4\n%%EOF")]], $samples);
    }

    public function test_moreplus_sku_original_bytes_are_preferred_and_short_code_checked(): void
    {
        $pdf = "%PDF-1.4\n% synthetic original fixture\n%%EOF\n";
        $v = $this->createMock(MorePlusPdfVerifier::class);
        $v->expects($this->once())->method('verify')->with($pdf, ['kind' => 'moreplus_sku', 'barcode_value' => 'TEST-A', 'short_code' => 'TEST-SHORT-A']);
        $s = new MorePlusSkuLabels($v);
        $r = $s->selectPreview('TEST-A', 'TEST-SHORT-A', $pdf);
        self::assertSame($pdf, $r['pdf']);
        self::assertSame('original', $r['source']);
        self::assertTrue($r['test_only']);
    }

    public function test_moreplus_sku_compatibility_preview_never_claims_original(): void
    {
        $v = $this->createMock(MorePlusPdfVerifier::class);
        $v->expects($this->once())->method('verify')->with($this->callback(fn ($pdf) => str_contains($pdf, '/MediaBox [0 0 189 70]')), ['kind' => 'moreplus_sku', 'barcode_value' => 'TEST-A', 'short_code' => 'TEST-SHORT-A']);
        $s = new MorePlusSkuLabels($v);
        $r = $s->selectPreview('TEST-A', 'TEST-SHORT-A', null);
        self::assertSame('compatibility-preview', $r['source']);
        self::assertTrue($r['test_only']);
    }

    public function test_moreplus_sku_must_not_use_internal_id_or_short_code_as_barcode(): void
    {
        [$s,$ids,,$created,$r] = $this->fixture();
        $samples = $this->sampleFiles($ids);
        $samples['TEST-A']['barcode_value'] = '10001';
        $v = $this->createMock(MorePlusPdfVerifier::class);
        $v->expects($this->never())->method('verify');
        $p = new MorePlusRestockPreviewPackage(new RestockWorkbook, $v);
        $this->expectExceptionMessage('MP_RESTOCK_SKU_LABEL_EVIDENCE');
        $p->build($s, $ids, '90001', $created, $r, ['result' => 'OK', 'data' => ['cartonMarkBase64' => base64_encode("%PDF-1.4\n%%EOF")]], $samples);
    }

    private function existingFixture(): array
    {
        [$s,$ids,$b,,$r] = $this->fixture();
        $r['receiveCount'] = [['caseName' => 'TEST-CASE-1', 'totalCount' => 1], ['caseName' => 'TEST-CASE-2', 'totalCount' => 1]];

        return [$s, $ids, $b, $r];
    }

    public function test_existing_proof_uses_case_names_and_exact_carton_contents(): void
    {
        [,, $body,$r] = $this->existingFixture();
        $proof = MorePlusExistingInbound::readbackProof($body, $r);
        self::assertSame(['case_name' => 'TEST-CASE-1', 'sku_quantities' => ['TEST-A' => 5]], array_reverse($proof['boxes'][0], true));
        self::assertSame(['TEST-A' => 2, 'TEST-B' => 3], $proof['boxes'][1]['sku_quantities']);
        self::assertArrayNotHasKey('pack_id', $proof['boxes'][0]);
    }

    public function test_existing_proof_refuses_wrong_business_reference(): void
    {
        [,, $body,$r] = $this->existingFixture();
        $r['inboundBizUniqueNO'] = 'OTHER';
        $this->expectExceptionMessage('MP_RESTOCK_IDENTITY');
        MorePlusExistingInbound::readbackProof($body, $r);
    }

    public function test_existing_proof_refuses_duplicate_or_grouped_cases(): void
    {
        [,, $body,$r] = $this->existingFixture();
        $r['receiveCount'][1]['caseName'] = $r['receiveCount'][0]['caseName'];
        $this->expectExceptionMessage('MP_RESTOCK_CARTON_SEQUENCE');
        MorePlusExistingInbound::readbackProof($body, $r);
    }

    public function test_bound_package_preserves_original_without_fabricated_create_response(): void
    {
        [$s,$ids,$body,$r] = $this->existingFixture();
        $proof = MorePlusExistingInbound::readbackProof($body, $r);
        foreach ($proof['boxes'] as $i => &$box) {
            $box['pack_id'] = 'TEST-PACK-'.($i + 1);
        }unset($box);
        $s['warehouse'] = ['country_code' => 'US'];
        $s['document_date'] = '2026-12-12';
        $pdf = "%PDF-1.4\n% synthetic test fixture\n%%EOF\n";
        $v = $this->createMock(MorePlusPdfVerifier::class);
        $v->expects($this->exactly(5))->method('verify');
        $svc = new MorePlusRestockPreviewPackage(new RestockWorkbook, $v);
        $zipBytes = $svc->buildBound($s, $body, $proof, $pdf, $this->sampleFiles($ids));
        $tmp = tempnam(sys_get_temp_dir(), 'mp-test-');
        file_put_contents($tmp, $zipBytes);
        try {
            $z = new \ZipArchive;
            self::assertTrue($z->open($tmp));
            self::assertSame($pdf,$z->getFromName('箱唛.pdf'));
            self::assertSame('official-api-verified-binding',json_decode($z->getFromName('manifest.json'),true)['carton_source']);
            self::assertNotFalse($z->getFromName('TEST-ONLY.txt'));
            $z->close();
        } finally {
            @unlink($tmp);
        }
    }
}
