<?php

namespace App\Modules\Logistics\Application\Xlwms;

use App\Models\User;
use App\Modules\Logistics\Application\LogisticsExecutionAccess;
use App\Modules\Logistics\Application\WarehouseExceptionResolution;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsDispatchAttempt;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The MorePlus preview/confirm/batch lifecycle, scoped exclusively to DE.
 * R5-R6 is DEV SIMULATION ONLY. No OMS gateway or HTTP client is injected.
 */
final class DeTianyunOutboundBatchService
{
    public const MAX_ORDERS = 200;

    public function __construct(private readonly SingleOrderPreview $preflight) {}

    /** @param list<int> $orderIds
     * @return array<string,mixed>
     */
    public function preview(array $orderIds, array $recovery = []): array
    {
        $this->validateSelection($orderIds);
        $orders = Order::query()->eligibleForOperations()
            ->with(['address', 'items', 'shipment.warehouse',
                'shipment.carrierService', 'shipment.overseaReview'])
            ->whereIn('id', $orderIds)->get()->keyBy('id');
        $previousAttempts = XlwmsDispatchAttempt::query()
            ->whereIn('order_id', $orderIds)->get()->keyBy('order_id');
        sort($orderIds, SORT_NUMERIC);
        $items = [];
        $production = app()->environment('production');
        $allowlisted = array_fill_keys((array) config('xlwms.de_order_batch_live_order_ids', []), true);
        foreach ($orderIds as $id) {
            $order = $orders->get($id);
            $blockers = [];
            $payloadHash = null;
            $stockDetails = [];
            if ($production && ! config('xlwms.de_operator_batch_enabled', false) && ! isset($allowlisted[$id])) {
                $blockers[] = 'DE_PRODUCTION_ORDER_NOT_APPROVED';
            }
            if (! $order || $order->shipment?->warehouse?->code !== 'DE') {
                $blockers[] = 'DE_ORDER_NOT_FOUND_OR_WRONG_WAREHOUSE';
            } else {
                if (! in_array($order->routing_warehouse_code, [null, 'DE'], true)) {
                    $blockers[] = 'DE_ORDER_ROUTE_CHANGED';
                }
                if (in_array((string) $order->workflow_status,
                    ['out_of_stock', 'pending_allocation', ...OrderManualHoldStatus::CODES], true)) {
                    $blockers[] = 'DE_ORDER_WORKFLOW_BLOCKED';
                }
                $prior = $previousAttempts->get($id);
                if (isset($recovery[$id])) {
                    if (! $prior || ! DeTianyunPreflightRecovery::eligible($prior, $order, (int) $recovery[$id])) {
                        $blockers[] = 'DE_PREFLIGHT_RECOVERY_NOT_SAFE';
                    }
                } elseif ($prior) {
                    $blockers[] = 'DE_EXISTING_PROVIDER_ATTEMPT';
                }
                // A local simulation checks Product OS identity, approved review,
                // quantity and channel without claiming a fresh remote stock read.
                // A later real-create phase must require fresh applied OMS V2 proof.
                $check = $this->preflight->forOrder($order,
                    ! app()->environment('local', 'testing') && ! config('xlwms.de_operator_batch_enabled', false), false, 'DE');
                $blockers = [...$blockers, ...$check['blockers']];
                $payloadHash = $check['payload_hash'];
                $stockDetails = $check['stock_details'] ?? [];
            }
            $blockers = array_values(array_unique($blockers));
            $items[] = [
                'order_id' => $id,
                'order_no' => (string) ($order?->erp_order_id ?: $id),
                'payload_hash' => $payloadHash,
                'allocation_revision' => $order ? \App\Modules\Logistics\Application\AllocationDispatchFence::revision($order) : null,
                'ready' => $blockers === [],
                'blockers' => $blockers,
                'stock_details' => $stockDetails,
                ...(isset($recovery[$id]) ? ['recovery_attempt_id' => (int) $recovery[$id]] : []),
            ];
        }
        $eligible = array_values(array_filter($items, static fn (array $item): bool => $item['ready']));

        return [
            'scope' => 'selected', 'scan_count' => count($orderIds),
            'count' => count($eligible), 'excluded_count' => count($orderIds) - count($eligible),
            'overflow' => false, 'dry_run' => ! $production || ! (bool) config('xlwms.de_order_batch_live_enabled', false),
            'items' => $items,
            'fingerprint' => hash('sha256', json_encode([
                'warehouse' => 'DE', 'selected_order_ids' => $orderIds, 'items' => array_map(fn($row)=>\Illuminate\Support\Arr::except($row,['stock_details']),$items),
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /** A completed operator batch proves the first submission. Only an
     * explicit selected push may reopen a proven pre-CREATE failure.
     */
    public function selectedRecovery(array $orderIds): array
    {
        if (! app()->environment('production') || ! config('xlwms.de_operator_batch_enabled', false)) {
            return [];
        }
        $recovery = [];
        foreach (XlwmsDispatchAttempt::query()->whereIn('order_id', $orderIds)
            ->where('state', 'blocked_preflight_error')->get() as $attempt) {
            $order = Order::query()->eligibleForOperations()->with('shipment.warehouse')->find($attempt->order_id);
            if ($order && DeTianyunPreflightRecovery::eligible($attempt, $order, (int) $attempt->id)) {
                $recovery[(int) $order->id] = (int) $attempt->id;
            }
        }

        return $recovery;
    }

    /** @param list<int> $orderIds */
    public function start(int $operatorId, string $expectedFingerprint, array $orderIds, bool $explicitSelected = false): string
    {
        return $this->startScoped($operatorId, $expectedFingerprint, $orderIds,
            $explicitSelected ? $this->selectedRecovery($orderIds) : []);
    }

    /** Internal operator-authorized recovery; never used by ordinary batch endpoints. */
    public function startRecovery(int $operatorId, int $orderId, int $attemptId, string $confirmation): string
    {
        $actor = User::query()->find($operatorId);
        if (! app()->environment('production') || ! config('xlwms.de_operator_batch_enabled', false)
            || ! $actor?->is_active
            || ! app(LogisticsExecutionAccess::class)->allows($actor)
            || $confirmation !== 'RECOVER_DE_PREFLIGHT_'.$orderId.'_'.$attemptId) {
            throw new RuntimeException('DE_PREFLIGHT_RECOVERY_NOT_AUTHORIZED');
        }
        $recovery = [$orderId => $attemptId];
        $preview = $this->preview([$orderId], $recovery);
        if ($preview['count'] !== 1) {
            throw new RuntimeException('DE_PREFLIGHT_RECOVERY_NOT_SAFE');
        }

        return $this->startScoped($operatorId, $preview['fingerprint'], [$orderId], $recovery);
    }

    private function startScoped(int $operatorId, string $expectedFingerprint, array $orderIds, array $recovery): string
    {
        $production = app()->environment('production');
        if (! app()->environment('local', 'testing')
            && ! ($production && (bool) config('xlwms.de_order_batch_live_enabled', false)
                && (bool) config('xlwms.de_order_batch_read_enabled', false)
                && (array) config('xlwms.de_verified_channel_codes', []) !== [])) {
            throw new RuntimeException('DE_REAL_ORDER_CREATE_NOT_AUTHORIZED');
        }
        $mutex = Cache::lock('xlwms:de:batch:start', 12);
        if (! $mutex->get()) {
            throw new RuntimeException('DE_BATCH_LOCKED');
        }
        try {
            $preview = $this->preview($orderIds, $recovery);
            if ($preview['count'] < 1
                || ! hash_equals($preview['fingerprint'], $expectedFingerprint)) {
                throw new RuntimeException('DE_BATCH_STALE');
            }
            if (DB::table('xlwms_de_dispatch_batches')
                ->whereIn('status', ['queued', 'running', 'paused'])->exists()) {
                throw new RuntimeException('DE_BATCH_ALREADY_RUNNING');
            }
            $id = (string) Str::uuid();
            $eligible = array_values(array_filter($preview['items'],
                static fn (array $item): bool => $item['ready']));
            DB::transaction(function () use ($id, $operatorId, $eligible, $production): void {
                DB::table('xlwms_de_dispatch_batches')->insert([
                    'id' => $id, 'operator_user_id' => $operatorId, 'status' => 'queued',
                    'dry_run' => ! $production, 'total' => count($eligible),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($eligible as $item) {
                    \App\Modules\Logistics\Application\AllocationDispatchFence::lock((int) $item['order_id'], $item['allocation_revision']);
                    DB::table('order_operational_markers')->where('order_id', $item['order_id'])
                        ->where('marker', WarehouseExceptionResolution::RETRY_RELEASED)->delete();
                    DB::table('xlwms_de_dispatch_batch_items')->insert([
                        'batch_id' => $id, 'order_id' => $item['order_id'],
                        'order_no' => $item['order_no'], 'payload_hash' => $item['payload_hash'],
                        'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
                        'result_code' => isset($item['recovery_attempt_id']) ? DeTianyunPreflightRecovery::PREFIX.$item['recovery_attempt_id'] : null,
                    ]);
                }
            });

            return $id;
        } finally {
            $mutex->release();
        }
    }

    /** @return array<string,mixed> */
    public function status(string $batchId): array
    {
        $batch = DB::table('xlwms_de_dispatch_batches')->where('id', $batchId)->first();
        if (! $batch) {
            throw new RuntimeException('DE_BATCH_NOT_FOUND');
        }
        $items = DB::table('xlwms_de_dispatch_batch_items')
            ->where('batch_id', $batchId)->orderBy('id')
            ->get(['order_id', 'order_no', 'status', 'result_code']);

        return [
            'batch_id' => $batchId, 'status' => $batch->status,
            'dry_run' => (bool) $batch->dry_run, 'total' => (int) $batch->total,
            'processed' => $items->whereNotIn('status', ['queued', 'processing'])->count(),
            'items' => $items->map(fn ($item) => (array) $item)->values()->all(),
        ];
    }

    /** @param list<int> $ids */
    private function validateSelection(array $ids): void
    {
        if ($ids === [] || count($ids) > self::MAX_ORDERS
            || count(array_unique($ids)) !== count($ids)) {
            throw new RuntimeException('DE_BATCH_SELECTION_INVALID');
        }
        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) {
                throw new RuntimeException('DE_BATCH_SELECTION_INVALID');
            }
        }
    }
}
