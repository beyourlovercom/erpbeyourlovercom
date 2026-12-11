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

    /** Read the exact product/variation, without inferring any identity from SKU. */
    public function readSaleTarget(int $productId, ?int $variationId = null): array;

    /** Write only stock_status on an explicitly identified non-managed target. */
    public function setSaleStatus(int $productId, ?int $variationId, string $status): array;
}
