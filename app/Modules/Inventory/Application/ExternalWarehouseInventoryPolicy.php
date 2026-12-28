<?php

namespace App\Modules\Inventory\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use Illuminate\Database\Eloquent\Model;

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

    /** Exact SKU quantity only. No outbound call and no stock deduction. */
    public static function advisory(Model $order, ?string $code = null): array
    {
        $order->loadMissing(['items','shipment.warehouse']);
        $code ??= $order->shipment?->warehouse?->code;
        if (!self::owns($code)) return [];
        $warehouse = (int) ($order->shipment?->warehouse_id ?? 0);
        $items = $order->items->groupBy('product_id');
        $stocks = UsNyStockClock::withEpoch(WarehouseInventory::query())
            ->where('warehouse_id',$warehouse)->whereIn('product_id',$items->keys())->get()->keyBy('product_id');
        $result=[];
        foreach($items as $pid=>$lines){
            $required=(int)$lines->sum('quantity');
            $sku=(string)($lines->first()->final_sku ?: $lines->first()->sku);
            $row=$stocks->get($pid);
            $available=$row && UsNyStockClock::fresh($row,(string)$code) ? (int)$row->provider_available_quantity : null;
            if ($available === null || $available < $required) $result[] = [
                'code'=>$available===null?'PROVIDER_STOCK_UNKNOWN':'PROVIDER_STOCK_LOW',
                'sku'=>$sku,'required'=>$required,'available'=>$available,
            ];
        }
        return $result;
    }
}
