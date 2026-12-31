<?php

namespace App\Modules\Inventory\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use Illuminate\Database\Eloquent\Model;
use App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage;
use Illuminate\Support\Facades\DB;

/** Overseas inventory is a provider-owned read-only fact, never an ERP reservation. */
final class ExternalWarehouseInventoryPolicy
{
    public const CODES = ['US-NY', 'US-LA', 'US-SM', 'DE', 'CA'];

    /** Manual Amazon is reservation-free too, without being provider-synced. */
    public const RESERVATION_FREE_CODES = [...self::CODES, 'US-AMZ'];

    public static function reservationFreeWarehouse(int $id): bool
    {
        return in_array(strtoupper((string) Warehouse::query()->whereKey($id)->value('code')), self::RESERVATION_FREE_CODES, true);
    }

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

    public static function observed(?WarehouseInventory $stock, string $code, int $productId, ?array $coverage): ?int
    {
        // Quantity and its verified identity are independent of the observation
        // clock. A last-known genuine number remains usable after a failed read.
        if ($stock?->provider_stock_state === 'identity_invalidated') return null;
        if ($stock?->provider_available_quantity !== null) {
            if ($stock->provider_available_quantity < 0) return null;
            if ($stock->provider_stock_state === null
                && $coverage !== null && !array_key_exists($productId, $coverage)) return null;
            return (int) $stock->provider_available_quantity;
        }
        // Legacy signed applied coverage is numeric evidence, never a date gate.
        return $coverage !== null && array_key_exists($productId, $coverage)
            ? max(0, (int) $coverage[$productId]) : null;
    }

    /** Customer-facing status for the last actual reading; never a gate. */
    public static function observationWarning(?WarehouseInventory $stock, string $code): ?string
    {
        if (!$stock) return null;
        if ($stock->provider_stock_state === 'identity_invalidated') return 'SKU 物理身份或库存未核实';
        if ($stock->provider_stock_state === 'read_failed') return $stock->provider_available_quantity !== null
            ? '最近同步失败（上次已核实库存）' : '最近同步失败（暂无已核实库存）';
        if ($stock->provider_available_quantity !== null && !UsNyStockClock::fresh($stock, $code)) {
            return '核验时间异常或较早（仅提示）';
        }
        return null;
    }

    /** A transport/read failure does not erase any prior trustworthy quantity. */
    public static function markReadFailure(int $warehouseId): int
    {
        return DB::table('warehouse_inventory')->where('warehouse_id', $warehouseId)->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('provider_stock_state')->orWhere('provider_stock_state','!=','identity_invalidated'))
            ->update(['provider_stock_state'=>'read_failed']);
    }

    /** Exact SKU quantity only. No outbound call and no stock deduction. */
    public static function advisory(Model $order, ?string $code = null): array
    {
        $order->loadMissing(['items','shipment.warehouse']);
        $code ??= $order->shipment?->warehouse?->code;
        if (!self::owns($code)) return [];
        $warehouse = (int) ($order->shipment?->warehouse_id ?? 0);
        $coverage = self::coverage($warehouse, (string)$code);
        $items = $order->items->groupBy('product_id');
        $stocks = UsNyStockClock::withEpoch(WarehouseInventory::query())
            ->where('warehouse_id',$warehouse)->whereIn('product_id',$items->keys())->get()->keyBy('product_id');
        $result=[];
        foreach($items as $pid=>$lines){
            $required=(int)$lines->sum('quantity');
            $sku=(string)($lines->first()->final_sku ?: $lines->first()->sku);
            $row=$stocks->get($pid);
            $available=self::observed($row,(string)$code,(int)$pid,$coverage);
            if ($available === null || $available < $required) $result[] = [
                'code'=>$available===null?'PROVIDER_STOCK_UNKNOWN':'PROVIDER_STOCK_LOW',
                'sku'=>$sku,'required'=>$required,'available'=>$available,
            ];
        }
        return $result;
    }
}
