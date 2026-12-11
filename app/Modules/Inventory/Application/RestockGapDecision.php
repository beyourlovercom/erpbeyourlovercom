<?php

namespace App\Modules\Inventory\Application;

use DateTimeImmutable;

/** Pure decision policy. Persistence and notification delivery must be atomic. */
final class RestockGapDecision
{
    public const DELAY_DAYS = 3;
    public const REVIEW_DAYS = 7;

    /**
     * All dates use the same business calendar. Compare with the last
     * accepted snapshot, never with yesterday's forecast.
     */
    public function evaluate(array $current, ?array $accepted, string $today): array
    {
        if (!($current['data_valid'] ?? false)) {
            return ['state'=>'needs_action','reason'=>'data_unverified'];
        }
        if (!($current['has_gap'] ?? false)) {
            return ['state'=>'resolved','reason'=>null];
        }
        if (!$accepted) {
            return ['state'=>'needs_action','reason'=>'new_risk'];
        }
        $old = $accepted['batches'] ?? [];
        $new = $current['batches'] ?? [];
        foreach ($old as $id=>$baseline) {
            // Verified physical completion is distinct from a missing batch.
            if (($baseline['verified_completed'] ?? false)) {
                continue;
            }
            if (!isset($new[$id]) || (($baseline['kind'] ?? '') === 'preparing' && ($new[$id]['quantity'] ?? 0) < ($baseline['quantity'] ?? 0))) {
                if (in_array($id, $current['verified_completed_ids'] ?? [], true)) {
                    continue;
                }
                // V2 preparation can become one or more linked SCM batches.
                // Count only canonical sibling parts not already in the baseline.
                $replacement = ($baseline['kind'] ?? '') === 'preparing' && isset($baseline['order_id'])
                    ? array_filter($new, fn($part,$key)=>$key!==$id && !isset($old[$key]) && ($part['order_id']??null)===$baseline['order_id'], ARRAY_FILTER_USE_BOTH)
                    : [];
                $remaining = (int)($new[$id]['quantity']??0);
                foreach($replacement as $part) {
                    $remaining += (int)($part['quantity']??0)+(int)($part['completed_quantity']??0);
                    $before=$baseline['expected_sellable_on']??null;
                    $after=$part['expected_sellable_on']??null;
                    if ($before && !$after && empty($part['verified_completed'])) return ['state'=>'needs_action','reason'=>'eta_lost'];
                    if ($before && $after && (int)(new DateTimeImmutable($before))->diff(new DateTimeImmutable($after))->format('%r%a') >= self::DELAY_DAYS) return ['state'=>'needs_action','reason'=>'eta_delayed'];
                }
                if ($remaining < (int)($baseline['quantity']??0)) {
                    return ['state'=>'needs_action','reason'=>'supply_missing'];
                }
                if (!isset($new[$id])) continue;
                // The reduced preparation is accounted for by linked batches.
                $baseline['quantity'] = $new[$id]['quantity'];
            }
            $now = $new[$id];
            if (($now['verified_completed'] ?? false)) continue;
            if (($now['cancelled'] ?? false) || ($now['quantity'] ?? 0) < ($baseline['quantity'] ?? 0) - ($now['verified_putaway_qty'] ?? 0)) {
                return ['state'=>'needs_action','reason'=>'supply_reduced'];
            }
            $before = $baseline['expected_sellable_on'] ?? null;
            $after = $now['expected_sellable_on'] ?? null;
            if ($before && !$after) {
                return ['state'=>'needs_action','reason'=>'eta_lost'];
            }
            if ($before && $after && (int)(new DateTimeImmutable($before))->diff(new DateTimeImmutable($after))->format('%r%a') >= self::DELAY_DAYS) {
                return ['state'=>'needs_action','reason'=>'eta_delayed'];
            }
            if ($after && $after <= $today && ($now['quantity'] ?? 0) > 0
                && ($before !== $after || ($accepted['accepted_on'] ?? '') < $after)) {
                return ['state'=>'needs_action','reason'=>'putaway_overdue'];
            }
        }
        $limit = (int)($accepted['shortfall_qty'] ?? 0);
        // Initial default: at least five units and at least 20% above
        // accepted shortage. Avoid chasing one-unit forecast noise.
        $increase = max(5, (int)ceil($limit * .2));
        if ((int)($current['shortfall_qty'] ?? 0) >= $limit + $increase) {
            return ['state'=>'needs_action','reason'=>'shortfall_increased'];
        }
        $first = $current['first_gap_on'] ?? null;
        $oldFirst = $accepted['first_gap_on'] ?? null;
        if (($current['available']??null)===0 && $oldFirst && $today<$oldFirst) {
            return ['state'=>'needs_action','reason'=>'unexpected_stockout'];
        }
        if ($first && $oldFirst && $first < $oldFirst && (int)(new DateTimeImmutable($first))->diff(new DateTimeImmutable($oldFirst))->format('%a') >= self::DELAY_DAYS) {
            return ['state'=>'needs_action','reason'=>'gap_earlier'];
        }
        if (!empty($accepted['review_on']) && $today >= $accepted['review_on'] && empty($accepted['review_completed'])) {
            return ['state'=>'needs_action','reason'=>'scheduled_review'];
        }
        return ['state'=>'following','reason'=>null];
    }
}
