<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use App\Modules\Inventory\Application\ProductPackagingStandardReader;
use Illuminate\Support\Facades\DB;

/** Resolve optional document facts once when a version is frozen, never during download. */
final class DocumentSnapshot
{
    public function __construct(private readonly ProductPackagingStandardReader $packaging) {}

    public function enrich(array $payload): array
    {
        $ids = array_column($payload['lines'], 'product_id');
        $warehouse = DB::table('warehouses')->where('id', $payload['warehouse_id'])->first();
        $payload['document_date'] = now()->toDateString();
        $payload['warehouse'] = [
            'name' => $warehouse->name ?? null,
            'code' => $warehouse->code ?? null,
            'country_code' => $warehouse->country_code ?? null,
            'address' => implode(', ', array_filter([
                $warehouse->address_line1 ?? null, $warehouse->address_line2 ?? null,
                $warehouse->city ?? null, $warehouse->state_region ?? null,
                $warehouse->postal_code ?? null, $warehouse->country_code ?? null,
            ], fn ($v) => filled($v))) ?: null,
        ];
        $products = DB::table('products')->whereIn('id', $ids)->get()->keyBy('id');
        $mappings = DB::table('product_warehouse_skus')->where('warehouse_id', $payload['warehouse_id'])
            ->whereIn('product_id', $ids)->where('is_active', true)->whereNotNull('verified_at')
            ->get(['product_id', 'sku'])->keyBy('product_id');
        $materials = DB::table('product_material_versions')->whereIn('product_id', $ids)
            ->where('factory_stock_approved', true)->whereNotNull('verified_at')
            ->get(['product_id', 'material_code', 'material_name'])->groupBy('product_id');
        $standards = $this->packaging->forProductIds($ids);
        foreach ($payload['lines'] as &$line) {
            $id = $line['product_id'];
            $product = $products->get($id);
            $material = $materials->get($id);
            $unique = $material && $material->count() === 1 ? $material->first() : null;
            $line['code'] = filled($line['code'] ?? null) ? $line['code'] : ($unique?->material_code ?? null);
            $line['description'] = ($unique?->material_name ?? ($product->material_full_name ?? null)) ?: ($product->name ?? null);
            $line['warehouse_sku'] = $mappings->get($id)?->sku ?: ($line['sku'] ?? null);
            $line['warehouse_sku_verified'] = filled($mappings->get($id)?->sku);
            $standard = $standards[$id] ?? [];
            $dims = array_map(fn ($key) => $this->positive($standard[$key] ?? null), ['packaging_length_cm', 'packaging_width_cm', 'packaging_height_cm']);
            $line['unit_dimensions_cm'] = in_array(null, $dims, true) ? null : implode(' × ', $dims);
            $line['unit_gross_kg'] = $this->positive($standard['packaged_weight_kg'] ?? null);
        }
        unset($line);

        return $payload;
    }

    private function positive(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }
}
