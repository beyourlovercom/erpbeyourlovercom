<?php

namespace App\Modules\Finance\Application;

use App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch;
use App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportRow;
use App\Modules\Logistics\Infrastructure\Models\Shipment;

/** Existing applied warehouse invoice rows, read-only. Charge date is not shipment date. */
final class LogisticsCostWarehouseBillReader
{
    public function __construct(private readonly LogisticsCostErpReader $erp){}

    public function month(string $month):array
    {
        $from=$month.'-01';$to=\Carbon\CarbonImmutable::parse($from)->addMonth()->toDateString();
        $rows=WarehouseBillImportRow::query()->where('charged_on','>=',$from)->where('charged_on','<',$to)
            ->whereHas('batch',fn($q)=>$q->where('status','applied')->whereIn('provider',['moreplus','speeda-us-ny','tianyun-de']))
            ->with(['batch.warehouse'])->orderBy('id')->get();
        $fees=[];$details=[];$issues=[];$covered=[];$seen=[];
        foreach($rows as $r){
            $b=$r->batch;$code=$b->warehouse?->code;
            $id='warehouse-bill:'.$r->id;
            $conflict=$b->invoice_number && WarehouseBillImportBatch::query()->where('provider',$b->provider)->where('warehouse_id',$b->warehouse_id)->where('invoice_number',$b->invoice_number)->where('id','!=',$b->id)->exists();
            $key=hash('sha256',json_encode([$b->provider,$b->warehouse_id,$r->category,$r->row_hash]));
            $duplicate=isset($seen[$key]);$seen[$key]=true;
            $kind=in_array($r->category,['shipping','parcel_outbound'],true)?'fulfillment':'other';
            $type='other';$ownerId=null;$number=null;$country=null;
            if($kind==='fulfillment'){
                $matches=$r->tracking_number?Shipment::query()->where('warehouse_id',$b->warehouse_id)->where('tracking_number',$r->tracking_number)->with(['order'=>fn($q)=>$q->withTrashed()->with('address')])->limit(2)->get():collect();
                $order=$matches->count()===1?$matches->first()->order:null;
                $type=$this->erp->owner($order)??'unknown';$ownerId=$order?->owner_id;$number=$order?->erp_order_id??$order?->internal_order_number;$country=$order?->address?->country;
                if($type==='unknown')$issues[]=['id'=>$id,'code'=>'WAREHOUSE_OWNER_REVIEW'];
            }
            $fen=$conflict||$duplicate?null:$this->erp->fen((string)$r->charge_amount,$b->currency);
            if($conflict||$duplicate)$issues[]=['id'=>$id,'code'=>$conflict?'WAREHOUSE_INVOICE_VERSION_CONFLICT':'WAREHOUSE_DUPLICATE_REVIEW'];
            if($fen===null&&!$conflict&&!$duplicate)$issues[]=['id'=>$id,'code'=>'WAREHOUSE_FX_REVIEW'];
            $fees[]=['id'=>$id,'type'=>$type,'kind'=>$kind,'channel'=>$code??'','amount_fen'=>$fen];
            $details[]=['id'=>$id,'order'=>$number,'date'=>$r->charged_on?->toDateString(),'country'=>$country,'warehouse'=>$code,'channel'=>$code??'','type'=>$type,'kind'=>$kind,'amount_fen'=>$fen,'source'=>'warehouse_applied_bill','owner_id'=>$ownerId,'tracking'=>$r->tracking_number?[$r->tracking_number]:[],'native_amount'=>(string)$r->charge_amount,'currency'=>$b->currency,'invoice_number'=>$b->invoice_number,'fee_type'=>$r->category==='parcel_outbound'?'handling':$r->category,'identity_verified'=>!$conflict&&!$duplicate];
            if($code)$covered[$code]=($covered[$code]??0)+1;
        }
        // Presence of a charge in the period is not proof that the warehouse's whole month was invoiced.
        return ['fees'=>$fees,'details'=>$details,'issues'=>$issues,'covered'=>$covered,'complete'=>false,'date_basis'=>'warehouse charge date'];
    }
}
