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
    public function __construct(private readonly ShipmentFreightEvidenceReader $freight, private readonly ChunyiBillArchive $archives) {}

    public function report(string $month, string $timezone, int $estimate, int $operation, bool $export = false, string $partnerCode = 'CHUNYI'): array
    {
        $approvedTerms = $partnerCode === 'CHUNYI';
        if (! $approvedTerms && $partnerCode !== 'MTZN') {
            throw new \InvalidArgumentException('Unsupported settlement scope');
        }
        $estimate = $approvedTerms ? 1200 : null;
        $operation = $approvedTerms ? $operation : null;
        $partner = OrderCollaborationPartner::query()->where('code', $partnerCode)->where('is_active', true)->firstOrFail();
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, $timezone)->startOfMonth();
        $end = $start->addMonth();
        $from = $start->utc()->toDateTimeString();
        $to = $end->utc()->toDateTimeString();
        $orders = Order::query()->where('collaboration_partner_id', $partner->id)->whereNull('fulfillment_parent_id');
        $earliest = (clone $orders)->min('order_date');
        $placed = (clone $orders)->where('order_date', '>=', $start->toDateString())->where('order_date', '<', $end->toDateString())->count();
        $query = Shipment::query()->with(['warehouse', 'billingEvidence', 'order.items', 'order.address', 'order.fulfillmentParent.items', 'order.originalFulfillmentChildren'])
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
            $prior = $approvedTerms ? $this->archives->matches($root->external_order_number, $s->tracking_number) : [];
            if ($prior) {
                $reason = '历史归档账单已出现：'.implode(' / ', $prior).'；避免重复结算，需人工核对';
            } elseif ($o->fulfillment_parent_id !== null || $o->originalFulfillmentChildren()->exists()) {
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
                $goods += (int) bcmul((string) $i->unit_price, '100', 0) * (int) $i->quantity;
                $qty += (int) $i->quantity;
                $sku[] = $i->source_sku ?: $i->sku;
                $names[] = $i->source_product_summary ?: $i->product_summary;
            }
            $fee = $approvedTerms ? collect($this->freight->forOrder($root))->firstWhere('shipment_id', $s->id) : null;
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
            $lines = $root->items->map(fn ($i) => ['sku' => $i->source_sku ?: $i->sku, 'name' => $i->source_product_summary ?: $i->product_summary, 'qty' => (int) $i->quantity, 'unit_cents' => (int) bcmul((string) $i->unit_price, '100', 0)])->all();
            $address = $export ? $root->address : null;
            if ($export) {
                $row['address'] = $address?->only(['recipient_name', 'phone', 'address_line_1', 'address_line_2', 'city', 'province_state', 'postal_code', 'country']) ?? [];
            }
            $row['lines'] = $lines;
            $row['bill_evidence'] = $fee ? array_intersect_key($fee, array_flip(['source', 'currency', 'shipping', 'handling', 'observed_at', 'final_invoice'])) : null;
            $row['api_evidence'] = isset($fee['api']) ? array_intersect_key($fee['api'], array_flip(['shipping', 'handling', 'currency', 'observed_at', 'run_id', 'source'])) : null;
            $revision = $approvedTerms ? DB::table('chunyi_operation_fee_revisions')->where('order_id', $root->id)->orderByDesc('id')->first() : null;
            $operationAmount = $revision ? (int) $revision->amount_cents : $operation;
            $row['operation_review'] = $approvedTerms && $qty > 1 && ! $revision;
            $row['operation_revision'] = $revision ? ['id' => $revision->id, 'reason' => $revision->reason, 'created_at' => $revision->created_at] : null;
            $bill = $s->billingEvidence;
            $row['bill_reference'] = $actual !== null ? ($bill?->billing_document_number) : null;
            $row['provider_reference'] = $actual !== null ? ($bill?->provider_reference) : null;
            $rows[] = $row + ['sku' => implode(' / ', $sku), 'name' => implode(' / ', $names), 'quantity' => $qty, 'unit_cents' => $root->items->count() === 1 ? (int) round((float) $root->items->first()->unit_price * 100) : null,
                'goods_cents' => $goods, 'actual_cents' => $actual, 'api_cents' => $api, 'estimate_cents' => $est, 'operation_cents' => $operationAmount, 'total_cents' => $approvedTerms ? $goods + ($actual ?? $api ?? $est) + $operationAmount : null, 'fee_source' => $approvedTerms ? $state : 'terms_pending', 'observed_at' => $observed];
        }
        $r = collect($rows);

        return ['partner' => $partner->name, 'month' => $month, 'timezone' => $timezone, 'from_utc' => $from, 'to_utc_exclusive' => $to, 'earliest_order' => $earliest, 'placed_count' => $placed,
            'terms_pending' => ! $approvedTerms, 'estimate_cents' => $estimate, 'operation_cents' => $operation, 'as_of' => now('UTC')->toDateTimeString(), 'rows' => $rows, 'review' => $reviews,
            'totals' => ['orders' => $r->count(), 'quantity' => $r->sum('quantity'), 'goods_cents' => $r->sum('goods_cents'), 'actual_cents' => $approvedTerms ? $r->sum('actual_cents') : null, 'api_cents' => $approvedTerms ? $r->sum('api_cents') : null, 'estimate_cents' => $approvedTerms ? $r->sum('estimate_cents') : null, 'operation_cents' => $approvedTerms ? $r->sum('operation_cents') : null, 'total_cents' => $approvedTerms ? $r->sum('total_cents') : null, 'confirmed_count' => $r->where('fee_source', 'confirmed_bill')->count(), 'api_count' => $r->where('fee_source', 'moreplus_api_provisional')->count(), 'estimated_count' => $r->where('fee_source', 'estimated')->count(), 'review_count' => count($reviews), 'multi_item_count' => $r->where('operation_review', true)->count()]];
    }
}
