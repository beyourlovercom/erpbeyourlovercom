<?php

namespace App\Modules\Finance\Infrastructure\WarehouseBilling;

use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use RuntimeException;

final class MorePlusCostSource
{
    public function __construct(private readonly ShipOutProductionReadOnlyGateway $gateway) {}

    /** Full bounded visibility scan, not a financial transaction feed. */
    public function collect(): array
    {
        $first = $this->gateway->billingHistoryPage(1, 100);
        $total = $first['total'];
        if ($total > 10000) {
            throw new RuntimeException('BILLING_API_SCOPE_TOO_LARGE');
        }
        $rows = $first['records'];
        for ($page = 2; $page <= ceil($total / 100); $page++) {
            $next = $this->gateway->billingHistoryPage($page, 100);
            if ($next['total'] !== $total) {
                throw new RuntimeException('BILLING_API_PAGE_CHANGED');
            }
            $rows = [...$rows, ...$next['records']];
        }
        if (count($rows) !== $total || count(array_unique(array_column($rows, 'id'))) !== $total) {
            throw new RuntimeException('BILLING_API_COVERAGE_UNTRUSTED');
        }

        return $rows;
    }
}
