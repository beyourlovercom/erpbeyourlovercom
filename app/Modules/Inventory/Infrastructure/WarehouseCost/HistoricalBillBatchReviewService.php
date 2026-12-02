<?php

namespace App\Modules\Inventory\Infrastructure\WarehouseCost;

use App\Modules\Finance\Application\CostMaterializationService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class HistoricalBillBatchReviewService
{
    public function __construct(private readonly HistoricalWarehouseBillOrderPreview $matcher, private readonly CostMaterializationService $finance) {}

    public function queue(Warehouse $warehouse): array
    {
        $snapshot=$this->matcher->applied();
        $groups=collect($snapshot['groups']);
        $orders=DB::table('orders')->whereIn('id',$groups->pluck('order_id')->filter()->unique())->get(['id','erp_order_id','internal_order_number'])->keyBy('id');
        $rows=[];
        // Order-only rows may represent several parcels. All other rows remain individually visible.
        $local=$groups->where('warehouse_id',(int)$warehouse->id)->groupBy(fn($g)=>$g['match_status']==='order_only' && $g['order_id']!==null ? 'order:'.$g['order_id'] : $g['evidence_key']);
        foreach($local as $key=>$legs){
            $first=$legs->first();$id=$first['order_id'];
            $scope=$id!==null?$groups->where('order_id',$id):$legs;
            $native=$legs->groupBy('currency')->map(fn($g)=>$g->reduce(fn($sum,$r)=>bcadd($sum,$r['known_charge_total'],4),'0.0000'))->all();
            $currencies=array_keys($native);
            $eligible=$first['match_status']==='order_only'&&$first['accounting_scope']==='customer_accounting'
                &&$scope->count()===$legs->count()&&count($currencies)===1
                &&!$scope->contains(fn($g)=>$g['match_status']!=='order_only'||$g['provider']!==$first['provider']);
            $rows[]=['id'=>$key,'order_id'=>$id,'order_number'=>$orders[$id]->erp_order_id??$orders[$id]->internal_order_number??implode(', ',$first['order_references']),
                'evidence_key'=>$first['evidence_key'],'match_status'=>$first['match_status'],'reason'=>$first['reason'],'accounting_scope'=>$first['accounting_scope'],
                'packages'=>$legs->count(),'invoice'=>implode(', ',$legs->pluck('invoice')->unique()->sort()->values()->all()),
                'native_total'=>implode(' / ',array_map(fn($c)=>$c.' '.$native[$c],$currencies)),
                'order_currency'=>$first['order_currency'],'eligible_for_preview'=>$eligible,
                'legs'=>$legs->map(fn($g)=>array_intersect_key($g,array_flip(['tracking','invoice','currency','shipping','handling','other','fee_categories','known_charge_total','match_status','reason','evidence_key'])))->values()->all()];
        }
        return ['rows'=>$rows,'production_apply_enabled'=>$this->applyEnabled()];
    }

    public function preview(Warehouse $warehouse, array $selected): array
    {
        $snapshot=$this->matcher->applied();
        $byKey=collect($snapshot['groups'])->keyBy('evidence_key');
        $orders=Order::query()->whereKey(array_column($selected,'order_id'))->get()->keyBy('id');
        $rows=[];
        foreach($selected as $item){
            $id=(int)$item['order_id'];$key=(string)$item['evidence_key'];$order=$orders->get($id);$group=$byKey->get($key);
            if (!$order||!$group||$group['order_id']!==$id||$group['warehouse_id']!==(int)$warehouse->id) throw new RuntimeException('historical_bill_selection_scope_mismatch');
            $p=$this->finance->previewHistoricalWarehouseBillGate($order,$key,true,$snapshot);
            $rows[]=['order_id'=>$id,'evidence_key'=>$key,'order_number'=>$order->erp_order_id??$order->internal_order_number,
                'plan_checksum'=>$p['plan_checksum']??null,'blocker'=>$p['blocker']??null,'packages'=>$p['group']['package_count']??1,
                'candidates'=>array_map(fn($c)=>array_intersect_key($c,array_flip(['cost_type','amount','currency','source_amount','source_currency','posting_fx','materialization_status','blocker'])),$p['candidates']),
                'can_apply'=>collect($p['candidates'])->contains(fn($c)=>$c['materialization_status']==='apply')];
        }
        return ['rows'=>$rows,'production_apply_enabled'=>$this->applyEnabled()];
    }

    /** Apply per order: a stale or conflicted order never stops an independent valid order. */
    public function apply(Warehouse $warehouse, array $selected, Authenticatable $actor): array
    {
        if(!$this->applyEnabled()) throw new RuntimeException('historical_bill_production_apply_disabled');
        $fresh=$this->preview($warehouse,$selected);$plans=collect($fresh['rows'])->keyBy('order_id');$results=[];
        foreach($selected as $item){
            $id=(int)$item['order_id'];$p=$plans[$id];
            if(!$p['plan_checksum']||!hash_equals($p['plan_checksum'],(string)$item['plan_checksum'])||!$p['can_apply']){
                $results[]=['order_id'=>$id,'status'=>'review','reason'=>'historical_bill_preflight_mismatch_or_not_applicable'];continue;
            }
            try{
                $r=$this->finance->applyHistoricalWarehouseBillGate(Order::query()->findOrFail($id),(string)$item['evidence_key'],(string)$item['plan_checksum'],true,true,$actor);
                $results[]=['order_id'=>$id,'status'=>count($r['blocked'])?'applied_with_review':(count($r['applied'])?'applied':'noop'),'applied_count'=>count($r['applied']),'blocked_count'=>count($r['blocked'])];
            }catch(\RuntimeException $e){
                $code=$e->getMessage();
                $results[]=['order_id'=>$id,'status'=>'review','reason'=>preg_match('/^historical_bill_[a-z_]+$/D',$code)?$code:'historical_bill_apply_failed'];
            }
        }
        return ['rows'=>$results];
    }

    private function applyEnabled(): bool
    {
        return app()->environment(['local','testing'])||(app()->environment('production')
            &&filter_var(getenv('ERP_WAREHOUSE_BILL_RECONCILIATION_WEB_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL)
            &&filter_var(getenv('ERP_WAREHOUSE_BILL_ACCOUNTING_DELTA_PRODUCTION_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL)
            &&filter_var(getenv('ERP_ACCOUNTING_ACTUAL_LAST_MILE_PRODUCTION_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL));
    }
}
