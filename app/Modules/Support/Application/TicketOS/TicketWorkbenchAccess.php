<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Infrastructure\Models\Order;

final class TicketWorkbenchAccess
{
    public static function allows(?User $user): bool
    {
        return config('ticket_os.enabled') && $user?->is_active
            && ! DealerAccountAccess::external($user)
            && $user->can('customers.view') && $user->can('orders.view');
    }

    public static function orderAllowed(?User $user, Order $order): bool
    {
        // Initial workbench is customer operations only; KOL and unrelated partner
        // order types are not silently included. Derived authority is the root.
        if (! self::allows($user)) return false;
        $root = $order->fulfillment_parent_id ? $order->fulfillmentParent : $order;
        return $root && $root->order_kind === OrderKind::Customer
            && ! $order->trashed() && ! $root->trashed()
            && ($user->can('system.permissions.manage') || ($root->archived_at === null && $order->archived_at === null));
    }
}
