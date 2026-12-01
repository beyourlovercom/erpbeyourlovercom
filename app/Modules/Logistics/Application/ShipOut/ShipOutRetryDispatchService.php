<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionCanaryOutboundTransport;
use App\Modules\Orders\Infrastructure\Models\Order;
use Carbon\Carbon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Explicit operator retry lane. Never callable by an automatic batch worker. */
final class ShipOutRetryDispatchService
{
    public function __construct(
        private readonly ShipOutRetryPreparation $preparation,
        private readonly ShipOutProductionCanaryPreflight $preflight,
        private readonly ShipOutProductionV1Gate $gate,
        private readonly ShipOutProductionV1OperatorAccess $access,
        private readonly ShipOutProductionCanaryOutboundTransport $transport,
        private readonly AuditRecorder $audit,
    ) {}

    public static function enabledFor(int $id): bool
    {
        return app()->environment('production')
            && (bool) config('shipout.production_retry_enabled', false)
            && (bool) config('shipout.production_retry_contract_verified', false)
            && $id > 0 && $id === (int) config('shipout.production_retry_canary_order_id', 0)
            && (int) config('shipout.production_v1_min_order_id', 0) > 0
            && $id >= (int) config('shipout.production_v1_min_order_id', 0)
            && (bool) config('shipout.production_read_enabled', false)
            && (bool) config('shipout.production_dispatch_enabled', false)
            && (bool) config('shipout.production_v1_read_enabled', false)
            && (bool) config('shipout.production_v1_dispatch_enabled', false)
            && (bool) config('shipout.production_v1_owner_approved', false);
    }

    public static function confirmation(int $orderId, int $priorAttemptId): string
    {
        return 'RETRY_SHIPOUT_ORDER_'.$orderId.'_'.$priorAttemptId;
    }

    private function assertEnabled(int $id, Authenticatable $actor): void
    {
        if (! self::enabledFor($id)) {
            throw new RuntimeException('SHIPOUT_RETRY_EXECUTION_DISABLED');
        }
        if (! $this->access->allows($actor)) {
            throw new RuntimeException('SHIPOUT_V1_OPERATOR_DENIED');
        }
    }

    public function preview(Order $order, string $providerId, int $revision, string $shipDate, Authenticatable $actor): array
    {
        $this->assertEnabled((int) $order->id, $actor);
        $prepared = $this->preparation->prepare($order, $providerId, $actor, $revision);
        $preflight = $this->preflight->buildRetry((int) $order->id, $shipDate, $prepared);

        return $preflight['summary'] + [
            'prior_attempt_id' => $prepared['prior_attempt_id'],
            'prior_provider_order_id' => $providerId,
            'ship_date' => $shipDate,
            'confirmation' => self::confirmation((int) $order->id, $prepared['prior_attempt_id']),
            'provider_post' => false,
        ];
    }

    public function dispatch(Order $order, string $providerId, int $revision, string $shipDate, int $priorId,
        string $expectedHash, string $confirmation, Authenticatable $actor): array
    {
        $id = (int) $order->id;
        $this->assertEnabled($id, $actor);
        if (! hash_equals(self::confirmation($id, $priorId), $confirmation)) {
            throw new RuntimeException('SHIPOUT_V1_CONFIRMATION_MISMATCH');
        }
        // Never repeat a prior claim, even if the previous HTTP outcome was unknown.
        if (! ShipOutAttemptLedger::active($id)->where('id', $priorId)->where('status', 'acknowledged')
            ->where('provider_order_id', $providerId)->exists()) {
            throw new RuntimeException('SHIPOUT_RETRY_ATTEMPT_STALE');
        }
        $prepared = $this->preparation->prepare($order, $providerId, $actor, $revision);
        if ($prepared['prior_attempt_id'] !== $priorId) {
            throw new RuntimeException('SHIPOUT_RETRY_ATTEMPT_STALE');
        }
        $preflight = $this->preflight->buildRetry($id, $shipDate, $prepared);
        $summary = $preflight['summary'];
        $ref = $summary['order_no'];
        $legacyConfirmation = 'SUBMIT_SHIPOUT_ORDER_'.$id;
        $this->gate->assertExecutionAuthorized($id, $ref, $summary['warehouse_id'], $expectedHash,
            $summary['payload_hash'], $legacyConfirmation, $actor);
        app(ShipOutProductionOutboundPacer::class)->claim();

        $attemptId = DB::transaction(function () use ($id, $priorId, $providerId, $ref, $summary, $preflight, $actor) {
            $locked = Order::query()->eligibleForOperations()->whereKey($id)->lockForUpdate()->firstOrFail();
            $s = $locked->shipment()->lockForUpdate()->firstOrFail();
            $locked->setRelation('shipment', $s);
            if (AllocationDispatchFence::revision($locked) !== $preflight['allocation_revision']
                || ! $this->preparation->eligible($locked)) {
                throw new RuntimeException('SHIPOUT_RETRY_ATTEMPT_STALE');
            }
            $old = ShipOutAttemptLedger::active($id)->lockForUpdate()->first();
            $prep = DB::table('shipout_retry_preparations')->where('prior_attempt_id', $priorId)->lockForUpdate()->first();
            if (! $old || (int) $old->id !== $priorId || $old->status !== 'acknowledged'
                || (string) $old->provider_order_id !== $providerId || ! $prep
                || (int) $prep->order_id !== $id || $prep->provider_order_no !== $ref
                || (int) $prep->operator_id !== (int) $actor->getAuthIdentifier()
                || (int) $prep->workflow_revision !== (int) $locked->workflow_revision
                || (int) $prep->routing_revision !== (int) $locked->routing_revision
                || Carbon::parse($prep->verified_at)->lt(now()->subMinutes(2))) {
                throw new RuntimeException('SHIPOUT_RETRY_ATTEMPT_STALE');
            }
            $this->preparation->assertNoDuplicate($id);
            if (DB::table('shipout_dispatch_attempts')->where('order_no', $ref)->orWhere('retry_of_attempt_id', $priorId)->exists()) {
                throw new RuntimeException('SHIPOUT_RETRY_ATTEMPT_STALE');
            }
            $now = now();
            $changed = ShipOutAttemptLedger::active($id)->where('id', $priorId)->update(['active_slot' => null, 'superseded_at' => $now]);
            if ($changed !== 1) {
                throw new RuntimeException('SHIPOUT_RETRY_ATTEMPT_STALE');
            }
            $new = DB::table('shipout_dispatch_attempts')->insertGetId([
                'order_id' => $id, 'order_no' => $ref, 'provider_warehouse_id' => $summary['warehouse_id'],
                'payload_hash' => $summary['payload_hash'], 'status' => 'in_flight',
                'active_slot' => 1, 'retry_of_attempt_id' => $priorId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            // The explicit retry re-enters provider fulfillment. Preserve the
            // takeover actor/time in audit before removing the operational flag.
            $takeover = $locked->operationalMarkers()->where('marker', AllocationDispatchFence::MANUAL_TAKEOVER)->first();
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'logistics.shipout_manual_retry_claimed',
                Order::class, $id, ['attempt_id' => $priorId, 'takeover_by' => $takeover?->marked_by,
                    'takeover_at' => (string) $takeover?->marked_at], ['attempt_id' => $new, 'provider_order_no' => $ref],
                'operator_confirmed_retry_same_business_order');
            $locked->operationalMarkers()->where('marker', AllocationDispatchFence::MANUAL_TAKEOVER)->delete();

            return (int) $new;
        });

        try {
            $this->assertEnabled($id, $actor);
            $result = $this->transport->submitV1($id, $preflight['payload'], $expectedHash, $legacyConfirmation, $actor);
            if (filled($result['provider_order_id']) && DB::table('shipout_dispatch_attempts')
                ->where('provider_warehouse_id', $summary['warehouse_id'])
                ->where('provider_order_id', $result['provider_order_id'])->where('id', '!=', $attemptId)->exists()) {
                throw new RuntimeException('SHIPOUT_RETRY_PROVIDER_ID_COLLISION');
            }
            if (ShipOutAttemptLedger::active($id)->where('id', $attemptId)->where('status', 'sent_once')->update([
                'status' => $result['status'], 'provider_order_id' => $result['provider_order_id'],
                'result_code' => $result['result_code'], 'updated_at' => now(),
            ]) !== 1) {
                throw new RuntimeException('SHIPOUT_R10_RESULT_RECORD_UNCERTAIN');
            }
        } catch (\Throwable $error) {
            // An uncertain attempt remains the unique active row; never release it for retry.
            try {
                ShipOutAttemptLedger::active($id)->where('id', $attemptId)->whereIn('status', ['in_flight', 'sent_once'])
                    ->update(['status' => 'uncertain', 'result_code' => $error->getMessage() === 'SHIPOUT_RETRY_PROVIDER_ID_COLLISION'
                        ? 'SHIPOUT_RETRY_PROVIDER_ID_COLLISION' : 'MANUAL_PROVIDER_RECONCILIATION_REQUIRED', 'updated_at' => now()]);
            } catch (\Throwable) {
            }
            throw new RuntimeException('SHIPOUT_R10_SUBMISSION_OUTCOME_UNKNOWN');
        }

        return $result + ['order_id' => $id, 'dispatch_attempt_id' => $attemptId, 'provider_order_no' => $ref,
            'erp_shipment_unchanged' => true, 'woo_unchanged' => true];
    }
}
