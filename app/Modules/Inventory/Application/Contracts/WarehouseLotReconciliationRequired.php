<?php

namespace App\Modules\Inventory\Application\Contracts;

use RuntimeException;

/** A known financial evidence gap, not an actual shipment or permission failure. */
final class WarehouseLotReconciliationRequired extends RuntimeException
{
    public function __construct(public readonly string $reasonCode, public readonly array $blockers)
    {
        parent::__construct($reasonCode.':'.json_encode($blockers, JSON_UNESCAPED_SLASHES));
    }
}
