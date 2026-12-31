<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\B2b\Application\Wallet\DropshippingWallet;
use App\Modules\Inventory\Application\Contracts\WarehouseLotConsumptionCapture;
use App\Modules\Inventory\Application\Contracts\WarehouseLotReconciliationRequired;
use App\Modules\Inventory\Application\ProductPackagingStandardReader;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\Domestic\DomesticCarrierDefaults;
use App\Modules\Logistics\Application\Domestic\DomesticDispatchEligibility;
use App\Modules\Logistics\Application\ShipOut\ShipOutAttemptLedger;
use App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch;
use App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation;
use App\Modules\Logistics\Application\Xlwms\UsNyOutboundBatch;
use App\Modules\Logistics\Infrastructure\Models\LogisticsReview;
use App\Modules\Logistics\Infrastructure\Models\LogisticsReviewHistory;
use App\Modules\Logistics\Infrastructure\Models\ShipmentAttempt;
use App\Modules\Logistics\Infrastructure\Models\ShipmentItemPackagingSnapshot;
use App\Modules\Orders\Application\DomesticShippingHold;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Application\OrderStatus;
use App\Modules\Orders\Application\OrderWorkflowStatusService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Sync\Application\ManualSyncService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class ShipmentService
{
    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly ManualSyncService $manualSync,
        private readonly ProductPackagingStandardReader $packagingStandards,
        private readonly WarehouseLotConsumptionCapture $lotConsumptions,
        private readonly ShipmentCompletionSemantics $completionSemantics,
        private readonly ShipmentAggregateStatusService $aggregateStatus,
        private readonly CarrierServiceCatalog $carrierServices,
        private readonly CarrierRoutingPolicy $carrierRouting,
        private readonly FulfillmentPaymentGate $paymentGate,
        private readonly WarehouseFinalSkuResolver $finalSkus,
    ) {}

    public function saveDraft(Model $order, array $attributes, ?Authenticatable $actor, bool $allowUnreservedAllocation = false, bool $canonicalAllocation = false, ?array $manualRisk = null, bool $confirmedTrackingEntry = false): Model
    {
        return $this->saveDraftInternal($order, $attributes, $actor, $allowUnreservedAllocation, $canonicalAllocation, $manualRisk, false, $confirmedTrackingEntry);
    }

    /** Caller must first verify the account/order/parcel identity independently. */
    public function saveVerifiedSpeedaTrackingDraft(Model $order, string $tracking): Model
    {
        return $this->saveDraftInternal($order, ['tracking_number' => $tracking], null, false, false, null, true);
    }

    private function saveDraftInternal(Model $order, array $attributes, ?Authenticatable $actor, bool $allowUnreservedAllocation, bool $canonicalAllocation, ?array $manualRisk, bool $verifiedSpeedaTrackingOnly = false, bool $confirmedTrackingEntry = false): Model
    {
        return $this->writeTransaction(function () use ($order, $attributes, $actor, $allowUnreservedAllocation, $canonicalAllocation, $manualRisk, $verifiedSpeedaTrackingOnly, $confirmedTrackingEntry): Model {
            $orderClass = get_class($order);
            $lockedOrder = $orderClass::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            AllocationFreezeLifecycle::assertFulfillmentAllowed($lockedOrder, $actor, $attributes['warehouse_id'] ?? null);
            $historyCa = CanadaOutboundBatch::guarded((int) $lockedOrder->id);
            $historyNy = UsNyOutboundBatch::guarded((int) $lockedOrder->id);
            $localTrackingOnly = $manualRisk !== null && $actor !== null && array_keys($attributes) === ['tracking_number'];
            if (! $localTrackingOnly) {
                abort_if($historyCa, 409, '加拿大仓已有推送或待核实记录，禁止覆盖发货草稿。');
                abort_if($historyNy, 409, '美东仓订单正在推送或待核实，禁止覆盖发货草稿。');
            }
            abort_if(DomesticShippingHold::isHeld($lockedOrder->workflow_status), 409, '冻结发货订单请先恢复待发货再保存履约草稿。');
            $this->assertNoPendingReview($lockedOrder);
            $this->paymentGate->assertAllowed($lockedOrder);
            abort_unless($lockedOrder->order_status?->value === 'pending_shipment', 409, '只有待发货订单可以保存履约草稿');

            $shipment = $verifiedSpeedaTrackingOnly
                ? $lockedOrder->shipment()->lockForUpdate()->firstOrFail()
                : $lockedOrder->shipment()->firstOrCreate(['order_id' => $lockedOrder->getKey()]);
            $before = $this->snapshot($shipment);
            if ($verifiedSpeedaTrackingOnly) {
                // All shared payment, hold, review, allocation and historical
                // gates above remain in force. Do not rerun carrier routing,
                // SKU assignment, reservations or packaging snapshot writers.
                abort_unless($lockedOrder instanceof Order
                    && $shipment->carrier === '4PX'
                    && $shipment->warehouse?->code === 'FACTORY'
                    && $shipment->warehouse?->is_active
                    && $shipment->shipment_status === 'pending'
                    && $shipment->shipped_at === null
                    && app(DomesticDispatchEligibility::class)->blockers($lockedOrder) === []
                    && app(DomesticCarrierDefaults::class)->ready($lockedOrder)
                    && ! $lockedOrder->activeFulfillmentChildren()->exists()
                    && ! $lockedOrder->externalReferences()->where('provider', 'historical_logistics')->exists(), 409, '订单已不属于可自动回填的4PX待发货范围');
                abort_if(DB::table('warehouse_dispatch_states')->where('shipment_id', $shipment->id)->exists(),
                    409, '本单有独立仓库提交记录，请人工核对');
                $this->assertRouteMatchesRealWarehouse($lockedOrder, $shipment->warehouse_id);
                $tracking = $this->canonicalTrackingNumber($attributes['tracking_number']);
                abort_unless(filled($tracking) && (blank($shipment->tracking_number) || $shipment->tracking_number === $tracking), 409, '自动回填禁止覆盖已有不同单号');
                abort_if(DB::table('shipments')->where('tracking_number', $tracking)->where('id', '!=', $shipment->id)->exists(),
                    409, '该 Tracking 已关联其他订单');
                if ($shipment->tracking_number !== $tracking) {
                    $shipment->forceFill(['tracking_number' => $tracking])->save();
                    $this->record(null, 'shipment.fulfillment_draft_saved', $shipment, $before, $this->snapshot($shipment), 'verified_speeda_tracking_only');
                }

                return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync']);
            }
            // Recording a real Tracking draft is not a warehouse submission.
            // Do not relabel warehouse/carrier/SKU or touch inventory when acknowledging historical risk.
            $shortage = $localTrackingOnly ? $this->stockoutRiskFacts($lockedOrder) : [];
            if ($localTrackingOnly && ($historyCa || $historyNy || $shortage !== [])) {
                abort_unless($shipment->shipment_status === 'pending' && $shipment->shipped_at === null, 409, '已出库订单请使用物流单号修正入口。');
                $tracking = $this->canonicalTrackingNumber($attributes['tracking_number']);
                $id = (int) $lockedOrder->id;
                $ca = DB::table('wlwy_ca_batch_items')->where('order_id', $id)->where('dry_run', false)
                    ->orderBy('id')->lockForUpdate()->get(['id', 'status', 'updated_at']);
                $ny = DB::table('xlwms_ny_dispatch_batch_items as i')->join('xlwms_ny_dispatch_batches as b', 'b.id', '=', 'i.batch_id')
                    ->where('i.order_id', $id)->where('b.dry_run', false)->orderBy('i.id')->lockForUpdate()
                    ->get(['i.id', 'i.status', 'i.updated_at']);
                abort_if($ca->contains(fn ($r) => in_array($r->status, ['queued', 'in_flight'], true))
                    || $ny->contains(fn ($r) => in_array($r->status, ['queued', 'processing'], true)),
                    409, '本单推送正在执行，请等待本次请求结束。');
                abort_if(filled($tracking) && DB::table('shipments')->where('tracking_number', $tracking)->where('order_id', '!=', $id)->exists(),
                    409, '该 Tracking 已关联其他订单，请核实真实单号。');
                $this->assertRouteMatchesRealWarehouse($lockedOrder, $shipment->warehouse_id);
                $warnings = [];
                if ($historyCa || $historyNy) {
                    $warnings[] = '存在美东或加拿大历史仓库提交记录；本次只保存人工核对的物流单号，不新建仓库订单，不修改原仓及库存。';
                }
                if ($shortage !== []) {
                    $warnings[] = '订单或母单有缺货标记；本次仅暂存人工核实的物流单号，不确认发货、不调整库存。';
                }
                ManualBusinessRisk::confirm($lockedOrder, $actor, 'tracking_draft',
                    ['tracking_number' => $tracking, 'intent' => $manualRisk['intent']],
                    ['shipment' => $before, 'workflow_revision' => $lockedOrder->workflow_revision, 'routing_revision' => $lockedOrder->routing_revision,
                        'ca' => $ca->all(), 'ny' => $ny->all(), 'stockout' => $shortage],
                    $warnings,
                    $manualRisk['confirmation']);
                $shipment->forceFill(['tracking_number' => $tracking, 'handled_by' => $actor->getAuthIdentifier()])->save();
                $this->record($actor, 'shipment.fulfillment_draft_saved', $shipment, $before, [...$this->snapshot($shipment), ...($confirmedTrackingEntry && ! Email\ShippingNoticeTracking::valid((string) $before['tracking_number']) && filled($tracking) ? ['tracking_entry_authoritative' => true, ...app(Email\ShippingEmailCenter::class)->auditMarker($shipment, 'manual_tracking_entry')] : [])], 'manual_confirmed_tracking_risk');

                return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync']);
            }
            $originalWarehouseId = (int) $shipment->warehouse_id;
            $warehouseProvided = array_key_exists('warehouse_id', $attributes);
            $carrierProvided = array_key_exists('carrier', $attributes) || array_key_exists('service', $attributes);
            $trackingNumber = array_key_exists('tracking_number', $attributes)
                ? $this->canonicalTrackingNumber($attributes['tracking_number'])
                : $shipment->tracking_number;
            $selectedWarehouseId = $warehouseProvided ? $attributes['warehouse_id'] : $shipment->warehouse_id;
            if (! $canonicalAllocation) {
                $this->assertNoUnreviewedRootWarehouseChange($lockedOrder, $originalWarehouseId, $selectedWarehouseId);
            }
            $this->assertRouteMatchesRealWarehouse($lockedOrder, $selectedWarehouseId);
            $automaticRoute = $this->automaticRoute($lockedOrder, $selectedWarehouseId);
            $explicitCarrier = array_key_exists('carrier', $attributes) && trim((string) $attributes['carrier']) !== '';
            $selectedCarrier = $explicitCarrier
                ? trim((string) $attributes['carrier'])
                : (trim((string) $shipment->carrier) !== '' && ! $warehouseProvided ? trim((string) $shipment->carrier) : trim((string) ($automaticRoute['carrier'] ?? '')));
            $carrierChanged = $selectedCarrier !== trim((string) $shipment->carrier);
            $selectedService = array_key_exists('service', $attributes) && trim((string) $attributes['service']) !== ''
                ? $attributes['service']
                : ($explicitCarrier ? null : ($carrierChanged || $warehouseProvided ? ($automaticRoute['service'] ?? null) : $shipment->service));
            $effectiveCarrierProvided = $carrierProvided || $selectedCarrier !== '';
            $normalizedService = $effectiveCarrierProvided
                ? $this->normalizeCarrierService($lockedOrder, $selectedCarrier, $selectedService, $shipment->carrier_service_id)
                : ['service' => $shipment->service, 'carrier_service_id' => $shipment->carrier_service_id];
            $automaticSelection = $this->matchesAutomaticRoute($selectedCarrier, $normalizedService['service'], $automaticRoute);
            $shipment->fill([
                'shipment_status' => 'pending',
                'warehouse_id' => $selectedWarehouseId,
                'warehouse_selection_source' => $warehouseProvided
                    ? ($attributes['warehouse_selection_source'] ?? 'manual')
                    : $shipment->warehouse_selection_source,
                'carrier' => $selectedCarrier !== '' ? $selectedCarrier : null,
                'service' => $normalizedService['service'],
                'carrier_service_id' => $normalizedService['carrier_service_id'],
                'carrier_selection_source' => $selectedCarrier !== ''
                    ? (($carrierProvided && ($attributes['carrier_selection_source'] ?? null) === 'manual')
                        ? 'manual' : ($automaticSelection ? 'automatic' : ($attributes['carrier_selection_source'] ?? 'manual')))
                    : null,
                'tracking_number' => $trackingNumber,
                'logistics_note' => array_key_exists('logistics_note', $attributes) ? $attributes['logistics_note'] : $shipment->logistics_note,
                'handled_by' => $actor?->getAuthIdentifier(),
            ]);
            // An acknowledged or unresolved Speeda submission must be reconciled
            // before a carrier, service or warehouse change. Tracking-only drafts
            // are still handled by the existing canonical gate.
            if ($shipment->isDirty(['carrier', 'service', 'carrier_service_id', 'warehouse_id'])) {
                abort_if(DB::table('warehouse_dispatch_states')->where('shipment_id', $shipment->id)
                    ->where('provider', 'speeda')->exists(), 409, '速达已有建单或待核实记录，请先核对原单，不得改物流商、渠道或仓库。');
            }
            $changed = $shipment->isDirty();
            $shipment->save();
            $this->syncFinalSkusForWarehouse($lockedOrder, $originalWarehouseId, (int) $shipment->warehouse_id, $allowUnreservedAllocation);
            if ($warehouseProvided && config('xlwms.us_ny_inventory_physical_apply_enabled', false)) {
                app(UsNyAllocationReservation::class)
                    ->sync($lockedOrder, (int) $shipment->warehouse_id, $actor, 'US-NY', $allowUnreservedAllocation);
            }
            if ($warehouseProvided && config('wlwy.ca_inventory_apply_enabled')) {
                app(UsNyAllocationReservation::class)
                    ->sync($lockedOrder, (int) $shipment->warehouse_id, $actor, 'CA', $allowUnreservedAllocation);
            }
            $this->syncPackagingSnapshots($lockedOrder, $shipment);

            if ($changed) {
                $this->record($actor, 'shipment.fulfillment_draft_saved', $shipment, $before, [...$this->snapshot($shipment), ...($confirmedTrackingEntry && $actor !== null && array_keys($attributes) === ['tracking_number'] && ! Email\ShippingNoticeTracking::valid((string) $before['tracking_number']) && filled($trackingNumber) ? ['tracking_entry_authoritative' => true, ...app(Email\ShippingEmailCenter::class)->auditMarker($shipment, 'manual_tracking_entry')] : [])], 'manual_fulfillment_draft');
            }

            return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync']);
        });
    }

    /**
     * A queue-only route cannot authorize shipment from a different real
     * warehouse. Actual physical allocation is a separate auditable action.
     */
    private function assertRouteMatchesRealWarehouse(Model $order, $warehouseId): void
    {
        $route = strtoupper(trim((string) ($order->routing_warehouse_code ?? '')));
        if ($route === '') {
            return; // Existing physical allocations are not backfilled or changed.
        }
        $expected = $route === 'OUTSOURCE' ? 'FACTORY' : $route;
        $physical = $warehouseId
            ? Warehouse::query()->whereKey((int) $warehouseId)->value('code')
            : null;
        abort_unless($physical && strtoupper($physical) === $expected,
            409, '所属分仓与实际发货仓不一致。请先完成真实分仓和仓库审核；不得从原仓发货。');
    }

    public function markShipped(Model $order, array $attributes, ?Authenticatable $actor, ?int $verifiedShipOutAttemptId = null, ?array $manualRisk = null): Model
    {
        return $this->writeTransaction(function () use ($order, $attributes, $actor, $verifiedShipOutAttemptId, $manualRisk): Model {
            $orderClass = get_class($order);
            $lockedOrder = $orderClass::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            if (OverseaShipmentCompletion::enabled() && $lockedOrder instanceof Order
                && OverseaShipmentCompletion::hasOverseaShipment($lockedOrder)) {
                $parent = $lockedOrder->fulfillmentParent()->withTrashed()->first();
                abort_if(OverseaShipmentCompletion::blocksTerminal($lockedOrder)
                    || ($parent && OverseaShipmentCompletion::blocksTerminal($parent)), 409, '受保护订单不能确认海外发货。');
            }
            AllocationFreezeLifecycle::assertFulfillmentAllowed($lockedOrder, $actor, $attributes['warehouse_id'] ?? null);
            abort_if(DomesticShippingHold::isHeld($lockedOrder->workflow_status), 409, '冻结发货订单请先恢复待发货再确认发货。');
            // Split children own dispatch progress. A stale root allocation or shortage
            // label cannot suspend an independent segment; explicit exception holds remain.
            $stockoutFacts = $manualRisk !== null && $actor !== null && $verifiedShipOutAttemptId === null
                ? $this->stockoutRiskFacts($lockedOrder) : [];
            $stockoutConfirmed = $stockoutFacts !== [];
            $parentBlockingStatuses = $stockoutConfirmed ? OrderManualHoldStatus::CODES : [...OrderManualHoldStatus::CODES, 'out_of_stock'];
            $ownBlockingStatuses = $stockoutConfirmed ? [...OrderManualHoldStatus::CODES, 'pending_allocation'] : [...OrderManualHoldStatus::CODES, 'out_of_stock', 'pending_allocation'];
            abort_if(in_array($lockedOrder->workflow_status, $ownBlockingStatuses, true)
                || $lockedOrder->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists()
                || $lockedOrder->fulfillmentParent()->where(function ($parent) use ($parentBlockingStatuses): void {
                    $parent->whereIn('workflow_status', $parentBlockingStatuses)
                        ->orWhereHas('operationalMarkers', fn ($m) => $m
                            ->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS));
                })->exists(),
                409, '该订单正在异常处理，请先解除异常再确认发货。');
            $this->assertNoPendingReview($lockedOrder);
            $wallet = app(DropshippingWallet::class);
            // An identical recorded shipment may be read, never rewritten.
            if (config('b2b_wallet.enabled') && config('b2b_wallet.dispatch_enabled') && $lockedOrder instanceof Order
                && $wallet->canReplayShipment($lockedOrder, $attributes)) {
                $wallet->afterShipmentConfirmed($lockedOrder);

                return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync', 'financials', 'costEntries']);
            }
            $this->paymentGate->assertConfirmationAllowed($lockedOrder);
            $shipment = $lockedOrder->shipment()->firstOrCreate(['order_id' => $lockedOrder->getKey()]);
            abort_if($verifiedShipOutAttemptId !== null && strtoupper((string) $shipment->warehouse?->code) !== 'US-LA',
                409, 'OMS 核验对应的实际发货仓已变化，请重新核实。');
            if (strtoupper((string) $shipment->warehouse?->code) === 'US-LA') {
                $active = ShipOutAttemptLedger::active((int) $lockedOrder->id)->first();
                abort_if($verifiedShipOutAttemptId !== null && (int) ($active->id ?? 0) !== $verifiedShipOutAttemptId,
                    409, 'OMS 核验对应的履约尝试已变化，请重新核实。');
                abort_if($active && $active->retry_of_attempt_id !== null && in_array($active->status, ['in_flight', 'sent_once'], true),
                    409, '人工重推请求正在提交，请先核实结果再确认出库。');
            }
            $alreadyCompleted = OverseaShipmentCompletion::enabled() && $lockedOrder instanceof Order
                && in_array($lockedOrder->order_status?->value, ['completed', 'completed_delivered'], true)
                && $shipment->shipment_status === 'shipped' && $shipment->shipped_at
                && OverseaShipmentCompletion::hasOverseaShipment($lockedOrder);
            $alreadyShipped = $shipment->shipment_status === 'shipped'
                && ($lockedOrder->order_status?->value === 'shipped' || $alreadyCompleted);
            $before = $this->snapshot($shipment);
            $originalWarehouseId = (int) $shipment->warehouse_id;
            $trackingNumber = $this->canonicalTrackingNumber($attributes['tracking_number'] ?? null);
            $selectedWarehouseId = $attributes['warehouse_id'] ?? $shipment->warehouse_id;
            if (! $alreadyShipped) {
                $this->assertNoUnreviewedRootWarehouseChange($lockedOrder, $originalWarehouseId, $selectedWarehouseId);
            }
            if (! $alreadyShipped && $shipment->warehouse_selection_source === 'manual_route_only'
                && ! $selectedWarehouseId) {
                abort(409, '所属分仓仅用于定位队列，真实发货前必须完成实际仓库分配及审核。');
            }
            if (! $alreadyShipped) {
                $this->assertRouteMatchesRealWarehouse($lockedOrder, $selectedWarehouseId);
                $this->assertWarehouseShippingApproval($lockedOrder, $shipment, $selectedWarehouseId, $stockoutConfirmed);
            }
            $automaticRoute = $this->automaticRoute($lockedOrder, $selectedWarehouseId);
            $explicitCarrier = array_key_exists('carrier', $attributes) && trim((string) $attributes['carrier']) !== '';
            $selectedCarrier = $explicitCarrier
                ? trim((string) $attributes['carrier'])
                : (trim((string) $shipment->carrier) !== '' ? trim((string) $shipment->carrier) : trim((string) ($automaticRoute['carrier'] ?? '')));
            $selectedService = array_key_exists('service', $attributes) && trim((string) $attributes['service']) !== ''
                ? $attributes['service']
                : (($shipment->service && ! $explicitCarrier)
                    ? $shipment->service
                    // A warehouse-confirmed UPS/FedEx carrier cannot inherit
                    // a USPS Priority recommendation from the selected warehouse.
                    : ((! $explicitCarrier || strcasecmp($selectedCarrier, trim((string) ($automaticRoute['carrier'] ?? ''))) === 0)
                        ? ($automaticRoute['service'] ?? null) : null));
            // Carrier service IDs are bound to a carrier. Never carry a stored
            // USPS service ID into a provider-confirmed UPS/FedEx shipment.
            $serviceId = strcasecmp($selectedCarrier, trim((string) $shipment->carrier)) === 0
                ? $shipment->carrier_service_id : null;
            $normalizedService = $this->normalizeCarrierService($lockedOrder, $selectedCarrier, $selectedService, $serviceId);
            $automaticSelection = $this->matchesAutomaticRoute($selectedCarrier, $normalizedService['service'], $automaticRoute);
            $preserveRecommendedSource = $shipment->warehouse_selection_source === 'recommended'
                && (int) $shipment->warehouse_id === (int) $selectedWarehouseId;
            if ($stockoutConfirmed) {
                abort_unless($lockedOrder->order_status?->value === 'pending_shipment'
                    && $shipment->shipment_status === 'pending' && $shipment->shipped_at === null
                    && filled($trackingNumber) && $selectedWarehouseId
                    && (int) $selectedWarehouseId === (int) $shipment->warehouse_id, 409, '请先核实实际出库、原仓及真实物流单号。');
                $descriptor = $this->actualShipmentRisk($lockedOrder, $shipment, $attributes, $manualRisk['batch_context'] ?? null);
                ManualBusinessRisk::confirm($lockedOrder, $actor, $descriptor['action'], $descriptor['payload'],
                    $descriptor['facts'], $descriptor['warnings'], $manualRisk['confirmation']);
                // Clear only this fulfillment's obsolete shortage classification.
                // Never change a sibling or parent's shortage decision.
                if ($lockedOrder->workflow_status === 'out_of_stock') {
                    app(OrderWorkflowStatusService::class)->set($lockedOrder, 'sending', (int) $lockedOrder->workflow_revision, $actor);
                    $lockedOrder->refresh();
                }
                $lockedOrder->operationalMarkers()->whereIn('marker', ['domestic_stockout', 'stockout'])->delete();
            }
            $shipment->fill([
                'shipment_status' => 'shipped',
                'warehouse_id' => $selectedWarehouseId,
                'warehouse_selection_source' => array_key_exists('warehouse_id', $attributes) && $attributes['warehouse_id'] !== null
                    ? ($preserveRecommendedSource ? 'recommended' : 'manual')
                    : $shipment->warehouse_selection_source,
                'carrier' => $selectedCarrier,
                'service' => $normalizedService['service'],
                'carrier_service_id' => $normalizedService['carrier_service_id'],
                'carrier_selection_source' => $automaticSelection ? 'automatic' : 'manual',
                'tracking_number' => $trackingNumber ?: null,
                'shipped_at' => $attributes['shipped_at'],
                'logistics_note' => $attributes['logistics_note'] ?? null,
                'handled_by' => $actor?->getAuthIdentifier(),
            ]);
            $changed = $shipment->isDirty() || ! $alreadyShipped;
            $shipment->save();
            if (! $alreadyShipped) {
                $this->syncFinalSkusForWarehouse($lockedOrder, $originalWarehouseId, (int) $shipment->warehouse_id);
                $this->syncPackagingSnapshots($lockedOrder, $shipment);
            }
            if (! $alreadyShipped && config('xlwms.us_ny_inventory_physical_apply_enabled', false)) {
                app(UsNyAllocationReservation::class)
                    ->commit($lockedOrder, (int) $shipment->warehouse_id, $actor);
            }
            if (! $alreadyShipped && config('wlwy.ca_inventory_apply_enabled')) {
                app(UsNyAllocationReservation::class)
                    ->commit($lockedOrder, (int) $shipment->warehouse_id, $actor, 'CA');
            }
            if (! $alreadyCompleted && $lockedOrder->order_status?->value !== 'shipped') {
                $lockedOrder->forceFill(['order_status' => 'shipped'])->save();
            }
            if ((bool) config('warehouse_storage_aging.fifo_consumption_enabled', false)) {
                try {
                    // A nested transaction isolates all ancillary cost writes, including aging accruals.
                    DB::transaction(fn () => $this->lotConsumptions->captureForShipment($shipment));
                } catch (WarehouseLotReconciliationRequired $exception) {
                    // Authorized manual confirmation and the exact, verified current ShipOut
                    // outbound both establish a physical shipment fact. A known financial
                    // evidence gap is reconciled independently; never defer identity, permission,
                    // provider proof or arbitrary infrastructure/integrity failures.
                    if ($actor === null && $verifiedShipOutAttemptId === null) {
                        throw $exception;
                    }
                    $this->record($actor, 'shipment.warehouse_cost_reconciliation_pending', $shipment, [], [
                        'warehouse_id' => (int) $shipment->warehouse_id,
                        'status' => 'pending_reconciliation',
                        'outcome' => 'pending_reconciliation',
                        'reason_code' => $exception->reasonCode,
                        'blockers' => $exception->blockers,
                    ], 'warehouse_cost_reconciliation_pending');
                }
            }
            if ($trackingNumber) {
                $this->manualSync->ensurePending($lockedOrder, $actor);
            }
            if ($changed) {
                $this->record($actor, 'shipment.marked_shipped', $shipment, $before, [...$this->snapshot($shipment), ...(! $alreadyShipped && $before['shipment_status'] === 'pending' && $before['shipped_at'] === null && filled($trackingNumber) ? app(Email\ShippingEmailCenter::class)->auditMarker($shipment, 'manual_confirm_ship', $before['tracking_number']) : [])], 'manual_fulfillment');
            }
            $this->aggregateStatus->reconcile($lockedOrder, $actor, promoteOversea: filled($trackingNumber));
            if ($lockedOrder instanceof Order && config('b2b_wallet.dispatch_enabled') && config('b2b_wallet.enabled')) {
                $wallet->afterShipmentConfirmed($lockedOrder);
            }

            return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync', 'financials', 'costEntries']);
        });
    }

    /**
     * One physical warehouse selection determines every current order-line SKU.
     * A previously allocated shipment cannot carry its old physical SKU into
     * a different warehouse when the new mapping is missing or unverified.
     */
    private function syncFinalSkusForWarehouse(Model $order, int $previousWarehouseId, int $selectedWarehouseId, bool $manualAllocation = false): void
    {
        if ($selectedWarehouseId < 1) {
            return;
        }

        $moved = $previousWarehouseId > 0 && $previousWarehouseId !== $selectedWarehouseId;
        foreach ($order->items()->lockForUpdate()->get() as $item) {
            $mapped = $this->finalSkus->expected((int) $item->product_id, $selectedWarehouseId);
            if ($mapped === null) {
                if ($manualAllocation && (config('warehouse_final_sku.require_verified_mapping') || ($moved && filled($item->final_sku)))) {
                    $code = (string) Warehouse::query()->whereKey($selectedWarehouseId)->value('code');
                    $canonical = (string) Product::query()->whereKey($item->product_id)->value('sku');
                    $sku = $this->finalSkus->resolveForAllocation((int) $item->product_id, $code, $canonical, true);
                    abort_if(trim($sku) === '' || strcasecmp($sku, 'gift') === 0, 422, '请选择真实 ERP 商品 SKU');
                    $item->forceFill(['sku' => $sku, 'resolved_fulfillment_sku' => $sku, 'final_sku' => null])->save();

                    continue;
                }
                abort_if((bool) config('warehouse_final_sku.require_verified_mapping')
                    || ($moved && filled($item->final_sku)), 422,
                    '目标仓库没有经过确认的商品 SKU 映射，不能沿用原仓 SKU');
                // Transitional legacy orders with no physical SKU assignment
                // may still be re-routed, but never acquire a false final SKU.
                if ($moved && filled($item->source_sku)) {
                    $item->forceFill([
                        'sku' => $item->source_sku,
                        'resolved_fulfillment_sku' => $item->source_sku,
                        'final_sku' => null,
                    ])->save();
                }

                continue;
            }

            if ($item->final_sku === $mapped) {
                continue;
            }

            $item->forceFill([
                'source_sku' => $item->source_sku ?: $item->sku,
                'source_product_id' => $item->source_product_id ?: $item->product_id,
                'source_product_summary' => $item->source_product_summary ?: $item->product_summary,
                'sku' => $mapped,
                'resolved_fulfillment_sku' => $mapped,
                'final_sku' => $mapped,
            ])->save();
        }
    }

    public function updateTracking(Model $order, string $trackingNumber, ?Authenticatable $actor): Model
    {
        $trackingNumber = $this->canonicalTrackingNumber($trackingNumber);
        abort_unless($trackingNumber !== null, 422, '追踪号只能填写单号本体，备注请填写到物流备注');

        return $this->writeTransaction(function () use ($order, $trackingNumber, $actor): Model {
            $orderClass = get_class($order);
            $lockedOrder = $orderClass::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            $this->assertNoPendingReview($lockedOrder);
            abort_unless(in_array($shipment->shipment_status, ['shipped', 'exception'], true), 409, '只有已发货或异常状态的物流单可更新追踪号');
            $before = $this->snapshot($shipment);
            $shipment->fill(['tracking_number' => $trackingNumber]);
            $changed = $shipment->isDirty();
            $shipment->save();
            // A previously verified Woo Tracking number is no longer authoritative
            // after the Shipment number changes; reopen only on an actual edit.
            if ($changed) {
                $this->manualSync->reopen($lockedOrder, $actor, 'Tracking number changed; website verification required');
                $this->record($actor, 'shipment.tracking_updated', $shipment, $before, [...$this->snapshot($shipment), ...(! Email\ShippingNoticeTracking::valid((string) $before['tracking_number']) && $before['shipped_at'] !== null ? app(Email\ShippingEmailCenter::class)->auditMarker($shipment, 'manual_tracking_entry') : [])], 'tracking_update');
            } else {
                $this->manualSync->ensurePending($lockedOrder, $actor);
            }
            $this->aggregateStatus->reconcile($lockedOrder, $actor);

            return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync']);
        });
    }

    public function markException(Model $order, string $note, ?Authenticatable $actor): Model
    {
        return $this->writeTransaction(function () use ($order, $note, $actor): Model {
            $orderClass = get_class($order);
            $lockedOrder = $orderClass::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            $this->assertNoPendingReview($lockedOrder);
            if ($shipment->shipment_status === 'exception') {
                return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync']);
            }
            abort_unless($shipment->shipment_status === 'shipped', 409, '只有运输中的物流单可标记异常');
            $before = $this->snapshot($shipment);
            $shipment->fill(['shipment_status' => 'exception', 'logistics_note' => $note]);
            $shipment->save();
            $this->record($actor, 'shipment.exception_marked', $shipment, $before, $this->snapshot($shipment), 'logistics_exception');
            $this->aggregateStatus->reconcile($lockedOrder, $actor);

            return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync']);
        });
    }

    public function resolveException(Model $order, ?Authenticatable $actor): Model
    {
        return $this->writeTransaction(function () use ($order, $actor): Model {
            $orderClass = get_class($order);
            $lockedOrder = $orderClass::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            $this->assertNoPendingReview($lockedOrder);
            if ($shipment->shipment_status === 'shipped') {
                return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync']);
            }
            abort_unless($shipment->shipment_status === 'exception', 409, '只有异常状态的物流单可解除异常');
            $before = $this->snapshot($shipment);
            $shipment->fill(['shipment_status' => 'shipped']);
            $shipment->save();
            $this->record($actor, 'shipment.exception_resolved', $shipment, $before, $this->snapshot($shipment), 'logistics_exception_resolved');
            $this->aggregateStatus->reconcile($lockedOrder, $actor);

            return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync']);
        });
    }

    public function pauseException(Model $order, string $note, ?Authenticatable $actor): Model
    {
        return $this->writeTransaction(function () use ($order, $note, $actor): Model {
            $lockedOrder = $order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            $this->assertNoPendingReview($lockedOrder);
            abort_unless($shipment->shipment_status === 'exception', 409, '只有异常订单可以暂停');
            $before = $this->snapshot($shipment);
            $shipment->forceFill(['logistics_note' => $note])->save();
            $lockedOrder->operationalMarkers()->updateOrCreate(['marker' => 'logistics_paused'], ['marked_by' => $actor?->getAuthIdentifier(), 'marked_at' => now()]);
            $this->record($actor, 'shipment.exception_paused', $shipment, $before, $this->snapshot($shipment), 'logistics_exception_pause');

            return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync']);
        });
    }

    public function requestReview(Model $order, string $trigger, string $reason, ?Authenticatable $actor): Model
    {
        return $this->writeTransaction(function () use ($order, $trigger, $reason, $actor): Model {
            $lockedOrder = $order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            abort_unless($shipment->shipment_status === 'exception', 409, '只有异常订单可以提交复核');
            $review = LogisticsReview::query()->where('order_id', $lockedOrder->getKey())->lockForUpdate()->first();
            if ($review?->status === 'pending') {
                return $lockedOrder->fresh(['shipment.warehouse', 'logisticsReview']);
            }
            $review = LogisticsReview::query()->updateOrCreate(['order_id' => $lockedOrder->getKey()], [
                'status' => 'pending', 'requested_by' => $actor?->getAuthIdentifier(), 'reviewed_by' => null,
                'requested_at' => now(), 'reviewed_at' => null, 'reason' => $reason, 'trigger' => $trigger,
                'destination' => null, 'decision_note' => null,
            ]);
            $this->reviewHistory($review, $lockedOrder, 'requested', $actor, null, $reason, $this->snapshot($shipment));
            $this->record($actor, 'logistics.review_requested', $shipment, $this->snapshot($shipment), $this->snapshot($shipment), $trigger);

            return $lockedOrder->fresh(['shipment.warehouse', 'logisticsReview']);
        });
    }

    public function decideReview(Model $order, string $destination, string $note, ?Authenticatable $actor): Model
    {
        return $this->writeTransaction(function () use ($order, $destination, $note, $actor): Model {
            $lockedOrder = $order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $review = $lockedOrder->logisticsReview()->lockForUpdate()->firstOrFail();
            abort_unless($review->status === 'pending', 409, '复核已处理');
            abort_unless(in_array($destination, ['pending', 'awaiting_tracking', 'in_transit', 'exception', 'completed', 'cancelled'], true), 422, '无效复核去向');
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            if (in_array($destination, ['awaiting_tracking', 'in_transit'], true)) {
                abort_unless($shipment->shipped_at !== null, 422, '该去向需要发货时间');
            }
            if ($destination === 'awaiting_tracking') {
                abort_unless(blank($shipment->tracking_number), 422, '已发货去单号必须没有追踪号');
            }
            if ($destination === 'in_transit') {
                abort_unless(filled($shipment->tracking_number), 422, '运输中必须有追踪号');
            }
            if ($destination === 'completed') {
                abort_unless(in_array($shipment->shipment_status, ['shipped', 'exception'], true), 422, '完结必须来自已发货或异常');
                $this->completionSemantics->assertShipmentHasFulfillmentEvidence($shipment, 422);
            }
            $before = $this->snapshot($shipment);
            if ($destination === 'pending') {
                $this->snapshotAndReset($lockedOrder, $shipment, $actor, $note);
            } else {
                $status = $destination === 'awaiting_tracking' || $destination === 'in_transit' ? 'shipped' : ($destination === 'cancelled' ? $shipment->shipment_status : $destination);
                $shipment->forceFill(['shipment_status' => $status])->save();
            }
            $lockedOrder->forceFill(['order_status' => $destination === 'cancelled' ? OrderStatus::Cancelled : ($destination === 'pending' ? OrderStatus::PendingShipment : OrderStatus::Shipped)])->save();
            $review->forceFill(['status' => 'decided', 'reviewed_by' => $actor?->getAuthIdentifier(), 'reviewed_at' => now(), 'destination' => $destination, 'decision_note' => $note])->save();
            $this->reviewHistory($review, $lockedOrder, 'decided', $actor, $destination, $note, $this->snapshot($shipment));
            $this->record($actor, 'logistics.review_decided', $shipment, $before, $this->snapshot($shipment), 'logistics_review');
            $this->aggregateStatus->reconcile($lockedOrder, $actor);

            return $lockedOrder->fresh(['items', 'shipment.warehouse', 'logisticsReview']);
        });
    }

    public function reship(Model $order, array $attributes, ?Authenticatable $actor): Model
    {
        return $this->writeTransaction(function () use ($order, $attributes, $actor): Model {
            $lockedOrder = $order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $this->assertNoPendingReview($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            abort_unless($shipment->shipment_status === 'exception', 409, '只有异常订单可以重新发货');
            $attempt = (int) $lockedOrder->shipmentAttempts()->max('attempt_number') + 1;
            $before = $this->snapshot($shipment);
            $this->snapshotAndReset($lockedOrder, $shipment, $actor, $attributes['logistics_note'] ?? '重新发货', $attempt);
            $this->record($actor, 'shipment.reshipped', $shipment, $before, $this->snapshot($shipment), 'logistics_reship');

            return $lockedOrder->fresh(['items', 'shipment.warehouse', 'shipmentAttempts']);
        });
    }

    public function contactUser(Model $order, string $note, ?Authenticatable $actor): Model
    {
        return $this->writeTransaction(function () use ($order, $note, $actor): Model {
            $lockedOrder = $order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $this->assertNoPendingReview($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            abort_unless($shipment->shipment_status === 'exception', 409, '只有异常订单可以联系用户');
            $this->record($actor, 'shipment.user_contact_recorded', $shipment, $this->snapshot($shipment), ['note' => $note, ...$this->snapshot($shipment)], 'logistics_contact_user');

            return $lockedOrder->fresh(['shipment.warehouse']);
        });
    }

    public function cancelException(Model $order, string $note, ?Authenticatable $actor): Model
    {
        return $this->writeTransaction(function () use ($order, $note, $actor): Model {
            $lockedOrder = $order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $this->assertNoPendingReview($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            abort_unless($shipment->shipment_status === 'exception', 409, '只有异常订单可以退款取消');
            $before = $this->snapshot($shipment);
            $shipment->forceFill(['logistics_note' => $note])->save();
            $lockedOrder->forceFill(['order_status' => OrderStatus::Cancelled])->save();
            $this->record($actor, 'order.cancelled_from_exception', $shipment, $before, ['order_status' => 'cancelled', ...$this->snapshot($shipment)], 'logistics_refund_cancel');

            return $lockedOrder->fresh(['shipment.warehouse']);
        });
    }

    public function markCompleted(Model $order, ?Authenticatable $actor): Model
    {
        return $this->writeTransaction(function () use ($order, $actor): Model {
            $lockedOrder = $order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $this->assertNoPendingReview($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();
            abort_unless($shipment->shipment_status === 'shipped', 409, '只有已实际发货的运输中订单可以完结');
            $this->completionSemantics->assertShipmentHasFulfillmentEvidence($shipment, 409);
            $before = $this->snapshot($shipment);
            $shipment->forceFill(['shipment_status' => 'completed', 'handled_by' => $actor?->getAuthIdentifier()])->save();
            $this->record($actor, 'shipment.completed', $shipment, $before, $this->snapshot($shipment), 'logistics_completed');
            $this->aggregateStatus->reconcile($lockedOrder, $actor);

            return $lockedOrder->fresh(['shipment.warehouse']);
        });
    }

    public function reopen(Model $order, ?Authenticatable $actor, ?string $note = null): Model
    {
        return $this->writeTransaction(function () use ($order, $actor, $note): Model {
            $orderClass = get_class($order);
            $lockedOrder = $orderClass::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $this->assertOperationallyEligible($lockedOrder);
            $this->assertNoPendingReview($lockedOrder);
            $shipment = $lockedOrder->shipment()->lockForUpdate()->firstOrFail();

            // A repeated request must not destroy the already reopened draft.
            if ($shipment->shipment_status === 'pending') {
                return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync', 'financials', 'costEntries']);
            }
            abort_unless(in_array($shipment->shipment_status, ['shipped', 'completed'], true), 409, '只有已发货订单可以重新发货');

            $before = $this->snapshot($shipment);
            // Preserve the chosen warehouse and the completed approval.
            // Archive the old fulfillment evidence, not its assignment.
            $warehouseId = $shipment->warehouse_id;
            $warehouseSource = $shipment->warehouse_selection_source;
            $carrier = $shipment->carrier;
            $service = $shipment->service;
            $carrierSource = $shipment->carrier_selection_source;
            $carrierServiceId = $shipment->carrier_service_id;

            $this->snapshotAndReset($lockedOrder, $shipment, $actor, $note);
            $shipment->forceFill([
                'warehouse_id' => $warehouseId,
                'warehouse_selection_source' => $warehouseSource,
                'carrier' => $carrier,
                'service' => $service,
                'carrier_selection_source' => $carrierSource,
                'carrier_service_id' => $carrierServiceId,
            ])->save();

            $this->record($actor, 'shipment.reopened', $shipment, $before, $this->snapshot($shipment), 'shipment_correction');
            $this->aggregateStatus->reconcile($lockedOrder, $actor);

            return $lockedOrder->fresh(['items', 'owner', 'shipment.warehouse', 'manualSync', 'financials', 'costEntries']);
        });
    }

    private function writeTransaction(\Closure $callback): mixed
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("SET time_zone = '+00:00'");
        }

        return DB::transaction($callback);
    }

    /** Refresh draft packaging only for changed product identities. */
    public function refreshAmendedItemPackaging(Model $order, Model $shipment, array $changedIds): void
    {
        if ($changedIds !== []) {
            ShipmentItemPackagingSnapshot::query()->where('shipment_id', $shipment->getKey())
                ->whereIn('order_item_id', $changedIds)->delete();
        }
        $this->syncPackagingSnapshots($order->fresh('items'), $shipment);
    }

    private function syncPackagingSnapshots(Model $order, Model $shipment): void
    {
        $order->loadMissing('items');
        $items = $order->items;
        $standards = $this->packagingStandards->forProductIds($items->pluck('product_id')->filter()->unique()->values()->all());
        $validOrderItemIds = $items->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach ($items as $item) {
            $existing = ShipmentItemPackagingSnapshot::query()
                ->where('shipment_id', $shipment->getKey())
                ->where('order_item_id', $item->id)
                ->first();
            if ($existing) {
                continue;
            }

            $standard = $item->product_id ? ($standards[(int) $item->product_id] ?? null) : null;
            if (! $standard) {
                continue;
            }

            ShipmentItemPackagingSnapshot::query()->create([
                'shipment_id' => $shipment->getKey(),
                'order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_packaging_profile_id' => $standard['product_packaging_profile_id'],
                'packaging_measurement_record_id' => $standard['measurement_record_id'],
                'packaging_method_key' => $standard['packaging_method_key'],
                'packaging_method_label' => $standard['packaging_method_label'],
                'packaging_length_cm' => $standard['packaging_length_cm'],
                'packaging_width_cm' => $standard['packaging_width_cm'],
                'packaging_height_cm' => $standard['packaging_height_cm'],
                'packaged_weight_kg' => $standard['packaged_weight_kg'],
                'measured_at' => $standard['measured_at'],
                'captured_at' => now(),
            ]);
        }

        $stale = ShipmentItemPackagingSnapshot::query()->where('shipment_id', $shipment->getKey());
        $validOrderItemIds === [] ? $stale->delete() : $stale->whereNotIn('order_item_id', $validOrderItemIds)->delete();
    }

    /** @return array<string,mixed> */
    private function automaticRoute(Model $order, mixed $warehouseId): array
    {
        $warehouseId = (int) $warehouseId;
        if ($warehouseId <= 0) {
            return [];
        }
        $warehouse = Warehouse::query()->find($warehouseId);
        if (! $warehouse) {
            return [];
        }
        // Chinese factory carrier/service are an explicit dispatch decision,
        // never a warehouse-routing fallback (including after table upgrades).
        if (strtoupper(trim((string) $warehouse->code)) === 'FACTORY') {
            return [];
        }

        return $this->carrierRouting->warehouseRoute($order->address?->country, (string) $warehouse->code);
    }

    /** @param array<string,mixed> $route */
    private function matchesAutomaticRoute(string $carrier, ?string $service, array $route): bool
    {
        $routeCarrier = trim((string) ($route['carrier'] ?? ''));
        $routeService = trim((string) ($route['service'] ?? ''));
        if ($routeCarrier === '' || strcasecmp(trim($carrier), $routeCarrier) !== 0) {
            return false;
        }
        if ($routeService === '') {
            return true;
        }

        return strcasecmp(trim((string) $service), $routeService) === 0;
    }

    /** @return array{service:?string,carrier_service_id:?int} */
    private function normalizeCarrierService(Model $order, string $carrier, mixed $service, mixed $existingServiceId = null): array
    {
        $carrier = trim($carrier);
        if ($carrier === '') {
            return ['service' => null, 'carrier_service_id' => null];
        }
        $serviceText = trim((string) $service);
        $destination = $order->address?->country;
        $catalog = $this->carrierServices->activeServices($carrier);
        if ($catalog->isEmpty()) {
            return ['service' => $serviceText !== '' ? $serviceText : null, 'carrier_service_id' => $existingServiceId ? (int) $existingServiceId : null];
        }
        $resolved = $this->carrierServices->resolve($carrier, $serviceText !== '' ? $serviceText : null, $destination);
        abort_unless($resolved, 422, '请选择该物流商已启用的运输 / 服务类型');

        return [
            // “默认” is a UI alias for the configured carrier service; do not overwrite
            // the actual USPS/DHL/etc. service value with a generic label.
            'service' => $serviceText === '' || $serviceText === '默认' ? $resolved->service_value : $serviceText,
            'carrier_service_id' => (int) $resolved->id,
        ];
    }

    private function canonicalTrackingNumber(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trackingNumber = trim((string) $value);
        if ($trackingNumber === '') {
            return null;
        }

        $isCanonical = strlen($trackingNumber) <= 128
            && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/+\-]*\z/', $trackingNumber) === 1;
        abort_unless($isCanonical, 422, '追踪号只能填写单号本体，不能包含空格、中文或备注文字；备注请填写到物流备注');

        return $trackingNumber;
    }

    private function snapshot(Model $shipment): array
    {
        return $shipment->only([
            'shipment_status', 'warehouse_id', 'warehouse_selection_source', 'carrier', 'service',
            'carrier_selection_source', 'tracking_number', 'shipped_at', 'logistics_note', 'handled_by',
        ]);
    }

    private function snapshotAndReset(Model $order, Model $shipment, ?Authenticatable $actor, ?string $note = null, ?int $attemptNumber = null): ShipmentAttempt
    {
        if ((bool) config('warehouse_storage_aging.fifo_consumption_enabled', false)) {
            $this->lotConsumptions->assertShipmentMayReset($shipment);
        }
        $attemptNumber ??= (int) $order->shipmentAttempts()->max('attempt_number') + 1;
        $packaging = ShipmentItemPackagingSnapshot::query()->where('shipment_id', $shipment->getKey())->get()->toArray();
        $billingModel = $shipment->billingEvidence()->first();
        $billing = $billingModel?->toArray();
        $attempt = ShipmentAttempt::query()->create([...$this->snapshot($shipment), 'order_id' => $order->getKey(), 'shipment_id' => $shipment->getKey(), 'attempt_number' => $attemptNumber, 'snapshotted_by' => $actor?->getAuthIdentifier(), 'snapshotted_at' => now(), 'evidence_snapshot' => ['packaging' => $packaging, 'billing' => $billing]]);
        ShipmentItemPackagingSnapshot::query()->where('shipment_id', $shipment->getKey())->delete();
        $billingModel?->delete();
        $shipment->forceFill(['shipment_status' => 'pending', 'warehouse_id' => null, 'warehouse_selection_source' => null, 'carrier' => null, 'service' => null, 'carrier_selection_source' => null, 'tracking_number' => null, 'shipped_at' => null, 'logistics_note' => null, 'handled_by' => null])->save();
        $order->forceFill(['order_status' => OrderStatus::PendingShipment])->save();
        $this->manualSync->reopen($order, $actor, $note);

        return $attempt;
    }

    private function record(?Authenticatable $actor, string $action, Model $shipment, array $before, array $after, string $reason): void
    {
        $this->audit->record(
            $actor ? AuditActor::user($actor, request()->user()?->getAuthIdentifier() === $actor->getAuthIdentifier() ? AuditSource::Web : AuditSource::InternalSystem) : AuditActor::system(AuditSource::InternalSystem),
            $action,
            get_class($shipment),
            $shipment->getKey(),
            before: ['order_id' => (int) $shipment->order_id, ...$before],
            after: ['order_id' => (int) $shipment->order_id, ...$after, 'occurred_at_utc' => now('UTC')->toIso8601String()],
            reason: $reason,
        );
    }

    /**
     * Warehouse approval is a separate gate from ordinary logistics review.
     * Only the warehouse currently assigned to this shipment can approve it.
     */
    private function assertWarehouseShippingApproval(Model $order, Model $shipment, ?int $warehouseId, bool $stockoutConfirmed = false): void
    {
        $assignedCode = Warehouse::query()->whereKey($shipment->warehouse_id)->value('code');
        $requestedCode = Warehouse::query()->whereKey($warehouseId)->value('code');
        $assignedOversea = OverseaWarehouseReviewService::canonicalWarehouseCode($assignedCode) !== null;
        $requestedOversea = OverseaWarehouseReviewService::canonicalWarehouseCode($requestedCode) !== null;

        if ($assignedOversea || $requestedOversea) {
            abort_unless((int) $shipment->warehouse_id === (int) $warehouseId, 409, '请先保存新的海外仓分配，再由 Dede 审核');
            abort_unless(
                $shipment->overseaReview()->where('status', 'approved')
                    ->where('reviewed_warehouse_id', $warehouseId)->exists(),
                409,
                '当前海外仓订单尚未通过 Dede 审核，禁止确认发货',
            );

            return;
        }

        // Domestic stockout remains a shipping gate; Kaven review remains
        // available as an operational workflow but is not a dispatch prerequisite.
        $isFactory = strtoupper(trim((string) $requestedCode)) === 'FACTORY'
            || strtoupper(trim((string) $assignedCode)) === 'FACTORY';
        if ($isFactory) {
            abort_unless((int) $shipment->warehouse_id === (int) $warehouseId, 409, '请先保存正确的中国工厂仓分配');
            $order->loadMissing('operationalMarkers');
            abort_unless(
                $stockoutConfirmed || (! $order->operationalMarkers->contains('marker', 'domestic_stockout')
                    && $order->workflow_status !== 'out_of_stock'),
                409,
                '国内订单已标记缺货，不允许确认发货。',
            );
        }
    }

    /** Same scope for individual and batch actual-shipment confirmation. */
    public function actualShipmentRisk(Model $order, Model $shipment, array $attributes, ?string $batchContext = null): ?array
    {
        $stockout = $this->stockoutRiskFacts($order);
        if ($stockout === []) {
            return null;
        }

        return [
            'order' => $order,
            'action' => $batchContext === null ? 'confirm_actual_shipment' : 'tracking_return_actual_shipment',
            'payload' => ['tracking_number' => $this->canonicalTrackingNumber($attributes['tracking_number'] ?? null),
                'warehouse_id' => (int) ($attributes['warehouse_id'] ?? $shipment->warehouse_id),
                'carrier' => trim((string) ($attributes['carrier'] ?? '')), 'service' => trim((string) ($attributes['service'] ?? '')),
                'batch_context' => $batchContext],
            'facts' => ['shipment' => $this->snapshot($shipment), 'workflow_revision' => $order->workflow_revision,
                'routing_revision' => $order->routing_revision, 'stockout' => $stockout],
            'warnings' => ['ERP 仍有缺货记录。仅当该订单已经真实出库、物流单号及实际发货仓核实无误时，才确认发货；本次不向仓库创建订单。'],
        ];
    }

    private function stockoutRiskFacts(Model $order): array
    {
        $facts = [];
        $parent = $order->fulfillmentParent()->first();
        foreach (array_filter([$order, $parent]) as $member) {
            $markers = $member->operationalMarkers()->whereIn('marker', ['domestic_stockout', 'stockout'])
                ->orderBy('id')->get(['id', 'marker', 'marked_at'])->all();
            if ($member->workflow_status === 'out_of_stock' || $markers !== []) {
                $facts[] = ['order_id' => (int) $member->id, 'workflow' => $member->workflow_status,
                    'revision' => $member->workflow_revision, 'markers' => $markers];
            }
        }

        return $facts;
    }

    private function assertOperationallyEligible(Model $order): void
    {
        if (method_exists($order, 'originalFulfillmentChildren')) {
            abort_if($order->originalFulfillmentChildren()->exists(), 409, '拆单母订单仅汇总履约，禁止直接物流操作。');
        }
        if (method_exists($order, 'isOperationallyArchived') && $order->isOperationallyArchived()) {
            abort(409, '运营归档订单不可进行物流操作。');
        }
    }

    private function assertNoUnreviewedRootWarehouseChange(Model $order, int $priorWarehouseId, mixed $selectedWarehouseId): void
    {
        if (! $selectedWarehouseId || (int) $selectedWarehouseId === $priorWarehouseId) {
            return;
        }
        abort_if(app(AllocationCostReviewSettings::class)->current(true)['enabled'], 409,
            '费用审核已开启，新增或变更实际仓库须通过对应的完整分仓或子单变更审核。');
    }

    private function assertNoPendingReview(Model $order): void
    {
        AllocationCostReviewHold::assertReleased($order);
        abort_unless($order->logisticsReview()->where('status', 'pending')->doesntExist(), 409, '订单正在复核，暂不可执行履约操作');
    }

    private function reviewHistory(LogisticsReview $review, Model $order, string $event, ?Authenticatable $actor, ?string $destination, ?string $note, array $snapshot): void
    {
        LogisticsReviewHistory::query()->create(['logistics_review_id' => $review->getKey(), 'order_id' => $order->getKey(), 'event' => $event, 'status' => $review->status, 'actor_id' => $actor?->getAuthIdentifier(), 'destination' => $destination, 'note' => $note, 'snapshot' => $snapshot, 'created_at' => now()]);
    }
}
