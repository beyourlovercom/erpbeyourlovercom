<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Inventory\Application\InventoryReservationService;
use App\Modules\Orders\Infrastructure\Models\Order;
use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

final class AutomaticAllocationService
{
    public function __construct(
        private readonly AutomaticAllocationEligibilityService $eligibility,
        private readonly InventoryReservationService $reservations,
        private readonly ShipmentService $shipments,
    ) {}

    /** @return array<string,mixed> */
    public function preview(Order $order): array
    {
        return [...$this->eligibility->evaluate($order), 'mode' => 'preview', 'mutated' => false];
    }

    /** @return array<string,mixed> */
    public function allocate(Order $order, ?Authenticatable $actor = null): array
    {
        if (! (bool) config('inventory_auto_allocation.enabled', false)
            || (bool) config('inventory_auto_allocation.dry_run', true)) {
            throw new DomainException('Automatic allocation apply is disabled by runtime configuration.');
        }
        return DB::transaction(function () use ($order, $actor): array {
            $lockedOrder = Order::query()
                ->with(['address', 'items', 'shipment.warehouse', 'externalReferences'])
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($lockedOrder->isOperationallyArchived(), 409, '运营归档订单不可自动分配。');

            $configuration = app(AllocationCostReviewSettings::class)->current(true);
            if ($lockedOrder->fulfillmentAllocation?->status === AllocationCostReviewSettings::PENDING) {
                return ['state'=>'COST_REVIEW_PENDING','status'=>'cost_review_pending',
                    'reason_code'=>'administrator_cost_review_required','reason_label'=>'分仓方案已提交，等待管理员费用审核。',
                    'mode'=>'apply','mutated'=>false,'idempotent'=>true,'can_apply'=>false];
            }
            $eligibility = $this->eligibility->evaluate($lockedOrder);
            if (($eligibility['state'] ?? null) === 'ALREADY_RESERVED'
                && ($eligibility['status'] ?? null) === 'allocated') {
                return [...$eligibility, 'mode' => 'apply', 'mutated' => false, 'idempotent' => true];
            }

            if (($eligibility['state'] ?? null) !== 'READY_AUTO_ALLOCATE') {
                return [...$eligibility, 'mode' => 'apply', 'mutated' => false, 'idempotent' => true];
            }

            $warehouseId = (int) ($eligibility['warehouse']['id'] ?? 0);
            if ($warehouseId <= 0) {
                throw new DomainException('Automatic allocation recommendation has no warehouse.');
            }

            $cost = null;
            if ($configuration['enabled']) {
                try {
                    $cost = app(FulfillmentAllocationSubmissionService::class)->assessAutomatic(
                        $lockedOrder, (string) $eligibility['warehouse']['code'], $actor, $configuration);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                    return [...$eligibility,'state'=>'MANUAL_REVIEW_REQUIRED','status'=>'manual_review',
                        'reason_code'=>'automatic_plan_unverified','reason_label'=>$exception->getMessage(),
                        'mode'=>'apply','mutated'=>false,'can_apply'=>false];
                }
                if ($cost['pending']) {
                    return [...$eligibility,'state'=>'COST_REVIEW_PENDING','status'=>'cost_review_pending',
                        'reason_code'=>'administrator_cost_review_required','reason_label'=>'分仓方案已提交，等待管理员费用审核。',
                        'mode'=>'apply','mutated'=>true,'can_apply'=>false,'allocation_id'=>$cost['allocation_id']];
                }
            }

            $reservationKey = 'automatic-order-'.$lockedOrder->id;
            $providerManaged = \App\Modules\Inventory\Application\ExternalWarehouseInventoryPolicy::warehouse($warehouseId);
            $reservation = $providerManaged ? null : ($actor
                ? $this->reservations->reserve((int) $lockedOrder->id, $warehouseId, $reservationKey, null, $actor)
                : $this->reservations->reserveAsSystem((int) $lockedOrder->id, $warehouseId, $reservationKey));
            $freshOrder = $this->shipments->saveDraft($lockedOrder, [
                'warehouse_id' => $warehouseId,
                'warehouse_selection_source' => 'automatic',
            ], $actor, canonicalAllocation: $cost !== null);

            $shipment = $freshOrder->shipment;
            if (! $shipment
                || (int) $shipment->warehouse_id !== $warehouseId
                || $shipment->warehouse_selection_source !== 'automatic') {
                throw new DomainException('Automatic allocation failed to persist matching Shipment Draft provenance.');
            }

            if ($cost !== null) {
                $segment = $cost['plan']['segments'][0];
                abort_unless(strcasecmp((string) $shipment->carrier,(string) ($segment['carrier'] ?? '')) === 0
                    && strcasecmp((string) $shipment->service,(string) ($segment['service'] ?? '')) === 0,
                    409, '自动分仓实际物流服务与费用快照不同，已取消本次分仓。');
            }
            return [
                'state' => 'ALREADY_RESERVED',
                'status' => 'allocated',
                'reason_code' => 'automatic_allocated',
                'reason_label' => $providerManaged ? '已自动分配仓库，库存由仓库管理。' : '已自动分配仓库并预留库存。',
                'country_code' => $eligibility['country_code'] ?? null,
                'warehouse' => $eligibility['warehouse'],
                'can_apply' => false,
                'mode' => 'apply',
                'mutated' => ! (bool) ($reservation['idempotent'] ?? false),
                'idempotent' => (bool) ($reservation['idempotent'] ?? false),
                'reservation_id' => $reservation['id'] ?? null,
                'shipment_id' => $shipment->id,
            ];
        });
    }
}
