<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * R2 preparation only. A distinct provider reference is reserved after read-only
 * reconciliation. Never supersedes the active attempt, creates an OMS or clears
 * the manual takeover fence. Execution requires a separate verified contract.
 */
final class ShipOutRetryPreparation
{
    public function __construct(private readonly ShipOutProductionReadOnlyGateway $gateway) {}

    public static function reference(int $orderId, int $attemptId): string
    {
        return 'BYL-R-'.$orderId.'-'.$attemptId;
    }

    public function prepare(Order $order, string $providerId, Authenticatable $actor, int $revision): array
    {
        $order->refresh()->load('shipment.warehouse', 'shipment.overseaReview');
        $shipment = $order->shipment;
        abort_unless((int) $order->workflow_revision === $revision && $this->eligible($order), 409, '订单未接管或履约状态已变化。');
        $routing = (int) $order->routing_revision;
        $attempt = DB::table('shipout_dispatch_attempts')->where('order_id', $order->id)
            ->where('provider_warehouse_id', ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID)
            ->where('status', 'acknowledged')->first();
        abort_unless($attempt && (string) $attempt->provider_order_id === $providerId, 409, '历史 OMS 身份不一致。');
        $this->assertNoDuplicate($order->id);
        $ref = self::reference((int) $order->id, (int) $attempt->id);
        // No network I/O in the transaction: the proof is rechecked against
        // the same local identity/revisions before any preparation is stored.
        $this->gateway->assertCancelledUnshipped((string) $attempt->provider_warehouse_id, $providerId, (string) $attempt->order_no);
        $prior = $this->gateway->orderPage((string) $attempt->provider_warehouse_id, (string) $attempt->order_no);
        abort_unless($prior['total'] === 1 && count($prior['records']) === 1
            && $prior['records'][0]['orderId'] === $providerId && $prior['records'][0]['status'] === 6
            && ($prior['records'][0]['cancel_category'] ?? null) !== 'PROVIDER_DUPLICATE_ORDER', 409, '原 OMS 取消或重复订单风险尚未核实。');
        $next = $this->gateway->orderPage((string) $attempt->provider_warehouse_id, $ref);
        abort_unless($next['total'] === 0 && $next['records'] === [], 409, '新仓库引用已存在，请核对，禁止重推。');

        return DB::transaction(function () use ($order, $actor, $revision, $routing, $attempt, $providerId, $ref, $shipment): array {
            $locked = Order::query()->eligibleForOperations()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $current = $locked->shipment()->lockForUpdate()->firstOrFail();
            $locked->setRelation('shipment', $current);
            abort_unless((int) $locked->workflow_revision === $revision && (int) $locked->routing_revision === $routing
                && (int) $current->warehouse_id === (int) $shipment->warehouse_id && $this->eligible($locked), 409, '订单或分仓已变化。');
            $same = DB::table('shipout_dispatch_attempts')->where('order_id', $locked->id)->lockForUpdate()->first();
            abort_unless($same && (int) $same->id === (int) $attempt->id && $same->status === 'acknowledged'
                && (string) $same->provider_order_id === $providerId && $same->order_no === $attempt->order_no, 409, '原提交记录已变化。');
            $this->assertNoDuplicate($locked->id);
            abort_if(DB::table('shipout_dispatch_attempts')->where('order_no', $ref)->exists(), 409, '新仓库引用已使用。');
            $now = now();
            DB::table('shipout_retry_preparations')->updateOrInsert(['prior_attempt_id' => $attempt->id], [
                'order_id' => $locked->id, 'prior_provider_order_id' => $providerId, 'provider_order_no' => $ref,
                'operator_id' => $actor->getAuthIdentifier(), 'workflow_revision' => $revision,
                'routing_revision' => $routing, 'verified_at' => $now, 'updated_at' => $now,
                'created_at' => DB::table('shipout_retry_preparations')->where('prior_attempt_id', $attempt->id)->value('created_at') ?? $now,
            ]);
            return ['status' => 'retry_reference_prepared', 'order_id' => (int) $locked->id,
                'provider_order_no' => $ref, 'prior_attempt_id' => (int) $attempt->id,
                'provider_post' => false, 'execution_enabled' => false];
        });
    }

    private function eligible(Order $order): bool
    {
        $s = $order->shipment;
        return $order->order_status?->value === 'pending_shipment'
            && ! $order->isOperationallyArchived() && ! $order->trashed() && $order->archived_at === null
            && ! $order->allocation_frozen && ! $order->originalFulfillmentChildren()->exists()
            && $order->operationalMarkers()->where('marker', AllocationDispatchFence::MANUAL_TAKEOVER)->exists()
            && strtoupper((string) $s?->warehouse?->code) === 'US-LA'
            && $s->shipment_status === 'pending' && blank($s->tracking_number) && $s->shipped_at === null
            && $s->overseaReview?->status === 'approved' && (int) $s->overseaReview->reviewed_warehouse_id === (int) $s->warehouse_id
            && ! $order->shipmentAttempts()->where(fn ($q) => $q->whereNotNull('shipped_at')
                ->orWhereNotNull('tracking_number')->orWhereIn('shipment_status', ['shipped', 'completed']))->exists();
    }

    private function assertNoDuplicate(int $id): void
    {
        abort_if(DB::table('shipout_oms_readbacks')->where('order_id', $id)->where('reason_code', 'PROVIDER_DUPLICATE_ORDER')->exists()
            || DB::table('shipout_production_batch_items')->where('order_id', $id)->where('result_code', 'PROVIDER_DUPLICATE_ORDER')->exists(),
            409, '曾有仓库重复订单异常，请先人工核对，不允许准备新引用。');
    }
}
