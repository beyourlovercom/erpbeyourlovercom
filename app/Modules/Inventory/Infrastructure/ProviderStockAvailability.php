<?php

namespace App\Modules\Inventory\Infrastructure;

use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;

/** Provider observations are immutable; only independently evidenced local commitments overlap. */
final class ProviderStockAvailability
{
    public static function calculate(int $physical, int $reserved, ?int $provider, int $eligible = 0, int $recentCommit = 0, int $own = 0): int
    {
        $physical = max(0, $physical);
        $reserved = max(0, $reserved);
        $own = min($reserved, max(0, $own));
        $other = $reserved - $own;
        $recentCommit = max(0, $recentCommit);
        $physicalCap = max(0, $physical - $other - $recentCommit);
        if ($provider === null) return $physicalCap;
        $provider = max(0, min($physical, $provider));
        $overlap = min($other + $recentCommit, max(0, $eligible), $physical - $provider);
        return min($physicalCap, max(0, $provider - ($other + $recentCommit - $overlap)));
    }

    public function forRow(WarehouseInventory $stock, string $code, int $own = 0, ?int $providerOverride = null, ?int $ownOrderId = null, ?int $recentCommitOverride = null): int
    {
        if ($stock->factory_native_status === 'held') return 0;
        $code = strtoupper($code);
        $provider = $providerOverride ?? $stock->provider_available_quantity;
        if ($provider === null) return self::calculate((int)$stock->quantity_on_hand, (int)$stock->quantity_reserved, null, own: $own);
        $epoch = $stock->getAttribute('ny_stock_epoch');
        if ($stock->getConnection()->getDriverName() === 'mysql' && $epoch === null && $stock->getKey()) {
            $epoch = DB::table('warehouse_inventory')->where('id', $stock->getKey())->selectRaw('UNIX_TIMESTAMP(provider_stock_synced_at) AS epoch')->value('epoch');
        } elseif ($epoch === null) {
            $epoch = $stock->provider_stock_synced_at?->getTimestamp();
        }
        $age = $epoch === null ? null : now()->getTimestamp() - (int)$epoch;
        $fresh = $age !== null && $age >= 0 && $age <= ($code === 'CA' ? 90000 : 7200);
        if (in_array($code, ['CA', 'US-NY'], true) && !$fresh) return 0;
        $committed = $recentCommitOverride ?? ($stock->getKey() ? $this->recentCommits($stock, $epoch === null ? null : (int)$epoch) : 0);
        $eligible = $stock->getKey() && $fresh && in_array($code, ['CA', 'US-NY'], true)
            && ((int)$stock->quantity_reserved + $committed) > 0 && (int)$stock->quantity_on_hand > (int)$provider
            ? $this->eligible($stock, $code, (int)$epoch, $ownOrderId) : 0;
        if ($own > 0 && $ownOrderId === null) $eligible = max(0,$eligible-$own);
        return self::calculate((int)$stock->quantity_on_hand, (int)$stock->quantity_reserved, (int)$provider, $eligible, $committed, $own);
    }

    /** Credit only a single exact, active order hold, never a stale/mismatched one. */
    public function ownQuantities(int $orderId, int $warehouseId): array
    {
        if (!Schema::hasTable('inventory_reservations')) return [];
        $holds = DB::table('inventory_reservations')->where('order_id',$orderId)
            ->where('status','reserved')->get(['id','warehouse_id','expires_at']);
        if ($holds->count() !== 1 || (int)$holds->first()->warehouse_id !== $warehouseId) return [];
        $hold = $holds->first();
        if ($hold->expires_at !== null) {
            $expiry = DB::connection()->getDriverName() === 'mysql'
                ? DB::table('inventory_reservations')->where('id',$hold->id)->selectRaw('UNIX_TIMESTAMP(expires_at) AS epoch')->value('epoch')
                : Carbon::parse($hold->expires_at)->getTimestamp();
            if (!$expiry || (int)$expiry <= now()->getTimestamp()) return [];
        }
        $current = DB::table('order_items')->where('order_id',$orderId)->get(['product_id','quantity']);
        if ($current->isEmpty() || $current->contains(fn($item)=>!$item->product_id || (int)$item->quantity<1)) return [];
        $required = $current->groupBy('product_id')->map(fn($rows)=>(int)$rows->sum('quantity'))->sortKeys()->all();
        $reserved = DB::table('inventory_reservation_items')->where('inventory_reservation_id',$hold->id)->get(['product_id','quantity'])
            ->pluck('quantity','product_id')->map(fn($qty)=>(int)$qty)->sortKeys()->all();
        return $required === $reserved ? $reserved : [];
    }

    /** Batch read path: compare database timestamps in the same session zone. */
    public function recentCommitMap(array $inventoryIds): array
    {
        if (!$inventoryIds || !Schema::hasTable('inventory_reservations')) return [];
        return DB::table('inventory_reservation_items as i')
            ->join('inventory_reservations as r','r.id','=','i.inventory_reservation_id')
            ->join('warehouse_inventory as w','w.id','=','i.warehouse_inventory_id')
            ->whereIn('i.warehouse_inventory_id',$inventoryIds)->where('r.status','committed')
            ->where(fn($q)=>$q->whereNull('w.provider_stock_synced_at')->orWhereColumn('r.committed_at','>=','w.provider_stock_synced_at'))
            ->groupBy('i.warehouse_inventory_id')->selectRaw('i.warehouse_inventory_id, SUM(i.quantity) as qty')
            ->pluck('qty','warehouse_inventory_id')->map(fn($qty)=>(int)$qty)->all();
    }

    private function recentCommits(WarehouseInventory $stock, ?int $epoch): int
    {
        if (!Schema::hasTable('inventory_reservations')) return 0;
        $q = DB::table('inventory_reservation_items as i')->join('inventory_reservations as r', 'r.id', '=', 'i.inventory_reservation_id')
            ->where('i.warehouse_inventory_id', $stock->getKey())->where('r.status', 'committed');
        if ($epoch !== null) {
            if (DB::connection()->getDriverName() === 'mysql') $q->whereRaw('UNIX_TIMESTAMP(r.committed_at) >= ?', [$epoch]);
            else $q->where('r.committed_at', '>=', Carbon::createFromTimestampUTC($epoch)->format('Y-m-d H:i:s'));
        }
        return (int)$q->sum('i.quantity');
    }

    private function eligible(WarehouseInventory $stock, string $code, int $epoch, ?int $ownOrderId): int
    {
        $table = $code === 'CA' ? 'wlwy_ca_batch_items' : 'xlwms_dispatch_attempts';
        if (!Schema::hasTable('inventory_reservations') || !Schema::hasTable($table)) return 0;
        $connection = DB::table('warehouse_openapi_connections')->where('warehouse_id',$stock->warehouse_id)
            ->where('provider',$code === 'CA' ? 'wlwy' : 'xlwms')
            ->where('oms_warehouse_code',$code === 'CA' ? 'CA02' : 'US01')->count();
        if ($connection !== 1) return 0;
        $holds = DB::table('inventory_reservation_items as i')
            ->join('inventory_reservations as r','r.id','=','i.inventory_reservation_id')
            ->join('orders as o','o.id','=','r.order_id')
            ->join('shipments as s',function($j){$j->on('s.order_id','=','o.id')->on('s.warehouse_id','=','r.warehouse_id');})
            ->where('i.warehouse_inventory_id',$stock->getKey())->where('r.warehouse_id',$stock->warehouse_id)
            ->whereNull('r.expires_at')
            ->where(function($q) use($epoch) {
                $q->where(fn($active)=>$active->where('r.status','reserved')->where('o.order_status','pending_shipment')
                    ->where('s.shipment_status','pending')->whereNull('s.shipped_at'))
                    ->orWhere(function($commit) use($epoch) {
                        $commit->where('r.status','committed')->whereIn('o.order_status',['pending_shipment','shipped','completed']);
                        if (DB::connection()->getDriverName() === 'mysql') $commit->whereRaw('UNIX_TIMESTAMP(r.committed_at) >= ?',[$epoch]);
                        else $commit->where('r.committed_at','>=',Carbon::createFromTimestampUTC($epoch)->format('Y-m-d H:i:s'));
                    });
            })->select('r.id','r.order_id','r.created_at','r.status','i.quantity','s.id as shipment_id')->get();
        $eligible = 0;
        $holdCounts = $holds->countBy('id');
        foreach ($holds as $hold) {
            if ($holdCounts[$hold->id] !== 1 || ($hold->status === 'reserved' && (int)$hold->order_id === $ownOrderId)) continue;
            $receipt = DB::table($table)->where('order_id',$hold->order_id);
            if ($code === 'CA') {
                $receipt->where('shipment_id',$hold->shipment_id)->where('dry_run',false)->where('status','tracking_staged')
                    ->whereNotNull('provider_order_id')->where('provider_order_id','!=','')->where('result_code','CA_TRACKING_STAGED')
                    ->whereNotNull('tracking_checked_at');
                $date = 'tracking_checked_at';
            } else {
                $receipt->where('warehouse_id',$stock->warehouse_id)->where('state','oms_create_confirmed')
                    ->where('third_order_no','BYL-ERP-'.$hold->order_id)
                    ->whereNotNull('oms_order_no')->where('oms_order_no','!=','')->where('oms_status_code','2')
                    ->whereNull('oms_status_failure_code')->whereNotNull('oms_status_checked_at');
                $date='oms_status_checked_at';
            }
            $receipt->where('created_at','>=',$hold->created_at);
            if (DB::connection()->getDriverName() === 'mysql') $receipt->whereRaw("UNIX_TIMESTAMP($date) < ?",[$epoch]);
            else $receipt->where($date,'<',Carbon::createFromTimestampUTC($epoch)->format('Y-m-d H:i:s'));
            $providerId = $code === 'CA' ? 'provider_order_id' : 'oms_order_no';
            $matches=$receipt->get(['id','created_at',$date,$providerId]);
            if ($matches->count() !== 1) continue;
            $match = $matches->first();
            if (DB::table($table)->where($providerId,$match->{$providerId})->where('order_id','!=',$hold->order_id)->exists()) continue;
            $submitted=$match->created_at;
            $orderItems=DB::table('order_items')->where('order_id',$hold->order_id)->get(['product_id','quantity','updated_at','final_sku','sku']);
            if ($orderItems->isEmpty() || $orderItems->contains(fn($item)=>!$item->product_id || (int)$item->quantity<1 || $item->updated_at>$submitted)) continue;
            $mappings = DB::table('product_warehouse_skus')->where('warehouse_id',$stock->warehouse_id)
                ->whereIn('product_id',$orderItems->pluck('product_id')->unique())->where('is_active',true)
                ->whereNotNull('verified_at')->where('verified_at','<=',$submitted)->where('updated_at','<=',$submitted)->get(['product_id','sku'])->groupBy('product_id');
            if ($orderItems->contains(function($item) use($mappings) {
                $rows = $mappings->get($item->product_id);
                return !$rows || $rows->count() !== 1 || strcasecmp((string)($item->final_sku ?: $item->sku),(string)$rows->first()->sku) !== 0;
            })) continue;
            $current=$orderItems->groupBy('product_id')->map(fn($rows)=>(int)$rows->sum('quantity'))->sortKeys()->all();
            $reserved=DB::table('inventory_reservation_items')->where('inventory_reservation_id',$hold->id)->get(['product_id','quantity'])
                ->pluck('quantity','product_id')->map(fn($qty)=>(int)$qty)->sortKeys()->all();
            if($current!==$reserved) continue;
            $eligible+=(int)$hold->quantity;
        }
        return $eligible;
    }
}
