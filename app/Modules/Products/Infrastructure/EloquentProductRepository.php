<?php

namespace App\Modules\Products\Infrastructure;

use App\Modules\Products\Application\Contracts\ProductRepository;
use App\Modules\Products\Application\SkuMatchKey;
use App\Modules\Products\Application\ProductAttentionFilters;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;

final class EloquentProductRepository implements ProductRepository
{
    public function findByWooId(int $wooId): ?Model
    {
        return Product::where('woocommerce_product_id', $wooId)->first();
    }

    public function create(array $attributes): Model
    {
        return Product::create($attributes);
    }

    public function update(Model $product, array $attributes): void
    {
        $product->fill($attributes)->save();
    }

    public function delete(Model $product): void
    {
        $product->delete();
    }

    public function findById(int $id): ?Model
    {
        return Product::find($id);
    }

    public function findBySku(string $sku): ?Model
    {
        return Product::where('sku', $sku)->whereNotNull('sku')->first();
    }

    public function findByLabelSku(string $labelSku): ?Model
    {
        return Product::where('label_sku', $labelSku)->whereNotNull('label_sku')->first();
    }

    public function findBySkuMatchKey(string $matchKey): ?Model
    {
        // Use PHP-side SkuMatchKey comparison so behaviour is identical across
        // SQLite (case-insensitive LIKE by default) and MySQL (collation-dependent).
        // We narrow candidates with LOWER() for index efficiency, then confirm in PHP.
        $candidates = Product::whereNotNull('sku')
            ->whereRaw('LOWER(sku) = ?', [$matchKey])
            ->get();

        foreach ($candidates as $candidate) {
            if (SkuMatchKey::compute((string) $candidate->getAttribute('sku')) === $matchKey) {
                return $candidate;
            }
        }

        return null;
    }

    public function searchSkus(string $query, int $limit = 20): array
    {
        $query = trim($query);
        $builder = Product::query()->businessCatalog()->whereNotNull('sku')->where('sku', '!=', '');
        if ($query === '') {
            $builder->orderBy('sku')->orderBy('name')->orderBy('id');
        } else {
            $normalized = mb_strtolower($query, 'UTF-8');
            $like = '%'.$normalized.'%';
            $prefix = $normalized.'%';
            $builder->with(['skuAliases' => fn ($aliases) => $aliases->whereRaw('LOWER(alias_sku) LIKE ?', [$like])])
                ->where(function ($q) use ($like): void {
                    $q->whereRaw('LOWER(sku) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereHas('skuAliases', fn ($aliases) => $aliases->whereRaw('LOWER(alias_sku) LIKE ?', [$like]));
                })
                ->orderByRaw('CASE WHEN LOWER(sku) LIKE ? THEN 0 WHEN LOWER(sku) LIKE ? THEN 1 WHEN LOWER(name) LIKE ? THEN 2 ELSE 3 END',
                    [$prefix, $like, $like])
                ->orderBy('sku')->orderBy('name')->orderBy('id');
        }
        return $builder->limit($limit)->get(['id', 'sku', 'name'])
            ->map(fn ($p): array => [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'matched_alias' => $query !== '' ? $p->skuAliases->first()?->alias_sku : null,
            ])->all();
    }

    public function list(array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        return Product::query()->businessCatalog()
            ->when(($filters['lifecycle_status'] ?? '') === 'unclassified', fn ($q) => $q->whereNull('lifecycle_status'))
            ->when(array_key_exists($filters['lifecycle_status'] ?? '', \App\Modules\Products\Application\ProductTagPolicy::LIFECYCLES), fn ($q) => $q->where('lifecycle_status', $filters['lifecycle_status']))
            ->when(($filters['supply_type'] ?? '') === 'unclassified', fn ($q) => $q->whereNull('supply_type'))
            ->when(array_key_exists($filters['supply_type'] ?? '', \App\Modules\Products\Application\ProductTagPolicy::SUPPLY_TYPES), fn ($q) => $q->where('supply_type', $filters['supply_type']))
            ->when(!empty($filters['tag_id']), fn ($q) => $q->whereHas('tags', fn ($tags) => $tags->where('product_tags.id', (int) $filters['tag_id'])))
            ->when(in_array($filters['attention'] ?? '', ProductAttentionFilters::KINDS, true),
                fn ($q) => ProductAttentionFilters::apply(
                    $q, (string) $filters['attention'],
                    (string) config('services.woocommerce.connection_key', 'beyourlover.com')
                ))
            ->when(isset($filters['search']) && $filters['search'] !== '', function ($q) use ($filters): void {
                $raw = trim((string) $filters['search']);
                $search = '%'.$raw.'%';
                $lower = '%'.mb_strtolower($raw, 'UTF-8').'%';
                $q->where(function ($inner) use ($raw, $search, $lower): void {
                    $inner->whereRaw('LOWER(sku) LIKE ?', [$lower])
                        ->orWhere('name', 'like', $search)
                        ->orWhere('gtin', 'like', $search)
                        ->orWhere('barcode_69', 'like', $search)
                        ->orWhereHas('skuAliases', fn ($a) => $a->whereRaw('LOWER(alias_sku) LIKE ?', [$lower]));
                    if (ctype_digit($raw)) {
                        $inner->orWhere('woocommerce_product_id', (int) $raw);
                    }
                });
            })
            ->when(($filters['view'] ?? 'standard') === 'measurements'
                && in_array($filters['parameter_status'] ?? '', ['已填','待填','必填','其他'], true),
                function ($q) use ($filters): void {
                    $state = $filters['parameter_status'];
                    if ($state === '已填') {
                        $q->whereHas('parameterSubmissions', fn ($p) => $p->whereIn('status', ['submitted','approved']));
                    } else {
                        $q->whereDoesntHave('parameterSubmissions', fn ($p) => $p->whereIn('status', ['submitted','approved']));
                        if ($state === '其他') {
                            $q->whereDoesntHave('parameterTask', fn ($p) => $p->where('enabled', true));
                        } else {
                            $q->whereHas('parameterTask', fn ($p) => $p->where('enabled', true)
                                ->where('is_required', $state === '必填'));
                        }
                    }
                })
            ->when(($filters['view'] ?? 'standard') === 'accessories'
                && in_array($filters['parameter_status'] ?? '', ['有配件','待补充'], true),
                function ($q) use ($filters): void {
                    if ($filters['parameter_status'] === '有配件') $q->whereHas('parameterAccessories');
                    else $q->whereDoesntHave('parameterAccessories');
                })
            ->orderBy(in_array($filters['sort'] ?? 'name', ['name', 'sku', 'regular_price', 'sale_price', 'shipping_weight_kg', 'id'], true) ? $filters['sort'] ?? 'name' : 'name', ($filters['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc')
            ->orderBy('id')
            ->paginate(max(1, $perPage))
            ->withQueryString();
    }

    public function totalCount(): int
    {
        return Product::query()->businessCatalog()->count();
    }

    public function coverageCounts(): array
    {
        $total = Product::query()->businessCatalog()->count();

        return [
            'total' => $total,
            'weight_filled' => Product::query()->businessCatalog()->whereNotNull('weight_kg')->count(),
            'shipping_filled' => Product::query()->businessCatalog()->whereNotNull('shipping_weight_kg')->count(),
        ];
    }
}
