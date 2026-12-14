<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;
use DomainException;

/**
 * Read-only evidence resolver for a proposed claim. No shipment/finance write.
 * A replacement reason is not proof of loss. Ambiguous split origins remain
 * unresolved until the operator identifies the exact original shipment.
 */
final class LostParcelEvidence
{
    public function resolve(Order $replacement, Shipment $original, string $lossProof): array
    {
        $replacement = Order::query()->findOrFail($replacement->getKey());
        $original = Shipment::query()->with('warehouse')->findOrFail($original->getKey());
        $origin = Order::withTrashed()->findOrFail($original->order_id);
        $rootId = (int) $replacement->fulfillment_parent_id;
        if ($rootId <= 0 || $replacement->fulfillment_role !== 'replacement'
            || $replacement->fulfillment_reason !== 'lost' || trim($lossProof) === '') {
            throw new DomainException('补发原因与已确认丢件证据均须核实。');
        }
        if ($origin->fulfillment_role === 'replacement'
            || (int) ($origin->fulfillment_parent_id ?: $origin->id) !== $rootId
            || ($replacement->fulfillment_origin_id !== null && (int) $replacement->fulfillment_origin_id !== (int) $origin->id)) {
            throw new DomainException('原包裹与补发单履约关系不一致。');
        }
        if ($replacement->fulfillment_origin_id === null
            && ((int) $origin->id !== $rootId || Order::withTrashed()->where('fulfillment_parent_id', $rootId)
                ->where(fn ($q) => $q->whereNull('fulfillment_role')->orWhereIn('fulfillment_role', ['original', 'superseded_original']))->exists())) {
            throw new DomainException('拆分或历史包裹需要明确核对原履约关联，不得猜测。');
        }
        if (! $original->warehouse || blank($original->carrier) || blank($original->tracking_number)
            || $original->shipped_at === null) {
            throw new DomainException('原始发货事实不完整。');
        }

        return [
            'root_order_id' => $rootId,
            'original_shipment_id' => (int) $original->id,
            'original_order_id' => (int) $origin->id,
            'original_warehouse_id' => (int) $original->warehouse_id,
            'original_warehouse_code' => $original->warehouse->code,
            'original_tracking_number' => $original->tracking_number,
            'original_carrier' => $original->carrier,
            'replacement_order_id' => (int) $replacement->id,
            'loss_evidence_reference' => trim($lossProof),
        ];
    }
}
