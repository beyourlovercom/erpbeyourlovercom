<?php

namespace App\Modules\Audit\Application;

use App\Modules\Audit\Infrastructure\Models\AuditRecord;
use App\Modules\Backup\Application\DataLifecycleArchiveStore;
use App\Modules\Identity\Application\UserDirectory;
use App\Modules\Orders\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/** Read-only projection. Never change original audit evidence or join on a bare numeric ID. */
final class OrderAuditProjection
{
    public function __construct(private readonly UserDirectory $users) {}

    public function forOrder(Order $order, Authenticatable $viewer): array
    {
        $family = collect([$order]);
        // A derived detail remains scoped to itself. Root details include their own segments.
        if ($order->fulfillment_parent_id === null) {
            $children = $order->fulfillmentChildren();
            if ($viewer->can('system.permissions.manage')) {
                $children->withTrashed();
            } else {
                $children->whereNull('archived_at');
            }
            $family = $family->concat($children->get());
        }

        $orderIds = $family->pluck('id')->all();
        $orderLabels = $family->pluck('erp_order_id', 'id');
        $links = [Order::class => array_combine($orderIds, $orderIds)];
        $direct = [
            'App\\Modules\\Logistics\\Infrastructure\\Models\\Shipment' => ['shipments', 'order_id'],
            'App\\Modules\\Logistics\\Infrastructure\\Models\\ShipmentAttempt' => ['shipment_attempts', 'order_id'],
            'App\\Modules\\Logistics\\Infrastructure\\Models\\OverseaWarehouseReview' => ['oversea_warehouse_reviews', 'order_id'],
            'App\\Modules\\Logistics\\Infrastructure\\Models\\FulfillmentAllocation' => ['fulfillment_allocations', 'order_id'],
            'App\\Modules\\Logistics\\Infrastructure\\Models\\LogisticsReview' => ['logistics_reviews', 'order_id'],
            'App\\Modules\\Sync\\Infrastructure\\Models\\ManualSync' => ['manual_syncs', 'order_id'],
            'App\\Modules\\Orders\\Infrastructure\\Models\\OrderItem' => ['order_items', 'order_id'],
            'order_addresses' => ['order_addresses', 'order_id'],
            'App\\Modules\\Finance\\Infrastructure\\Models\\OrderCostEntry' => ['order_cost_entries', 'order_id'],
            'App\\Modules\\Procurement\\Infrastructure\\Models\\ProcurementOrder' => ['procurement_orders', 'source_order_id'],
            'App\\Modules\\Logistics\\Infrastructure\\Xlwms\\XlwmsDispatchAttempt' => ['xlwms_dispatch_attempts', 'order_id'],
            'inventory_reservation' => ['inventory_reservations', 'order_id'],
        ];
        foreach ($direct as $type => [$table, $key]) {
            $links[$type] = DB::table($table)->whereIn($key, $orderIds)->pluck($key, 'id')->all();
        }
        $shipmentType = 'App\\Modules\\Logistics\\Infrastructure\\Models\\Shipment';
        $shipmentLinks = $links[$shipmentType];
        // Preserve association via retained shipment attempts when a current shipment is absent.
        foreach (DB::table('shipment_attempts')->whereIn('order_id', $orderIds)->whereNotNull('shipment_id')->get(['shipment_id', 'order_id']) as $attempt) {
            $shipmentLinks[$attempt->shipment_id] ??= $attempt->order_id;
        }
        $links[$shipmentType] = $shipmentLinks;
        $billingType = 'App\\Modules\\Logistics\\Infrastructure\\Models\\ShipmentCarrierBilling';
        foreach (DB::table('shipment_carrier_billing')->whereIn('shipment_id', array_keys($shipmentLinks))->get(['id', 'shipment_id']) as $billing) {
            $links[$billingType][$billing->id] = $shipmentLinks[$billing->shipment_id];
        }
        $outboxType = 'App\\Modules\\Sync\\Infrastructure\\Models\\SyncOutbox';
        foreach (DB::table('sync_outbox')->where(function ($q) use ($orderIds, $shipmentLinks) {
            $q->where(fn ($q) => $q->where('aggregate_type', 'order')->whereIn('aggregate_id', array_map('strval', $orderIds)))
                ->orWhere(fn ($q) => $q->where('aggregate_type', 'shipment')->whereIn('aggregate_id', array_map('strval', array_keys($shipmentLinks))));
        })->get(['id', 'aggregate_type', 'aggregate_id']) as $outbox) {
            $links[$outboxType][$outbox->id] = $outbox->aggregate_type === 'order' ? (int) $outbox->aggregate_id : $shipmentLinks[$outbox->aggregate_id];
        }

        $recordQuery = AuditRecord::query();
        if (DB::connection()->getDriverName() === 'mysql') {
            $recordQuery->selectRaw('audit_records.*, UNIX_TIMESTAMP(created_at) AS audit_epoch');
        }
        $records = $recordQuery->where(function ($query) use ($links, $shipmentType, $orderIds) {
            foreach ($links as $type => $ids) {
                if ($ids !== []) {
                    $query->orWhere(fn ($q) => $q->where('entity_type', $type)->whereIn('entity_id', array_map('strval', array_keys($ids))));
                }
            }
            // Newly written shipment evidence carries immutable order identity even after deletion.
            $query->orWhere(fn ($q) => $q->where('entity_type', $shipmentType)->where(function ($q) use ($orderIds) {
                foreach ($orderIds as $id) {
                    $q->orWhere('after->order_id', (int) $id);
                }
            }));
        })->orderByDesc('created_at')->orderByDesc('id')->get();
        $syncItems = DB::table('sync_run_items')->join('sync_runs', 'sync_runs.id', '=', 'sync_run_items.sync_run_id')
            ->whereIn('sync_run_items.order_id', $orderIds)->whereNotNull('sync_run_items.completed_at')
            ->get(['sync_run_items.id', 'sync_run_items.order_id', 'sync_run_items.status', 'sync_run_items.completed_at',
                'sync_run_items.operation', 'sync_runs.initiated_by']);
        $archiveUnavailable = false;
        try {
            $archive = app(DataLifecycleArchiveStore::class);
            foreach ($orderIds as $orderId) {
                foreach ($archive->readScope('audit_records', (string) $orderId) as $row) {
                    $records->push((new AuditRecord)->newFromBuilder($row));
                }
            }
            $records = $records->unique('id')->values();
            foreach ($archive->readOrderSyncItems($orderIds) as $row) {
                $syncItems->push((object) [...$row, 'initiated_by' => null]);
            }
            $syncItems = $syncItems->unique('id')->values();
        } catch (\Throwable $exception) {
            report($exception);
            $archiveUnavailable = true;
        }
        // Existing provider ledgers are authoritative for the latest batch-item state.
        // Do not represent provider ACK as actual shipment, or the submitting employee as the worker.
        $providerItems = collect();
        foreach ([
            'shipout_production_batch_items' => ['shipout_production_batches', 'moreplus'],
            'xlwms_de_dispatch_batch_items' => ['xlwms_de_dispatch_batches', 'de'],
            'xlwms_ny_dispatch_batch_items' => ['xlwms_ny_dispatch_batches', 'ny'],
            'wlwy_ca_batch_items' => ['wlwy_ca_batches', 'ca'],
        ] as $itemTable => [$batchTable, $provider]) {
            $items = DB::table($itemTable.' as i')->join($batchTable.' as b', 'b.id', '=', 'i.batch_id')
                ->whereIn('i.order_id', $orderIds)->where('b.dry_run', false)
                ->get(['i.id', 'i.order_id', 'i.status', 'i.updated_at', 'b.operator_user_id']);
            foreach ($items as $item) {
                $item->provider = $provider;
                $providerItems->push($item);
            }
        }
        $names = $this->users->namesForIds($records->pluck('actor_id')->concat($syncItems->pluck('initiated_by'))->concat($providerItems->pluck('operator_user_id')));

        $resolveOrderId = static fn (AuditRecord $record) => $links[$record->entity_type][$record->entity_id]
            ?? ($record->entity_type === $shipmentType ? ($record->after['order_id'] ?? null) : null);
        // Recover only a legacy workflow row with an unambiguous same-request,
        // same actor/order and same raw-second shipment-draft UTC anchor. Never
        // rewrite original evidence or guess a timezone for unrelated history.
        $anchors = [];
        foreach ($records as $record) {
            $key = self::correlationKey($record, $resolveOrderId($record));
            if ($key === null || $record->entity_type !== $shipmentType
                || $record->action !== 'shipment.fulfillment_draft_saved'
                || self::timeBasis($record) !== 'explicit_utc') {
                continue;
            }
            $value = $record->after['occurred_at_utc'];
            if (!preg_match('/(?:Z|[+-]00:00)$/', $value)) {
                continue;
            }
            try {
                $time = CarbonImmutable::parse($value)->utc()->toIso8601String();
                $anchors[$key][$time] = true;
            } catch (\Throwable) {
                // Invalid evidence is not usable as a clock anchor.
            }
        }
        $events = $records->map(function (AuditRecord $record) use ($resolveOrderId, $anchors, $names, $orderLabels): array {
            $orderId = $resolveOrderId($record);
            $basis = self::timeBasis($record);
            $time = self::auditTime($record);
            if ($record->action === 'order.workflow_status_changed' && $basis === 'legacy_unverified') {
                $key = self::correlationKey($record, $orderId);
                $matched = $key === null ? [] : array_keys($anchors[$key] ?? []);
                if (count($matched) === 1) {
                    $time = $matched[0];
                    $basis = 'request_correlated_utc';
                }
            }

            return [
                'id' => $record->id,
                'action' => $record->action,
                'actor_id' => $record->actor_id,
                'actor_name' => $record->actor_id !== null ? ($names[(string) $record->actor_id] ?? null) : null,
                'created_at' => $time,
                'time_basis' => $basis,
                'outcome' => $record->after['outcome'] ?? null,
                'diagnostic_id' => $record->after['diagnostic_id'] ?? null,
                'reason' => $record->reason,
                'source' => $record->source,
                'order_id' => $orderId,
                'order_number' => $orderLabels[$orderId] ?? null,
            ];
        });
        foreach ($syncItems as $item) {
            $events->push([
                'id' => 'sync-item-'.$item->id,
                'action' => 'sync.order_result',
                'actor_id' => $item->initiated_by,
                'actor_name' => $item->initiated_by !== null ? ($names[(string) $item->initiated_by] ?? null) : null,
                'created_at' => CarbonImmutable::parse($item->completed_at, 'UTC')->toIso8601String(),
                'outcome' => $item->status,
                'reason' => $item->operation,
                'order_id' => $item->order_id,
                'order_number' => $orderLabels[$item->order_id] ?? null,
                'source' => 'sync',
                'time_basis' => 'legacy_unverified',
            ]);
        }

        foreach ($providerItems as $item) {
            $events->push([
                'id' => 'provider-'.$item->provider.'-'.$item->id,
                'action' => 'logistics.provider_batch_state.'.$item->provider,
                'actor_id' => null,
                'actor_name' => null,
                'initiator_name' => $names[(string) $item->operator_user_id] ?? ('ID: '.$item->operator_user_id),
                'created_at' => CarbonImmutable::parse($item->updated_at, 'UTC')->toIso8601String(),
                'outcome' => 'provider_'.$item->status,
                'order_id' => $item->order_id,
                'order_number' => $orderLabels[$item->order_id] ?? null,
                'source' => 'provider_ledger',
                'time_basis' => 'legacy_unverified',
            ]);
        }

        if ($archiveUnavailable) {
            $events->push(['id' => 'archive-unavailable', 'action' => 'audit.archive_unavailable',
                'actor_id' => null, 'actor_name' => null, 'created_at' => null,
                'time_basis' => 'legacy_unverified', 'outcome' => 'unavailable',
                'diagnostic_id' => null, 'reason' => '历史归档暂不可读取，请联系管理员；当前业务及在线审计未受影响。',
                'source' => 'archive', 'order_id' => $order->id, 'order_number' => $order->erp_order_id]);
        }

        return $events->sortByDesc(fn (array $event) => [$event['created_at'] ? strtotime($event['created_at']) : 0, is_numeric($event['id']) ? (int) $event['id'] : 0])->values()->all();
    }

    private static function correlationKey(AuditRecord $record, int|string|null $orderId): ?string
    {
        $raw = $record->getRawOriginal('created_at');
        if ($orderId === null || $record->actor_id === null || !$record->request_id || !is_string($raw)) {
            return null;
        }

        return json_encode([$record->request_id, (string) $record->actor_id, (string) $orderId, $record->source, $raw], JSON_THROW_ON_ERROR);
    }

    public static function timeBasis(AuditRecord $record): string
    {
        if (is_string($record->after['occurred_at_utc'] ?? null)) {
            return 'explicit_utc';
        }
        // PR #373 was deployed 2026-09-19; use the next UTC day as a
        // conservative cutoff. ShipmentService writes TIMESTAMP in UTC.
        // Other historical writers used mixed connection timezones; do not guess.
        if ($record->entity_type === 'App\\Modules\\Logistics\\Infrastructure\\Models\\Shipment'
            && is_numeric($record->audit_epoch)
            && (int) $record->audit_epoch >= strtotime('2026-09-20T00:00:00Z')
            && in_array($record->action, [
                'shipment.fulfillment_draft_saved', 'shipment.marked_shipped',
                'shipment.tracking_updated', 'shipment.exception_marked',
                'shipment.exception_resolved', 'shipment.exception_paused',
                'logistics.review_requested', 'logistics.review_decided',
                'shipment.reshipped', 'shipment.user_contact_recorded',
                'order.cancelled_from_exception', 'shipment.completed', 'shipment.reopened',
            ], true)) {
            return 'verified_utc_writer';
        }

        return 'legacy_unverified';
    }

    public static function auditTime(AuditRecord $record): ?string
    {
        return match (self::timeBasis($record)) {
            'explicit_utc' => $record->after['occurred_at_utc'],
            'verified_utc_writer' => CarbonImmutable::createFromTimestampUTC((int) $record->audit_epoch)->toIso8601String(),
            default => $record->created_at?->toIso8601String(),
        };
    }
}
