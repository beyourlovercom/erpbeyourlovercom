<?php

namespace App\Modules\Finance\Application;

use App\Modules\Logistics\Application\ShipOut\ShipOutAttemptLedger;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;

/** Read-only source selector for finance and future wallet. No ledger writes.
 * A billed shipment is authoritative; API observation is not final.
 * Unavailable evidence stays null; caller may apply a separately labelled estimate. */
final class ShipmentFreightEvidenceReader
{
    public function __construct(private readonly WarehouseBillingCenter $billing) {}

    public function forOrder(Order $order): array
    {
        $ids = [$order->id];
        if ($order->fulfillment_parent_id === null) {
            $ids = [...$ids, ...$order->fulfillmentChildren()->withTrashed()->pluck('id')->all()];
        }
        $shipments = Shipment::query()->with(['warehouse', 'billingEvidence', 'overseasHandlingEvidence', 'order' => fn ($q) => $q->withTrashed()])
            ->whereIn('order_id', $ids)->whereNotNull('tracking_number')->get();
        $trackingCounts = Shipment::query()->whereIn('tracking_number', $shipments->pluck('tracking_number'))->selectRaw('tracking_number, COUNT(*) AS n')->groupBy('tracking_number')->pluck('n', 'tracking_number');
        $apiRows = [];
        $out = [];
        foreach ($shipments as $s) {
            $tracking = WarehouseBillingEvidence::identity($s->tracking_number);
            if (! $tracking || (int) ($trackingCounts[$s->tracking_number] ?? 0) !== 1) {
                continue;
            }
            $bill = $s->billingEvidence;
            $handling = $s->overseasHandlingEvidence;
            $confirmed = $bill && $bill->actual_cost !== null && filled($bill->data_source) && preg_match('/^[A-Z]{3}$/D', strtoupper((string) $bill->currency)) && WarehouseBillingEvidence::money($bill->actual_cost) !== null;
            $api = null;
            if ($s->warehouse?->code === 'US-LA') {
                $attempt = ShipOutAttemptLedger::active($s->order_id)->first();
                if ($attempt && (string) $attempt->provider_warehouse_id === '1265864414750314497' && filled($attempt->provider_order_id) && filled($attempt->order_no)) {
                    $apiRows[$s->warehouse_id] ??= $this->billing->latestRows((int) $s->warehouse_id);
                    $api = $this->billing->feeForShipment((int) $s->warehouse_id, $tracking, $attempt->order_no, (string) $attempt->provider_order_id, $apiRows[$s->warehouse_id]);
                }
            }
            if ($confirmed) {
                $out[] = ['shipment_id' => $s->id, 'tracking' => $tracking, 'shipping' => (string) $bill->actual_cost,
                    'handling' => $handling && $handling->actual_cost !== null && filled($handling->data_source) && $handling->currency === $bill->currency ? (string) $handling->actual_cost : null, 'currency' => strtoupper((string) $bill->currency),
                    'source' => 'confirmed_bill', 'final_invoice' => true, 'state' => 'confirmed', 'observed_at' => $bill->billed_at?->toDateTimeString(), 'api' => $api];
            } elseif ($api) {
                $out[] = ['shipment_id' => $s->id, 'tracking' => $tracking, ...$api, 'api' => $api];
            } else {
                $out[] = ['shipment_id' => $s->id, 'tracking' => $tracking, 'shipping' => null, 'handling' => null, 'currency' => null,
                    'source' => 'unavailable', 'final_invoice' => false, 'state' => 'unavailable', 'observed_at' => null, 'api' => null];
            }
        }

        return $out;
    }
}
