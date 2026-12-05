<?php

namespace App\Modules\Logistics\Application\ShipOut;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * R12 OMS evidence: signed provider GET only, sanitized immutable transition evidence with bounded repeat counters.
 * Never changes the original ACK, shipment status or Tracking; never sends.
 */
final class ShipOutProductionOmsReadbackService
{
    public function __construct(private readonly ShipOutProductionCanaryReconcileService $reconcile) {}

    /** @return array<string,mixed> */
    public function inspectAndRecord(int $orderId, ?int $expectedAttemptId = null): array
    {
        $expected = $expectedAttemptId ?? ShipOutAttemptLedger::active($orderId)->value('id');
        try {
            return $this->recordResult($orderId, $this->reconcile->inspect($orderId, $expected === null ? null : (int) $expected));
        } catch (\Throwable $error) {
            $this->recordUnavailable($orderId, $expected === null ? null : (int) $expected);
            throw $error;
        }
    }

    /** @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    public function recordResult(int $orderId, array $result): array
    {
        return DB::transaction(fn () => $this->recordLocked($orderId, $result));
    }

    private function recordLocked(int $orderId, array $result): array
    {
        if (($result['attempt_status'] ?? null) === 'never_submitted') {
            return $result; // Cannot silently create evidence for an unrelated order.
        }
        if (isset($result['order_id']) && (int) $result['order_id'] !== $orderId) {
            throw new RuntimeException('SHIPOUT_R12_OMS_ORDER_ID_MISMATCH');
        }
        $query = DB::table('shipout_dispatch_attempts')->where('order_id', $orderId)
            ->where('provider_warehouse_id', ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID);
        if (isset($result['dispatch_attempt_id'])) {
            $query->where('id', (int) $result['dispatch_attempt_id']);
        } else {
            $query->where('active_slot', 1);
        }
        $attempt = $query->lockForUpdate()->first(['id', 'provider_order_id', 'active_slot']);
        if (! $attempt) {
            throw new RuntimeException('SHIPOUT_R12_ORIGINAL_ATTEMPT_REQUIRED');
        }
        $providerId = trim((string) ($result['provider_order_id'] ?? ''));
        if (filled($attempt->provider_order_id) && filled($providerId)
            && ! hash_equals((string) $attempt->provider_order_id, $providerId)) {
            throw new RuntimeException('SHIPOUT_R12_OMS_ID_MISMATCH');
        }
        $previous = ShipOutAttemptLedger::readbacks($orderId, $attempt)
            ->orderByDesc('id')->lockForUpdate()->first();
        if ($previous && $previous->provider_order_id && $providerId !== (string) $previous->provider_order_id) {
            throw new RuntimeException('SHIPOUT_R12_OMS_ID_MISMATCH');
        }

        $reconciliation = (string) ($result['reconciliation'] ?? '');
        $status = $result['provider_status'] ?? null;
        $state = 'unverified';
        $reason = null;
        if ($reconciliation === 'PROVIDER_CANCELLED_OR_ABORTED_MANUAL_REVIEW') {
            $state = 'cancelled';
            $candidate = (string) ($result['provider_failure_code'] ?? '');
            $reason = in_array($candidate, ShipOutFailureReason::CANCEL_CODES, true) ? $candidate : 'PROVIDER_CANCELLED_OTHER';
        } elseif ($reconciliation === 'ORDER_VISIBLE_MANUAL_REVIEW_ONLY' && is_int($status)) {
            // Official ShipOut OpenAPI /JSON/order.json OpenOrderListVO.status:
            // 2 Awaiting Fulfillment, 3 Being Fulfilled, 4 Shipped,
            // 6 Cancelled, 10 Submitting, 11 Aborted (v2).
            // The provider's Shipped does NOT auto-confirm ERP/Tracking/Woo.
            if ($status === 2) {
                $state = 'warehouse_awaiting';
            } elseif ($status === 4) {
                $state = 'provider_shipped';
            } elseif (in_array($status, [0, 1, 10], true)) {
                $state = 'pending';
            } elseif ($status === 3) {
                // Two independent signed GETs >=120 seconds apart prove
                // continuous visibility, NOT physical outbound fulfillment.
                $verifiedAgain = $previous
                    && in_array((string) $previous->state, ['visible', 'confirmed'], true)
                    && $providerId !== ''
                    && (string) $previous->provider_order_id === $providerId
                    && ((string) $previous->state === 'confirmed'
                        || Carbon::parse($previous->checked_at)->lte(now()->subSeconds(120)));
                $state = $verifiedAgain ? 'confirmed' : 'visible';
            } else {
                $state = 'unverified';
                $reason = 'OMS_READBACK_UNRECOGNIZED_STATUS';
            }
        } elseif ($reconciliation === 'NOT_YET_VISIBLE_MANUAL_REVIEW') {
            $state = 'pending';
        }
        // Never reinstate a provider-cancelled order as valid via readback
        // oscillation. Operator must reconcile the original OMS manually.
        if ($previous && (string) $previous->state === 'cancelled') {
            $state = 'cancelled';
            $reason = $reason ?: ((string) ($previous->reason_code ?? '') ?: 'PROVIDER_CANCELLED_OTHER');
        }

        $same = $previous && (int) $previous->dispatch_attempt_id === (int) $attempt->id
            && $providerId !== '' && $previous->provider_order_id === $providerId
            && is_int($status) && $previous->provider_status !== null && (int) $previous->provider_status === $status
            && $previous->state === $state && $previous->reason_code === $reason
            && in_array($state, ['confirmed', 'warehouse_awaiting', 'provider_shipped', 'cancelled'], true);
        if ($same) {
            DB::table('shipout_oms_readbacks')->where('id', $previous->id)->update([
                'last_observed_at' => now(),
                'observation_count' => DB::raw('observation_count + 1'),
            ]);
        } else {
            DB::table('shipout_oms_readbacks')->insert([
                'order_id' => $orderId,
                'dispatch_attempt_id' => $attempt->id,
                'provider_order_id' => $providerId ?: null,
                'provider_status' => is_int($status) ? $status : null,
                'state' => $state,
                'reason_code' => $reason,
                'checked_at' => now(),
                'created_at' => now(),
            ]);
        }
        // A late cancellation can arrive AFTER the two-read batch completed.
        // Keep historical batch results aligned with the actual exception
        // queue, without modifying the immutable POST or shipment/Tracking.
        $this->quarantineCompletedBatchIfLaterException($orderId, (string) $attempt->provider_order_id, $state, $reason);
        if ($reason === null && in_array($state, ['confirmed', 'warehouse_awaiting', 'provider_shipped'], true)) {
            $this->recoverTemporaryReadback($orderId, $providerId);
        }

        return $result + [
            'oms_persisted_state' => $state,
            'dispatch_attempt_id' => (int) $attempt->id,
            'active_attempt' => ShipOutAttemptLedger::active($orderId)->where('id', $attempt->id)->exists(),
            'oms_checked_at' => now()->toIso8601String(),
        ];
    }

    private function quarantineCompletedBatchIfLaterException(
        int $orderId, string $providerId, string $state, ?string $reason
    ): void {
        if ($providerId === '' || ! in_array($state, ['cancelled', 'unverified'], true)) {
            return;
        }

        $itemStatus = $state === 'cancelled' ? 'provider_cancelled' : 'needs_review';
        $resultCode = $state === 'cancelled'
            ? ($reason ?: 'PROVIDER_CANCELLED_OTHER')
            : 'OMS_READBACK_UNAVAILABLE_MANUAL_CHECK';
        $affected = DB::table('shipout_production_batch_items')
            ->where('order_id', $orderId)->where('provider_order_id', $providerId)
            ->whereIn('status', $state === 'cancelled' ? ['oms_visible', 'provider_cancelled'] : ['oms_visible'])
            ->update([
                'status' => $itemStatus,
                'result_code' => $resultCode,
                'updated_at' => now(),
            ]);

        if ($affected > 0) {
            DB::table('shipout_production_batches')
                ->whereIn('id', DB::table('shipout_production_batch_items')
                    ->where('order_id', $orderId)->where('provider_order_id', $providerId)
                    ->where('status', $itemStatus)->select('batch_id'))
                ->where('status', 'completed')
                ->update(['status' => 'completed_partial', 'updated_at' => now()]);
        }
    }

    private function recoverTemporaryReadback(int $orderId, string $providerId): void
    {
        if ($providerId === '') {
            return;
        }
        DB::transaction(function () use ($orderId, $providerId): void {
            $attempt = ShipOutAttemptLedger::active()->where('order_id', $orderId)
                ->where('provider_warehouse_id', ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID)
                ->where('status', 'acknowledged')->where('provider_order_id', $providerId)->lockForUpdate()->first();
            $latest = $attempt ? ShipOutAttemptLedger::readbacks($orderId, $attempt)->latest('id')->first() : null;
            if (! $attempt || ! $latest || $latest->provider_order_id !== $providerId
                || ! in_array($latest->state, ['confirmed', 'warehouse_awaiting', 'provider_shipped'], true)
                || $latest->reason_code !== null) {
                return;
            }
            $items = DB::table('shipout_production_batch_items')->where('order_id', $orderId)
                ->where('provider_order_id', $providerId)->where('status', 'needs_review')
                ->where('result_code', ShipOutProductionDispatchState::TEMPORARY_READBACK_ERROR)
                ->lockForUpdate()->get(['id', 'batch_id']);
            foreach ($items as $item) {
                DB::table('shipout_production_batch_items')->where('id', $item->id)->update([
                    'status' => 'oms_visible', 'result_code' => 'OMS_VISIBLE_PENDING_REAL_FULFILLMENT',
                    'updated_at' => now(),
                ]);
                if (! DB::table('shipout_production_batch_items')->where('batch_id', $item->batch_id)
                    ->whereNotIn('status', ['oms_visible', 'simulated'])->exists()) {
                    DB::table('shipout_production_batches')->where('id', $item->batch_id)
                        ->where('status', 'completed_partial')->update(['status' => 'completed', 'updated_at' => now()]);
                }
            }
        });
    }

    private function recordUnavailable(int $orderId, ?int $expected): void
    {
        try {
            $attempt = ShipOutAttemptLedger::active()
                ->where('order_id', $orderId)
                ->where('provider_warehouse_id', ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID)
                ->first(['id', 'provider_order_id']);
            if (! $attempt || (int) $attempt->id !== $expected) {
                return;
            }
            $prior = ShipOutAttemptLedger::readbacks($orderId, $attempt)
                ->orderByDesc('id')->first(['state', 'reason_code']);
            $cancelled = (string) ($prior->state ?? '') === 'cancelled';
            $state = $cancelled ? 'cancelled' : 'unverified';
            $reason = $cancelled
                ? ($prior->reason_code ?: 'PROVIDER_CANCELLED_OTHER')
                : 'OMS_READBACK_UNAVAILABLE_MANUAL_CHECK';
            DB::table('shipout_oms_readbacks')->insert([
                'order_id' => $orderId,
                'dispatch_attempt_id' => $attempt->id,
                'provider_order_id' => $attempt->provider_order_id ?: null,
                'provider_status' => null,
                'state' => $state,
                'reason_code' => $reason,
                'checked_at' => now(),
                'created_at' => now(),
            ]);
            $this->quarantineCompletedBatchIfLaterException($orderId, (string) $attempt->provider_order_id, $state, $reason);
        } catch (\Throwable) {
            // Never replace the original provider exception or leak credentials.
        }
    }
}
