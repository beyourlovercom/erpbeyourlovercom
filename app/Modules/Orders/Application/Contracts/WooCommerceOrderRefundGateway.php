<?php

namespace App\Modules\Orders\Application\Contracts;

/** Read-only evidence. No refund creation or payment mutation. */
interface WooCommerceOrderRefundGateway
{
    /** @return array{items:list<array<string,mixed>>,total_pages:int} */
    public function fetchRefunds(int $providerOrderId, array $query): array;
}
