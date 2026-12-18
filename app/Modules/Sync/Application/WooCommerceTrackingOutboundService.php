<?php

namespace App\Modules\Sync\Application;

use App\Modules\Logistics\Application\AfterShipCarrierCatalog;
use App\Modules\Logistics\Application\OverseaShipmentCompletion;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingGateway;
use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class WooCommerceTrackingOutboundService
{
    public function __construct(
        private readonly WooCommerceTrackingGateway $gateway,
        private readonly SyncOutboxService $outbox,
        private readonly ManualSyncService $manualSync,
        private readonly WooCommerceOrderStatusOutboundService $orderStatusOutbound,
    ) {}

    /**
     * Persist a deduplicated Tracking intent for the existing 30-minute Sync OS
     * scheduler. Does not claim the intent or perform any WooCommerce HTTP call.
     * This also covers older Shipment IDs below the scheduler discovery baseline.
     *
     * @return array{status:string,outbox:Model}
     */
    public function enqueueForPeriodicSync(Model $order): array
    {
        $prepared = $this->prepare($order);
        $record = $this->outbox->enqueue($prepared['intent']);

        return ['status' => $record->status instanceof \BackedEnum
            ? $record->status->value : (string) $record->status, 'outbox' => $record];
    }

    /** @return array<string,mixed> */
    public function pushOne(Model $order, ?Authenticatable $actor, bool $verifyRemote = false, bool $syncOrderStatus = true, bool $allowLegacyTrackingContract = false, bool $recoverFailure = false): array
    {
        $prepared = $this->prepare($order);
        if (app(\App\Modules\Shell\Application\WooApiCircuit::class)->paused()) {
            $record=$this->outbox->enqueue($prepared['intent'],$allowLegacyTrackingContract);
            return ['status'=>'retry_wait','outbox'=>$record];
        }
        $deferStatusEvidence = ! $verifyRemote && config('tracking_sync_v2.oversea_immediate_enabled', false)
            && in_array(strtoupper((string) $order->shipment?->warehouse?->code), ['US-LA', 'US-NY', 'US-SM', 'DE', 'CA'], true);
        if ($recoverFailure && (! $actor || ! $verifyRemote)) {
            throw new DomainException('异常恢复需要人工授权和官网回读。');
        }
        if ($allowLegacyTrackingContract || $recoverFailure) {
            // Manual operator action: verify remote status before any Woo write.
            // The scheduler never opts into this legacy reconciliation.
            if (! $verifyRemote) {
                throw new DomainException('历史同步任务只能人工执行并验证官网回执。');
            }
            $remoteStatus = $this->gateway->inspectOrderStatus($prepared['provider_order_id']);
            if ($remoteStatus === '' || in_array($remoteStatus, ['cancelled', 'refunded', 'failed', 'on-hold', 'trash'], true)) {
                return ['status' => 'conflict'];
            }
        }
        $record = $this->outbox->enqueue($prepared['intent'], $allowLegacyTrackingContract);
        if ($recoverFailure) {
            $record = $this->outbox->reopenWooFailure($record, $actor);
        }

        if ($record->status === SyncOutboxStatus::Completed) {
            if ($verifyRemote) {
                // Only explicit manual selections take this readback path.
                // Refuse to resurrect refunded/cancelled/failed Woo orders.
                try {
                    $remoteStatus = $this->gateway->inspectOrderStatus($prepared['provider_order_id']);
                    if (in_array($remoteStatus, ['cancelled', 'refunded', 'failed', 'on-hold', 'trash'], true)) {
                        return ['status' => 'conflict', 'outbox' => $record];
                    }
                    $remoteTracking = WooOrderPackageTrackingWriter::write(
                        $this->gateway,
                        $prepared['provider_order_id'],
                        $prepared['provider_slug'],
                        $prepared['tracking_number'],
                        $prepared['ship_date'],
                        $prepared['line_items'],
                    );
                    if (! ($remoteTracking['verified'] ?? false)) {
                        return ['status' => 'failed', 'outbox' => $record];
                    }
                    $this->forgetRemoteTrackingSnapshot($prepared['provider_order_id']);
                } catch (WooCommerceTrackingConflictException) {
                    return ['status' => 'conflict', 'outbox' => $record];
                } catch (Throwable) {
                    return ['status' => 'failed', 'outbox' => $record];
                }

                $statusSync = $syncOrderStatus
                    ? $this->orderStatusOutbound->pushOne($order, verifyRemote: true, recoveryActor: $recoverFailure ? $actor : null)
                    : ['status' => 'skipped'];
                if ($syncOrderStatus && ($statusSync['status'] ?? '') !== 'completed') {
                    return ['status' => ($statusSync['status'] ?? '') === 'conflict' ? 'conflict' : 'failed', 'outbox' => $record];
                }
                $this->manualSync->completeFromAutomaticTracking(
                    $order,
                    $actor,
                    $syncOrderStatus ? 'WooCommerce tracking and status explicitly re-verified.' : 'AfterShip tracking explicitly re-verified.',
                );

                return [
                    'status' => 'completed',
                    'written' => (bool) ($remoteTracking['written'] ?? false),
                    'remote_tracking_verified' => true,
                    'remote_status_verified' => $syncOrderStatus,
                    'remote_status_written' => $syncOrderStatus && (bool) ($statusSync['written'] ?? false),
                    'order_status_sync' => 'completed',
                    'aggregate' => $statusSync['aggregate'] ?? null,
                    'woo_status' => $statusSync['woo_status'] ?? null,
                    'outbox' => $record,
                ];
            }
            $this->manualSync->completeFromAutomaticTracking($order, $actor, 'WooCommerce tracking outbound already verified.');
            $statusSync = $syncOrderStatus
                ? $this->orderStatusOutbound->pushOne($order, deferTrackingEvidence: $deferStatusEvidence)
                : ['status' => 'skipped'];

            return [
                'status' => 'completed',
                'order_status_sync' => $statusSync['status'] ?? null,
                'aggregate' => $statusSync['aggregate'] ?? null,
                'woo_status' => $statusSync['woo_status'] ?? null,
                'outbox' => $record,
            ];
        }

        if ($record->status === SyncOutboxStatus::Failed || $record->last_error_code === 'legacy_timezone_hold') {
            return ['status' => 'failed', 'outbox' => $record];
        }

        if ($record->status === SyncOutboxStatus::Processing) {
            return ['status' => 'processing', 'outbox' => $record];
        }

        if ($record->available_at?->isFuture()) {
            return [
                'status' => 'retry_wait',
                'outbox' => $record,
                'available_at' => $record->available_at->toIso8601String(),
            ];
        }

        $claimed = $this->outbox->claim($record->id);
        $lockToken = (string) $claimed->lock_token;

        try {
            $remote = WooOrderPackageTrackingWriter::write(
                $this->gateway,
                $prepared['provider_order_id'],
                $prepared['provider_slug'],
                $prepared['tracking_number'],
                $prepared['ship_date'],
                $prepared['line_items'],
            );
        } catch (WooCommerceTrackingConflictException $exception) {
            $failed = $this->outbox->fail(
                $claimed->id,
                $lockToken,
                'remote_tracking_conflict',
                $exception->getMessage(),
            );

            return ['status' => 'conflict', 'outbox' => $failed];
        } catch (Throwable $exception) {
            if (\App\Modules\Shell\Application\ApiProtection::enforced() && \App\Modules\Shell\Application\WooApiCircuit::authenticationFailure($exception)) {
                return ['status'=>'retry_scheduled','outbox'=>$this->outbox->deferWooAuthentication($claimed->id,$lockToken)];
            }
            if ((int) $claimed->attempts < (int) $claimed->max_attempts) {
                $retry = $this->outbox->retry(
                    $claimed->id,
                    $lockToken,
                    'woocommerce_tracking_write_failed',
                    $exception->getMessage(),
                );

                return [
                    'status' => 'retry_scheduled',
                    'outbox' => $retry,
                    'available_at' => $retry->available_at?->toIso8601String(),
                ];
            }

            $failed = $this->outbox->fail(
                $claimed->id,
                $lockToken,
                'woocommerce_tracking_write_failed',
                $exception->getMessage(),
            );

            return ['status' => 'failed', 'outbox' => $failed];
        }

        if (! ($remote['verified'] ?? false)) {
            $failed = $this->outbox->fail(
                $claimed->id,
                $lockToken,
                'woocommerce_tracking_verify_failed',
                'WooCommerce tracking verification failed.',
            );

            return ['status' => 'failed', 'outbox' => $failed];
        }

        $this->forgetRemoteTrackingSnapshot($prepared['provider_order_id']);
        $completed = $this->outbox->complete($claimed->id, $lockToken);
        $this->manualSync->completeFromAutomaticTracking($order, $actor, 'WooCommerce tracking outbound verified.');
        $statusSync = $syncOrderStatus
            ? $this->orderStatusOutbound->pushOne($order, verifyRemote: $verifyRemote, recoveryActor: $recoverFailure ? $actor : null, deferTrackingEvidence: $deferStatusEvidence)
            : ['status' => 'skipped'];
        if ($syncOrderStatus && $verifyRemote && ($statusSync['status'] ?? '') !== 'completed') {
            return [
                'status' => ($statusSync['status'] ?? '') === 'conflict' ? 'conflict' : 'failed',
                'outbox' => $completed,
                'order_status_sync' => $statusSync['status'] ?? 'failed',
                'written' => (bool) ($remote['written'] ?? false),
            ];
        }

        return [
            'status' => 'completed',
            'written' => (bool) ($remote['written'] ?? false),
            'package_count' => (int) ($remote['package_count'] ?? 0),
            'order_status_sync' => $statusSync['status'] ?? null,
            'aggregate' => $statusSync['aggregate'] ?? null,
            'woo_status' => $statusSync['woo_status'] ?? null,
            'outbox' => $completed,
        ];
    }

    /** @return array<string,mixed> */
    public function describeOrder(Model $order): array
    {
        return $this->prepare($order);
    }

    /** @return array<string,mixed> */
    private function prepare(Model $order): array
    {
        $order->loadMissing(['shipment', 'items', 'externalReferences', 'manualSync', 'fulfillmentParent.externalReferences']);
        $root = $order->fulfillment_parent_id ? $order->fulfillmentParent : $order;
        if (! $root) {
            throw new DomainException('衍生履约订单缺少根客户订单。');
        }

        $sourceType = $root->source_type instanceof \BackedEnum
            ? $root->source_type->value
            : (string) $root->source_type;
        if ($sourceType !== 'woocommerce') {
            throw new DomainException('只有 WooCommerce 来源订单可以自动写回 Tracking。');
        }

        $shipment = $order->shipment;
        if (OverseaShipmentCompletion::enabled() && $order instanceof Order && $root instanceof Order
            && OverseaShipmentCompletion::hasOverseaShipment($order)
            && (OverseaShipmentCompletion::protected($order) || OverseaShipmentCompletion::protected($root))) {
            throw new DomainException('受保护的海外订单不得写回 Tracking。');
        }
        if (! $shipment || $shipment->shipment_status !== 'shipped') {
            throw new DomainException('订单尚未完成发货，不能写回 Tracking。');
        }

        $trackingNumber = trim((string) $shipment->tracking_number);
        $carrier = trim((string) $shipment->carrier);
        if ($trackingNumber === '' || $carrier === '' || ! $shipment->shipped_at) {
            throw new DomainException('发货记录缺少物流商、Tracking 或发货时间。');
        }

        // Tracking belongs to the verified Woo order, not to an ERP SKU.
        // Valid historical bindings are optional enrichment; a manual gift,
        // replacement or split must never prevent a real shipment writeback.
        $lineItems = WooCompositeTrackingBindings::optionalForPackage($order, $root);

        $descriptor = $this->gateway->descriptor();
        if (! ($descriptor['configured'] ?? false)) {
            throw new DomainException('WooCommerce outbound connection 尚未配置。');
        }

        $connectionKey = (string) $descriptor['connection_key'];
        $reference = $root->externalReferences
            ->first(fn ($item) => $item->provider === 'woocommerce'
                && $item->connection_key === $connectionKey);
        if (! $reference || ! ctype_digit((string) $reference->reference)) {
            throw new DomainException('根客户订单缺少当前 WooCommerce connection 的外部订单引用。');
        }

        $providerOrderId = (int) $reference->reference;
        $providerSlug = $this->resolveCarrier($carrier);
        $shippedAt = ShipmentUtcTimestamp::forShipment($shipment);
        $lineItemFingerprint = collect($lineItems)
            ->sortBy('id')
            ->map(fn (array $item): string => $item['id'].':'.$item['quantity'])
            ->implode(',');
        $fingerprint = hash('sha256', implode('|', [
            $connectionKey,
            (string) $providerOrderId,
            (string) $shipment->getKey(),
            $providerSlug,
            $trackingNumber,
            $shippedAt->toIso8601String(),
            $lineItemFingerprint,
        ]));

        $payload = [
            'provider_order_id' => $providerOrderId,
            'root_order_id' => (int) $root->getKey(),
            'fulfillment_order_id' => (int) $order->getKey(),
            'shipment_id' => (int) $shipment->getKey(),
            'provider_slug' => $providerSlug,
            'tracking_number' => $trackingNumber,
            'shipped_at' => $shippedAt->toIso8601String(),
            'shipped_at_contract' => ShipmentUtcTimestamp::CONTRACT,
            'line_items' => $lineItems,
        ];

        return [
            'root_order' => $root,
            'provider_order_id' => $providerOrderId,
            'provider_slug' => $providerSlug,
            'tracking_number' => $trackingNumber,
            'ship_date' => $shippedAt->format('Y-m-d'),
            'line_items' => $lineItems,
            'intent' => [
                'idempotency_key' => 'woo-tracking:'.$fingerprint,
                'operation' => 'woocommerce.tracking_outbound',
                'aggregate_type' => 'shipment',
                'aggregate_id' => (string) $shipment->getKey(),
                'provider_key' => 'woocommerce',
                'connection_key' => $connectionKey,
                'payload' => $payload,
                'max_attempts' => 3,
            ],
        ];
    }

    private function resolveCarrier(string $carrier): string
    {
        return app(AfterShipCarrierCatalog::class)->slug($carrier);
    }

    private function forgetRemoteTrackingSnapshot(int $providerOrderId): void
    {
        $connection = (string) ($this->gateway->descriptor()['connection_key'] ?? '');
        if ($connection !== '') {
            Cache::forget('erp:woo-tracking-snapshot:v1:'.sha1($connection).':'.$providerOrderId);
        }
    }
}
