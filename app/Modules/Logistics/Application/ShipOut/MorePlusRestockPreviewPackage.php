<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Inventory\Application\IndependentRestock\RestockWorkbook;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

/** M4 isolated assembly candidate. No route, queue, production download or provider write.
 * Requires confirmed barcode values from warehouse samples; never infer these from skuId.
 * Original 4x6 cartons and 189x70pt SKU labels are verified separately from 50x30mm factory blue labels.
 */
final class MorePlusRestockPreviewPackage
{
    public function __construct(private RestockWorkbook $workbook, private MorePlusPdfVerifier $verifier) {}

    public function build(array $snapshot, array $skuIds, string $warehouseId, array $created, array $readback, array $cartonResponse, array $samples): string
    {
        $body = MorePlusRestockContract::payload($snapshot, $warehouseId, $skuIds);
        $proof = MorePlusRestockContract::cartonProof($body, $created, $readback);
        $carton = MorePlusRestockContract::officialPdf($cartonResponse);

        return $this->assemble($snapshot, $body, $proof, $carton, $skuIds, $samples);
    }

    /** Persisted proof from a verified existing provider record, no synthetic create response. */
    public function buildBound(array $snapshot, array $body, array $proof, string $carton, array $samples): string
    {
        $ids = [];
        $marks = [];
        foreach ($body['packages'] as $i => $p) {
            foreach ($p['items'] as $line) {
                $ids[$line['omsSku']] = $line['skuId'];
            }
            $box = $proof['boxes'][$i] ?? null;
            if (! $box || ! is_string($box['pack_id'] ?? null)) {
                throw new RuntimeException('MP_RESTOCK_CARTON_MARK');
            }
            $marks[$p['packageCode']] = $box['pack_id'];
        }
        if (count($marks) !== count($proof['boxes']) || count(array_unique($marks)) !== count($marks)) {
            throw new RuntimeException('MP_RESTOCK_CARTON_MARK');
        }
        $proof['carton_marks'] = $marks;
        $proof['carton_source'] = 'official-api-verified-binding';

        return $this->assemble($snapshot, $body, $proof, $carton, $ids, $samples);
    }

    private function assemble(array $snapshot, array $body, array $proof, string $carton, array $skuIds, array $samples): string
    {
        $warehouseId = $body['warehouseId'];
        $expected = [];
        $boxes = [];
        foreach ($body['packages'] as $p) {
            $rows = [];
            foreach ($p['items'] as $r) {
                $sku = $r['omsSku'];
                $expected[$sku] = ($expected[$sku] ?? 0) + $r['quantity'];
                // A carton label may only contain its actual pack ID or verified item barcodes.
                $code = $samples[$sku]['barcode_value'] ?? null;
                if ($code !== $sku) {
                    throw new RuntimeException('MP_RESTOCK_SKU_LABEL_EVIDENCE');
                }
                $rows[$sku] = $r['quantity'];
            }
            $boxes[] = ['pack_id' => $proof['carton_marks'][$p['packageCode']], 'sku_quantities' => $rows];
        }
        $keys = array_keys($samples);
        $want = array_keys($expected);
        sort($keys, SORT_STRING);
        sort($want, SORT_STRING);
        if ($keys !== $want) {
            throw new RuntimeException('MP_RESTOCK_INCOMPLETE_PACKAGE');
        }
        $this->verifier->verify($carton, ['kind' => 'moreplus_carton', 'inbound_no' => $proof['inbound_no'], 'inbound_short' => $proof['inbound_short'], 'boxes' => $boxes]);
        $files = ['箱唛.pdf' => $carton];
        $labels = [];
        $used = [];
        $csv = "\xEF\xBB\xBFERP SKU,Warehouse barcode,Print quantity\r\n";
        foreach ($expected as $sku => $qty) {
            $s = $samples[$sku];
            $code = $s['barcode_value'];
            if (isset($used[$code]) || ($s['sku_id'] ?? null) !== $skuIds[$sku] || ($s['quantity'] ?? null) !== $qty ||
                ! is_string($s['sample_sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $s['sample_sha256'])) {
                throw new RuntimeException('MP_RESTOCK_SKU_LABEL_EVIDENCE');
            }
            $used[$code] = true;
            foreach (['sku_pdf', 'blue_pdf', 'btw'] as $key) {
                $bytes = $s[$key] ?? null;
                $hash = $s[$key.'_sha256'] ?? null;
                if (! is_string($bytes) || $bytes === '' || strlen($bytes) > 10 * 1024 * 1024 || ! is_string($hash) || ! hash_equals($hash, hash('sha256', $bytes))) {
                    throw new RuntimeException('MP_RESTOCK_INCOMPLETE_PACKAGE');
                }
                if ($key === 'btw') {
                    if (! str_contains(substr($bytes, 0, 512), 'Document: CompatibleVersion=9.4; ArchiveVersion=88411')) {
                        throw new RuntimeException('MP_RESTOCK_BTW_COMPATIBILITY');
                    }
                } else {
                    $this->verifier->verify($bytes, ['kind' => $key === 'sku_pdf' ? 'moreplus_sku' : 'moreplus_blue', 'barcode_value' => $code, 'short_code' => $proof['sku_short_codes'][$sku]]);
                }
                $name = match ($key) {
                    'sku_pdf' => 'SKU标签/'.$sku.'.pdf','blue_pdf' => '蓝标/'.$sku.'.pdf','btw' => '蓝标/'.$sku.'.btw'
                };
                $files[$name] = $bytes;
            }
            $labels[] = ['erp_sku' => $sku, 'sku_id' => $s['sku_id'], 'barcode_value' => $code, 'qty' => $qty, 'sample_sha256' => $s['sample_sha256']];
            $csvSku = preg_match('/^[=+\-@]/', $sku) ? "'".$sku : $sku;
            $csvCode = preg_match('/^[=+\-@]/', $code) ? "'".$code : $code;
            $csv .= '"'.$csvSku.'","'.$csvCode.'",'.$qty."\r\n";
        }
        $tmp = tempnam(sys_get_temp_dir(), 'mp-workbook-');
        if ($tmp === false) {
            throw new RuntimeException('MP_RESTOCK_TEMP');
        }
        $book = $this->workbook->build($snapshot, 2);
        try {
            (new Xlsx($book))->save($tmp);
            $xlsx = file_get_contents($tmp);
        } finally {
            $book->disconnectWorksheets();
            @unlink($tmp);
        }
        if (! is_string($xlsx) || ! str_starts_with($xlsx, 'PK')) {
            throw new RuntimeException('MP_RESTOCK_WORKBOOK');
        }
        $files['PI-PL.xlsx'] = $xlsx;
        $files['打印数量.csv'] = $csv;
        $files['TEST-ONLY.txt'] = "TEST ONLY - NOT FOR SHIPMENT\nIsolated assembly candidate. No physical or production approval.\n";
        $manifest = ['scope' => 'test-only', 'reference' => $proof['reference'], 'inbound_no' => $proof['inbound_no'], 'warehouse_id' => $warehouseId, 'carton_marks' => $proof['carton_marks'],
            'carton_source' => $proof['carton_source'] ?? 'official-response-input-unverified-provenance', 'labels' => $labels, 'files' => array_map(fn ($v) => hash('sha256', $v), $files)];
        $files['manifest.json'] = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $tmp = tempnam(sys_get_temp_dir(), 'mp-preview-');
        if ($tmp === false) {
            throw new RuntimeException('MP_RESTOCK_TEMP');
        }
        try {
            $z = new ZipArchive;
            if ($z->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('MP_RESTOCK_ZIP');
            }
            $total = 0;
            try {
                foreach ($files as $name => $bytes) {
                    if (($total += strlen($bytes)) > 100 * 1024 * 1024 || ! $z->addFromString($name, $bytes)) {
                        throw new RuntimeException('MP_RESTOCK_ZIP');
                    }
                }
            } finally {
                $closed = $z->close();
            }
            if (! $closed || ! is_string($out = file_get_contents($tmp))) {
                throw new RuntimeException('MP_RESTOCK_ZIP');
            }

            return $out;
        } finally {
            @unlink($tmp);
        }
    }
}
