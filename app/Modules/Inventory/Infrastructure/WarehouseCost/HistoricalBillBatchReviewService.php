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
        $shipmentRows=$this->shipmentRows($warehouse,$snapshot['groups']);
        $shipmentDetails=collect($shipmentRows)->keyBy('id');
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
            $detail=$shipmentDetails->get($first['evidence_key']);
            $family=$detail&&$detail['shipment_confirmed']&&$detail['fee_state']==='recorded'&&$first['accounting_scope']==='customer_accounting'
                &&(!$this->isDomesticShipment($first)||$detail['parent_order_id']!==null||DB::table('orders')->where('fulfillment_parent_id',$id)->exists());
            if($family)$eligible=true;
            $rows[]=['id'=>$key,'finance_root_id'=>$family?($detail['parent_order_id']??$id):null,'order_id'=>$id,'order_number'=>$orders[$id]->erp_order_id??$orders[$id]->internal_order_number??implode(', ',$first['order_references']),
                'evidence_key'=>$first['evidence_key'],'match_status'=>$first['match_status'],'reason'=>$first['reason'],'accounting_scope'=>$first['accounting_scope'],
                'packages'=>$legs->count(),'invoice'=>implode(', ',$legs->pluck('invoice')->unique()->sort()->values()->all()),
                'native_total'=>implode(' / ',array_map(fn($c)=>$c.' '.$native[$c],$currencies)),
                'order_currency'=>$first['order_currency'],'eligible_for_preview'=>$eligible,
                'legs'=>$legs->map(fn($g)=>array_intersect_key($g,array_flip(['tracking','invoice','currency','shipping','handling','other','fee_categories','known_charge_total','match_status','reason','evidence_key']))+[
                    'carriers'=>collect($g['source_rows'])->pluck('source_sheet')->map(fn($sheet)=>match($sheet){'万宇运通'=>'速达','纬狮'=>'纬狮','唐歌'=>'唐歌','易境通','佰事达通'=>'佰事达',default=>'待核对物流商'})->unique()->values()->all()
                ])->values()->all()];
        }
        return ['rows'=>$rows,'shipment_rows'=>$shipmentRows,'production_apply_enabled'=>$this->applyEnabled()];
    }

    /** Read-only bill detail, one row per immutable bill tracking group.
     * Order-only references are deliberately not labeled real shipments.
     */
    public function shipmentRows(Warehouse $warehouse, array $groups): array
    {
        $local=collect($groups)->where('warehouse_id',(int)$warehouse->id)->values();
        $orders=DB::table('orders')->whereIn('id',$local->pluck('order_id')->concat($local->pluck('reference_order_id'))->filter()->unique())->whereNull('deleted_at')
            ->get(['id','erp_order_id','internal_order_number','fulfillment_parent_id'])->keyBy('id');
        $parents=DB::table('orders')->whereIn('id',$orders->pluck('fulfillment_parent_id')->filter()->unique())
            ->get(['id','erp_order_id','internal_order_number'])->keyBy('id');
        $shipments=Shipment::query()->with(['billingEvidence','overseasHandlingEvidence'])->whereKey($local->pluck('shipment_id')->filter()->unique()->all())->get()->keyBy('id');
        // Display source text only, never promote raw tracking candidates to verified identity.
        $missingHashes=$local->filter(fn($g)=>$g['provider']==='domestic-b007'&&$g['tracking']==='')
            ->flatMap(fn($g)=>collect($g['source_rows'])->pluck('row_hash'))->unique()->values();
        $rawTracking=\App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportRow::query()
            ->whereIn('row_hash',$missingHashes)->whereHas('batch',fn($q)=>$q->where('warehouse_id',$warehouse->id)->where('provider','domestic-b007')->where('status','applied'))
            ->get(['row_hash','raw_data'])->keyBy('row_hash');
        $number=fn($order)=>$order?->erp_order_id??$order?->internal_order_number;
        return $local->map(function($g)use($orders,$parents,$shipments,$number,$rawTracking){
            $order=$orders->get($g['order_id']);$parent=$parents->get($order?->fulfillment_parent_id);
            $shipment=$shipments->get($g['shipment_id']);
            $referenceOrder=$orders->get($g['reference_order_id']??null);
            $sourceTracking=collect($g['source_rows'])->map(fn($r)=>$rawTracking->get($r['row_hash'])?->raw_data['raw_tracking']??null)
                ->filter(fn($value)=>is_string($value)&&trim($value)!=='')->unique()->implode("\n");

            $matched=($g['identity_match']??($g['match_status']==='shipment_match'))&&$shipment!==null&&$order!==null
                &&(int)$shipment->order_id===(int)$order->id;
            $months=collect($g['source_rows'])->pluck('charged_on')->filter()
                ->map(fn($date)=>substr((string)$date,0,7))->filter(fn($month)=>preg_match('/^\d{4}-\d{2}$/D',$month))->unique()->sort()->values()->all();
            $settlementMonth=preg_match('/:(\d{4}-\d{2})$/D',$g['invoice'],$m)?$m[1]:null;
            $feeStates=[];
            if($matched)foreach(['shipping'=>$shipment->billingEvidence,'parcel_outbound'=>$shipment->overseasHandlingEvidence] as $cat=>$bill){
                if(!in_array($cat,$g['fee_categories'],true))continue;
                $hashes=collect($g['source_rows'])->where('category',$cat)->pluck('row_hash')->sort()->values()->all();
                $raw=(array)($bill?->raw_evidence??[]);$existingHashes=$raw['row_hashes']??[];sort($existingHashes);
                $amount=$cat==='shipping'?$g['shipping']:$g['handling'];
                $feeStates[$cat]=!$bill?'ready':(
                    $bill->data_source==='warehouse_bill_bridge:'.$g['provider']&&$bill->currency===$g['currency']
                    &&$bill->actual_cost!==null&&bccomp((string)$bill->actual_cost,$amount,4)===0&&($raw['source_checksum']??null)===$g['source_checksum']
                    &&($raw['category']??null)===$cat&&$hashes===$existingHashes?'recorded':'review');
            }
            return [
                'id'=>$g['evidence_key'],'invoice'=>$g['invoice'],'months'=>$settlementMonth?[$settlementMonth]:$months,
                'charge_months'=>$months,'tracking'=>$g['tracking'],'source_order_reference'=>implode(', ',$g['order_references']),
                'reference_order_id'=>$referenceOrder?->id,
                'reference_order_number'=>$number($referenceOrder),
                'source_tracking_text'=>$sourceTracking!==''?mb_substr($sourceTracking,0,1000):null,
                'shipment_id'=>$matched?$shipment->id:null,'order_id'=>$matched?$order->id:null,'order_number'=>$matched?$number($order):null,
                'parent_order_id'=>$matched?$parent?->id:null,'parent_order_number'=>$matched?$number($parent):null,
                'shipped_at'=>$matched?$shipment->shipped_at?->toDateString():null,
                'shipment_confirmed'=>$matched&&($shipment->shipped_at!==null||in_array((string)$shipment->shipment_status,['shipped','delivered'],true)),
                'currency'=>$g['currency'],'shipping'=>in_array('shipping',$g['fee_categories'],true)?$g['shipping']:null,
                'handling'=>in_array('parcel_outbound',$g['fee_categories'],true)?$g['handling']:null,
                'other'=>in_array('other',$g['fee_categories'],true)?$g['other']:null,
                'known_charge_total'=>$g['known_charge_total'],'match_status'=>$g['match_status'],'reason'=>$g['reason'],
                'accounting_scope'=>$g['accounting_scope'],'fee_state'=>!$matched?'unmatched':($g['match_status']!=='shipment_match'||in_array('review',$feeStates,true)?'review':($feeStates&&count(array_unique($feeStates))===1&&reset($feeStates)==='recorded'?'recorded':'ready')),
            ];
        })->all();
    }

    /** The new monthly view selects actual shipment IDs, never historical order-only matches. */
    public function previewShipments(Warehouse $warehouse, array $selected): array
    {
        $snapshot=collect($this->matcher->applied()['groups'])->keyBy('evidence_key');
        $batches=\App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch::query()
            ->where('warehouse_id',$warehouse->id)->where('status','applied')->get()->keyBy('source_checksum');
        $selections=collect($selected)->map(function($item)use($snapshot,$batches,$warehouse){
            $g=$snapshot->get($item['evidence_key']);
            if(!$g||$g['match_status']!=='shipment_match'||$g['shipment_id']!==(int)$item['shipment_id']
                ||$g['warehouse_id']!==(int)$warehouse->id||!$batches->has($g['source_checksum'])) {
                throw new RuntimeException('historical_bill_selection_scope_mismatch');
            }
            return $item+['batch_id'=>$batches->get($g['source_checksum'])->id];
        });
        $bridge=app(ExactShipmentBillBridgeService::class);
        $plans=[];
        foreach($selections->groupBy('batch_id') as $id=>$items){
            $ids=$items->pluck('shipment_id')->map(fn($id)=>(int)$id)->sort()->values()->all();
            $p=$bridge->preview((int)$id,$ids);
            $plans[]=['batch_id'=>(int)$id,'source_checksum'=>$p['source_checksum'],'plan_checksum'=>$p['plan_checksum'],
                'apply_enabled'=>$p['apply_enabled'],'selected'=>$items->values()->all(),
                'ready'=>$p['shipping']['ready']+$p['parcel_outbound']['ready'],
                'review'=>$p['shipping']['review']+$p['parcel_outbound']['review']+$p['other']['review'],
                'skip'=>$p['shipping']['skip']+$p['parcel_outbound']['skip'],'groups'=>$p['groups']];
        }
        return ['plans'=>$plans];
    }

    public function applyShipments(Warehouse $warehouse,array $selected,Authenticatable $actor):array
    {
        \App\Modules\Finance\Application\BillingManagerLegacyGuard::warehouse($warehouse->code);

        $fresh=$this->previewShipments($warehouse,$selected);
        $bridge=app(ExactShipmentBillBridgeService::class);$results=[];
        foreach($fresh['plans'] as $p){
            $valid=collect($p['selected'])->every(fn($item)=>isset($item['plan_checksum'])&&hash_equals($p['plan_checksum'],$item['plan_checksum']));
            if(!$valid||!$p['apply_enabled']){
                $results[]=['batch_id'=>$p['batch_id'],'status'=>'review','reason'=>'historical_bill_preflight_mismatch_or_not_applicable'];continue;
            }
            try{
                $r=$bridge->applyExact($p['batch_id'],$p['source_checksum'],$p['plan_checksum'],$actor,
                    collect($p['selected'])->pluck('shipment_id')->all());
                $created=$r['shipping_created']+$r['handling_created'];
                $results[]=['batch_id'=>$p['batch_id'],'status'=>$created?($p['review']?'applied_with_review':'applied'):($p['review']?'review':'noop'),'shipping_created'=>$r['shipping_created'],'handling_created'=>$r['handling_created']];
            }catch(RuntimeException $e){
                $results[]=['batch_id'=>$p['batch_id'],'status'=>'review','reason'=>'historical_bill_apply_failed'];
            }
        }
        return ['rows'=>$results];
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
            $root=$this->monthlyFinanceRoot($warehouse,$order,$group);
            $p=$root?$this->finance->previewMonthlyShipmentGate($root):($this->isDomesticShipment($group)
                ? $this->previewDomesticShipment($order, $group, collect($snapshot['groups'])->where('order_id',$id)->values())
                : $this->finance->previewHistoricalWarehouseBillGate($order,$key,true,$snapshot));
            $rows[]=['order_id'=>$id,'evidence_key'=>$key,'order_number'=>$order->erp_order_id??$order->internal_order_number,
                'plan_checksum'=>$p['plan_checksum']??null,'blocker'=>$p['blocker']??null,'packages'=>$p['group']['package_count']??1,
                'finance_root_id'=>$root?->id,'finance_root_number'=>$root?->erp_order_id,
                'candidates'=>array_map(fn($c)=>array_intersect_key($c,array_flip(['cost_type','amount','currency','source_amount','source_currency','posting_fx','materialization_status','blocker','shipment_breakdown'])),$p['candidates']),
                'can_apply'=>collect($p['candidates'])->contains(fn($c)=>$c['materialization_status']==='apply'),
                'domestic_shipment'=>$root===null&&$this->isDomesticShipment($group)];
        }
        return ['rows'=>$rows,'production_apply_enabled'=>$this->applyEnabled()];
    }

    /** Apply per order: a stale or conflicted order never stops an independent valid order. */
    public function apply(Warehouse $warehouse, array $selected, Authenticatable $actor): array
    {
        \App\Modules\Finance\Application\BillingManagerLegacyGuard::warehouse($warehouse->code);

        if(!$this->applyEnabled()) throw new RuntimeException('historical_bill_production_apply_disabled');
        $fresh=$this->preview($warehouse,$selected);$plans=collect($fresh['rows'])->keyBy('order_id');$results=[];$processedRoots=[];
        foreach($selected as $item){
            $id=(int)$item['order_id'];$p=$plans[$id];
            if(!$p['plan_checksum']||!hash_equals($p['plan_checksum'],(string)$item['plan_checksum'])||!$p['can_apply']){
                $results[]=['order_id'=>$id,'status'=>'review','reason'=>'historical_bill_preflight_mismatch_or_not_applicable'];continue;
            }
            if($p['finance_root_id']!==null&&isset($processedRoots[$p['finance_root_id']])){
                $results[]=['order_id'=>$id,'status'=>'noop','applied_count'=>0,'blocked_count'=>0];continue;
            }
            try{
                $r=$p['finance_root_id']!==null
                    ? $this->finance->applyMonthlyShipmentGate(Order::query()->findOrFail($p['finance_root_id']),(string)$item['plan_checksum'],$actor)
                    : ($p['domestic_shipment']
                    ? $this->applyDomesticShipment($id, (string)$item['evidence_key'], (string)$item['plan_checksum'], $actor)
                    : $this->finance->applyHistoricalWarehouseBillGate(Order::query()->findOrFail($id),(string)$item['evidence_key'],(string)$item['plan_checksum'],true,true,$actor));
                if($p['finance_root_id']!==null)$processedRoots[$p['finance_root_id']]=true;
                $results[]=['order_id'=>$id,'status'=>count($r['blocked'])?'applied_with_review':(count($r['applied'])?'applied':'noop'),'applied_count'=>count($r['applied']),'blocked_count'=>count($r['blocked'])];
            }catch(\RuntimeException $e){
                $code=$e->getMessage();
                $results[]=['order_id'=>$id,'status'=>'review','reason'=>preg_match('/^historical_bill_[a-z_]+$/D',$code)?$code:'historical_bill_apply_failed'];
            }
        }
        return ['rows'=>array_map(fn($r)=>$r+['order_number'=>$plans[$r['order_id']]['order_number']??null,'finance_root_number'=>$plans[$r['order_id']]['finance_root_number']??null],$results)];
    }

    private function monthlyFinanceRoot(Warehouse $warehouse,Order $order,array $group):?Order
    {
        if($group['match_status']!=='shipment_match'||$group['accounting_scope']!=='customer_accounting'
            ||($this->isDomesticShipment($group)&&$order->fulfillment_parent_id===null&&!$order->fulfillmentChildren()->exists()))return null;
        $detail=$this->shipmentRows($warehouse,[$group])[0]??null;
        if(!$detail||!$detail['shipment_confirmed']||$detail['fee_state']!=='recorded')return null;
        return $order->fulfillment_parent_id!==null?Order::query()->find($order->fulfillment_parent_id):$order;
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
