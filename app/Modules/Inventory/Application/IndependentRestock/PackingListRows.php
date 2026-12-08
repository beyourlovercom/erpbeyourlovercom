<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

/** Shared, immutable-snapshot packing-list rows. One row per physical carton. */
final class PackingListRows
{
    public static function from(array $payload): array
    {
        $lines = array_column($payload['lines'] ?? [], null, 'product_id');
        $rows = [];
        $allocated = [];
        foreach ($payload['cartons'] ?? [] as $box) {
            $entries = $box['lines'] ?? [];
            $mixed = count($entries) > 1;
            $skus = $names = [];
            $qty = 0;
            foreach ($entries as $entry) {
                $id = (int) $entry['product_id'];
                $line = $lines[$id] ?? [];
                $n = (int) $entry['qty'];
                $qty += $n;
                $allocated[$id] = ($allocated[$id] ?? 0) + $n;
                $sku = $line['warehouse_sku'] ?? $line['sku'] ?? '';
                $skus[] = $sku.($mixed ? ' × '.$n : '');
                $names[] = ($line['description'] ?? $line['name'] ?? '').($mixed ? ' × '.$n : '');
            }
            $dims = array_map(fn ($k) => self::positive($box[$k] ?? null), ['length_cm','width_cm','height_cm']);
            $rows[] = [
                'id' => 'box-'.$box['carton_no'], 'carton_no' => (int)$box['carton_no'],
                'sku' => implode('；', $skus), 'description' => implode('；', $names), 'boxes' => 1,
                'per_carton' => $qty, 'qty' => $qty, 'weight_kg' => self::positive($box['weight_kg'] ?? null),
                'length_cm' => $dims[0], 'width_cm' => $dims[1], 'height_cm' => $dims[2],
                'cbm' => in_array(null, $dims, true) ? null : array_product($dims)/1000000,
            ];
        }
        foreach ($lines as $id => $line) {
            $remaining = (int)($line['actual_qty'] ?? 0) - ($allocated[$id] ?? 0);
            if ($remaining <= 0) continue;
            $rows[] = ['id'=>'unassigned-'.$id,'carton_no'=>null,'sku'=>$line['warehouse_sku']??$line['sku']??null,
                'description'=>$line['description']??$line['name']??null,'boxes'=>null,'per_carton'=>null,'qty'=>$remaining,
                'weight_kg'=>null,'length_cm'=>null,'width_cm'=>null,'height_cm'=>null,'cbm'=>null];
        }
        return $rows;
    }

    private static function positive(mixed $v): ?float
    {
        return is_numeric($v) && (float)$v>0 ? (float)$v : null;
    }
}
