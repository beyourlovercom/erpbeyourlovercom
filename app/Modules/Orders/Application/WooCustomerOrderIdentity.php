<?php

namespace App\Modules\Orders\Application;

use App\Modules\Orders\Infrastructure\Models\Order;

final class WooCustomerOrderIdentity
{
    public static function matches(Order $order, callable $hasWooReference): bool
    {
        $kind = $order->order_kind instanceof \BackedEnum
            ? $order->order_kind->value
            : (string) $order->order_kind;
        if ($kind !== OrderKind::Customer->value) {
            return false;
        }

        $source = $order->source_type instanceof \BackedEnum
            ? $order->source_type->value
            : (string) $order->source_type;

        return $source === OrderSourceType::WooCommerce->value || $hasWooReference();
    }
}
