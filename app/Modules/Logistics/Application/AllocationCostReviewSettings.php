<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AllocationCostReviewSettings
{
    public const PENDING = 'cost_review_pending';

    public const REJECTED = 'cost_review_rejected';

    public const CHILD_RETURNED = 'cost_review_child_returned';

    public function canManage(?Authenticatable $actor): bool
    {
        return $actor instanceof User && $actor->is_active
            && $actor->roles()->whereIn('key', ['super_admin', 'role_preset_administrator'])->exists();
    }

    public function assertAdministrator(?Authenticatable $actor): void
    {
        abort_unless($this->canManage($actor), 403, '仅管理员可操作分仓费用审核。');
    }

    public function current(bool $lock = false): array
    {
        if ($lock) {
            abort_unless(DB::transactionLevel() > 0, 500, '分仓审核配置锁必须处于事务内。');
        }
        $query = DB::table('allocation_cost_review_settings')->where('id', 1);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 503, '分仓审核配置缺失，请联系管理员。');

        return ['enabled' => (bool) $row->enabled, 'threshold_usd' => (float) $row->threshold_usd,
            'revision' => (int) $row->revision];
    }

    public function update(User $actor, bool $enabled, float $threshold, int $expectedRevision, bool $returnPending = false): array
    {
        $this->assertAdministrator($actor);
        if (! is_finite($threshold) || $threshold < 0 || $threshold > 999999 || round($threshold, 2) !== $threshold) {
            throw ValidationException::withMessages(['threshold_usd' => '请输入 0–999999 美元，最多两位小数。']);
        }

        return DB::transaction(function () use ($actor, $enabled, $threshold, $expectedRevision, $returnPending): array {
            $before = $this->current(true);
            abort_unless($before['revision'] === $expectedRevision, 409, '审核配置已变化，请刷新后保存。');
            abort_if($enabled && ! config('allocation_cost_review.integration_ready', false), 409,
                '分仓费用审核尚未完成全链路验收，暂不可开启。');
            if (! $enabled && $before['enabled']) {
                $pending = FulfillmentAllocation::query()->whereIn('status', [self::PENDING, self::CHILD_RETURNED])->lockForUpdate()->get();
                abort_if($pending->isNotEmpty() && ! $returnPending, 409, '仍有待审核方案，关闭时须确认全部退回待分仓（不会自动发货）。');
                foreach ($pending as $allocation) {
                    $plan = $allocation->plan_snapshot ?? [];
                    $prior = $plan['cost_review'] ?? [];
                    $plan['cost_review'] = [...$prior, 'state' => 'cancelled_on_disable',
                        'note' => $allocation->decision_source === 'child_reallocation' ? '管理员关闭费用审核，取消子单变更申请，保留此前真实履约状态。' : '管理员关闭分仓费用审核，原方案未执行，请重新分仓。',
                        'reviewed_by' => $actor->getAuthIdentifier(), 'reviewed_at' => now('Asia/Shanghai')->toIso8601String()];
                    $previousAllocation = $plan['staff_root_transfer']['prior_allocation'] ?? null;
                    if (is_array($previousAllocation) && ($previousAllocation['status'] ?? null) === 'submitted') {
                        $allocation->forceFill($previousAllocation)->save();
                    } else {
                        $allocation->forceFill(['status' => self::REJECTED, 'plan_snapshot' => $plan])->save();
                    }
                    app(AuditRecorder::class)->record(AuditActor::user($actor, AuditSource::Web),
                        'order.allocation_cost_review_cancelled_on_disable', Order::class,
                        $allocation->order_id, $prior, $plan['cost_review'], 'return_pending_on_disable');
                }
            }
            if ($before['enabled'] === $enabled && $before['threshold_usd'] === $threshold) {
                return $before;
            }
            DB::table('allocation_cost_review_settings')->where('id', 1)->update([
                'enabled' => $enabled, 'threshold_usd' => $threshold,
                'revision' => $expectedRevision + 1, 'updated_by' => $actor->getAuthIdentifier(), 'updated_at' => now(),
            ]);
            $after = $this->current();
            app(AuditRecorder::class)->record(AuditActor::user($actor, AuditSource::Web),
                'allocation.cost_review_settings_updated', 'allocation_cost_review_settings', 1,
                $before, $after, 'administrator_cost_control');

            return $after;
        });
    }
}
