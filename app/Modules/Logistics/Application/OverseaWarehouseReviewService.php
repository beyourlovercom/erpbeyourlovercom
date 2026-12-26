<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Application\RolePreset;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Infrastructure\Models\OverseaWarehouseReview;
use App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation;
use App\Modules\NotificationCenter\Application\NotificationPublisher;
use App\Modules\Orders\Application\OrderWarehouseRouting;
use App\Modules\Orders\Application\OrderWorkflowStatusService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

final class OverseaWarehouseReviewService
{
    public const WAREHOUSE_CODE_BY_KEY = [
        'us-ny' => 'US-NY',
        'us-moreplus' => 'US-LA',
        'us-3sm' => 'US-SM',
        'de-tianyun' => 'DE',
        'ca' => 'CA',
    ];

    public const CARRIER_BY_CODE = [
        'US-NY' => 'USPS',
        'US-LA' => 'USPS',
        'US-SM' => 'USPS',
        'DE' => 'DHL',
        'CA' => 'Canada Post',
    ];

    public static function canonicalWarehouseCode(?string $code): ?string
    {
        $normalized = strtoupper(trim((string) $code));

        return in_array($normalized, array_values(self::WAREHOUSE_CODE_BY_KEY), true)
            ? $normalized
            : null;
    }

    public static function carrierForWarehouseCode(?string $code): ?string
    {
        $canonical = self::canonicalWarehouseCode($code);

        return $canonical !== null ? (self::CARRIER_BY_CODE[$canonical] ?? null) : null;
    }

    public function __construct(
        private readonly AssistedFulfillmentService $fulfillment,
        private readonly ShipmentService $shipments,
        private readonly OrderWorkflowStatusService $workflow,
        private readonly NotificationPublisher $notifications,
        private readonly AuditRecorder $audit,
        private readonly PendingFinalSkuMaterializer $finalSkuMaterializer,
        private readonly InventoryAvailabilityReader $availability,
        private readonly InventoryReservationRepository $reservations,
    ) {}

    public function updateDraft(Order $order, array $data, Authenticatable $actor, ?array $manualRisk = null): Order
    {
        return DB::transaction(function () use ($order, $data, $actor, $manualRisk): Order {
            $locked = Order::query()->with(['shipment.warehouse'])->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            abort_if($locked->isOperationallyArchived(), 409, '运营归档订单不可进行海外仓审核。');
            abort_unless($locked->order_status?->value === 'pending_shipment', 409, '只有待发货订单可以进行海外仓审核');
            $shipment = $locked->shipment;
            abort_unless($shipment && $shipment->warehouse_id, 409, '订单尚未分配海外仓');
            $review = $this->reviewForMutation($locked);

            if (array_key_exists('warehouse_id', $data)) {
                abort_if(isset($data['expected_warehouse_id']) && (int) $data['expected_warehouse_id'] !== (int) $shipment->warehouse_id,
                    409, '发货仓库已被其他员工修改，请核实最新记录。');
            }
            if (array_key_exists('warehouse_id', $data) && (int) $data['warehouse_id'] !== (int) $shipment->warehouse_id) {
                abort_unless(self::canonicalWarehouseCode($shipment->warehouse?->code) !== null, 422, '原仓库不是海外仓');
                abort_unless(in_array(app(OverseaWarehouseQueueQuery::class)->destination((int) $locked->id), ['review', 'exceptions'], true),
                    409, '仅待审核或未发货的异常订单可在此直接改仓。');
                $warehouse = Warehouse::query()->whereKey((int) $data['warehouse_id'])
                    ->where('is_active', true)->firstOrFail();
                $warehouseCode = self::canonicalWarehouseCode($warehouse->code);
                abort_unless($warehouseCode !== null, 422, '该订单不是海外仓订单');
                $locked = app(OrderWarehouseRouting::class)->reassignForReview($locked, $warehouse, $actor);
                $review->forceFill(['status' => 'pending', 'progress' => 'pending_review',
                    'reviewed_warehouse_id' => null, 'reviewed_by' => null, 'reviewed_at' => null])->save();
                if ($locked->workflow_status !== 'pending_review') {
                    $locked = $this->workflow->set($locked, 'pending_review', (int) $locked->workflow_revision, $actor);
                }
            }

            if (array_key_exists('carrier', $data) || array_key_exists('service', $data) || array_key_exists('tracking_number', $data)) {
                $shipmentDraft = [];
                if (array_key_exists('carrier', $data)) {
                    $shipmentDraft['carrier'] = trim((string) $data['carrier']);
                    $shipmentDraft['service'] = $data['service'] ?? null;
                    $shipmentDraft['carrier_selection_source'] = 'manual';
                }
                if (array_key_exists('service', $data) && ! array_key_exists('carrier', $data)) {
                    $shipmentDraft['service'] = $data['service'];
                }
                if (array_key_exists('tracking_number', $data)) {
                    $tracking = trim((string) ($data['tracking_number'] ?? ''));
                    $shipmentDraft['tracking_number'] = $tracking === '' ? null : $tracking;
                }
                $locked = $this->shipments->saveDraft($locked, $shipmentDraft, $actor, true, false, $manualRisk);
            }

            if (array_key_exists('progress', $data) || array_key_exists('note', $data)) {
                $review->forceFill([
                    'progress' => $data['progress'] ?? $review->progress,
                    'note' => array_key_exists('note', $data) ? $data['note'] : $review->note,
                ])->save();
            }

            return $locked->fresh(['shipment.warehouse']);
        });
    }

    public function approve(Order $order, Authenticatable $actor, ?string $note = null): array
    {
        return DB::transaction(function () use ($order, $actor, $note): array {
            $locked = Order::query()->with('shipment.warehouse')->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($locked->order_status?->value === 'pending_shipment', 409, '只有待发货订单可以审核');
            abort_if($locked->archived_at !== null || $locked->isOperationallyArchived() || $locked->trashed(), 409, '归档订单不可审核。');
            abort_unless($locked->shipment?->warehouse_id, 409, '订单尚未分配海外仓');
            abort_unless($locked->shipment->shipment_status === 'pending'
                && blank($locked->shipment->tracking_number) && $locked->shipment->shipped_at === null,
                409, '已有真实出库事实的订单不可审核。');
            $warehouseCode = self::canonicalWarehouseCode($locked->shipment->warehouse?->code);
            abort_unless($warehouseCode !== null, 422, '该订单不是海外仓订单');
            app(FulfillmentPaymentGate::class)->assertAllowed($locked);
            $review = $this->reviewForMutation($locked);
            abort_unless($review->status === 'pending', 409, '订单已审核或缺货，请先解除对应状态。');
            $carrier = self::CARRIER_BY_CODE[$warehouseCode] ?? null;
            $manualCarrier = $locked->shipment->carrier_selection_source === 'manual'
                && filled($locked->shipment->carrier);
            if (! $manualCarrier && $locked->shipment->carrier !== $carrier) {
                $this->shipments->saveDraft($locked, [
                    'carrier' => $carrier,
                    'service' => null,
                    'carrier_selection_source' => 'automatic',
                ], $actor, true);
            }
            $this->finalSkuMaterializer->heal($locked, $actor);
            $this->restoreCanadaReservation($locked, $actor);
            // Human approval is a business decision, not proof of physical stock.
            // Provider dispatch preflight retains its independent strict gates.
            $shortages = $this->stockShortages($locked);
            $before = ['status' => $review->status, 'reviewed_warehouse_id' => $review->reviewed_warehouse_id,
                'reviewed_by' => $review->reviewed_by, 'reviewed_at' => $review->reviewed_at?->toDateTimeString()];
            $review->forceFill([
                'status' => 'approved',
                'progress' => $review->progress === 'pending_review' ? 'sending_pending' : $review->progress,
                'reviewed_warehouse_id' => $locked->shipment->warehouse_id,
                'note' => $note !== null && $note !== '' ? $note : $review->note,
                'reviewed_by' => $actor->getAuthIdentifier(),
                'reviewed_at' => now(),
            ])->save();
            if (in_array($locked->workflow_status, ['pending_review', 'out_of_stock'], true)) {
                $this->workflow->set($locked, 'sending', (int) $locked->workflow_revision, $actor);
            }
            $locked->refresh();
            if ($locked->workflow_status !== 'pending_allocation') {
                AllocationFreezeLifecycle::release($locked, $actor, 'oversea_warehouse_review_approved');
            }
            $this->audit->record(
                AuditActor::user($actor, AuditSource::Web), 'oversea.review_approve',
                OverseaWarehouseReview::class, $review->getKey(), $before,
                ['status' => 'approved', 'reviewed_warehouse_id' => $locked->shipment->warehouse_id,
                    'reviewed_by' => $review->reviewed_by, 'reviewed_at' => $review->reviewed_at?->toDateTimeString(),
                    'stock_warnings' => $shortages, 'stock_certified' => false],
                'oversea_warehouse_review',
            );

            return $shortages;
        });
    }

    /** Approval is advisory for shortages; recreate a missing hold only for confirmed Canada stock.
     * Existing mismatched holds are never rewritten by approval. Dispatch still validates them.
     */
    private function restoreCanadaReservation(Order $order, Authenticatable $actor): void
    {
        if (! config('wlwy.ca_inventory_apply_enabled') || self::canonicalWarehouseCode($order->shipment?->warehouse?->code) !== 'CA'
            || $order->originalFulfillmentChildren()->exists()
            || $this->reservations->activeForOrder((int) $order->id)) {
            return;
        }
        $items = $order->items()->get(['product_id', 'quantity']);
        if ($items->isEmpty() || $items->contains(fn ($item) => ! $item->product_id || (int) $item->quantity <= 0)) {
            return;
        }
        app(UsNyAllocationReservation::class)->sync($order, (int) $order->shipment->warehouse_id, $actor, 'CA', true);
    }

    /** Same available-stock projection as allocation, aggregated per actual
     * fulfillment product (including gifts and replacements), never source SKU. */
    public function stockShortages(Order $order, bool $confirmedOnly = false): array
    {
        $order->loadMissing('shipment.warehouse');
        $warehouseId = (int) $order->shipment?->warehouse_id;
        $groups = $order->items()->get()->groupBy('product_id');
        $rows = $this->availability->forProductIds($groups->keys()->all(), $this->reservations->activeForOrder((int) $order->id));
        $messages = [];
        foreach ($groups as $productId => $items) {
            $sku = $items->first()->final_sku ?: $items->first()->sku;
            $required = (int) $items->sum('quantity');
            $row = collect($rows[$productId] ?? [])->firstWhere('warehouse_id', $warehouseId);
            $available = $row['quantity_available'] ?? null;
            if ($confirmedOnly && ($available === null || in_array($row['stock_gate_reason'] ?? null,
                ['provider_sku_not_synced', 'oms_sku_not_confirmed', 'oms_snapshot_blocked', 'oms_snapshot_not_applied'], true))) {
                continue;
            }
            if ($available === null || (int) $available < $required) {
                $actual = $available === null ? '未知' : (string) $available;
                $message = ($order->shipment?->warehouse?->name ?? '海外仓').' SKU '.$sku
                    .' 库存不足或未确认：需要 '.$required.' 件，当前可用 '.$actual.' 件';
                $canonicalSku = Product::query()->whereKey((int) $productId)->value('sku');
                if ($canonicalSku && strcasecmp((string) $canonicalSku, (string) $sku) !== 0) {
                    $other = Product::query()
                        ->where('sku', $sku)->where('id', '!=', (int) $productId)->first(['id', 'sku']);
                    if ($other) {
                        $message .= '; 订单关联 '.$canonicalSku.' (#'.$productId.'), SKU '.$sku.' 另属商品 #'.$other->id.'，请核对实际发货商品，不能混用库存';
                    }
                }
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /** Hold an unshipped overseas allocation in the canonical review ledger.
     * No Shipment/Tracking/Woo write occurs; only approved reviews may ship.
     */
    public function stockout(Order $order, Authenticatable $actor, bool $confirmedPreflight = false, bool $manualClassification = false): void
    {
        DB::transaction(function () use ($order, $actor, $confirmedPreflight, $manualClassification): void {
            $locked = Order::query()->with(['shipment.warehouse', 'externalReferences'])
                ->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            abort_if($locked->archived_at !== null || $locked->isOperationallyArchived() || $locked->trashed(), 409, '归档订单不可操作。');
            abort_unless($locked->order_status?->value === 'pending_shipment'
                && $locked->shipment?->shipment_status === 'pending'
                && blank($locked->shipment->tracking_number) && $locked->shipment->shipped_at === null,
                409, '订单已有发货事实或不在待审核状态。');
            abort_unless(self::canonicalWarehouseCode($locked->shipment->warehouse?->code) !== null, 422, '该订单不是海外仓订单');
            abort_if($locked->externalReferences->contains('provider', 'historical_logistics'), 409, '历史物流订单不可操作。');
            $review = $this->reviewForMutation($locked);
            $historicalLocalSkip = DB::table('shipout_production_batch_items')->where('order_id', $locked->id)
                ->where('status', 'skipped')->whereNull('provider_order_id')
                ->whereIn('result_code', ['SHIPOUT_R10_PHYSICAL_SKU_NOT_AVAILABLE', 'SHIPOUT_R10_INSUFFICIENT_AVAILABLE_STOCK']);
            $repair = ! $manualClassification && ! $confirmedPreflight && $review->status === 'approved' && $historicalLocalSkip->exists();
            $confirmedPreflight = $confirmedPreflight || $repair;
            $shortages = $confirmedPreflight ? $this->stockShortages($locked, true) : [];
            if ($confirmedPreflight) {
                abort_unless($review->status === 'approved'
                    && (int) $review->reviewed_warehouse_id === (int) $locked->shipment->warehouse_id
                    && $shortages !== [], 409, '当前仓库缺货事实未确认。');
                abort_if(DB::table('shipout_dispatch_attempts')->where('order_id', $locked->id)->exists()
                    || DB::table('xlwms_dispatch_attempts')->where('order_id', $locked->id)->exists()
                    || DB::table('warehouse_dispatch_states')->where('order_id', $locked->id)->exists(),
                    409, '已有仓库推送记录，须人工核对。');
            } elseif ($manualClassification) {
                abort_unless(in_array($review->status, ['pending', 'approved', 'stockout'], true),
                    409, '当前审核状态不允许标记缺货，请先处理驳回。');
                abort_if($review->status !== 'pending'
                    && (int) $review->reviewed_warehouse_id !== (int) $locked->shipment->warehouse_id,
                    409, '审核记录与当前仓库不一致，请重新审核。');
            } else {
                abort_unless($review->status === 'pending', 409, '只有待审核订单可标记缺货。');
            }
            $before = ['status' => $review->status, 'reviewed_warehouse_id' => $review->reviewed_warehouse_id];
            $review->forceFill([
                'status' => 'stockout',
                'submitted_warehouse_id' => $locked->shipment->warehouse_id,
                'progress' => 'pending_review',
                'note' => $confirmedPreflight ? implode('；', $shortages) : $review->note,
                'reviewed_warehouse_id' => $locked->shipment->warehouse_id,
                'reviewed_by' => $actor->getAuthIdentifier(),
                'reviewed_at' => now(),
            ])->save();
            if ($manualClassification || in_array($locked->workflow_status, ['pending_review', 'sending'], true)) {
                $this->workflow->set($locked, 'out_of_stock', (int) $locked->workflow_revision, $actor);
            }
            if ($repair) {
                $historicalLocalSkip->update(['status' => 'local_stockout', 'updated_at' => now()]);
            }
            $this->audit->record(
                AuditActor::user($actor, AuditSource::Web), 'oversea.review_stockout',
                OverseaWarehouseReview::class, $review->getKey(), $before,
                ['status' => 'stockout', 'reviewed_warehouse_id' => $locked->shipment->warehouse_id],
                $confirmedPreflight ? 'confirmed_local_stock_preflight' : 'oversea_warehouse_review',
            );
        });
    }

    /** Restocking is Dede's explicit stock review: it reuses the usual approval gate. */
    public function restock(Order $order, Authenticatable $actor): void
    {
        DB::transaction(function () use ($order, $actor): void {
            $locked = Order::query()->with('shipment.warehouse')->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($locked->order_status?->value === 'pending_shipment'
                && $locked->shipment?->shipment_status === 'pending'
                && blank($locked->shipment->tracking_number) && $locked->shipment->shipped_at === null,
                409, '已有出库事实的订单不可解除缺货。');
            abort_if($locked->archived_at !== null || $locked->isOperationallyArchived() || $locked->trashed(), 409, '归档订单不可操作。');
            abort_unless(self::canonicalWarehouseCode($locked->shipment?->warehouse?->code) !== null, 422, '该订单不是海外仓订单');
            abort_if($locked->externalReferences()->where('provider', 'historical_logistics')->exists(), 409, '历史物流订单不可操作。');
            abort_if($locked->shipmentAttempts()->exists()
                || DB::table('shipout_dispatch_attempts')->where('order_id', $locked->id)->exists()
                || DB::table('xlwms_dispatch_attempts')->where('order_id', $locked->id)->exists()
                || DB::table('warehouse_dispatch_states')->where('order_id', $locked->id)->exists(),
                409, '已有仓库推送记录，须先核实仓库处理结果。');
            app(FulfillmentPaymentGate::class)->assertAllowed($locked);
            $review = $this->reviewForMutation($locked);
            $currentWarehouse = (int) $locked->shipment->warehouse_id;
            $currentStockout = $review->status === 'stockout'
                && (int) $review->reviewed_warehouse_id === $currentWarehouse;
            if (! $currentStockout) {
                abort_unless($locked->workflow_status === 'out_of_stock'
                    && in_array($review->status, ['pending', 'approved', 'stockout'], true),
                    409, '只有当前仓库的缺货订单可以确认到货。');
                $before = $review->only(['status', 'submitted_warehouse_id', 'reviewed_warehouse_id', 'reviewed_by', 'reviewed_at']);
                $approved = $review->status === 'approved' && (int) $review->reviewed_warehouse_id === $currentWarehouse;
                if ($approved) {
                    $this->restoreCanadaReservation($locked, $actor);
                    $shortages = $this->stockShortages($locked);
                } else {
                    $shortages = [];
                    $review->forceFill(['status' => 'pending', 'progress' => 'pending_review',
                        'submitted_warehouse_id' => $currentWarehouse, 'reviewed_warehouse_id' => null,
                        'reviewed_by' => null, 'reviewed_at' => null])->save();
                }
                $this->workflow->set($locked, $approved ? 'sending' : 'pending_review', (int) $locked->workflow_revision, $actor);
                $this->audit->record(
                    AuditActor::user($actor, AuditSource::Web), 'oversea.review_restock_legacy',
                    OverseaWarehouseReview::class, $review->getKey(), $before,
                    ['status' => $review->status, 'reviewed_warehouse_id' => $review->reviewed_warehouse_id,
                        'stock_warnings' => $shortages, 'stock_certified' => false],
                    'legacy_manual_stockout_recovery',
                );

                return;
            }
            $review->forceFill(['status' => 'pending', 'reviewed_warehouse_id' => null,
                'reviewed_by' => null, 'reviewed_at' => null])->save();
            $this->approve($locked, $actor);
            $this->audit->record(
                AuditActor::user($actor, AuditSource::Web), 'oversea.review_restock',
                OverseaWarehouseReview::class, $review->getKey(),
                ['status' => 'stockout', 'reviewed_warehouse_id' => $locked->shipment->warehouse_id],
                ['status' => 'approved', 'reviewed_warehouse_id' => $locked->shipment->warehouse_id],
                'oversea_warehouse_review',
            );
        });
    }

    public function reopenReview(Order $order, Authenticatable $actor): Order
    {
        return DB::transaction(function () use ($order, $actor): Order {
            $locked = Order::query()->with('shipment.warehouse')->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($locked->order_status?->value === 'pending_shipment', 409, '只有待发货订单可以重新审核');
            abort_unless($locked->shipment?->warehouse_id, 409, '订单尚未分配海外仓');
            $review = $this->reviewForMutation($locked);
            $before = ['status' => $review->status, 'reviewed_warehouse_id' => $review->reviewed_warehouse_id,
                'reviewed_by' => $review->reviewed_by, 'reviewed_at' => $review->reviewed_at?->toDateTimeString()];
            $review->forceFill([
                'status' => 'pending',
                'progress' => 'pending_review',
                'reviewed_warehouse_id' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ])->save();
            if ($locked->workflow_status === 'sending') {
                $this->workflow->set($locked, 'pending_review', (int) $locked->workflow_revision, $actor);
            }
            $this->audit->record(
                AuditActor::user($actor, AuditSource::Web), 'oversea.review_reopen',
                OverseaWarehouseReview::class, $review->getKey(), $before,
                ['status' => 'pending', 'reviewed_warehouse_id' => null,
                    'reviewed_by' => null, 'reviewed_at' => null],
                'oversea_warehouse_review',
            );

            return $locked->fresh(['shipment.warehouse']);
        });
    }

    public function reject(Order $order, string $note, Authenticatable $actor): void
    {
        DB::transaction(function () use ($order, $note, $actor): void {
            $locked = Order::query()->with('shipment.warehouse')->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($locked->order_status?->value === 'pending_shipment', 409, '只有待发货订单可以驳回');
            abort_unless($locked->shipment?->warehouse_id, 409, '订单尚未分配海外仓');
            $review = $this->reviewForMutation($locked);
            $before = ['status' => $review->status, 'note' => $review->note];
            $review->forceFill([
                'status' => 'rejected',
                'note' => $note,
                'reviewed_warehouse_id' => $locked->shipment->warehouse_id,
                'reviewed_by' => $actor->getAuthIdentifier(),
                'reviewed_at' => now(),
            ])->save();

            // The live review row may be reset after Vita reassigns the order;
            // the rejection and its human reason must remain in durable audit.
            $this->audit->record(
                AuditActor::user($actor, AuditSource::Web), 'oversea.review_reject',
                OverseaWarehouseReview::class, $review->getKey(), $before,
                ['status' => 'rejected', 'reason' => $note,
                    'reviewed_warehouse_id' => $locked->shipment->warehouse_id],
                'oversea_warehouse_review',
            );

            $cleared = $this->fulfillment->saveDraft($locked, [
                'warehouse_id' => null,
                'carrier' => null,
                'service' => null,
            ], $actor);
            $cleared->shipment?->forceFill([
                'warehouse_selection_source' => null,
                'carrier_selection_source' => null,
            ])->save();
            if ($locked->workflow_status === 'pending_review') {
                $this->workflow->set($locked, 'pending_allocation', (int) $locked->workflow_revision, $actor);
            }

            User::query()->where('is_active', true)
                ->whereHas('roles', fn ($q) => $q->where('key', RolePreset::Operations->roleKey()))
                ->get()
                ->each(fn (User $user) => $this->notifications->publishToUser($user, [
                    'category' => 'logistics',
                    'title' => '海外仓分配被驳回',
                    'message' => "订单 {$locked->erp_order_id} 被 Dede 驳回：{$note}",
                    'action_url' => '/logistics/wait-stock',
                    'entity_type' => 'order',
                    'entity_id' => (string) $locked->getKey(),
                    'actor_name' => $actor->name ?? null,
                ]));
        });
    }

    private function reviewForMutation(Order $order): OverseaWarehouseReview
    {
        AllocationCostReviewHold::assertReleased($order);
        abort_if($order->originalFulfillmentChildren()->exists(), 409, '拆单母订单仅汇总，不能直接审核。');
        $review = OverseaWarehouseReview::query()->where('order_id', $order->getKey())->lockForUpdate()->first();
        if ($review) {
            return $review;
        }

        return OverseaWarehouseReview::query()->create([
            'order_id' => $order->getKey(),
            'submitted_warehouse_id' => $order->shipment?->warehouse_id,
            'status' => 'pending',
            'progress' => 'pending_review',
        ]);
    }
}
