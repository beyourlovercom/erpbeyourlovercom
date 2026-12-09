<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Logistics\Application\LogisticsTrackingPushAccess;
use App\Modules\Logistics\Application\ManualBusinessRisk;
use App\Modules\Logistics\Application\WebsiteSyncException;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\SyncOrchestrationService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

final class LogisticsTrackingPushController
{
    public function __construct(
        private readonly LogisticsTrackingPushAccess $access,
        private readonly SyncOrchestrationService $orchestration,
    ) {}

    public function selected(Request $request): RedirectResponse|JsonResponse
    {
        abort_unless($this->access->allows($request->user()), 403);

        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:50'],
            'order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'manual_override' => ['sometimes', 'boolean'],
            'recover_failure' => ['sometimes', 'boolean'],
            'shipment_recovery' => ['sometimes', 'boolean'],
            'risk_confirmation' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);
        $ids = array_map('intval', $data['order_ids']);
        $manualOverride = (bool) ($data['manual_override'] ?? false);
        $recover = (bool) ($data['recover_failure'] ?? false);
        $recoveryOnly = (bool) ($data['shipment_recovery'] ?? false);
        abort_if($recoveryOnly && ($manualOverride || ! $request->user()?->can('sync.operate')), 403);
        abort_if($recover && (! $request->expectsJson() || $manualOverride || count($ids) !== 1), 422, '官网异常恢复须人工逐单确认，不能强制完成。');
        abort_if($manualOverride && count($ids) !== 1, 422, '人工强制同步只能逐笔执行，批量同步仍走原安全规则。');
        if ((string) config('tracking_sync_v2.manual_mode') === 'canary') {
            // Fail closed even if manual Canary mode was enabled without any IDs.
            $allowed = array_values(array_unique(array_map(
                'intval',
                array_filter(explode(',', (string) config('tracking_sync_v2.manual_canary_order_ids', '')),
                    fn (string $value) => ctype_digit(trim($value)) && (int) trim($value) > 0),
            )));
            abort_unless($allowed !== [] && array_diff($ids, $allowed) === [], 403);
        }
        $orders = Order::query()->with(['shipment', 'fulfillmentParent'])
            ->whereIn('id', $ids)->get()->keyBy('id');

        foreach ($ids as $id) {
            $order = $orders->get($id);
            abort_unless($order, 422, '所选订单已不存在，请刷新列表');
            $root = $order->fulfillment_parent_id ? $order->fulfillmentParent : $order;
            $source = $root?->source_type instanceof \BackedEnum
                ? $root->source_type->value : (string) ($root?->source_type ?? '');
            if (! $manualOverride) {
                abort_unless($source === 'woocommerce', 422, '只允许同步 WooCommerce 来源订单');
            }
            $shipment = $order->shipment;
            if ($manualOverride) {
                abort_unless($shipment && filled($shipment->tracking_number), 422, '至少需要填写真实 Tracking 才能同步官网');
            } else {
                abort_unless(
                    $shipment?->shipment_status === 'shipped'
                    && filled($shipment->carrier)
                    && filled($shipment->tracking_number)
                    && $shipment->shipped_at !== null,
                    422,
                    '必须先完成发货并填写物流商、Tracking 和发货时间',
                );
            }
        }

        if ($recover) {
            DB::transaction(function () use ($ids, $request, $data): void {
                $order = Order::query()->eligibleForOperations()->whereKey($ids[0])->lockForUpdate()->firstOrFail();
                $shipment = $order->shipment()->lockForUpdate()->firstOrFail();
                abort_unless($shipment->shipment_status === 'shipped' && filled($shipment->carrier)
                    && filled($shipment->tracking_number) && $shipment->shipped_at !== null, 409, '请先核实当前真实发货信息。');
                abort_unless(WebsiteSyncException::exists($order->id) || WebsiteSyncException::projectedFailure($order),
                    409, '当前官网同步异常已变化，请刷新核对。');
                $outboxes = DB::table('sync_outbox')->where(function ($q) use ($order, $shipment): void {
                    $q->where(fn ($s) => $s->where('operation', 'woocommerce.tracking_outbound')->where('aggregate_id', (string) $shipment->id))
                        ->orWhere(fn ($s) => $s->where('operation', 'woocommerce.order_status_outbound')
                            ->where('aggregate_id', (string) ($order->fulfillment_parent_id ?: $order->id)));
                })->orderBy('id')->get(['id', 'status', 'last_error_code', 'updated_at'])->all();
                ManualBusinessRisk::confirm($order, $request->user(), 'website_tracking_recovery',
                    ['order_ids' => $ids], ['shipment' => $shipment->getAttributes(),
                        'workflow_revision' => $order->workflow_revision, 'outboxes' => $outboxes],
                    ['官网存在历史同步失败或冲突。本次重新核对当前真实物流并执行官网同步，不重新发货、不强制覆盖其他包裹、不提前完成母单。'],
                    $data['risk_confirmation'] ?? null);
            });
        }
        try {
            $run = $this->orchestration->trackingSelected($ids, $request->user(), manualOverride: $manualOverride, recoverFailure: $recover, recoveryOnly: $recoveryOnly);
            $problem = DB::table('sync_run_items')
                ->where('sync_run_id', $run->getKey())
                ->whereIn('status', ['skipped', 'failed', 'conflict', 'retrying'])
                ->orderBy('id')->first(['error_message', 'error_code', 'result_code']);
            $problemText = trim((string) ($problem?->error_message ?: $problem?->error_code ?: ''));

            if ($recover) {
                return response()->json([
                    'status' => (int) $run->succeeded_items === 1 && ! $run->failed_items && ! $run->conflict_items && ! $run->retrying_items && ! $run->skipped_items ? 'completed' : 'not_completed',
                    'run_id' => $run->getKey(), 'message' => $problemText !== '' ? $problemText : '已执行官网核对，请查看实际同步结果。',
                ]);
            }

            return back()->with(
                $run->failed_items || $run->conflict_items || $run->retrying_items || $run->skipped_items
                    ? 'warning' : 'success',
                sprintf(
                    '官网物流同步：成功 %d，待重试 %d，冲突 %d，失败 %d，跳过 %d。%s',
                    (int) $run->succeeded_items,
                    (int) $run->retrying_items,
                    (int) $run->conflict_items,
                    (int) $run->failed_items,
                    (int) $run->skipped_items,
                    $problemText !== '' ? '原因：'.mb_strimwidth($problemText, 0, 280, '…') : '',
                ),
            );
        } catch (DomainException $e) {
            if ($recover) {
                return response()->json(['status' => 'not_completed', 'message' => $e->getMessage()], 409);
            }

            return back()->with('error', $e->getMessage());
        } catch (Throwable) {
            if ($recover) {
                return response()->json(['status' => 'not_completed', 'message' => '官网物流同步未完成，请核对同步记录后再重试'], 409);
            }

            return back()->with('error', '官网物流同步未完成，请核对同步记录后再重试');
        }
    }
}
