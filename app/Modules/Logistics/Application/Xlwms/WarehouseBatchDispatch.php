<?php

namespace App\Modules\Logistics\Application\Xlwms;

use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Logistics\Application\WarehouseDispatchRecorder;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsDispatchAttempt;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsOrderGateway;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

final class WarehouseBatchDispatch
{
    private const MAX_PER_CLICK = 25;
    private const WAREHOUSE_CODE = 'US-SM';

    public function __construct(
        private readonly SingleOrderPreview $preview,
        private readonly XlwmsOrderGateway $oms,
        private readonly ShipmentService $shipments,
        private readonly WarehouseDispatchRecorder $dispatchRecorder,
    ) {}

    /** @return array{count:int,results:list<array{order_id:int,code:string,reason?:string}>} */
    public function run(int $actorId): array
    {
        // OFF is a true no-op: never create an attempt that hides the per-order send action.
        // A batch must also have exactly ONE explicitly allowlisted order during Canary.
        if (! (bool)config('xlwms.live_dispatch_enabled', false)
            || ! (bool)config('xlwms.warehouse_batch_dispatch_enabled', false)
            || (int)config('xlwms.live_order_id', 0) < 1) {
            return ['count' => 0, 'results' => [], 'summary' => $this->summary([]), 'blocked_reason' => 'create_disabled'];
        }
        $warehouse = \App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->where('code', self::WAREHOUSE_CODE)->first();
        if (! $warehouse) return ['count' => 0, 'results' => [], 'summary' => $this->summary([])];
        $query = Order::query()->eligibleForOperations()->where('order_status', 'pending_shipment')
            ->whereHas('shipment', fn ($q) => $q->where('warehouse_id', $warehouse->id)->where('shipment_status', 'pending'))
            ->whereHas('shipment.overseaReview', fn ($q) => $q->where('status', 'approved')->where('reviewed_warehouse_id', $warehouse->id))
            ->with(['address', 'items', 'shipment.warehouse', 'shipment.carrierService', 'shipment.overseaReview'])
            ->orderBy('id');
        // In an approved single-order Canary, select ONLY that order. Without
        // this filter, oldest-25 pagination can omit the authorized order.
        $canaryId = (int) config('xlwms.live_order_id', 0);
        if ((bool) config('xlwms.warehouse_batch_dispatch_enabled', false)
            && (bool) config('xlwms.live_dispatch_enabled', false) && $canaryId > 0) {
            $query->whereKey($canaryId);
        }
        $orders = $query->limit(self::MAX_PER_CLICK)->get();
        $results = [];
        foreach ($orders as $order) $results[] = $this->one($order, (int) $warehouse->id, $actorId);
        return ['count' => count($results), 'results' => $results, 'summary' => $this->summary($results)];
    }

    /** @return array{order_id:int,code:string,reason:string} */
    private function one(Order $order, int $warehouseId, int $actorId): array
    {
        $orderId = (int) $order->id;
        try {
            // Fresh stock is a create gate, never a read-only status gate.
            $preview = $this->preview->forOrder($order, false);
        } catch (\Throwable) {
            $preview = ['blockers' => ['preflight_unavailable'], 'oms_reference' => 'BYL-ERP-'.$orderId, 'payload_hash' => hash('sha256', 'BYL-ERP-'.$orderId), 'payload' => []];
        }
        $third = (string) ($preview['oms_reference'] ?? 'BYL-ERP-'.$orderId);
        $fingerprint = (string) ($preview['payload_hash'] ?? hash('sha256', $third));
        [$attempt, $claimed] = $this->claim($orderId, $warehouseId, $third, $fingerprint, $actorId,
            \App\Modules\Logistics\Application\AllocationDispatchFence::revision($order));

        // A historical attempt from another warehouse must never be relabelled.
        if ((int) $attempt->warehouse_id !== $warehouseId || $attempt->third_order_no !== $third) {
            return $this->result($orderId, 'blocked', '历史仓库身份不一致，请核对原单');
        }
        if (! $claimed && $attempt->state === 'batch_processing') {
            return $this->result($orderId, 'in_progress', '已有同步请求正在处理');
        }
        // Read-only lookup must not turn a previous unresolved attempt into a
        // retryable local failure. Only a real first/recovery claim can do so.
        $priorState = $attempt->state;

        $finish = function (string $state, string $code, string $reason, array $extra = []) use ($attempt, $orderId): array {
            $attempt->forceFill(array_merge(['state' => $state, 'failure_code' => $code, 'last_checked_at' => now()], $extra))->save();
            return $this->result($orderId, $code, $reason);
        };
        $connection = WarehouseOpenApiConnection::query()->where('warehouse_id', $warehouseId)->where('provider', 'xlwms')->first();
        if (! $connection || blank($connection->oms_warehouse_code)) {
            return $claimed ? $finish('batch_blocked', 'blocked', 'OMS 仓库未绑定')
                : $this->result($orderId, 'blocked', 'OMS 仓库未绑定，历史结果保留');
        }

        $payload = (array) ($preview['payload'] ?? []);
        $items = (array) ($payload['productList'] ?? []);
        $skus = array_values(array_filter(array_map('strval', array_column($items, 'sku'))));
        $platform = (string) ($payload['platformOrderNo'] ?? '');

        // Every attempt, including an uncertain prior create, gets only an
        // exact read-only duplicate lookup. An empty result never authorizes a
        // blind create after an ambiguous request.
        try {
            $existing = $this->oms->findExistingExact($connection, $third, $platform,
                [(string) ($payload['referOrderNo'] ?? ''), (string) $order->external_order_number], $items);
        } catch (\Throwable $e) {
            if ($attempt->oms_order_no || in_array($attempt->state, ['batch_uncertain', 'batch_request_in_flight', 'batch_created'], true)) {
                return $finish('batch_uncertain', 'uncertain', '历史建单结果未确认，查重失败，禁止自动重发');
            }
            return $claimed ? $finish('batch_error', $this->safeCode($e), 'OMS 只读查重失败，未重发')
                : $this->result($orderId, 'blocked', 'OMS 只读查重失败，历史结果保留');
        }
        $remoteNo = (string) ($existing[0]['outboundOrderNo'] ?? $existing[0]['orderNo'] ?? '');
        // A positive OMS identity hit without its native order number is not
        // absence. Never fall through to create a duplicate remote order.
        if ($existing !== [] && $remoteNo === '') {
            return $finish('batch_identity_blocked', 'missing_order_id', 'OMS 已有匹配订单但缺少出库单号，禁止重新创建');
        }
        if ($existing !== [] && $remoteNo !== '') {
            $attempt->forceFill(['state' => 'batch_existing', 'oms_order_no' => $remoteNo,
                'duplicate_match_field' => $existing[0]['_erp_match_field'] ?? null,
                'failure_code' => null, 'last_checked_at' => now()])->save();
            $this->safeRecord($order, $attempt);
            return $this->reconcileExisting($order, $attempt, $connection, $remoteNo, $third, $platform, $orderId, $finish);
        }
        if ($attempt->oms_order_no || in_array($attempt->state, ['batch_uncertain', 'batch_request_in_flight'], true)) {
            return $finish('batch_uncertain', 'uncertain', 'OMS 结果待核实，禁止自动重发');
        }

        // Creation-only switches and full V2 preflight are deliberately after
        // the safe exact OMS lookup so existing orders can be read back while
        // outbound creation is disabled.
        if (! $claimed) {
            return $this->result($orderId, 'blocked', '历史同步状态 '.$priorState.' 尚未核实，请查询原单或人工接管');
        }
        if (! (bool) config('xlwms.warehouse_batch_dispatch_enabled', false)
            || ! (bool) config('xlwms.live_dispatch_enabled', false)) {
            return $finish('batch_blocked', 'create_disabled', '新建 OMS 出库已关闭');
        }
        if ((int) $order->shipment?->warehouse_id !== $warehouseId) return $finish('batch_blocked', 'blocked', '仓库身份不匹配');
        // During Canary, enabling the two broad switches is insufficient.
        // Every CREATE must match the exact independently Owner-approved order.
        if ((int) config('xlwms.live_order_id', 0) < 1 || (int) config('xlwms.live_order_id', 0) !== $orderId) {
            return $finish('batch_blocked', 'canary_order_not_authorized', '真实下发未获得当前单笔订单授权');
        }

        // Recompute the complete CREATE preflight after read-only lookup.
        // The first preflight intentionally skipped stock-freshness checks so
        // an existing OMS order could still be reconciled safely.
        try {
            $createPreview = $this->preview->forOrder($order, true);
        } catch (\Throwable) {
            return $finish('batch_blocked', 'preflight_blocked', '新建前校验不可用');
        }
        if (($createPreview['blockers'] ?? []) !== []) {
            return $finish('batch_blocked', 'preflight_blocked', implode('、', (array) $createPreview['blockers']));
        }
        if (! hash_equals($fingerprint, (string) ($createPreview['payload_hash'] ?? ''))) {
            return $finish('batch_blocked', 'preflight_blocked', '订单内容已变化，请重新核对');
        }
        $payload = (array) ($createPreview['payload'] ?? []);
        $skus = array_values(array_filter(array_map('strval', array_column((array) ($payload['productList'] ?? []), 'sku'))));

        try {
            $this->oms->assertCatalogReady($connection, (string) $payload['whCode'], (string) $payload['logisticsChannel'], $skus,
                (bool) config('xlwms.us_sm_require_no_shipping_service', true));
            // Final local transition immediately before the sole outbound write.
            app(\App\Modules\Logistics\Application\FulfillmentPaymentGate::class)->assertDispatchAllowed($order);
            $attempt->forceFill(['state' => 'batch_request_in_flight', 'last_checked_at' => now()])->save();
            $created = $this->oms->createDraftSingle($connection, $payload);
            $draftVerified=($created['draft_verified']??false)===true;
            $attempt->forceFill([
                'state'=>$draftVerified?'batch_draft_created':'batch_draft_unverified',
                'oms_order_no'=>$created['order_no'],
                'oms_status_code'=>$created['oms_status_code']??null,
                'oms_status_checked_at'=>isset($created['oms_status_code'])?now():null,
                'failure_code'=>$draftVerified?null:($created['draft_verify_code']??'OMS_DRAFT_READBACK_UNAVAILABLE'),
                'last_checked_at'=>now(),
            ])->save();
            $this->safeRecord($order, $attempt);
            return $this->result($orderId, $draftVerified?'created':'draft_unverified',
                $draftVerified?'OMS 草稿已验证，尚未提交仓库':'OMS 已建单但未证实在草稿箱，禁止重复下发');
        } catch (\Throwable $e) {
            $uncertain = $attempt->state === 'batch_request_in_flight';
            return $finish($uncertain ? 'batch_uncertain' : 'batch_error', $uncertain ? 'uncertain' : 'error', $uncertain ? 'OMS 创建结果待核实，禁止重发' : 'OMS 创建未完成');
        }
    }

    /** @return array{0:XlwmsDispatchAttempt,1:bool} */
    private function claim(int $orderId, int $warehouseId, string $third, string $fingerprint, int $actorId, array $revision): array
    {
        return DB::transaction(function () use ($orderId, $warehouseId, $third, $fingerprint, $actorId, $revision): array {
            \App\Modules\Logistics\Application\AllocationDispatchFence::lock($orderId, $revision, $warehouseId);
            $existing = XlwmsDispatchAttempt::query()->where('order_id', $orderId)->lockForUpdate()->first();
            if ($existing) {
                // Only a proven PRE-CREATE local block may be re-claimed.
                // An uncertain create, OMS identity conflict or prior known
                // OMS order must never be eligible for a second provider write.
                $safeLocalBlock = \App\Modules\Logistics\Application\WarehouseDispatchStatus::canRetryLocalBlock($existing)
                    && (int) $existing->warehouse_id === $warehouseId
                    && $existing->third_order_no === $third;
                if ($safeLocalBlock) {
                    $existing->forceFill([
                        'state' => 'batch_processing',
                        'request_fingerprint' => $fingerprint,
                        'failure_code' => null,
                        'requested_by' => $actorId,
                    ])->save();
                    return [$existing, true];
                }
                return [$existing, false];
            }
            return [XlwmsDispatchAttempt::query()->create(['order_id' => $orderId, 'warehouse_id' => $warehouseId, 'third_order_no' => $third,
                'state' => 'batch_processing', 'request_fingerprint' => $fingerprint, 'requested_by' => $actorId]), true];
        });
    }

    private function reconcileExisting(Order $order, XlwmsDispatchAttempt $attempt, WarehouseOpenApiConnection $connection, string $remoteNo, string $third, string $platform, int $orderId, \Closure $finish): array
    {
        try {
            $status = $this->oms->readExactOrderStatus($connection, $remoteNo);
            if (! $status) return $finish('batch_existing', 'not_found', 'OMS 出库单暂未找到');
            if ($status['third_order_no'] !== $third || $status['platform_order_no'] !== $platform) return $finish('batch_blocked', 'identity_mismatch', 'OMS 订单身份不匹配，未更新 ERP');
            $attempt->forceFill(['oms_status_code' => $status['status_code'], 'oms_status_checked_at' => now(), 'oms_tracking_no' => $status['tracking_no'], 'oms_status_failure_code' => null])->save();
            if ($status['status_code'] === '3' && filled($status['tracking_no'])) {
                // OMS status+tracking does NOT prove actual last-mile carrier,
                // even if USPS was requested. Prevent premature ERP/Woo shipping.
                return $this->result($orderId, 'carrier_verification_required',
                    'OMS 已出库并有 Tracking，须核实 USPS / 真实物流商后人工确认发货');
            }
            if ($status['status_code'] === '4') return $this->result($orderId, 'canceled', 'OMS 已取消，未标记发货');
            return $this->result($orderId, 'unknown_status', 'OMS 状态未确认，未标记发货');
        } catch (\Throwable $e) {
            return $finish('batch_blocked', $this->safeCode($e), 'OMS 状态核对失败，未更新 ERP');
        }
    }

    private function safeCode(\Throwable $e): string
    {
        return preg_match('/^[A-Z0-9_]+$/', $e->getMessage()) ? $e->getMessage() : 'OMS_STATUS_UNEXPECTED_ERROR';
    }

    /** @return array{order_id:int,code:string,reason:string} */
    /** A failed derived audit cannot invalidate an already confirmed OMS submission. */
    private function safeRecord(Order $order, XlwmsDispatchAttempt $attempt): void
    {
        try { $this->dispatchRecorder->recordConfirmed($order, $attempt); }
        catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('warehouse_dispatch_projection_failed', ['order_id' => $order->id]); }
    }

    /** @param list<array{order_id:int,code:string,reason?:string}> $results */
    private function summary(array $results): array
    {
        $totals = ['created' => 0, 'existing' => 0, 'blocked' => 0, 'uncertain' => 0, 'other' => 0];
        foreach ($results as $result) {
            $code = $result['code'];
            $group = match (true) {
                $code === 'created' => 'created',
                in_array($code, ['existing', 'status_updated', 'carrier_verification_required'], true) => 'existing',
                in_array($code, ['uncertain', 'in_progress', 'unknown_status'], true) => 'uncertain',
                in_array($code, ['blocked', 'create_disabled', 'preflight_blocked', 'canary_order_not_authorized', 'error'], true) => 'blocked',
                default => 'other',
            };
            $totals[$group]++;
        }
        return $totals;
    }

    private function result(int $orderId, string $code, string $reason): array
    {
        return ['order_id' => $orderId, 'code' => $code, 'reason' => $reason];
    }
}
