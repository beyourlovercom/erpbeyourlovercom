<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Infrastructure\Speeda\HualeiGateway;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

final class SpeedaReadbackPreview
{
    public function reviewToken(Order $order, string $ref, array $evidence): string
    {
        $s = $order->shipment;

        return hash_hmac('sha256', json_encode([
            $order->id, $ref, $order->workflow_revision, $order->routing_revision,
            $s?->id, $s?->warehouse_id, $s?->carrier, $s?->service, $s?->carrier_service_id,
            $s?->tracking_number, $s?->shipment_status, $evidence['provider_order_id'] ?? null,
            $evidence['tracking_number'] ?? null, $evidence['transfer_number'] ?? null,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** No database writes, provider mutations, customs checks, or shipment completion. */
    public function preview(array $ids = [], int $afterId = 0, bool $blankTrackingOnly = false, int $includeCanaryId = 0): array
    {
        $orders = app(OrderProgressQuery::class)->domesticReady(Order::query()->eligibleForOperations())
            ->whereHas('shipment', fn ($q) => $q->where('carrier', '4PX'))
            ->when($blankTrackingOnly, fn ($q) => $q->where(function ($scope) use ($includeCanaryId): void {
                $scope->whereHas('shipment', fn ($s) => $s->where(fn ($tracking) => $tracking
                    ->whereNull('tracking_number')->orWhere('tracking_number', '')));
                if ($includeCanaryId > 0) {
                    $scope->orWhere('id', $includeCanaryId);
                }
            }))
            ->whereDoesntHave('activeFulfillmentChildren')
            ->whereDoesntHave('externalReferences', fn ($q) => $q->where('provider', 'historical_logistics'))
            ->where('id', '>', $afterId)
            ->when($ids !== [], fn ($q) => $q->whereIn('id', $ids))
            ->with(['shipment.warehouse', 'operationalMarkers', 'procurementOrder'])
            ->orderBy('id')->limit(25)->get();
        $rows = [];
        $references = [];
        foreach ($orders as $order) {
            if ($order->shipment?->carrier !== '4PX'
                || ! $order->shipment?->warehouse?->is_active
                || app(DomesticDispatchEligibility::class)->blockers($order) !== []
                || ! app(DomesticCarrierDefaults::class)->ready($order)) {
                $rows[$order->id] = ['order_id' => $order->id, 'status' => 'blocked'];

                continue;
            }
            try {
                $ref = app(WarehouseOrderReference::class)->warehouse($order);
            } catch (\DomainException) {
                $rows[$order->id] = ['order_id' => $order->id, 'status' => 'reference_invalid'];

                continue;
            }
            $references[$ref][] = $order;
        }
        $unique = [];
        foreach ($references as $ref => $matches) {
            if (count($matches) !== 1) {
                foreach ($matches as $order) {
                    $rows[$order->id] = ['order_id' => $order->id, 'status' => 'reference_conflict'];
                }

                continue;
            }
            $unique[$ref] = $matches[0];
        }
        $remote = $unique === [] ? [] : app(HualeiGateway::class)->batchLookup(array_keys($unique));
        foreach ($unique as $ref => $order) {
            $evidence = $remote[$ref];
            $tracking = $evidence['tracking_number'] ?? '';
            if ($tracking !== '' && (filled($order->shipment->tracking_number)
                && $order->shipment->tracking_number !== $tracking
                || DB::table('shipments')->where('tracking_number', $tracking)
                    ->where('id', '!=', $order->shipment->id)->exists())) {
                $evidence['status'] = 'tracking_conflict';
            }
            // Public lookup does not attest account ownership; the Owner exact-reference policy accepts this limited evidence.
            $rows[$order->id] = ['order_id' => $order->id, 'reference' => $ref, ...$evidence,
                'review_token' => $evidence['status'] === 'matched' ? $this->reviewToken($order, $ref, $evidence) : null];
        }

        ksort($rows);

        return ['preview' => true, 'rows' => array_values($rows), 'next_after_id' => $orders->last()?->id];
    }
}
