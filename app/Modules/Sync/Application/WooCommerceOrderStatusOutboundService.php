<?php

namespace App\Modules\Sync\Application;

use App\Modules\Orders\Application\WooCommerceStatus;
use App\Modules\Logistics\Application\ShipmentAggregateStatusService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingGateway;
use Illuminate\Contracts\Auth\Authenticatable;
use Throwable;

final class WooCommerceOrderStatusOutboundService
{
    public function __construct(
        private readonly WooCommerceTrackingGateway $gateway,
        private readonly SyncOutboxService $outbox,
        private readonly ShipmentAggregateStatusService $aggregateStatus,
        private readonly WooCommerceCompletionTrackingEvidence $completionTrackingEvidence,
    ) {}

    /** @return array<string,mixed> */
    public function pushOne(Order $order, bool $verifyRemote = false, ?Authenticatable $recoveryActor = null, bool $deferTrackingEvidence = false, ?string $expectedIntentKey = null): array
    {
        $apiPaused=app(\App\Modules\Shell\Application\WooApiCircuit::class)->paused();
        $aggregate = $this->aggregateStatus->reconcile($order);
        /** @var Order $root */
        $root = $aggregate['root'];
        if ($aggregate['protected'] ?? false) {
            return ['status' => 'conflict', 'aggregate' => $aggregate['aggregate'], 'reason' => 'protected_order_status'];
        }
        if ($aggregate['oversea_completion_unverified'] ?? false) {
            return ['status' => 'blocked_tracking_not_verified', 'aggregate' => $aggregate['aggregate'],
                'woo_status' => $aggregate['woo_status'], 'reason' => 'oversea_physical_or_review_proof_not_verified'];
        }
        $root->loadMissing('externalReferences');
        $sourceType = $root->source_type instanceof \BackedEnum ? $root->source_type->value : (string) $root->source_type;
        if ($sourceType !== 'woocommerce') {
            return ['status' => 'not_applicable', 'aggregate' => $aggregate['aggregate']];
        }

        $descriptor = $this->gateway->descriptor();
        if (! ($descriptor['configured'] ?? false)) {
            return ['status' => 'not_configured', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $aggregate['woo_status']];
        }
        $connectionKey = (string) $descriptor['connection_key'];
        $reference = $root->externalReferences->first(fn ($item) => $item->provider === 'woocommerce'
            && $item->connection_key === $connectionKey);
        if (! $reference || ! ctype_digit((string) $reference->reference)) {
            return ['status' => 'reference_missing', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $aggregate['woo_status']];
        }
        $providerOrderId = (int) $reference->reference;
        // Owner-approved manual completed override on a split parent must not
        // be rolled back to processing by later partial-shipment auto sync.
        $manualCompleted = $root->operationalMarkers()
            ->where('marker', 'woo_manual_force_completed')->exists();
        // A legacy override may have completed Woo while B/C were pending.
        // Never send Completed again while ERP has incomplete fulfillments,
        // and never silently revert historic Woo Completed to Processing.
        if ($manualCompleted && ! in_array((string) $aggregate['aggregate'], [
            'completed', 'partially_delivered', 'completed_delivered',
        ], true)) {
            return [
                'status' => 'blocked_unshipped_segments',
                'aggregate' => $aggregate['aggregate'],
                'woo_status' => null,
                'reason' => 'legacy_manual_override_has_unshipped_segments',
            ];
        }
        $wooStatus = (string) $aggregate['woo_status'];
        $needsEvidence = in_array($wooStatus, ['completed', WooCommerceStatus::DELIVERED], true);
        if ($needsEvidence && ! $deferTrackingEvidence && !$apiPaused) {
            $reason = $this->unverifiedTrackingReason($root, $providerOrderId);
            if ($reason !== null) {
                return ['status' => 'blocked_tracking_not_verified', 'aggregate' => $aggregate['aggregate'],
                    'woo_status' => $wooStatus, 'reason' => $reason];
            }
        }
        $fingerprint = hash('sha256', implode('|', [$connectionKey, $providerOrderId, $aggregate['aggregate'], $wooStatus, $aggregate['state_fingerprint']]));
        $intentKey = 'woo-order-status:'.$fingerprint;
        if ($expectedIntentKey !== null && ! hash_equals($expectedIntentKey, $intentKey)) {
            return ['status' => 'truth_changed'];
        }
        $record = $this->outbox->enqueue([
            'idempotency_key' => $intentKey,
            'operation' => 'woocommerce.order_status_outbound',
            'aggregate_type' => 'order',
            'aggregate_id' => (string) $root->getKey(),
            'provider_key' => 'woocommerce',
            'connection_key' => $connectionKey,
            'payload' => [
                'provider_order_id' => $providerOrderId,
                'root_order_id' => (int) $root->getKey(),
                'aggregate' => $aggregate['aggregate'],
                'woo_status' => $wooStatus,
                'state_fingerprint' => $aggregate['state_fingerprint'],
            ],
            'max_attempts' => 3,
        ]);

        if ($apiPaused) {
            return ['status'=>'retry_wait','aggregate'=>$aggregate['aggregate'],'woo_status'=>$wooStatus,'outbox'=>$record];
        }
        if ($recoveryActor !== null && $verifyRemote) {
            $record = $this->outbox->reopenWooFailure($record, $recoveryActor);
        }

        if ($record->status === SyncOutboxStatus::Completed) {
            if (! $verifyRemote) {
                return ['status' => 'completed', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $record];
            }

            // A completed Outbox proves the original write, not today's Woo
            // status. Explicit manual reconciliation must read and verify.
            try {
                $remote = $this->gateway->syncOrderStatus($providerOrderId, $wooStatus);
            } catch (WooCommerceOrderStatusUnsupportedException) {
                return ['status' => 'conflict', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $record];
            } catch (Throwable) {
                return ['status' => 'failed', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $record];
            }
            if (! ($remote['verified'] ?? false)) {
                return ['status' => 'failed', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $record];
            }

            return [
                'status' => 'completed', 'aggregate' => $aggregate['aggregate'],
                'woo_status' => $wooStatus, 'outbox' => $record,
                'verified_remote' => true, 'written' => (bool) ($remote['written'] ?? false),
            ];
        }
        if ($record->status === SyncOutboxStatus::Failed) {
            return ['status' => 'failed', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $record];
        }
        if ($record->status === SyncOutboxStatus::Processing) {
            return ['status' => 'processing', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $record];
        }
        if ($record->available_at?->isFuture()) {
            return ['status' => 'retry_wait', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $record];
        }

        $claimed = $this->outbox->claim($record->id);
        $lockToken = (string) $claimed->lock_token;
        if ($needsEvidence && $deferTrackingEvidence) {
            $reason = $this->unverifiedTrackingReason($root, $providerOrderId);
            if ($reason !== null) {
                $canRetry = (int) $claimed->attempts < (int) $claimed->max_attempts;
                $record = $canRetry
                    ? $this->outbox->retry($claimed->id, $lockToken, 'woo_tracking_evidence_pending', $reason)
                    : $this->outbox->fail($claimed->id, $lockToken, 'woo_tracking_evidence_pending', $reason);

                return ['status' => $canRetry ? 'retry_scheduled' : 'failed', 'aggregate' => $aggregate['aggregate'],
                    'woo_status' => $wooStatus, 'outbox' => $record, 'reason' => $reason];
            }
        }
        try {
            $remote = $this->gateway->syncOrderStatus($providerOrderId, $wooStatus);
        } catch (WooCommerceOrderStatusUnsupportedException $exception) {
            $failed = $this->outbox->fail($claimed->id, $lockToken, 'woocommerce_status_unsupported', $exception->getMessage());

            return ['status' => 'unsupported', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $failed];
        } catch (Throwable $exception) {
            if (\App\Modules\Shell\Application\ApiProtection::enforced() && \App\Modules\Shell\Application\WooApiCircuit::authenticationFailure($exception)) {
                return ['status'=>'retry_scheduled','outbox'=>$this->outbox->deferWooAuthentication($claimed->id,$lockToken),'aggregate'=>$aggregate['aggregate'],'woo_status'=>$wooStatus];
            }
            if ((int) $claimed->attempts < (int) $claimed->max_attempts) {
                $retry = $this->outbox->retry($claimed->id, $lockToken, 'woocommerce_status_write_failed', $exception->getMessage());

                return ['status' => 'retry_scheduled', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $retry];
            }
            $failed = $this->outbox->fail($claimed->id, $lockToken, 'woocommerce_status_write_failed', $exception->getMessage());

            return ['status' => 'failed', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $failed];
        }
        if (! ($remote['verified'] ?? false)) {
            $failed = $this->outbox->fail($claimed->id, $lockToken, 'woocommerce_status_verify_failed', 'WooCommerce status verification failed.');

            return ['status' => 'failed', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus, 'outbox' => $failed];
        }
        $completed = $this->outbox->complete($claimed->id, $lockToken);

        return [
            'status' => 'completed', 'aggregate' => $aggregate['aggregate'], 'woo_status' => $wooStatus,
            'written' => (bool) ($remote['written'] ?? false), 'outbox' => $completed,
        ];
    }

    private function unverifiedTrackingReason(Order $root, int $providerOrderId): ?string
    {
        try {
            $evidence = $this->completionTrackingEvidence->check($root, $providerOrderId);

            return $evidence['verified'] ? null : $evidence['reason'];
        } catch (Throwable) {
            return 'woo_tracking_inspection_failed';
        }
    }
}
