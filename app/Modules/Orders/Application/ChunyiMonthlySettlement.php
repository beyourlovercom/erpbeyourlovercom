<?php

namespace App\Modules\Orders\Application;

use App\Modules\Finance\Application\ShipmentFreightEvidenceReader;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only historical settlement draft, never a Wallet debit or accounting posting. */
final class ChunyiMonthlySettlement
{
    public function __construct(private readonly ShipmentFreightEvidenceReader $freight) {}

    public function report(string $month, string $timezone, int $estimate, int $operation): array
    {
        $partner = OrderCollaborationPartner::query()->where('code', 'CHUNYI')->where('is_active', true)->firstOrFail();
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, $timezone)->startOfMonth();
        $end = $start->addMonth();
        $from = $start->utc()->toDateTimeString();
        $to = $end->utc()->toDateTimeString();
        $orders = Order::query()->where('collaboration_partner_id', $partner->id)->whereNull('fulfillment_parent_id');
        $earliest = (clone $orders)->min('order_date');
        $placed = (clone $orders)->where('order_date', '>=', $start->toDateString())->where('order_date', '<', $end->toDateString())->count();
        $query = Shipment::query()->with(['warehouse', 'order.items', 'order.fulfillmentParent.items', 'order.originalFulfillmentChildren'])
            ->where('shipped_at', '>=', $from)->where('shipped_at', '<', $to)
            ->whereHas('order', fn ($q) => $q->where(fn ($s) => $s->where(fn ($r) => $r->whereNull('fulfillment_parent_id')->where('collaboration_partner_id', $partner->id))->orWhereHas('fulfillmentParent', fn ($r) => $r->where('collaboration_partner_id', $partner->id))));
        $rows = [];
        $reviews = [];
        $seen = [];
        foreach ($query->orderBy('shipped_at')->orderBy('id')->lazy(100) as $s) {
            $o = $s->order;
            $root = $o?->fulfillmentParent ?? $o;
            if (! $root) {
                continue;
            }
            $row = ['order_id' => $root->id, 'erp_order_id' => $root->erp_order_id, 'external_order_number' => $root->external_order_number, 'order_date' => $root->order_date?->toDateString(),
                'shipment_id' => $s->id, 'shipped_at' => $s->shipped_at?->utc()->toDateTimeString(), 'warehouse' => $s->warehouse?->code, 'carrier' => $s->carrier, 'tracking_number' => $s->tracking_number];
            $reason = null;
            if ($o->fulfillment_parent_id !== null || $o->originalFulfillmentChildren()->exists()) {
                $reason = '拆单或补发需核对商品与费用分摊，未计入试算';
            } elseif (! in_array($s->shipment_status, ['shipped', 'completed', 'exception', 'delivered'], true) || blank($s->tracking_number) || blank($s->carrier) || ! $s->warehouse_id) {
                $reason = '真实出库证据不完整';
            } elseif (isset($seen[$root->id]) || DB::table('shipments')->where('tracking_number', $s->tracking_number)->count() !== 1) {
                $reason = '运单或订单重复，需复核';
            } elseif ($root->currency !== 'USD' || $root->items->isEmpty() || $root->items->contains(fn ($i) => $i->unit_price === null || $i->quantity < 1 || bccomp((string) $i->unit_price, '0', 2) < 0)) {
                $reason = '商品历史单价或币种待核';
            }
            if ($reason) {
                $reviews[] = $row + ['reason' => $reason];

                continue;
            }
            $seen[$root->id] = true;
            $goods = 0;
            $qty = 0;
            $sku = [];
            $names = [];
            foreach ($root->items as $i) {
                $goods += (int) round((float) $i->unit_price * 100) * (int) $i->quantity;
                $qty += (int) $i->quantity;
                $sku[] = $i->source_sku ?: $i->sku;
                $names[] = $i->source_product_summary ?: $i->product_summary;
            }
            $fee = collect($this->freight->forOrder($root))->firstWhere('shipment_id', $s->id);
            $actual = null;
            $api = null;
            $est = 0;
            $state = 'estimated';
            $observed = null;
            if ($fee && $fee['currency'] === 'USD' && $fee['shipping'] !== null && is_numeric($fee['shipping']) && (float) $fee['shipping'] >= 0) {
                if ($fee['source'] === 'confirmed_bill') {
                    $actual = (int) round((float) $fee['shipping'] * 100);
                    $state = 'confirmed_bill';
                } elseif ($fee['source'] === 'moreplus_api_provisional') {
                    $api = (int) round((float) $fee['shipping'] * 100);
                    $state = 'moreplus_api_provisional';
                }
                $observed = $fee['observed_at'] ?? null;
            }
            if ($actual === null && $api === null) {
                $est = $estimate;
            }
            $rows[] = $row + ['sku' => implode(' / ', $sku), 'name' => implode(' / ', $names), 'quantity' => $qty, 'unit_cents' => $root->items->count() === 1 ? (int) round((float) $root->items->first()->unit_price * 100) : null,
                'goods_cents' => $goods, 'actual_cents' => $actual, 'api_cents' => $api, 'estimate_cents' => $est, 'operation_cents' => $operation, 'total_cents' => $goods + ($actual ?? $api ?? $est) + $operation, 'fee_source' => $state, 'observed_at' => $observed];
        }
        $r = collect($rows);

        return ['partner' => $partner->name, 'month' => $month, 'timezone' => $timezone, 'from_utc' => $from, 'to_utc_exclusive' => $to, 'earliest_order' => $earliest, 'placed_count' => $placed,
            'estimate_cents' => $estimate, 'operation_cents' => $operation, 'as_of' => now('UTC')->toDateTimeString(), 'rows' => $rows, 'review' => $reviews,
            'totals' => ['orders' => $r->count(), 'quantity' => $r->sum('quantity'), 'goods_cents' => $r->sum('goods_cents'), 'actual_cents' => $r->sum('actual_cents'), 'api_cents' => $r->sum('api_cents'), 'estimate_cents' => $r->sum('estimate_cents'), 'operation_cents' => $r->sum('operation_cents'), 'total_cents' => $r->sum('total_cents'), 'confirmed_count' => $r->where('fee_source', 'confirmed_bill')->count(), 'api_count' => $r->where('fee_source', 'moreplus_api_provisional')->count(), 'estimated_count' => $r->where('fee_source','estimated')->count(), 'review_count' => count($reviews)]];
    }
}
