<?php

namespace App\Modules\Support\Application\TicketOS;

use InvalidArgumentException;

/**
 * Proposed claim arithmetic only. All inputs are integer minor units of ONE
 * verified currency. Never post finance entries or infer missing costs.
 */
final class ClaimAmount
{
    public static function calculate(array $costs, int $recovery, int $responsibilityBps, int $confirmed = 0, int $received = 0): array
    {
        $allowed = ['refund_loss', 'replacement_goods', 'replacement_freight', 'return_freight', 'other_direct'];
        if (array_diff(array_keys($costs), $allowed) || count($costs) !== count($allowed) || $recovery < 0 || $responsibilityBps < 0 || $responsibilityBps > 10000) {
            throw new InvalidArgumentException('Invalid or incomplete claim inputs.');
        }
        foreach ($costs as $cost) {
            if (!is_int($cost) || $cost < 0 || $cost > 1000000000) {
                throw new InvalidArgumentException('Cost must be verified nonnegative integer minor units.');
            }
        }
        return self::fromVerifiedGross(array_sum($costs), $recovery, $responsibilityBps, $confirmed, $received);
    }

    /** Integer arithmetic shared by persisted claim preparation. */
    public static function fromVerifiedGross(int $gross, int $recovery, int $responsibilityBps, int $confirmed=0, int $received=0): array
    {
        if ($gross < 0 || $gross > 200000000000 || $recovery < 0 || $responsibilityBps < 0 || $responsibilityBps > 10000) {
            throw new InvalidArgumentException('Invalid claim gross, recovery or responsibility.');
        }
        $net = max(0, $gross - $recovery);
        $requested = intdiv($net * $responsibilityBps + 5000, 10000);
        if ($confirmed < 0 || $confirmed > $requested || $received < 0 || $received > $confirmed) {
            throw new InvalidArgumentException('Inconsistent confirmation or settlement.');
        }

        return [
            'net_loss' => $net,
            'requested' => $requested,
            'confirmed' => $confirmed,
            'received' => $received,
            'outstanding_confirmed' => $confirmed - $received,
            'awaiting_confirmation' => $requested - $confirmed,
        ];
    }
}
