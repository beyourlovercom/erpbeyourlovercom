<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Application\LogisticsExecutionAccess;
use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class SpeedaReadbackApply
{
    /** An operator must independently verify this order in their Speeda account. */
    public function apply(int $id, string $token, string $verifiedTracking, Authenticatable $actor): array
    {
        abort_unless(app(LogisticsExecutionAccess::class)->allows($actor), 403);
        abort_unless(config('speeda_outbound.readback_apply_enabled'), 409, '速达回填尚未启用');
        $preview = app(SpeedaReadbackPreview::class);
        $row = $preview->preview([$id])['rows'][0] ?? [];
        abort_unless(($row['status'] ?? '') === 'matched' && isset($row['review_token'])
            && hash_equals($row['review_token'], $token)
            && ($row['tracking_number'] ?? '') === $verifiedTracking, 409, '原单或速达单号发生变化，请重新查询并核对');

        return Cache::lock('speeda-readback-tracking:'.hash('sha256', strtoupper($verifiedTracking)), 30)->block(3,
            fn () => DB::transaction(function () use ($id, $token, $verifiedTracking, $actor, $preview, $row): array {
                $order = app(OrderProgressQuery::class)->domesticReady(Order::query()->eligibleForOperations())
                    ->whereKey($id)->lockForUpdate()->firstOrFail();
                $shipment = $order->shipment()->lockForUpdate()->firstOrFail();
                $shipment->load('warehouse');
                $order->setRelation('shipment', $shipment);
                abort_unless($shipment->carrier === '4PX' && $shipment->warehouse?->is_active
                    && app(DomesticDispatchEligibility::class)->blockers($order) === []
                    && app(DomesticCarrierDefaults::class)->ready($order)
                    && ! $order->activeFulfillmentChildren()->exists()
                    && ! $order->externalReferences()->where('provider', 'historical_logistics')->exists(), 409, '订单已不属于可回填的4PX待发货范围');
                $ref = app(WarehouseOrderReference::class)->warehouse($order);
                abort_unless($ref === $row['reference'] && $order->erp_order_id === $ref
                    && Order::withTrashed()->where('erp_order_id', $ref)->count() === 1
                    && hash_equals($token, $preview->reviewToken($order, $ref, $row)), 409, '原单身份或履约信息已变化');
                abort_if(DB::table('warehouse_dispatch_states')->where('shipment_id', $shipment->id)->exists(),
                    409, '本单有独立仓库提交记录，请使用原核对流程');
                abort_if(filled($shipment->tracking_number) && $shipment->tracking_number !== $verifiedTracking,
                    409, '已有不同物流单号，不自动覆盖');
                abort_if(DB::table('shipments')->where('id', '!=', $shipment->id)->where('tracking_number', $verifiedTracking)->exists(),
                    409, '单号已关联其他订单');
                if ($shipment->tracking_number === $verifiedTracking) {
                    return ['status' => 'noop', 'tracking_number' => $verifiedTracking];
                }
                $route = $shipment->only(['warehouse_id', 'carrier', 'service', 'carrier_service_id']);
                $saved = app(ShipmentService::class)->saveDraft($order, ['tracking_number' => $verifiedTracking], $actor);
                abort_unless($saved->shipment->only(array_keys($route)) === $route
                    && $saved->shipment->shipment_status === 'pending'
                    && $saved->shipment->shipped_at === null
                    && $saved->shipment->tracking_number === $verifiedTracking, 409, '回填结果不符合待发货契约');
                app(AuditRecorder::class)->record(
                    AuditActor::user($actor, AuditSource::Web), 'speeda.manual_readback.applied',
                    get_class($shipment), $shipment->id,
                    before: ['tracking_number' => $shipment->tracking_number],
                    after: ['tracking_number' => $verifiedTracking, 'provider_order_id' => $row['provider_order_id'], 'reference' => $ref],
                    reason: 'operator_verified_speeda_account_order'
                );

                return ['status' => 'saved', 'tracking_number' => $verifiedTracking];
            }));
    }
}
