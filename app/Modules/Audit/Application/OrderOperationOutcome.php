<?php

namespace App\Modules\Audit\Application;

use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Outcome evidence only: never claim fulfillment success, and never log request payloads. */
final class OrderOperationOutcome
{
    public function __construct(private readonly AuditService $audit) {}

    public function record(Request $request, Order $order, string $action, string $outcome, ?int $status = null): void
    {
        $actor = $request->user();
        if (! $actor) {
            return;
        }
        $root = $order->fulfillment_parent_id ? $order->fulfillmentParent()->first() : $order;
        if (! $root || (KolOrderAccessScope::isKolOnly($actor) &&
            ($root->order_kind?->value !== 'kol_fulfillment' ||
                (KolOrderAccessScope::isOwnerOnly($actor) && (int) $root->owner_id !== (int) $actor->getAuthIdentifier())))) {
            return;
        }
        if (($order->archived_at || $root->archived_at) && ! $actor->can('system.permissions.manage')) {
            return;
        }

        try {
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), $action, Order::class, $order->id,
                after: ['outcome' => $outcome, 'http_status' => $status, 'route' => $request->route()?->getName(),
                    'diagnostic_id' => $request->attributes->get('erp_request_id'),
                    'occurred_at_utc' => now('UTC')->toIso8601String()],
                reason: 'order_operation_outcome');
        } catch (Throwable $error) {
            // The business operation may already have committed. Do not report a false failure or retry.
            Log::error('order.outcome_audit_write_failed', ['order_id' => $order->id, 'actor_id' => $actor->getAuthIdentifier(), 'exception_type' => $error::class]);
        }
    }

    public function recordTrackingImport(Request $request, array $rows): void
    {
        foreach ($rows as $row) {
            if (empty($row['order_id'])) {
                continue;
            }
            $order = Order::query()->find((int) $row['order_id']);
            if ($order) {
                $this->record($request, $order, 'order.tracking_import_result', match ($row['status']) {
                    'applied' => 'completed',
                    'noop' => 'skipped',
                    'blocked' => 'not_completed',
                    default => 'unconfirmed',
                });
            }
        }
    }

    public function recordBatch(Request $request, array $results, string $action): void
    {
        $orders = Order::query()->whereIn('id', array_column($results, 'order_id'))->get()->keyBy('id');
        foreach ($results as $result) {
            $order = $orders->get((int) $result['order_id']);
            if (! $order || ($result['message'] ?? '') === '无操作权限') {
                continue;
            }
            $outcome = ($result['ok'] ?? false) ? 'completed' : (($result['status'] ?? '') === 'attention' ? 'unconfirmed' : 'not_completed');
            $this->record($request, $order, $action, $outcome);
        }
    }
}
