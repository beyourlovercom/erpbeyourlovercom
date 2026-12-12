<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Infrastructure\Speeda\HualeiGateway;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

final class SpeedaReadbackPreview
{
    /** No database writes, provider mutations, customs checks, or shipment completion. */
    public function preview(array $ids = [], int $afterId = 0): array
    {
        $orders = app(OrderProgressQuery::class)->domesticReady(Order::query()->eligibleForOperations())
            ->whereHas('shipment', fn ($q) => $q->where('carrier', '4PX'))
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
            // Only status and internal ID are returned; no customer details.
            $rows[$order->id] = ['order_id' => $order->id, 'reference' => $ref, ...$evidence];
        }

        ksort($rows);

        return ['preview' => true, 'rows' => array_values($rows), 'next_after_id' => $orders->last()?->id];
    }
}
