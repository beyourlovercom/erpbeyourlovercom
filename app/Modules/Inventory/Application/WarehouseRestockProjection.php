<?php

namespace App\Modules\Inventory\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Application\ProductTagPolicy;
use App\Modules\Products\Infrastructure\Models\ProductPackagingProfile;
use Illuminate\Support\Facades\DB;

final class WarehouseRestockProjection
{
    public function __construct(private readonly \App\Modules\Inventory\Application\IndependentRestock\Supply $supply, private readonly \App\Modules\Products\Application\ProductRestockParameters $parameters) {}

    public function forWarehouse(Warehouse $warehouse, bool $includeForecastBatches = false): array
    {
        $inventory = WarehouseInventory::query()
            ->where('warehouse_id', $warehouse->id)
            ->get()
            ->keyBy('product_id');

        $shipped120 = DB::table('shipments')
            ->join('order_items', 'order_items.order_id', '=', 'shipments.order_id')
            ->where('shipments.warehouse_id', $warehouse->id)
            ->whereNotNull('shipments.shipped_at')
            ->where('shipments.shipped_at', '>=', now()->subDays(120))
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, SUM(order_items.quantity) as shipped_120d_qty')
            ->pluck('shipped_120d_qty', 'order_items.product_id');

        $carryover=app(\App\Modules\Inventory\Application\IndependentRestock\Shortfalls::class)->totals((int)$warehouse->id);
        $pendingIds=array_keys(array_filter($carryover,fn($r)=>$r['remaining']>0));
        $products = Product::query()
            ->where(fn($q)=>$q->where('is_active',true)->orWhereIn('id',$pendingIds))
            ->orderBy('sku')
            ->get(['id','sku','label_sku','label_description','name','weight_kg','shipping_weight_kg','lifecycle_status']);

        $packagingProfiles = ProductPackagingProfile::query()
            ->where('is_active', true)
            ->whereIn('product_id', $products->pluck('id'))
            ->get(['id','product_id','units_per_carton'])
            ->keyBy('product_id');

        $supply = $this->supply->forWarehouse($warehouse,$includeForecastBatches);
        $parameters=$this->parameters->forProductIds($products->pluck('id')->all());
        $rows = $products->map(function (Product $product) use ($inventory, $shipped120, $packagingProfiles, $supply, $parameters, $carryover, $includeForecastBatches): array {
            $stock = $inventory->get($product->id);
            $available = $stock ? max(0, (int) $stock->quantity_available) : 0;
            $shipped = max(0, (int) ($shipped120[$product->id] ?? 0));
            $open = $supply[$product->id] ?? [];
            $preparing = (int)($open['preparing'] ?? 0);
            $transit = (int)($open['transit'] ?? 0);
            $multiSku = ProductTagPolicy::isMultiProductSku($product->sku);
            $excluded = $multiSku || ProductTagPolicy::excludesRestockSuggestions($product->lifecycle_status);
            $formula = $excluded ? 0 : max($shipped - $available - $preparing - $transit, 0);
            $manual = max(0, (int) ($stock?->expected_restock_qty ?? 0));
            $weight = $product->shipping_weight_kg ?? $product->weight_kg;
            $weightSource = $product->shipping_weight_kg !== null ? '物流重量' : ($product->weight_kg !== null ? '产品毛重' : '待补充');
            $packagingProfile = $packagingProfiles->get($product->id);
            $productSku = trim((string) ($product->sku ?? ''));
            $configuredLabelSku = trim((string) ($product->label_sku ?? ''));
            $labelSku = $configuredLabelSku !== '' ? $configuredLabelSku : $productSku;
            $configuredDescription = trim((string) ($product->label_description ?? ''));

            $pending=$carryover[$product->id]??[];
            return [
                'product_id' => $product->id,
                'inventory_id' => $stock?->id,
                'sku' => $product->sku,
                'label_sku' => $labelSku,
                'label_sku_is_override' => $configuredLabelSku !== '' && $configuredLabelSku !== $productSku,
                'label_description' => $configuredDescription !== '' ? $configuredDescription : $product->name,
                'name' => $product->name,
                'lifecycle_status' => $product->lifecycle_status,
                'restock_suggestion_excluded' => $excluded,
                'restock_warning' => $multiSku ? '组合 SKU（含 &），不参与备货；历史记录保留。' : ($excluded ? '产品已停售或清仓，暂停自动备货建议；人工需求与历史待补记录保留。' : null),
                'final_restock_qty' => $excluded ? 0 : max($formula + $manual,(int)($pending['available']??0)),
                'carryover_pending_qty'=>(int)($pending['remaining']??0),
                'carryover_reserved_qty'=>(int)($pending['reserved']??0),
                'carryover_available_qty'=>(int)($pending['available']??0),
                'formula_restock_qty' => $formula,
                ...($includeForecastBatches ? ['forecast_batches'=>$open['forecast_batches']??[]] : []),
                'confirmed_preparing_qty' => $preparing,
                'confirmed_transit_qty' => $transit,
                'supply_uncertain_qty' => (int)($open['uncertain'] ?? 0),
                'unlinked_scm_qty' => (int)($open['unlinked'] ?? 0),
                'manual_restock_qty' => $manual,
                'shipped_120d_qty' => $shipped,
                'quantity_available' => $available,
                'quantity_on_hand' => $stock ? (int) $stock->quantity_on_hand : 0,
                'quantity_reserved' => $stock ? (int) $stock->quantity_reserved : 0,
                'packaging_profile_id' => $packagingProfile?->id !== null ? (int) $packagingProfile->id : null,
                'units_per_carton' => $parameters[$product->id]['units_per_carton'] ?? ($packagingProfile?->units_per_carton !== null ? (int) $packagingProfile->units_per_carton : null),
                'logistics_weight_kg' => $weight !== null ? (string) $weight : null,
                'weight_source' => $weightSource,
                'has_inventory_record' => $stock !== null,
            ];
        })->values();

        return [
            'rule' => [
                'history_days' => 120,
                'formula' => 'MAX(过去4个月真实出货件数 - 当前可用库存 - 已确认备货 - 确定未上架数量, 0)',
                'final_formula' => 'MAX(公式应备货数 + 人工补充备货数量, 未占用待补数量)',
            ],
            'summary' => [
                'products' => $rows->count(),
                'formula_units' => $rows->sum('formula_restock_qty'),
                'confirmed_preparing_units' => $rows->sum('confirmed_preparing_qty'),
                'confirmed_transit_units' => $rows->sum('confirmed_transit_qty'),
                'supply_uncertain_units' => $rows->sum('supply_uncertain_qty'),
                'unlinked_scm_units' => $rows->sum('unlinked_scm_qty'),
                'manual_units' => $rows->sum('manual_restock_qty'),
                'carryover_pending_units'=>$rows->sum('carryover_pending_qty'),
                'carryover_available_units'=>$rows->sum('carryover_available_qty'),
                'final_units' => $rows->sum('final_restock_qty'),
                'products_to_restock' => $rows->where('final_restock_qty', '>', 0)->count(),
            ],
            'rows' => $rows->all(),
        ];
    }
}
