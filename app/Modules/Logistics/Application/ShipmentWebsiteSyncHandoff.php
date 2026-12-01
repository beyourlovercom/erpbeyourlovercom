<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Orders\Application\DomesticShippingHold;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\WooCommerceTrackingOutboundService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Persist the deduplicated sync intent first; optional overseas immediate dispatch reuses Sync OS. */
final class ShipmentWebsiteSyncHandoff
{
    public function __construct(private readonly WooCommerceTrackingOutboundService $outbound) {}

    /** @return array{status:string} */
    public function afterShipmentSaved(Order $order, bool $oversea = false, ?Authenticatable $actor = null): array
    {
        if (DomesticShippingHold::isHeld($order->fresh()?->workflow_status)) {
            return ['status' => 'not_required'];
        }
        $root = $order->fulfillment_parent_id ? $order->fulfillmentParent : $order;
        $source = $root?->source_type instanceof \BackedEnum
            ? $root->source_type->value : (string) ($root?->source_type ?? '');
        if ($source !== 'woocommerce') {
            return ['status' => 'not_required'];
        }

        try {
            $fresh = $order->fresh(['shipment', 'items', 'externalReferences', 'fulfillmentParent.externalReferences']);
            $result = $this->outbound->enqueueForPeriodicSync($fresh);
            // Keep the existing global immediate switch and domestic flows untouched.
            // Only an explicitly enabled overseas release may dispatch after the durable enqueue.
            if ($oversea && config('tracking_sync_v2.oversea_immediate_enabled', false)
                && $result['status'] === 'pending') {
                $dispatch = $this->outbound->pushOne($fresh, $actor);
                if (($dispatch['status'] ?? null) === 'completed') {
                    $status = $dispatch['order_status_sync'] ?? null;

                    return ['status' => $status === 'completed' ? 'already_synced'
                        : (in_array($status, ['retry_scheduled', 'retry_wait', 'processing'], true) ? 'pending' : 'handoff_failed')];
                }

                return ['status' => in_array($dispatch['status'] ?? null, ['processing', 'retry_scheduled', 'retry_wait'], true)
                    ? 'pending' : 'handoff_failed'];
            }

            return ['status' => match ($result['status']) {
                'completed' => 'already_synced',
                'pending', 'processing' => 'pending',
                default => 'handoff_failed',
            }];
        } catch (Throwable $e) {
            // Actual ERP shipment is already committed. The Sync OS needs manual
            // investigation, but logistics staff must not resubmit the shipment.
            Log::warning('shipment.tracking.periodic_handoff_failed', [
                'order_id' => (int) $order->id,
                'error_class' => $e::class,
            ]);

            return ['status' => 'handoff_failed'];
        }
    }
}
