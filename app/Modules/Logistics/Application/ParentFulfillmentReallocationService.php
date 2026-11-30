<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Audit\Infrastructure\Models\AuditRecord;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Infrastructure\Models\InventoryReservation;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Logistics\Infrastructure\Models\ShipmentAttempt;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderAuxiliaryStatusService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderWorkflowStatusHistory;
use App\Modules\Procurement\Infrastructure\Models\ProcurementOrder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/** Explicit operator withdrawal; prior fulfillment evidence is retained, not a reset veto. */
final class ParentFulfillmentReallocationService
{
    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly InventoryReservationRepository $reservations,
        private readonly LogisticsStatusSummary $queues,
        private readonly OrderAuxiliaryStatusService $auxiliary,
    ) {}

    public static function token(Order $order, ?FulfillmentAllocation $allocation): string
    {
        return hash('sha256', json_encode([
            (int) $order->id, (int) $order->workflow_revision, (int) $order->routing_revision,
            $allocation?->id, $allocation?->status, $allocation?->plan_snapshot,
            $allocation?->manual_assignments, $allocation?->submitted_at?->toISOString(),
        ], JSON_THROW_ON_ERROR));
    }

    /** UI eligibility only; reset always rechecks the entire family under locks. */
    public static function hasAllocation(Order $order, ?FulfillmentAllocation $allocation, bool $hasOriginalChildren): bool
    {
        return $order->fulfillment_parent_id === null && ! $order->isOperationallyArchived()
            && $order->archived_at === null && ! $order->trashed()
            && ($hasOriginalChildren || $allocation?->status === 'submitted' || $order->shipment?->warehouse_id !== null);
    }

    /** A retired root identity may still be referenced by external ledgers. */
    public static function requiresFreshIdentity(Order $order): bool
    {
        return AuditRecord::query()
            ->where('action', 'fulfillment.parent_reallocation_reset')
            ->where('entity_id', (string) $order->id)
            ->where('after->root_requires_new_fulfillment_identity', true)->exists();
    }

    /** @return array{archived_count:int,workflow_revision:int} */
    public function reset(Order $order, string $token, Authenticatable $actor, bool $cancelledRetry = false): array
    {
        return DB::transaction(function () use ($order, $token, $actor, $cancelledRetry): array {
            $root = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            KolOrderAccessScope::authorize($actor, $root);
            abort_if($root->fulfillment_parent_id !== null || $root->isOperationallyArchived()
                || $root->archived_at !== null, 409, '只能重新分仓未归档母订单。');
            $allocation = $root->fulfillmentAllocation()->lockForUpdate()->first();
            abort_unless(hash_equals(self::token($root, $allocation), $token), 409, '分仓方案已变化，请刷新后重新确认。');
            $children = $root->activeFulfillmentChildren()->orderBy('id')->lockForUpdate()->get();
            abort_unless(self::hasAllocation($root, $allocation, $children->isNotEmpty()), 409, '没有需要撤销的当前分仓。');
            $family = collect([$root])->concat($children);
            $ids = $family->pluck('id')->all();
            $shipments = Shipment::query()->whereIn('order_id', $ids)->orderBy('order_id')->lockForUpdate()->get()->keyBy('order_id');
            $parentShipment = $shipments->get($root->id);
            if ($cancelledRetry) {
                abort_unless($children->isEmpty() && $parentShipment?->shipment_status === 'pending'
                    && blank($parentShipment->tracking_number) && $parentShipment->shipped_at === null
                    && strtoupper((string) $parentShipment->warehouse?->code) === 'US-LA'
                    && ! $root->shipmentAttempts()->where(fn ($q) => $q->whereNotNull('shipped_at')
                        ->orWhereNotNull('tracking_number')->orWhereIn('shipment_status', ['shipped', 'completed']))->exists(),
                    409, '订单分仓或出库证据已变化，请刷新后核对。');
            }
            $evidence = [];
            $rootHasHistory = self::requiresFreshIdentity($root) || $root->shipmentAttempts()->exists()
                || ($parentShipment && ($parentShipment->shipment_status !== 'pending'
                    || filled($parentShipment->tracking_number) || $parentShipment->shipped_at !== null))
                || $root->order_status?->value !== 'pending_shipment';
            // Preserve all durable claims. A queued item can be retired locally,
            // but an in-flight or acknowledged external write is not a cancellation.
            foreach (['shipout_dispatch_attempts', 'xlwms_dispatch_attempts', 'warehouse_dispatch_states',
                'shipout_production_batch_items', 'xlwms_de_dispatch_batch_items', 'xlwms_ny_dispatch_batch_items', 'wlwy_ca_batch_items', 'xlwms_web_draft_attempts'] as $table) {
                $rows = DB::table($table)->whereIn('order_id', $ids)->lockForUpdate()->get();
                if ($rows->isNotEmpty()) {
                    $evidence[$table] = $rows->map(fn ($row) => ['id' => $row->id, 'order_id' => $row->order_id, 'status' => $row->status ?? null])->all();
                    $rootHasHistory = $rootHasHistory || $rows->contains(fn ($row) => (int) $row->order_id === (int) $root->id);
                }
                if (in_array($table, ['shipout_production_batch_items', 'xlwms_de_dispatch_batch_items', 'xlwms_ny_dispatch_batch_items', 'wlwy_ca_batch_items'], true)) {
                    DB::table($table)->whereIn('order_id', $ids)->where('status', 'queued')
                        ->update(['status' => 'skipped', 'result_code' => 'ALLOCATION_WITHDRAWN', 'updated_at' => now()]);
                }
            }
            $reshipments = DB::table('xlwms_reshipments')->whereIn('original_order_id', $ids)->lockForUpdate()->get();
            $evidence['xlwms_reshipments'] = $reshipments->map(fn ($row) => ['id' => $row->id, 'original_order_id' => $row->original_order_id])->all();
            $rootHasHistory = $rootHasHistory || $reshipments->contains(fn ($row) => (int) $row->original_order_id === (int) $root->id);
            $procurement = ProcurementOrder::query()
                ->whereIn('source_order_id', $ids)->where('origin', 'external')->lockForUpdate()->get();
            $evidence['procurement'] = $procurement->map(fn ($row) => $row->only(['id', 'source_order_id', 'status']))->all();
            $rootHasHistory = $rootHasHistory || $procurement->contains(fn ($row) => (int) $row->source_order_id === (int) $root->id && $row->status !== 'cancelled');
            ProcurementOrder::query()
                ->whereIn('id', $procurement->where('status', 'pending')->pluck('id'))
                ->update(['status' => 'cancelled', 'status_updated_at' => now()]);
            $reservations = DB::table('inventory_reservations')->whereIn('order_id', $ids)->orderBy('id')->lockForUpdate()->get();
            $rootHasHistory = $rootHasHistory || $reservations->contains(fn ($row) => (int) $row->order_id === (int) $root->id && $row->status === 'committed');
            $evidence['reservations'] = $reservations->map(fn ($row) => ['id' => $row->id, 'order_id' => $row->order_id, 'status' => $row->status])->all();
            // Release only reserved inventory; never reverse actual stock deductions.
            // Release reservations via canonical
            // repository and archive only the old children, never delete them.
            foreach ($reservations->where('status', 'reserved') as $reservation) {
                $released = $this->reservations->release((int) $reservation->id, (int) $actor->getAuthIdentifier(), 'parent_fulfillment_reallocation');
                $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'inventory.reservation.released',
                    InventoryReservation::class, $reservation->id,
                    ['status' => 'reserved'], $released, 'parent_fulfillment_reallocation');
            }
            $before = [
                'order_status' => $root->order_status?->value,
                'prior_evidence' => $evidence,
                'root_requires_new_fulfillment_identity' => $rootHasHistory,
                'workflow_status' => $root->workflow_status,
                'routing_warehouse_code' => $root->routing_warehouse_code,
                'allocation' => $allocation?->toArray(),
                'parent_shipment' => $parentShipment?->toArray(),
                'children' => $children->map(fn (Order $child) => $child->only([
                    'id', 'erp_order_id', 'fulfillment_suffix', 'fulfillment_role',
                    'operational_archived_at', 'operational_archived_by',
                ]))->all(),
            ];
            foreach ($children as $child) {
                $oldRole = $child->fulfillment_role;
                $child->forceFill([
                    'fulfillment_role' => Order::SUPERSEDED_FULFILLMENT_ROLE,
                    'operational_archived_at' => now(),
                    'operational_archived_by' => $actor->getAuthIdentifier(),
                ])->save();
                $this->audit->record(
                    AuditActor::user($actor, AuditSource::Web), 'fulfillment.child_superseded',
                    Order::class, $child->id, ['fulfillment_role' => $oldRole],
                    ['fulfillment_role' => Order::SUPERSEDED_FULFILLMENT_ROLE, 'parent_id' => $root->id],
                    'parent_fulfillment_reallocation',
                );
            }
            if ($parentShipment) {
                if ($rootHasHistory) {
                    ShipmentAttempt::query()->create([
                        ...$parentShipment->only(['warehouse_id', 'warehouse_selection_source', 'carrier', 'service', 'carrier_selection_source', 'tracking_number', 'shipped_at', 'logistics_note', 'handled_by', 'shipment_status']),
                        'order_id' => $root->id, 'shipment_id' => $parentShipment->id,
                        'attempt_number' => ((int) $root->shipmentAttempts()->max('attempt_number')) + 1,
                        'snapshotted_by' => $actor->getAuthIdentifier(), 'snapshotted_at' => now(),
                    ]);
                }
                $parentShipment->forceFill([
                    'warehouse_id' => null, 'warehouse_selection_source' => null,
                    'carrier' => null, 'service' => null, 'carrier_service_id' => null,
                    'carrier_selection_source' => null, 'handled_by' => null, 'shipment_status' => 'pending',
                    'tracking_number' => null, 'shipped_at' => null, 'logistics_note' => null,
                ])->save();
            }
            foreach ($root->items()->lockForUpdate()->get() as $item) {
                $item->forceFill([
                    'sku' => $item->source_sku ?: $item->sku,
                    'product_id' => $item->fulfillmentSourceProductId(),
                    'product_summary' => $item->source_product_summary ?? $item->product_summary,
                    'resolved_fulfillment_sku' => null,
                    'final_sku' => null,
                ])->save();
            }
            if ($allocation) {
                $allocation->forceFill([
                    'status' => 'rejected', 'plan_snapshot' => null,
                    'manual_assignments' => null, 'recommended_plan_key' => null,
                    'selected_plan_key' => null, 'decision_note' => null,
                    'submitted_at' => null, 'submitted_by' => null,
                ])->save();
            }
            $root->operationalMarkers()->whereIn('marker', ['domestic_reviewed', 'domestic_stockout', 'stockout'])->delete();
            $root->overseaWarehouseReview?->forceFill([
                'status' => 'pending', 'progress' => 'pending_review',
                'submitted_warehouse_id' => null, 'reviewed_warehouse_id' => null,
                'reviewed_by' => null, 'reviewed_at' => null, 'note' => null,
            ])->save();
            $this->auxiliary->preserveLegacy($root);
            $revision = (int) $root->workflow_revision + 1;
            $routeRevision = (int) $root->routing_revision + 1;
            $root->forceFill([
                'order_status' => 'pending_shipment',
                'workflow_status' => 'pending_allocation', 'workflow_revision' => $revision, 'allocation_frozen' => false,
                'routing_warehouse_code' => 'UNASSIGNED', 'routing_revision' => $routeRevision,
                'domestic_reject_reason' => null, 'domestic_rejected_by' => null, 'domestic_rejected_at' => null,
            ])->save();
            OrderWorkflowStatusHistory::query()->create([
                'order_id' => $root->id, 'actor_id' => $actor->getAuthIdentifier(),
                'from_status' => $before['workflow_status'], 'to_status' => 'pending_allocation', 'revision' => $revision,
            ]);
            DB::table('order_warehouse_route_histories')->insert([
                'order_id' => $root->id, 'actor_id' => $actor->getAuthIdentifier(),
                'from_code' => $before['routing_warehouse_code'], 'to_code' => 'UNASSIGNED',
                'revision' => $routeRevision, 'created_at' => now(),
            ]);
            $this->audit->record(
                AuditActor::user($actor, AuditSource::Web), 'fulfillment.parent_reallocation_reset',
                Order::class, $root->id, $before,
                ['archived_child_ids' => $children->pluck('id')->all(), 'workflow_status' => 'pending_allocation',
                    'workflow_revision' => $revision, 'root_requires_new_fulfillment_identity' => $rootHasHistory], 'parent_fulfillment_reallocation',
            );
            abort_unless($this->queues->pendingAllocationQuery()->whereKey($root->id)->exists(), 409,
                '母订单无法返回待分仓，已回滚全部操作。');

            return ['archived_count' => $children->count(), 'workflow_revision' => $revision];
        });
    }
}
