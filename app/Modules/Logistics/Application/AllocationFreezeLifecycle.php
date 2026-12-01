<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** A freeze belongs to the pending allocation queue, not a completed allocation. */
final class AllocationFreezeLifecycle
{
    public static function release(Model $order, ?Authenticatable $actor, string $reason): void
    {
        abort_unless(DB::transactionLevel() > 0, 500, '解除冻结分仓必须处于事务内。');
        if (! $order->allocation_frozen) {
            return;
        }
        $order->forceFill(['allocation_frozen' => false])->save();
        app(AuditRecorder::class)->record(
            $actor ? AuditActor::user($actor, AuditSource::Web) : AuditActor::system(AuditSource::InternalSystem),
            'order.allocation_unfrozen', Order::class, $order->getKey(),
            ['allocation_frozen' => true], ['allocation_frozen' => false], $reason
        );
    }

    /** Never turn a truly frozen/unassigned order into an allocation via tracking. */
    public static function assertFulfillmentAllowed(Model $order, ?Authenticatable $actor, mixed $requestedWarehouseId = null): void
    {
        if (! $order->allocation_frozen) {
            return;
        }
        $shipment = $order->shipment()->first();
        $allocated = $order->order_status?->value === 'pending_shipment'
            && in_array($order->workflow_status, ['pending_review', 'sending'], true)
            && $shipment && $shipment->warehouse_id
            && $shipment->shipment_status === 'pending' && $shipment->shipped_at === null
            && ($requestedWarehouseId === null || (int) $requestedWarehouseId === (int) $shipment->warehouse_id);
        abort_unless($allocated, 409, '冻结分仓订单必须先逐单确认分仓。');
        self::release($order, $actor, 'stale_allocation_freeze_on_allocated_fulfillment');
    }
}
