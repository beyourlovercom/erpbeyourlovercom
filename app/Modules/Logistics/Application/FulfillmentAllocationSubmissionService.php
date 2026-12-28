<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Finance\Application\FxReferenceSettingsService;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Logistics\Infrastructure\Models\OverseaWarehouseReview;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Procurement\Application\ExternalProcurementWorkflow;
use App\Modules\Procurement\Infrastructure\Models\ProcurementOrder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class FulfillmentAllocationSubmissionService
{
    private const ALLOWED_SOURCE_CODES = ['OUTSOURCE', 'FACTORY', 'US-NY', 'US-LA', 'US-SM', 'US-AMZ', 'DE', 'CA', 'TINGON'];

    private const MAX_SEGMENTS = 26;

    public function __construct(
        private readonly WarehouseRecommendationService $recommendations,
        private readonly FulfillmentPlanPreviewService $plans,
        private readonly FulfillmentAllocationDecisionService $decisions,
        private readonly FulfillmentDerivedOrderService $derivedOrders,
        private readonly GiftSkuResolutionService $giftSkuResolutions,
        private readonly WarehousePhysicalSkuResolver $physicalSkus,
        private readonly UsFulfillmentZoneResolver $usZones,
        private readonly WarehouseRoutingPolicy $warehouseRouting,
        private readonly CarrierRoutingPolicy $carrierRouting,
        private readonly FulfillmentPaymentGate $paymentGate,
        private readonly PendingAllocationEntryPolicy $entryPolicy,
        private readonly FulfillmentAllocationStockGate $stockGate,
        private readonly ExternalProcurementWorkflow $externalProcurement,
        private readonly AllocationPlanCostConfirmation $costConfirmation,
    ) {}

    public function submitRecommended(Order $order, string $planKey, ?string $note, Authenticatable $actor, ?int $expectedWorkflowRevision = null, ?string $costToken = null, bool $confirmFrozenAllocation = false): FulfillmentAllocation
    {
        return DB::transaction(function () use ($order, $planKey, $note, $actor, $expectedWorkflowRevision, $costToken, $confirmFrozenAllocation): FulfillmentAllocation {
            $locked = Order::query()->with(['address', 'items.product', 'fulfillmentAllocation'])->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            abort_if($locked->isOperationallyArchived(), 409, '运营归档订单不可分仓。');
            abort_if($locked->fulfillmentAllocation?->status === AllocationCostReviewSettings::PENDING, 409, '订单已进入分仓费用审核，请勿重复提交。');
            abort_if($locked->allocation_frozen && ! $confirmFrozenAllocation, 409, '冻结分仓订单必须逐单人工确认。');
            $this->assertReallocationRevision($locked, $expectedWorkflowRevision);
            $this->paymentGate->assertAllowed($locked);
            $this->entryPolicy->assertAllowed($locked);
            abort_unless($locked->order_status?->value === 'pending_shipment', 409, '只有待发货订单可以提交分仓');

            $presented = $this->decisionFor($locked);
            abort_unless((bool) ($presented['can_use_recommendation'] ?? false), 409, '当前数据不足，必须由 Vita 人工判断');
            abort_unless(hash_equals((string) ($presented['recommended_plan_key'] ?? ''), trim($planKey)), 409, '系统推荐方案已变化，请刷新后重新确认');

            return $this->persistAndMaterialize($locked, [
                'decision_source' => 'system_recommendation',
                'recommended_plan_key' => $presented['recommended_plan_key'],
                'selected_plan_key' => $presented['recommended_plan_key'],
                'plan_snapshot' => $presented['recommended_plan'],
                'manual_assignments' => null,
                'decision_note' => $this->nullableNote($note),
            ], $actor, $costToken);
        });
    }

    /** @param list<array{order_item_id:int,source_code:string,gift_mapping_id?:int|null,carrier?:string|null,service?:string|null}> $assignments */
    public function submitManual(Order $order, array $assignments, ?string $note, Authenticatable $actor, bool $stockExceptionAcknowledged = false, ?int $expectedWorkflowRevision = null, ?string $costToken = null, bool $confirmFrozenAllocation = false): FulfillmentAllocation
    {
        $started = hrtime(true);
        $previous = $started;
        $measure = static function (string $stage) use ($order, $started, &$previous): void {
            $now = hrtime(true);
            Log::info('allocation.manual.stage', [
                'order_id' => $order->getKey(),
                'stage' => $stage,
                'stage_ms' => (int) round(($now - $previous) / 1_000_000),
                'elapsed_ms' => (int) round(($now - $started) / 1_000_000),
                'request_id' => request()->attributes->get('erp_request_id'),
            ]);
            $previous = $now;
        };

        return DB::transaction(function () use ($order, $assignments, $note, $actor, $measure, $expectedWorkflowRevision, $costToken, $confirmFrozenAllocation): FulfillmentAllocation {
            $locked = Order::query()->with(['address', 'items.product', 'fulfillmentAllocation'])->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            abort_if($locked->isOperationallyArchived(), 409, '运营归档订单不可分仓。');
            abort_if($locked->fulfillmentAllocation?->status === AllocationCostReviewSettings::PENDING, 409, '订单已进入分仓费用审核，请勿重复提交。');
            abort_if($locked->allocation_frozen && ! $confirmFrozenAllocation, 409, '冻结分仓订单必须逐单人工确认。');
            $this->assertReallocationRevision($locked, $expectedWorkflowRevision);
            $this->paymentGate->assertAllowed($locked);
            $this->entryPolicy->assertAllowed($locked);
            abort_unless($locked->order_status?->value === 'pending_shipment', 409, '只有待发货订单可以提交分仓');
            $this->assertExternalProcurementMayReallocate($locked);
            $measure('order_eligibility');

            [$plan,$resolvedAssignments] = $this->buildManualPlan($locked, $assignments, $actor, $measure);
            $measure('plan_ready');
            // Manual decisions do not need a fresh expensive recommendation under the row lock.
            $submitted = $this->persistAndMaterialize($locked, [
                'decision_source' => 'manual',
                'recommended_plan_key' => $locked->fulfillmentAllocation?->recommended_plan_key,
                'selected_plan_key' => $plan['plan_key'],
                'plan_snapshot' => $plan,
                'manual_assignments' => $resolvedAssignments->map(fn (array $row): array => [
                    'order_item_id' => $row['order_item_id'],
                    'source_code' => $row['source_code'],
                    'gift_mapping_id' => $row['gift_mapping_id'],
                    'replacement_product_id' => $row['replacement_product_id'],
                    'carrier' => $row['carrier'],
                    'service' => $row['service'],
                    'carrier_selection_source' => $row['carrier_selection_source'],
                    'resolved_fulfillment_sku' => $row['resolution']['resolved_fulfillment_sku'] ?? null,
                    'resolved_product_id' => $row['resolution']['resolved_product_id'] ?? null,
                ])->all(),
                'decision_note' => $this->nullableNote($note),
            ], $actor, $costToken);
            $measure('persist_and_materialize');

            return $submitted;
        });
    }

    /**
     * Called only by the automatic allocation service while its order lock and
     * settings lock are held. No user confirmation or synthetic user is invented.
     * Low cost returns the exact evidence for the legacy reservation path.
     */
    public function assessAutomatic(Order $order, string $warehouseCode, ?Authenticatable $actor, array $configuration): array
    {
        abort_unless(DB::transactionLevel() > 0 && $configuration['enabled'], 409, '自动分仓费用审核必须处于启用事务。');
        if (isset($plan['staff_root_transfer'])) {
            $this->assertCostReviewRoot($order, $plan['staff_root_transfer']);

            return ['selected_estimated_usd' => $review['estimated_total_usd'] ?? null, 'alternatives' => [],
                'unverified_count' => 0, 'unexamined_count' => 0, 'estimate_only' => true,
                'message' => '员工确认的原单改仓方案，批准时重新核验原仓与费用。'];
        }
        $this->assertCostReviewRoot($order);
        $this->paymentGate->assertAllowed($order);
        $this->entryPolicy->assertAllowed($order);
        $this->assertExternalProcurementMayReallocate($order);
        $order->load(['address', 'items.product', 'fulfillmentAllocation']);
        $assignments = $order->items->map(fn ($item) => ['order_item_id' => (int) $item->id, 'source_code' => $warehouseCode])->all();
        [$plan] = $this->buildManualPlan($order, $assignments, $actor, static fn (string $stage) => null, strictPhysical: true);
        abort_if(! empty($plan['stock_exception_acknowledgement']) || ! empty($plan['gift_stock_exception_acknowledgement']) || ! empty($plan['sku_mapping_warnings']), 409, '自动分仓库存未核实，请人工处理。');
        $snapshot = $this->costConfirmation->quote($order, $plan, $actor);
        unset($snapshot['confirmation_token']);
        $snapshot['confirmation_status'] = 'system_estimated';
        $snapshot['confirmed_by'] = null;
        $snapshot['confirmed_at'] = null;
        $fx = app(FxReferenceSettingsService::class)->convertToCny([['currency' => 'USD', 'revenue' => 1]]);
        $rate = ($fx['available'] ?? false) && ! ($fx['stale'] ?? false) ? (float) $fx['amount_cny'] : null;
        $assessment = app(AllocationCostReviewPolicy::class)->assessSubmission($order, $configuration['threshold_usd'], $snapshot, $rate);
        $plan['cost_confirmation'] = $snapshot;
        $auditActor = $actor ? AuditActor::user($actor, AuditSource::Web) : AuditActor::system(AuditSource::InternalSystem);
        if (! $assessment['requires_review']) {
            app(AuditRecorder::class)->record($auditActor, 'order.automatic_allocation_cost_checked', Order::class, $order->id,
                null, ['assessment' => $assessment, 'cost_confirmation' => $snapshot], 'automatic_low_cost_plan');

            return ['pending' => false, 'plan' => $plan, 'assessment' => $assessment];
        }
        $plan['cost_review'] = [...$assessment, 'configuration_revision' => $configuration['revision'],
            'fx' => $fx, 'order_fingerprint' => $this->costReviewFingerprint($order),
            'order_business_facts' => $this->costReviewBusinessFacts($order),
            'fingerprint' => hash('sha256', (string) Str::uuid()), 'state' => 'pending',
            'submitted_by' => $actor?->getAuthIdentifier(), 'submission_source' => 'automatic'];
        $allocation = $this->persist($order, [
            'decision_source' => 'automatic', 'recommended_plan_key' => null, 'selected_plan_key' => $plan['plan_key'],
            'plan_snapshot' => $plan, 'manual_assignments' => $assignments, 'decision_note' => '系统自动分仓费用待审核',
        ], $actor, AllocationCostReviewSettings::PENDING);
        app(AuditRecorder::class)->record($auditActor, 'order.allocation_cost_review_submitted', Order::class,
            $order->id, null, $allocation->plan_snapshot, 'administrator_cost_review_required');

        return ['pending' => true, 'plan' => $plan, 'assessment' => $assessment, 'allocation_id' => $allocation->id];
    }

    public function previewRecommendedPlan(Order $order, string $planKey): array
    {
        $order = Order::query()->with(['address', 'items.product', 'fulfillmentAllocation'])->findOrFail($order->id);
        abort_if($order->isOperationallyArchived(), 409, '运营归档订单不可分仓。');
        $this->paymentGate->assertAllowed($order);
        $this->entryPolicy->assertAllowed($order);
        abort_unless($order->order_status?->value === 'pending_shipment', 409, '只有待发货订单可以提交分仓');
        $presented = $this->decisionFor($order);
        abort_unless((bool) ($presented['can_use_recommendation'] ?? false) && hash_equals((string) ($presented['recommended_plan_key'] ?? ''), trim($planKey)), 409, '系统推荐方案已变化，请刷新后重新确认');

        return $this->resolveRecommendedPlan($order, $presented['recommended_plan']);
    }

    public function previewManualPlan(Order $order, array $assignments, Authenticatable $actor): array
    {
        $locked = Order::query()->with(['address', 'items.product', 'fulfillmentAllocation'])->findOrFail($order->getKey());
        abort_if($locked->isOperationallyArchived(), 409, '运营归档订单不可分仓。');
        $this->paymentGate->assertAllowed($locked);
        $this->entryPolicy->assertAllowed($locked);
        abort_unless($locked->order_status?->value === 'pending_shipment', 409, '只有待发货订单可以提交分仓');
        $this->assertExternalProcurementMayReallocate($locked);
        [$plan] = $this->buildManualPlan($locked, $assignments, $actor, static fn (string $stage) => null);

        return $plan;
    }

    /** Reuse canonical single-leg allocation, preserving the existing root identity. */
    public function transferUnsubmittedRoot(Order $order, int $warehouseId, Authenticatable $actor, int $routingRevision, int $workflowRevision, string $note, ?string $confirmation): FulfillmentAllocation
    {
        abort_unless(app(LogisticsExecutionAccess::class)->allows($actor), 403, '无履约操作权限');
        abort_unless(trim($note) !== '', 422, '请记录改仓原因');

        return DB::transaction(function () use ($order, $warehouseId, $actor, $routingRevision, $workflowRevision, $note, $confirmation): FulfillmentAllocation {
            $locked = Order::query()->eligibleForOperations()->with(['address', 'items.product', 'fulfillmentAllocation'])->whereKey($order->id)->lockForUpdate()->firstOrFail();
            KolOrderAccessScope::authorize($actor, $locked);
            $shipment = $locked->shipment()->lockForUpdate()->firstOrFail();
            $source = (int) $shipment->warehouse_id;
            abort_unless((int) $locked->routing_revision === $routingRevision && (int) $locked->workflow_revision === $workflowRevision, 409, '订单状态已变化，请刷新。');
            abort_if($locked->fulfillmentAllocation?->status === AllocationCostReviewSettings::PENDING, 409, '费用审核已存在，请勿重复提交。');
            $target = Warehouse::query()->whereKey($warehouseId)->where('is_active', true)->firstOrFail();
            $code = strtoupper((string) $target->code);
            $facts = ['source_warehouse_id' => $source, 'target_warehouse_id' => $warehouseId,
                'shipment_fingerprint' => hash('sha256', json_encode($shipment->getAttributes(), JSON_THROW_ON_ERROR))];
            $this->assertUnsubmittedRootTransfer($locked, $facts);
            $this->entryPolicy->assertAllowed($locked);
            $assignments = $locked->items->map(fn ($item) => ['order_item_id' => (int) $item->id, 'source_code' => $code])->all();
            [$plan, $resolved] = $this->buildManualPlan($locked, $assignments, $actor, static fn (string $stage) => null);
            abort_unless(count($plan['segments'] ?? []) === 1 && (int) ($plan['segments'][0]['warehouse_id'] ?? 0) === $warehouseId, 422, '请使用单仓方案。');
            foreach ($resolved as $row) {
                $item = $locked->items->firstWhere('id', $row['order_item_id']);
                abort_unless((int) $item->product_id === (int) ($row['resolution']['resolved_product_id'] ?? 0),
                    409, '改仓将改变实际商品身份，请先通过商品分仓界面明确确认 SKU。');
            }
            $quote = $this->costConfirmation->quote($locked, $plan, $actor);
            $warnings = ['确认原仓尚未实际建单，保留原订单号及全部历史，仅变更实际发货仓和目标仓审核。'];
            if (! empty($plan['stock_exception_acknowledgement']['warnings'])) {
                $warnings[] = '目标仓有库存不足或未核实记录；本次只调整分仓，不虚构实际库存。';
            }
            $warnings[] = $quote['total_cny'] !== null ? '当前预估运费人民币 '.$quote['total_cny'].' 元，实际费用以账单为准。' : '当前运费尚不完整，按现有费用审核设置执行。';
            ManualBusinessRisk::confirm($locked, $actor, 'root_warehouse_transfer',
                ['target_warehouse_id' => $warehouseId, 'note' => trim($note)],
                ['routing_revision' => $routingRevision, 'workflow_revision' => $workflowRevision, 'shipment' => $facts,
                    'items' => $locked->items->sortBy('id')->map(fn ($item) => $item->getAttributes())->values()->all(),
                    'segments' => $plan['segments'], 'cost_token' => $quote['confirmation_token'],
                    'stock_warnings' => $plan['stock_exception_acknowledgement']['warnings'] ?? [],
                    'prior_allocation' => $locked->fulfillmentAllocation?->getAttributes()],
                $warnings, $confirmation);
            // Retain the complete former plan in the immutable audit history before replacing it.
            app(AuditRecorder::class)->record(AuditActor::user($actor, AuditSource::Web), 'fulfillment.root_transfer_requested',
                Order::class, $locked->id, ['shipment' => $shipment->getAttributes(), 'allocation' => $locked->fulfillmentAllocation?->toArray()],
                ['target_warehouse_id' => $warehouseId, 'provider_post' => false], 'confirmed_unsubmitted_root_transfer');
            $plan['staff_root_transfer'] = $facts;

            return $this->persistAndMaterialize($locked, [
                'decision_source' => 'manual', 'recommended_plan_key' => $locked->fulfillmentAllocation?->recommended_plan_key,
                'selected_plan_key' => $plan['plan_key'], 'plan_snapshot' => $plan,
                'manual_assignments' => $resolved->map(fn (array $row) => [
                    'order_item_id' => $row['order_item_id'], 'source_code' => $row['source_code'],
                    'replacement_product_id' => $row['replacement_product_id'], 'gift_mapping_id' => $row['gift_mapping_id'],
                    'carrier' => $row['carrier'], 'service' => $row['service'],
                    'carrier_selection_source' => $row['carrier_selection_source'],
                ])->values()->all(),
                'decision_note' => trim($note),
            ], $actor, $quote['confirmation_token']);
        });
    }

    private function assertUnsubmittedRootTransfer(Order $order, array $facts): void
    {
        $shipment = $order->shipment()->lockForUpdate()->firstOrFail();
        $source = strtoupper((string) $shipment->warehouse?->code);
        $target = Warehouse::query()->whereKey((int) ($facts['target_warehouse_id'] ?? 0))->where('is_active', true)->firstOrFail();
        $codes = ['US-LA', 'US-NY', 'US-SM', 'DE', 'CA', 'FACTORY'];
        abort_unless($order->fulfillment_parent_id === null && ! $order->activeFulfillmentChildren()->exists()
            && ! $order->isOperationallyArchived() && ! $order->allocation_frozen
            && $order->order_status?->value === 'pending_shipment' && $shipment->shipment_status === 'pending'
            && (int) $shipment->warehouse_id === (int) ($facts['source_warehouse_id'] ?? 0)
            && (int) $shipment->warehouse_id !== (int) $target->id
            && in_array($source, $codes, true) && in_array(strtoupper((string) $target->code), $codes, true)
            && (blank($order->routing_warehouse_code) || strtoupper((string) $order->routing_warehouse_code) === $source)
            && hash_equals((string) ($facts['shipment_fingerprint'] ?? ''), hash('sha256', json_encode($shipment->getAttributes(), JSON_THROW_ON_ERROR))),
            409, '原单实际仓库、履约状态或方案已变化，请刷新。');
        abort_if(in_array($order->workflow_status, OrderManualHoldStatus::CODES, true)
            || $order->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists(),
            409, '请先处理员工主动设置的冻结或异常状态。');
        $this->paymentGate->assertAllowed($order);
        $this->assertExternalProcurementMayReallocate($order);
        abort_if($order->procurementOrder()->where('origin', 'external')->whereNull('released_at')->exists(), 409, '请先核实外采履约。');
        abort_unless(UnsubmittedFulfillmentEvidence::hasNoExternalClaim($order), 409, '存在真实或待核实的原仓提交证据，请先核对仓库原单。');
        $reservation = app(InventoryReservationRepository::class)->activeForOrder((int) $order->id);
        abort_if($reservation && ((int) $reservation['warehouse_id'] !== (int) $shipment->warehouse_id
            || ! in_array($source, ['US-NY', 'CA'], true)
            || ($source === 'US-NY' && ! config('xlwms.us_ny_inventory_physical_apply_enabled'))
            || ($source === 'CA' && ! config('wlwy.ca_inventory_apply_enabled'))), 409, '原仓库存预留需先核实。');
    }

    private function buildManualPlan(Order $locked, array $assignments, ?Authenticatable $actor, callable $measure, bool $strictPhysical = false): array
    {
        $normalized = collect($assignments)->map(fn (array $row): array => [
            'order_item_id' => (int) ($row['order_item_id'] ?? 0),
            'source_code' => strtoupper(trim((string) ($row['source_code'] ?? ''))) === ExternalProcurementWorkflow::SOURCE_CODE
                ? ExternalProcurementWorkflow::SOURCE_CODE
                : ($this->warehouseRouting->canonicalWarehouseCode((string) ($row['source_code'] ?? '')) ?? ''),
            'replacement_product_id' => isset($row['replacement_product_id']) ? (int) $row['replacement_product_id'] : null,
            'gift_mapping_id' => isset($row['gift_mapping_id']) && $row['gift_mapping_id'] !== '' ? (int) $row['gift_mapping_id'] : null,
            'carrier' => trim((string) ($row['carrier'] ?? '')),
            'service' => isset($row['service']) && trim((string) $row['service']) !== '' ? trim((string) $row['service']) : null,
        ])->values();
        abort_if($normalized->isEmpty(), 422, '请为每个 SKU 选择发货仓库');
        abort_if($normalized->contains(fn (array $row): bool => $row['order_item_id'] <= 0 || ! in_array($row['source_code'], self::ALLOWED_SOURCE_CODES, true)), 422, '人工分仓包含无效仓库');
        abort_if($normalized->contains(fn (array $row): bool => ! $this->warehouseRouting->destinationAllowed($locked->address?->country, $row['source_code'])), 422, '德国仓不支持该收件国家/地区，请选择其他仓库。');
        abort_if($normalized->pluck('order_item_id')->duplicates()->isNotEmpty(), 422, '同一个订单商品不能拆数量到多个仓库');

        $orderItemIds = $locked->items->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
        abort_unless($normalized->pluck('order_item_id')->sort()->values()->all() === $orderItemIds->all(), 422, '必须为订单中的每个 SKU 完成分仓');

        // A manual allocation is the operator's final routing decision. Stock is advisory;
        // preserve the shortage/unknown evidence without requiring a second approval.
        $stockWarnings = $this->stockGate->warnings($locked, $normalized->all());
        $measure('stock_eligibility');

        $resolvedAssignments = $normalized->map(function (array $row) use ($locked, $strictPhysical): array {
            $item = $locked->items->firstWhere('id', $row['order_item_id']);
            abort_unless($item, 422, '分仓方案包含不属于原订单的 SKU');
            $outsource = $row['source_code'] === ExternalProcurementWorkflow::SOURCE_CODE;
            abort_if($outsource && strcasecmp(trim((string) ($item->source_sku ?: $item->sku)), 'gift') === 0,
                422, '外采礼品需先指定实际商品 SKU；不可采购未确认的 gift 占位符');
            $resolution = $this->physicalSkus->resolve($item, $outsource ? 'FACTORY' : $row['source_code'], $row['gift_mapping_id'], ! $strictPhysical, $row['replacement_product_id']);

            // Warehouse allocation must not preselect domestic dispatch logistics.
            // Overseas allocation retains its existing recommended routing.
            $isFactory = in_array($row['source_code'], ['FACTORY', ExternalProcurementWorkflow::SOURCE_CODE], true);
            $route = ($isFactory || $row['source_code'] === 'TINGON') ? [] : $this->carrierRouting->warehouseRoute($locked->address?->country, $row['source_code']);
            $defaultCarrier = trim((string) ($route['carrier'] ?? ''));
            $providedCarrier = $isFactory ? '' : trim((string) ($row['carrier'] ?? ''));
            $carrier = $providedCarrier !== '' ? $providedCarrier : $defaultCarrier;
            // A missing carrier is resolved in the later shipping workflow, not at allocation.
            if ($providedCarrier !== '') {
                abort_unless(Carrier::query()->where('name', $providedCarrier)->where('is_active', true)->exists(), 422, "物流商 {$providedCarrier} 未启用");
            }
            $service = $row['service'] ?? null;
            if ($service === null && ($providedCarrier === '' || strcasecmp($providedCarrier, $defaultCarrier) === 0)) {
                $service = isset($route['service']) && trim((string) $route['service']) !== '' ? trim((string) $route['service']) : null;
            }

            return [
                ...$row,
                'carrier' => $carrier !== '' ? $carrier : null,
                'service' => $isFactory ? null : $service,
                'carrier_selection_source' => $isFactory || $carrier === '' ? null : ($providedCarrier !== '' && ($defaultCarrier === '' || strcasecmp($providedCarrier, $defaultCarrier) !== 0)
                    ? 'manual'
                    : 'automatic'),
                'resolution' => $resolution,
            ];
        })->values();
        $measure('physical_sku_and_carrier');

        // Manual Gift stock exceptions are allocation facts, not inventory adjustments.
        $giftStockExceptions = $resolvedAssignments->filter(
            fn (array $row): bool => is_array($row['resolution']['manual_gift_stock_exception'] ?? null)
        )->map(function (array $row): array {
            return [
                'order_item_id' => $row['order_item_id'],
                'warehouse_code' => $row['source_code'],
                'gift_mapping_id' => $row['gift_mapping_id'],
                'resolved_fulfillment_sku' => $row['resolution']['resolved_fulfillment_sku'],
                ...$row['resolution']['manual_gift_stock_exception'],
            ];
        })->values()->all();

        $skuMappingWarnings = [];
        if (config('warehouse_final_sku.require_verified_mapping')) {
            foreach ($resolvedAssignments as $row) {
                $code = $row['source_code'] === 'OUTSOURCE' ? 'FACTORY' : $row['source_code'];
                $warehouseId = (int) Warehouse::query()->whereRaw('UPPER(code) = ?', [$code])->value('id');
                $productId = (int) $row['resolution']['resolved_product_id'];
                if (app(WarehouseFinalSkuResolver::class)->expected($productId, $warehouseId) === null) {
                    $skuMappingWarnings[] = ['warehouse_code' => $code, 'product_id' => $productId,
                        'sku' => $row['resolution']['resolved_fulfillment_sku'], 'reason' => 'warehouse_sku_mapping_unverified'];
                }
            }
        }

        $sources = $resolvedAssignments->pluck('source_code')->unique()->values();
        abort_if($sources->count() > self::MAX_SEGMENTS, 422, '单订单最多允许 26 个履约来源');
        $carrierConflict = $resolvedAssignments->groupBy('source_code')->contains(
            fn ($rows): bool => $rows->map(fn (array $row): string => $row['carrier'].'|'.($row['service'] ?? ''))->unique()->count() > 1
        );
        abort_if($carrierConflict, 422, '同一发货仓在同一履约组内必须使用同一物流商');

        $warehouseByCode = Warehouse::query()->where('is_active', true)
            ->whereIn(DB::raw('UPPER(code)'), self::ALLOWED_SOURCE_CODES)
            ->get()->keyBy(fn (Warehouse $warehouse): string => strtoupper(trim((string) $warehouse->code)));
        foreach ($sources as $sourceCode) {
            $actualCode = $sourceCode === ExternalProcurementWorkflow::SOURCE_CODE ? 'FACTORY' : $sourceCode;
            abort_unless($warehouseByCode->has($actualCode), 422, "发货仓 {$actualCode} 尚未启用");
        }

        $segments = $sources->map(function (string $sourceCode) use ($resolvedAssignments, $locked, $warehouseByCode): array {
            $isExternal = $sourceCode === ExternalProcurementWorkflow::SOURCE_CODE;
            $warehouse = $warehouseByCode->get($isExternal ? 'FACTORY' : $sourceCode);
            $sourceAssignments = $resolvedAssignments->where('source_code', $sourceCode)->values();
            $routeAssignment = $sourceAssignments->first();
            $items = $sourceAssignments->map(function (array $assignment) use ($locked): array {
                $item = $locked->items->firstWhere('id', $assignment['order_item_id']);
                $resolution = $assignment['resolution'] ?? null;

                return [
                    'order_item_id' => (int) $item->id,
                    'product_id' => $resolution['source_product_id'],
                    'sku' => $resolution['source_sku'],
                    'source_sku' => $resolution['source_sku'],
                    'source_product_id' => $resolution['source_product_id'],
                    'source_product_summary' => $resolution['source_product_summary'],
                    'product_summary' => $resolution['source_product_summary'],
                    'quantity' => (int) $item->quantity,
                    'gift_mapping_id' => $resolution['gift_mapping_id'] ?? null,
                    'resolved_product_id' => $resolution['resolved_product_id'],
                    'resolved_fulfillment_sku' => $resolution['resolved_fulfillment_sku'],
                    'resolved_product_summary' => $resolution['resolved_product_summary'] ?? $resolution['source_product_summary'],
                ];
            })->values()->all();

            return [
                'source_type' => in_array($sourceCode, ['FACTORY', ExternalProcurementWorkflow::SOURCE_CODE], true) ? 'factory' : 'warehouse',
                'source_code' => $sourceCode,
                'procurement_required' => $isExternal,
                'warehouse_id' => (int) $warehouse->id,
                'warehouse_name' => $isExternal ? '外采 → 中国工厂发货' : (string) $warehouse->name,
                'carrier' => $routeAssignment['carrier'],
                'service' => $routeAssignment['service'],
                'carrier_selection_source' => $routeAssignment['carrier_selection_source'],
                'items' => $items,
            ];
        })->values()->all();

        $signature = collect($segments)->map(fn (array $segment): string => $segment['source_code'].'@'.($segment['carrier'] ?? '').'['.collect($segment['items'])->map(fn (array $item): string => $item['order_item_id'].'x'.$item['quantity'].'@'.($item['resolved_fulfillment_sku'] ?? $item['sku'] ?? ''))->implode(',').']')->implode('|');
        $plan = [
            'plan_key' => 'manual:'.substr(hash('sha256', $signature), 0, 16),
            'plan_type' => count($segments) > 1 ? 'split' : ($segments[0]['source_type'] === 'factory' ? 'factory' : 'single'),
            'is_split' => count($segments) > 1,
            'shipment_count' => count($segments),
            'segments' => $segments,
            'cost' => ['status' => 'not_evaluated', 'amount' => null, 'currency' => null, 'source' => null],
            'label' => count($segments) > 1 ? '人工拆分发货' : ($segments[0]['source_type'] === 'factory' ? '人工整单中国工厂发货' : '人工整单海外仓发货'),
            'human_review_required' => true,
            'sku_mapping_warnings' => $skuMappingWarnings,
            'stock_exception_acknowledgement' => $stockWarnings === [] ? null : [
                'acknowledged' => true,
                'actor_id' => $actor?->getAuthIdentifier(),
                'acknowledged_at' => now()->toIso8601String(),
                'warnings' => $stockWarnings,
            ],
            'gift_stock_exception_acknowledgement' => $giftStockExceptions === [] ? null : [
                'acknowledged' => true,
                'actor_id' => $actor?->getAuthIdentifier(),
                'acknowledged_at' => now()->toIso8601String(),
                'items' => $giftStockExceptions,
            ],
            'execution_status' => count($segments) > 1 ? 'pending_multi_leg_execution_gate' : 'pending_single_leg_bridge',
            'destination_zone' => strtoupper((string) $locked->address?->country) === 'US'
                ? $this->usZones->resolve($locked->address?->postal_code, [
                    'province_state' => $locked->address?->province_state,
                    'city' => $locked->address?->city,
                ])
                : null,
        ];

        return [$plan, $resolvedAssignments];
    }

    /** @return array<string,mixed> */
    private function decisionFor(Order $order): array
    {
        $items = $order->items->map(fn ($item): array => [
            'product_id' => $item->source_product_id ?: $item->product_id,
            'quantity' => (int) $item->quantity,
            'sku' => $item->source_sku ?: $item->sku,
        ])->values()->all();
        $productIds = collect($items)->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $context = array_replace($this->recommendations->prepare($productIds), $this->plans->prepare($productIds));
        $preview = $this->plans->preview(
            $order->address?->country,
            $items,
            [
                'province_state' => $order->address?->province_state,
                'city' => $order->address?->city,
                'address_line_1' => $order->address?->address_line_1,
                'address_line_2' => $order->address?->address_line_2,
            ],
            [],
            $context,
        );

        return $this->decisions->present($order, $preview);
    }

    private function assertReallocationRevision(Order $order, ?int $expectedRevision): void
    {
        if ($expectedRevision !== null || $order->fulfillmentChildren()->where('fulfillment_role', Order::SUPERSEDED_FULFILLMENT_ROLE)->exists()
            || DB::table('audit_records')->where('action', 'fulfillment.parent_reallocation_reset')->where('entity_id', (string) $order->id)->exists()) {
            abort_unless($expectedRevision !== null && (int) $order->workflow_revision === $expectedRevision,
                409, '历史分仓已归档，请刷新履约方案后重新提交，勿使用旧分仓页面。');
        }
    }

    private function assertExternalProcurementMayReallocate(Order $order): void
    {
        $ids = [$order->id, ...Order::withTrashed()->where('fulfillment_parent_id', $order->id)
            ->where('fulfillment_role', 'original')->pluck('id')->all()];
        if (ParentFulfillmentReallocationService::requiresFreshIdentity($order)) {
            $ids = array_values(array_filter($ids, fn ($id) => (int) $id !== (int) $order->id));
        }
        abort_if(ProcurementOrder::query()
            ->whereIn('source_order_id', $ids)->where('origin', 'external')
            ->whereNotIn('status', ['pending', 'cancelled'])->exists(),
            409, '已有外采任务开始采购或确认到货，禁止覆盖分仓；请先人工处理采购单');
    }

    private function persistAndMaterialize(Order $order, array $attributes, Authenticatable $actor, ?string $costToken): FulfillmentAllocation
    {
        if (($attributes['decision_source'] ?? null) === 'system_recommendation') {
            $plan = $this->resolveRecommendedPlan($order, $attributes['plan_snapshot'] ?? []);
            $attributes['plan_snapshot'] = $plan;
        }
        $attributes['plan_snapshot']['cost_confirmation'] = $this->costConfirmation->confirm($order, $attributes['plan_snapshot'], $actor, $costToken);
        $configuration = app(AllocationCostReviewSettings::class)->current(true);
        abort_if($order->fulfillmentAllocation?->status === AllocationCostReviewSettings::PENDING, 409, '订单已进入分仓费用审核，请勿重复提交。');
        if ($configuration['enabled']) {
            $fx = app(FxReferenceSettingsService::class)->convertToCny([
                ['currency' => 'USD', 'revenue' => 1],
            ]);
            $usdToCny = ($fx['available'] ?? false) && ! ($fx['stale'] ?? false) ? (float) $fx['amount_cny'] : null;
            $assessment = app(AllocationCostReviewPolicy::class)->assessSubmission($order, $configuration['threshold_usd'], $attributes['plan_snapshot']['cost_confirmation'], $usdToCny);
            // A warning replaces only the cost decision, never the original fulfillment guards.
            if ($assessment['requires_review'] || ! empty($assessment['warnings'])) {
                $this->assertCostReviewRoot($order, $attributes['plan_snapshot']['staff_root_transfer'] ?? null);
            }
            if (! empty($assessment['warnings'])) {
                abort_if(in_array($order->workflow_status, OrderManualHoldStatus::CODES, true)
                    || $order->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)->exists(),
                    409, '请先处理员工主动设置的冻结或异常状态。');
            }
            if ($assessment['requires_review']) {
                if (isset($attributes['plan_snapshot']['staff_root_transfer'])) {
                    $attributes['plan_snapshot']['staff_root_transfer']['prior_allocation'] = $order->fulfillmentAllocation?->only([
                        'status', 'decision_source', 'selected_plan_key', 'recommended_plan_key', 'plan_snapshot',
                        'manual_assignments', 'decision_note', 'submitted_by', 'submitted_at',
                    ]);
                }
                $attributes['plan_snapshot']['cost_review'] = [...$assessment,
                    'configuration_revision' => $configuration['revision'],
                    'fx' => $fx, 'order_fingerprint' => $this->costReviewFingerprint($order),
            'order_business_facts' => $this->costReviewBusinessFacts($order),
                    'fingerprint' => hash('sha256', (string) Str::uuid()),
                    'state' => 'pending', 'submitted_by' => $actor->getAuthIdentifier()];
                if ($order->allocation_frozen) {
                    $order->forceFill(['allocation_frozen' => false])->save();
                }
                $allocation = $this->persist($order, $attributes, $actor, AllocationCostReviewSettings::PENDING);
                app(AuditRecorder::class)->record(AuditActor::user($actor, AuditSource::Web),
                    'order.allocation_cost_confirmed', Order::class, $order->id, null,
                    $allocation->plan_snapshot['cost_confirmation'], 'allocation_cost_confirmation_v1');
                app(AuditRecorder::class)->record(AuditActor::user($actor, AuditSource::Web),
                    'order.allocation_cost_review_submitted', Order::class, $order->id, null,
                    $allocation->plan_snapshot, 'administrator_cost_review_required');

                return $allocation;
            }
        }
        $allocation = $this->persist($order, $attributes, $actor);

        return $this->materializeSubmitted($order, $allocation, $actor);
    }

    private function materializeSubmitted(Order $order, FulfillmentAllocation $allocation, Authenticatable $actor): FulfillmentAllocation
    {
        if (! isset($allocation->plan_snapshot['cost_review'])) {
            app(AuditRecorder::class)->record(
                AuditActor::user($actor, AuditSource::Web),
                'order.allocation_cost_confirmed', Order::class, $order->id, null, $allocation->plan_snapshot['cost_confirmation'], 'allocation_cost_confirmation_v1'
            );
        }
        if ($order->domestic_reject_reason !== null) {
            $order->forceFill([
                'domestic_reject_reason' => null,
                'domestic_rejected_by' => null,
                'domestic_rejected_at' => null,
            ])->save();
        }
        $plan = is_array($allocation->plan_snapshot) ? $allocation->plan_snapshot : [];
        // Clear inside the existing transaction before materialization. Any failure rolls back the flag.
        if ($order->allocation_frozen) {
            $order->forceFill(['allocation_frozen' => false])->save();
        }

        $resultOrders = $this->derivedOrders->materialize(
            $order->fresh(['address', 'items.product', 'shipment.warehouse', 'fulfillmentChildren.shipment.warehouse']),
            $plan,
            $actor,
            $allocation->decision_source === 'manual',
        );
        $plan['derived_orders'] = $resultOrders;
        unset($plan['staff_root_transfer']['prior_allocation']);
        // Create procurement tasks against the actual outbound order, not the
        // Woo source parent. A/B/C child lines therefore remain independent.
        $activeExternalIds = [];
        foreach (($plan['segments'] ?? []) as $index => $segment) {
            if (($segment['procurement_required'] ?? false) !== true) {
                continue;
            }
            $fulfillment = Order::query()->findOrFail((int) ($resultOrders[$index]['order_id'] ?? 0));
            $this->externalProcurement->createForAllocatedOrder($fulfillment, $actor);
            $activeExternalIds[] = (int) $fulfillment->id;
        }
        $familyIds = [$order->id, ...Order::withTrashed()->where('fulfillment_parent_id', $order->id)
            ->where('fulfillment_role', 'original')->pluck('id')->all()];
        // Pending procurement lines superseded by Vita's reallocation must
        // never remain active after their virtual source has been removed.
        ProcurementOrder::query()
            ->where('origin', 'external')->whereIn('source_order_id', $familyIds)
            ->whereNotIn('source_order_id', $activeExternalIds)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled', 'status_updated_at' => now()]);
        $plan['execution_status'] = ($resultOrders[0]['derived'] ?? false) ? 'derived_orders_materialized' : 'single_order_assigned';
        $allocation->forceFill(['plan_snapshot' => $plan])->save();

        // A previously rejected overseas review must not block the next Dede
        // review after Vita has successfully reassigned the order. Its original
        // reason/actor remain in the immutable audit event recorded on reject.
        $review = OverseaWarehouseReview::query()
            ->where('order_id', $order->getKey())
            ->where('status', 'rejected')
            ->first();
        if ($review) {
            $reassigned = $order->fresh('shipment');
            $review->forceFill([
                'status' => 'pending',
                'progress' => 'pending_review',
                'submitted_warehouse_id' => $reassigned?->shipment?->warehouse_id,
                'reviewed_warehouse_id' => null,
                'note' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ])->save();
        }

        return $allocation->fresh();
    }

    /**
     * Recommendation and manual allocation must materialize through the same
     * physical warehouse SKU resolver, before any shipment becomes visible.
     */
    private function resolveRecommendedPlan(Order $order, array $plan): array
    {
        $segments = collect($plan['segments'] ?? [])->map(function (array $segment) use ($order): array {
            $code = (string) ($segment['source_code'] ?? '');
            abort_unless($this->warehouseRouting->destinationAllowed($order->address?->country, $code), 422, '德国仓不支持该收件国家/地区，请选择其他仓库。');
            // Factory candidates deliberately have no warehouse ID during advisory planning.
            // Resolve the actual active warehouse before both fee preview and materialization.
            if ($code === 'FACTORY') {
                $warehouse = Warehouse::query()->where('code', 'FACTORY')->where('is_active', true)->first();
                abort_unless($warehouse, 422, '发货仓 FACTORY 尚未启用');
                $segment['warehouse_id'] = (int) $warehouse->id;
                $segment['warehouse_name'] = $warehouse->name;
                // Domestic carrier is selected at dispatch, not during allocation.
                $segment['carrier'] = null;
                $segment['service'] = null;
                $segment['carrier_selection_source'] = null;
            }
            $items = collect($segment['items'] ?? [])->map(function (array $row) use ($order, $code): array {
                $matches = $order->items->filter(fn ($item): bool => (int) ($item->source_product_id ?: $item->product_id) === (int) ($row['product_id'] ?? 0)
                );
                abort_unless($matches->count() === 1, 422, '推荐分仓商品不能唯一对应订单行，必须手工分仓');
                $item = $matches->first();
                $resolved = $this->physicalSkus->resolve($item, $code, null);

                return [
                    ...$row,
                    'order_item_id' => (int) $item->id,
                    'sku' => $resolved['source_sku'],
                    'source_sku' => $resolved['source_sku'],
                    'source_product_id' => $resolved['source_product_id'],
                    'source_product_summary' => $resolved['source_product_summary'],
                    'resolved_product_id' => $resolved['resolved_product_id'],
                    'resolved_fulfillment_sku' => $resolved['resolved_fulfillment_sku'],
                    'resolved_product_summary' => $resolved['resolved_product_summary'] ?? $resolved['source_product_summary'],
                ];
            })->values()->all();

            return [...$segment, 'items' => $items];
        })->values()->all();

        return [...$plan, 'segments' => $segments];
    }

    private function persist(Order $order, array $attributes, ?Authenticatable $actor, string $status = 'submitted'): FulfillmentAllocation
    {
        return FulfillmentAllocation::query()->updateOrCreate(['order_id' => $order->getKey()], [
            ...$attributes,
            'status' => $status,
            'submitted_by' => $actor?->getAuthIdentifier(),
            'submitted_at' => now(),
        ])->fresh();
    }

    private function assertCostReviewRoot(Order $order, ?array $rootTransfer = null): void
    {
        if ($rootTransfer !== null) {
            $this->assertUnsubmittedRootTransfer($order, $rootTransfer);

            return;
        }
        abort_if($order->fulfillment_parent_id !== null || $order->isOperationallyArchived()
            || $order->originalFulfillmentChildren()->exists()
            || $order->shipment()->where(fn ($s) => $s->whereNotNull('warehouse_id')
                ->orWhereNotNull('shipped_at')->orWhere(fn ($t) => $t->whereNotNull('tracking_number')->where('tracking_number', '!=')))->exists(),
            409, '分仓费用审核仅接收尚未实际分仓的母订单；请先按现有撤销流程处理旧履约。');
    }

    private function costReviewFingerprint(Order $order): string
    {
        $order->load(['address', 'items']);

        return hash('sha256', json_encode([
            (int) $order->workflow_revision, (int) $order->routing_revision,
            $order->address?->getAttributes(), $order->items->sortBy('id')->map(fn ($item) => $item->getAttributes())->values()->all(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Business fields, not update timestamps or unrelated pricing metadata. No address values are stored in the plan. */
    private function costReviewBusinessFacts(Order $order): array
    {
        $order->load(['address','items']);
        $address=[];
        foreach (['recipient_name','phone','email','company','country','province_state','city','address_line_1','address_line_2','postal_code','recipient_customs_id'] as $field) {
            $value=$field==='recipient_customs_id' ? $order->address?->getRawOriginal($field) : $order->address?->{$field};
            $address[$field]=hash_hmac('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(string)config('app.key'));
        }
        $items=$order->items->sortBy('id')->map(fn($item)=>[
            'id'=>(int)$item->id,'product_id'=>(int)$item->product_id,'source_product_id'=>(int)$item->source_product_id,
            'sku'=>(string)$item->sku,'source_sku'=>(string)$item->source_sku,'quantity'=>(int)$item->quantity,
            'resolved_fulfillment_sku'=>(string)$item->resolved_fulfillment_sku,'final_sku'=>(string)$item->final_sku,
        ])->values()->all();
        return ['address'=>$address,'items'=>hash('sha256',json_encode($items,JSON_THROW_ON_ERROR))];
    }

    private function reviewOrderMatches(Order $order,array $review): bool
    {
        if (isset($review['order_business_facts'])) return $review['order_business_facts']==$this->costReviewBusinessFacts($order);
        return is_string($review['order_fingerprint']??null) && hash_equals($review['order_fingerprint'],$this->costReviewFingerprint($order));
    }

    private function simpleManualReview(FulfillmentAllocation $allocation,array $plan): bool
    {
        return $allocation->decision_source==='manual' && !isset($plan['staff_root_transfer']);
    }

    /** Compare only immutable fulfillment identities; no silent SKU, quantity, source or service changes. */
    private function reviewPlanIdentity(array $plan): array
    {
        $rows=[];
        foreach($plan['segments']??[] as $segment) foreach($segment['items']??[] as $item) {
            $rows[]=[
                (int)($item['order_item_id']??0),(int)($item['source_product_id']??$item['product_id']??0),
                (string)($item['source_sku']??$item['sku']??''),(int)($item['quantity']??0),
                (int)($item['resolved_product_id']??0),(string)($item['resolved_fulfillment_sku']??''),
                (int)($item['gift_mapping_id']??0),(string)($segment['source_code']??''),
                (int)($segment['warehouse_id']??0),(string)($segment['carrier']??''),(string)($segment['service']??''),
            ];
        }
        usort($rows,fn($a,$b)=>$a[0]<=>$b[0]);
        return $rows;
    }

    private function manualReviewEvidence(Order $order,FulfillmentAllocation $allocation,array $plan,array $freshPlan,array $quote,Authenticatable $actor): array
    {
        $review=$plan['cost_review']??[];
        abort_unless($this->reviewPlanIdentity($freshPlan)===$this->reviewPlanIdentity($plan),409,'商品、数量、实际 SKU 或选定仓库/服务已变化；请核对原方案，不会自动修改履约。');
        // New snapshots detect a changed item even if a replacement maps to the same resolved SKU.
        $facts=$this->costReviewBusinessFacts($order);
        abort_if(isset($review['order_business_facts']['items']) && $review['order_business_facts']['items']!==$facts['items'],409,'订单商品或数量已变化；须重新核对商品分仓，不会自动修改。');
        $addressChanged=[];
        if(isset($review['order_business_facts'])){
            foreach($facts['address'] as $key=>$hash)if(($review['order_business_facts']['address'][$key]??null)!==$hash)$addressChanged[]=$key;
        } elseif(!$this->reviewOrderMatches($order,$review)) {
            $addressChanged=['legacy_order_fields']; // previous version did not retain field-level facts
        }
        $stock=$freshPlan['stock_exception_acknowledgement']['warnings']??[];
        $gift=$freshPlan['gift_stock_exception_acknowledgement']['items']??[];
        $oldStock=$plan['stock_exception_acknowledgement']['warnings']??[];
        $oldGift=$plan['gift_stock_exception_acknowledgement']['items']??[];
        $stockChanged=$stock!=$oldStock || $gift!=$oldGift;
        $binding=['actor_id'=>(int)$actor->getAuthIdentifier(),'allocation_id'=>(int)$allocation->id,
            'review_fingerprint'=>$review['fingerprint'],'facts'=>$facts,'identity'=>$this->reviewPlanIdentity($freshPlan),
            'stock'=>$stock,'gift'=>$gift,'sku_mapping_warnings'=>$freshPlan['sku_mapping_warnings']??[],
            'quote_token'=>$quote['confirmation_token']??null];
        return ['requires_confirmation'=>$addressChanged!==[]||$stockChanged,
            'changed_fields'=>$addressChanged,'stock_changed'=>$stockChanged,'stock_warnings'=>$stock,'gift_stock_warnings'=>$gift,
            'submitted_stock_warnings'=>$oldStock,'submitted_gift_stock_warnings'=>$oldGift,
            'quote'=>array_diff_key($quote,['confirmation_token'=>true]),'submitted_total_cny'=>$plan['cost_confirmation']['total_cny']??null,
            'segments'=>array_map(fn($segment)=>['warehouse_name'=>$segment['warehouse_name'],'carrier'=>$segment['carrier']??null,'service'=>$segment['service']??null],$freshPlan['segments']??[]),
            'confirmation_token'=>hash_hmac('sha256',json_encode($binding,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(string)config('app.key'))];
    }

    /** Explicit read-only refresh of an unchanged manual assignment, never an approval. */
    public function previewManualReviewEvidence(Order $order,Authenticatable $actor,string $fingerprint): array
    {
        $settings=app(AllocationCostReviewSettings::class);
        $settings->assertAdministrator($actor);
        abort_unless($settings->current()['enabled'],409,'费用审核未开启。');
        $order=Order::query()->with(['address','items.product','fulfillmentAllocation'])->findOrFail($order->id);
        $allocation=$order->fulfillmentAllocation;
        $plan=$allocation?->plan_snapshot??[];
        abort_unless($allocation?->status===AllocationCostReviewSettings::PENDING && hash_equals((string)($plan['cost_review']['fingerprint']??''),$fingerprint),409,'审核方案已变化，请刷新。');
        abort_unless($this->simpleManualReview($allocation,$plan),409,'该方案仍使用原审核流程。');
        $this->assertCostReviewRoot($order);
        $this->paymentGate->assertAllowed($order);
        $this->entryPolicy->assertAllowed($order);
        abort_unless($order->order_status?->value==='pending_shipment',409,'仅待发货订单可审核。');
        $this->assertExternalProcurementMayReallocate($order);
        [$freshPlan]=$this->buildManualPlan($order,$allocation->manual_assignments??[],$actor,static fn(string $stage)=>null);
        abort_unless(($freshPlan['sku_mapping_warnings']??[])==($plan['sku_mapping_warnings']??[]),409,'实际仓库 SKU 对照已变化；请核对商品分仓。');
        $evidence=$this->manualReviewEvidence($order,$allocation,$plan,$freshPlan,$this->costConfirmation->quote($order,$freshPlan,$actor),$actor);
        // These are the current authorized administrator's review values, not a new persisted address copy.
        // Never return decrypted customs identifiers from this preview.
        $visible=['recipient_name','phone','email','company','country','province_state','city','address_line_1','address_line_2','postal_code'];
        $evidence['current_address']=collect($visible)->mapWithKeys(fn($field)=>[$field=>$order->address?->{$field}])->all();
        return $evidence;
    }

    /** Read-only comparison; never present incomplete or unverified candidates as savings. */
    public function costReviewAlternatives(Order $order, Authenticatable $actor, string $fingerprint): array
    {
        app(AllocationCostReviewSettings::class)->assertAdministrator($actor);
        $order = Order::query()->with(['address', 'items.product', 'fulfillmentAllocation'])->findOrFail($order->id);
        $allocation = $order->fulfillmentAllocation;
        abort_unless($allocation?->status === AllocationCostReviewSettings::PENDING, 409, '该审核已处理。');
        $plan = $allocation->plan_snapshot;
        $review = $plan['cost_review'] ?? [];
        abort_unless(is_string($review['fingerprint'] ?? null) && hash_equals($review['fingerprint'], $fingerprint)
            && ($allocation->decision_source === 'child_reallocation' || $this->reviewOrderMatches($order,$review)),
            409, '审核订单已变化，请打开审核核对实时原方案。');
        if ($allocation->decision_source === 'child_reallocation') {
            return app(PendingFulfillmentReallocationService::class)->alternativesStaged($order, $allocation, $actor);
        }
        $this->assertCostReviewRoot($order);
        $this->paymentGate->assertAllowed($order);
        $this->entryPolicy->assertAllowed($order);
        $identity = static fn (array $p): array => collect($p['segments'] ?? [])
            ->flatMap(fn (array $segment) => collect($segment['items'] ?? [])->map(fn (array $item) => [
                (int) ($item['order_item_id'] ?? 0), (int) ($item['resolved_product_id'] ?? 0),
                (int) ($item['quantity'] ?? 0), (string) ($item['resolved_fulfillment_sku'] ?? ''),
            ]))->sortBy(fn (array $item) => $item[0])->values()->all();
        $selectedCost = $this->costConfirmation->quote($order, $plan, $actor);
        $fx = app(FxReferenceSettingsService::class)->convertToCny([['currency' => 'USD', 'revenue' => 1]]);
        $rate = ($fx['available'] ?? false) && ! ($fx['stale'] ?? false) ? (float) $fx['amount_cny'] : null;
        $policy = app(AllocationCostReviewPolicy::class);
        $baseline = $policy->assess(true, (float) $review['threshold_usd'], $selectedCost, $rate)['estimated_total_usd'];
        $rows = [];
        $unverified = 0;
        $candidates = $this->decisionFor($order)['plans'] ?? [];
        // Bound expensive rate evaluations; disclose unexamined candidates.
        foreach (array_slice($candidates, 0, 12) as $candidate) {
            try {
                $resolved = $this->resolveRecommendedPlan($order, $candidate);
                if ($identity($resolved) !== $identity($plan)) {
                    $unverified++;

                    continue;
                }
                $assignments = collect($resolved['segments'] ?? [])->flatMap(fn ($segment) => collect($segment['items'] ?? [])->map(fn ($item) => [
                    'order_item_id' => $item['order_item_id'], 'source_code' => $segment['source_code'],
                ]))->values()->all();
                if (! $assignments || collect($assignments)->contains(fn ($a) => in_array($a['source_code'], ['US-AMZ', 'OUTSOURCE', 'TINGON'], true))
                    || $this->stockGate->warnings($order, $assignments) !== []) {
                    $unverified++;

                    continue;
                }
                $cost = $this->costConfirmation->quote($order, $resolved, $actor);
                $amount = $policy->assess(true, (float) $review['threshold_usd'], $cost, $rate)['estimated_total_usd'];
                if ($amount === null) {
                    $unverified++;

                    continue;
                }
                $rows[] = ['plan_key' => $resolved['plan_key'], 'label' => $resolved['label'],
                    'warehouses' => collect($resolved['segments'])->pluck('warehouse_name')->values()->all(),
                    'estimated_usd' => $amount, 'estimated_savings_usd' => $baseline === null ? null : round($baseline - $amount, 2)];
            } catch (HttpException|ValidationException $exception) {
                $unverified++;
            }
        }

        return ['selected_estimated_usd' => $baseline, 'alternatives' => collect($rows)->sortBy('estimated_usd')->values()->all(),
            'unverified_count' => $unverified, 'unexamined_count' => max(0, count($candidates) - 12),
            'estimate_only' => true, 'message' => '仅展示同 SKU 数量、已核实库存与完整费率的候选方案；不代表实际账单。'];
    }

    /**
     * Rebuild from the submitted product identities; review edits only select a warehouse.
     * Never reuse another warehouse's carrier/service or silently substitute a product.
     */
    private function rebuildReviewWarehousePlan(Order $order, FulfillmentAllocation $allocation, array $changes, Authenticatable $actor): array
    {
        $submitted = $allocation->plan_snapshot;
        abort_if($allocation->decision_source === 'child_reallocation' || isset($submitted['staff_root_transfer']), 422, '已实际分仓的改仓审核仍使用原改仓流程。');
        abort_unless($changes !== [], 422, '请选择要修改的发货仓。');
        $targets = collect($changes)->keyBy('order_item_id');
        abort_unless($targets->count() === count($changes), 422, 'SKU 改仓重复。');
        $oldManual = collect($allocation->manual_assignments ?? [])->keyBy('order_item_id');
        $submittedItems = collect($submitted['segments'] ?? [])->flatMap(fn (array $segment) =>
            collect($segment['items'] ?? [])->map(fn (array $item) => [...$item, 'source_code' => $segment['source_code'], 'carrier' => $segment['carrier'] ?? null, 'service' => $segment['service'] ?? null]))->keyBy('order_item_id');
        abort_unless($targets->keys()->diff($submittedItems->keys())->isEmpty(), 422, '改仓 SKU 不属于提交方案。');
        $assignments = $order->items->map(function ($item) use ($targets, $submittedItems, $oldManual): array {
            $previous = $submittedItems->get($item->id);
            abort_unless(is_array($previous), 409, '原提交 SKU 不完整，请刷新。');
            $old = $oldManual->get($item->id, []);
            $target = $targets->get($item->id);
            $source = $target ? ($this->warehouseRouting->canonicalWarehouseCode($target['source_code']) ?? '') : $previous['source_code'];
            if ($target) {
                abort_unless(in_array($source, ['FACTORY','US-NY','US-LA','US-SM','US-AMZ','DE','CA','TINGON'], true), 422, '请选择有效的实际发货仓。');
            }
            $changed = $source !== $previous['source_code'];
            $gift = $previous['gift_mapping_id'] ?? $old['gift_mapping_id'] ?? null;
            $resolvedProduct = (int) ($previous['resolved_product_id'] ?? $previous['product_id'] ?? 0);
            $replacement = $old['replacement_product_id'] ?? ($gift === null && $resolvedProduct !== (int) $item->product_id ? $resolvedProduct : null);
            return ['order_item_id'=>(int)$item->id, 'source_code'=>$source, 'gift_mapping_id'=>$gift,
                'replacement_product_id'=>$replacement, 'carrier'=>$changed ? null : $previous['carrier'],
                'service'=>$changed ? null : $previous['service']];
        })->all();
        // If multiple items converge on one warehouse, reuse its existing submitted carrier if present.
        $existingRoutes = $submittedItems->values()->groupBy('source_code')->map(fn ($rows) => $rows->first());
        foreach ($assignments as &$row) {
            if ($targets->has($row['order_item_id']) && $existingRoutes->has($row['source_code'])) {
                $route = $existingRoutes->get($row['source_code']);
                $row['carrier'] = $route['carrier']; $row['service'] = $route['service'];
            }
        }
        unset($row);
        [$plan, $resolved] = $this->buildManualPlan($order, $assignments, $actor, static fn (string $stage) => null);
        foreach ($resolved as $row) {
            $previous = $submittedItems->get($row['order_item_id']);
            abort_unless((int)($row['resolution']['resolved_product_id'] ?? 0) === (int)($previous['resolved_product_id'] ?? $previous['product_id'] ?? 0), 409, '当前仓库不能保持原实际商品身份，请选择其他仓库。');
        }
        $manual = $resolved->map(fn (array $row): array => [
            'order_item_id'=>$row['order_item_id'], 'source_code'=>$row['source_code'],
            'gift_mapping_id'=>$row['gift_mapping_id'], 'replacement_product_id'=>$row['replacement_product_id'],
            'carrier'=>$row['carrier'], 'service'=>$row['service'], 'carrier_selection_source'=>$row['carrier_selection_source'],
            'resolved_fulfillment_sku'=>$row['resolution']['resolved_fulfillment_sku'] ?? null,
            'resolved_product_id'=>$row['resolution']['resolved_product_id'] ?? null,
        ])->all();
        return [$plan, $manual];
    }

    public function previewCostReviewWarehouse(Order $order, Authenticatable $actor, string $fingerprint, array $changes): array
    {
        $settings = app(AllocationCostReviewSettings::class);
        $settings->assertAdministrator($actor);
        abort_unless($settings->current()['enabled'], 409, '费用审核未开启。');
        $order->load(['address', 'items.product', 'fulfillmentAllocation']);
        $allocation = $order->fulfillmentAllocation;
        abort_unless($allocation?->status === AllocationCostReviewSettings::PENDING && hash_equals((string)($allocation->plan_snapshot['cost_review']['fingerprint'] ?? ''), $fingerprint), 409, '审核方案已变化，请刷新。');
        $this->assertCostReviewRoot($order, $allocation->plan_snapshot['staff_root_transfer'] ?? null);
        abort_unless($this->reviewOrderMatches($order,$allocation->plan_snapshot['cost_review'] ?? []), 409, '订单已变化，请刷新。');
        [$plan] = $this->rebuildReviewWarehousePlan($order, $allocation, $changes, $actor);
        $quote = $this->costConfirmation->quote($order, $plan, $actor);
        unset($quote['confirmation_token']);
        return ['quote'=>$quote, 'segments'=>$plan['segments'], 'stock_warnings'=>$plan['stock_exception_acknowledgement']['warnings'] ?? []];
    }

    public function decideCostReview(Order $order, Authenticatable $actor, string $decision, string $note, string $expectedFingerprint, ?float $actualUsd, array $warehouseChanges = [], ?string $refreshToken = null): FulfillmentAllocation
    {
        $settings = app(AllocationCostReviewSettings::class);
        $settings->assertAdministrator($actor);
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422, '审核操作无效。');
        abort_if($decision === 'reject' && trim($note) === '', 422, '请填写驳回原因。');
        abort_if($decision !== 'approve' && $warehouseChanges !== [], 422, '只有审核通过可修改发货仓。');
        abort_if($actualUsd !== null && (! is_finite($actualUsd) || $actualUsd < 0 || $actualUsd > 999999), 422, '实际费用无效。');

        return DB::transaction(function () use ($order, $actor, $decision, $note, $expectedFingerprint, $actualUsd, $settings, $warehouseChanges, $refreshToken): FulfillmentAllocation {
            $locked = Order::query()->with(['address', 'items.product', 'fulfillmentAllocation'])->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $configuration = $settings->current(true);
            $allocation = $locked->fulfillmentAllocation()->lockForUpdate()->first();
            abort_unless($allocation?->status === AllocationCostReviewSettings::PENDING, 409, '该审核已处理，请刷新。');
            $plan = $allocation->plan_snapshot;
            $review = $plan['cost_review'] ?? [];
            abort_unless(is_string($review['fingerprint'] ?? null) && hash_equals($review['fingerprint'], $expectedFingerprint), 409, '审核方案已变化，请刷新。');
            if ($allocation->decision_source === 'child_reallocation') {
                abort_if($warehouseChanges !== [], 422, '子单改仓使用原履约流程。');
                return app(PendingFulfillmentReallocationService::class)->decideStaged($locked, $allocation, $actor, $decision, $note, $actualUsd);
            }
            $before = $review;
            if ($decision === 'approve') {
                abort_unless($configuration['enabled'], 409, '费用审核未开启。');
                $this->assertCostReviewRoot($locked, $plan['staff_root_transfer'] ?? null);
                $this->paymentGate->assertAllowed($locked);
                $this->entryPolicy->assertAllowed($locked);
                abort_unless($locked->order_status?->value === 'pending_shipment',409,'订单已非待发货状态，请核对。');
                $simpleManual=$this->simpleManualReview($allocation,$plan);
                if (!$simpleManual || $warehouseChanges!==[]) {
                    abort_unless($this->reviewOrderMatches($locked,$review),409,'订单已变化，请先核对原方案。');
                }
                $this->assertExternalProcurementMayReallocate($locked);
                if ($warehouseChanges !== []) {
                    [$freshPlan, $manual] = $this->rebuildReviewWarehousePlan($locked, $allocation, $warehouseChanges, $actor);
                    $freshCost = $this->costConfirmation->quote($locked, $freshPlan, $actor);
                    $review['approval_price_evidence'] = AllocationPlanCostConfirmation::reviewPriceEvidence($plan['cost_confirmation'] ?? [], $freshCost);
                    $review['warehouse_edit'] = ['submitted_source'=>$allocation->decision_source, 'submitted_plan_key'=>$allocation->selected_plan_key, 'submitted_segments'=>$plan['segments'], 'submitted_cost'=>$plan['cost_confirmation'] ?? [],
                        'approved_segments'=>$freshPlan['segments'], 'changes'=>$warehouseChanges];
                    unset($freshCost['confirmation_token']);
                    $freshPlan['cost_confirmation'] = [...$freshCost, 'confirmation_status'=>'reviewer_approved_warehouse_edit',
                        'confirmed_by'=>$actor->getAuthIdentifier(), 'confirmed_at'=>now('Asia/Shanghai')->toIso8601String()];
                    $plan = $freshPlan;
                    $allocation->forceFill(['decision_source'=>'manual', 'selected_plan_key'=>$plan['plan_key'], 'manual_assignments'=>$manual]);
                    app(AuditRecorder::class)->record(AuditActor::user($actor, AuditSource::Web), 'order.allocation_cost_review_warehouse_edited',
                        Order::class, $locked->id, $review['warehouse_edit']['submitted_segments'], $plan['segments'], 'administrator_warehouse_edit');
                } else {
                    if (in_array($allocation->decision_source, ['manual', 'automatic'], true)) {
                        [$freshPlan] = $this->buildManualPlan($locked, $allocation->manual_assignments ?? [], $actor, static fn (string $stage) => null, strictPhysical: $allocation->decision_source === 'automatic');
                    } else {
                        $presented = $this->decisionFor($locked);
                        abort_unless(($presented['can_use_recommendation'] ?? false) && $presented['recommended_plan_key'] === $allocation->selected_plan_key, 409, '推荐方案已变化，请驳回并重新分仓。');
                        $freshPlan = $this->resolveRecommendedPlan($locked, $presented['recommended_plan']);
                    }
                    $freshCost = $this->costConfirmation->quote($locked, $freshPlan, $actor);
                    $oldCost = $plan['cost_confirmation'] ?? [];
                    $review['approval_price_evidence'] = AllocationPlanCostConfirmation::reviewPriceEvidence($oldCost, $freshCost);
                    if ($simpleManual) {
                        $evidence=$this->manualReviewEvidence($locked,$allocation,$plan,$freshPlan,$freshCost,$actor);
                        abort_unless(($freshPlan['sku_mapping_warnings']??[])==($plan['sku_mapping_warnings']??[]),409,'实际仓库 SKU 对照已变化；请核对商品分仓。');
                        if ($evidence['requires_confirmation'] || $refreshToken!==null) {
                            abort_unless($refreshToken && hash_equals($evidence['confirmation_token'],$refreshToken),409,'订单地址或库存证据已变化；打开审核，核对实时资料后确认原仓即可，无需驳回。');
                            unset($evidence['confirmation_token']);
                            $review['manual_refresh_evidence']=$evidence;
                            // Retain original submission evidence and store the confirmed current advisory facts.
                            foreach (['stock_exception_acknowledgement','gift_stock_exception_acknowledgement'] as $field) {
                                $plan[$field]=$freshPlan[$field]??null;
                            }
                        }
                    } else {
                        abort_unless(($freshPlan['segments'] ?? []) == ($plan['segments'] ?? []) && ($freshPlan['sku_mapping_warnings'] ?? []) == ($plan['sku_mapping_warnings'] ?? []), 409, '履约 SKU、仓库或物流服务已变化，请核对原方案。');
                        foreach (['stock_exception_acknowledgement' => 'warnings', 'gift_stock_exception_acknowledgement' => 'items'] as $field => $detail) {
                            abort_unless(($freshPlan[$field][$detail] ?? null) == ($plan[$field][$detail] ?? null), 409, '库存证据已变化，请核对原方案。');
                        }
                    }
                }
            }
            $review = [...$review, 'state' => $decision === 'approve' ? 'approved' : 'rejected',
                'reviewed_by' => $actor->getAuthIdentifier(), 'reviewed_at' => now('Asia/Shanghai')->toIso8601String(),
                'note' => trim($note), 'reported_actual_usd' => $actualUsd];
            $plan['cost_review'] = $review;
            $allocation->forceFill(['status' => $decision === 'approve' ? 'submitted' : AllocationCostReviewSettings::REJECTED,
                'plan_snapshot' => $plan])->save();
            app(AuditRecorder::class)->record(AuditActor::user($actor, AuditSource::Web),
                'order.allocation_cost_review_'.$review['state'], Order::class, $locked->id, $before, $review, 'administrator_cost_review_decision');
            if ($decision === 'reject') {
                $prior = $plan['staff_root_transfer']['prior_allocation'] ?? null;
                if (is_array($prior) && ($prior['status'] ?? null) === 'submitted') {
                    // Rejection applies to the requested new warehouse, not the
                    // previous valid allocation. Keep its actual plan authoritative.
                    $allocation->forceFill($prior)->save();
                }

                return $allocation->fresh();
            }

            return $this->materializeSubmitted($locked, $allocation, $actor);
        });
    }

    private function nullableNote(?string $note): ?string
    {
        $value = trim((string) $note);

        return $value === '' ? null : $value;
    }
}
