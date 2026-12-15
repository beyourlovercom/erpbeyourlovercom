<?php
namespace App\Modules\Finance\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Infrastructure\Models\{Shipment,ShipmentAttempt};
use App\Modules\Orders\Infrastructure\Models\Order;

/** Settlement/charge versus physical shipped-month proof; not an invoice amount source. */
final class BillingManagerShipmentBridge
{
    public function __construct(private readonly LogisticsCostErpReader $erp){}
    public function assess(Warehouse $w,string $month,array $preview):array
    {
        $pending=fn(string $reason)=>['complete'=>false,'reason'=>$reason,'customer_units'=>null,'kol_units'=>null,'matched_rows'=>[]];
        // 007 is a distinct inventory warehouse; owner/finance mapping is not yet approved.
        if($w->code==='FACTORY')return $pending('DOMESTIC_WAREHOUSE_MAPPING_PENDING');
        if($preview['status']!=='parsed')return $pending('MANUAL_CHARGE_BRIDGE_PENDING');
        $rows=array_values(array_filter($preview['rows']??[],fn($r)=>in_array($r['category']??'', ['shipping','parcel_outbound'],true)));
        if(!$rows)return $pending('NO_VERIFIED_CHARGE_ROWS');
        [$from,$to]=$this->erp->period($month);
        $shipments=Shipment::query()->where('warehouse_id',$w->id)->where('shipped_at','>=',$from)->where('shipped_at','<',$to)
            ->with(['order'=>fn($q)=>$q->withTrashed()->with('items')])->get();
        if($shipments->isEmpty()||ShipmentAttempt::query()->where('warehouse_id',$w->id)->where('shipped_at','>=',$from)->where('shipped_at','<',$to)->exists())return $pending('PHYSICAL_COHORT_INCOMPLETE');
        $tracks=$shipments->groupBy(fn($s)=>strtoupper(trim((string)$s->tracking_number)));
        $global=Shipment::query()->whereIn('tracking_number',$shipments->pluck('tracking_number')->filter()->unique())->selectRaw('tracking_number, count(*) as n')->groupBy('tracking_number')->pluck('n','tracking_number');
        $history=ShipmentAttempt::query()->whereIn('tracking_number',$shipments->pluck('tracking_number')->filter()->unique())->exists();
        if($history)return $pending('HISTORICAL_TRACKING_CONFLICT');
        $seenOrders=[];$byTrack=[];$units=['customer'=>0,'kol'=>0];
        foreach($shipments as $s){
            $o=$s->order;$t=strtoupper(trim((string)$s->tracking_number));
            if(!$o||$t===''||$tracks[$t]->count()!==1||(int)($global[$s->tracking_number]??0)!==1||isset($seenOrders[$o->id])||(!$o->fulfillment_parent_id&&$o->fulfillmentChildren()->whereHas('shipment',fn($q)=>$q->whereNotNull('shipped_at'))->exists())||$o->items->isEmpty()||!$o->items->every(fn($i)=>$i->quantity>0))return $pending('PHYSICAL_QUANTITY_OR_IDENTITY_AMBIGUOUS');
            $owner=$this->erp->owner($o);if(!in_array($owner,['customer','kol'],true))return $pending('OWNER_UNVERIFIED');
            $seenOrders[$o->id]=true;$qty=(int)$o->items->sum('quantity');$units[$owner]+=$qty;
            $byTrack[$t]=['shipment_id'=>$s->id,'order_id'=>$o->id,'order'=>$o->erp_order_id??$o->internal_order_number,'owner'=>$owner,'units'=>$qty,'date'=>$s->shipped_at->timezone('Asia/Shanghai')->toDateString(),'aliases'=>array_values(array_filter([$o->erp_order_id,$o->internal_order_number,$o->external_order_number]))];
        }
        $covered=[];$seen=[];$matched=[];$quantityProof=[];$native=['customer'=>'0.0000','kol'=>'0.0000'];
        foreach($rows as $r){
            $t=strtoupper(trim((string)($r['tracking_number']??'')));$s=$byTrack[$t]??null;
            $reference=trim((string)($r['source_order_reference']??''));
            $identity=$r['category'].':'.$t;
            if(!$s||isset($seen[$identity])||substr((string)$r['charged_on'],0,7)!==$month||($reference!==''&&!in_array($reference,$s['aliases'],true)))return $pending('CHARGE_DATE_OR_IDENTITY_REVIEW');
            $observedQty=(int)($r['quantity']??0);
            if($observedQty>0){
                if($observedQty!==$s['units'])return $pending('ORIGINAL_AND_ERP_QUANTITY_CONFLICT');
                $quantityProof[$t]=$observedQty;
            }
            $seen[$identity]=true;$covered[$t][$r['category']]=true;
            $native[$s['owner']]=bcadd($native[$s['owner']],(string)$r['charge_amount'],4);
            $matched[]=['tracking'=>[$t],'order'=>$s['order'],'type'=>$s['owner'],'warehouse'=>$w->code,'date'=>$r['charged_on'],'shipped_date'=>$s['date'],'shipment_id'=>$s['shipment_id'],'order_id'=>$s['order_id'],'fee_type'=>$r['category']==='parcel_outbound'?'handling':'shipping','native_amount'=>(string)$r['charge_amount'],'identity_verified'=>true,'source'=>'current_bill_version','source_sheet'=>$r['source_sheet'],'source_row_number'=>$r['source_row_number']];
        }
        foreach($byTrack as $t=>$s){if(!isset($covered[$t]['shipping']))return $pending('CHARGE_COVERAGE_DIFFERENCE');if(!isset($quantityProof[$t]))return $pending('ORIGINAL_QUANTITY_EVIDENCE_MISSING');}
        return ['complete'=>true,'reason'=>null,'customer_units'=>$units['customer'],'kol_units'=>$units['kol'],'native'=>$native,'matched_rows'=>$matched,'physical'=>array_values(array_map(fn($r)=>array_diff_key($r,['aliases'=>true]),$byTrack))];
    }
}
