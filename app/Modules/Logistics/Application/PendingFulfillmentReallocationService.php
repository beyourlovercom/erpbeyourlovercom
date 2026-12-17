<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Finance\Application\FxReferenceSettingsService;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionDispatchState;
use App\Modules\Logistics\Application\ShipOut\ShipOutRetryPreparation;
use App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Logistics\Infrastructure\Models\OverseaWarehouseReview;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderWorkflowStatusHistory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PendingFulfillmentReallocationService
{
    public function __construct(
        private readonly ShipmentService $shipments,
        private readonly CarrierRoutingPolicy $carrierRouting,
        private readonly AuditRecorder $audit,
        private readonly FulfillmentAllocationStockGate $stockGate,
        private readonly WarehouseFinalSkuResolver $finalSkus,
    ) {}

    public function reallocate(Order $fulfillment, int $warehouseId, Authenticatable $actor, ?string $note = null, bool $stockExceptionAcknowledged = false, ?string $approvedReviewFingerprint = null): Order
    {
        return $this->reallocateInternal($fulfillment, $warehouseId, $actor, $note, $stockExceptionAcknowledged, false, $approvedReviewFingerprint);
    }

    /**
     * Explicit cancelled MorePlus -> US-NY handoff. This is not a ShipOut
     * retry, never creates a replacement ERP order and never calls CREATE.
     * Caller must separately authorize the new warehouse review/dispatch.
     */
    public function reallocateCancelledMorePlusToNy(Order $fulfillment, Authenticatable $actor, int $routingRevision, int $workflowRevision, string $note, ?string $approvedReviewFingerprint = null): Order
    {
        abort_unless(app(LogisticsExecutionAccess::class)->allows($actor), 403, '无履约操作权限');
        abort_unless(trim($note) !== '', 422, '需要记录跨仓处理原因');

        return DB::transaction(function () use ($fulfillment, $actor, $routingRevision, $workflowRevision, $note, $approvedReviewFingerprint): Order {
            $parentId = (int) $fulfillment->fulfillment_parent_id;
            $parent = Order::query()->eligibleForOperations()->whereKey($parentId)->lockForUpdate()->firstOrFail();
            $child = Order::query()->eligibleForOperations()->whereKey($fulfillment->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $child->fulfillment_parent_id === $parentId
                && (int) $child->routing_revision === $routingRevision && (int) $child->workflow_revision === $workflowRevision, 409, '分仓已变化');
            $children = $parent->activeFulfillmentChildren()->lockForUpdate()->get();
            abort_unless($children->count() === 1 && (int) $children->first()->id === (int) $child->id
                && $child->fulfillment_role === 'original' && $child->fulfillment_suffix === 'A', 409, '仅支持原始唯一 A 履约');
            $family = [$parentId, (int) $child->id];
            foreach ([$parent, $child] as $member) {
                $shipment = $member->shipment()->lockForUpdate()->first();
                abort_unless($member->order_status?->value === 'pending_shipment' && ! $member->allocation_frozen
                    && ($shipment === null || ($shipment->shipment_status === 'pending' && blank($shipment->tracking_number) && $shipment->shipped_at === null)), 409, '存在发货或冻结证据');
                abort_if(in_array((string) $member->workflow_status, OrderManualHoldStatus::CODES, true)
                    || $member->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists(), 409, '订单仍有其他人工业务限制');
                abort_if($member->shipmentAttempts()->where(fn ($q) => $q->whereNotNull('shipped_at')->orWhereNotNull('tracking_number')
                    ->orWhereIn('shipment_status', ['shipped', 'completed']))->exists()
                    || $member->procurementOrder()->where('origin', 'external')->whereNull('released_at')->exists()
                    || app(InventoryReservationRepository::class)->activeForOrder((int) $member->id), 409, '存在其他履约或预留记录');
            }
            abort_unless(strtoupper((string) $child->shipment?->warehouse?->code) === 'US-LA'
                && strtoupper((string) $child->routing_warehouse_code) === 'US-LA', 409, '原仓不一致');
            abort_if(ParentFulfillmentReallocationService::requiresFreshIdentity($child), 409, '子订单身份已退役');
            $allocation = $parent->fulfillmentAllocation()->lockForUpdate()->firstOrFail();
            $snapshot = $allocation->plan_snapshot;
            abort_unless($allocation->status === 'submitted' && count($snapshot['segments'] ?? []) === 1
                && count($snapshot['derived_orders'] ?? []) === 1
                && (int) ($snapshot['derived_orders'][0]['order_id'] ?? 0) === (int) $child->id
                && ($snapshot['derived_orders'][0]['suffix'] ?? '') === 'A'
                && strtoupper((string) ($snapshot['segments'][0]['source_code'] ?? '')) === 'US-LA', 409, '母单分仓快照不匹配');
            foreach (['xlwms_dispatch_attempts', 'warehouse_dispatch_states', 'xlwms_de_dispatch_batch_items', 'xlwms_ny_dispatch_batch_items', 'wlwy_ca_batch_items', 'xlwms_web_draft_attempts', 'shipout_retry_preparations'] as $table) {
                abort_if(DB::table($table)->whereIn('order_id', $family)->exists(), 409, '存在其他仓库或重推记录，需核实');
            }
            // A completed local pre-CREATE skip has no warehouse order to cancel.
            // Keep that history; only ignore it for this independently verified handoff.
            abort_if(DB::table('shipout_production_batch_items as item')->whereIn('item.order_id', $family)
                ->whereNot(function ($safe): void {
                    $safe->where('item.status', 'provider_cancelled')
                        ->orWhere(fn ($skip) => $skip->where('item.status', 'skipped')
                            ->whereNull('item.provider_order_id')
                            ->whereExists(fn ($batch) => $batch->selectRaw('1')->from('shipout_production_batches as b')
                                ->whereColumn('b.id', 'item.batch_id')->where('b.dry_run', false)
                                ->whereIn('b.status', ['completed', 'completed_partial'])));
                })->exists(), 409, '原仓仍有未核实的批次，请先核对仓库结果。');
            $attempts = DB::table('shipout_dispatch_attempts')->whereIn('order_id', $family)->orderBy('id')->lockForUpdate()->get();
            abort_unless($attempts->count() === 2 && $attempts->pluck('order_id')->unique()->count() === 2, 409, '原仓历史记录不是预期的母子两笔');
            $gateway = app(ShipOutProductionReadOnlyGateway::class);
            foreach ($attempts as $old) {
                abort_unless($old->status === 'acknowledged' && (int) $old->active_slot === 1
                    && filled($old->provider_order_id)
                    && $old->provider_warehouse_id === ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID, 409, '原仓结果未知');
                app(ShipOutRetryPreparation::class)->assertNoDuplicate((int) $old->order_id);
                $gateway->assertCancelledUnshipped((string) $old->provider_warehouse_id, (string) $old->provider_order_id, (string) $old->order_no);
                $page = $gateway->orderPage((string) $old->provider_warehouse_id, (string) $old->order_no);
                abort_unless($page['total'] === 1 && count($page['records']) === 1
                    && $page['records'][0]['orderId'] === (string) $old->provider_order_id && $page['records'][0]['status'] === 6
                    && ($page['records'][0]['cancel_category'] ?? null) !== 'PROVIDER_DUPLICATE_ORDER', 409, '原仓取消证明不明确');
            }
            $ny = Warehouse::query()->where('code', 'US-NY')->where('is_active', true)->firstOrFail();
            abort_unless(config('xlwms.us_ny_inventory_physical_apply_enabled'), 409, '美东库存预留未启用');
            foreach ($child->items()->get() as $item) {
                abort_unless($this->finalSkus->mapped((int) $item->product_id, (int) $ny->id) !== null, 409, '美东最终 SKU 未校验');
            }
            abort_if(app(UsNyAllocationReservation::class)->dispatchBlockers($child) !== [], 409, '美东库存不可用');
            $m = $child->operationalMarkers()->where('marker', AllocationDispatchFence::MANUAL_TAKEOVER)->first();
            $updated = $this->reallocateInternal($child, (int) $ny->id, $actor, $note, false, true, $approvedReviewFingerprint);
            if ($updated->fulfillmentAllocation?->status === AllocationCostReviewSettings::PENDING) {
                // Only a cost-review request has been staged. Keep the old warehouse,
                // its attempt ledger and any takeover fence until administrator approval.
                return $updated;
            }
            $reservation = app(InventoryReservationRepository::class)->activeForOrder((int) $child->id);
            abort_unless($reservation && (int) $reservation['warehouse_id'] === (int) $ny->id, 409, '美东库存预留未成功');
            // Retire ONLY the reconciled provider identities; retain all history.
            DB::table('shipout_dispatch_attempts')->whereIn('id', $attempts->pluck('id'))->update(['active_slot' => null, 'superseded_at' => now()]);
            $child->operationalMarkers()->where('marker', AllocationDispatchFence::MANUAL_TAKEOVER)->delete();
            $this->audit->record(AuditActor::user($actor, AuditSource::InternalSystem), 'fulfillment.cancelled_moreplus_transferred_to_ny', Order::class, $child->id,
                before: ['parent_id' => $parentId, 'attempt_ids' => $attempts->pluck('id')->all(), 'oms_ids' => $attempts->pluck('provider_order_id')->all(),
                    'takeover_by' => $m?->marked_by, 'takeover_at' => (string) $m?->marked_at],
                after: ['warehouse_id' => $ny->id, 'reservation_id' => $reservation['id'], 'provider_post' => false, 'operator_note' => $note],
                reason: 'verified_cancelled_moreplus_cross_warehouse_transfer');

            return $updated->fresh(['shipment.warehouse', 'shipment.overseaReview', 'items']);
        });
    }

    /** Staff-directed transfer of a genuinely unsubmitted existing child, not a provider retry. */
    public function reallocateUnsubmittedChild(Order $fulfillment, int $warehouseId, Authenticatable $actor, int $routingRevision, int $workflowRevision, string $note, ?string $approvedReviewFingerprint = null): Order
    {
        if ($approvedReviewFingerprint === null) {
            abort_unless(app(LogisticsExecutionAccess::class)->allows($actor), 403, '无履约操作权限');
        } else {
            app(AllocationCostReviewSettings::class)->assertAdministrator($actor);
        }
        abort_unless(trim($note) !== '', 422, '请记录原仓核对及改仓原因');

        return DB::transaction(function () use ($fulfillment, $warehouseId, $actor, $routingRevision, $workflowRevision, $note, $approvedReviewFingerprint): Order {
            abort_unless($fulfillment->fulfillment_parent_id, 409, '整单请使用待分仓完整方案；本入口保留实际 A/B/C 子单身份。');
            $parent = Order::query()->eligibleForOperations()->whereKey($fulfillment->fulfillment_parent_id)->lockForUpdate()->firstOrFail();
            $child = Order::query()->eligibleForOperations()->whereKey($fulfillment->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $child->fulfillment_parent_id === (int) $parent->id && $child->fulfillment_role === 'original'
                && (int) $child->workflow_revision === $workflowRevision && (int) $child->routing_revision === $routingRevision
                && ! $child->allocation_frozen, 409, '原履约或分仓状态已变化，请刷新。');
            $this->assertPending($child);
            abort_if(in_array($child->workflow_status, OrderManualHoldStatus::CODES, true)
                || $child->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists()
                || $child->procurementOrder()->where('origin', 'external')->whereNull('released_at')->exists(), 409, '请先处理人工冻结或外采状态。');
            $source = strtoupper((string) $child->shipment?->warehouse?->code);
            abort_unless(blank($child->routing_warehouse_code) || strtoupper((string) $child->routing_warehouse_code) === $source,
                409, '原仓路由与实际发货仓不一致，请核对。');
            $target = Warehouse::query()->whereKey($warehouseId)->where('is_active', true)->firstOrFail();
            $codes = [...array_values(OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY), 'FACTORY'];
            abort_unless(in_array($source, $codes, true) && in_array(strtoupper((string) $target->code), $codes, true)
                && (int) $child->shipment?->warehouse_id !== $warehouseId, 422, '请选择不同的有效发货仓。');
            abort_unless(UnsubmittedFulfillmentEvidence::hasNoExternalClaim($child)
                && UnsubmittedFulfillmentEvidence::hasNoExternalClaim($parent), 409, '存在未核实的仓库建单或人工履约记录，请核对原单；可使用现有人工接管或已验证取消改仓流程。');
            $allocation = $parent->fulfillmentAllocation()->lockForUpdate()->firstOrFail();
            $derived = collect($allocation->plan_snapshot['derived_orders'] ?? [])->filter(fn ($r) => (int) ($r['order_id'] ?? 0) === (int) $child->id
                && ($r['suffix'] ?? null) === $child->fulfillment_suffix);
            abort_unless($allocation->status === 'submitted' && $derived->count() === 1
                && (int) ($derived->first()['warehouse_id'] ?? 0) === (int) $child->shipment?->warehouse_id, 409, '母单分仓方案与当前子单不一致。');
            // Old reservations outside NY/CA are not silently discarded. The
            // existing reservation contract handles NY/CA source and target.
            $reservation = app(InventoryReservationRepository::class)->activeForOrder((int) $child->id);
            abort_if($reservation && (! in_array($source, ['US-NY', 'CA'], true)
                || ($source === 'US-NY' && ! config('xlwms.us_ny_inventory_physical_apply_enabled'))
                || ($source === 'CA' && ! config('wlwy.ca_inventory_apply_enabled'))
                || (int) $reservation['warehouse_id'] !== (int) $child->shipment?->warehouse_id), 409, '原仓库存预留需先核实。');

            return $this->reallocateInternal($child, $warehouseId, $actor, $note, false, false, $approvedReviewFingerprint, true);
        });
    }

    private function reallocateInternal(Order $fulfillment, int $warehouseId, Authenticatable $actor, ?string $note, bool $stockExceptionAcknowledged, bool $verifiedCancellation, ?string $approvedReviewFingerprint = null, bool $unsubmittedTransfer = false): Order
    {
        return DB::transaction(function () use ($fulfillment, $warehouseId, $actor, $note, $stockExceptionAcknowledged, $verifiedCancellation, $approvedReviewFingerprint, $unsubmittedTransfer): Order {
            $child = Order::query()
                ->with(['shipment.warehouse', 'items', 'fulfillmentParent.address', 'fulfillmentParent.fulfillmentAllocation', 'fulfillmentParent.originalFulfillmentChildren.shipment'])
                ->whereKey($fulfillment->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($child->isOperationallyArchived(), 409, '归档订单不能重新分仓。');

            $replacement = $child->fulfillment_role === 'replacement';
            abort_unless($child->fulfillment_parent_id !== null, 422, '只有独立履约子单可以单独调整分仓');
            if ($replacement) {
                abort_unless(! $verifiedCancellation && ! $unsubmittedTransfer
                    && preg_match('/^R[1-9][0-9]*$/', (string) $child->fulfillment_suffix)
                    && UnsubmittedFulfillmentEvidence::hasNoExternalClaim($child), 409, '补发订单存在仓库提交或物流证据，请先核对。');
                abort_if($child->allocation_frozen || in_array($child->workflow_status, OrderManualHoldStatus::CODES, true)
                    || $child->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists()
                    || $child->procurementOrder()->where('origin', 'external')->whereNull('released_at')->exists(),
                    409, '请先解除补发订单人工异常、冻结或外采限制。');
            }
            abort_unless($child->fulfillment_suffix !== null, 422, '履约缺少拆分后缀');
            $this->assertPending($child);
            app(FulfillmentPaymentGate::class)->assertAllowed($child);

            $configuration = app(AllocationCostReviewSettings::class)->current(true);
            $reviewAllocation = $child->fulfillmentAllocation()->lockForUpdate()->first();
            $returned = $reviewAllocation?->status === AllocationCostReviewSettings::CHILD_RETURNED;
            abort_if($reviewAllocation?->status === AllocationCostReviewSettings::PENDING && $approvedReviewFingerprint === null, 409, '该子单已进入管理员费用审核，请勿重复提交。');
            if ($approvedReviewFingerprint !== null) {
                app(AllocationCostReviewSettings::class)->assertAdministrator($actor);
                abort_unless($configuration['enabled'] && $reviewAllocation?->status === AllocationCostReviewSettings::PENDING
                    && $reviewAllocation->decision_source === 'child_reallocation'
                    && (bool) ($reviewAllocation->plan_snapshot['cost_review']['verified_cancelled_moreplus_transfer'] ?? false) === $verifiedCancellation
                    && (bool) ($reviewAllocation->plan_snapshot['cost_review']['unsubmitted_staff_transfer'] ?? false) === $unsubmittedTransfer
                    && hash_equals((string) ($reviewAllocation->plan_snapshot['cost_review']['fingerprint'] ?? ''), $approvedReviewFingerprint),
                    409, '子单审核已变化，请刷新。');
            }
            $parent = $child->fulfillmentParent;
            abort_unless($parent, 422, '找不到父订单');
            abort_if($replacement && ($parent->isOperationallyArchived() || $parent->archived_at !== null), 409, '原订单已归档。');
            AllocationCostReviewHold::assertReleased($parent);
            $siblings = $parent->originalFulfillmentChildren;
            abort_unless($replacement || $verifiedCancellation || $unsubmittedTransfer || $siblings->count() > 1, 409, '单履约订单请使用整单重新分仓');
            // The old partial-flow gate is correct for ordinary segments, but
            // an explicitly reset A/B child must not become impossible to route
            // merely because its sibling has not shipped yet.
            $reactivatedUnassignedChild = $child->workflow_status === 'pending_allocation'
                || ($child->routing_warehouse_code === 'UNASSIGNED'
                    && ($child->shipment === null || $child->shipment->warehouse_id === null));
            abort_unless($replacement || $verifiedCancellation || $unsubmittedTransfer || $reactivatedUnassignedChild
                || $siblings->contains(fn (Order $segment): bool => $segment->getKey() !== $child->getKey() && $this->logisticsStarted($segment)),
                409, '所有履约都尚未进入物流，请使用整单重新分仓');
            if (! $verifiedCancellation) {
                $this->assertNoDispatchEvidence($child);
            }

            $allowedCodes = array_map('strtoupper', (array) config('warehouse_master.fulfillment_codes', []));
            $warehouse = Warehouse::query()->whereKey($warehouseId)->where('is_active', true)->first();
            abort_unless($warehouse && in_array(strtoupper((string) $warehouse->code), $allowedCodes, true), 422, '目标仓库不可用于履约分仓');

            $before = [
                'warehouse_id' => $child->shipment?->warehouse_id,
                'warehouse_code' => $child->shipment?->warehouse?->code,
                'carrier' => $child->shipment?->carrier,
                'service' => $child->shipment?->service,
            ];
            $sameWarehouse = (int) ($child->shipment?->warehouse_id ?? 0) === (int) $warehouse->getKey();
            abort_if($sameWarehouse && ! $returned && $approvedReviewFingerprint === null, 422, '请选择不同的目标仓库');

            $stockWarnings = $this->stockGate->warnings(
                $child,
                $child->items->map(fn ($item): array => [
                    'order_item_id' => (int) $item->id,
                    'source_code' => (string) $warehouse->code,
                ])->all(),
            );
            if ($replacement) {
                abort_unless(app(WarehouseRoutingPolicy::class)->destinationAllowed($child->address?->country, (string) $warehouse->code),
                    422, '所选仓库不支持补发订单的收货国家。');
                $this->stockGate->assertAcknowledged($child, $child->items->map(fn ($item) => [
                    'order_item_id' => (int) $item->id, 'source_code' => (string) $warehouse->code,
                ])->all(), $stockExceptionAcknowledged);
            }
            $canonicalCode = strtoupper(trim((string) $warehouse->code));
            $route = $canonicalCode === 'FACTORY'
                ? [] : $this->carrierRouting->warehouseRoute($replacement ? $child->address?->country : $parent->address?->country, $canonicalCode);
            $carrier = trim((string) ($route['carrier'] ?? ''));
            $service = trim((string) ($route['service'] ?? ''));

            // A new excluded-source transfer still passes the complete child routing checks.
            // Existing reviews always follow their original fingerprint and approval path.
            $excluded = $configuration['enabled'] && $approvedReviewFingerprint === null
                && ! app(AllocationCostReviewPolicy::class)->includesRoot($parent);
            if ($excluded) {
                foreach ([$parent, $child] as $member) {
                    abort_if(in_array($member->workflow_status, OrderManualHoldStatus::CODES, true)
                        || $member->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists(),
                        409, '请先处理员工主动设置的冻结或异常状态。');
                }
            }
            if ($configuration['enabled']) {
                $plan = $this->reviewPlan($child, $warehouse, $carrier ?: null, $service ?: null);
                $snapshot = app(AllocationPlanCostConfirmation::class)->quote($child, $plan, $actor);
                unset($snapshot['confirmation_token']);
                $snapshot['confirmation_status'] = $excluded ? 'system_estimated' : 'awaiting_administrator';
                $snapshot['confirmed_by'] = null;
                $snapshot['confirmed_at'] = null;
            }
            if ($configuration['enabled'] && ! $excluded) {
                $fx = app(FxReferenceSettingsService::class)->convertToCny([['currency' => 'USD', 'revenue' => 1]]);
                $rate = ($fx['available'] ?? false) && ! ($fx['stale'] ?? false) ? (float) $fx['amount_cny'] : null;
                $assessment = app(AllocationCostReviewPolicy::class)->assess(true, $configuration['threshold_usd'], $snapshot, $rate);
                if ($approvedReviewFingerprint === null) {
                    $plan['cost_confirmation'] = $snapshot;
                    $plan['cost_review'] = [...$assessment, 'requires_review' => true,
                        'reasons' => array_values(array_unique([...$assessment['reasons'], 'partial_reallocation'])),
                        'state' => 'pending', 'configuration_revision' => $configuration['revision'], 'fx' => $fx,
                        'order_fingerprint' => $this->reviewFingerprint($child), 'fingerprint' => hash('sha256', (string) Str::uuid()),
                        'target_warehouse_id' => (int) $warehouse->id, 'stock_warnings' => $stockWarnings,
                        'stock_exception_acknowledged' => $stockExceptionAcknowledged, 'operator_note' => $note,
                        'submitted_by' => $actor->getAuthIdentifier(), 'prior_warehouse_id' => $before['warehouse_id']];
                    if ($unsubmittedTransfer) {
                        $plan['cost_review']['unsubmitted_staff_transfer'] = true;
                        $plan['cost_review']['routing_revision'] = (int) $child->routing_revision;
                        $plan['cost_review']['workflow_revision'] = (int) $child->workflow_revision;
                    }
                    if ($verifiedCancellation) {
                        $plan['cost_review']['verified_cancelled_moreplus_transfer'] = true;
                        $plan['cost_review']['routing_revision'] = (int) $child->routing_revision;
                        $plan['cost_review']['workflow_revision'] = (int) $child->workflow_revision;
                    }
                    $record = FulfillmentAllocation::query()->updateOrCreate(['order_id' => $child->id], [
                        'status' => AllocationCostReviewSettings::PENDING, 'decision_source' => 'child_reallocation',
                        'selected_plan_key' => $plan['plan_key'], 'plan_snapshot' => $plan, 'manual_assignments' => null,
                        'decision_note' => $note, 'submitted_by' => $actor->getAuthIdentifier(), 'submitted_at' => now()]);
                    $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'order.allocation_cost_review_submitted',
                        Order::class, $child->id, null, $record->plan_snapshot, 'partial_reallocation_cost_review_required');

                    return $child->fresh(['shipment.warehouse', 'fulfillmentAllocation']);
                }
                $saved = $reviewAllocation->plan_snapshot;
                abort_unless(hash_equals((string) ($saved['cost_review']['order_fingerprint'] ?? ''), $this->reviewFingerprint($child))
                    && ($saved['segments'] ?? []) == $plan['segments']
                    && ($saved['cost_review']['stock_warnings'] ?? null) == $stockWarnings
                    && ($saved['cost_review']['target_warehouse_id'] ?? null) === (int) $warehouse->id,
                    409, '子单、库存或分仓方案已变化，请驳回后重新提交。');
                $saved['cost_review']['approval_price_evidence'] = AllocationPlanCostConfirmation::reviewPriceEvidence($saved['cost_confirmation'] ?? [], $snapshot);
                // Released only in the same transaction as the approved physical route change.
                $reviewAllocation->forceFill(['status' => 'submitted', 'plan_snapshot' => $saved])->save();
                if ($sameWarehouse) {
                    return $child->fresh(['shipment.warehouse', 'fulfillmentAllocation']);
                }
            }

            // ShipmentService enforces route == physical warehouse. Align the
            // proposed route inside this transaction before saving its draft;
            // any failed guard rolls both changes back together.
            $previousRoute = $child->routing_warehouse_code;
            $child->routing_warehouse_code = $canonicalCode;
            $child->save();
            $updated = $this->shipments->saveDraft($child, [
                'warehouse_id' => (int) $warehouse->getKey(),
                'warehouse_selection_source' => 'partial_reallocation',
                'carrier' => $carrier !== '' ? $carrier : null,
                'service' => $service !== '' ? $service : null,
                'carrier_selection_source' => $carrier !== '' ? 'automatic' : null,
                'logistics_note' => trim((string) $note) !== '' ? trim((string) $note) : $child->shipment?->logistics_note,
            ], $actor, allowUnreservedAllocation: true, canonicalAllocation: $approvedReviewFingerprint !== null || $excluded);

            foreach ($child->items as $item) {
                $mapped = $this->finalSkus->expected((int) $item->product_id, (int) $warehouse->getKey());
                $finalSku = $mapped ?? $this->finalSkus->resolveForAllocation(
                    (int) $item->product_id, $canonicalCode,
                    (string) ($item->sku), true,
                );
                abort_if($finalSku === '', 422, '新仓库没有有效最终 SKU');
                $item->forceFill([
                    'sku' => $finalSku,
                    'resolved_fulfillment_sku' => $finalSku,
                    'final_sku' => $mapped,
                ])->save();
            }

            if (! $replacement) {
                $this->updateAllocationSnapshot($parent, $child, $warehouse, $carrier !== '' ? $carrier : null, $service !== '' ? $service : null, $actor, $note, $stockWarnings);
            }
            if ($replacement || $unsubmittedTransfer) {
                $updated->operationalMarkers()->whereIn('marker', ['domestic_reviewed', 'domestic_stockout', 'stockout', WarehouseExceptionResolution::RETRY_RELEASED])->delete();
            }
            $this->syncRoutingAndReview($updated, $warehouse, $actor, $previousRoute, $replacement || $verifiedCancellation || $unsubmittedTransfer);

            $fresh = $updated->fresh(['items', 'shipment.warehouse', 'fulfillmentParent']);
            $this->audit->record(
                AuditActor::user($actor, AuditSource::Web),
                'fulfillment.pending_reallocated',
                Order::class,
                $fresh->getKey(),
                before: $before,
                after: [
                    'warehouse_id' => (int) $warehouse->getKey(),
                    'warehouse_code' => $canonicalCode,
                    'carrier' => $carrier !== '' ? $carrier : null,
                    'service' => $service !== '' ? $service : null,
                    'parent_order_id' => (int) $parent->getKey(),
                    ...($excluded ? ['cost_confirmation' => $snapshot, 'cost_review_scope' => 'excluded_source'] : []),
                    'suffix' => $child->fulfillment_suffix,
                    'operator_note' => trim((string) $note) !== '' ? trim((string) $note) : null,
                    'stock_exception_acknowledged' => $stockWarnings !== [],
                    'stock_exception_warnings' => $stockWarnings,
                ],
                reason: 'partial_pending_fulfillment_reallocation',
            );

            return $fresh;
        });
    }

    /**
     * A recovered child uses the same canonical route and review contract as
     * any other pending fulfillment. Update the route, physical warehouse and
     * parent allocation snapshot in one transaction.
     */
    private function syncRoutingAndReview(Order $child, Warehouse $warehouse, Authenticatable $actor, ?string $fromCode, bool $forceReview = false): void
    {
        $code = strtoupper(trim((string) $warehouse->code));
        $fromStatus = $child->workflow_status;
        $child->routing_warehouse_code = $code;
        $child->routing_revision = (int) $child->routing_revision + 1;
        if ($fromStatus === 'pending_allocation' || ($forceReview && $fromStatus !== 'pending_review')) {
            $child->workflow_status = 'pending_review';
            $child->workflow_revision = (int) $child->workflow_revision + 1;
        }
        $child->save();

        if ($forceReview && OverseaWarehouseReviewService::canonicalWarehouseCode($code) !== null) {
            OverseaWarehouseReview::query()->firstOrCreate(['order_id' => $child->getKey()], ['submitted_warehouse_id' => $warehouse->getKey(), 'status' => 'pending', 'progress' => 'pending_review']);
        }
        OverseaWarehouseReview::query()->where('order_id', $child->getKey())->update([
            'status' => 'pending', 'progress' => 'pending_review',
            'submitted_warehouse_id' => $warehouse->getKey(),
            'reviewed_warehouse_id' => null, 'reviewed_by' => null, 'reviewed_at' => null,
        ]);
        DB::table('order_warehouse_route_histories')->insert([
            'order_id' => $child->getKey(), 'actor_id' => $actor->getAuthIdentifier(),
            'from_code' => $fromCode, 'to_code' => $code,
            'revision' => $child->routing_revision, 'created_at' => now(),
        ]);
        if ($fromStatus === 'pending_allocation' || ($forceReview && $fromStatus !== 'pending_review')) {
            OrderWorkflowStatusHistory::query()->create([
                'order_id' => $child->getKey(), 'actor_id' => $actor->getAuthIdentifier(),
                'from_status' => $fromStatus, 'to_status' => 'pending_review',
                'revision' => (int) $child->workflow_revision,
            ]);
        }
    }

    private function reviewFingerprint(Order $child): string
    {
        $child->load(['address', 'items', 'shipment']);

        return hash('sha256', json_encode([
            (int) $child->workflow_revision, (int) $child->routing_revision, $child->fulfillment_parent_id,
            $child->address?->getAttributes(), $child->shipment?->getAttributes(),
            $child->items->sortBy('id')->map(fn ($item) => $item->getAttributes())->values()->all(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function reviewPlan(Order $child, Warehouse $warehouse, ?string $carrier, ?string $service, bool $manual = true): array
    {
        $code = strtoupper((string) $warehouse->code);
        $items = $child->items->map(function ($item) use ($warehouse, $code, $manual): array {
            $sku = $this->finalSkus->expected((int) $item->product_id, (int) $warehouse->id)
                ?? $this->finalSkus->resolveForAllocation((int) $item->product_id, $code, (string) ($item->sku), $manual);
            abort_if($sku === '', 422, '新仓库没有有效最终 SKU。');

            return ['order_item_id' => (int) $item->id, 'resolved_product_id' => (int) $item->product_id,
                'resolved_fulfillment_sku' => $sku, 'quantity' => (int) $item->quantity];
        })->values()->all();
        $segments = [['source_code' => $code, 'warehouse_id' => (int) $warehouse->id, 'warehouse_name' => $warehouse->name,
            'carrier' => $carrier, 'service' => $service, 'items' => $items]];

        return ['plan_key' => 'child:'.substr(hash('sha256', json_encode($segments, JSON_THROW_ON_ERROR)), 0, 16),
            'segments' => $segments, 'shipment_count' => 1, 'label' => '子单变更至'.$warehouse->name];
    }

    /** Existing child only: no modification of its shipped siblings. */
    public function decideStaged(Order $child, FulfillmentAllocation $allocation, Authenticatable $actor, string $decision, string $note, ?float $actualUsd): FulfillmentAllocation
    {
        app(AllocationCostReviewSettings::class)->assertAdministrator($actor);
        abort_unless(DB::transactionLevel() > 0 && $allocation->status === AllocationCostReviewSettings::PENDING && (int) $allocation->order_id === (int) $child->id, 409, '子单审核状态已变化。');
        $plan = $allocation->plan_snapshot;
        $before = $plan['cost_review'];
        if ($decision === 'approve') {
            if ($before['verified_cancelled_moreplus_transfer'] ?? false) {
                abort_unless((int) $before['target_warehouse_id'] === (int) Warehouse::query()->where('code', 'US-NY')->value('id'), 409, '专项审核目标仓已变化。');
                $this->reallocateCancelledMorePlusToNy($child, $actor, (int) $before['routing_revision'],
                    (int) $before['workflow_revision'], (string) $before['operator_note'], $before['fingerprint']);
            } elseif ($before['unsubmitted_staff_transfer'] ?? false) {
                $this->reallocateUnsubmittedChild($child, (int) $before['target_warehouse_id'], $actor,
                    (int) $before['routing_revision'], (int) $before['workflow_revision'], (string) $before['operator_note'], $before['fingerprint']);
            } else {
                $this->reallocate($child, (int) $before['target_warehouse_id'], $actor, $before['operator_note'] ?? null,
                    (bool) ($before['stock_exception_acknowledged'] ?? false), $before['fingerprint']);
            }
        }
        if ($decision === 'approve') {
            $plan = $allocation->fresh()->plan_snapshot;
        }
        $plan['cost_review'] = [...$plan['cost_review'], 'state' => $decision === 'approve' ? 'approved' : 'rejected',
            'reviewed_by' => $actor->getAuthIdentifier(), 'reviewed_at' => now('Asia/Shanghai')->toIso8601String(),
            'note' => $note, 'reported_actual_usd' => $actualUsd];
        $allocation->forceFill(['status' => $decision === 'approve' ? 'submitted' : AllocationCostReviewSettings::CHILD_RETURNED, 'plan_snapshot' => $plan])->save();
        $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'order.allocation_cost_review_'.$plan['cost_review']['state'],
            Order::class, $child->id, $before, $plan['cost_review'], 'administrator_child_cost_review_decision');

        return $allocation->fresh();
    }

    /** Compare actual child SKUs only; a different warehouse SKU is not assumed equivalent. */
    public function alternativesStaged(Order $child, FulfillmentAllocation $allocation, Authenticatable $actor): array
    {
        app(AllocationCostReviewSettings::class)->assertAdministrator($actor);
        $child->load(['items', 'address', 'fulfillmentParent.address', 'shipment.warehouse']);
        $review = $allocation->plan_snapshot['cost_review'];
        abort_unless(hash_equals((string) $review['order_fingerprint'], $this->reviewFingerprint($child)), 409, '子单已变化，请驳回后重新提交。');
        $this->assertPending($child);
        if ($review['verified_cancelled_moreplus_transfer'] ?? false) {
            return ['selected_estimated_usd' => $review['estimated_total_usd'] ?? null, 'alternatives' => [],
                'unverified_count' => 0, 'unexamined_count' => 0, 'estimate_only' => true,
                'message' => '本次专项仅授权转美东，管理员批准时重新核实原仓取消和运费。'];
        }
        if ($review['unsubmitted_staff_transfer'] ?? false) {
            return ['selected_estimated_usd' => $review['estimated_total_usd'] ?? null, 'alternatives' => [],
                'unverified_count' => 0, 'unexamined_count' => 0, 'estimate_only' => true,
                'message' => '员工申请的原子单改仓方案；批准时重新核验历史提交状态及实际运费。'];
        }
        $this->assertNoDispatchEvidence($child);
        $fx = app(FxReferenceSettingsService::class)->convertToCny([['currency' => 'USD', 'revenue' => 1]]);
        $rate = ($fx['available'] ?? false) && ! ($fx['stale'] ?? false) ? (float) $fx['amount_cny'] : null;
        $policy = app(AllocationCostReviewPolicy::class);
        $quote = app(AllocationPlanCostConfirmation::class);
        $baseline = $policy->assess(true, (float) $review['threshold_usd'], $quote->quote($child, $allocation->plan_snapshot, $actor), $rate)['estimated_total_usd'];
        $rows = [];
        $unverified = 0;
        $country = $child->fulfillment_role === 'replacement' ? $child->address?->country : $child->fulfillmentParent?->address?->country;
        $warehouses = Warehouse::query()->where('is_active', true)->whereIn('code', config('warehouse_master.fulfillment_codes', []))->get();
        foreach ($warehouses as $warehouse) {
            $code = strtoupper((string) $warehouse->code);
            if (in_array($code, ['OUTSOURCE', 'US-AMZ', 'TINGON'], true) || ! app(WarehouseRoutingPolicy::class)->destinationAllowed($country, $code)) {
                $unverified++;

                continue;
            }
            $assignments = $child->items->map(fn ($item) => ['order_item_id' => $item->id, 'source_code' => $code])->all();
            if ($this->stockGate->warnings($child, $assignments) !== []) {
                $unverified++;

                continue;
            }
            $route = $code === 'FACTORY' ? [] : $this->carrierRouting->warehouseRoute($country, $code);
            try {
                $plan = $this->reviewPlan($child, $warehouse, $route['carrier'] ?? null, $route['service'] ?? null, false);
            } catch (HttpException $exception) {
                $unverified++;

                continue;
            }
            if ($plan['segments'][0]['items'] !== $allocation->plan_snapshot['segments'][0]['items']) {
                $unverified++;

                continue;
            }
            $amount = $policy->assess(true, (float) $review['threshold_usd'], $quote->quote($child, $plan, $actor), $rate)['estimated_total_usd'];
            if ($amount === null) {
                $unverified++;

                continue;
            }
            $rows[] = ['plan_key' => $plan['plan_key'], 'label' => $plan['label'], 'warehouses' => [$warehouse->name], 'estimated_usd' => $amount,
                'estimated_savings_usd' => $baseline === null ? null : round($baseline - $amount, 2)];
        }

        return ['selected_estimated_usd' => $baseline, 'alternatives' => collect($rows)->sortBy('estimated_usd')->values()->all(),
            'unverified_count' => $unverified, 'unexamined_count' => 0, 'estimate_only' => true, 'message' => '仅比较当前未发货子单；已发货兄弟单不参与变更。'];
    }

    private function assertPending(Order $child): void
    {
        $shipment = $child->shipment;
        abort_if($child->order_status?->value !== 'pending_shipment'
            || ($shipment && ($shipment->shipment_status !== 'pending'
                || filled($shipment->tracking_number) || $shipment->shipped_at !== null)),
            409, '该履约已经进入实际物流，不能调整分仓');
    }

    private function assertNoDispatchEvidence(Order $child): void
    {
        abort_if($child->shipmentAttempts()->exists()
            || DB::table('shipout_dispatch_attempts')->where('order_id', $child->id)->exists()
            || DB::table('xlwms_dispatch_attempts')->where('order_id', $child->id)->exists(), 409,
            '该履约已有仓库推送记录，请核实仓库是否接单后再重新分仓。');
    }

    private function logisticsStarted(Order $segment): bool
    {
        $shipment = $segment->shipment;
        if (! $shipment) {
            return false;
        }

        return $shipment->shipment_status !== 'pending' || filled($shipment->tracking_number) || $shipment->shipped_at !== null;
    }

    private function updateAllocationSnapshot(
        Order $parent,
        Order $child,
        Warehouse $warehouse,
        ?string $carrier,
        ?string $service,
        Authenticatable $actor,
        ?string $note,
        array $stockWarnings,
    ): void {
        $allocation = FulfillmentAllocation::query()->where('order_id', $parent->getKey())->lockForUpdate()->first();
        if (! $allocation) {
            return;
        }

        $snapshot = is_array($allocation->plan_snapshot) ? $allocation->plan_snapshot : [];
        $segments = array_values((array) ($snapshot['segments'] ?? []));
        $index = ord(strtoupper((string) $child->fulfillment_suffix)[0]) - ord('A');
        if (isset($segments[$index])) {
            $segments[$index]['source_type'] = strtoupper((string) $warehouse->code) === 'FACTORY' ? 'factory' : 'warehouse';
            $segments[$index]['source_code'] = strtoupper(trim((string) $warehouse->code));
            $segments[$index]['warehouse_id'] = (int) $warehouse->getKey();
            $segments[$index]['warehouse_name'] = (string) $warehouse->name;
            $segments[$index]['carrier'] = $carrier;
            $segments[$index]['service'] = $service;
            $segments[$index]['carrier_selection_source'] = $carrier ? 'automatic' : null;
        }
        $snapshot['segments'] = $segments;

        $derived = array_values((array) ($snapshot['derived_orders'] ?? []));
        foreach ($derived as &$row) {
            if (($row['suffix'] ?? null) !== $child->fulfillment_suffix) {
                continue;
            }
            $row['warehouse_id'] = (int) $warehouse->getKey();
            $row['warehouse_code'] = strtoupper(trim((string) $warehouse->code));
            $row['warehouse_name'] = (string) $warehouse->name;
            $row['carrier'] = $carrier;
            $row['service'] = $service;
            $row['carrier_selection_source'] = $carrier ? 'automatic' : null;
        }
        unset($row);
        $snapshot['derived_orders'] = $derived;
        $snapshot['execution_status'] = 'partial_pending_fulfillment_reallocated';
        if ($stockWarnings !== []) {
            $history = (array) ($snapshot['stock_exception_reallocations'] ?? []);
            $history[] = [
                'suffix' => $child->fulfillment_suffix,
                'actor_id' => $actor->getAuthIdentifier(),
                'acknowledged_at' => now()->toIso8601String(),
                'warnings' => $stockWarnings,
            ];
            $snapshot['stock_exception_reallocations'] = $history;
        }
        $signature = json_encode($segments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $snapshot['plan_key'] = 'partial:'.substr(hash('sha256', (string) $signature), 0, 16);

        $manualAssignments = is_array($allocation->manual_assignments) ? $allocation->manual_assignments : null;
        $segmentItemIds = collect($segments[$index]['items'] ?? [])->pluck('order_item_id')->map(fn ($id): int => (int) $id)->all();
        if ($manualAssignments !== null && $segmentItemIds !== []) {
            foreach ($manualAssignments as &$assignment) {
                if (! in_array((int) ($assignment['order_item_id'] ?? 0), $segmentItemIds, true)) {
                    continue;
                }
                $assignment['source_code'] = strtoupper(trim((string) $warehouse->code));
                $assignment['carrier'] = $carrier;
                $assignment['service'] = $service;
                $assignment['carrier_selection_source'] = $carrier ? 'automatic' : null;
            }
            unset($assignment);
        }

        $allocation->forceFill([
            'decision_source' => 'manual',
            'selected_plan_key' => $snapshot['plan_key'],
            'plan_snapshot' => $snapshot,
            'manual_assignments' => $manualAssignments,
            'decision_note' => trim((string) $note) !== '' ? trim((string) $note) : $allocation->decision_note,
            'submitted_by' => $actor->getAuthIdentifier(),
            'submitted_at' => now(),
        ])->save();
    }
}
