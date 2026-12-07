<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use InvalidArgumentException;

/** Pure packing calculations; these document quantities never mutate inventory. */
final class Packing
{
    public static function actual(int $requested, ?int $pack, string $rounding): int
    {
        if ($requested < 0 || ($pack !== null && $pack < 1) || ! in_array($rounding, ['up', 'down', 'exact'], true)) {
            throw new InvalidArgumentException('无效的数量、装箱数或取整方式');
        }
        if ($pack === null || $rounding === 'exact') return $requested;
        $whole = intdiv($requested, $pack);
        if ($rounding === 'up' && $requested % $pack !== 0) $whole++;
        if ($whole > intdiv(PHP_INT_MAX, $pack)) throw new InvalidArgumentException('数量过大');
        return $whole * $pack;
    }

    /** Generate one physical carton per entry; exact quantities retain their partial carton. */
    public static function generate(array $lines): array
    {
        $cartons = [];
        foreach ($lines as $line) {
            $pack = $line['units_per_carton'] ?? null;
            $remaining = $line['actual_qty'];
            if ($pack === null) continue;
            if (! is_int($pack) || $pack < 1 || ! is_int($remaining) || $remaining < 0) throw new InvalidArgumentException('无效的装箱数量');
            while ($remaining > 0) {
                $qty = min($pack, $remaining);
                $cartons[] = ['carton_no' => count($cartons) + 1, 'lines' => [['product_id' => $line['product_id'], 'qty' => $qty]], 'weight_kg' => null, 'length_cm' => null, 'width_cm' => null, 'height_cm' => null];
                $remaining -= $qty;
            }
        }
        return $cartons;
    }

    /** Check only products that have explicit carton entries. */
    public static function mismatches(array $lines, array $cartons): array
    {
        $expected = [];
        foreach ($lines as $line) $expected[$line['product_id']] = $line['actual_qty'];
        $totals = [];
        foreach ($cartons as $carton) {
            foreach ($carton['lines'] as $item) {
                $id = $item['product_id'];
                if (! array_key_exists($id, $expected) || ! is_int($item['qty']) || $item['qty'] <= 0) throw new InvalidArgumentException('箱内商品或数量无效');
                $totals[$id] = ($totals[$id] ?? 0) + $item['qty'];
            }
        }
        return array_filter($totals, fn ($total, $id) => $total !== $expected[$id], ARRAY_FILTER_USE_BOTH);
    }
}
