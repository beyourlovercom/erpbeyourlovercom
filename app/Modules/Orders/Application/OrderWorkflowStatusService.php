<?php

namespace App\Modules\Orders\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Application\AllocationFreezeLifecycle;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderWorkflowStatusHistory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class OrderWorkflowStatusService
{
    public function __construct(private readonly AuditRecorder $audit, private readonly OrderAuxiliaryStatusService $auxiliary) {}

    /**
     * Record '2.2 Shared / 已通知' only after a verifiable manual Woo
     * Tracking + Completed write. Never alter the canonical fulfillment
     * order_status or another A/B/C fulfillment child.
     */
    public function setAfterVerifiedWebsiteTracking(Order $order, ?Authenticatable $actor): Order
    {
        return DB::transaction(function () use ($order, $actor): Order {
            $locked = Order::withTrashed()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->trashed() || $locked->archived_at !== null || $locked->isOperationallyArchived()) {
                throw new HttpException(422, '归档订单不能变更通知状态，请先恢复订单。');
            }
            abort_if(DomesticShippingHold::isHeld($locked->workflow_status), 409, '冻结发货订单不得更改为官网已通知。');
            if ($locked->workflow_status === 'shared') {
                return $locked;
            }
            $this->auxiliary->preserveLegacy($locked);
            $current = $locked->workflow_status;
            $revision = (int) $locked->workflow_revision + 1;
            $locked->forceFill(['workflow_status' => 'shared', 'workflow_revision' => $revision])->save();
            OrderWorkflowStatusHistory::query()->create([
                'order_id' => $locked->id,
                'actor_id' => $actor?->getAuthIdentifier(),
                'from_status' => $current,
                'to_status' => 'shared',
                'revision' => $revision,
            ]);
            $this->audit->record(
                $actor ? AuditActor::user($actor, AuditSource::InternalSystem) : AuditActor::system(AuditSource::InternalSystem),
                'order.workflow_status_changed',
                Order::class,
                $locked->id,
                before: ['workflow_status' => $current],
                after: ['workflow_status' => 'shared', 'workflow_revision' => $revision],
                reason: 'verified_woo_tracking_completed_shared',
            );

            return $locked;
        });
    }

    public function set(Order $order, string $next, int $expectedRevision, Authenticatable $actor, string $reason = 'staff_workflow_progress'): Order
    {
        OrderWorkflowStatus::assertMutable($next);

        return DB::transaction(function () use ($order, $next, $expectedRevision, $actor, $reason): Order {
            $locked = Order::withTrashed()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->archived_at !== null || $locked->trashed() || $locked->isOperationallyArchived()) {
                throw new HttpException(422, 'Archived or deleted orders cannot change workflow status.');
            }
            $current = $locked->workflow_status;
            abort_if(DomesticShippingHold::isHeld($current) || DomesticShippingHold::isHeld($next), 409, '冻结发货状态须走专用履约状态操作。');
            if ((int) $locked->workflow_revision !== $expectedRevision) {
                throw new HttpException(409, 'Workflow status is stale; refresh and retry.');
            }
            if ($current === $next || OrderWorkflowStatus::effectiveCode($current, $locked->order_status->value) === $next) {
                return $locked->load('owner', 'address', 'items', 'shipment', 'manualSync');
            }
            $this->auxiliary->preserveLegacy($locked);
            $revision = (int) $locked->workflow_revision + 1;
            $locked->forceFill(['workflow_status' => $next, 'workflow_revision' => $revision])->save();
            if ($locked->allocation_frozen && in_array($next, ['pending_review', 'sending'], true)
                && $locked->order_status?->value === 'pending_shipment'
                && $locked->shipment()->whereNotNull('warehouse_id')->where('shipment_status', 'pending')->whereNull('shipped_at')->exists()) {
                AllocationFreezeLifecycle::release($locked, $actor, 'manual_workflow_after_physical_allocation');
            }
            OrderWorkflowStatusHistory::query()->create(['order_id' => $locked->id, 'actor_id' => $actor->getAuthIdentifier(), 'from_status' => $current, 'to_status' => $next, 'revision' => $revision]);
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'order.workflow_status_changed', Order::class, $locked->id, ['workflow_status' => $current], ['workflow_status' => $next, 'workflow_revision' => $revision], $reason);

            return $locked->fresh(['owner', 'address', 'items', 'shipment', 'manualSync']);
        });
    }
}
