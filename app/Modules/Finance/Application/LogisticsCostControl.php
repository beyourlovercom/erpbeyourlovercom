<?php

namespace App\Modules\Finance\Application;

use InvalidArgumentException;

/**
 * Management projection only: never posts costs to the accounting ledger.
 * Each source supplies its own normalized fee and physical fulfillment identities.
 * All money inputs are integer CNY fen; null means missing evidence, not zero.
 */
final class LogisticsCostControl
{
    public const HEAD_USD = '1.50';
    public const FOUR_PX_BUDGET = 1500000;
    public const TARGET_PERCENT = 20;

    /**
     * @param list<array{id:string,type:string,kind:string,channel:string,amount_fen:?int}> $fees
     * @param list<array{id:string,type:string,units:?int}> $fulfillments Unique physical fulfillment lines, not invoice rows.
     * @param array{fees:bool,units:bool,sales:bool} $coverage
     */
    public function summarize(array $fees, array $fulfillments, ?int $salesFen, ?string $usdToCny, array $coverage): array
    {
        if ($usdToCny !== null && (!preg_match('/^\d+(?:\.\d{1,8})?$/D', $usdToCny) || bccomp($usdToCny, '0', 8) <= 0)) {
            throw new InvalidArgumentException('USD/CNY reference FX must be positive.');
        }
        foreach (['fees', 'units', 'sales'] as $key) {
            if (!isset($coverage[$key]) || !is_bool($coverage[$key])) {
                throw new InvalidArgumentException('Explicit coverage is required: '.$key);
            }
        }
        $groups = [
            'customer' => ['fee_fen' => 0, 'units' => 0, 'missing_fees' => 0, 'missing_units' => 0],
            'kol' => ['fee_fen' => 0, 'units' => 0, 'missing_fees' => 0, 'missing_units' => 0],
        ];
        $independent = ['sea' => 0, 'air' => 0, 'other' => 0];
        $fourPx = 0;
        $missingFourPx = 0;
        $unknownChannel = 0;
        $missingIndependent = 0;
        $unclassified = 0;
        $seen = [];
        foreach ($fees as $fee) {
            $id = $fee['id'];
            if (trim($id) === '' || isset($seen[$id])) {
                throw new InvalidArgumentException('Missing or duplicate fee identity.');
            }
            $seen[$id] = true;
            $kind = $fee['kind'];
            $type = $fee['type'];
            $amount = $fee['amount_fen'];
            if ($amount !== null && !is_int($amount)) {
                throw new InvalidArgumentException('Fee must be integer fen or null.');
            }
            if ($fee['channel'] === '4PX') {
                $fourPx += $amount ?? 0;
                $missingFourPx += (int) ($amount === null);
            } elseif (trim($fee['channel']) === '') {
                $unknownChannel++;
            }
            if ($kind === 'fulfillment' && isset($groups[$type])) {
                $groups[$type]['fee_fen'] += $amount ?? 0;
                $groups[$type]['missing_fees'] += (int) ($amount === null);
            } elseif ($type === 'other' && array_key_exists($kind, $independent)) {
                $independent[$kind] += $amount ?? 0;
                $missingIndependent += (int) ($amount === null);
            } else {
                $unclassified++;
                $independent['other'] += $amount ?? 0;
                $missingIndependent += (int) ($amount === null);
            }
        }
        $seen = [];
        foreach ($fulfillments as $line) {
            $id = $line['id'];
            if (trim($id) === '' || isset($seen[$id])) {
                throw new InvalidArgumentException('Missing or duplicate fulfillment identity.');
            }
            $seen[$id] = true;
            if (!isset($groups[$line['type']])) {
                throw new InvalidArgumentException('Fulfillment owner must be customer or kol.');
            }
            $units = $line['units'];
            if ($units !== null && (!is_int($units) || $units < 0)) {
                throw new InvalidArgumentException('Units must be a nonnegative integer or null.');
            }
            $groups[$line['type']]['units'] += $units ?? 0;
            $groups[$line['type']]['missing_units'] += (int) ($units === null);
        }
        foreach ($groups as &$group) {
            $group['allocation_fen'] = $usdToCny === null || !$coverage['units'] || $group['missing_units'] > 0
                ? null
                : (int) DecimalMoney::round(DecimalMoney::multiply((string) $group['units'], bcmul(bcmul(self::HEAD_USD, $usdToCny, 8), '100', 8)), 0);
            $group['total_fen'] = $group['allocation_fen'] === null || !$coverage['fees'] || $group['missing_fees'] > 0 || $unclassified > 0
                ? null : $group['fee_fen'] + $group['allocation_fen'];
        }
        unset($group);
        $customer = $groups['customer'];
        $ratio = $coverage['sales'] && $salesFen !== null && $salesFen > 0 && $customer['total_fen'] !== null
            ? DecimalMoney::round(bcdiv(bcmul((string) $customer['total_fen'], '100', 0), (string) $salesFen, 8)) : null;
        $budgetComplete = $coverage['fees'] && $missingFourPx === 0 && $unknownChannel === 0;

        return [
            ...$groups,
            'sales_fen' => $coverage['sales'] ? $salesFen : null,
            'ratio_percent' => $ratio,
            'target_met' => $ratio === null ? null : $customer['total_fen'] * 100 < $salesFen * self::TARGET_PERCENT,
            'fourpx_known_fen' => $fourPx,
            'fourpx_fen' => $budgetComplete ? $fourPx : null,
            'budget_met' => $budgetComplete ? $fourPx <= self::FOUR_PX_BUDGET : null,
            'independent_fen' => $independent,
            'missing_independent' => $missingIndependent,
            'unclassified_fees' => $unclassified,
            'coverage' => $coverage,
            'usd_to_cny' => $usdToCny,
        ];
    }

    /** Source B minus source A. Never add two source snapshots. */
    public function compare(array $erp, array $bill): array
    {
        $pairs = [
            'customer' => [$erp['customer']['total_fen'], $bill['customer']['total_fen']],
            'kol' => [$erp['kol']['total_fen'], $bill['kol']['total_fen']],
            'fourpx' => [$erp['fourpx_fen'], $bill['fourpx_fen']],
            'sales' => [$erp['sales_fen'], $bill['sales_fen']],
        ];
        return array_map(static fn (array $pair): ?int => in_array(null, $pair, true) ? null : $pair[1] - $pair[0], $pairs);
    }
}
