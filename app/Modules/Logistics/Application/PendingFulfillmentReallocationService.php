<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Logistics\Infrastructure\Models\OverseaWarehouseReview;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderWorkflowStatusHistory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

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
        return DB::transaction(function () use ($fulfillment, $warehouseId, $actor, $note, $stockExceptionAcknowledged, $approvedReviewFingerprint): Order {
            $child = Order::query()
                ->with(['shipment.warehouse', 'items', 'fulfillmentParent.address', 'fulfillmentParent.fulfillmentAllocation', 'fulfillmentParent.originalFulfillmentChildren.shipment'])
                ->whereKey($fulfillment->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($child->isOperationallyArchived(), 409, '归档订单不能重新分仓。');

            abort_unless($child->fulfillment_parent_id !== null && (string) ($child->fulfillment_role ?? '') !== 'replacement', 422, '只有原始拆分履约可以单独调整分仓');
            abort_unless($child->fulfillment_suffix !== null, 422, '履约缺少拆分后缀');
            $this->assertPending($child);

            $configuration = app(AllocationCostReviewSettings::class)->current(true);
            $reviewAllocation = $child->fulfillmentAllocation()->lockForUpdate()->first();
            $returned = $reviewAllocation?->status === AllocationCostReviewSettings::CHILD_RETURNED;
            abort_if($reviewAllocation?->status === AllocationCostReviewSettings::PENDING && $approvedReviewFingerprint === null,409,'该子单已进入管理员费用审核，请勿重复提交。');
            if ($approvedReviewFingerprint !== null) {
                app(AllocationCostReviewSettings::class)->assertAdministrator($actor);
                abort_unless($configuration['enabled'] && $reviewAllocation?->status === AllocationCostReviewSettings::PENDING
                    && $reviewAllocation->decision_source === 'child_reallocation'
                    && hash_equals((string) ($reviewAllocation->plan_snapshot['cost_review']['fingerprint'] ?? ''),$approvedReviewFingerprint),
                    409,'子单审核已变化，请刷新。');
            }
            $parent = $child->fulfillmentParent;
            abort_unless($parent, 422, '找不到父订单');
            AllocationCostReviewHold::assertReleased($parent);
            $siblings = $parent->originalFulfillmentChildren;
            abort_unless($siblings->count() > 1, 409, '单履约订单请使用整单重新分仓');
            // The old partial-flow gate is correct for ordinary segments, but
            // an explicitly reset A/B child must not become impossible to route
            // merely because its sibling has not shipped yet.
            $reactivatedUnassignedChild = $child->workflow_status === 'pending_allocation'
                || ($child->routing_warehouse_code === 'UNASSIGNED'
                    && ($child->shipment === null || $child->shipment->warehouse_id === null));
            abort_unless($reactivatedUnassignedChild
                || $siblings->contains(fn (Order $segment): bool => $segment->getKey() !== $child->getKey() && $this->logisticsStarted($segment)),
                409, '所有履约都尚未进入物流，请使用整单重新分仓');
            $this->assertNoDispatchEvidence($child);

            $allowedCodes = array_map('strtoupper', (array) config('warehouse_master.fulfillment_codes', []));
            $warehouse = Warehouse::query()->whereKey($warehouseId)->where('is_active', true)->first();
            abort_unless($warehouse && in_array(strtoupper((string) $warehouse->code), $allowedCodes, true), 422, '目标仓库不可用于履约分仓');
            if ($configuration['enabled']) {
                abort_unless(app(WarehouseRoutingPolicy::class)->destinationAllowed($parent->address?->country,(string) $warehouse->code),422,'目标仓库不支持该目的地。');
            }

            $before = [
                'warehouse_id' => $child->shipment?->warehouse_id,
                'warehouse_code' => $child->shipment?->warehouse?->code,
                'carrier' => $child->shipment?->carrier,
                'service' => $child->shipment?->service,
            ];
            $sameWarehouse = (int) ($child->shipment?->warehouse_id ?? 0) === (int) $warehouse->getKey();
            abort_if($sameWarehouse && ! $returned && $approvedReviewFingerprint === null,422,'请选择不同的目标仓库');

            $stockWarnings = $this->stockGate->assertAcknowledged(
                $child,
                $child->items->map(fn ($item): array => [
                    'order_item_id' => (int) $item->id,
                    'source_code' => (string) $warehouse->code,
                ])->all(),
                $stockExceptionAcknowledged,
            );
            $canonicalCode = strtoupper(trim((string) $warehouse->code));
            $route = $canonicalCode === 'FACTORY'
                ? [] : $this->carrierRouting->warehouseRoute($parent->address?->country, $canonicalCode);
            $carrier = trim((string) ($route['carrier'] ?? ''));
            $service = trim((string) ($route['service'] ?? ''));

            if ($configuration['enabled']) {
                $plan = $this->reviewPlan($child,$warehouse,$carrier ?: null,$service ?: null);
                $snapshot = app(AllocationPlanCostConfirmation::class)->quote($child,$plan,$actor);
                unset($snapshot['confirmation_token']);
                $snapshot['confirmation_status'] = 'awaiting_administrator';
                $snapshot['confirmed_by'] = null;
                $snapshot['confirmed_at'] = null;
                $fx = app(\App\Modules\Finance\Application\FxReferenceSettingsService::class)->convertToCny([['currency'=>'USD','revenue'=>1]]);
                $rate = ($fx['available'] ?? false) && ! ($fx['stale'] ?? false) ? (float) $fx['amount_cny'] : null;
                $assessment = app(AllocationCostReviewPolicy::class)->assess(true,$configuration['threshold_usd'],$snapshot,$rate);
                if ($approvedReviewFingerprint === null) {
                    $plan['cost_confirmation'] = $snapshot;
                    $plan['cost_review'] = [...$assessment,'requires_review'=>true,
                        'reasons'=>array_values(array_unique([...$assessment['reasons'],'partial_reallocation'])),
                        'state'=>'pending','configuration_revision'=>$configuration['revision'],'fx'=>$fx,
                        'order_fingerprint'=>$this->reviewFingerprint($child),'fingerprint'=>hash('sha256',(string) \Illuminate\Support\Str::uuid()),
                        'target_warehouse_id'=>(int) $warehouse->id,'stock_warnings'=>$stockWarnings,
                        'stock_exception_acknowledged'=>$stockExceptionAcknowledged,'operator_note'=>$note,
                        'submitted_by'=>$actor->getAuthIdentifier(),'prior_warehouse_id'=>$before['warehouse_id']];
                    $record = FulfillmentAllocation::query()->updateOrCreate(['order_id'=>$child->id],[
                        'status'=>AllocationCostReviewSettings::PENDING,'decision_source'=>'child_reallocation',
                        'selected_plan_key'=>$plan['plan_key'],'plan_snapshot'=>$plan,'manual_assignments'=>null,
                        'decision_note'=>$note,'submitted_by'=>$actor->getAuthIdentifier(),'submitted_at'=>now()]);
                    $this->audit->record(AuditActor::user($actor,AuditSource::Web),'order.allocation_cost_review_submitted',
                        Order::class,$child->id,null,$record->plan_snapshot,'partial_reallocation_cost_review_required');
                    return $child->fresh(['shipment.warehouse','fulfillmentAllocation']);
                }
                $saved = $reviewAllocation->plan_snapshot;
                abort_unless(hash_equals((string) ($saved['cost_review']['order_fingerprint'] ?? ''),$this->reviewFingerprint($child))
                    && ($saved['segments'] ?? []) == $plan['segments']
                    && ($saved['cost_review']['stock_warnings'] ?? null) == $stockWarnings
                    && ($saved['cost_review']['target_warehouse_id'] ?? null) === (int) $warehouse->id,
                    409,'子单、库存或分仓方案已变化，请驳回后重新提交。');
                foreach (['groups','total_cny','unknown_group_count','partial_group_count','factory_default_reference'] as $key) {
                    abort_unless(($saved['cost_confirmation'][$key] ?? null) == ($snapshot[$key] ?? null),409,'子单运费报价已变化，请驳回后重新提交。');
                }
                // Released only in the same transaction as the approved physical route change.
                $reviewAllocation->forceFill(['status'=>'submitted'])->save();
                if ($sameWarehouse) {
                    return $child->fresh(['shipment.warehouse','fulfillmentAllocation']);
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
            ], $actor, canonicalAllocation: $approvedReviewFingerprint !== null);

            foreach ($child->items as $item) {
                $mapped = $this->finalSkus->expected((int) $item->product_id, (int) $warehouse->getKey());
                $finalSku = $mapped ?? $this->finalSkus->resolve(
                    (int) $item->product_id, $canonicalCode,
                    (string) ($item->source_sku ?: $item->sku),
                );
                abort_if($finalSku === '', 422, '新仓库没有有效最终 SKU');
                $item->forceFill([
                    'sku' => $finalSku,
                    'resolved_fulfillment_sku' => $finalSku,
                    'final_sku' => $mapped,
                ])->save();
            }

            $this->updateAllocationSnapshot($parent, $child, $warehouse, $carrier !== '' ? $carrier : null, $service !== '' ? $service : null, $actor, $note, $stockWarnings);
            $this->syncRoutingAndReview($updated, $warehouse, $actor, $previousRoute);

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
    private function syncRoutingAndReview(Order $child, Warehouse $warehouse, Authenticatable $actor, ?string $fromCode): void
    {
        $code = strtoupper(trim((string) $warehouse->code));
        $fromStatus = $child->workflow_status;
        $child->routing_warehouse_code = $code;
        $child->routing_revision = (int) $child->routing_revision + 1;
        if ($fromStatus === 'pending_allocation') {
            $child->workflow_status = 'pending_review';
            $child->workflow_revision = (int) $child->workflow_revision + 1;
        }
        $child->save();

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
        if ($fromStatus === 'pending_allocation') {
            OrderWorkflowStatusHistory::query()->create([
                'order_id' => $child->getKey(), 'actor_id' => $actor->getAuthIdentifier(),
                'from_status' => 'pending_allocation', 'to_status' => 'pending_review',
                'revision' => (int) $child->workflow_revision,
            ]);
        }
    }

    private function reviewFingerprint(Order $child): string
    {
        $child->load(['address','items','shipment']);
        return hash('sha256',json_encode([
            (int) $child->workflow_revision,(int) $child->routing_revision,$child->fulfillment_parent_id,
            $child->address?->getAttributes(),$child->shipment?->getAttributes(),
            $child->items->sortBy('id')->map(fn ($item)=>$item->getAttributes())->values()->all(),
        ],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function reviewPlan(Order $child, Warehouse $warehouse, ?string $carrier, ?string $service): array
    {
        $code = strtoupper((string) $warehouse->code);
        $items = $child->items->map(function ($item) use ($warehouse,$code): array {
            $sku=$this->finalSkus->expected((int) $item->product_id,(int) $warehouse->id)
                ?? $this->finalSkus->resolve((int) $item->product_id,$code,(string) ($item->source_sku ?: $item->sku));
            abort_if($sku === '',422,'新仓库没有有效最终 SKU。');
            return ['order_item_id'=>(int) $item->id,'resolved_product_id'=>(int) $item->product_id,
                'resolved_fulfillment_sku'=>$sku,'quantity'=>(int) $item->quantity];
        })->values()->all();
        $segments=[['source_code'=>$code,'warehouse_id'=>(int) $warehouse->id,'warehouse_name'=>$warehouse->name,
            'carrier'=>$carrier,'service'=>$service,'items'=>$items]];
        return ['plan_key'=>'child:'.substr(hash('sha256',json_encode($segments,JSON_THROW_ON_ERROR)),0,16),
            'segments'=>$segments,'shipment_count'=>1,'label'=>'子单变更至'.$warehouse->name];
    }

    /** Existing child only: no modification of its shipped siblings. */
    public function decideStaged(Order $child,FulfillmentAllocation $allocation,Authenticatable $actor,string $decision,string $note,?float $actualUsd): FulfillmentAllocation
    {
        app(AllocationCostReviewSettings::class)->assertAdministrator($actor);
        abort_unless(DB::transactionLevel()>0 && $allocation->status===AllocationCostReviewSettings::PENDING && (int)$allocation->order_id===(int)$child->id,409,'子单审核状态已变化。');
        $plan=$allocation->plan_snapshot;
        $before=$plan['cost_review'];
        if ($decision==='approve') {
            $this->reallocate($child,(int) $before['target_warehouse_id'],$actor,$before['operator_note'] ?? null,
                (bool) ($before['stock_exception_acknowledged'] ?? false),$before['fingerprint']);
        }
        $plan['cost_review']=[...$before,'state'=>$decision==='approve'?'approved':'rejected',
            'reviewed_by'=>$actor->getAuthIdentifier(),'reviewed_at'=>now('Asia/Shanghai')->toIso8601String(),
            'note'=>$note,'reported_actual_usd'=>$actualUsd];
        $allocation->forceFill(['status'=>$decision==='approve'?'submitted':AllocationCostReviewSettings::CHILD_RETURNED,'plan_snapshot'=>$plan])->save();
        $this->audit->record(AuditActor::user($actor,AuditSource::Web),'order.allocation_cost_review_'.$plan['cost_review']['state'],
            Order::class,$child->id,$before,$plan['cost_review'],'administrator_child_cost_review_decision');
        return $allocation->fresh();
    }

    /** Compare actual child SKUs only; a different warehouse SKU is not assumed equivalent. */
    public function alternativesStaged(Order $child,FulfillmentAllocation $allocation,Authenticatable $actor): array
    {
        app(AllocationCostReviewSettings::class)->assertAdministrator($actor);
        $child->load(['items','address','fulfillmentParent.address','shipment.warehouse']);
        $review=$allocation->plan_snapshot['cost_review'];
        abort_unless(hash_equals((string) $review['order_fingerprint'],$this->reviewFingerprint($child)),409,'子单已变化，请驳回后重新提交。');
        $this->assertPending($child);
        $this->assertNoDispatchEvidence($child);
        $fx=app(\App\Modules\Finance\Application\FxReferenceSettingsService::class)->convertToCny([['currency'=>'USD','revenue'=>1]]);
        $rate=($fx['available'] ?? false) && ! ($fx['stale'] ?? false) ? (float) $fx['amount_cny'] : null;
        $policy=app(AllocationCostReviewPolicy::class);
        $quote=app(AllocationPlanCostConfirmation::class);
        $baseline=$policy->assess(true,(float)$review['threshold_usd'],$quote->quote($child,$allocation->plan_snapshot,$actor),$rate)['estimated_total_usd'];
        $rows=[]; $unverified=0;
        $country=$child->fulfillmentParent?->address?->country;
        $warehouses=Warehouse::query()->where('is_active',true)->whereIn('code',config('warehouse_master.fulfillment_codes',[]))->get();
        foreach ($warehouses as $warehouse) {
            $code=strtoupper((string)$warehouse->code);
            if (in_array($code,['OUTSOURCE','US-AMZ','TINGON'],true) || !app(WarehouseRoutingPolicy::class)->destinationAllowed($country,$code)) { $unverified++; continue; }
            $assignments=$child->items->map(fn($item)=>['order_item_id'=>$item->id,'source_code'=>$code])->all();
            if ($this->stockGate->warnings($child,$assignments)!==[]) { $unverified++; continue; }
            $route=$code==='FACTORY'?[]:$this->carrierRouting->warehouseRoute($country,$code);
            $plan=$this->reviewPlan($child,$warehouse,$route['carrier']??null,$route['service']??null);
            if ($plan['segments'][0]['items'] !== $allocation->plan_snapshot['segments'][0]['items']) { $unverified++; continue; }
            $amount=$policy->assess(true,(float)$review['threshold_usd'],$quote->quote($child,$plan,$actor),$rate)['estimated_total_usd'];
            if ($amount===null) { $unverified++; continue; }
            $rows[]=['plan_key'=>$plan['plan_key'],'label'=>$plan['label'],'warehouses'=>[$warehouse->name],'estimated_usd'=>$amount,
                'estimated_savings_usd'=>$baseline===null?null:round($baseline-$amount,2)];
        }
        return ['selected_estimated_usd'=>$baseline,'alternatives'=>collect($rows)->sortBy('estimated_usd')->values()->all(),
            'unverified_count'=>$unverified,'unexamined_count'=>0,'estimate_only'=>true,'message'=>'仅比较当前未发货子单；已发货兄弟单不参与变更。'];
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
