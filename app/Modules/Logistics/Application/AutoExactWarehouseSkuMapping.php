<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Infrastructure\Models\InventorySyncBatch;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductSkuAlias;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Call only after a complete, validated provider catalog/stock read in an authorized apply flow. */
final class AutoExactWarehouseSkuMapping
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function enabled(Warehouse $warehouse): bool
    {
        return config('warehouse_final_sku.require_verified_mapping')
            && config('warehouse_final_sku.auto_exact_mapping_enabled')
            && $warehouse->is_active
            && in_array((string) $warehouse->code, (array) config('warehouse_master.fulfillment_codes'), true)
            && $warehouse->code !== 'FACTORY';
    }

    /** Preview only: exact canonical identity, without creating or changing any mapping. */
    public function candidate(Warehouse $warehouse, string $raw, bool $lock = false): ?Product
    {
        $sku = trim($raw);
        if (! $this->enabled($warehouse) || $sku === '' || strlen($sku) > 128 || strcasecmp($sku, 'gift') === 0) {
            return null;
        }
        $key = mb_strtoupper($sku);
        $query = Product::query()->whereRaw('UPPER(TRIM(sku)) = ?', [$key]);
        $products = ($lock ? $query->lockForUpdate() : $query)->get();
        if ($products->count() !== 1 || mb_strtoupper(trim((string) $products->first()->sku)) !== $key) {
            return null;
        }
        $product = $products->first();
        if (ProductWarehouseSku::query()->where('warehouse_id', $warehouse->id)
            ->where(fn ($q) => $q->where('product_id', $product->id)
                ->orWhereRaw('UPPER(TRIM(sku)) = ?', [$key]))->exists()
            || ProductSkuAlias::query()->whereRaw('UPPER(TRIM(alias_sku)) = ?', [$key])
                ->where('product_id', '!=', $product->id)->exists()
            || Product::query()->whereRaw('UPPER(TRIM(label_sku)) = ?', [$key])
                ->where('id', '!=', $product->id)->exists()) {
            return null;
        }

        return $product;
    }

    /** Complete validated provider evidence, cached solely for new-product identity matching.
     * It is NOT a source of physical inventory or permission to dispatch.
     * A cache miss or expiry is handled by the next existing warehouse sync.
     */
    public function observe(Warehouse $warehouse, array $physicalSkus, string $evidence): int
    {
        if (! $this->enabled($warehouse)) {
            return 0;
        }
        $created = $this->reconcile($warehouse, $physicalSkus, $evidence);
        try {
            Cache::put('warehouse:auto-exact-catalog:v1:'.$warehouse->id,
                ['code' => $warehouse->code, 'skus' => $physicalSkus, 'evidence' => $evidence], now()->addHours(24));
        } catch (\Throwable $e) {
            Log::warning('warehouse.auto_exact_catalog_cache_failed', ['warehouse_id' => $warehouse->id, 'exception' => get_class($e)]);
        }

        return $created;
    }

    /** Invoked after product creation commits; no provider network call and no stock writes. */
    public function reconcileKnownProduct(int $productId): void
    {
        if (! config('warehouse_final_sku.auto_exact_mapping_enabled') || ! config('warehouse_final_sku.require_verified_mapping')) {
            return;
        }
        $product = Product::query()->find($productId);
        if (! $product || ! filled($product->sku)) {
            return;
        }
        foreach (Warehouse::query()->where('is_active', true)->whereIn('code', (array) config('warehouse_master.fulfillment_codes'))->get() as $warehouse) {
            if (! $this->enabled($warehouse)) {
                continue;
            }
            try {
                if (in_array($warehouse->code, ['US-AMZ', 'TINGON'], true)) {
                    $this->reconcileConfirmedManualSource($warehouse, $product);
                }
                $cached = Cache::get('warehouse:auto-exact-catalog:v1:'.$warehouse->id);
                if (! is_array($cached) || ($cached['code'] ?? null) !== $warehouse->code || ! is_array($cached['skus'] ?? null)) {
                    continue;
                }
                $matches = array_values(array_filter($cached['skus'], fn ($sku) => is_string($sku) && strcasecmp(trim($sku), trim((string) $product->sku)) === 0));
                if (count($matches) === 1) {
                    $this->reconcile($warehouse, $matches, (string) $cached['evidence']);
                }
            } catch (\Throwable $e) {
                Log::warning('warehouse.auto_exact_new_product_pending', ['warehouse_id' => $warehouse->id,
                    'product_id' => $productId, 'exception' => get_class($e)]);
            }
        }
    }

    /** Recent, employee-confirmed source file; skipped but structurally valid unknown-SKU
     * rows are identity evidence only. Never replay a stock quantity or use an unconfirmed file.
     */
    private function reconcileConfirmedManualSource(Warehouse $warehouse, Product $product): void
    {
        $batch = InventorySyncBatch::query()->where('warehouse_id', $warehouse->id)
            ->where('status', 'confirmed')->whereNotNull('confirmer_user_id')
            ->whereIn('source_type', ['paste', 'csv', 'xlsx'])
            ->where('confirmed_at', '>=', now()->subHours(24))
            ->orderByDesc('confirmed_at')->orderByDesc('id')->first();
        if (! $batch) {
            return;
        }
        $rows = $batch->rows()->whereRaw('UPPER(TRIM(raw_sku)) = ?', [mb_strtoupper(trim((string) $product->sku))])->get();
        $skus = $rows->pluck('raw_sku')->unique()->values();
        if ($skus->count() !== 1 || $rows->contains(fn ($row) => $row->product_id !== null
            || $row->quantity === null || $row->quantity < 0
            || ! in_array($row->stock_status, ['sellable', 'defective'], true)
            || $row->validation_message !== 'SKU '.$row->raw_sku.' 在产品主数据中不存在')) {
            return;
        }
        $this->reconcile($warehouse, [(string) $skus->first()], 'Authorized confirmed warehouse source #'.$batch->id.'; previously unmatched SKU; identity only');
    }

    /** @param list<string> $physicalSkus */
    public function reconcile(Warehouse $warehouse, array $physicalSkus, string $evidence, ?Authenticatable $actor = null): int
    {
        if (! $this->enabled($warehouse)) {
            return 0;
        }

        $groups = [];
        foreach ($physicalSkus as $raw) {
            $sku = trim($raw);
            if ($sku === '' || strlen($sku) > 128 || strcasecmp($sku, 'gift') === 0) {
                continue;
            }
            $groups[mb_strtoupper($sku)][] = $sku;
        }

        return DB::transaction(function () use ($warehouse, $groups, $evidence, $actor): int {
            $locked = Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            if (! $locked->is_active || $locked->code !== $warehouse->code) {
                return 0;
            }
            $created = 0;
            foreach ($groups as $key => $skus) {
                if (count($skus) !== 1) {
                    continue;
                }
                $sku = $skus[0];
                $product = $this->candidate($locked, $sku, true);
                if (! $product) {
                    continue;
                }
                $mapping = ProductWarehouseSku::query()->create([
                    'product_id' => $product->id, 'warehouse_id' => $locked->id,
                    'sku' => $sku, 'is_active' => true, 'verified_at' => now(),
                    'verified_by' => $actor?->getAuthIdentifier(), 'verification_note' => mb_substr($evidence, 0, 500),
                ]);
                DB::table('warehouse_inventory')->where('warehouse_id', $locked->id)
                    ->where('product_id', $product->id)->update(['provider_stock_state' => 'identity_invalidated']);
                $this->audit->record($actor ? AuditActor::user($actor, AuditSource::InternalSystem) : AuditActor::system(AuditSource::InternalSystem),
                    'product.warehouse_sku_verified', Product::class, $product->id,
                    before: null, after: ['warehouse_id' => $locked->id, 'warehouse_code' => $locked->code,
                        'sku' => $mapping->sku, 'is_active' => true,
                        'verified_at' => $mapping->verified_at->toIso8601String()],
                    reason: 'auto_exact_warehouse_catalog_sku');
                $created++;
            }

            return $created;
        });
    }
}
