<?php

namespace App\Modules\Orders\Application;

use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Inventory\Infrastructure\Models\InventoryReservation;
use Illuminate\Support\Facades\DB;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;

final class OrderItemAmendmentPreflight
{
    public function __construct(private readonly InventoryAvailabilityReader $availability) {}

    /** Stable revision shared by order-detail edits and allocation read projections. */
    public static function revisionForItems(\Illuminate\Support\Collection $items): string
    {
        return hash('sha256', $items->sortBy('id')->values()->map(fn ($item) => $item->only(['id', 'product_id', 'quantity', 'unit_price', 'product_summary']))->toJson());
    }

    /** @param array<int, array<string, mixed>> $items */
    public function preview(Order $order, array $items, bool $includeStock = true): array
    {
        $old = $order->items()->orderBy('id')->get();
        $oldById = $old->keyBy('id');
        $products = Product::query()->whereIn('id', array_column($items, 'product_id'))->get(['id', 'sku'])->keyBy('id');
        $issues = [];
        $seen = [];
        $rows = [];
        $oldCents = 0;
        $newCents = 0;
        $fulfillmentChanged = false;
        foreach ($old as $item) {
            $oldCents += (int) round((float) $item->unit_price * 100) * (int) $item->quantity;
        }
        foreach ($items as $item) {
            $id = isset($item['id']) ? (int) $item['id'] : null;
            if ($id !== null && (! $oldById->has($id) || in_array($id, $seen, true))) {
                $issues[] = '商品行 ID 无效或重复，请重新加载订单后再试。';
            }
            if ($id !== null) {
                $seen[] = $id;
            }
            $product = $products->get((int) $item['product_id']);
            $sku = trim((string) ($product?->sku ?? ''));
            if ($sku === '') {
                $issues[] = '商品缺少有效 SKU，请重新选择产品。';
            }
            $quantity = (int) $item['quantity'];
            $newCents += (int) round((float) $item['unit_price'] * 100) * $quantity;
            $before = $id !== null ? $oldById->get($id) : null;
            $sameFulfillment = $before
                && (int) $before->product_id === (int) $item['product_id']
                && (int) $before->quantity === $quantity
                && (string) ($before->product_summary ?? '') === (string) ($item['product_summary'] ?? '');
            $fulfillmentChanged = $fulfillmentChanged || ! $sameFulfillment;
            $same = $sameFulfillment
                && (int) round((float) $before->unit_price * 100) === (int) round((float) $item['unit_price'] * 100);
            $rows[] = [
                'order_item_id' => $id,
                'operation' => $same ? 'unchanged' : ($before ? 'replace' : 'add'),
                'before' => $before ? ['sku' => $before->sku, 'quantity' => (int) $before->quantity] : null,
                'after' => ['sku' => $sku, 'quantity' => $quantity],
            ];
        }
        foreach ($old as $item) {
            if (! in_array((int) $item->id, $seen, true)) {
                $fulfillmentChanged = true;
                $rows[] = ['order_item_id' => (int) $item->id, 'operation' => 'remove',
                    'before' => ['sku' => $item->sku, 'quantity' => (int) $item->quantity], 'after' => null];
            }
        }
        $changed = collect($rows)->contains(fn (array $row): bool => $row['operation'] !== 'unchanged');
        $isWoo = $order->source_type === OrderSourceType::WooCommerce;
        // Local commercial adjustments need not match the original Woo amount.
        // Provider payment/refund evidence remains independently synchronized.
        // Staff product edits do not need stock approval. Protect only already
        // executed fulfillment and split orders whose physical rows differ.
        if ($fulfillmentChanged) {
            $shipment = $order->shipment;
            $committed = InventoryReservation::query()
                ->where('order_id', $order->id)->where('status', 'committed')->exists();
            $dispatched = DB::table('warehouse_dispatch_states')->where('order_id', $order->id)
                ->whereNotNull('provider_order_no')->exists()
                || DB::table('shipout_dispatch_attempts')->where('order_id', $order->id)
                    ->whereNotNull('provider_order_id')->exists()
                || DB::table('xlwms_dispatch_attempts')->where('order_id', $order->id)
                    ->whereNotNull('oms_order_no')->exists()
                || DB::table('xlwms_web_draft_attempts')->where('order_id', $order->id)
                    ->whereNotNull('oms_order_no')->exists();
            if ($order->order_status !== OrderStatus::PendingShipment || $committed || $dispatched
                || \App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch::guarded((int) $order->id)
                || \App\Modules\Logistics\Application\Xlwms\UsNyOutboundBatch::guarded((int)$order->id)
                || ($shipment && ($shipment->shipment_status !== 'pending' || $shipment->shipped_at !== null))) {
                $issues[] = '已执行的发货或仓库订单不能直接覆盖历史商品。';
            }
            if ($order->originalFulfillmentChildren()->exists()) {
                $issues[] = '多仓拆单已有独立履约明细，不能直接覆盖母单商品。';
            }
        }
        if ($changed && $order->isOperationallyArchived()) {
            $issues[] = '订单已归档，不能修改商品。';
        }
        $warehouses = [];
        $stockNote = '库存按仓库当前快照显示；预检不占用、不释放任何库存。';
        if ($includeStock && $fulfillmentChanged && $issues === []) {
            $availability = $this->availability->forProductIds(array_values(array_unique(array_map('intval', array_column($items, 'product_id')))));
            foreach ($this->availability->activeWarehouses() as $warehouse) {
                $details = [];
                foreach ($items as $item) {
                    $productId = (int) $item['product_id'];
                    $stock = collect($availability[$productId] ?? [])->firstWhere('warehouse_id', (int) $warehouse['id']);
                    $available = $stock['quantity_available'] ?? null;
                    $details[] = [
                        'product_id' => $productId, 'required' => (int) $item['quantity'],
                        'available' => $available, 'enough' => $available !== null && $available >= (int) $item['quantity'],
                    ];
                }
                $warehouses[] = [
                    'warehouse_id' => (int) $warehouse['id'], 'warehouse_name' => $warehouse['name'],
                    'warehouse_code' => $warehouse['code'],
                    'single_warehouse_candidate' => collect($details)->every(fn (array $row): bool => $row['enough']),
                    'details' => $details,
                ];
            }
        }

        return [
            'changed' => $changed, 'fulfillment_changed' => $fulfillmentChanged, 'fulfillment_only' => $isWoo,
            'can_save_direct' => $issues === [], 'requires_replan' => false,
            'can_atomic_single_replan' => false, 'can_atomic_multi_replan' => false,
            'expected_revision' => self::revisionForItems($old),
            'no_writes' => true, 'currency' => $order->currency ?? 'USD',
            'old_items_gross' => number_format($oldCents / 100, 2, '.', ''),
            'new_items_gross' => number_format($newCents / 100, 2, '.', ''),
            'gross_delta' => number_format(($newCents - $oldCents) / 100, 2, '.', ''),
            'rows' => $rows, 'issues' => array_values(array_unique($issues)),
            'stock_by_warehouse' => $warehouses, 'inventory_note' => $stockNote,
        ];
    }
}
