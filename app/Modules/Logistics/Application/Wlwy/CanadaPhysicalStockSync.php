<?php

namespace App\Modules\Logistics\Application\Wlwy;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use App\Modules\Logistics\Application\AutoExactWarehouseSkuMapping;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Logistics\Infrastructure\Wlwy\CanadaReadGateway;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Complete CA02 stock read; isolated identity failures, no inferred mappings. */
final class CanadaPhysicalStockSync
{
    public function __construct(private readonly CanadaReadGateway $gateway) {}

    public function run(bool $apply = false): array
    {
        if ($apply && ! config('wlwy.ca_inventory_apply_enabled')) {
            throw new RuntimeException('CA_APPLY_DISABLED');
        }
        $lock = Cache::lock('wlwy:ca:physical-stock', 600);
        if (! $lock->get()) {
            throw new RuntimeException('CA_SYNC_ALREADY_RUNNING');
        }
        $warehouse = null;
        try {
            $warehouse = Warehouse::query()->where('code', 'CA')->where('is_active', true)->firstOrFail();
            $connection = WarehouseOpenApiConnection::query()->where('warehouse_id', $warehouse->id)->where('provider', 'wlwy')->firstOrFail();
            $customer = trim((string) config('wlwy.ca_customer_code'));
            if ($customer === '') {
                throw new RuntimeException('CA_CUSTOMER_NOT_CONFIGURED');
            }
            $rows = $this->fetch($connection, $customer);

            $catalog = [];
            if ($apply && app(AutoExactWarehouseSkuMapping::class)->enabled($warehouse)) {
                try {
                    $catalog = $this->catalogOnly($warehouse, $connection, $customer, $rows);
                } catch (\Throwable $e) {
                    // A separate product-catalog failure must never stop verified physical stock.
                    Log::warning('wlwy.ca.auto_exact_catalog_pending', ['warehouse_id' => $warehouse->id,
                        'exception' => get_class($e)]);
                }
            }

            return UsNyStockClock::utc(fn () => DB::transaction(fn () => $this->reconcile($warehouse, $rows, $apply, $catalog), 3));
        } catch (\Throwable $e) {
            if ($apply && $warehouse) {
                \App\Modules\Inventory\Application\ExternalWarehouseInventoryPolicy::markReadFailure((int) $warehouse->id);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    private function number(mixed $v): int
    {
        if ((! is_int($v) && ! is_string($v)) || ! preg_match('/^[0-9]{1,9}$/D', (string) $v)) {
            throw new RuntimeException('CA_INVALID_QUANTITY');
        }

        return (int) $v;
    }

    private function fetch(WarehouseOpenApiConnection $connection, string $customer): array
    {
        $all = [];
        $seen = [];
        $total = null;
        for ($page = 1; $page <= 1000; $page++) {
            $data = $this->gateway->read($connection, 'fu.wms.inventory.get', [
                'customer_code' => $customer, 'warehouse_code' => 'CA02', 'page_no' => $page, 'page_size' => 50,
            ]);
            $count = $this->number($data['total'] ?? null);
            $pageRows = $data['inventorylist'] ?? null;
            if ($this->number($data['page_no'] ?? null) !== $page || $this->number($data['page_size'] ?? null) !== 50
                || ($total !== null && $total !== $count) || ! is_array($pageRows) || ! array_is_list($pageRows)
                || count($pageRows) !== min(50, max(0, $count - ($page - 1) * 50))) {
                throw new RuntimeException('CA_INCOMPLETE_PAGINATION');
            }
            $total = $count;
            foreach ($pageRows as $row) {
                if (! is_array($row) || ($row['warehouse_code'] ?? null) !== 'CA02'
                    || ($row['customer_code'] ?? null) !== $customer || ! is_string($row['sku_code'] ?? null)
                    || trim($row['sku_code']) === '' || empty($row['sku_id']) || empty($row['stock_quality'])) {
                    throw new RuntimeException('CA_INVENTORY_SCOPE_INVALID');
                }
                $identity = json_encode([$row['sku_id'], $row['batch_no'] ?? '', $row['stock_quality']], JSON_THROW_ON_ERROR);
                if (isset($seen[$identity])) {
                    throw new RuntimeException('CA_DUPLICATE_INVENTORY_ROW');
                }
                $seen[$identity] = true;
                $physical = $this->number($row['warehouse_stock'] ?? null);
                $available = $this->number($row['available_stock'] ?? null);
                if ($available > $physical) {
                    throw new RuntimeException('CA_AVAILABLE_EXCEEDS_PHYSICAL');
                }
                $all[] = ['sku' => trim($row['sku_code']), 'sku_id' => (string) $row['sku_id'],
                    'physical' => $row['stock_quality'] === 'G' ? $physical : 0,
                    'available' => $row['stock_quality'] === 'G' ? $available : 0,
                    'non_good' => $row['stock_quality'] === 'G' ? 0 : $physical];
            }
            if (count($all) === $total) {
                if ($all === []) {
                    throw new RuntimeException('CA_EMPTY_SNAPSHOT_REQUIRES_REVIEW');
                }

                return $all;
            }
        }
        throw new RuntimeException('CA_PAGINATION_LIMIT');
    }

    /** The verified provider supports exact 50-SKU queries, not an unfiltered catalog.
     * Newest products get priority, with a rotating bounded historical pass.
     * Customer catalog evidence establishes identity only, not warehouse stock.
     */
    private function catalogOnly(Warehouse $warehouse, WarehouseOpenApiConnection $connection, string $customer, array $rows): array
    {
        $stockKeys = array_values(array_unique(array_map(fn ($r) => mb_strtoupper($r['sku']), $rows)));
        $base = Product::query()->whereNotNull('sku')->whereRaw("TRIM(sku) <> ''")
            ->whereRaw("UPPER(TRIM(sku)) <> 'GIFT'")
            ->whereDoesntHave('warehouseSkus', fn ($q) => $q->where('warehouse_id', $warehouse->id))
            ->whereNotIn(DB::raw('UPPER(TRIM(sku))'), $stockKeys);
        $cursorKey = 'wlwy:ca:auto-exact-catalog-cursor:v1:'.$warehouse->id;
        $cursor = (int) Cache::get($cursorKey, 0);
        $newest = (clone $base)->orderByDesc('id')->limit(50)->get(['id', 'sku']);
        $older = (clone $base)->where('id', '>', $cursor)->orderBy('id')->limit(100)->get(['id', 'sku']);
        $requested = $newest->concat($older)->unique('id')->pluck('sku')->map(fn ($sku) => trim((string) $sku))
            ->filter(fn ($sku) => strlen($sku) <= 128)->unique(fn ($sku) => mb_strtoupper($sku))->values()->all();
        $found = [];
        foreach (array_chunk($requested, 50) as $chunk) {
            $allowed = array_fill_keys(array_map('mb_strtoupper', $chunk), true);
            $result = $this->gateway->read($connection, 'fu.wms.sku.getlist', ['lstsku' => $chunk]);
            $list = $result['skulist'] ?? null;
            if (! is_array($list) || ! array_is_list($list)) {
                throw new RuntimeException('CA_CATALOG_RESPONSE_INVALID');
            }
            foreach ($list as $row) {
                $sku = is_array($row) && is_string($row['sku_code'] ?? null) ? trim($row['sku_code']) : '';
                if ($sku === '' || ! isset($allowed[mb_strtoupper($sku)])
                    || ($row['customer_code'] ?? null) !== $customer || empty($row['sku_id'])) {
                    throw new RuntimeException('CA_CATALOG_SCOPE_INVALID');
                }
                $found[] = ['sku' => $sku, 'id' => (string) $row['sku_id']];
            }
        }
        Cache::put($cursorKey, $older->count() < 100 ? 0 : (int) $older->last()->id, now()->addDays(30));
        $stockIds = array_fill_keys(array_column($rows, 'sku_id'), true);
        $ids = array_count_values(array_column($found, 'id'));
        $keys = array_count_values(array_map(fn ($r) => mb_strtoupper($r['sku']), $found));

        return array_values(array_map(fn ($r) => $r['sku'], array_filter($found,
            fn ($r) => ! isset($stockIds[$r['id']]) && $ids[$r['id']] === 1 && $keys[mb_strtoupper($r['sku'])] === 1)));
    }

    private function reconcile(Warehouse $warehouse, array $rows, bool $apply, array $catalog = []): array
    {
        Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
        $resolver = app(WarehouseFinalSkuResolver::class);
        $groups = collect($rows)->groupBy(fn ($r) => mb_strtolower($r['sku']));
        if ($apply) {
            $native = $groups->flatMap(fn ($group) => $group->pluck('sku_id')->unique()->count() === 1
                ? $group->pluck('sku')->unique()->values()->all() : [])->values()->all();
            $matcher = app(AutoExactWarehouseSkuMapping::class);
            $matcher->observe($warehouse, $native, 'Complete signed CA02 customer stock read at '.now()->toIso8601String());
            $matcher->reconcile($warehouse, $catalog, 'CA02 signed customer exact SKU catalog query at '.now()->toIso8601String().'; identity only');
        }
        $plan = [];
        $quarantine = [];
        foreach ($groups as $key => $group) {
            $identity = $resolver->identityForWarehouse((int) $warehouse->id, (string) $group->first()['sku'], true);
            $pid = (int) ($identity['product_id'] ?? 0);
            $p = $group->sum('physical');
            $a = $group->sum('available');
            if ($pid <= 0 || $group->pluck('sku_id')->unique()->count() !== 1
                || $group->pluck('sku')->unique()->count() !== 1) {
                $quarantine[] = ['sku' => $group->first()['sku'], 'physical' => $p, 'available' => $a];

                continue;
            }
            $stock = WarehouseInventory::withTrashed()->where('warehouse_id', $warehouse->id)
                ->where('product_id', $pid)->lockForUpdate()->first();
            if ($stock?->trashed()) {
                $quarantine[] = ['sku' => $group->first()['sku'], 'physical' => $p, 'available' => $a];

                continue;
            }
            $plan[$pid] = [$stock, $p, $a, $group->first()['sku']];
        }
        $verified = [];
        foreach ($plan as $pid => [$stock, $physical, $available, $sku]) {
            $verified[] = ['sku' => $sku, 'physical' => $physical, 'available' => $available];
            if (! $apply) {
                continue;
            }
            $before = (int) ($stock?->quantity_on_hand ?? 0);
            $reserved = (int) ($stock?->quantity_reserved ?? 0);
            $stock ??= new WarehouseInventory(['warehouse_id' => $warehouse->id, 'product_id' => $pid, 'quantity_reserved' => 0]);
            $changed = ! $stock->exists || $before !== $physical || $stock->provider_available_quantity !== $available;
            $stock->forceFill(['quantity_on_hand' => $physical, 'provider_available_quantity' => $available,
                'provider_stock_synced_at' => now(), 'provider_stock_state' => 'verified'])->save();
            if ($changed) {
                DB::table('inventory_adjustments')->insert([
                    'warehouse_id' => $warehouse->id, 'product_id' => $pid, 'warehouse_inventory_id' => $stock->id,
                    'quantity_before' => $before, 'quantity_after' => $physical, 'reserved_before' => $reserved,
                    'reserved_after' => $reserved, 'actor_user_id' => null, 'reason' => 'CA02 signed physical stock',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        if ($apply) {
            WarehouseInventory::query()->where('warehouse_id', $warehouse->id)
                ->whereNotIn('product_id', array_keys($plan))->toBase()->update(['provider_stock_state' => 'identity_invalidated']);
        }

        return ['warehouse' => 'CA02', 'mode' => $apply ? 'apply' : 'dry_run', 'rows' => count($rows),
            'verified' => $verified, 'quarantine' => $quarantine, 'non_good' => array_sum(array_column($rows, 'non_good'))];
    }
}
