<?php

namespace App\Modules\Logistics\Application\Xlwms;

use App\Modules\Inventory\Application\IndependentRestock\RestockWorkbook;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

final class DeRestockPreviewPackage
{
    public function __construct(private RestockWorkbook $workbook, private DeRestockPdfVerifier $verifier) {}

    public function build(array $snapshot, array $proof, string $carton, string $skuPdf, array $blue): string
    {
        if (($proof['binding_eligible'] ?? false) !== true) {
            throw new RuntimeException('DE_RESTOCK_NOT_BOUND');
        }
        $want = $proof['sku']['sku_quantities'];
        $actual = [];
        foreach ($snapshot['lines'] as &$l) {
            $s = $l['sku'];
            if (isset($actual[$s]) || ($want[$s] ?? null) !== $l['actual_qty']) {
                throw new RuntimeException('DE_RESTOCK_SNAPSHOT');
            }
            $actual[$s] = $l['actual_qty'];
            $l['warehouse_sku'] = $s;
            $l['warehouse_sku_verified'] = true;
        }unset($l);
        $keys = array_keys($blue);
        $expected = array_keys($want);
        sort($keys, SORT_STRING);
        sort($expected, SORT_STRING);
        ksort($actual, SORT_STRING);
        ksort($want, SORT_STRING);
        if ($keys !== $expected || $actual !== $want) {
            throw new RuntimeException('DE_RESTOCK_INCOMPLETE_PACKAGE');
        }
        $this->verifier->verify($carton, $proof['carton']);
        $this->verifier->verify($skuPdf, $proof['sku']);
        $files = ['箱唛.pdf' => $carton, 'SKU标签-已按数量展开.pdf' => $skuPdf];
        $csv = "\xEF\xBB\xBFSKU,Warehouse PDF copies (already expanded),Factory blue print quantity\r\n";
        foreach ($want as $s => $q) {
            if (! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $s) || in_array($s, ['.', '..'], true)) {
                throw new RuntimeException('DE_RESTOCK_SKU');
            }
            $a = $blue[$s];
            if (($a['quantity'] ?? null) !== $q) {
                throw new RuntimeException('DE_RESTOCK_BLUE_MISMATCH');
            }
            foreach (['pdf', 'btw'] as $k) {
                $b = $a[$k] ?? null;
                $hash = $a[$k.'_sha256'] ?? null;
                if (! is_string($b) || $b === '' || strlen($b) > 10 * 1024 * 1024 || ! is_string($hash) || ! hash_equals($hash, hash('sha256', $b))) {
                    throw new RuntimeException('DE_RESTOCK_INCOMPLETE_PACKAGE');
                }
                if ($k === 'pdf') {
                    $this->verifier->verify($b, ['kind' => 'de_blue', 'sku_quantities' => [$s => 1]]);
                } elseif (! str_contains(substr($b, 0, 512), 'Document: CompatibleVersion=9.4; ArchiveVersion=88411')) {
                    throw new RuntimeException('DE_RESTOCK_BTW_COMPATIBILITY');
                }
                $files['蓝标/'.$s.'.'.$k] = $b;
            }
            $csvSku = preg_match('/^[=+\-@]/', $s) ? "'".$s : $s;
            $csv .= '"'.$csvSku.'",'.$q.','.$q."\r\n";
        }
        $tmp = tempnam(sys_get_temp_dir(), 'de-xl-');
        if (! $tmp) {
            throw new RuntimeException('DE_RESTOCK_TEMP');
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
            throw new RuntimeException('DE_RESTOCK_WORKBOOK');
        }
        $files['PI-PL.xlsx'] = $xlsx;
        $files['打印数量.csv'] = $csv;
        $files['TEST-ONLY.txt'] = "TEST ONLY - NOT FOR SHIPMENT\nWarehouse SKU PDF already contains all copies; print once.\n";
        $files['manifest.json'] = json_encode(['scope' => 'test-only', 'reference' => $snapshot['reference'], 'inbound_no' => $proof['carton']['inbound_no'], 'warehouse' => 'Hannover', 'sku_pdf_already_expanded' => true, 'sku_quantities' => $want, 'files' => array_map(fn ($v) => hash('sha256', $v), $files)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $tmp = tempnam(sys_get_temp_dir(), 'de-zip-');
        if (! $tmp) {
            throw new RuntimeException('DE_RESTOCK_TEMP');
        }
        try {
            $z = new ZipArchive;
            if ($z->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('DE_RESTOCK_ZIP');
            }
            $size = 0;
            try {
                foreach ($files as $name => $bytes) {
                    if (($size += strlen($bytes)) > 100 * 1024 * 1024 || ! $z->addFromString($name, $bytes)) {
                        throw new RuntimeException('DE_RESTOCK_ZIP');
                    }
                }
            } finally {
                $closed = $z->close();
            }
            if (! $closed || ! is_string($out = file_get_contents($tmp))) {
                throw new RuntimeException('DE_RESTOCK_ZIP');
            }

            return $out;
        } finally {
            @unlink($tmp);
        }
    }
}
