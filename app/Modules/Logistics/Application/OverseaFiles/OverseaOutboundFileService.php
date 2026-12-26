<?php

namespace App\Modules\Logistics\Application\OverseaFiles;

use App\Modules\Logistics\Application\AllocationCostReviewHold;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class OverseaOutboundFileService
{
    public function __construct(
        private readonly Wms64OutboundExporter $wms,
        private readonly MorePlusOutboundExporter $morePlus,
        private readonly CanadaOutboundExporter $canada,
    ) {}

    /**
     * One file per staff click; a new provider reference avoids historical
     * reference collisions without creating any remote OMS order or ERP write.
     * Operator must check the current OMS draft inbox before manual import.
     *
     * @return array{filename:string,bytes:string,reference:string}
     */
    public function exportManualUsSmOrder(Shipment $shipment): array
    {
        $order = $shipment->order;
        abort_unless($order, 422, '找不到订单。');
        app(\App\Modules\Logistics\Application\FulfillmentPaymentGate::class)->assertDispatchAllowed($order);
        AllocationCostReviewHold::assertReleased($order);
        abort_if($order->originalFulfillmentChildren()->exists(), 409, '拆单母订单禁止直接导出。');
        abort_if($order->fulfillment_parent_id !== null
            && ($order->order_status?->value !== 'pending_shipment'
                || $shipment->shipment_status !== 'pending' || $shipment->shipped_at !== null
                || filled($shipment->tracking_number)), 409, '子订单已有实际物流，请使用专用补发流程。');
        $base = trim((string) $this->references()->warehouse($order));
        abort_if($base === '', 422, '订单缺少仓库参考单号。');
        $this->wms->validateShipment('us-3sm', $shipment);
        try {
            $reference = $this->references()->reserveWarehouse($order, $base);
        } catch (\DomainException $e) {
            abort(422, $e->getMessage());
        }
        $suffix = substr(hash('sha256', $reference), 0, 13);

        return [
            'filename' => sprintf('007-us-3sm-%d-%s.xlsx', $order->id, $suffix),
            'bytes' => $this->wms->exportManualUsSmOrder($shipment, $reference),
            'reference' => $reference,
        ];
    }

    private function references(): WarehouseOrderReference
    {
        return app(WarehouseOrderReference::class);
    }

    /** Export only an explicitly approved independent reissue, with a fresh
     * provider reference; do not duplicate the original commercial order. */
    public function exportReshipDraft(Shipment $shipment, string $thirdOrderNo): array
    {
        abort_unless($shipment->order, 422, '找不到订单。');
        app(\App\Modules\Logistics\Application\FulfillmentPaymentGate::class)->assertDispatchAllowed($shipment->order);
        AllocationCostReviewHold::assertReleased($shipment->order);

        return [
            'filename' => sprintf('007-us-3sm-reship-%s.xlsx', substr($thirdOrderNo, -12)),
            'bytes' => $this->wms->exportReshipDraft($shipment, $thirdOrderNo),
        ];
    }

    /** Isolate row-specific business/field errors; unexpected infrastructure errors remain failures. */
    public function exportReady(string $warehouseKey, iterable $shipments): array
    {
        $ready = collect();
        $blocked = [];
        $blockedIds = [];
        foreach ($shipments as $shipment) {
            try {
                $this->assertExportable($shipment);
                match ($warehouseKey) {
                    'us-ny', 'us-3sm', 'de-tianyun' => $this->wms->validateShipment($warehouseKey, $shipment),
                    'us-moreplus' => $this->morePlus->validateShipment($shipment),
                    'ca' => $this->canada->validateShipment($shipment),
                    default => abort(404, '未知海外仓。'),
                };
                $warehouseKey === 'ca' ? $this->references()->reserveCanada($shipment->order)
                    : $this->references()->reserveWarehouse($shipment->order);
                $ready->push($shipment);
            } catch (HttpExceptionInterface|\DomainException|\InvalidArgumentException $error) {
                if ($error instanceof HttpExceptionInterface
                    && ! in_array($error->getStatusCode(), [409, 422], true)) {
                    throw $error;
                }
                $blockedIds[] = (int) $shipment->order_id;
                $blocked[] = ($shipment->order?->erp_order_id ?: '#'.$shipment->order_id).'：'.$error->getMessage();
            }
        }
        abort_if($ready->isEmpty() && $blocked !== [], 422, '没有可导出的订单。'.implode('；', array_slice($blocked, 0, 10)));

        return [...$this->export($warehouseKey, $ready), 'exported_count' => $ready->count(), 'blocked' => $blocked, 'exported_order_ids' => $ready->pluck('order_id')->map(fn ($id) => (int) $id)->all(), 'blocked_order_ids' => $blockedIds];
    }

    private function assertExportable(Shipment $shipment): void
    {
        abort_unless($shipment->order, 422, '找不到订单。');
        app(\App\Modules\Logistics\Application\FulfillmentPaymentGate::class)->assertDispatchAllowed($shipment->order);
        AllocationCostReviewHold::assertReleased($shipment->order);
        abort_if($shipment->order?->originalFulfillmentChildren()->exists()
            || $shipment->order?->order_status?->value !== 'pending_shipment'
            || $shipment->shipment_status !== 'pending' || $shipment->shipped_at !== null,
            409, '拆单母订单或已发货订单禁止导出。');
    }

    /** @param iterable<Shipment> $shipments @return array{filename:string,bytes:string} */
    public function export(string $warehouseKey, iterable $shipments): array
    {
        $shipments = collect($shipments);
        foreach ($shipments as $shipment) {
            $this->assertExportable($shipment);
        }
        $bytes = match ($warehouseKey) {
            'us-ny', 'us-3sm', 'de-tianyun' => $this->wms->export($warehouseKey, $shipments),
            'us-moreplus' => $this->morePlus->export($shipments),
            'ca' => $this->canada->export($shipments),
            default => abort(404, '未知海外仓。'),
        };

        return [
            'filename' => sprintf('007-%s-orders-%s.xlsx', $warehouseKey, now()->format('ymd')),
            'bytes' => $bytes,
        ];
    }
}
