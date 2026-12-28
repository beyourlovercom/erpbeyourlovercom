<?php

namespace App\Modules\Inventory\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use Illuminate\Database\Eloquent\Model;
use App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventorySnapshot;
use Illuminate\Support\Facades\Schema;

/** Overseas inventory is a provider-owned read-only fact, never an ERP reservation. */
final class ExternalWarehouseInventoryPolicy
{
    public const CODES = ['US-NY', 'US-LA', 'US-SM', 'DE', 'CA'];

    public static function owns(?string $code): bool
    {
        return in_array(strtoupper((string)$code), self::CODES, true);
    }

    public static function warehouse(int $id): bool
    {
        return self::owns(Warehouse::query()->whereKey($id)->value('code'));
    }

    /** Last explicit provider coverage: null means no coverage system was activated. */
    public static function coverage(int $warehouseId, string $code): ?array
    {
        if ($code !== 'US-SM' && !($code === 'DE' && config('xlwms.de_authoritative_auto_apply_enabled', false))) return null;
        return app(XlwmsInventoryCoverage::class)->providerAvailableByProductId($warehouseId);
    }

    public static function observed(?WarehouseInventory $stock, string $code, int $productId, ?array $coverage, bool $coverageFresh = false): ?int
    {
        // A rejected/new incomplete provider snapshot never makes old raw data current.
        if ($coverage !== null && !array_key_exists($productId, $coverage)) return null;
        if (UsNyStockClock::fresh($stock, $code)) return max(0, (int)$stock->provider_available_quantity);
        // Legacy applied signed snapshots carry a provider clock on the snapshot.
        if ($stock?->provider_available_quantity === null && $coverage !== null && $coverageFresh) return max(0, (int)$coverage[$productId]);
        return null;
    }

    public static function coverageFresh(int $warehouseId, ?array $coverage): bool
    {
        if ($coverage === null || $coverage === [] || !Schema::hasTable('xlwms_inventory_snapshots')) return false;
        $snapshot = XlwmsInventorySnapshot::query()->where('warehouse_id',$warehouseId)->orderByDesc('fetched_at')->orderByDesc('id')->first();
        $age = $snapshot?->fetched_at ? now()->getTimestamp() - $snapshot->fetched_at->getTimestamp() : -1;
        return $age >= 0 && $age <= 7200;
    }

    /** Exact SKU quantity only. No outbound call and no stock deduction. */
    public static function advisory(Model $order, ?string $code = null): array
    {
        $order->loadMissing(['items','shipment.warehouse']);
        $code ??= $order->shipment?->warehouse?->code;
        if (!self::owns($code)) return [];
        $warehouse = (int) ($order->shipment?->warehouse_id ?? 0);
        $coverage = self::coverage($warehouse, (string)$code);
        $coverageFresh = self::coverageFresh($warehouse, $coverage);
        $items = $order->items->groupBy('product_id');
        $stocks = UsNyStockClock::withEpoch(WarehouseInventory::query())
            ->where('warehouse_id',$warehouse)->whereIn('product_id',$items->keys())->get()->keyBy('product_id');
        $result=[];
        foreach($items as $pid=>$lines){
            $required=(int)$lines->sum('quantity');
            $sku=(string)($lines->first()->final_sku ?: $lines->first()->sku);
            $row=$stocks->get($pid);
            $available=self::observed($row,(string)$code,(int)$pid,$coverage,$coverageFresh);
            if ($available === null || $available < $required) $result[] = [
                'code'=>$available===null?'PROVIDER_STOCK_UNKNOWN':'PROVIDER_STOCK_LOW',
                'sku'=>$sku,'required'=>$required,'available'=>$available,
            ];
        }
        return $result;
    }
}
