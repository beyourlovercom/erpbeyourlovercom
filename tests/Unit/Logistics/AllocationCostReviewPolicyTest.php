<?php

namespace Tests\Unit\Logistics;

use App\Modules\Logistics\Application\AllocationCostReviewPolicy;
use PHPUnit\Framework\TestCase;

final class AllocationCostReviewPolicyTest extends TestCase
{
    private function snapshot(array $groups, ?float $total, int $unknown = 0, int $partial = 0): array
    {
        return ['schema' => 'allocation_cost_confirmation_v1', 'groups' => $groups,
            'total_cny' => $total, 'known_group_count' => count($groups) - $unknown,
            'unknown_group_count' => $unknown, 'partial_group_count' => $partial];
    }

    private function group(string $warehouse, ?float $amount, string $status = 'estimated'): array
    {
        return ['warehouse_code' => $warehouse, 'amount_cny' => $amount, 'status' => $status];
    }

    public function test_disabled_restores_legacy_even_when_unknown(): void
    {
        $result = (new AllocationCostReviewPolicy)->assess(false, 20, [], null);
        self::assertFalse($result['requires_review']);
        self::assertSame([], $result['reasons']);
    }

    public function test_threshold_boundary(): void
    {
        $policy = new AllocationCostReviewPolicy;
        foreach ([139.93, 140.0] as $amount) {
            $result = $policy->assess(true, 20, $this->snapshot([$this->group('US-LA', $amount)], $amount), 7);
            self::assertFalse($result['requires_review']);
        }
        $result = $policy->assess(true, 20, $this->snapshot([$this->group('US-LA', 140.07)], 140.07), 7);
        self::assertSame(['above_threshold'], $result['reasons']);
        self::assertSame(20.01, $result['estimated_total_usd']);
    }

    public function test_multiple_warehouses_independent_of_threshold(): void
    {
        $result = (new AllocationCostReviewPolicy)->assess(true, 20, $this->snapshot([
            $this->group('US-LA', 35), $this->group('US-NY', 35),
        ], 70), 7);
        self::assertSame(['multiple_warehouses'], $result['reasons']);
        self::assertSame(10.0, $result['estimated_total_usd']);
    }

    public function test_multiple_segments_same_physical_warehouse_not_multiwarehouse(): void
    {
        $result = (new AllocationCostReviewPolicy)->assess(true, 20, $this->snapshot([
            $this->group('FACTORY', 35), $this->group('OUTSOURCE', 35),
        ], 70), 7);
        self::assertFalse($result['requires_review']);
    }

    public function test_partial_unknown_missing_fx_and_inconsistent_totals(): void
    {
        $policy = new AllocationCostReviewPolicy;
        foreach ([
            $this->snapshot([$this->group('CA', 35, 'partial_reference')], null, 0, 1),
            $this->snapshot([$this->group('CA', null, 'unavailable')], null, 1),
            $this->snapshot([$this->group('CA', 35)], 0),
            [],
        ] as $snapshot) {
            $result = $policy->assess(true, 20, $snapshot, 7);
            self::assertSame(['incomplete_cost'], $result['reasons']);
            self::assertNull($result['estimated_total_usd']);
        }
        $result = $policy->assess(true, 20, $this->snapshot([$this->group('CA', 35)], 35), null);
        self::assertSame(['usd_fx_unavailable'], $result['reasons']);
    }

    public function test_unknown_and_multiple_warehouses_are_both_reported(): void
    {
        $result = (new AllocationCostReviewPolicy)->assess(true, 20, $this->snapshot([
            $this->group('CA', null, 'unavailable'), $this->group('US-LA', 35),
        ], null, 1), 7);
        self::assertSame(['multiple_warehouses', 'incomplete_cost'], $result['reasons']);
        self::assertNull($result['estimated_total_usd']);
    }
}
