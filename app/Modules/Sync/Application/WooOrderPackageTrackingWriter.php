<?php

namespace App\Modules\Sync\Application;

use App\Modules\Sync\Application\Contracts\WooCommerceTrackingGateway;

final class WooOrderPackageTrackingWriter
{
    /** @param list<array{id:int,quantity:int}> $optionalBindings */
    public static function write(
        WooCommerceTrackingGateway $gateway,
        int $providerOrderId,
        string $slug,
        string $number,
        string $shipDate,
        array $optionalBindings,
    ): array {
        try {
            return $gateway->syncTracking($providerOrderId, $slug, $number, $shipDate, $optionalBindings);
        } catch (WooCommerceLineBindingConflictException $exception) {
            if ($optionalBindings === []) {
                throw $exception;
            }

            // Re-read the same Woo root, retain all existing packages, and add
            // this real package at order level without guessing a product ID.
            return $gateway->syncTracking($providerOrderId, $slug, $number, $shipDate, []);
        }
    }
}
