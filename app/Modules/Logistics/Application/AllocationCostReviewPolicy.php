<?php

namespace App\Modules\Logistics\Application;

/**
 * Pure classification of an exact submitted allocation cost snapshot.
 * This does not authorize dispatch, write settings, or change order state.
 */
final class AllocationCostReviewPolicy
{
    public const DEFAULT_THRESHOLD_USD = 20.0;

    public function assess(bool $enabled, float $thresholdUsd, array $snapshot, ?float $usdToCny): array
    {
        if (! is_finite($thresholdUsd) || $thresholdUsd < 0) {
            throw new \InvalidArgumentException('Invalid allocation cost review threshold.');
        }

        if (! $enabled) {
            return ['requires_review' => false, 'reasons' => [], 'estimated_total_usd' => null, 'threshold_usd' => $thresholdUsd];
        }

        $groups = $snapshot['groups'] ?? [];
        $warehouses = [];
        $complete = ($snapshot['schema'] ?? null) === 'allocation_cost_confirmation_v1'
            && is_array($groups) && count($groups) > 0
            && ($snapshot['unknown_group_count'] ?? null) === 0
            && ($snapshot['partial_group_count'] ?? null) === 0
            && ($snapshot['known_group_count'] ?? null) === count($groups);

        $sum = 0.0;
        foreach (is_array($groups) ? $groups : [] as $group) {
            if (! is_array($group)) {
                $complete = false;
                continue;
            }
            $warehouse = strtoupper(trim((string) ($group['warehouse_code'] ?? '')));
            if ($warehouse === '') {
                $complete = false;
            } else {
                // Outsource ships through factory; retain separate source evidence in snapshot.
                $warehouses[$warehouse === 'OUTSOURCE' ? 'FACTORY' : $warehouse] = true;
            }
            $amount = $group['amount_cny'] ?? null;
            if (($group['status'] ?? null) !== 'estimated' || ! $this->validAmount($amount)) {
                $complete = false;
                continue;
            }
            $sum += (float) $amount;
        }

        $totalCny = $snapshot['total_cny'] ?? null;
        $complete = $complete && $this->validAmount($totalCny)
            && abs(round($sum, 2) - (float) $totalCny) < 0.005;
        $usableFx = $usdToCny !== null && is_finite($usdToCny) && $usdToCny > 0;
        $usd = $complete && $usableFx ? round((float) $totalCny / $usdToCny, 2) : null;
        if ($usd !== null && ! is_finite($usd)) {
            $usd = null;
        }

        $reasons = [];
        if (count($warehouses) >= 2) {
            $reasons[] = 'multiple_warehouses';
        }
        if (! $complete) {
            $reasons[] = 'incomplete_cost';
        } elseif ($usd === null) {
            $reasons[] = 'usd_fx_unavailable';
        }
        if ($usd !== null && $usd > $thresholdUsd) {
            $reasons[] = 'above_threshold';
        }

        return ['requires_review' => $reasons !== [], 'reasons' => $reasons,
            'estimated_total_usd' => $usd, 'threshold_usd' => $thresholdUsd];
    }

    private function validAmount(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0;
    }
}
