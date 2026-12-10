<?php

namespace App\Modules\Products\Application\Contracts;

/**
 * Independent write capability on the existing Woo product adapter.
 * Inbound-only test doubles and callers retain their original contract.
 */
interface WooCommerceProductSaleGateway
{
    /** @return array{verified:bool,written:bool} */
    public function markOutOfStock(int $productId, ?int $variationId = null): array;
}
