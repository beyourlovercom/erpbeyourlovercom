<?php
namespace App\Modules\Finance\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class BillingManagerTrends
{
    public const MODES=['actual','customer','assessment'];
    private function ratio(?int $fee,?int $sales):?float
    {
        return $fee===null||$sales===null||$sales<=0?null:(float)DecimalMoney::round(bcdiv(bcmul((string)$fee,'100',0),(string)$sales,8),2);
    }
    public function records(array $warehouseIds,string $start,string $end,bool $includeDetails=false):array
    {
        // Current pointer and latest revision joined once; an old version is never a fallback.
        $latest=DB::table('warehouse_bill_fee_evidence')->selectRaw('MAX(id) as id')->groupBy('version_id');
        $rows=DB::table('warehouse_monthly_bills as b')->join('warehouse_monthly_bill_versions as v',fn($j)=>$j->on('v.id','=','b.current_version_id')->on('v.bill_id','=','b.id'))
            ->leftJoin('warehouse_bill_fee_evidence as e',fn($j)=>$j->on('e.version_id','=','v.id')->on('e.sha256','=','v.sha256')->whereIn('e.id',$latest))
            ->whereIn('b.warehouse_id',$warehouseIds)->whereBetween('b.settlement_month',[$start.'-01',$end.'-01'])
            ->get(array_merge(['b.id as slot_id','b.warehouse_id','b.settlement_month','b.generation','v.id as version_id','v.version_no','v.approved_at','v.sha256','v.currency','v.declared_amount','e.id as evidence_id','e.revision','e.customer_fen','e.kol_fen','e.independent_fen','e.customer_head_fen','e.kol_head_fen','e.fourpx_fen','e.summary'],$includeDetails?['e.payload']:[]));
        $salesLatest=DB::table('logistics_cost_snapshots')->where('source','website')->where('state','published')->whereBetween('month',[$start,$end])->selectRaw('MAX(id) as id')->groupBy('month');
        $sales=DB::table('logistics_cost_snapshots')->whereIn('id',$salesLatest)->get(['month','id','payload','published_at'])->keyBy('month');
        $receipts=[];$domesticObservations=[];
        if($rows->isNotEmpty()){
            // Read only the newest receipt for each current slot, never use a replaced version.
            $ids=DB::table('audit_records')->where('action','billing.current_approved_orders_synced')->where('entity_type','warehouse_monthly_bill')->whereIn('entity_id',$rows->pluck('slot_id')->map(fn($id)=>(string)$id))->selectRaw('MAX(id) as id')->groupBy('entity_id');
            foreach(DB::table('audit_records')->whereIn('id',$ids)->get(['entity_id','after','created_at']) as $a){
                $d=json_decode($a->after??'{}',true,512,JSON_THROW_ON_ERROR);
                $receipts[$a->entity_id]=$d+['observed_at'=>$a->created_at];
            }
        }
        if($rows->isNotEmpty()&&DB::table('warehouses')->whereIn('id',$warehouseIds)->where('code','FACTORY')->exists()){
            $ids=DB::table('audit_records')->where('action',DomesticBillClassificationSnapshot::ACTION)->where('entity_type','warehouse_monthly_bill')->whereIn('entity_id',$rows->pluck('slot_id')->map(fn($id)=>(string)$id))->selectRaw('MAX(id) as id')->groupBy('entity_id');
            foreach(DB::table('audit_records')->whereIn('id',$ids)->get(['entity_id','after','created_at']) as $a){
                $d=json_decode($a->after??'{}',true,512,JSON_THROW_ON_ERROR);$domesticObservations[$a->entity_id]=$d+['observed_at'=>$a->created_at];
            }
        }
        $out=[];
        foreach($rows as $row){
            $month=substr($row->settlement_month,0,7);$s=$sales->get($month);
            $sp=$s?json_decode($s->payload,true,512,JSON_THROW_ON_ERROR):[];
            // Legacy snapshots cannot assert strict pagination; a newer incomplete snapshot is not bypassed.
            $salesFen=($sp['complete']??false)===true&&($sp['pagination_verified']??false)===true&&is_int($sp['known_sales_fen']??null)?$sp['known_sales_fen']:null;
            $e=$row->approved_at&&$row->evidence_id; $payload=$e?json_decode($row->summary,true,512,JSON_THROW_ON_ERROR):[];
            $detail=$e&&$includeDetails?json_decode($row->payload,true,512,JSON_THROW_ON_ERROR):[];
            $receipt=$receipts[$row->slot_id]??null;
            if(!$row->approved_at||!$receipt||(int)($receipt['version_id']??0)!==(int)$row->version_id||($receipt['source_checksum']??null)!==$row->sha256)$receipt=null;
            $sync=$receipt?array_intersect_key($receipt,array_flip(['selected_shipments','matched_native','fulfillment_native','remaining_native','currency','observed_at'])):null;
            $domestic=$domesticObservations[$row->slot_id]??null;
            if(!$row->approved_at||!$domestic||(int)($domestic['version_id']??0)!==(int)$row->version_id||($domestic['sha256']??null)!==$row->sha256||($domestic['parser_revision']??null)!=='domestic-classification-v1')$domestic=null;
            if($domestic)$domestic['observed_customer_ratio']=$this->ratio($domestic['customer_fen'],$salesFen);

            $out[$row->warehouse_id][$month]=['month'=>$month,'warehouse_id'=>(int)$row->warehouse_id,'version_id'=>(int)$row->version_id,'version_no'=>(int)$row->version_no,'currency'=>$row->currency,'declared_amount'=>$row->declared_amount,'sync_receipt'=>$sync,'domestic_observation'=>$domestic,'native'=>$payload['native']??null,'evidence_id'=>$e?(int)$row->evidence_id:null,'revision'=>$e?(int)$row->revision:null,'state'=>!$row->approved_at?'pending':($e?'verified':'fee_pending'),
                'customer_fen'=>$e?(int)$row->customer_fen:null,'kol_fen'=>$e?(int)$row->kol_fen:null,'independent_fen'=>$e?(int)$row->independent_fen:null,'head_fen'=>$e&&$row->customer_head_fen!==null?(int)$row->customer_head_fen:null,'kol_head_fen'=>$e&&$row->kol_head_fen!==null?(int)$row->kol_head_fen:null,'fourpx_fen'=>$e&&$row->fourpx_fen!==null?(int)$row->fourpx_fen:null,'sales_fen'=>$salesFen,'sales_observed_at'=>$s?->published_at,'sales_snapshot_id'=>$s?->id,'fx'=>$payload['fx']??null,'independent_breakdown'=>$payload['cny_fen']??null,'shipment_bridge'=>$payload['shipment_bridge']??null,'customer_units'=>$payload['customer_units']??null,'kol_units'=>$payload['kol_units']??null,'matched_rows'=>$detail['physical_bridge']['matched_rows']??[]];
        }
        $salesMap=[];foreach($sales as $m=>$s){$p=json_decode($s->payload,true,512,JSON_THROW_ON_ERROR);$salesMap[$m]=['sales_fen'=>($p['complete']??false)===true&&($p['pagination_verified']??false)===true&&is_int($p['known_sales_fen']??null)?$p['known_sales_fen']:null,'sales_observed_at'=>$s->published_at,'sales_snapshot_id'=>$s->id];}
        return ['warehouses'=>$out,'sales'=>$salesMap];
    }
    public function year(int $warehouse,int $year,string $mode):array
    {
        if(!in_array($mode,self::MODES,true)||$year<2001||$year>2099)throw new \InvalidArgumentException('Invalid trend selection');
        $data=$this->records([$warehouse],($year-1).'-12',$year.'-12');
        $rows=[];$prev=null;$sum=0;$covered=0;$weightedFee=0;$weightedSales=0;$ratioMonths=0;
        for($i=0;$i<=12;$i++){
            $m=$i===0?($year-1).'-12':sprintf('%04d-%02d',$year,$i);
            $r=$data['warehouses'][$warehouse][$m]??(['month'=>$m,'state'=>'empty','customer_fen'=>null,'kol_fen'=>null,'head_fen'=>null,'independent_fen'=>null,'version_id'=>null]+($data['sales'][$m]??['sales_fen'=>null,'sales_observed_at'=>null,'sales_snapshot_id'=>null]));
            $c=$r['customer_fen'];$k=$r['kol_fen'];$h=$r['head_fen'];
            $fee=match($mode){'actual'=>$c!==null&&$k!==null?$c+$k:null,'customer'=>$c,'assessment'=>$c!==null&&$h!==null?$c+$h:null};
            $ratio=$this->ratio($fee,$r['sales_fen']);
            $r['ratio_reason']=match(true){
                $r['state']==='empty'=>'bill_missing',
                $r['state']==='pending'=>'bill_pending',
                $r['state']==='fee_pending'=>'fee_pending',
                $fee===null=>'head_pending',
                $r['sales_fen']===null=>!empty($r['sales_snapshot_id'])?'sales_incomplete':'sales_missing',
                $r['sales_fen']<=0=>'sales_nonpositive',
                default=>null,
            };
            $r+=['fee_fen'=>$fee,'ratio_percent'=>$ratio,'delta_fen'=>$fee!==null&&($prev['fee_fen']??null)!==null?$fee-$prev['fee_fen']:null,'delta_percent'=>$fee!==null&&($prev['fee_fen']??0)>0?$this->ratio($fee-$prev['fee_fen'],$prev['fee_fen']):null,'delta_pp'=>$ratio!==null&&($prev['ratio_percent']??null)!==null?round($ratio-$prev['ratio_percent'],2):null];
            $prev=$r;
            if($i===0)continue;
            if($fee!==null){$sum+=$fee;$covered++;}
            if($ratio!==null){$weightedFee+=$fee;$weightedSales+=$r['sales_fen'];$ratioMonths++;}
            $rows[]=$r;
        }
        return ['rows'=>$rows,'year'=>$year,'mode'=>$mode,'summary'=>['known_fee_fen'=>$covered?$sum:null,'fee_months'=>$covered,'ratio_months'=>$ratioMonths,'weighted_ratio'=>$ratioMonths?$this->ratio($weightedFee,$weightedSales):null,'comparable_fee_fen'=>$ratioMonths?$weightedFee:null,'comparable_sales_fen'=>$ratioMonths?$weightedSales:null]];
    }
    /** Same current-version projection for the V1.2 source B; a partial subtotal is never a full ratio. */
    public function company(string $start,string $end,bool $includeDetails=false):array
    {
        $warehouses=DB::table('warehouses')->whereIn('code',config('billing_manager.codes'))->pluck('code','id')->all();
        $data=$this->records(array_keys($warehouses),$start,$end,$includeDetails);
        $out=[];
        for($m=CarbonImmutable::parse($start.'-01');$m->format('Y-m')<=$end;$m=$m->addMonth()){
            $month=$m->format('Y-m');$covered=[];$rows=[];$issues=[];$independent=[];$known=['customer'=>0,'kol'=>0];$heads=['customer'=>0,'kol'=>0];$units=['customer'=>0,'kol'=>0];$headComplete=['customer'=>true,'kol'=>true];$fourpx=null;
            foreach($warehouses as $id=>$code){
                $r=$data['warehouses'][$id][$month]??null;
                if(!$r||$r['state']!=='verified'){$issues[]=['code'=>'WAREHOUSE_FEE_PENDING','warehouse'=>$code];continue;}
                $covered[$code]=1;
                $known['customer']+=$r['customer_fen'];$known['kol']+=$r['kol_fen'];
                foreach(['customer'=>'head_fen','kol'=>'kol_head_fen'] as $type=>$key){
                    if($r[$key]===null||$r[$type.'_units']===null)$headComplete[$type]=false;
                    else{$heads[$type]+=$r[$key];$units[$type]+=$r[$type.'_units'];}
                }
                if($code==='FACTORY')$fourpx=$r['fourpx_fen'];
                foreach(['storage','inbound','sea','air','other'] as $key)$independent[$key]=($independent[$key]??0)+($r['independent_breakdown'][$key]??0);
                if($r['shipment_bridge']!=='verified')$issues[]=['code'=>'PHYSICAL_BRIDGE_PENDING','warehouse'=>$code];
                foreach($r['matched_rows'] as $row){
                    $rows[]=$row+['id'=>'bill:'.$r['version_id'].':'.$row['source_sheet'].':'.$row['source_row_number'].':'.$row['fee_type'],'kind'=>$row['fee_type'],'channel'=>$code,'amount_fen'=>(int)DecimalMoney::round(bcmul(bcmul($row['native_amount'],$r['fx']['rate'],8),'100',8),0)];
                }
            }
            $all=count($covered)===count(config('billing_manager.codes'));
            $sales=$data['sales'][$month]['sales_fen']??null;
            $groups=[];
            foreach(['customer','kol'] as $type){
                $allocation=$all&&$headComplete[$type]?$heads[$type]:null;
                $groups[$type]=['fee_fen'=>$covered?$known[$type]:null,'units'=>$units[$type],'missing_fees'=>count(config('billing_manager.codes'))-count($covered),'missing_units'=>$allocation===null?1:0,'allocation_fen'=>$allocation,'total_fen'=>$allocation===null?null:$known[$type]+$allocation];
            }
            $ratio=$this->ratio($groups['customer']['total_fen'],$sales);
            $out[$month]=['summary'=>$groups+['sales_fen'=>$sales,'ratio_percent'=>$ratio,'target_met'=>$ratio===null?null:$groups['customer']['total_fen']*100<$sales*20,'fourpx_known_fen'=>$fourpx,'fourpx_fen'=>$fourpx,'budget_met'=>$fourpx===null?null:$fourpx<=LogisticsCostControl::FOUR_PX_BUDGET,'independent_fen'=>$independent,'unclassified_fees'=>count($issues),'coverage'=>['fees'=>$all,'units'=>$all&&$headComplete['customer']&&$headComplete['kol'],'sales'=>$sales!==null],'usd_to_cny'=>null],'covered'=>$covered,'issues'=>$issues,'details'=>$rows,'known_total_fen'=>$covered?array_sum($known):null,'complete'=>$all&&$issues===[],'actual_month_basis'=>'settlement_month'];
        }
        return $out;
    }
}
