<?php

namespace App\Modules\Logistics\Application\ShipOut;

use RuntimeException;

/** Isolated candidate: exact final V2, one package per physical carton. No transport or writes. */
final class MorePlusRestockContract
{
    public static function payload(array $snapshot, string $warehouseId, array $approvedSkuIds): array
    {
        if (($snapshot['warehouse_id'] ?? null) !== 1 || ! preg_match('/^[0-9]{1,30}$/D', $warehouseId)) {
            throw new RuntimeException('MP_RESTOCK_WAREHOUSE');
        }
        $reference = $snapshot['reference'] ?? null;
        if (! is_string($reference) || ! preg_match('/^[A-Za-z0-9._-]{1,50}$/D', $reference)) {
            throw new RuntimeException('MP_RESTOCK_REFERENCE');
        }
        $carrier = match ($snapshot['transport_mode'] ?? null) {
            'sea' => 'Ocean','air' => 'Air',default => throw new RuntimeException('MP_RESTOCK_TRANSPORT')
        };
        $lines = [];
        $expected = [];
        $ids = [];
        foreach ($snapshot['lines'] ?? [] as $r) {
            $sku = $r['sku'] ?? null;
            $id = $r['product_id'] ?? null;
            $qty = $r['actual_qty'] ?? null;
            $provider = is_string($sku) ? ($approvedSkuIds[$sku] ?? null) : null;
            if (! is_int($id) || $id < 1 || isset($lines[$id]) || ! is_string($sku) || ! preg_match('/^[A-Za-z0-9._-]{1,50}$/D', $sku)
                || ($r['warehouse_sku'] ?? null) !== $sku || ($r['warehouse_sku_verified'] ?? false) !== true
                || ! is_string($provider) || ! preg_match('/^[0-9]{1,30}$/D', $provider) || isset($ids[$provider])
                || ! is_int($qty) || $qty < 1) {
                throw new RuntimeException('MP_RESTOCK_SKU');
            }
            $lines[$id] = ['omsSku' => $sku, 'skuId' => $provider];
            $ids[$provider] = true;
            $expected[$id] = $qty;
        }
        $packages = [];
        $actual = [];
        $seen = [];
        foreach ($snapshot['cartons'] ?? [] as $box) {
            $no = $box['carton_no'] ?? null;
            if (! is_int($no) || $no < 1 || isset($seen[$no]) || empty($box['lines'])) {
                throw new RuntimeException('MP_RESTOCK_CARTON');
            }
            $seen[$no] = true;
            foreach (['weight_kg', 'length_cm', 'width_cm', 'height_cm'] as $f) {
                $n = $box[$f] ?? null;
                if (! is_numeric($n) || ! is_finite((float) $n) || (float) $n <= 0) {
                    throw new RuntimeException('MP_RESTOCK_DIMENSIONS');
                }
            }
            $grams = (int) round(1000 * (float) $box['weight_kg']);
            if ($grams <= 0) {
                throw new RuntimeException('MP_RESTOCK_DIMENSIONS');
            }
            $items = [];
            $used = [];
            foreach ($box['lines'] as $r) {
                $id = $r['product_id'] ?? null;
                $q = $r['qty'] ?? null;
                if (! isset($lines[$id]) || isset($used[$id]) || ! is_int($q) || $q < 1) {
                    throw new RuntimeException('MP_RESTOCK_CARTON_LINE');
                }
                $used[$id] = true;
                $actual[$id] = ($actual[$id] ?? 0) + $q;
                $items[] = $lines[$id] + ['quantity' => $q];
            }
            $packages[$no] = ['packageCode' => 'BOX-'.$no, 'quantity' => 1, 'inboundingType' => 1, 'distanceUnit' => 'cm', 'massUnit' => 'kg',
                'length' => (float) $box['length_cm'], 'width' => (float) $box['width_cm'], 'height' => (float) $box['height_cm'],
                'weight1' => intdiv($grams, 1000), 'weight2' => $grams % 1000, 'items' => $items];
        }
        ksort($actual);
        ksort($expected);
        ksort($packages);
        if (! $packages || count($packages) > 1000 || $actual !== $expected) {
            throw new RuntimeException('MP_RESTOCK_TOTAL');
        }

        return ['sid' => 1, 'warehouseId' => $warehouseId, 'arrivalType' => 1, 'carrier' => $carrier, 'inboundBizUniqueNO' => $reference, 'packages' => array_values($packages)];
    }

    /** The create response must map every packageCode to one actual official cartonLabelNO. */
    public static function cartonProof(array $body, array $created, array $readback): array
    {
        $id = $created['inboundingId'] ?? null;
        $ref = $created['inboundOrderNO'] ?? null;
        if (($created['status'] ?? null) !== 1 || ($created['sid'] ?? null) !== $body['sid']
            || ($created['inboundBizUniqueNO'] ?? null) !== $body['inboundBizUniqueNO']
            || ! is_string($id) || ! preg_match('/^[0-9]{1,30}$/D', $id) || ! is_string($ref) || ! preg_match('/^[A-Za-z0-9-]{1,80}$/D', $ref)
            || ($readback['inboundingId'] ?? null) !== $id || ($readback['inboundOrderNO'] ?? null) !== $ref
            || ($readback['warehouseId'] ?? null) !== $body['warehouseId'] || ($readback['inboundBizUniqueNO'] ?? null) !== $body['inboundBizUniqueNO']
            || ! in_array((string) ($readback['status'] ?? ''), ['2', '4', '6'], true)) {
            throw new RuntimeException('MP_RESTOCK_IDENTITY');
        }
        $short = $readback['inboundingShortBizNO'] ?? null;
        if (! is_string($short) || ! preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $short)) {
            throw new RuntimeException('MP_RESTOCK_IDENTITY');
        }
        $expected = array_column($body['packages'], null, 'packageCode');
        $marks = [];
        $used = [];
        $totals = [];
        $actual = [];
        $shortCodes = [];
        foreach ($expected as $p) {
            foreach ($p['items'] as $r) {
                $k = $r['omsSku'].'|'.$r['skuId'];
                $totals[$k] = ($totals[$k] ?? 0) + $r['quantity'];
            }
        }
        foreach ($readback['inboundItemCount'] ?? [] as $r) {
            $k = ($r['omsSku'] ?? '').'|'.($r['skuId'] ?? '');
            $q = $r['quantity'] ?? null;
            if (! isset($totals[$k]) || ! is_int($q) || $q < 1) {
                throw new RuntimeException('MP_RESTOCK_READBACK');
            }
            $actual[$k] = ($actual[$k] ?? 0) + $q;
            $sku = $r['omsSku'];
            $code = $r['shortCode'] ?? null;
            if (! is_string($code) || ! preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $code) || (isset($shortCodes[$sku]) && $shortCodes[$sku] !== $code)) {
                throw new RuntimeException('MP_RESTOCK_READBACK');
            }
            $shortCodes[$sku] = $code;
        }
        ksort($totals);
        ksort($actual);
        if ($actual !== $totals || ($created['caseCount'] ?? null) !== count($expected) || ($created['skuCount'] ?? null) !== array_sum($totals)) {
            throw new RuntimeException('MP_RESTOCK_READBACK');
        }
        $boxCount = 0;
        foreach ($readback['receiveCount'] ?? [] as $r) {
            $q = $r['totalCount'] ?? null;
            if (! is_int($q) || $q < 1) {
                throw new RuntimeException('MP_RESTOCK_READBACK');
            }
            $boxCount += $q;
        }
        if ($boxCount !== count($expected)) {
            throw new RuntimeException('MP_RESTOCK_READBACK');
        }
        foreach ($created['packageDetail'] ?? [] as $p) {
            $key = $p['packageCode'] ?? null;
            $mark = $p['cartonMark'][0]['cartonLabelNO'] ?? null;
            if (! isset($expected[$key]) || isset($marks[$key]) || ($p['quantity'] ?? null) !== 1 || count($p['cartonMark'] ?? []) !== 1
                || ! is_string($mark) || ! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $mark) || isset($used[$mark])) {
                throw new RuntimeException('MP_RESTOCK_CARTON_MARK');
            }
            $marks[$key] = $mark;
            $used[$mark] = true;
        }
        if (count($marks) !== count($expected)) {
            throw new RuntimeException('MP_RESTOCK_CARTON_MARK');
        }

        return ['warehouse_id' => $body['warehouseId'], 'reference' => $body['inboundBizUniqueNO'], 'inbound_id' => $id, 'inbound_no' => $ref, 'inbound_short' => $short, 'carton_marks' => $marks, 'sku_totals' => $totals, 'sku_short_codes' => $shortCodes];
    }

    /** Official binary is preserved, never recreated. PDF identity still requires an independent decoder. */
    public static function officialPdf(array $response): string
    {
        $b64 = $response['data']['cartonMarkBase64'] ?? null;
        if (($response['result'] ?? null) !== 'OK' || ! is_string($b64) || strlen($b64) > 16 * 1024 * 1024) {
            throw new RuntimeException('MP_RESTOCK_OFFICIAL_PDF');
        }
        $bytes = base64_decode($b64, true);
        if (! is_string($bytes) || ! str_starts_with($bytes, '%PDF-') || ! str_contains(substr($bytes, -2048), '%%EOF')) {
            throw new RuntimeException('MP_RESTOCK_OFFICIAL_PDF');
        }

        return $bytes;
    }
}
