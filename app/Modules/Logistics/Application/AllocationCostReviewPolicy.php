<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderSourceType;
use App\Modules\Orders\Application\WooCustomerOrderIdentity;
use App\Modules\Orders\Infrastructure\Models\Order;

/**
 * New submission scope and classification of an exact submitted cost snapshot.
 * This does not authorize dispatch, write settings, or change order state.
 */
final class AllocationCostReviewPolicy
{
    public const DEFAULT_THRESHOLD_USD = 20.0;

    // Only for new submissions. Existing holds and approval evidence remain independent.
    public function includesRoot(Order $root): bool
    {
        $attributes = $root->getAttributes();
        if ($root->fulfillment_parent_id !== null || $root->collaboration_partner_id !== null) {
            return false;
        }

        $source = OrderSourceType::tryFrom((string) ($attributes['source_type'] ?? ''));
        $kind = OrderKind::tryFrom((string) ($attributes['order_kind'] ?? ''));
        if ($kind === OrderKind::KolFulfillment) {
            // The staff KOL creation route uses Manual with KolFulfillment.
            return in_array($source, [OrderSourceType::Kol, OrderSourceType::Manual], true);
        }
        if ($kind !== OrderKind::Customer || ! in_array($source, [
            OrderSourceType::Website, OrderSourceType::WooCommerce, OrderSourceType::Manual, OrderSourceType::ManualOther,
        ], true)) {
            return false;
        }

        return $source === OrderSourceType::Website || WooCustomerOrderIdentity::matches($root,
            fn (): bool => $root->exists && $root->externalReferences()->where('provider', 'woocommerce')->exists());
    }

    public function assessSubmission(Order $root, float $thresholdUsd, array $snapshot, ?float $usdToCny): array
    {
        $included = $this->includesRoot($root);
        $result = $this->assess(true, $thresholdUsd, $snapshot, $usdToCny);
        if (! $included) {
            return [...$result, 'requires_review' => false, 'scope' => 'excluded_source',
                'warnings' => $result['reasons'], 'reasons' => []];
        }
        if ($result['reasons'] === ['incomplete_cost'] && $this->positive($usdToCny)
            && $this->isLowUspsReference($snapshot, min(self::DEFAULT_THRESHOLD_USD, $thresholdUsd))) {
            $result['requires_review'] = false;
            $result['reasons'] = [];
            $result['warnings'] = ['public_usps_weight_only_reference'];
        }

        return $result;
    }

    private function isLowUspsReference(array $snapshot, float $limit): bool
    {
        $groups = $snapshot['groups'] ?? null;
        if (($snapshot['schema'] ?? null) !== 'allocation_cost_confirmation_v1'
            || ! is_array($groups) || ! array_is_list($groups) || ! $groups
            || ($snapshot['unknown_group_count'] ?? null) !== 0
            || ($snapshot['known_group_count'] ?? null) !== count($groups)
            || ($snapshot['partial_group_count'] ?? null) !== count($groups)
            || ! array_key_exists('total_cny', $snapshot) || $snapshot['total_cny'] !== null) {
            return false;
        }

        $cents = 0;
        $subtotal = 0.0;
        foreach ($groups as $group) {
            $rate = $group['rate'] ?? [];
            $usd = $group['native_totals']['USD'] ?? null;
            if (($group['status'] ?? null) !== 'partial_reference'
                || ($group['reason'] ?? null) !== 'public_usps_weight_only_reference'
                || ($rate['reason'] ?? null) !== $group['reason']
                || ($rate['status'] ?? null) !== 'weight_only_reference'
                || ($rate['book_key'] ?? null) !== 'usps_public_20261004'
                || ($rate['carrier'] ?? null) !== 'USPS' || ($group['carrier'] ?? null) !== 'USPS'
                || ! in_array($group['warehouse_code'] ?? null, ['US-NY', 'US-LA', 'US-SM', 'US-AMZ'], true)
                || ! in_array($rate['service'] ?? null, ['priority', 'ground_advantage'], true)
                || empty($rate['version_id']) || ($rate['warehouse_code'] ?? null) !== $group['warehouse_code']
                || ! $this->positive($usd) || $group['native_totals'] !== ['USD' => $usd]
                || ($rate['native_totals'] ?? null) !== $group['native_totals']
                || ! $this->positive($group['amount_cny'] ?? null)
                || ($group['fx']['available'] ?? false) !== true || ($group['fx']['stale'] ?? true) !== false
                || ! $this->hasWeightEvidence($group)) {
                return false;
            }
            if ($usd > $limit || abs($usd * 100 - round($usd * 100)) > 0.000001) {
                return false;
            }
            $cents += (int) round($usd * 100);
            $subtotal += $group['amount_cny'];
            if ($cents > round($limit * 100)) {
                return false;
            }
        }

        return $this->positive($snapshot['known_subtotal_cny'] ?? null)
            && abs(round($subtotal, 2) - $snapshot['known_subtotal_cny']) < 0.005;
    }

    private function hasWeightEvidence(array $group): bool
    {
        $measurement = $group['measurement'] ?? [];
        if (($measurement['basis'] ?? null) !== 'weight_only_reference'
            || ! $this->positive($measurement['weight_kg'] ?? null)
            || ! is_array($group['measurement_evidence'] ?? null)) {
            return false;
        }
        $weight = 0.0;
        $count = 0;
        foreach ($group['measurement_evidence'] as $item) {
            if (! in_array($item['weight_source'] ?? null, ['approved_packaging', 'adopted_shipping_weight'], true)
                || ! $this->positive($item['weight_kg'] ?? null)
                || ! is_int($item['quantity'] ?? null) || $item['quantity'] <= 0) {
                return false;
            }
            $weight += $item['weight_kg'] * $item['quantity'];
            $count += $item['quantity'];
        }

        return $count > 0 && $count === ($measurement['item_count'] ?? null)
            && round($weight, 6) === (float) $measurement['weight_kg'];
    }

    private function positive(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value) && $value > 0;
    }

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
