<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

/** Serialize durable dispatch claims against allocation withdrawal. */
final class AllocationDispatchFence
{
    public static function revision(Order $order): array
    {
        return [(int) $order->workflow_revision, (int) $order->routing_revision];
    }

    /** Caller must retain the transaction until the durable claim is written. */
    public static function lock(int $id, array $revision, ?int $warehouseId = null, bool $historicalDraft = false): Order
    {
        abort_unless(DB::transactionLevel() > 0, 500, '发货声明必须处于事务内。');
        $order = Order::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        abort_if($order->isOperationallyArchived() || $order->archived_at !== null
            || ParentFulfillmentReallocationService::requiresFreshIdentity($order)
            || $order->originalFulfillmentChildren()->exists()
            || $order->workflow_status === 'pending_allocation' || $order->allocation_frozen
            || (! $historicalDraft && $order->order_status?->value !== 'pending_shipment')
            || self::revision($order) !== $revision, 409, '分仓已变化，请刷新后重新发货。');
        abort_if(\App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation::query()->whereIn('order_id', array_filter([$order->id, $order->fulfillment_parent_id]))->where('status', AllocationCostReviewSettings::PENDING)->exists(), 409, '分仓费用待管理员审核，暂不可发货。');
        $shipment = $order->shipment()->lockForUpdate()->first();
        abort_if(! $shipment || ! $shipment->warehouse_id
            || ($warehouseId !== null && (int) $shipment->warehouse_id !== $warehouseId)
            || (! $historicalDraft && ($shipment->shipment_status !== 'pending' || filled($shipment->tracking_number)
                || $shipment->shipped_at !== null)), 409, '履约已变化，请刷新后重新发货。');

        return $order;
    }
}
