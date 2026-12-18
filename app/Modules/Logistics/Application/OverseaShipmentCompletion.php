<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Application\OrderStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderWorkflowStatusHistory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;

/** ERP completion follows facts already committed by the authorized dispatch flow. */
final class OverseaShipmentCompletion
{
    public static function enabled(): bool
    {
        return (bool) config('tracking_sync_v2.oversea_erp_completion_enabled', false);
    }

    public static function hasOverseaShipment(Order $order): bool
    {
        $order->loadMissing('shipment.warehouse');

        return OverseaWarehouseReviewService::canonicalWarehouseCode($order->shipment?->warehouse?->code) !== null;
    }

    public static function blocksTerminal(Order $order): bool
    {
        $order->loadMissing('financials');
        $providerStatus = strtolower(trim((string) $order->financials?->provider_order_status));

        return $order->trashed() || $order->archived_at !== null || $order->isOperationallyArchived()
            || $order->order_status === OrderStatus::Cancelled
            || in_array($order->workflow_status, ['cancel', 'cancelled', 'refunded'], true)
            || in_array($providerStatus, ['cancelled', 'refunded', 'failed', 'on-hold', 'trash'], true);
    }

    public static function protected(Order $order): bool
    {
        $order->loadMissing('operationalMarkers');

        return self::blocksTerminal($order)
            || in_array($order->workflow_status, [...OrderManualHoldStatus::CODES, 'returned', 'out_of_stock'], true)
            || $order->operationalMarkers->whereIn('marker', [...OrderManualHoldStatus::HOLD_MARKERS, 'domestic_stockout', 'stockout'])->isNotEmpty();
    }

    /** @param Collection<int,Order> $segments Original segments only, or a standalone order. */
    public function apply(Order $root, Order $trigger, Collection $segments, ?Authenticatable $actor): void
    {
        if (self::protected($root)) return;
        $physical = $segments->filter(fn (Order $order): bool => ! $this->cancelledSegment($order));
        $current = $physical->firstWhere('id', $trigger->id);
        if ($current && (int) $current->id !== (int) $root->id
            && self::hasOverseaShipment($current) && $this->confirmed($current)) {
            $this->advance($current, $actor);
        }
        if ($this->allActiveConfirmed($segments)) {
            $this->advance($root, $actor);
        }
    }

    public function allActiveConfirmed(Collection $segments): bool
    {
        $physical = $segments->reject(fn (Order $order): bool => $this->cancelledSegment($order));

        return $physical->isNotEmpty() && $physical->every(fn (Order $order): bool => $this->confirmed($order))
            && $physical->contains(fn (Order $order): bool => self::hasOverseaShipment($order));
    }

    private function cancelledSegment(Order $order): bool
    {
        return $order->order_status === OrderStatus::Cancelled || $order->shipment?->shipment_status === 'cancelled';
    }

    private function confirmed(Order $order): bool
    {
        $shipment = $order->shipment;
        if (self::protected($order) || ! $shipment
            || ! in_array($shipment->shipment_status, ['shipped', 'completed'], true)
            || ! $shipment->shipped_at || ! filled($shipment->carrier)
            || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/+\-]{0,127}\z/D', trim((string) $shipment->tracking_number))) {
            return false;
        }
        if (! self::hasOverseaShipment($order)) return true;
        $shipment->loadMissing('overseaReview');

        return $shipment->overseaReview?->status === 'approved'
            && (int) $shipment->overseaReview->reviewed_warehouse_id === (int) $shipment->warehouse_id;
    }

    private function advance(Order $order, ?Authenticatable $actor): void
    {
        if (! in_array($order->order_status, [OrderStatus::Shipped, OrderStatus::PendingShipment], true)) return;
        $workflowStatus = $order->workflow_status;
        $revision = (int) $order->workflow_revision;
        $kol = $order->order_kind === OrderKind::KolFulfillment;
        if ($kol && ! in_array($workflowStatus, [null, 'pending_allocation', 'pending_review', 'allocated', 'sending', 'sent', 'shipping', 'shipped', 'shared', 'completed'], true)) return;
        // Conditional update stays forward-only if a child's revision or archive
        // changed since the root was locked.
        $before = ['order_status' => $order->order_status->value, 'workflow_status' => $workflowStatus];
        $values = ['order_status' => OrderStatus::Completed->value];
        $workflowChanged = $kol && $workflowStatus !== 'completed';
        if ($workflowChanged) {
            $values['workflow_status'] = 'completed';
            $values['workflow_revision'] = $revision + 1;
        }
        $changed = Order::query()->whereKey($order->id)->whereNull('archived_at')->whereNull('operational_archived_at')
            ->where('order_status', $before['order_status'])->where('workflow_status', $workflowStatus)->where('workflow_revision', $revision)
            ->where(fn ($q) => $q->whereNull('fulfillment_role')->orWhere('fulfillment_role', '!=', Order::SUPERSEDED_FULFILLMENT_ROLE))
            ->update($values);
        if ($changed !== 1) return;
        if ($workflowChanged) {
            OrderWorkflowStatusHistory::query()->create([
                'order_id' => $order->id, 'actor_id' => $actor?->getAuthIdentifier(), 'from_status' => $workflowStatus,
                'to_status' => 'completed', 'revision' => $revision + 1,
            ]);
        }
        app(AuditRecorder::class)->record(
            $actor ? AuditActor::user($actor, AuditSource::InternalSystem) : AuditActor::system(AuditSource::InternalSystem),
            'order.oversea_tracking_completed', Order::class, $order->id,
            before: $before, after: $values, reason: 'verified_overseas_shipment_tracking',
        );
    }
}
