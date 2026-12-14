<?php

namespace App\Modules\Logistics\Application\Xlwms;

use RuntimeException;

/** Page order and independently returned shippingMark, never infer carton ID from boxNo. */
final class DeRestockBoxProof
{
    public static function build(array $detail, array $rows, string $inboundNo, ?array $body = null): array
    {
        $totals = DeRestockContract::totals($detail, $inboundNo);
        if ($body !== null) {
            DeRestockContract::requireBinding($body, $detail, $inboundNo);
        }
        if (! $rows || count($rows) > 2000 || ($body !== null && count($rows) !== count($body['boxTypeList']))) {
            throw new RuntimeException('DE_RESTOCK_BOX_COUNT');
        }
        $boxes = [];
        $actual = [];
        $marks = [];
        $names = [];
        foreach ($rows as $i => $row) {
            $mark = $row['shippingMark'] ?? null;
            $items = $row['productList'] ?? null;
            if (! is_string($mark) || ! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $mark) || isset($marks[$mark]) || ! is_array($items) || ! array_is_list($items) || ! $items || count($items) !== ($row['skuKind'] ?? null)) {
                throw new RuntimeException('DE_RESTOCK_BOX_IDENTITY');
            }
            $marks[$mark] = true;
            $contents = [];
            $printed = [];
            foreach ($items as $item) {
                $sku = $item['sku'] ?? null;
                $q = $item['quantity'] ?? null;
                $name = $item['productName'] ?? null;
                if (! is_string($sku) || ! isset($totals['sku_totals'][$sku]) || ($item['barcode'] ?? null) !== $sku || isset($contents[$sku]) || ! is_int($q) || $q < 1 || ! is_string($name) || trim($name) === '' || (isset($names[$sku]) && $names[$sku] !== $name)) {
                    throw new RuntimeException('DE_RESTOCK_BOX_SKU');
                }
                $names[$sku] = $name;
                $contents[$sku] = $q;
                $actual[$sku] = ($actual[$sku] ?? 0) + $q;
                $printed[] = ['sku' => $sku, 'quantity' => $q];
            }
            if (array_sum($contents) !== ($row['quantity'] ?? null)) {
                throw new RuntimeException('DE_RESTOCK_BOX_QUANTITY');
            }
            if ($body !== null) {
                $want = [];
                foreach ($body['boxTypeList'][$i]['productList'] as $x) {
                    $want[$x['sku']] = $x['quantity'];
                }
                ksort($want, SORT_STRING);
                ksort($contents, SORT_STRING);
                if ($contents !== $want) {
                    throw new RuntimeException('DE_RESTOCK_BOX_CONTENTS');
                }
            }
            $boxes[] = ['pack_id' => $mark, 'rows' => $printed];
        }
        ksort($actual, SORT_STRING);
        ksort($names, SORT_STRING);
        if ($actual !== $totals['sku_totals']) {
            throw new RuntimeException('DE_RESTOCK_BOX_TOTAL');
        }

        return ['carton' => ['kind' => 'de_carton', 'inbound_no' => $inboundNo, 'boxes' => $boxes, 'sku_quantities' => $actual],
            'sku' => ['kind' => 'de_sku', 'sku_quantities' => $actual, 'product_names' => $names],
            'binding_eligible' => $body !== null];
    }
}
