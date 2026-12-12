<?php

namespace App\Modules\Inventory\Application;

use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

final class RestockGapSource
{
    public function __construct(
        private readonly WarehouseRestockProjection $projection,
        private readonly InventoryAvailabilityReader $availability,
        private readonly WarehouseMasterRegistry $master,
        private readonly RestockGapForecast $forecast,
        private readonly FactoryDemandForecast $factoryDemand,
    ) {}

    public function warehouses(): array
    {
        return Warehouse::query()->where('is_active',true)->orderBy('priority')->get()
            ->filter(fn($w)=>strtoupper($w->code)==='FACTORY'||($this->master->forCode($w->code)['role_label']??null)==='海外履约仓')
            ->values()->all();
    }

    /** Forecast data is advisory, never an inventory write. */
    public function forWarehouse(Warehouse $warehouse, array $acceptedByProduct = [], ?callable $includes = null): array
    {
        $today = new DateTimeImmutable(now('Asia/Shanghai')->toDateString(),new DateTimeZone('Asia/Shanghai'));
        if(strtoupper($warehouse->code)==='FACTORY') return $this->factorySnapshots($warehouse,$today,$acceptedByProduct,$includes);
        $rows = collect($this->projection->forWarehouse($warehouse,true)['rows'])
            ->filter(fn($r)=>(!$includes || $includes((int)$r['product_id'])) && !$r['restock_suggestion_excluded'] && ($r['shipped_120d_qty']>0 || !empty($r['forecast_batches']) || array_key_exists($r['product_id'],$acceptedByProduct)));
        $estimates = DB::table('inventory_restock_gap_etas')->where('warehouse_id',$warehouse->id)->pluck('expected_sellable_on','source_key');
        $result=[];
        foreach ($rows->chunk(200) as $chunk) {
            $available=$this->availability->forProductIds($chunk->pluck('product_id')->all());
            foreach ($chunk as $r) {
                $id=(int)$r['product_id'];
                $stock=collect($available[$id]??[])->firstWhere('warehouse_id',$warehouse->id);
                $dataValid=$stock && $stock['quantity_available']!==null &&
                    in_array($stock['stock_gate_reason']??null,[null,'oms_no_available_stock'],true);
                $batches=[]; $forecastBatches=[]; $completed=[]; $horizon=null;
                foreach($r['forecast_batches']??[] as $key=>$batch) {
                    $eta=$estimates->has($key) ? $estimates->get($key) : $estimates->get('order:'.$batch['order_id']);
                    // A planned estimate may remain attached when a restock order is split into linked shipments.
                    $eta=$eta ? substr((string)$eta,0,10) : null;
                    $batch['expected_sellable_on']=$eta;
                    $batches[$key]=$batch;
                    if($batch['verified_completed']) { $completed[]=$key; continue; }
                    if($batch['confirmed_quantity']>0) $forecastBatches[]=['id'=>$key,'quantity'=>$batch['confirmed_quantity'],'expected_sellable_on'=>$eta];
                    if($batch['uncertain_quantity']>0) $forecastBatches[]=['id'=>$key.':uncertain','quantity'=>$batch['uncertain_quantity'],'expected_sellable_on'=>null];
                    if($eta && $eta>$today->format('Y-m-d')) {
                        $date=new DateTimeImmutable($eta,$today->getTimezone());
                        if(!$horizon || $date>$horizon)$horizon=$date;
                    }
                }
                $accepted=$acceptedByProduct[$id]??null;
                $baseline=$accepted['forecast_through']??null;
                // Freeze the accepted window while following; do not extend it daily just because time passes.
                $days=max(1,min(365,(int)($warehouse->replenishment_lead_time_days?:config('restock_gap.forecast_days',50))));
                $default=$today->modify("+{$days} days");
                if($baseline && $baseline>$today->format('Y-m-d')) {
                    $fixed=new DateTimeImmutable($baseline,$today->getTimezone());
                    $horizon=$horizon && $horizon>$fixed ? $horizon : $fixed;
                } elseif(!$horizon) {
                    $horizon=$default;
                }
                $max=$today->modify('+365 days');
                if($horizon>$max)$horizon=$max;
                $qty=$dataValid?max(0,(int)$stock['quantity_available']):0;
                $daily=$r['shipped_120d_qty']/120;
                $f=$this->forecast->calculate($qty,$daily,$today,$horizon,$forecastBatches);
                $result[$id]=[
                    ...$f,'data_valid'=>(bool)$dataValid,'sku'=>$r['sku'],'name'=>$r['name'],
                    'available'=>$dataValid?$qty:null,'daily_demand'=>round($daily,4),
                    'batches'=>$batches,'verified_completed_ids'=>$completed,
                    'as_of'=>$today->format('Y-m-d'),'horizon_is_estimate'=>!collect($batches)->contains(fn($b)=>!empty($b['expected_sellable_on'])),
                    'days_of_cover'=>$dataValid && $daily>0?round($qty/$daily,1):null,
                ];
            }
        }
        return $result;
    }

    /** Factory uses the existing paid sales / two-month demand policy, not overseas restock batches. */
    private function factorySnapshots(Warehouse $warehouse,DateTimeImmutable $today,array $accepted,?callable $includes): array
    {
        $rows=\App\Modules\Inventory\Infrastructure\Models\WarehouseInventory::query()->where('warehouse_id',$warehouse->id)->get();
        $products=\App\Modules\Products\Infrastructure\Models\Product::whereIn('id',$rows->pluck('product_id'))->where('is_active',true)->get(['id','sku','name','lifecycle_status'])->keyBy('id');
        $rows=$rows->filter(fn($r)=> (!$includes||$includes((int)$r->product_id)) && ($p=$products->get($r->product_id)) && !\App\Modules\Products\Application\ProductTagPolicy::isMultiProductSku($p->sku) && !\App\Modules\Products\Application\ProductTagPolicy::excludesRestockSuggestions($p->lifecycle_status));
        $metrics=$this->factoryDemand->forInventories($rows);$result=[];
        foreach($rows->chunk(200) as $chunk){
            $availability=$this->availability->forProductIds($chunk->pluck('product_id')->all());
            foreach($chunk as $row){
                $id=(int)$row->product_id;$product=$products->get($id);$m=$metrics[$row->id];$demand=(int)$m['two_month_demand'];
                if($demand<=0&&!array_key_exists($id,$accepted))continue;
                $stock=collect($availability[$id]??[])->firstWhere('warehouse_id',$warehouse->id);
                $valid=$stock&&$stock['quantity_available']!==null&&($stock['stock_gate_reason']??null)===null&&$row->factory_native_status!=='held';
                $qty=$valid?max(0,(int)$stock['quantity_available']):0;$daily=$demand/60;
                $forecast=$this->forecast->calculate($qty,$daily,$today,$today->modify('+60 days'),[]);
                // Match the exact existing factory threshold and avoid floating-point rounding drift.
                $forecast['shortfall_qty']=max(0,$demand-$qty);$forecast['has_gap']=$demand>$qty;
                $result[$id]=[...$forecast,'data_valid'=>(bool)$valid,'sku'=>$product->sku,'name'=>$product->name,'available'=>$valid?$qty:null,'daily_demand'=>round($daily,4),'batches'=>[],'verified_completed_ids'=>[],'as_of'=>$today->format('Y-m-d'),'horizon_is_estimate'=>true,'days_of_cover'=>$valid&&$daily>0?round($qty/$daily,1):null,'demand_basis'=>'factory_two_month','factory_demand'=>$demand,'factory_sales_90d'=>(int)$m['sales_90d'],'factory_demand_manual'=>(bool)$m['is_manual']];
            }
        }
        return $result;
    }

}
