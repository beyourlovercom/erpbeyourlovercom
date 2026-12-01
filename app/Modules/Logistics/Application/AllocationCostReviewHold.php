<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class AllocationCostReviewHold
{
    public static function blocks(Model $order): bool
    {
        return FulfillmentAllocation::query()
            ->whereIn('order_id', array_filter([$order->id, $order->fulfillment_parent_id]))
            ->whereIn('status', [AllocationCostReviewSettings::PENDING,AllocationCostReviewSettings::CHILD_RETURNED])->exists();
    }

    public static function assertReleased(Model $order): void
    {
        abort_if(self::blocks($order), 409, '分仓费用审核未放行，暂不可执行履约。');
    }

    /** Order query only; both root and independent pending segment are covered. */
    public static function exclude(Builder $orders): Builder
    {
        return $orders->whereDoesntHave('fulfillmentAllocation', fn ($a) => $a->whereIn('status', [AllocationCostReviewSettings::PENDING,AllocationCostReviewSettings::CHILD_RETURNED]))
            ->whereDoesntHave('fulfillmentParent.fulfillmentAllocation', fn ($a) => $a->whereIn('status', [AllocationCostReviewSettings::PENDING,AllocationCostReviewSettings::CHILD_RETURNED]));
    }
}
