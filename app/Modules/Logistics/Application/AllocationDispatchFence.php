<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Orders\Application\OrderWarehouseRouting;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

/** Serialize durable dispatch claims against allocation withdrawal. */
final class AllocationDispatchFence
{
    public const MANUAL_TAKEOVER = 'warehouse_manual_takeover';

    public static function assertAutomaticAllowed(Order $order): void
    {
        abort_if($order->operationalMarkers()->where('marker', self::MANUAL_TAKEOVER)->exists(),
            409, '该订单已人工接管，禁止 API 自动提交。请核实实际履约。');
    }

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
        AllocationCostReviewHold::assertReleased($order);
        self::assertAutomaticAllowed($order);
        $shipment = $order->shipment()->lockForUpdate()->first();
        abort_if(! $shipment || ! $shipment->warehouse_id
            || ($warehouseId !== null && (int) $shipment->warehouse_id !== $warehouseId)
            || (! $historicalDraft && ($shipment->shipment_status !== 'pending' || filled($shipment->tracking_number)
                || $shipment->shipped_at !== null)), 409, '履约已变化，请刷新后重新发货。');

        abort_unless(OrderWarehouseRouting::matchesPhysicalWarehouse($order, (string) $shipment->warehouse?->code),
            409, '当前所属分仓与实际履约仓库不一致，请核对分仓后重新发货。');

        return $order;
    }
}
