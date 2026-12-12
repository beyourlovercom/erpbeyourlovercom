<?php

namespace App\Modules\Logistics\Application\Xlwms;

use RuntimeException;

/** Isolated DE/Hannover contract; no warehouse writes or SKU alias inference. */
final class DeRestockContract
{
    /** Exact final V2 is supplied by the future scoped workflow. Preview only (isSubmit=0). */
    public static function payload(array $snapshot, int $deWarehouseId, array $approvedSkus): array
    {
        $ref = $snapshot['reference'] ?? null;
        if ($deWarehouseId < 1 || ($snapshot['warehouse_id'] ?? null) !== $deWarehouseId || ! is_string($ref) || ! preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $ref)) {
            throw new RuntimeException('DE_RESTOCK_IDENTITY');
        }
        $lines = [];
        $expected = [];
        $seen = [];
        foreach ($snapshot['lines'] ?? [] as $r) {
            $sku = $r['sku'] ?? null;
            $id = $r['product_id'] ?? null;
            $qty = $r['actual_qty'] ?? null;
            if (! is_int($id) || $id < 1 || isset($lines[$id]) || ! is_string($sku) || ! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $sku)
                || isset($seen[strtoupper($sku)]) || ! in_array($sku, $approvedSkus, true) || ($r['warehouse_sku'] ?? null) !== $sku || ($r['warehouse_sku_verified'] ?? false) !== true
                || ! is_int($qty) || $qty < 1) {
                throw new RuntimeException('DE_RESTOCK_SKU');
            }
            $lines[$id] = $sku;
            $expected[$id] = $qty;
            $seen[strtoupper($sku)] = true;
        }
        $boxes = [];
        $actual = [];
        foreach ($snapshot['cartons'] ?? [] as $box) {
            $n = $box['carton_no'] ?? null;
            if (! is_int($n) || $n < 1 || isset($boxes[$n]) || empty($box['lines'])) {
                throw new RuntimeException('DE_RESTOCK_CARTON');
            }
            $entry = ['ctns' => 1];
            foreach (['length' => 'length_cm', 'width' => 'width_cm', 'height' => 'height_cm', 'weight' => 'weight_kg'] as $k => $f) {
                $v = $box[$f] ?? null;
                if (! is_numeric($v) || ! is_finite((float) $v) || (float) $v < 0.001 || abs((float) $v - round((float) $v, 3)) > 1e-8) {
                    throw new RuntimeException('DE_RESTOCK_DIMENSIONS');
                }
                $entry[$k] = round((float) $v, 3);
            }
            $items = [];
            $used = [];
            foreach ($box['lines'] as $r) {
                $id = $r['product_id'] ?? null;
                $q = $r['qty'] ?? null;
                if (! is_int($id) || ! isset($lines[$id]) || isset($used[$id]) || ! is_int($q) || $q < 1) {
                    throw new RuntimeException('DE_RESTOCK_CARTON_LINE');
                }
                $used[$id] = true;
                $actual[$id] = ($actual[$id] ?? 0) + $q;
                $items[] = ['sku' => $lines[$id], 'quantity' => $q];
            }
            $entry['productList'] = $items;
            $boxes[$n] = $entry;
        }
        ksort($actual);
        ksort($expected);
        ksort($boxes);
        if (! $boxes || count($boxes) > 2000 || array_keys($boxes) !== range(1, count($boxes)) || $actual !== $expected) {
            throw new RuntimeException('DE_RESTOCK_TOTAL');
        }

        // One-piece dispatch inventory (inboundType=1), by carton (forecastType=1).
        // Arrival mode boxes matches actual packing evidence; other modes are not inferred.
        return ['whCode' => 'Hannover', 'inboundType' => 1, 'forecastType' => 1, 'thirdOrderNo' => $ref, 'referOrderNo' => $ref,
            'arrivalMode' => 2, 'isSubmit' => 0, 'boxMarkIncrementType' => 1, 'boxTypeList' => array_values($boxes)];
    }

    /** Historical evidence can check quantities but may never establish a new business binding. */
    public static function totals(array $detail, string $inboundNo): array
    {
        if (($detail['whCode'] ?? null) !== 'Hannover' || ($detail['inboundOrderNo'] ?? null) !== $inboundNo
            || ($detail['inboundType'] ?? null) !== 1 || ($detail['forecastType'] ?? null) !== 1) {
            throw new RuntimeException('DE_RESTOCK_IDENTITY');
        }
        $out = [];
        $received = 0;
        foreach ($detail['inboundSkuVOList'] ?? [] as $row) {
            $sku = $row['sku'] ?? null;
            $q = $row['quantity'] ?? null;
            $r = $row['receivedQuantity'] ?? null;
            if (! is_string($sku) || ! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $sku) || isset($out[$sku]) || ! is_int($q) || $q < 1 || ! is_int($r) || $r < 0 || $r > $q) {
                throw new RuntimeException('DE_RESTOCK_READBACK');
            }
            $out[$sku] = $q;
            $received += $r;
        }
        if (! $out) {
            throw new RuntimeException('DE_RESTOCK_READBACK');
        }
        ksort($out, SORT_STRING);

        return ['sku_totals' => $out, 'received_units' => $received, 'reference' => $detail['referOrderNo'] ?? null, 'box_details_present' => ! empty($detail['inboundBoxTypeVOList'])];
    }

    public static function requireBinding(array $body, array $detail, string $inboundNo): array
    {
        $r = self::totals($detail, $inboundNo);
        if (! is_string($r['reference']) || $r['reference'] === '' || $r['reference'] !== $body['referOrderNo'] || ($detail['thirdOrderNo'] ?? null) !== $body['thirdOrderNo']) {
            throw new RuntimeException('DE_RESTOCK_REFERENCE_MISMATCH');
        }
        $want = [];
        foreach ($body['boxTypeList'] as $b) {
            foreach ($b['productList'] as $i) {
                $want[$i['sku']] = ($want[$i['sku']] ?? 0) + $i['quantity'] * $b['ctns'];
            }
        }
        ksort($want, SORT_STRING);
        if ($want !== $r['sku_totals']) {
            throw new RuntimeException('DE_RESTOCK_READBACK');
        }

        // Aggregate proof only: never label the order verified without carton detail and original PDF.
        return $r + ['carton_verified' => false];
    }

    public static function boxPageRequest(string $inboundNo, int $page = 1): array
    {
        self::inboundNo($inboundNo);
        if ($page < 1 || $page > 2000) {
            throw new RuntimeException('DE_RESTOCK_PAGE');
        }

        return ['inboundOrderNo' => $inboundNo, 'inboundType' => 1, 'page' => $page, 'pageSize' => 100];
    }

    public static function cartonRequest(string $inboundNo, int $count): array
    {
        self::inboundNo($inboundNo);
        if ($count < 1 || $count > 2000) {
            throw new RuntimeException('DE_RESTOCK_CARTON');
        }

        return ['inboundOrderNo' => $inboundNo, 'boxNoMin' => 1, 'boxNoMax' => $count, 'sizeType' => 2, 'needProductName' => 0, 'needCustomizeBarcode' => 1, 'needExtraInfo' => 1, 'listHeightRow' => 1];
    }

    public static function skuRequest(string $inboundNo, int $total): array
    {
        self::inboundNo($inboundNo);
        if ($total < 1 || $total > 8000) {
            throw new RuntimeException('DE_RESTOCK_SKU_LABEL_COUNT');
        }

        return ['inboundOrderNo' => $inboundNo, 'sizeType' => 2, 'codeType' => 1, 'nameType' => 1, 'codeGenerateType' => 0, 'isNew' => false, 'needCustomerCode' => 0, 'needMadeInChina' => 0];
    }

    public static function originalPdf(array $response): string
    {
        $v = $response['data'] ?? null;
        if ((int) ($response['code'] ?? 0) !== 200 || ! is_string($v) || strlen($v) > 32 * 1024 * 1024) {
            throw new RuntimeException('DE_RESTOCK_OFFICIAL_PDF');
        }
        $bytes = base64_decode($v, true);
        if (! is_string($bytes) || ! str_starts_with($bytes, '%PDF-') || ! str_contains(substr($bytes, -2048), '%%EOF')) {
            throw new RuntimeException('DE_RESTOCK_OFFICIAL_PDF');
        }

        return $bytes;
    }

    private static function inboundNo(string $inboundNo): void
    {
        if (! preg_match('/^[A-Za-z0-9-]{1,80}$/D',$inboundNo)) {
            throw new RuntimeException('DE_RESTOCK_IDENTITY');
        }
    }
}
