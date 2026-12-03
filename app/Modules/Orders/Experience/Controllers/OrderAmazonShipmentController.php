<?php

namespace App\Modules\Orders\Experience\Controllers;

use App\Modules\Orders\Application\Amazon\AmazonFbmAdapter;
use App\Modules\Orders\Application\Amazon\AmazonShipmentConfirmation;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderOmsAvailability;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class OrderAmazonShipmentController
{
    public function export(Request $request, AmazonShipmentConfirmation $encoder): Response
    {
        abort_unless(AmazonFbmAdapter::enabled() && OrderOmsAvailability::export($request->user())
            && ! KolOrderAccessScope::isKolOnly($request->user()), 404);
        $data = $request->validate(['order_ids' => ['required', 'array', 'min:1', 'max:200'], 'order_ids.*' => ['required', 'integer', 'min:1', 'distinct']]);
        $ids = array_map('intval', $data['order_ids']);
        $content = DB::transaction(function () use ($ids, $encoder): string {
            $orders = Order::query()->eligibleForOperations()->whereNull('fulfillment_parent_id')
                ->where('source_type', 'collaboration')->whereIn('id', $ids)->with(['items', 'shipment', 'externalReferences'])->get();
            if ($orders->count() !== count($ids) || $orders->pluck('collaboration_partner_id')->unique()->count() !== 1
                || ! $orders->first()->collaboration_partner_id) {
                $this->reject('仅能导出同一合作商的有效 Amazon 原始订单。');
            }
            $rows = [];
            foreach ($orders as $order) {
                $reference = $order->externalReferences->where('provider', 'amazon_fbm')
                    ->where('connection_key', (string) $order->collaboration_partner_id)->where('reference', $order->external_order_number);
                if ($reference->count() !== 1) {
                    $this->reject('订单 '.$order->erp_order_id.' 不具有完整的 Amazon 导入来源。');
                }
                if ($order->shipmentAttempts()->exists()) {
                    $this->reject('订单 '.$order->erp_order_id.' 有历史发货记录，请人工核对已反馈数量。');
                }
                $original = [];
                foreach ($order->items as $item) {
                    $id = $item->amazon_order_item_id;
                    if (! $id || isset($original[$id]) || ! $item->amazon_imported_quantity || (int) $item->quantity !== (int) $item->amazon_imported_quantity) {
                        $this->reject('订单 '.$order->erp_order_id.' 的原始 Amazon 商品行或数量已变更，请人工复核。');
                    }
                    $original[$id] = ['quantity' => (int) $item->amazon_imported_quantity, 'sku' => $item->amazon_source_sku];
                }
                $children = $order->fulfillmentChildren()->withTrashed()->with(['items', 'shipment'])->get();
                foreach ($children as $child) {
                    if ($child->shipmentAttempts()->exists() || $child->trashed() || $child->archived_at || $child->isOperationallyArchived() || ! in_array($child->fulfillment_role, [null, 'original'], true)) {
                        $this->reject('订单 '.$order->erp_order_id.' 有历史拆单或补发记录，请人工复核，禁止重复确认发货。');
                    }
                }
                if ($children->isNotEmpty() && $order->shipment && ($order->shipment->shipped_at || $order->shipment->tracking_number)) {
                    $this->reject('订单 '.$order->erp_order_id.' 的主单与拆单发货记录冲突。');
                }
                $segments = $children->isEmpty() ? collect([$order]) : $children;
                $allocated = [];
                $before = count($rows);
                foreach ($segments as $segment) {
                    $shipment = $segment->shipment;
                    if (! $shipment || $shipment->shipment_status === 'pending') {
                        $this->reject('订单 '.$segment->erp_order_id.' 尚未完成发货；开发版仅导出完整履约订单，部分发货请人工核对。');
                    }
                    if (! in_array($shipment->shipment_status, ['shipped', 'completed'], true) || ! $shipment->shipped_at || ! trim((string) $shipment->tracking_number)) {
                        $this->reject('订单 '.$segment->erp_order_id.' 没有可核实的实际发货记录。');
                    }
                    $carrier = ['USPS' => 'USPS', 'UPS' => 'UPS', 'FEDEX' => 'FedEx', 'DHL' => 'DHL'][strtoupper(trim((string) $shipment->carrier))] ?? null;
                    if (! $carrier || ! trim((string) $shipment->service)) {
                        $this->reject('订单 '.$segment->erp_order_id.' 的承运商或服务尚未核实 Amazon 对照关系。');
                    }
                    foreach ($segment->items as $item) {
                        $id = $item->amazon_order_item_id;
                        $quantity = (int) $item->quantity;
                        if (! $id || ! isset($original[$id]) || $item->amazon_source_sku !== $original[$id]['sku']
                            || $quantity < 1 || ($allocated[$id] = ($allocated[$id] ?? 0) + $quantity) > $original[$id]['quantity']) {
                            $this->reject('订单 '.$segment->erp_order_id.' 的实际商品行无法与 Amazon 原始数量对应。');
                        }
                        $rows[] = ['order-id' => $order->external_order_number, 'order-item-id' => $id, 'quantity' => $quantity,
                            'ship-date' => $shipment->shipped_at->format('Y-m-d'), 'carrier-code' => $carrier, 'carrier-name' => '',
                            'tracking-number' => trim((string) $shipment->tracking_number), 'ship-method' => trim((string) $shipment->service)];
                    }
                }
                foreach ($original as $id => $line) {
                    if (($allocated[$id] ?? 0) !== $line['quantity']) {
                        $this->reject('订单 '.$order->erp_order_id.' 的发货数量与导入数量不一致，请人工复核。');
                    }
                }
                if (count($rows) === $before) {
                    $this->reject('订单 '.$order->erp_order_id.' 尚无已发货商品行。');
                }
            }
            try {
                return $encoder->encode($rows);
            } catch (\InvalidArgumentException $e) {
                $this->reject($e->getMessage());
            }
        });

        return response($content, 200, ['Content-Type' => 'text/tab-separated-values; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="Amazon-Shipment-Confirmation-DEV.txt"', 'Cache-Control' => 'no-store, private']);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['order_ids' => $message]);
    }
}
