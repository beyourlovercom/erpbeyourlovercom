<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Logistics\Application\AllocationCostReviewHold;
use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Application\ParentFulfillmentReallocationService;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * R2 preparation only. A distinct provider reference is reserved after read-only
 * reconciliation. Never supersedes the active attempt, creates an OMS or clears
 * the manual takeover fence. Execution requires a separate verified contract.
 */
final class ShipOutRetryPreparation
{
    public function __construct(private readonly ShipOutProductionReadOnlyGateway $gateway) {}

    public static function reference(int $orderId, int $attemptId): string
    {
        return 'BYL-R-'.$orderId.'-'.$attemptId;
    }

    public function prepare(Order $order, string $providerId, Authenticatable $actor, int $revision): array
    {
        $order->refresh()->load('shipment.warehouse', 'shipment.overseaReview');
        $shipment = $order->shipment;
        abort_unless((int) $order->workflow_revision === $revision && $this->eligible($order), 409, 'SHIPOUT_RETRY_ATTEMPT_STALE');
        $routing = (int) $order->routing_revision;
        $attempt = ShipOutAttemptLedger::active()->where('order_id', $order->id)
            ->where('provider_warehouse_id', ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID)
            ->where('status', 'acknowledged')->first();
        abort_unless($attempt && (string) $attempt->provider_order_id === $providerId, 409, 'SHIPOUT_RETRY_IDENTITY_UNBOUND');
        $this->assertNoDuplicate($order->id);
        if ($order->fulfillment_parent_id) {
            $this->assertNoDuplicate((int) $order->fulfillment_parent_id);
        }
        $ref = self::reference((int) $order->id, (int) $attempt->id);
        // No network I/O in the transaction: the proof is rechecked against
        // the same local identity/revisions before any preparation is stored.
        // Re-verify every earlier submitted reference, including an old parent
        // attempt if this order came from the former API-only split workaround.
        $history = DB::table('shipout_dispatch_attempts')->whereIn('order_id', array_unique(array_filter([(int) $order->id, (int) $order->fulfillment_parent_id])))
            ->orderBy('id')->get();
        foreach ($history as $old) {
            abort_unless($old->status === 'acknowledged' && filled($old->provider_order_id)
                && $old->provider_warehouse_id === ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID,
                409, 'SHIPOUT_RETRY_HISTORY_UNCERTAIN');
            $this->gateway->assertCancelledUnshipped((string) $old->provider_warehouse_id, (string) $old->provider_order_id, (string) $old->order_no);
            $prior = $this->gateway->orderPage((string) $old->provider_warehouse_id, (string) $old->order_no);
            abort_unless($prior['total'] === 1 && count($prior['records']) === 1
                && $prior['records'][0]['orderId'] === (string) $old->provider_order_id && $prior['records'][0]['status'] === 6
                && ($prior['records'][0]['cancel_category'] ?? null) !== 'PROVIDER_DUPLICATE_ORDER', 409, 'SHIPOUT_RETRY_CANCEL_NOT_VERIFIED');
        }
        $next = $this->gateway->orderPage((string) $attempt->provider_warehouse_id, $ref);
        abort_unless($next['total'] === 0 && $next['records'] === [], 409, 'SHIPOUT_RETRY_CANDIDATE_EXISTS');

        return DB::transaction(function () use ($order, $actor, $revision, $routing, $attempt, $providerId, $ref, $shipment): array {
            $locked = Order::query()->eligibleForOperations()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $current = $locked->shipment()->lockForUpdate()->firstOrFail();
            $locked->setRelation('shipment', $current);
            abort_unless((int) $locked->workflow_revision === $revision && (int) $locked->routing_revision === $routing
                && (int) $current->warehouse_id === (int) $shipment->warehouse_id && $this->eligible($locked), 409, 'SHIPOUT_RETRY_ATTEMPT_STALE');
            $same = ShipOutAttemptLedger::active()->where('order_id', $locked->id)->lockForUpdate()->first();
            abort_unless($same && (int) $same->id === (int) $attempt->id && $same->status === 'acknowledged'
                && (string) $same->provider_order_id === $providerId && $same->order_no === $attempt->order_no, 409, 'SHIPOUT_RETRY_ATTEMPT_STALE');
            $this->assertNoDuplicate($locked->id);
            abort_if(DB::table('shipout_dispatch_attempts')->where('order_no', $ref)->exists(), 409, 'SHIPOUT_RETRY_CANDIDATE_EXISTS');
            $now = now();
            DB::table('shipout_retry_preparations')->updateOrInsert(['prior_attempt_id' => $attempt->id], [
                'order_id' => $locked->id, 'prior_provider_order_id' => $providerId, 'provider_order_no' => $ref,
                'operator_id' => $actor->getAuthIdentifier(), 'workflow_revision' => $revision,
                'routing_revision' => $routing, 'verified_at' => $now, 'updated_at' => $now,
                'created_at' => DB::table('shipout_retry_preparations')->where('prior_attempt_id', $attempt->id)->value('created_at') ?? $now,
            ]);

            return ['status' => 'retry_reference_prepared', 'order_id' => (int) $locked->id,
                'provider_order_no' => $ref, 'prior_attempt_id' => (int) $attempt->id,
                'provider_post' => false, 'execution_enabled' => false];
        });
    }

    public function eligible(Order $order): bool
    {
        $s = $order->shipment;

        return ! AllocationCostReviewHold::blocks($order)
            && $order->order_status?->value === 'pending_shipment'
            && ! $order->isOperationallyArchived() && ! $order->trashed() && $order->archived_at === null
            && ! $order->allocation_frozen && ! $order->originalFulfillmentChildren()->exists()
            && ! ParentFulfillmentReallocationService::requiresFreshIdentity($order)
            && ! in_array((string) $order->workflow_status, [...OrderManualHoldStatus::CODES, 'pending_allocation', 'out_of_stock'], true)
            && ! $order->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists()
            && $order->operationalMarkers()->where('marker', AllocationDispatchFence::MANUAL_TAKEOVER)->exists()
            && strtoupper((string) $s?->warehouse?->code) === 'US-LA'
            && $s->shipment_status === 'pending' && blank($s->tracking_number) && $s->shipped_at === null
            && $s->overseaReview?->status === 'approved' && (int) $s->overseaReview->reviewed_warehouse_id === (int) $s->warehouse_id
            && ! $order->shipmentAttempts()->where(fn ($q) => $q->whereNotNull('shipped_at')
                ->orWhereNotNull('tracking_number')->orWhereIn('shipment_status', ['shipped', 'completed']))->exists();
    }

    public function assertNoDuplicate(int $id): void
    {
        abort_if(DB::table('shipout_oms_readbacks')->where('order_id', $id)->where('reason_code', 'PROVIDER_DUPLICATE_ORDER')->exists()
            || DB::table('shipout_production_batch_items')->where('order_id', $id)->where('result_code', 'PROVIDER_DUPLICATE_ORDER')->exists(),
            409, 'SHIPOUT_RETRY_DUPLICATE_REVIEW_REQUIRED');
    }
}
