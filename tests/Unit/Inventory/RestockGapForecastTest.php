<?php

namespace Tests\Unit\Inventory;

use App\Modules\Inventory\Application\RestockGapForecast;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RestockGapForecastTest extends TestCase
{
    private function forecast(int $stock, float $daily, array $batches): array
    {
        return (new RestockGapForecast())->calculate(
            $stock, $daily, new DateTimeImmutable('2026-12-11'),
            new DateTimeImmutable('2027-01-30'), $batches
        );
    }

    public function test_fifty_day_restock_does_not_hide_thirty_day_gap(): void
    {
        $r = $this->forecast(60, 3, [
            ['id'=>'sea','quantity'=>300,'expected_sellable_on'=>'2027-01-30'],
        ]);
        self::assertSame(30, $r['gap_days']);
        self::assertSame(90, $r['shortfall_qty']);
        self::assertSame('2026-12-31', $r['first_gap_on']);
    }

    public function test_confirmed_earlier_batch_bridges_gap(): void
    {
        $r = $this->forecast(60, 3, [
            ['id'=>'air','quantity'=>90,'expected_sellable_on'=>'2026-12-31'],
            ['id'=>'sea','quantity'=>300,'expected_sellable_on'=>'2027-01-30'],
        ]);
        self::assertSame(0, $r['gap_days']);
        self::assertFalse($r['has_gap']);
    }

    public function test_unknown_and_overdue_dates_do_not_become_sellable_stock(): void
    {
        $r = $this->forecast(60, 3, [
            ['id'=>'unknown','quantity'=>200],
            ['id'=>'overdue','quantity'=>100,'expected_sellable_on'=>'2026-12-10'],
        ]);
        self::assertSame(90, $r['shortfall_qty']);
        self::assertSame(300, $r['unknown_eta_qty']);
        self::assertTrue($r['timing_uncertain']);
    }

    public function test_duplicate_batches_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $batch = ['id'=>'sea','quantity'=>300,'expected_sellable_on'=>'2027-01-30'];
        $this->forecast(60, 3, [$batch, $batch]);
    }

    public function test_zero_demand_has_no_gap(): void
    {
        self::assertFalse($this->forecast(0, 0, [])['has_gap']);
    }

    public function test_multiple_receipts_can_create_separate_gap_intervals(): void
    {
        $r = $this->forecast(30, 3, [
            ['id'=>'part1','quantity'=>30,'expected_sellable_on'=>'2026-12-26'],
            ['id'=>'part2','quantity'=>60,'expected_sellable_on'=>'2027-01-10'],
        ]);
        self::assertSame(10, $r['gap_days']);
        self::assertSame(30, $r['shortfall_qty']);
        self::assertSame('2026-12-21', $r['first_gap_on']);
        self::assertSame('2027-01-09', $r['last_gap_on']);
    }
}
