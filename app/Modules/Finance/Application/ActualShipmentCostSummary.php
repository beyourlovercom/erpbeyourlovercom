<?php

namespace App\Modules\Finance\Application;

use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;

/**
 * Read-only roll-up of canonical actual shipment fees.
 * A child owns its shipment evidence; a parent has no extra expense entry.
 * Original currencies stay separate until the existing finance FX gate posts.
 */
final class ActualShipmentCostSummary
{
    public function forOrder(Order $order): array
    {
        $ids=[$order->id];
        if ($order->fulfillment_parent_id===null) {
            $ids=[...$ids,...$order->fulfillmentChildren()->withTrashed()->pluck('id')->all()];
        }
        $shipments=Shipment::query()->with(['order'=>fn($q)=>$q->withTrashed(),'warehouse','billingEvidence','overseasHandlingEvidence'])
            ->whereIn('order_id',$ids)->where(fn($q)=>$q->whereIn('shipment_status',['shipped','delivered'])->orWhereNotNull('shipped_at'))
            ->orderBy('id')->get();
        $tracking=fn($s)=>strtoupper(preg_replace('/\s+/','',trim((string)$s->tracking_number))??'');
        $ambiguous=$shipments->filter(fn($s)=>$tracking($s)!=='')->groupBy($tracking)->filter(fn($rows)=>$rows->count()>1)->keys();
        $rows=[];$totals=[];$missing=0;
        foreach($shipments as $s){
            $fees=[];
            $duplicate=$ambiguous->contains($tracking($s));
            foreach(['shipping'=>$s->billingEvidence,'handling'=>$s->overseasHandlingEvidence] as $category=>$bill){
                if($duplicate||!$bill||$bill->actual_cost===null||blank($bill->currency)||blank($bill->data_source))continue;
                $currency=strtoupper((string)$bill->currency);
                if(!preg_match('/^[A-Z]{3}$/D',$currency))continue;
                $amount=(string)$bill->actual_cost;
                $fees[$category]=['amount'=>$amount,'currency'=>$currency,'invoice'=>$bill->billing_document_number,'source'=>$bill->data_source];
                $totals[$currency]??=['shipping'=>'0.0000','handling'=>'0.0000','total'=>'0.0000'];
                $totals[$currency][$category]=bcadd($totals[$currency][$category],$amount,4);
                $totals[$currency]['total']=bcadd($totals[$currency]['total'],$amount,4);
            }
            $complete=filled($s->tracking_number)&&isset($fees['shipping']);
            if(!$complete)$missing++;
            $rows[]=['shipment_id'=>$s->id,'order_id'=>$s->order_id,'order_number'=>$s->order?->erp_order_id??$s->order?->internal_order_number,
                'role'=>$s->order?->fulfillment_role,'warehouse'=>$s->warehouse?->name,'tracking'=>$s->tracking_number,
                'shipping'=>$fees['shipping']??null,'handling'=>$fees['handling']??null,'freight_complete'=>$complete];
        }
        ksort($totals);
        return ['shipment_count'=>count($rows),'missing_freight_count'=>$missing,'rows'=>$rows,'native_totals'=>$totals,
            'complete_freight'=>count($rows)>0&&$missing===0,'is_parent'=>$order->fulfillment_parent_id===null];
    }
}
