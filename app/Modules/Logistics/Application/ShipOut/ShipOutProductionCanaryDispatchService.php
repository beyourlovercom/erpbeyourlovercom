<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionCanaryOutboundTransport;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Privileged internal one-shot Canary service. No route, queue, scheduled
 * command, or Production binding exposes this class as an execution entry.
 *
 * The provider can create an outbound even when our response times out.
 * Attempt identity is durably reserved before POST and is NEVER retried.
 */
final class ShipOutProductionCanaryDispatchService
{
    public function __construct(
        private readonly ShipOutProductionCanaryPreflight $preflight,
        private readonly ShipOutProductionCanaryGate $gate,
        private readonly ShipOutProductionV1Gate $v1Gate,
        private readonly ShipOutProductionCanaryOutboundTransport $transport,
    ) {}

    /** @return array<string,mixed> */
    public function preview(int $erpOrderId, string $shipDate): array
    {
        return $this->preflight->preview($erpOrderId, $shipDate);
    }

    /** Preview one standard Production V1 order after Dede approval. */
    public function previewApproved(int $erpOrderId, string $shipDate): array
    {
        $prepared = $this->preflight->buildApproved($erpOrderId, $shipDate);

        // buildApproved already verifies the exact provider orderNo is absent.
        // Owner standard: never scan unrelated recipient or SKU history.
        return [
            ...$prepared['summary'],
            'history_risk' => ['status' => 'clear', 'code' => 'SHIPOUT_EXACT_REFERENCE_CLEAR', 'checked_orders' => 0, 'window_days' => 0],
            'ready' => true,
        ];
    }

    /** @return array{status:string,provider_order_id:?string,result_code:string} */
    public function dispatchApprovedOrder(
        int $erpOrderId,
        string $shipDate,
        string $expectedPayloadHash,
        string $typedConfirmation,
        ?Authenticatable $operator = null,
    ): array {
        return $this->dispatchScoped($erpOrderId, $shipDate, $expectedPayloadHash, $typedConfirmation, true, $operator);
    }

    /** @return array{status:string,provider_order_id:?string,result_code:string} */
    public function dispatchOne(
        int $erpOrderId,
        string $shipDate,
        string $expectedPayloadHash,
        string $typedConfirmation,
    ): array {
        return $this->dispatchScoped($erpOrderId, $shipDate, $expectedPayloadHash, $typedConfirmation, false);
    }

    /** @return array{status:string,provider_order_id:?string,result_code:string} */
    private function dispatchScoped(
        int $erpOrderId,
        string $shipDate,
        string $expectedPayloadHash,
        string $typedConfirmation,
        bool $v1,
        ?Authenticatable $operator = null,
    ): array {
        // Fresh signed stock and provider duplicate GETs on every attempt.
        $preflight = $v1
            ? $this->preflight->buildApproved($erpOrderId, $shipDate)
            : $this->preflight->build($erpOrderId, $shipDate);
        $summary = $preflight['summary'];
        $payload = $preflight['payload'];

        $args = [
            $erpOrderId, $summary['order_no'], $summary['warehouse_id'],
            $expectedPayloadHash, $summary['payload_hash'], $typedConfirmation,
        ];
        if ($v1) {
            $this->v1Gate->assertExecutionAuthorized(...[...$args, $operator]);
            // Bound across manual submits and queued batch submits; fail before ledger reservation.
            app(ShipOutProductionOutboundPacer::class)->claim();
        } else {
            $this->gate->assertExecutionAuthorized(...$args);
        }

        // Fresh build/buildApproved already performed signed exact orderNo lookup.
        // The durable unique attempt still prevents an ambiguous POST retry.
        // A once-per-order and once-per-warehouse-reference durable lock.
        // Never hold a DB transaction open across network I/O.
        try {
            $inserted = DB::transaction(function () use ($erpOrderId, $summary, $preflight) {
                $locked = AllocationDispatchFence::lock($erpOrderId, $preflight['allocation_revision']);
                app(WarehouseOrderReference::class)
                    ->reserveWarehouse($locked, $summary['order_no']);

                return DB::table('shipout_dispatch_attempts')->insertOrIgnore([
                    'order_id' => $erpOrderId,
                    'order_no' => $summary['order_no'],
                    'provider_warehouse_id' => $summary['warehouse_id'],
                    'payload_hash' => $summary['payload_hash'],
                    'status' => 'in_flight',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (\DomainException $e) {
            throw new RuntimeException('SHIPOUT_ORDER_REFERENCE_INVALID', 0, $e);
        } catch (\Throwable) {
            throw new RuntimeException('SHIPOUT_R10_ATTEMPT_LEDGER_UNAVAILABLE');
        }
        if ($inserted !== 1) {
            throw new RuntimeException('SHIPOUT_R10_DUPLICATE_ATTEMPT_BLOCKED');
        }

        try {
            $result = $v1
                ? $this->transport->submitV1(
                    $erpOrderId, $payload, $expectedPayloadHash, $typedConfirmation, $operator
                )
                : $this->transport->submitOne(
                    $erpOrderId, $payload, $expectedPayloadHash, $typedConfirmation
                );
        } catch (\Throwable) {
            // The request may have reached the provider even if timeout or
            // response parsing failed. Keep the unique attempt even if the DB
            // becomes unavailable while marking it uncertain; never retry.
            try {
                DB::table('shipout_dispatch_attempts')
                    ->where('order_id', $erpOrderId)->where('order_no', $summary['order_no'])->where('active_slot', 1)
                    ->whereIn('status', ['in_flight', 'sent_once'])
                    ->update([
                        'status' => 'uncertain',
                        'result_code' => 'MANUAL_PROVIDER_RECONCILIATION_REQUIRED',
                        'updated_at' => now(),
                    ]);
            } catch (\Throwable) {
                // Keep the original, durable in_flight/sent_once lock.
            }
            throw new RuntimeException('SHIPOUT_R10_SUBMISSION_OUTCOME_UNKNOWN');
        }

        try {
            $updated = DB::table('shipout_dispatch_attempts')
                ->where('order_id', $erpOrderId)->where('order_no', $summary['order_no'])->where('active_slot', 1)->where('status', 'sent_once')
                ->update([
                    'status' => $result['status'],
                    'provider_order_id' => $result['provider_order_id'],
                    'result_code' => $result['result_code'],
                    'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                throw new RuntimeException('SHIPOUT_R10_RESULT_RECORD_UNCERTAIN');
            }
        } catch (\Throwable) {
            // Already sent at most once. Ledger remains persisted and blocked.
            throw new RuntimeException('SHIPOUT_R10_RESULT_RECORD_UNCERTAIN');
        }

        // Only a response acknowledgement or explicit rejection, never a
        // tracking write or status change to ERP/Woo/AfterShip.
        return $result;
    }
}
