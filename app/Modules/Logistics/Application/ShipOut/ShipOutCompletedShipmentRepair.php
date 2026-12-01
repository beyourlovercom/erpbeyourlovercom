<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Application\ShipmentAggregateStatusService;
use App\Modules\Logistics\Application\ShipmentWebsiteSyncHandoff;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\ManualSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Explicit historical repair only. Never create OMS, replay inventory or fabricate shipment dates. */
final class ShipOutCompletedShipmentRepair
{
    public function __construct(
        private readonly ShipOutProductionReadOnlyGateway $reader,
        private readonly AuditRecorder $audit,
        private readonly ShipmentAggregateStatusService $aggregate,
        private readonly ShipmentWebsiteSyncHandoff $handoff,
        private readonly ManualSyncService $manualSync,
    ) {}

    public function repair(int $id, bool $apply = false): array
    {
        $order = Order::query()->eligibleForOperations()->with(['shipment.warehouse', 'shipment.overseaReview'])->findOrFail($id);
        $attempt = DB::table('shipout_dispatch_attempts')->where('order_id', $id)->first();
        $shipment = $order->shipment;
        $this->assertEligible($order, $attempt);
        $proof = $this->reader->verifiedShippedEvidence(
            (string) $attempt->provider_warehouse_id, (string) $attempt->provider_order_id,
            (string) $attempt->order_no, (string) $shipment->tracking_number,
        );
        if (! $apply) {
            return ['status' => 'verified_preview', 'order_id' => $id];
        }
        $updated = DB::transaction(function () use ($id, $attempt, $shipment, $proof): Order {
            $locked = Order::query()->eligibleForOperations()->whereKey($id)->lockForUpdate()->firstOrFail();
            $current = $locked->shipment()->lockForUpdate()->firstOrFail();
            $locked->setRelation('shipment', $current);
            $latestAttempt = DB::table('shipout_dispatch_attempts')->where('order_id', $id)->lockForUpdate()->first();
            $this->assertEligible($locked, $latestAttempt);
            if ($current->id !== $shipment->id || $current->tracking_number !== $shipment->tracking_number
                || $current->warehouse_id !== $shipment->warehouse_id || $latestAttempt->id !== $attempt->id
                || $latestAttempt->provider_order_id !== $attempt->provider_order_id || $latestAttempt->order_no !== $attempt->order_no) {
                throw new RuntimeException('MOREPLUS_HISTORY_TRUTH_CHANGED');
            }
            $before = ['shipment_status' => $current->shipment_status, 'shipped_at' => $current->shipped_at];
            $current->forceFill([
                'shipment_status' => 'shipped',
                'shipped_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $proof['shipped_time_utc'], 'UTC')->toIso8601String(),
                'logistics_note' => trim((string) $current->logistics_note.' | MorePlus 历史出库核验：'.$proof['outbound_reference'], ' |'),
            ])->save();
            $current->overseaReview()->update(['progress' => 'shipped']);
            $this->audit->record(AuditActor::system(AuditSource::InternalSystem), 'shipment.moreplus_completed_history_repaired',
                Shipment::class, (int) $current->id, $before,
                ['shipment_status' => 'shipped', 'shipped_at' => $current->shipped_at, 'order_status' => $locked->order_status->value],
                'moreplus_signed_outbound_historical_repair_no_inventory_replay');
            // Keep the historical segment's completed state. Root aggregation
            // reflects actual A/B/C fulfillment, not the prior inconsistent flag.
            if ($locked->fulfillment_parent_id) {
                $this->aggregate->reconcile($locked);
            }
            $root = $locked->fulfillment_parent_id ? $locked->fulfillmentParent : $locked;
            if ($root?->source_type?->value === 'woocommerce') {
                $this->manualSync->ensurePending($locked, null);
            }

            return $locked->fresh();
        });
        // Historical repair only queues the standard deduplicated sync intent;
        // no direct Woo write in this command.
        $sync = $this->handoff->afterShipmentSaved($updated);

        return ['status' => 'shipped', 'order_id' => $id, 'website_sync' => $sync['status']];
    }

    private function assertEligible(Order $order, ?object $attempt): void
    {
        $s = $order->shipment;
        $root = $order->fulfillment_parent_id ? $order->fulfillmentParent : $order;
        if ($order->order_status?->value !== 'completed' || ! $s || $s->shipment_status !== 'pending'
            || $s->shipped_at !== null || strtoupper((string) $s->warehouse?->code) !== 'US-LA'
            || $s->overseaReview?->status !== 'approved'
            || (int) $s->overseaReview?->reviewed_warehouse_id !== (int) $s->warehouse_id
            || $order->originalFulfillmentChildren()->exists() || ! $root || $root->order_status?->value === 'cancelled'
            || $order->allocation_frozen || $root->allocation_frozen
            || $order->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists()
            || $root->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists()
            || $order->logisticsReview()->where('status', 'pending')->exists()
            || in_array($order->workflow_status, [...OrderManualHoldStatus::CODES, 'out_of_stock', 'pending_allocation'], true)
            || in_array($root->workflow_status, [...OrderManualHoldStatus::CODES, 'out_of_stock', 'pending_allocation'], true)
            || ! $attempt || $attempt->status !== 'acknowledged'
            || (string) $attempt->provider_warehouse_id !== ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID
            || ! filled($attempt->provider_order_id)
            || strcasecmp((string) $s->carrier, 'USPS') !== 0
            || ! preg_match('/\A(?:92|93|94)[0-9]{20}\z/D', (string) $s->tracking_number)
            || DB::table('shipments')->where('tracking_number', $s->tracking_number)->where('order_id', '!=', $order->id)->exists()
            || DB::table('shipout_production_batch_items')->where('order_id', $order->id)->where('result_code', 'PROVIDER_DUPLICATE_ORDER')->exists()
            || DB::table('shipout_oms_readbacks')->where('order_id', $order->id)->latest('id')->value('state') === 'cancelled') {
            throw new RuntimeException('MOREPLUS_HISTORY_NOT_ELIGIBLE');
        }
    }
}
