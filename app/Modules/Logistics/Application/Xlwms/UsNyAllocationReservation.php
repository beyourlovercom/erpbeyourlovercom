<?php

namespace App\Modules\Logistics\Application\Xlwms;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** Called inside the shipment/allocation transaction after final SKU materialization. */
final class UsNyAllocationReservation
{
    public function sync(Model $order, int $warehouseId, ?Authenticatable $actor, string $warehouseCode = 'US-NY', bool $allowUnreservedAllocation = false): void
    {
        // Provider inventory owns all external reservations. Allocation only records the human decision.
    }

    public function commit(Model $order, int $warehouseId, ?Authenticatable $actor, string $warehouseCode = 'US-NY'): void
    {
        // Never write external stock on ERP tracking or shipment confirmation.
    }

    /** Historical blocker interface: no external inventory blocker. */
    public function dispatchBlockers(Model $order, string $warehouseCode = 'US-NY'): array
    {
        return []; // provider stock is advisory, never a pre-create blocker
    }

    /** Per-SKU warning from the signed provider mirror. */
    public function dispatchBlockerDetails(Model $order, string $warehouseCode = 'US-NY'): array
    {
        return \App\Modules\Inventory\Application\ExternalWarehouseInventoryPolicy::advisory($order,$warehouseCode);
    }

}
