<?php

namespace App\Modules\Backup\Application;

use App\Modules\Orders\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Narrow, explicit archive policies. Never generic DELETE-by-age. */
final class DataLifecycleService
{
    public function __construct(private readonly DataLifecycleArchiveStore $store) {}

    public function preview(string $table, int $limit = 500): array
    {
        if (! in_array($table, DataLifecycleArchiveStore::TABLES, true) || $limit < 1 || $limit > 500) {
            throw new RuntimeException('Invalid lifecycle policy or batch size.');
        }
        $days = max(1, (int) config('data_lifecycle.retention.'.$table));
        $cutoff = CarbonImmutable::now()->subDays($days)->startOfDay()->toDateTimeString();
        $rows = match ($table) {
            'audit_records' => $this->auditRows($cutoff, $limit),
            'sync_run_items' => $this->syncRows($cutoff, $limit),
            default => $this->duplicateRows($table, $cutoff, $limit),
        };

        return ['table' => $table, 'cutoff' => $cutoff, 'count' => count($rows),
            'token' => $this->store->digest($rows), 'rows' => $rows];
    }

    private function auditRows(string $cutoff, int $limit): array
    {
        // Only automatic Woo inbound UPDATE snapshots. Keep the latest online;
        // every original snapshot is archived, including genuine changes.
        return DB::table('audit_records as a')->whereNull('a.actor_id')
            ->where(function ($query): void {
                // Laravel console bootstraps a synthetic Symfony request. Historical
                // actorless Woo jobs therefore have a non-null agent and loopback IP.
                // Keep all browser/non-loopback records online; never infer that
                // a record is automatic from the agent alone.
                $query->where(function ($noRequest): void {
                    $noRequest->whereNull('a.user_agent')
                        ->where(fn ($ip) => $ip->whereNull('a.ip_address')->orWhereIn('a.ip_address', ['127.0.0.1', '::1']));
                })->orWhere(function ($console): void {
                    $console->where('a.user_agent', 'Symfony')
                        ->whereIn('a.ip_address', ['127.0.0.1', '::1']);
                });
            })
            ->where('a.action', 'order.inbound_updated')->where('a.source', 'woocommerce:inbound')
            ->where('a.reason', 'woocommerce_inbound')->where('a.entity_type', Order::class)
            ->whereNotNull('a.entity_id')->where('a.created_at', '<', $cutoff)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('audit_records as newer')
                ->whereColumn('newer.entity_type', 'a.entity_type')->whereColumn('newer.entity_id', 'a.entity_id')
                ->where('newer.action', 'order.inbound_updated')->where('newer.source', 'woocommerce:inbound')
                ->whereNull('newer.actor_id')->whereColumn('newer.id', '>', 'a.id'))
            ->select('a.*')->orderBy('a.id')->limit($limit)->get()
            ->filter(fn ($row) => ctype_digit((string) $row->entity_id) && (int) $row->entity_id > 0)
            ->map(fn ($row) => (array) $row)->values()->all();
    }

    private function syncRows(string $cutoff, int $limit): array
    {
        // Run summaries, staff runs, all failed/active attempts and recent
        // operational evidence remain online. Historic successful automated
        // Woo/accounting items are recoverable by their original run ID.
        return DB::table('sync_run_items as i')->join('sync_runs as r', 'r.id', '=', 'i.sync_run_id')
            ->whereNull('r.initiated_by')->whereIn('r.status', ['completed', 'partial'])
            ->whereNotNull('r.completed_at')->where('r.completed_at', '<', $cutoff)
            ->where('i.status', 'succeeded')->whereNull('i.error_code')->whereNull('i.error_message')
            ->whereIn('i.operation', ['woocommerce.order_inbound', 'finance.accounting_continuous_delta'])
            ->whereNotNull('i.completed_at')->where('i.completed_at', '<', $cutoff)
            ->select('i.*')->orderBy('i.id')->limit($limit)->get()->map(fn ($row) => (array) $row)->all();
    }

    private function duplicateRows(string $table, string $cutoff, int $limit): array
    {
        $stock = $table === 'warehouse_stock_read_events';
        $time = $stock ? 'occurred_at' : 'checked_at';
        $fields = $stock
            ? ['warehouse_id', 'provider_sku', 'product_id', 'event_type', 'status', 'raw_quantity', 'reference_quantity', 'source']
            : ['order_id', 'dispatch_attempt_id', 'provider_order_id', 'provider_status', 'state', 'reason_code'];
        $query = DB::table($table);
        $failureDays = [];
        if ($stock) {
            // Keep the entire warehouse/day when a source or mirror failed.
            foreach (DB::table($table)->where(fn ($q) => $q->where('event_type', 'source_read_failed')
                ->orWhere(fn ($q) => $q->where('event_type', 'erp_mirror_result')->where('status', '<>', 'synced')))
                ->get(['warehouse_id', 'occurred_at']) as $row) {
                $failureDays[$row->warehouse_id.':'.substr((string) $row->occurred_at, 0, 10)] = true;
            }
            $query->where('event_type', 'source_read')->orderBy('warehouse_id')->orderBy('provider_sku');
        } else {
            $query->orderBy('order_id')->orderBy('dispatch_attempt_id');
        }
        $query->orderBy('id');
        $fingerprint = static fn (array $r): array => [...array_map(fn ($f) => $r[$f], $fields), substr((string) $r[$time], 0, 10)];
        $older = null;
        $prior = null;
        $current = null;
        $result = [];
        foreach ($query->cursor() as $object) {
            $next = (array) $object;
            if ($prior && $current
                && $current[$time] < $cutoff && $current['created_at'] < $cutoff
                && $fingerprint($prior) === $fingerprint($current)
                && $fingerprint($current) === $fingerprint($next)
                && ($stock || ($older && $fingerprint($older) === $fingerprint($current)))) {
                $eligible = $stock
                    ? $current['status'] === 'read_success' && $current['product_id'] !== null
                        && $current['provider_sku'] !== null && $current['source'] === 'sync'
                        && ! isset($failureDays[$current['warehouse_id'].':'.substr($current[$time], 0, 10)])
                    : $current['dispatch_attempt_id'] !== null && filled($current['provider_order_id'])
                        && in_array($current['state'], ['confirmed', 'warehouse_awaiting', 'provider_shipped', 'cancelled'], true)
                        && $current['provider_status'] !== null
                        && (int) $current['observation_count'] === 1 && $current['last_observed_at'] === null;
                if ($eligible) {
                    $result[] = $current;
                    if (count($result) >= $limit) {
                        break;
                    }
                }
            }
            $older = $prior;
            $prior = $current;
            $current = $next;
        }

        return $result;
    }

    public function apply(string $table, string $expected, int $limit = 500): array
    {
        if (! config('data_lifecycle.apply_enabled') || ! preg_match('/^[a-f0-9]{64}$/D', $expected)) {
            throw new RuntimeException('Lifecycle apply is disabled or lacks exact preview authorization.');
        }
        $root = $this->store->root(true);
        if (! $root) {
            throw new RuntimeException('Archive directory unavailable.');
        }
        $lock = fopen($root.'/.maintenance.lock', 'c');
        if (! is_resource($lock)) {
            throw new RuntimeException('Cannot open lifecycle lock.');
        }
        chmod($root.'/.maintenance.lock', 0600);
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Lifecycle maintenance already running.');
            }

            return DB::transaction(function () use ($table, $expected, $limit): array {
                $plan = $this->preview($table, $limit);
                if (! hash_equals($expected, $plan['token'])) {
                    throw new RuntimeException('Preview changed; no deletion.');
                }
                if ($plan['count'] === 0) {
                    return ['table' => $table, 'archived' => 0];
                }
                $rows = $plan['rows'];
                $ids = array_column($rows, 'id');
                $actual = DB::table($table)->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
                foreach ($rows as $row) {
                    if (! $actual->has($row['id']) || (array) $actual[$row['id']] !== $row) {
                        throw new RuntimeException('Archive source changed; no deletion.');
                    }
                }
                $groups = [];
                foreach ($rows as $row) {
                    $scope = match ($table) {
                        'audit_records' => (string) $row['entity_id'],
                        'sync_run_items' => (string) $row['sync_run_id'],
                        default => 'global',
                    };
                    $groups[$scope][] = $row;
                }
                foreach ($groups as $scope => $group) {
                    $digest = $this->store->put($table, (string) $scope, $group);
                    DB::table('data_lifecycle_archive_batches')->insertOrIgnore([
                        'table_name' => $table, 'scope' => (string) $scope, 'digest' => $digest,
                        'row_count' => count($group),
                        'order_ids' => $table === 'sync_run_items'
                            ? json_encode(array_values(array_unique(array_map('intval', array_filter(array_column($group, 'order_id'))))), JSON_THROW_ON_ERROR)
                            : null,
                        'created_at' => now(),
                    ]);
                }
                // This is the only explicit archival exception to online
                // immutability: original bytes are verified in two archives.
                // Staff/security/finance audit and all protected tables are excluded.
                $deleted = DB::table($table)->whereIn('id', $ids)->delete();
                if ($deleted !== count($ids)) {
                    throw new RuntimeException('Archive/delete count mismatch.');
                }

                return ['table' => $table, 'archived' => $deleted];
            });
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Recovery rehearsal only; never restore directly into production. */
    public function restoreToIsolatedDatabase(string $table, string $scope): int
    {
        if (! app()->environment(['local', 'testing']) || DB::connection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Restore requires an isolated SQLite recovery environment.');
        }
        $rows = $this->store->readScope($table, $scope);

        return DB::transaction(function () use ($table, $rows): int {
            $inserted = 0;
            foreach ($rows as $row) {
                $current = DB::table($table)->where('id', $row['id'])->first();
                if ($current) {
                    if ((array) $current !== $row) {
                        throw new RuntimeException('Existing archive identity conflicts.');
                    }

                    continue;
                }
                DB::table($table)->insert($row);
                $inserted++;
            }

            return $inserted;
        });
    }
}
