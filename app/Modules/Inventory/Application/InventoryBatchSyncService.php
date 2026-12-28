<?php

namespace App\Modules\Inventory\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Application\Contracts\InventoryBatchSyncRepository;
use App\Modules\Inventory\Application\Sync\NormalizedRow;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\AutoExactWarehouseSkuMapping;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Products\Application\SkuIdentityResolver;
use App\Modules\Products\Application\SkuResolveResult;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class InventoryBatchSyncService
{
    public function __construct(
        private readonly InventoryBatchSyncRepository $sync,
        private readonly SkuIdentityResolver $resolver,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Validate rows against Product Master and warehouse, return preview data.
     * Does NOT persist any inventory mutation; creates a batch record in 'preview' status.
     *
     * @param NormalizedRow[] $rows
     */
    public function preview(
        Model $warehouse,
        array $rows,
        string $sourceType,
        string $syncMode,
        ?string $originalFilename,
        ?string $stockCountAt,
        ?Authenticatable $actor,
    ): Model {
        // MorePlus warehouse is provider-authoritative: imported spreadsheets
        // are not a permitted stock writer for US-LA.
        abort_if(ExternalWarehouseInventoryPolicy::owns((string)$warehouse->code), 422,
            '海外仓库存由供应商 API 提供，请使用仓库页面的同步仓库库存按钮。');
        $checksum = hash('sha256', serialize(array_map(fn ($r) => [$r->sku, $r->quantity, $r->stockStatus, $r->stockCountAt, $r->putawayDate], $rows)));

        return DB::transaction(function () use ($warehouse, $rows, $sourceType, $syncMode, $originalFilename, $stockCountAt, $checksum, $actor): Model {
            $batch = $this->sync->createBatch([
                'warehouse_id'      => $warehouse->getKey(),
                'source_type'       => $sourceType,
                'sync_mode'         => $syncMode,
                'original_filename' => $originalFilename,
                'checksum'          => $checksum,
                'stock_count_at'    => $stockCountAt,
                'status'            => 'preview',
                'creator_user_id'   => $actor?->getAuthIdentifier(),
            ]);

            $resolveMap = $this->buildResolveMap(array_filter(array_map(fn ($r) => $r->sku, $rows)), $warehouse);
            $autoCandidates = [];
            if ($warehouse instanceof Warehouse && $this->manualCatalogSource($warehouse, $sourceType) && $actor) {
                $matcher = app(AutoExactWarehouseSkuMapping::class);
                $groups = collect($rows)->filter(fn ($row) => $row->sku !== null && $row->sku !== '')
                    ->groupBy(fn ($row) => mb_strtoupper(trim((string) $row->sku)));
                foreach ($groups as $group) {
                    $raw = $group->pluck('sku')->unique()->values();
                    if ($raw->count() !== 1) {
                        continue;
                    }
                    $sku = (string) $raw->first();
                    if (($resolveMap[$sku] ?? null)?->isResolved()) {
                        continue;
                    }
                    $product = $matcher->candidate($warehouse, $sku);
                    if ($product) {
                        $resolveMap[$sku] = SkuResolveResult::canonical($product);
                        $autoCandidates[$sku] = true;
                    }
                }
            }
            $stats = ['total' => 0, 'unique_skus' => [], 'sku_counts' => [], 'sellable' => 0, 'defective' => 0, 'unmatched' => 0, 'warnings' => 0, 'errors' => 0];
            $matchedProductIds = [];

            foreach ($rows as $row) {
                $stats['total']++;
                $resolveResult = $row->sku !== null ? ($resolveMap[$row->sku] ?? null) : null;
                [$valStatus, $valMessage, $productId, $canonicalSku] = $this->validateRowWithResult($row, $resolveResult, $warehouse);
                if ($valStatus !== 'error' && isset($autoCandidates[$row->sku])) {
                    $valStatus = 'warning';
                    $valMessage = '仓库 SKU 与 ERP 主档完全一致，确认导入时自动建立映射。';
                }
                if ($valStatus === 'error') $stats['errors']++;
                if ($row->sku !== null) {
                    // Canonical identity key for deduplication: use resolved product id when known
                    $dedupeKey = $productId !== null ? "pid:{$productId}" : "raw:{$row->sku}";
                    $stats['unique_skus'][$dedupeKey] = true;
                    $stats['sku_counts'][$dedupeKey] = ($stats['sku_counts'][$dedupeKey] ?? 0) + 1;
                }
                if ($valStatus === 'warning') $stats['warnings']++;
                if ($valStatus !== 'error' && $productId !== null) {
                    $matchedProductIds[$productId] = true;
                    if ($row->stockStatus === 'sellable') $stats['sellable'] += ($row->quantity ?? 0);
                    if ($row->stockStatus === 'defective') $stats['defective'] += ($row->quantity ?? 0);
                }
                if ($productId === null && $row->sku !== null) $stats['unmatched']++;

                $this->sync->createRow([
                    'sync_batch_id'       => $batch->getKey(),
                    'source_row_no'       => $row->sourceRowNo,
                    'raw_sku'             => $row->sku,
                    'raw_product_name'    => $row->rawProductName,
                    'raw_warehouse_name'  => $row->rawWarehouseName,
                    'raw_stock_status'    => $row->rawStockStatus,
                    'raw_stock_count_date'=> $row->rawStockCountDate,
                    'raw_putaway_date'    => $row->rawPutawayDate,
                    'raw_quantity'        => $row->rawQuantity ?? ($row->quantity === null ? null : (string) $row->quantity),
                    'raw_dimension'       => $row->rawDimension,
                    'raw_total_volume'    => $row->rawTotalVolume,
                    'sku'                 => $canonicalSku ?? $row->sku,
                    'stock_status'        => $row->stockStatus,
                    'stock_count_at'      => $row->stockCountAt,
                    'putaway_date'        => $row->putawayDate,
                    // Preserve invalid source evidence without inserting a negative value into MySQL UNSIGNED.
                    'quantity'            => $row->quantity !== null && $row->quantity >= 0 ? $row->quantity : null,
                    'product_id'          => $productId,
                    'validation_status'   => $valStatus,
                    'validation_message'  => $valMessage,
                ]);
            }

            $duplicateSkus = count(array_filter($stats['sku_counts'], fn (int $count): bool => $count > 1));
            $zeroedSkus = $syncMode === 'full'
                ? $this->sync->countPositiveInventoryExcluding($warehouse->getKey(), array_keys($matchedProductIds))
                : 0;

            $batch->update([
                'preview_total_rows'     => $stats['total'],
                'preview_unique_skus'    => count($stats['unique_skus']),
                'preview_sellable_qty'   => $stats['sellable'],
                'preview_defective_qty'  => $stats['defective'],
                'preview_unmatched_skus' => $stats['unmatched'],
                'preview_duplicate_skus' => $duplicateSkus,
                'preview_warning_rows'   => $stats['warnings'],
                'preview_zeroed_skus'    => $zeroedSkus,
                'preview_error_rows'     => $stats['errors'],
            ]);

            return $batch->load('rows');
        });
    }

    /**
     * Confirm an existing preview batch. Exactly-once: throws if already confirmed.
     */
    public function confirm(Model $batch, ?Authenticatable $actor): Model
    {
        return DB::transaction(function () use ($batch, $actor): Model {
            $batch = $this->sync->lockBatch($batch->getKey());
            if ($batch->status === 'confirmed') abort(422, '批次已确认，不可重复确认');
            // Full snapshots must remain strict: invalid source lines could otherwise
            // zero unrelated stock. Partial updates may skip invalid lines safely.
            if ($batch->sync_mode === 'full' && $batch->preview_error_rows > 0) {
                abort(422, '全量同步存在错误行，无法确认；请改用部分同步或修正数据');
            }
            $warehouse = $batch->warehouse;
            \App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->whereKey($warehouse->getKey())->lockForUpdate()->firstOrFail();
            abort_if(ExternalWarehouseInventoryPolicy::owns((string)$warehouse->code), 422,
                '海外仓库存不允许通过导入批次覆盖，请读取真实海外仓库存。');

            // Existing repository selection excludes validation errors and unresolved products.
            // Never confirm a batch that would write nothing.
            $rows = $this->sync->confirmedRows($batch);
            if ($rows->isEmpty()) {
                abort(422, '没有可导入的有效 SKU；已跳过错误行，库存未修改');
            }

            // Confirm the exact mapping again under the warehouse lock; never apply stale previews.
            if ($this->strictWarehouseIdentity($warehouse)) {
                if ($warehouse instanceof Warehouse && $this->manualCatalogSource($warehouse, (string) $batch->source_type) && $actor) {
                    $matcher = app(AutoExactWarehouseSkuMapping::class);
                    $resolver = app(WarehouseFinalSkuResolver::class);
                    $auto = $rows->filter(fn ($row) => $row->validation_message === '仓库 SKU 与 ERP 主档完全一致，确认导入时自动建立映射。');
                    $skus = [];
                    foreach ($auto as $row) {
                        $identity = $resolver->identityForWarehouse((int) $warehouse->id, (string) $row->raw_sku, true);
                        if (($identity['status'] ?? '') === 'resolved' && (int) $identity['product_id'] === (int) $row->product_id) {
                            continue;
                        }
                        $product = $matcher->candidate($warehouse, (string) $row->raw_sku, true);
                        abort_unless($product && (int) $product->id === (int) $row->product_id,
                            422, '仓库 SKU 候选已变化，请重新预览库存文件。');
                        $skus[] = (string) $row->raw_sku;
                    }
                    $matcher->reconcile($warehouse, array_values(array_unique($skus)),
                        'Authorized warehouse inventory confirmation batch #'.$batch->id, $actor);
                }
                $identities = $this->buildResolveMap($rows->pluck('raw_sku')->filter()->all(), $warehouse);
                foreach ($rows as $row) {
                    $identity = $identities[$row->raw_sku] ?? null;
                    abort_unless($identity?->isResolved() && (int) $identity->product->getKey() === (int) $row->product_id,
                        422, '仓库 SKU 映射已变化，请重新预览库存文件。');
                }
            }

            // Group valid rows by SKU → collect lots per SKU+status+putaway_date

            // Group: [productId => [status => [putawayDate => qty]]]
            $lots = [];
            foreach ($rows as $row) {
                $pid    = $row->product_id;
                $status = $row->stock_status ?? 'sellable';
                $pdate  = $row->putaway_date?->format('Y-m-d');
                $lots[$pid][$status][$pdate] = ($lots[$pid][$status][$pdate] ?? 0) + ($row->quantity ?? 0);
            }

            $touchedProductIds = array_keys($lots);

            if ($batch->sync_mode === 'full') {
                $this->sync->deleteAllLots($warehouse->getKey());
                $this->sync->zeroAbsentInventory($warehouse->getKey(), $touchedProductIds);
            } else {
                // Partial: replace lots for each touched SKU across all statuses
                $this->sync->deleteLotsForProducts($warehouse->getKey(), $touchedProductIds);
            }

            // Insert new lots and update warehouse_inventory
            foreach ($lots as $pid => $statusGroups) {
                foreach ($statusGroups as $status => $dateBuckets) {
                    foreach ($dateBuckets as $pdate => $qty) {
                        $this->sync->createLot([
                            'warehouse_id'  => $warehouse->getKey(),
                            'product_id'    => $pid,
                            'stock_status'  => $status,
                            // PHP converts null array keys to an empty string; MySQL DATE needs NULL.
                            'putaway_date'  => $pdate === '' ? null : $pdate,
                            'quantity'      => $qty,
                            'sync_batch_id' => $batch->getKey(),
                        ]);
                    }
                }

                // Aggregate sellable lots → update canonical warehouse_inventory
                $sellableQty = array_sum($lots[$pid]['sellable'] ?? []);
                // Earliest sellable putaway date
                $sellableDates = array_filter(array_keys($lots[$pid]['sellable'] ?? []), fn ($d) => $d !== null && $d !== '');
                $earliestPutaway = $sellableDates ? min($sellableDates) : null;

                $existing = $this->sync->findInventory($warehouse->getKey(), $pid);
                $reserved = $existing?->quantity_reserved ?? 0;

                $this->sync->upsertInventory($warehouse->getKey(), $pid, [
                    'quantity_on_hand' => $sellableQty,
                    'quantity_reserved'=> $reserved, // preserve
                    'inbound_at'       => $earliestPutaway,
                ]);
            }

            $batch->update([
                'status'           => 'confirmed',
                'confirmer_user_id'=> $actor?->getAuthIdentifier(),
                'confirmed_at'     => now(),
            ]);

            $this->audit->record(
                $actor ? AuditActor::user($actor, AuditSource::InternalSystem) : AuditActor::system(AuditSource::InternalSystem),
                'inventory.batch_sync_confirmed',
                $batch::class,
                $batch->getKey(),
                before: null,
                after: [
                    'warehouse_id'   => $warehouse->getKey(),
                    'sync_mode'      => $batch->sync_mode,
                    'source_type'    => $batch->source_type,
                    'sellable_qty'   => $batch->preview_sellable_qty,
                    'defective_qty'  => $batch->preview_defective_qty,
                    'unique_skus'    => $batch->preview_unique_skus,
                    'imported_rows'  => $rows->count(),
                    'skipped_rows'   => (int) $batch->preview_error_rows,
                ],
                reason: 'inventory_batch_sync_confirmed',
            );

            return $batch->fresh();
        });
    }

    public function batchHistory(Model $warehouse, int $perPage = 20): mixed
    {
        return $this->sync->history($warehouse->getKey(), $perPage);
    }

    public function batchDetail(int $batchId): Model
    {
        return $this->sync->detail($batchId);
    }

    // ──────────────────────────────────────────────────────────────
    /** @return array{0:string,1:string|null,2:int|null,3:string|null} [status, message, productId, canonicalSku] */
    private function validateRowWithResult(NormalizedRow $row, ?SkuResolveResult $result, Model $warehouse): array
    {
        if ($row->sku === null || $row->sku === '') {
            return ['error', 'SKU 不能为空', null, null];
        }
        if ($row->quantity === null) {
            return ['error', '数量无效', null, null];
        }
        if ($row->quantity < 0) {
            return ['error', '数量不能为负', null, null];
        }
        if ($row->stockStatus === null) {
            return ['error', "库存属性未知（原始值: {$row->rawStockStatus}），必须为 正品 或 次品", null, null];
        }
        if ($result === null || ! $result->isResolved()) {
            $this->resolver->observeUnmatched($row->sku, 'inventory_batch', null, $row->rawProductName);
            return ['error', "SKU {$row->sku} 在产品主数据中不存在", null, null];
        }
        return ['ok', null, (int) $result->product->getKey(), $result->canonicalSku];
    }

    /** Use exactly the batch writer's identity rules during a read-only factory preview. */
    public function matchesExpectedProduct(Model $warehouse, string $sku, int $productId): bool
    {
        $identity = $this->buildResolveMap([$sku], $warehouse)[$sku] ?? null;
        return $identity?->isResolved() && (int) $identity->product->getKey() === $productId;
    }

    /** API-authoritative warehouses must learn from their verified API, not a local workbook. */
    private function manualCatalogSource(Warehouse $warehouse, string $sourceType): bool
    {
        return in_array($warehouse->code, ['US-AMZ', 'TINGON'], true)
            && in_array($sourceType, ['paste', 'csv', 'xlsx'], true);
    }

    private function strictWarehouseIdentity(Model $warehouse): bool
    {
        return (bool) config('warehouse_final_sku.require_verified_mapping')
            && in_array(strtoupper((string) $warehouse->code), (array) config('warehouse_master.fulfillment_codes', []), true);
    }

    /** @return array<string, SkuResolveResult> raw_sku => resolve result */
    private function buildResolveMap(array $skus, Model $warehouse): array
    {
        $map = [];
        foreach (array_unique($skus) as $sku) {
            if ($this->strictWarehouseIdentity($warehouse)) {
                $identity = app(\App\Modules\Logistics\Application\WarehouseFinalSkuResolver::class)
                    ->identityForWarehouse((int) $warehouse->getKey(), (string) $sku, true);
                $product = ($identity['status'] ?? '') === 'resolved'
                    ? \App\Modules\Products\Infrastructure\Models\Product::query()->find($identity['product_id']) : null;
                $map[(string) $sku] = $product ? SkuResolveResult::alias($product) : SkuResolveResult::unmatched();
            } else {
                $map[(string) $sku] = $this->resolver->resolve((string) $sku);
            }
        }
        return $map;
    }
}
