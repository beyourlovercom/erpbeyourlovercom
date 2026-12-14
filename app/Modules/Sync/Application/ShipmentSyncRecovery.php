<?php

namespace App\Modules\Sync\Application;

use App\Modules\Orders\Application\WooCommerceStatus;
use App\Modules\Logistics\Application\ShipmentAggregateStatusService;
use App\Modules\Logistics\Application\ShipmentCompletionSemantics;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderSourceType;
use App\Modules\Orders\Application\OrderStatus;
use App\Modules\Orders\Application\PaymentAuthorityService;
use App\Modules\Orders\Application\PaymentAuthorityState;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Collection;

/** Read-only recovery eligibility. Reuse payment and actual shipment semantics. */
final class ShipmentSyncRecovery
{
    /** @param Collection<int,Order> $orders @return array<int,string> */
    public function targets(Collection $orders): array
    {
        $possible = $orders->filter(fn (Order $order): bool => $this->hasShipment($order));
        if ($possible->isEmpty()) {
            return [];
        }
        $rootIds = $possible->map(fn (Order $order): int => (int) ($order->fulfillment_parent_id ?: $order->id))->unique();
        $roots = Order::query()->eligibleForOperations()->whereKey($rootIds->all())
            ->where('source_type', OrderSourceType::WooCommerce->value)
            ->where('order_kind', OrderKind::Customer->value)
            ->whereIn('order_status', [OrderStatus::Completed->value, OrderStatus::CompletedDelivered->value])
            ->with(['shipment.billingEvidence', 'originalFulfillmentChildren.shipment.billingEvidence'])
            ->get()->keyBy('id');
        if ($roots->isEmpty()) {
            return [];
        }

        $payments = app(PaymentAuthorityService::class)->statesFor($roots);
        $semantics = app(ShipmentCompletionSemantics::class);
        $targets = [];
        foreach ($roots as $root) {
            if (($payments[(int) $root->id] ?? null) !== PaymentAuthorityState::Paid) {
                continue;
            }
            $segments = $root->originalFulfillmentChildren->isNotEmpty()
                ? $root->originalFulfillmentChildren : collect([$root]);
            $active = $segments->reject(fn (Order $segment): bool => $segment->shipment?->shipment_status === 'cancelled');
            // Normal completed orders only. Exclude unresolved, archived and
            // partially fulfilled families, even if a stale root says complete.
            if ($active->isEmpty() || $active->contains(fn (Order $segment): bool => $segment->archived_at !== null || $segment->isOperationallyArchived() || ! $this->hasShipment($segment))) {
                continue;
            }
            $aggregate = $semantics->aggregate($active->pluck('shipment'));
            $target = app(ShipmentAggregateStatusService::class)->wooStatus($aggregate);
            if ($target === 'processing') {
                continue;
            }
            foreach ($active as $segment) {
                $targets[(int) $segment->id] = $target;
            }
        }

        return array_intersect_key($targets, $possible->keyBy('id')->all());
    }

    /** @param array<string,mixed>|null $record */
    public function state(?string $target, ?array $record): string
    {
        if ($target === null) {
            return 'ineligible';
        }
        if (! ($record['remote_inspected'] ?? false) || ($record['remote_read_error'] ?? false)) {
            return 'unknown';
        }
        $remote = (string) ($record['remote_order_status'] ?? '');
        $delivered = app(ShipmentAggregateStatusService::class)->wooStatus(ShipmentCompletionSemantics::CompletedDelivered);
        if (WooCommerceStatus::isDelivered($remote) && $remote !== $delivered) {
            return 'conflict'; // Explicit historical status migration only.
        }
        if (! in_array($remote, ['processing', 'completed', $delivered], true)) {
            return 'ineligible';
        }
        if ($record['remote_tracking_conflict'] ?? false) {
            return 'conflict';
        }
        if ($record['remote_tracking_missing'] ?? false) {
            // Never downgrade an already delivered remote order during recovery.
            return $remote === $delivered && $target === 'completed' ? 'conflict' : 'missing';
        }
        if (! ($record['verified_remote_tracking'] ?? false)) {
            return 'unknown';
        }

        return $remote === $target || ($target === 'completed' && $remote === $delivered) ? 'verified' : 'status';
    }

    /** Grid classification only: never use this to authorize website writes. */
    public function displayState(?string $target, ?array $record): string
    {
        if (! ($record['remote_inspected'] ?? false) || ($record['remote_read_error'] ?? false)
            || ($record['remote_order_status'] ?? '') === 'not_found') {
            return $target === null ? 'ineligible' : 'unknown';
        }
        if ($record['remote_has_tracking'] ?? false) {
            return 'verified';
        }

        return $target === null ? 'ineligible' : 'missing';
    }

    public function isGap(string $state): bool
    {
        return in_array($state, ['missing', 'status', 'conflict'], true);
    }

    private function hasShipment(Order $order): bool
    {
        $shipment = $order->shipment;

        return $shipment?->shipment_status === 'shipped' && filled($shipment->tracking_number)
            && filled($shipment->carrier) && $shipment->shipped_at !== null;
    }
}
