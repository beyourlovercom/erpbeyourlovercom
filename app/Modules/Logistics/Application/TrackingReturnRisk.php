<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/** Shared manual risk protocol for file imports; no grant for other operations. */
final class TrackingReturnRisk
{
    public function __construct(private readonly ShipmentService $shipments) {}

    public function fingerprint(Order $order, $shipment, string $tracking, string $carrier): ?string
    {
        $descriptor = $this->shipments->actualShipmentRisk($order, $shipment, $this->attributes($shipment, $tracking, $carrier));

        return $descriptor === null ? null : hash('sha256', json_encode([$descriptor['payload'], $descriptor['facts'], $descriptor['warnings']], JSON_THROW_ON_ERROR));
    }

    public function attributes($shipment, string $tracking, string $carrier): array
    {
        return ['warehouse_id' => $shipment->warehouse_id, 'carrier' => $carrier, 'service' => $shipment->service,
            'tracking_number' => $tracking, 'logistics_note' => $shipment->logistics_note];
    }

    public function context(string $fileToken, array $row): string
    {
        return hash('sha256', json_encode([$fileToken, $row['row'], $row['order_id'], $row['tracking_number'], $row['carrier'],
            ($row['shipped_time_source'] ?? null) === 'provider' ? $row['shipped_at'] : null], JSON_THROW_ON_ERROR));
    }

    public function samePreview(array $row, ?array $prior): bool
    {
        return $prior && $prior['status'] === 'apply' && $row['status'] === 'apply'
            && $prior['order_id'] === $row['order_id'] && $prior['tracking_number'] === $row['tracking_number']
            && $prior['carrier'] === $row['carrier'] && ($prior['risk_fingerprint'] ?? null) === ($row['risk_fingerprint'] ?? null)
            && ($prior['shipment_facts'] ?? null) === ($row['shipment_facts'] ?? null);
    }

    public function confirm(string $action, string $fileToken, array $rows, array $priorRows, Authenticatable $actor, ?string $confirmation): array
    {
        return DB::transaction(function () use ($action, $fileToken, $rows, $priorRows, $actor, $confirmation): array {
            $prior = collect($priorRows)->keyBy('row');
            $descriptors = [];
            foreach ($rows as $row) {
                if (! ($row['risk_fingerprint'] ?? null) || ! $this->samePreview($row, $prior->get($row['row']))) {
                    continue;
                }
                $order = Order::query()->eligibleForOperations()->whereKey($row['order_id'])->lockForUpdate()->firstOrFail();
                $shipment = $order->shipment()->lockForUpdate()->firstOrFail();
                if ($this->fingerprint($order, $shipment, $row['tracking_number'], $row['carrier']) !== $row['risk_fingerprint']) {
                    continue;
                }
                $descriptor = $this->shipments->actualShipmentRisk($order, $shipment,
                    $this->attributes($shipment, $row['tracking_number'], $row['carrier']), $this->context($fileToken, $row));
                if ($descriptor) {
                    $descriptors[] = $descriptor;
                }
            }

            return $descriptors === [] ? [] : ManualBusinessRisk::confirmBatch($actor, $action, $fileToken, $descriptors, $confirmation);
        });
    }

    public function grant(Order $order, $shipment, array $row, string $fileToken, array $grants): ?array
    {
        $current = $this->fingerprint($order, $shipment, $row['tracking_number'], $row['carrier']);
        abort_unless($current === ($row['risk_fingerprint'] ?? null), 409, '缺货风险已变化，请重新预览该单。');
        if ($current === null) {
            return null;
        }
        abort_unless(isset($grants[$order->id]), 409, '本单风险未确认，请重新预览。');

        return ['confirmation' => $grants[$order->id], 'batch_context' => $this->context($fileToken, $row)];
    }
}
