<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Logistics\Application\AllocationCostReviewHold;
use App\Modules\Logistics\Application\FulfillmentPaymentGate;
use App\Modules\Orders\Application\DomesticShippingHold;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Export-side invariant independent of list filters.
 * A label such as workflow_status=sending never grants physical dispatch.
 */
final class DomesticDispatchEligibility
{
    /** @return list<string> */
    public function blockers(Order $order, bool $confirmedStockout = false): array
    {
        $payment = app(FulfillmentPaymentGate::class)->evaluateDispatch($order);
        if (! $payment['allowed']) {
            return [$payment['reason_label']];
        }
        $order->loadMissing(['shipment.warehouse', 'operationalMarkers', 'procurementOrder']);
        if (AllocationCostReviewHold::blocks($order)) {
            return ['分仓费用待管理员审核，暂不可导出发货'];
        }
        $shipment = $order->shipment;
        if ($order->originalFulfillmentChildren()->exists()) {
            return ['拆单母订单禁止直接导出发货'];
        }
        if ($order->trashed() || $order->archived_at !== null || $order->isOperationallyArchived()) {
            return ['归档或删除订单禁止导出'];
        }
        if ($order->order_status?->value !== 'pending_shipment'
            || ! $shipment || $shipment->shipment_status !== 'pending'
            || $shipment->shipped_at !== null) {
            return ['该单已离开待发货队列，禁止重复导出'];
        }
        if (strtoupper((string) $shipment->warehouse?->code) !== 'FACTORY') {
            return ['订单尚未实际分配中国工厂，禁止导出'];
        }
        if ($order->procurementOrder?->origin === 'external'
            && $order->procurementOrder->released_at === null) {
            return ['外采尚未验收到货放行，禁止导出'];
        }
        if (! $confirmedStockout && ($order->workflow_status === 'out_of_stock'
            || $order->operationalMarkers->contains(fn ($m) => in_array($m->marker, ['domestic_stockout', 'stockout'], true)))) {
            return ['缺货订单禁止导出'];
        }
        if (DomesticShippingHold::isHeld($order->workflow_status)) {
            return ['冻结发货订单禁止导出，请先恢复待发货'];
        }
        if (in_array($order->workflow_status, OrderManualHoldStatus::CODES, true)
            || $order->operationalMarkers->contains(fn ($m) => in_array($m->marker, OrderManualHoldStatus::HOLD_MARKERS, true))) {
            return ['订单处于异常或人工跟进状态，禁止导出'];
        }

        return [];
    }

    /** Do not export a second provider submission through the Excel fallback. */
    public function exportBlockers(Order $order, bool $confirmedStockout = false): array
    {
        $reasons = $this->blockers($order, $confirmedStockout);
        if ($reasons !== []) {
            return $reasons;
        }
        if ($order->shipment && DB::table('warehouse_dispatch_states')
            ->where('shipment_id', $order->shipment->id)->where('provider', 'speeda')->exists()) {
            return ['速达已有API提交或待核实记录，禁止重复导出下单，请核对原单'];
        }

        return [];
    }

    public function allows(Order $order): bool
    {
        return $this->blockers($order) === [];
    }
}
