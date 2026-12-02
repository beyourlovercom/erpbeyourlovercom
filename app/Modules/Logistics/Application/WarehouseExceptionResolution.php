<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionOmsReadbackService;
use App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch;
use App\Modules\Logistics\Application\Wlwy\CanadaTrackingRefresh;
use App\Modules\Logistics\Application\Xlwms\DeTianyunPreflightRecovery;
use App\Modules\Logistics\Application\Xlwms\SingleOrderDispatch;
use App\Modules\Logistics\Application\Xlwms\UsNyOutboundBatch;
use App\Modules\Logistics\Application\Xlwms\UsNyTrackingStage;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsDispatchAttempt;
use App\Modules\Orders\Application\OrderCoreStatusTransitionService;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Application\OrderProgressResolver;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderWorkflowStatusHistory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Operator acknowledgement of a local failure, or reconciliation of the same OMS order. Never creates an OMS order. */
final class WarehouseExceptionResolution
{
    public const RETRY_RELEASED = 'warehouse_retry_released';

    public function __construct(
        private readonly ShipmentService $shipments,
        private readonly OverseaWarehouseQueueQuery $queues,
        private readonly AuditRecorder $audit,
    ) {}

    public static function applyOrderExceptionView(Builder $query): void
    {
        $query->where(function ($issues): void {
            app(OrderProgressQuery::class)->applyPhase($issues, 'exception')
                ->orWhere(function ($provider): void {
                    $provider->where('order_status', '!=', 'cancelled')
                        ->whereHas('shipment', function ($shipment): void {
                            $shipment->whereHas('warehouse', fn ($w) => $w->whereIn('code', ['DE', 'US-NY', 'US-LA', 'US-SM', 'CA']));
                            app(OverseaWarehouseQueueQuery::class)->applyView($shipment, 'exceptions');
                        });
                })->orWhere(fn ($sync) => $sync->where('order_status', '!=', 'cancelled')
                ->whereHas('shipment', fn ($s) => WebsiteSyncException::forShipment($s)));
        });
    }

    /** Local ownership only: never authorizes another warehouse order or certifies cancellation. */
    public function takeOver(Order $order, Authenticatable $actor, int $revision, ?array $manualRisk = null): array
    {
        abort_unless(app(LogisticsExecutionAccess::class)->allows($actor), 403);

        return DB::transaction(function () use ($order, $actor, $revision, $manualRisk) {
            $locked = Order::query()->eligibleForOperations()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->workflow_revision === $revision
                && $locked->order_status?->value === 'pending_shipment'
                && ! $locked->originalFulfillmentChildren()->exists(), 409, '订单状态已变化或为拆分母单。');
            $shipment = $locked->shipment()->lockForUpdate()->firstOrFail();
            abort_unless(OverseaWarehouseReviewService::canonicalWarehouseCode($shipment->warehouse?->code) !== null
                && $shipment->shipment_status === 'pending' && blank($shipment->tracking_number)
                && $shipment->shipped_at === null, 409, '仅尚未确认出库的海外仓异常履约可接管。');
            abort_unless($this->queues->destination((int) $locked->id) === 'exceptions', 409, '订单不在异常队列。');
            if ($manualRisk !== null) {
                $this->confirmWarehouseRisk($locked, $actor, 'warehouse_takeover', $revision, $manualRisk['confirmation'] ?? null);
            }
            $marker = $locked->operationalMarkers()->firstOrCreate(['marker' => AllocationDispatchFence::MANUAL_TAKEOVER],
                ['marked_by' => $actor->getAuthIdentifier(), 'marked_at' => now()]);
            if ($marker->wasRecentlyCreated) {
                $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'logistics.warehouse_manual_takeover',
                    Order::class, (int) $locked->id, [], ['warehouse_id' => $shipment->warehouse_id, 'automatic_create' => false],
                    'operator_took_ownership_remote_outcome_requires_reconciliation');
            }

            return ['status' => 'manual_takeover', 'order_id' => (int) $locked->id, 'provider_post' => false,
                'message' => '已停止新的 API 自动提交，原订单和分仓保留。先核实所有历史 OMS 与在途请求，再决定人工下单；接管不代表仓库已取消。'];
        });
    }

    /** Confirm the current local facts; the existing provider-specific recovery still rechecks actual outcomes. */
    private function confirmWarehouseRisk(Order $order, Authenticatable $actor, string $action, int $revision, ?string $confirmation): void
    {
        $facts = ['workflow_revision' => $revision, 'routing_revision' => $order->routing_revision,
            'shipment' => $order->shipment()->first()?->getAttributes()];
        $duplicate = false;
        foreach (['shipout_dispatch_attempts', 'xlwms_dispatch_attempts', 'warehouse_dispatch_states',
            'shipout_production_batch_items', 'xlwms_de_dispatch_batch_items', 'xlwms_ny_dispatch_batch_items', 'wlwy_ca_batch_items'] as $table) {
            $rows = DB::table($table)->where('order_id', $order->id)->orderBy('id')->get()->all();
            $facts[$table] = $rows;
            foreach ($rows as $row) {
                $duplicate = $duplicate || in_array('PROVIDER_DUPLICATE_ORDER', [$row->failure_code ?? null, $row->result_code ?? null], true);
            }
        }
        $warnings = [$action === 'warehouse_takeover'
            ? '人工接管将保留原订单和历史，并停止新的自动下单。接管不代表仓库已取消，请核实原单实际结果。'
            : '本单存在历史异常。本次核对原仓实际结果；仅已证实未建单的预检失败可恢复推送，不重新创建仓库订单。'];
        if ($duplicate) {
            $warnings[] = '仓库曾返回重复订单，请使用原仓订单核对，不以替代订单号规避仓库查重。';
        }
        ManualBusinessRisk::confirm($order, $actor, $action, ['workflow_revision' => $revision], $facts, $warnings, $confirmation);
    }

    public function resolve(Order $order, Authenticatable $actor, int $revision, ?array $manualRisk = null): array
    {
        abort_unless(app(LogisticsExecutionAccess::class)->allows($actor), 403);
        $id = (int) $order->id;
        $order = Order::query()->eligibleForOperations()->with('shipment.warehouse')->findOrFail($id);
        abort_unless((int) $order->workflow_revision === $revision, 409, '订单状态已变化，请刷新重试。');
        abort_if($order->order_status?->value === 'cancelled', 409, '已取消订单不可解除履约异常。');
        if ($manualRisk !== null) {
            DB::transaction(function () use ($id, $revision, $actor, $manualRisk): void {
                $locked = Order::query()->eligibleForOperations()->whereKey($id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $locked->workflow_revision === $revision, 409, '订单状态已变化，请刷新。');
                $this->confirmWarehouseRisk($locked, $actor, 'warehouse_reconcile', $revision, $manualRisk['confirmation'] ?? null);
            });
        }
        if ($order->originalFulfillmentChildren()->exists()) {
            abort_unless(in_array(OrderManualHoldStatus::selected($order), OrderManualHoldStatus::EXCEPTION_CODES, true), 409, '拆单母单不执行履约操作，请处理实际子单。');
            $updated = app(OrderCoreStatusTransitionService::class)->transition($order, 'resolve_exception', $revision, $actor);

            return ['destination' => app(OrderProgressResolver::class)->resolve($updated), 'message' => '母单人工异常已解除；子单独立异常仍须处理。'];
        }
        $code = strtoupper(trim((string) $order->shipment?->warehouse?->code));
        $oversea = OverseaWarehouseReviewService::canonicalWarehouseCode($code) !== null;
        if (! $oversea && $code !== 'FACTORY') {
            if (WebsiteSyncException::exists($id) || WebsiteSyncException::projectedFailure($order)) {
                app(WebsiteSyncException::class)->recover($order, $actor);
                $order->refresh();
                abort_if(WebsiteSyncException::exists($id), 409, '官网同步异常仍存在。');
                $revision = (int) $order->workflow_revision;
                if (! in_array(OrderManualHoldStatus::selected($order), OrderManualHoldStatus::EXCEPTION_CODES, true)) {
                    return ['destination' => app(OrderProgressResolver::class)->resolve($order), 'message' => '官网同步已重新执行并验证。'];
                }
            }
            // Unallocated and special-warehouse manual holds use the existing
            // authorized core transition, never fabricate a warehouse receipt.
            abort_unless(in_array(OrderManualHoldStatus::selected($order), OrderManualHoldStatus::EXCEPTION_CODES, true),
                409, '请先核对实际订单异常或所属仓库。');
            abort_if($order->shipmentAttempts()->exists() || DB::table('xlwms_dispatch_attempts')->where('order_id', $id)->exists()
                || DB::table('shipout_dispatch_attempts')->where('order_id', $id)->exists()
                || DB::table('wlwy_ca_batch_items')->where('order_id', $id)->where('dry_run', false)->exists(),
                409, '存在历史仓库推送记录，请先核对实际履约。');
            $updated = app(OrderCoreStatusTransitionService::class)->transition($order, 'resolve_exception', $revision, $actor);

            return ['destination' => app(OrderProgressResolver::class)->resolve($updated), 'message' => '人工异常已解除，已恢复实际订单进度。'];
        }
        $isException = fn () => $oversea
            ? $this->queues->destination($id) === 'exceptions'
            : Order::query()->whereKey($id)->where(function ($q) {
                $q->whereHas('shipment', fn ($s) => $s->where('shipment_status', 'exception'))
                    ->orWhere(fn ($m) => app(OrderProgressQuery::class)->applyPhase($m, 'exception'))
                    ->orWhere(fn ($m) => app(OrderProgressQuery::class)->applyPhase($m, 'progress_conflict'))
                    ->orWhereHas('shipment', fn ($s) => WebsiteSyncException::forShipment($s));
            })->exists();
        $syncFailed = WebsiteSyncException::exists($id) || (! $isException() && WebsiteSyncException::projectedFailure($order));
        abort_unless($isException() || $syncFailed, 409, '订单已不在异常队列，请刷新页面。');

        // Sync-only exceptions are distinct from physical delivery. Reuse the
        // exact verified outbox path, never the manual force-completed action.
        if ($syncFailed) {
            app(WebsiteSyncException::class)->recover($order, $actor);
            $order->refresh();
            abort_if(WebsiteSyncException::exists($id), 409, '官网同步已尝试，但仍有未解决的同步异常。');
            if (! $isException()) {
                $destination = $oversea ? $this->queues->destination($id) : 'domestic';
                $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'logistics.warehouse_exception_resolved',
                    Order::class, $id, ['website_sync_failed' => true], ['destination' => $destination, 'website_sync_verified' => true],
                    'operator_verified_current_website_sync_recovery');

                return ['destination' => $destination, 'message' => '官网同步已重新执行并验证，异常已解除。'];
            }
            // A separate warehouse/manual hold still needs ordinary recovery.
            $revision = (int) $order->workflow_revision;
        }

        // An already created OMS order is only reconciled, not re-created.
        $attempt = XlwmsDispatchAttempt::where('order_id', $id)->first();
        if ($attempt && filled($attempt->oms_order_no) && in_array($code, ['US-NY', 'DE', 'US-SM'], true)) {
            abort_unless((int) $attempt->warehouse_id === (int) $order->shipment->warehouse_id, 409, '历史 OMS 仓库不匹配，请核对原单。');
            try {
                $read = $code === 'US-NY' && $attempt->state === 'oms_create_confirmed'
                    ? app(UsNyTrackingStage::class)->refreshAndStage($id)
                    : app(SingleOrderDispatch::class)->checkStatus($id);
            } catch (\Throwable) {
                abort(409, '仓库原单查询失败，已保留异常。');
            }
            abort_unless($read['fresh'] ?? false, 409, '仓库原单查询失败，已保留异常。');
        } elseif ($code === 'CA') {
            try {
                app(CanadaTrackingRefresh::class)->recoverOrder($id);
            } catch (\Throwable) {
                abort(409, '加拿大仓原单查询失败，已保留异常。');
            }
        } elseif ($code === 'US-LA' && DB::table('shipout_dispatch_attempts')->where('order_id', $id)->exists()) {
            try {
                app(ShipOutProductionOmsReadbackService::class)->inspectAndRecord($id);
            } catch (\Throwable) {
                abort(409, '仓库原单查询失败，已保留异常。');
            }
        }

        return DB::transaction(function () use ($id, $revision, $actor, $code, $oversea, $isException) {
            $o = Order::query()->eligibleForOperations()->with('operationalMarkers')->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($o->originalFulfillmentChildren()->exists(), 409, '拆单母单不可解除履约异常。');
            abort_unless((int) $o->workflow_revision === $revision, 409, '订单状态已变化，请刷新重试。');
            $s = $o->shipment()->lockForUpdate()->firstOrFail();
            abort_unless(strtoupper(trim((string) $s->warehouse?->code)) === $code, 409, '订单仓库已变化，请刷新重试。');
            $before = ['workflow_status' => $o->workflow_status, 'shipment_status' => $s->shipment_status];
            $prior = XlwmsDispatchAttempt::where('order_id', $id)->lockForUpdate()->first();
            $release = $s->shipment_status === 'pending' && blank($s->tracking_number) && $s->shipped_at === null
                && $o->order_status?->value === 'pending_shipment'
                && match ($code) {
                    'DE' => $prior && DeTianyunPreflightRecovery::eligible($prior, $o, (int) $prior->id)
                        && ! DB::table('xlwms_de_dispatch_batch_items')->where('order_id', $id)->whereIn('status', ['queued', 'processing'])->exists(),
                    'US-NY' => $prior && UsNyOutboundBatch::recoveryEligible($prior, $o) && ! UsNyOutboundBatch::guarded($id),
                    'US-LA' => $this->morePlusPreCreateOnly($id),
                    'US-SM' => $prior && WarehouseDispatchStatus::canRetryLocalBlock($prior)
                        && (int) $prior->warehouse_id === (int) $s->warehouse_id
                        && $prior->third_order_no === 'BYL-ERP-'.$id,
                    'CA' => CanadaOutboundBatch::releasePreCreateFailure($o, (int) $actor->getAuthIdentifier()),
                    default => false,
                };
            if ($release) {
                $o->operationalMarkers()->updateOrCreate(['marker' => self::RETRY_RELEASED],
                    ['marked_by' => $actor->getAuthIdentifier(), 'marked_at' => now()]);
            }
            $hold = OrderManualHoldStatus::selected($o);
            if (in_array($hold, OrderManualHoldStatus::EXCEPTION_CODES, true)) {
                $o->operationalMarkers()->whereIn('marker', OrderManualHoldStatus::EXCEPTION_MARKERS)->delete();
                if (in_array($o->workflow_status, OrderManualHoldStatus::EXCEPTION_CODES, true)) {
                    $o->workflow_status = null;
                }
                $o->workflow_revision = (int) $o->workflow_revision + 1;
                $o->save();
                $o->unsetRelation('operationalMarkers');
                $restored = app(OrderProgressResolver::class)->resolve($o->fresh()) ?? 'pending_review';
                OrderWorkflowStatusHistory::query()->create([
                    'order_id' => $id, 'actor_id' => $actor->getAuthIdentifier(), 'from_status' => $hold,
                    'to_status' => $restored, 'revision' => $o->workflow_revision,
                ]);
            }
            if ($s->shipment_status === 'exception') {
                abort_unless($s->shipped_at !== null && filled($s->tracking_number), 409, '缺少真实出库证据，请先核对物流记录。');
                $this->shipments->resolveException($o, $actor);
            }
            abort_if($isException(), 409, '异常原因仍存在，请核实仓库原单或修正订单信息；未重复推单。');
            $destination = $oversea ? $this->queues->destination($id) : 'domestic';
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'logistics.warehouse_exception_resolved',
                Order::class, $id, $before, ['destination' => $destination, 'precreate_retry_released' => $release,
                    'provider_attempt_id' => $prior?->id], 'operator_confirmed_restore_actual_progress');

            return ['destination' => $destination, 'message' => $release ? '异常已解除，可人工再次推送原订单。' : '异常已解除，已按真实进度恢复。'];
        });
    }

    private function morePlusPreCreateOnly(int $id): bool
    {
        if (DB::table('shipout_dispatch_attempts')->where('order_id', $id)->exists()
            || DB::table('shipout_oms_readbacks')->where('order_id', $id)->exists()) {
            return false;
        }
        $items = DB::table('shipout_production_batch_items as i')
            ->join('shipout_production_batches as b', 'b.id', '=', 'i.batch_id')
            ->where('i.order_id', $id)->where('b.dry_run', false)
            ->get(['i.status', 'i.provider_order_id', 'b.status as batch_status']);

        return $items->isNotEmpty() && $items->every(fn ($i) => $i->status === 'skipped'
            && blank($i->provider_order_id) && in_array($i->batch_status, ['completed', 'completed_partial'], true));
    }
}
