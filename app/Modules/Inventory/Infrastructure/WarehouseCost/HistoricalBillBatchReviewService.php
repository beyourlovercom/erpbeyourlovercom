<?php

namespace App\Modules\Inventory\Infrastructure\WarehouseCost;

use App\Modules\Finance\Application\CostMaterializationService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use Illuminate\Support\Collection;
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
        // Order-only rows and already-reconciled domestic shipment evidence may share an order.
        $local=$groups->where('warehouse_id',(int)$warehouse->id)->groupBy(fn($g)=>($g['match_status']==='order_only'||$this->isDomesticShipment($g)) && $g['order_id']!==null ? 'order:'.$g['order_id'] : $g['evidence_key']);
        foreach($local as $key=>$legs){
            $first=$legs->first();$id=$first['order_id'];
            $scope=$id!==null?$groups->where('order_id',$id):$legs;
            $native=$legs->groupBy('currency')->map(fn($g)=>$g->reduce(fn($sum,$r)=>bcadd($sum,$r['known_charge_total'],4),'0.0000'))->all();
            $currencies=array_keys($native);
            $eligible=$first['match_status']==='order_only'&&$first['accounting_scope']==='customer_accounting'
                &&$scope->count()===$legs->count()&&count($currencies)===1
                &&!$scope->contains(fn($g)=>$g['match_status']!=='order_only'||$g['provider']!==$first['provider']);
            if ($this->isDomesticShipment($first)) {
                $eligible=$this->domesticShipmentScope($scope, $first) && $this->domesticEvidenceVerified($scope);
            }
            $rows[]=['id'=>$key,'order_id'=>$id,'order_number'=>$orders[$id]->erp_order_id??$orders[$id]->internal_order_number??implode(', ',$first['order_references']),
                'evidence_key'=>$first['evidence_key'],'match_status'=>$first['match_status'],'reason'=>$first['reason'],'accounting_scope'=>$first['accounting_scope'],
                'packages'=>$legs->count(),'invoice'=>implode(', ',$legs->pluck('invoice')->unique()->sort()->values()->all()),
                'native_total'=>implode(' / ',array_map(fn($c)=>$c.' '.$native[$c],$currencies)),
                'order_currency'=>$first['order_currency'],'eligible_for_preview'=>$eligible,
                'legs'=>$legs->map(fn($g)=>array_intersect_key($g,array_flip(['tracking','invoice','currency','shipping','handling','other','fee_categories','known_charge_total','match_status','reason','evidence_key']))+[
                    'carriers'=>collect($g['source_rows'])->pluck('source_sheet')->map(fn($sheet)=>match($sheet){'万宇运通'=>'速达','纬狮'=>'纬狮','唐歌'=>'唐歌','易境通','佰事达通'=>'佰事达',default=>'待核对物流商'})->unique()->values()->all()
                ])->values()->all()];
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
            $p=$this->isDomesticShipment($group)
                ? $this->previewDomesticShipment($order, $group, collect($snapshot['groups'])->where('order_id',$id)->values())
                : $this->finance->previewHistoricalWarehouseBillGate($order,$key,true,$snapshot);
            $rows[]=['order_id'=>$id,'evidence_key'=>$key,'order_number'=>$order->erp_order_id??$order->internal_order_number,
                'plan_checksum'=>$p['plan_checksum']??null,'blocker'=>$p['blocker']??null,'packages'=>$p['group']['package_count']??1,
                'candidates'=>array_map(fn($c)=>array_intersect_key($c,array_flip(['cost_type','amount','currency','source_amount','source_currency','posting_fx','materialization_status','blocker','shipment_breakdown'])),$p['candidates']),
                'can_apply'=>collect($p['candidates'])->contains(fn($c)=>$c['materialization_status']==='apply'),
                'domestic_shipment'=>$this->isDomesticShipment($group)];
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
                $r=$p['domestic_shipment']
                    ? $this->applyDomesticShipment($id, (string)$item['evidence_key'], (string)$item['plan_checksum'], $actor)
                    : $this->finance->applyHistoricalWarehouseBillGate(Order::query()->findOrFail($id),(string)$item['evidence_key'],(string)$item['plan_checksum'],true,true,$actor);
                $results[]=['order_id'=>$id,'status'=>count($r['blocked'])?'applied_with_review':(count($r['applied'])?'applied':'noop'),'applied_count'=>count($r['applied']),'blocked_count'=>count($r['blocked'])];
            }catch(\RuntimeException $e){
                $code=$e->getMessage();
                $results[]=['order_id'=>$id,'status'=>'review','reason'=>preg_match('/^historical_bill_[a-z_]+$/D',$code)?$code:'historical_bill_apply_failed'];
            }
        }
        return ['rows'=>$results];
    }

    private function isDomesticShipment(array $group): bool
    {
        return $group['provider']==='domestic-b007' && $group['match_status']==='shipment_match';
    }

    private function domesticShipmentScope(Collection $scope, array $group): bool
    {
        return $scope->isNotEmpty() && $scope->every(fn($g)=>$this->isDomesticShipment($g)
            && $g['accounting_scope']==='customer_accounting' && $g['warehouse_id']===$group['warehouse_id']
            && $g['currency']==='CNY' && $g['fee_categories']===['shipping'] && $g['shipment_id']!==null)
            && $scope->pluck('shipment_id')->unique()->count()===$scope->count();
    }

    // A matched tracking number is not enough: the canonical billing row must
    // already contain exactly the immutable, confirmed source evidence.
    private function domesticEvidenceVerified(Collection $scope): bool
    {
        $shipments=Shipment::query()->with('billingEvidence')->whereKey($scope->pluck('shipment_id')->all())->get()->keyBy('id');
        return $scope->every(function($g)use($shipments){
            $shipment=$shipments->get($g['shipment_id']);
            $bill=$shipment?->billingEvidence;
            $raw=(array)($bill?->raw_evidence ?? []);
            $hashes=collect($g['source_rows'])->pluck('row_hash')->sort()->values()->all();
            $actual=$raw['row_hashes']??[];sort($actual);
            return $shipment && (int)$shipment->order_id===$g['order_id'] && (int)$shipment->warehouse_id===$g['warehouse_id']
                && $bill && $bill->data_source==='warehouse_bill_bridge:domestic-b007'
                && $bill->currency==='CNY' && bccomp((string)$bill->actual_cost,$g['shipping'],4)===0
                && ($raw['source_checksum']??null)===$g['source_checksum'] && ($raw['category']??null)==='shipping'
                && $bill->billing_document_number===$g['invoice'] && $actual===$hashes;
        });
    }

    private function previewDomesticShipment(Order $order, array $group, Collection $scope): array
    {
        $base=['candidates'=>[]];
        // Never materialize the cost of a split/replacement family from one child.
        if ($order->fulfillment_parent_id!==null || $order->originalFulfillmentChildren()->exists()
            || !$order->financials()->exists() || !$this->domesticShipmentScope($scope,$group)
            || !$this->domesticEvidenceVerified($scope)) {
            return $base+['blocker'=>'historical_bill_domestic_shipment_scope_unverified'];
        }
        $ids=$scope->pluck('shipment_id')->sort()->values()->all();
        $actualIds=Shipment::query()->where('order_id',$order->id)->pluck('id')->map(fn($id)=>(int)$id)->sort()->values()->all();
        if ($ids!==$actualIds) return $base+['blocker'=>'historical_bill_domestic_shipment_scope_unverified'];
        $preview=$this->finance->previewCarrierBillingGate($order);
        $candidate=$preview['candidates'][0];
        if ($candidate['materialization_status']==='apply' && (
            ($candidate['posting_fx']['stale']??false)
            || collect($candidate['shipment_breakdown']??[])->contains(fn($leg)=>$leg['fx']['stale']??false))) {
            return $base+['blocker'=>'historical_bill_fx_review_required'];
        }
        $native=$scope->reduce(fn($sum,$g)=>bcadd($sum,$g['shipping'],4),'0.0000');
        $candidateChecksum=hash('sha256',json_encode($preview['candidates'],JSON_THROW_ON_ERROR));
        $candidate['source_currency']='CNY';$candidate['source_amount']=$native;
        return ['candidates'=>[$candidate],'group'=>['package_count'=>count($ids)],'candidate_checksum'=>$candidateChecksum,
            'plan_checksum'=>hash('sha256',json_encode(['domestic-monthly-v1',$order->id,$scope->pluck('evidence_key')->sort()->values()->all(),$candidateChecksum],JSON_THROW_ON_ERROR))];
    }

    private function applyDomesticShipment(int $orderId, string $key, string $plan, Authenticatable $actor): array
    {
        return DB::transaction(function()use($orderId,$key,$plan,$actor){
            $order=Order::query()->lockForUpdate()->findOrFail($orderId);
            $snapshot=collect($this->matcher->applied()['groups']);
            $group=$snapshot->firstWhere('evidence_key',$key);
            if (!$group || $group['order_id']!==$orderId || !$this->isDomesticShipment($group)) throw new RuntimeException('historical_bill_preflight_mismatch');
            $preview=$this->previewDomesticShipment($order,$group,$snapshot->where('order_id',$orderId)->values());
            if (!isset($preview['plan_checksum']) || !hash_equals($plan,$preview['plan_checksum'])) throw new RuntimeException('historical_bill_preflight_mismatch');
            return $this->finance->applyCarrierBillingGate($order,$preview['candidate_checksum'],$actor);
        });
    }

    private function applyEnabled(): bool
    {
        return app()->environment(['local','testing'])||(app()->environment('production')
            &&filter_var(getenv('ERP_WAREHOUSE_BILL_RECONCILIATION_WEB_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL)
            &&filter_var(getenv('ERP_WAREHOUSE_BILL_ACCOUNTING_DELTA_PRODUCTION_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL)
            &&filter_var(getenv('ERP_ACCOUNTING_ACTUAL_LAST_MILE_PRODUCTION_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL));
    }
}
