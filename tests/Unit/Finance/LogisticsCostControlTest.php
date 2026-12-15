<?php

namespace Tests\Unit\Finance;

use App\Modules\Finance\Application\LogisticsCostControl;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LogisticsCostControlTest extends TestCase
{
    private function coverage(): array
    {
        return ['fees' => true, 'units' => true, 'sales' => true];
    }

    private function fee(string $id, string $type, string $kind, string $channel, ?int $fen): array
    {
        return ['id' => $id, 'type' => $type, 'kind' => $kind, 'channel' => $channel, 'amount_fen' => $fen];
    }

    public function test_separate_customer_and_kol_and_global_unit_allocation(): void
    {
        $service = new LogisticsCostControl();
        $report = $service->summarize([
            $this->fee('1', 'customer', 'fulfillment', '4PX', 10000),
            $this->fee('2', 'customer', 'fulfillment', 'US', 5000),
            $this->fee('3', 'kol', 'fulfillment', '4PX', 6000),
            $this->fee('4', 'other', 'sea', 'ocean', 30000),
            $this->fee('5', 'other', 'air', 'air', 10000),
        ], [
            ['id' => 'CN:1', 'type' => 'customer', 'units' => 2],
            ['id' => 'US:2', 'type' => 'customer', 'units' => 1],
            ['id' => 'DE:3', 'type' => 'kol', 'units' => 3],
        ], 100000, '7.20', $this->coverage());
        self::assertSame(3240, $report['customer']['allocation_fen']);
        self::assertSame(18240, $report['customer']['total_fen']);
        self::assertSame(9240, $report['kol']['total_fen']);
        self::assertSame('18.24', $report['ratio_percent']);
        self::assertTrue($report['target_met']);
        self::assertSame(16000, $report['fourpx_fen']);
        self::assertSame(['sea' => 30000, 'air' => 10000, 'other' => 0], $report['independent_fen']);
    }

    public function test_missing_evidence_and_zero_sales_never_report_success(): void
    {
        $service = new LogisticsCostControl();
        $report = $service->summarize([$this->fee('1', 'customer', 'fulfillment', '4PX', null)], [
            ['id' => '1', 'type' => 'customer', 'units' => null],
        ], 0, null, $this->coverage());
        self::assertNull($report['ratio_percent']);
        self::assertNull($report['target_met']);
        self::assertNull($report['fourpx_fen']);
        self::assertNull($report['budget_met']);
        self::assertNull($report['customer']['total_fen']);
    }

    public function test_exact_thresholds_and_independent_comparison(): void
    {
        $service = new LogisticsCostControl();
        $erp = $service->summarize([$this->fee('1', 'customer', 'fulfillment', '4PX', 1500000)], [], 7500000, '7', $this->coverage());
        $bill = $service->summarize([$this->fee('2', 'customer', 'fulfillment', '4PX', 1500001)], [], 7500000, '7', $this->coverage());
        self::assertSame('20.00', $erp['ratio_percent']);
        self::assertFalse($erp['target_met']);
        self::assertTrue($erp['budget_met']);
        self::assertFalse($bill['budget_met']);
        self::assertSame(['customer' => 1, 'kol' => 0, 'fourpx' => 1, 'sales' => 0], $service->compare($erp, $bill));
    }

    public function test_duplicate_fee_fails_closed(): void
    {
        $fee = $this->fee('same', 'customer', 'fulfillment', '4PX', 100);
        $this->expectException(InvalidArgumentException::class);
        (new LogisticsCostControl())->summarize([$fee, $fee], [], 1000, '7', $this->coverage());
    }

    public function test_duplicate_physical_quantity_fails_closed(): void
    {
        $line = ['id' => 'same', 'type' => 'customer', 'units' => 2];
        $this->expectException(InvalidArgumentException::class);
        (new LogisticsCostControl())->summarize([], [$line, $line], 1000, '7', $this->coverage());
    }
}
