<?php

namespace App\Modules\Products\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Application\InventoryStockStatus;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductTag;
use App\Modules\Sync\Application\SyncOutboxService;
use App\Modules\Sync\Infrastructure\Models\SyncOutbox;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProductTagsService
{
    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly SyncOutboxService $outbox,
    ) {}

    public function options(): array
    {
        return [
            'lifecycles' => ProductTagPolicy::LIFECYCLES,
            'supplyTypes' => ProductTagPolicy::SUPPLY_TYPES,
            'tags' => ProductTag::query()->orderBy('sequence')->orderBy('id')->get()->toArray(),
        ];
    }

    public function row(Product $product, array $stockRows, ?SyncOutbox $saleIntent = null): array
    {
        return [
            'id' => (int) $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'lifecycle_status' => $product->lifecycle_status,
            'supply_type' => $product->supply_type,
            'tag_ids' => $product->tags->modelKeys(),
            'tags' => $product->tags->map(fn (ProductTag $tag) => [
                'id' => (int) $tag->id, 'name' => $tag->name, 'color' => $tag->color,
                'sequence' => $tag->sequence, 'is_active' => $tag->is_active,
            ])->values()->all(),
            'stock_labels' => $this->stockLabels($stockRows),
            // Never report a remote sale state from a local lifecycle choice.
            'woo_sale_state' => $this->saleState($product, $saleIntent),
            'woo_sync_status' => $saleIntent?->status->value,
            'woo_checked_at' => $product->sale_sync_checked_at?->toIso8601String(),
        ];
    }

    public function detail(Product $product, array $stockRows): array
    {
        $product->loadMissing('tags');

        $intent = $this->saleIntents([$product])[(int) $product->id] ?? null;
        return ['product' => $this->row($product, $stockRows, $intent), ...$this->options()];
    }

    /** @param iterable<Product> $products */
    public function saleIntents(iterable $products): array
    {
        $pointers = [];
        foreach ($products as $product) {
            if ($product->sale_sync_outbox_id !== null) {
                $pointers[(int) $product->id] = (int) $product->sale_sync_outbox_id;
            }
        }
        if (!$pointers) return [];
        $rows = SyncOutbox::query()->whereIn('id', array_values($pointers))
            ->where('operation', 'woocommerce.product_sale_outbound')->get()->keyBy('id');
        $result = [];
        foreach ($pointers as $productId => $intentId) {
            $row = $rows->get($intentId);
            if ($row && (string) $row->aggregate_id === (string) $productId) $result[$productId] = $row;
        }

        return $result;
    }

    public function enqueueSaleDecision(Product $product, bool $blocked): void
    {
        $revision = (int) $product->sale_sync_revision + 1;
        $connection = (string) config('services.woocommerce.connection_key', 'beyourlover.com');
        $intent = $this->outbox->enqueue([
            'idempotency_key' => 'woo-product-sale:'.hash('sha256', $connection.'|'.$product->id.'|'.$revision),
            'operation' => 'woocommerce.product_sale_outbound',
            'aggregate_type' => 'product',
            'aggregate_id' => (string) $product->id,
            'provider_key' => 'woocommerce',
            'connection_key' => $connection,
            'payload' => ['product_id' => (int) $product->id, 'revision' => $revision,
                'desired_sold_out' => $blocked],
            'max_attempts' => 3,
        ]);
        $product->sale_sync_revision = $revision;
        $product->sale_sync_outbox_id = $intent->id;
        $product->sale_sync_checked_at = null;
        $product->sale_sync_verified_status = null;
    }

    public function retrySale(Product $product, Authenticatable $actor): void
    {
        DB::transaction(function () use ($product, $actor): void {
            $current = Product::query()->lockForUpdate()->findOrFail($product->id);
            $intent = $this->saleIntents([$current])[$current->id] ?? null;
            if (!$intent || $intent->status->value !== 'failed'
                || $intent->connection_key !== (string) config('services.woocommerce.connection_key', 'beyourlover.com')) {
                throw ValidationException::withMessages(['sale_sync' => '当前没有失败的官网同步任务，请刷新页面。']);
            }
            $oldId = $current->sale_sync_outbox_id;
            $this->enqueueSaleDecision($current, ProductTagPolicy::requiresSoldOut($current->lifecycle_status));
            $current->save();
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'product.sale_sync.retried',
                Product::class, $current->id, ['outbox_id'=>$oldId], ['outbox_id'=>$current->sale_sync_outbox_id], 'explicit_product_sale_retry');
        });
    }

    private function saleState(Product $product, ?SyncOutbox $intent): string
    {
        $goal = ProductTagPolicy::requiresSoldOut($product->lifecycle_status) ? '目标 Sold Out' : '按库存销售';
        if (!$intent) return $goal.' · 尚未核实';
        if ($intent->status->value === 'pending' && $intent->last_error_code) return $goal.' · 等待重试';
        if ($intent->status->value === 'failed') return $goal.' · 同步失败（'.$intent->last_error_code.'）';
        if ($intent->status->value === 'completed') {
            return match ($product->sale_sync_verified_status) {
                'outofstock' => 'Sold Out · 上次回读',
                'instock' => 'In Stock · 上次回读',
                'mixed' => '部分规格 Sold Out · 上次回读',
                default => '已处理 · 当前状态未核实',
            };
        }
        return $goal.' · '.match ($intent->status->value) {
            'pending' => '等待官网同步',
            'processing' => '同步中',
            'completed' => '已回读核实',
            'failed' => '同步失败，待处理',
            default => '尚未核实',
        };
    }

    public function stockLabels(array $stockRows): array
    {
        if ($stockRows === []) {
            return ['库存未知'];
        }
        $known = collect($stockRows)->filter(fn ($row) => $row['quantity_available'] !== null);
        $labels = [];
        if ($known->count() !== count($stockRows)) {
            $labels[] = '部分仓库存未知';
        }
        if ($known->isNotEmpty()) {
            $quantities = $known->pluck('quantity_available')->map(fn ($qty) => max(0, (int) $qty));
            if ($known->count() === count($stockRows)) {
                $labels[] = match (InventoryStockStatus::classify($quantities->sum())) {
                    InventoryStockStatus::OUT_OF_STOCK => '缺货',
                    InventoryStockStatus::LOW_STOCK => '库存预警',
                    default => '库存充足',
                };
            }
            if ($quantities->contains(fn ($qty) => InventoryStockStatus::classify($qty) === InventoryStockStatus::OUT_OF_STOCK)
                && $quantities->contains(fn ($qty) => InventoryStockStatus::classify($qty) !== InventoryStockStatus::OUT_OF_STOCK)) {
                $labels[] = '部分仓缺货';
            }
        }
        // Expected restock is not necessarily a dispatched shipment, and unknown
        // stock is not zero. Do not invent in-transit or overstock labels.
        return $labels ?: ['库存未知'];
    }

    public function updateProducts(array $ids, array $changes, Authenticatable $actor): void
    {
        DB::transaction(function () use ($ids, $changes, $actor): void {
            $products = Product::query()->businessCatalog()->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->get();
            if ($products->count() !== count($ids)) {
                throw ValidationException::withMessages(['product_ids' => '有产品不存在或已退出当前产品目录。请刷新后重试。']);
            }

            $products->load('tags');
            $requestedTags = collect($changes['tag_ids'] ?? $changes['add_tag_ids'] ?? [])->map(fn ($id) => (int) $id);
            $activeIds = ProductTag::query()->whereIn('id', $requestedTags)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();

            foreach ($products as $product) {
                $before = [
                    'lifecycle_status' => $product->lifecycle_status,
                    'supply_type' => $product->supply_type,
                    'tag_ids' => $product->tags->modelKeys(),
                ];
                foreach (['lifecycle_status', 'supply_type'] as $field) {
                    if (array_key_exists($field, $changes)) {
                        $product->setAttribute($field, $changes[$field]);
                    }
                }
                // Restoring a protected state must be an explicit normal-sale decision.
                if (ProductTagPolicy::requiresSoldOut($before['lifecycle_status'])
                    && !ProductTagPolicy::requiresSoldOut($product->lifecycle_status)
                    && $product->lifecycle_status !== 'normal') {
                    throw ValidationException::withMessages(['lifecycle_status' => '停售产品恢复销售时，请明确选择正常销售。']);
                }
                $oldIds = array_map('intval', $before['tag_ids']);
                $newIds = array_key_exists('tag_ids', $changes)
                    ? array_map('intval', $changes['tag_ids'])
                    : array_values(array_unique([...$oldIds, ...array_map('intval', $changes['add_tag_ids'] ?? [])]));
                $newIds = array_values(array_diff($newIds, array_map('intval', $changes['remove_tag_ids'] ?? [])));
                if (array_diff($newIds, $oldIds, $activeIds)) {
                    throw ValidationException::withMessages(['tag_ids' => '不能新增已停用的经营标签。']);
                }
                sort($oldIds);
                sort($newIds);
                if ($newIds !== $oldIds) {
                    $product->tags()->sync($newIds);
                }
                $oldBlocked = ProductTagPolicy::requiresSoldOut($before['lifecycle_status']);
                $newBlocked = ProductTagPolicy::requiresSoldOut($product->lifecycle_status);
                if ($oldBlocked !== $newBlocked) {
                    // Persist the staff decision and durable intent together. No HTTP
                    // call from the interactive product grid or detail request.
                    $this->enqueueSaleDecision($product, $newBlocked);
                }
                if ($product->isDirty()) {
                    $product->save();
                }
                $after = ['lifecycle_status' => $product->lifecycle_status, 'supply_type' => $product->supply_type, 'tag_ids' => $newIds];
                $before['tag_ids'] = $oldIds;
                if ($before !== $after) {
                    $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'product.tags.updated',
                        Product::class, $product->id, $before, $after, 'product_tags_v1');
                }
            }
        });
    }

    public function saveDefinition(?ProductTag $tag, array $data, Authenticatable $actor): ProductTag
    {
        return DB::transaction(function () use ($tag, $data, $actor): ProductTag {
            $record = $tag ? ProductTag::query()->lockForUpdate()->findOrFail($tag->id) : new ProductTag();
            $before = $record->exists ? $record->toArray() : null;
            $record->fill($data)->save();
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'product.tag_definition.saved',
                ProductTag::class, $record->id, $before, $record->toArray(), 'product_tags_v1');
            return $record;
        });
    }
}
