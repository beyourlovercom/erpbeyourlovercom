<?php

namespace App\Modules\Inventory\Application;

use DomainException;

/** A stock/proof failure, not an identity, authorization or concurrency failure. */
final class InventoryStockUnavailable extends DomainException
{
    public function __construct(string $message, public readonly string $reason, public readonly ?int $productId = null)
    {
        parent::__construct($message);
    }
}
