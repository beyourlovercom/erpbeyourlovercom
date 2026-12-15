<?php

namespace App\Modules\Finance\Application;

use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Logistics\Infrastructure\Models\ShipmentAttempt;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Application\WooCommerceStatus;
use Carbon\CarbonImmutable;

final class LogisticsCostErpReader
{
    public function __construct(private readonly FxReferenceSettingsService $fx) {}

    public function fen(?string $amount, ?string $currency): ?int
    {
        if ($amount===null || !preg_match('/^-?\d+(?:\.\d+)?$/D',$amount) || !$currency) return null;
        $r=$this->fx->convertToCny([['currency'=>$currency,'revenue'=>$amount]], true);
        return ($r['available']??false) ? (int)round($r['amount_cny']*100) : null;
    }

    /** Strict reference-FX evidence for new financial snapshots only. */
    public function strictFx(string $currency):?array
    {
        $r=$this->fx->convertToCny([['currency'=>$currency,'revenue'=>'1']],true);
        $c=$r['conversions'][0]??null;
        if(!($r['available']??false)||($r['stale']??false)||!$c||($c['rate_to_cny']??0)<=0)return null;
        return ['currency'=>$currency,'rate'=>number_format((float)$c['rate_to_cny'],8,'.',''),'source'=>$c['source'],'reference_date'=>$r['reference_date']??null,'observed_at'=>now()->toIso8601String()];
    }

    public function period(string $month): array
    {
        $start=CarbonImmutable::createFromFormat('!Y-m',$month,'Asia/Shanghai');
        return [$start->utc(),$start->addMonth()->utc()];
    }

    public function owner(?Order $order): ?string
    {
        if (!$order) return null;
        $visited=[];
        while($order?->fulfillment_parent_id){
            if(isset($visited[$order->id])||count($visited)>=20)return null;
            $visited[$order->id]=true;$order=Order::withTrashed()->find($order->fulfillment_parent_id);
        }
        return match($order?->order_kind?->value) {
            'customer'=>'customer', 'kol_fulfillment'=>'kol', default=>null,
        };
    }

    public function month(string $month): array
    {
        [$from,$to]=$this->period($month);
        $attempts=ShipmentAttempt::query()->with(['order'=>fn($q)=>$q->withTrashed(),'warehouse'])->where('shipped_at','>=',$from)->where('shipped_at','<',$to)->get();
        $shipments=Shipment::query()->with(['order'=>fn($q)=>$q->withTrashed()->with(['items','address']),'warehouse','billingEvidence','overseasHandlingEvidence'])
            ->where('shipped_at','>=',$from)->where('shipped_at','<',$to)->get();
        $fees=[];$lines=[];$details=[];$issues=[];$orders=[];
        $attemptTracks=$attempts->map(fn($a)=>strtoupper(trim((string)$a->tracking_number)))->filter()->countBy();
        $counts=Shipment::query()->whereIn('tracking_number',$shipments->pluck('tracking_number')->filter()->unique())->selectRaw('tracking_number, count(*) as n')->groupBy('tracking_number')->pluck('n','tracking_number');
        foreach($shipments as $s) {
            $type=$this->owner($s->order); $track=strtoupper(trim((string)$s->tracking_number));
            $channel=str_starts_with($track,'4PX')?'4PX':(str_starts_with($track,'WY')?'WY':(preg_match('/速达|speeda|4px/i',(string)$s->carrier)?'':trim((string)$s->carrier)));
            $duplicate=$track==='' || (int)($counts[$s->tracking_number]??0)!==1 || $attemptTracks->has($track);
            if ($duplicate || !$type) $issues[]=['code'=>$duplicate?'TRACKING_UNVERIFIED':'OWNER_UNVERIFIED','id'=>$s->id];
            $order=$s->order;
            $country=$order?->address?->country;
            $ownerId=$type==='kol'?($order?->fulfillment_parent_id?Order::withTrashed()->find($order->fulfillment_parent_id)?->owner_id:$order?->owner_id):null;
            $number=$order?->erp_order_id??$order?->internal_order_number;
            foreach(['shipping'=>$s->billingEvidence,'handling'=>$s->overseasHandlingEvidence] as $kind=>$bill) {
                if ($kind==='handling' && !$bill) continue;
                $fen=!$duplicate&&$bill&&filled($bill->data_source)?$this->fen($bill->actual_cost,$bill->currency):null;
                $fees[]=['id'=>$s->id.':'.$kind,'type'=>$type??'unknown','kind'=>'fulfillment','channel'=>$channel,'amount_fen'=>$fen];
                $details[]=['id'=>$s->id.':'.$kind,'order'=>$number,'date'=>$s->shipped_at?->timezone('Asia/Shanghai')->toDateString(),'country'=>$country,'warehouse'=>$s->warehouse?->code,'channel'=>$channel,'type'=>$type??'unknown','kind'=>$kind,'amount_fen'=>$fen,'source'=>$bill?->data_source??'missing','owner_id'=>$ownerId,'tracking'=>$track!==''?[$track]:[],'fee_type'=>$kind,'identity_verified'=>!$duplicate];
            }
            if ($type && $order) {
                // A physical child owns its own items. Never allocate a root with child shipments as well.
                if (isset($orders[$order->id]) || (!$order->fulfillment_parent_id && $order->fulfillmentChildren()->whereHas('shipment',fn($q)=>$q->whereNotNull('shipped_at'))->exists())) {
                    $issues[]=['code'=>'PHYSICAL_QUANTITY_AMBIGUOUS','id'=>$order->id];
                } else {
                    $orders[$order->id]=true;
                    $units=$order->items->count()&&$order->items->every(fn($i)=>$i->quantity>0)?(int)$order->items->sum('quantity'):null;
                    $lines[]=['id'=>(string)$order->id,'type'=>$type,'units'=>$units];
                }
            }
        }
        // A reset's billing snapshot can retain actual fees even when its old physical quantity
        // was not frozen. Never use today's order quantity for an earlier shipment attempt.
        foreach($attempts as $attempt){
            $track=strtoupper(trim((string)$attempt->tracking_number));
            $type=$this->owner($attempt->order);
            $duplicate=$track==='' || ($attemptTracks[$track]??0)!==1 || Shipment::query()->where('tracking_number',$attempt->tracking_number)->exists();
            $channel=str_starts_with($track,'4PX')?'4PX':(str_starts_with($track,'WY')?'WY':(preg_match('/速达|speeda|4px/i',(string)$attempt->carrier)?'':trim((string)$attempt->carrier)));
            $bill=$attempt->evidence_snapshot['billing']??null;
            $fen=!$duplicate&&is_array($bill)&&filled($bill['data_source']??null)?$this->fen(isset($bill['actual_cost'])?(string)$bill['actual_cost']:null,$bill['currency']??null):null;
            $id='attempt:'.$attempt->id;
            $fees[]=['id'=>$id,'type'=>$type??'unknown','kind'=>'fulfillment','channel'=>$channel,'amount_fen'=>$fen];
            $details[]=['id'=>$id,'order'=>$attempt->order?->erp_order_id??$attempt->order?->internal_order_number,'date'=>$attempt->shipped_at?->timezone('Asia/Shanghai')->toDateString(),'country'=>null,'warehouse'=>$attempt->warehouse?->code,'channel'=>$channel,'type'=>$type??'unknown','kind'=>'shipping','amount_fen'=>$fen,'source'=>'historical_attempt','owner_id'=>$attempt->order?->owner_id,'tracking'=>$track!==''?[$track]:[],'fee_type'=>'shipping','identity_verified'=>!$duplicate];
            $issues[]=['code'=>$duplicate?'HISTORICAL_IDENTITY_REVIEW':'HISTORICAL_QUANTITY_REVIEW','id'=>$id];
            if($type)$lines[]=['id'=>$id,'type'=>$type,'units'=>null];
        }
        $historical=$attempts->count();
        $paid=Order::query()->whereNull('fulfillment_parent_id')->where('order_kind','customer')->whereHas('financials',fn($q)=>$q->where('provider','woocommerce')->where('paid_at','>=',$from)->where('paid_at','<',$to))->with('financials')->get();
        $revenue=0;$missing=0;
        foreach($paid as $o) {
            $f=$o->financials;
            if (!in_array($f->provider_order_status,WooCommerceStatus::REVENUE_STATUSES,true)||$f->reconciliation_status!=='matched'||$f->provider_order_total===null||$f->tax_collected===null||$f->refund_amount===null||($f->refund_amount>0&&$f->refund_tax===null)) {$missing++;continue;}
            $net=bcadd(bcsub(bcsub($f->provider_order_total,$f->tax_collected,4),$f->refund_amount,4),$f->refund_tax??'0',4);
            $fen=$this->fen($net,$f->currency);
            if($fen===null){$missing++;continue;}
            $revenue+=$fen;
        }
        // Coverage here refers only to the ERP-imported paid cohort, not all Woo orders.
        return ['fees'=>$fees,'lines'=>$lines,'details'=>$details,'issues'=>$issues,'known_sales_fen'=>$revenue,'sales_count'=>$paid->count(),'sales_missing'=>$missing,'coverage'=>['fees'=>$shipments->isNotEmpty()&&$historical===0&&$issues===[],'units'=>$shipments->isNotEmpty()&&$historical===0&&$issues===[],'sales'=>$missing===0&&$paid->isNotEmpty()]];
    }
}
