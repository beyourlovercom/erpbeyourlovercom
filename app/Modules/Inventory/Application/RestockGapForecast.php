<?php

namespace App\Modules\Inventory\Application;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Advisory forecast only. Input batches must be canonical, deduplicated
 * outstanding quantities; actual putaway belongs to the inventory authority.
 */
final class RestockGapForecast
{
    public function calculate(
        int $available,
        float $dailyDemand,
        DateTimeImmutable $asOf,
        DateTimeImmutable $through,
        array $batches,
    ): array {
        $asOf = $asOf->setTime(0, 0);
        $through = $through->setTime(0, 0);
        $days = (int) $asOf->diff($through)->format('%r%a');
        if ($available < 0 || !is_finite($dailyDemand) || $dailyDemand < 0 || $days < 0 || $days > 365) {
            throw new InvalidArgumentException('Invalid forecast inputs.');
        }

        $receipts = [];
        $unknown = 0;
        $afterHorizon = 0;
        $seen = [];
        foreach ($batches as $batch) {
            $id = $batch['id'] ?? null;
            $qty = $batch['quantity'] ?? null;
            if (!is_string($id) || $id === '' || isset($seen[$id]) || !is_int($qty) || $qty < 0) {
                throw new InvalidArgumentException('Invalid or duplicate supply batch.');
            }
            $seen[$id] = true;
            if ($qty === 0) {
                continue;
            }
            $eta = $batch['expected_sellable_on'] ?? null;
            if ($eta === null) {
                $unknown += $qty;
                continue;
            }
            if (!is_string($eta)) {
                throw new InvalidArgumentException('Invalid sellable date.');
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $eta, $asOf->getTimezone());
            if (!$date || $date->format('Y-m-d') !== $eta) {
                throw new InvalidArgumentException('Invalid sellable date.');
            }
            // Past-due or same-day outstanding quantities are not real stock.
            // Until putaway or a new estimate is confirmed, timing is unknown.
            if ($date <= $asOf) {
                $unknown += $qty;
            } elseif ($date > $through) {
                $afterHorizon += $qty;
            } else {
                $receipts[$eta] = ($receipts[$eta] ?? 0) + $qty;
            }
        }

        $stock = (float) $available;
        $unmet = 0.0;
        $gapDays = 0;
        $firstGap = null;
        $lastGap = null;
        // The interval is [asOf, through): receipts on through do not
        // retroactively cover unmet demand in the preceding days.
        for ($i = 0; $i < $days; $i++) {
            $date = $asOf->modify("+{$i} days")->format('Y-m-d');
            $stock += $receipts[$date] ?? 0;
            $short = max(0.0, $dailyDemand - $stock);
            if ($short > 1e-8) {
                $unmet += $short;
                $gapDays++;
                $firstGap ??= $date;
                $lastGap = $date;
            }
            $stock = max(0.0, $stock - $dailyDemand);
        }

        return [
            'first_gap_on' => $firstGap,
            'last_gap_on' => $lastGap,
            'gap_days' => $gapDays,
            'shortfall_qty' => (int) ceil(max(0.0, $unmet - 1e-8)),
            'unknown_eta_qty' => $unknown,
            'after_horizon_qty' => $afterHorizon,
            'forecast_through' => $through->format('Y-m-d'),
            'has_gap' => $gapDays > 0,
            'timing_uncertain' => $unknown > 0,
        ];
    }
}
