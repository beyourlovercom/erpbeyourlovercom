<?php

namespace App\Console\Commands;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Logistics\Application\AllocationCostReviewHold;
use App\Modules\Logistics\Application\UnsubmittedFulfillmentEvidence;
use App\Modules\Orders\Application\OrderManualHoldStatus;
use App\Modules\Orders\Application\OrderWorkflowStatusService;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Bounded one-time reconciliation; preview is read-only. */
final class RepairStaleAllocationWorkflow extends Command
{
    protected $signature = 'erp:repair-stale-allocation-workflow
        {--apply : Explicitly apply an approved preview}
        {--expect=* : Exact preview tokens: order_id:routing_revision:workflow_revision}
        {--actor= : Actual authorized operator ID for audited apply}';

    protected $description = 'Reconcile proven stale pending-allocation status without modifying warehouse, review, stock or external fulfillment.';

    public function handle(OrderWorkflowStatusService $workflow): int
    {
        if (! $this->option('apply')) {
            $counts = ['ready' => 0, 'manual_reconciliation' => 0];
            $orders = Order::query()->eligibleForOperations()
                ->where('order_status', 'pending_shipment')
                ->where('workflow_status', 'pending_allocation')
                ->whereHas('shipment', fn ($s) => $s->whereNotNull('warehouse_id')->where('shipment_status', 'pending'))
                ->orderBy('id');
            foreach ($orders->cursor() as $order) {
                $reason = $this->exclusion($order);
                $counts[$reason === null ? 'ready' : 'manual_reconciliation']++;
                $this->line(json_encode([
                    'order_id' => $order->id, 'erp_order_id' => $order->erp_order_id,
                    'route' => $order->routing_warehouse_code,
                    'physical' => $order->shipment?->warehouse?->code,
                    'target' => $reason === null ? 'pending_review' : null,
                    'expect' => $reason === null ? $this->token($order) : null,
                    'reason' => $reason,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }
            $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $expected = array_values(array_unique((array) $this->option('expect')));
        $actor = User::query()->find((int) $this->option('actor'));
        if ($expected === [] || ! $actor || ! $actor->is_active
            || ! $actor->can('orders.edit') || ! $actor->can('system.permissions.manage')) {
            $this->error('Apply requires exact approved preview tokens and an active authorized operator.');

            return self::FAILURE;
        }
        try {
            DB::transaction(function () use ($expected, $actor, $workflow): void {
                $orders = [];
                foreach ($expected as $token) {
                    if (! preg_match('/^[1-9]\d*:\d+:\d+$/D', $token)) {
                        throw new RuntimeException('Invalid preview token.');
                    }
                    $id = (int) explode(':', $token)[0];
                    $order = Order::query()->whereKey($id)->lockForUpdate()->first();
                    if (! $order || isset($orders[$id]) || $this->token($order) !== $token
                        || $this->exclusion($order) !== null) {
                        throw new RuntimeException('Preview no longer valid for order '.$id.'; no changes committed.');
                    }
                    $orders[$id] = $order;
                }
                ksort($orders);
                foreach ($orders as $order) {
                    $workflow->set($order, 'pending_review', (int) $order->workflow_revision, $actor,
                        reason: 'verified_stale_allocation_repair');
                }
            });
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info('Reconciled '.count($expected).' orders; no shipment or review facts changed.');

        return self::SUCCESS;
    }

    private function token(Order $order): string
    {
        return $order->id.':'.$order->routing_revision.':'.$order->workflow_revision;
    }

    private function exclusion(Order $order): ?string
    {
        $order->loadMissing(['shipment.warehouse', 'shipment.overseaReview', 'fulfillmentAllocation', 'operationalMarkers']);
        $shipment = $order->shipment;
        $route = strtoupper(trim((string) $order->routing_warehouse_code));
        if ($order->archived_at !== null || $order->isOperationallyArchived()
            || $order->workflow_status !== 'pending_allocation'
            || $order->order_status?->value !== 'pending_shipment'
            || $order->fulfillment_parent_id !== null || $order->originalFulfillmentChildren()->exists()
            || $order->allocation_frozen || $order->fulfillmentAllocation?->status !== 'submitted'
            || AllocationCostReviewHold::blocks($order)
            || ! in_array($route, ['FACTORY', 'US-NY', 'US-LA', 'US-SM', 'DE', 'CA'], true)
            || $route !== strtoupper(trim((string) $shipment?->warehouse?->code))
            || $shipment?->shipment_status !== 'pending'
            || filled($shipment?->tracking_number) || $shipment?->shipped_at !== null) {
            return 'current_warehouse_or_allocation_not_proven';
        }
        if ($order->operationalMarkers->pluck('marker')->intersect([
            ...OrderManualHoldStatus::HOLD_MARKERS, 'stockout', 'domestic_stockout', 'domestic_reviewed',
        ])->isNotEmpty() || ($shipment->overseaReview !== null
            && $shipment->overseaReview->status !== 'pending')) {
            return 'existing_review_or_hold_requires_reconciliation';
        }
        $routeHistory = DB::table('order_warehouse_route_histories')->where('order_id', $order->id)
            ->orderByDesc('revision')->first(['to_code', 'revision', 'created_at']);
        $statusHistory = DB::table('order_workflow_status_histories')->where('order_id', $order->id)
            ->orderByDesc('revision')->first(['to_status', 'revision', 'created_at']);
        if (! $routeHistory || ! $statusHistory
            || (int) $routeHistory->revision !== (int) $order->routing_revision
            || (int) $statusHistory->revision !== (int) $order->workflow_revision
            || strtoupper(trim((string) $routeHistory->to_code)) !== $route
            || $statusHistory->to_status !== 'pending_allocation'
            || $routeHistory->created_at <= $statusHistory->created_at) {
            return 'no_proven_later_reallocation';
        }
        if (! UnsubmittedFulfillmentEvidence::hasNoExternalClaim($order)) {
            return 'external_fulfillment_evidence_requires_reconciliation';
        }

        return null;
    }
}
