<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Logistics\Experience\Jobs\ProcessAllocationReviewBatch;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** The approval and its receipt commit atomically; each item is its own transaction. */
final class AllocationReviewBatch
{
    public function __construct(private readonly AllocationCostReviewSettings $settings, private readonly FulfillmentAllocationSubmissionService $decisions) {}

    public function admit(User $actor, string $id, string $decision, string $note, array $items): array
    {
        $this->settings->assertAdministrator($actor);
        $note = $decision === 'reject' ? trim($note) : '';
        abort_if($decision === 'reject' && $note === '', 422, '请填写驳回原因。');
        $items = collect($items)->map(fn ($row) => ['order_id' => (int) $row['order_id'], 'allocation_id' => (int) $row['allocation_id'], 'fingerprint' => (string) $row['fingerprint']])->sortBy('order_id')->values()->all();
        $hash = hash('sha256', json_encode([$decision, $note, $items], JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($actor, $id, $decision, $note, $items, $hash) {
            // Unique client operation key: after a lost 202, the same body is safe to replay.
            $inserted = DB::table('allocation_review_batches')->insertOrIgnore([
                'id' => $id, 'actor_id' => $actor->id, 'payload_hash' => $hash, 'decision' => $decision, 'note' => $note,
                'state' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $batch = DB::table('allocation_review_batches')->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch && (int) $batch->actor_id === (int) $actor->id, 404);
            abort_unless(hash_equals($batch->payload_hash, $hash), 409, '该批量操作编号已有不同内容，请先读取原操作。');
            if (! $inserted) {
                return;
            }
            $orders = Order::query()->whereIn('id', array_column($items, 'order_id'))->pluck('erp_order_id', 'id');
            foreach ($items as $item) {
                DB::table('allocation_review_batch_items')->insert([
                    ...$item, 'batch_id' => $id, 'order_number' => $orders[$item['order_id']] ?? null,
                    'state' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $receipt = $this->status($actor, $id);
        if ($receipt['state'] === 'pending') {
            $this->kick($id);
        }

        return $receipt;
    }

    public function status(User $actor, string $id): array
    {
        $this->settings->assertAdministrator($actor);
        $batch = DB::table('allocation_review_batches')->where('id', $id)->where('actor_id', $actor->id)->first();
        abort_unless($batch, 404);
        $items = DB::table('allocation_review_batch_items')->where('batch_id', $id)->orderBy('id')->get([
            'order_id', 'allocation_id', 'order_number', 'state', 'message',
        ])->all();

        return ['id' => $id, 'state' => $batch->state, 'decision' => $batch->decision, 'items' => $items];
    }

    public function latestPending(User $actor): ?array
    {
        $this->settings->assertAdministrator($actor);
        $batch = DB::table('allocation_review_batches')->where('actor_id', $actor->id)->where('state', 'pending')->latest('created_at')->first(['id']);

        return $batch ? $this->status($actor, $batch->id) : null;
    }

    /** Queue is a fast path, durable DB pending state is the authoritative recovery source. */
    public function kick(string $id): void
    {
        if (config('queue.default') === 'sync') {
            return;
        } // tests explicitly run the worker
        try {
            ProcessAllocationReviewBatch::dispatch($id);
        } catch (Throwable $e) {
            report($e); // scheduler can recover admission even when Redis is unavailable
        }
    }

    public function work(string $id, int $maxItems = 12, int $seconds = 40): bool
    {
        $started = microtime(true);
        for ($i = 0; $i < $maxItems && microtime(true) - $started < $seconds; $i++) {
            $itemId = null;
            try {
                $more = DB::transaction(function () use ($id, &$itemId): bool {
                    $batch = DB::table('allocation_review_batches')->where('id', $id)->lockForUpdate()->first();
                    if (! $batch || $batch->state !== 'pending') {
                        return false;
                    }
                    $item = DB::table('allocation_review_batch_items')->where('batch_id', $id)->where('state', 'pending')->orderBy('id')->lockForUpdate()->first();
                    if (! $item) {
                        DB::table('allocation_review_batches')->where('id', $id)->update(['state' => 'complete', 'updated_at' => now()]);

                        return false;
                    }
                    $itemId = $item->id;
                    $state = 'conflict';
                    $message = '审核方案不存在或已被替换。';
                    $actor = User::query()->find($batch->actor_id);
                    if (! $this->settings->canManage($actor)) {
                        $state = 'blocked';
                        $message = '原审核人员权限已撤销，未执行。';
                    } else {
                        // Take the same root lock as the single-order decision before reading its state.
                        $order = Order::query()->whereKey($item->order_id)->lockForUpdate()->first();
                        $allocation = $order ? FulfillmentAllocation::query()->where('order_id', $order->id)->lockForUpdate()->first() : null;
                        $review = $allocation?->plan_snapshot['cost_review'] ?? [];
                        if ($allocation && (int) $allocation->id === (int) $item->allocation_id && hash_equals((string) ($review['fingerprint'] ?? ''), $item->fingerprint)) {
                            if ($allocation->status !== AllocationCostReviewSettings::PENDING) {
                                $state = 'already_processed';
                                $message = '已有审核结果：'.match ($review['state'] ?? null) {
                                    'approved' => '已通过','rejected' => '已驳回',default => '状态已变化'
                                }.'；本操作未重复执行。';
                            } else {
                                try {
                                    $this->decisions->decideCostReview($order, $actor, $batch->decision, $batch->note ?? '', $item->fingerprint, null);
                                    $state = 'succeeded';
                                    $message = '已确认审核结果。';
                                } catch (ValidationException $e) {
                                    $state = 'conflict';
                                    $message = collect($e->errors())->flatten()->join('；');
                                } catch (HttpExceptionInterface $e) {
                                    if ($e->getStatusCode() >= 500) {
                                        throw $e;
                                    }
                                    $state = in_array($e->getStatusCode(), [401, 403]) ? 'blocked' : 'conflict';
                                    $message = $e->getMessage() ?: '审核条件已变化，请核对。';
                                }
                            }
                        }
                    }
                    DB::table('allocation_review_batch_items')->where('id', $item->id)->update([
                        'state' => $state, 'message' => mb_substr($message, 0, 500), 'updated_at' => now(),
                    ]);
                    $more = DB::table('allocation_review_batch_items')->where('batch_id', $id)->where('state', 'pending')->exists();
                    if (! $more) {
                        DB::table('allocation_review_batches')->where('id', $id)->update(['state' => 'complete', 'updated_at' => now()]);
                    }

                    return $more;
                }, 3);
            } catch (Throwable $e) {
                report($e);
                // A transaction that committed also committed its receipt. Never overwrite it.
                // An infrastructure failure rolls back local approval and receipt together.
                if ($itemId !== null) {
                    DB::transaction(function () use ($id, $itemId) {
                        $batch = DB::table('allocation_review_batches')->where('id', $id)->lockForUpdate()->first();
                        $item = DB::table('allocation_review_batch_items')->where('id', $itemId)->where('state', 'pending')->lockForUpdate()->first();
                        if (! $batch || ! $item) {
                            return;
                        }
                        $attempts = $item->attempts + 1;
                        DB::table('allocation_review_batch_items')->where('id', $itemId)->update(['attempts' => $attempts, 'state' => $attempts >= 3 ? 'uncertain' : 'pending', 'message' => $attempts >= 3 ? '后台处理未能确认，需核对订单状态；未自动再次提交。' : '后台暂时失败，正在恢复。', 'updated_at' => now()]);
                    });
                }

                return true;
            }
            if (! $more) {
                return false;
            }
        }

        return DB::table('allocation_review_batches')->where('id', $id)->where('state', 'pending')->exists();
    }

    /** Background recovery never replays a committed item; its receipt is in the same transaction. */
    public function recover(): void
    {
        // Independent of Redis and the normal worker. Bounded background scheduler
        // ticks process the same transaction-safe pending rows with no duplicate effect.
        $started = microtime(true);
        foreach (DB::table('allocation_review_batches')->where('state', 'pending')->oldest('created_at')->limit(4)->pluck('id') as $id) {
            $remaining = (int) ceil(40 - (microtime(true) - $started));
            if ($remaining <= 0) {
                break;
            }
            $this->work($id, 12, $remaining);
        }
    }
}
