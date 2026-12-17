<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\PaymentAuthorityService;
use App\Modules\Orders\Application\PaymentAuthorityState;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

/** Same paid-order cohort numerator and denominator; not a defective-unit estimate. */
final class PaidSalesCohort
{
    public function __construct(private readonly PaymentAuthorityService $payment){}

    public function read(User $actor,TicketReportPeriod $p):array
    {
        if(!ClaimLedger::allows($actor))return [];
        $orders=Order::query()->where('order_kind','customer')->whereNull('fulfillment_parent_id')
            ->when(!$actor->can('system.permissions.manage'),fn($q)=>$q->whereNull('archived_at'))
            ->whereHas('financials',fn($q)=>$q->where('paid_at','>=',$p->startUtc)->where('paid_at','<',$p->endUtc))
            ->orderBy('id')->limit(3001)->get();
        abort_if($orders->count()>3000,422,'付费销售批次超过3000单，请缩小日期范围。');
        $states=$this->payment->statesFor($orders);
        $ids=$orders->filter(fn($o)=>($states[$o->id]??null)===PaymentAuthorityState::Paid)->pluck('id');
        $items=DB::table('order_items')->whereIn('order_id',$ids)->where('quantity','>',0)
            ->orderBy('id')->limit(12001)->get(['id','sku','source_sku','quantity']);
        abort_if($items->count()>12000,422,'付费商品行超过安全范围，请缩小日期。');
        // Latest recorded diagnosis per original line as observed now, without counting duplicate events.
        $diagnoses=DB::table('support_ticket_diagnoses')->whereIn('order_item_id',$items->pluck('id'))
            ->orderByDesc('id')->limit(30001)->get(['id','order_item_id','responsibility','category','verified_defective_units']);
        abort_if($diagnoses->count()>30000,422,'质量记录超过安全范围。');
        $latest=$diagnoses->unique('order_item_id')->keyBy('order_item_id');
        $groups=[];
        foreach($items as $item){
            $sku=$item->source_sku?:$item->sku;
            if(blank($sku))continue;
            $groups[$sku]??=['sku'=>$sku,'paid_units'=>0,'paid_lines'=>0,'factory_issue_lines'=>0,'verified_defective_units'=>0,'unknown_defect_lines'=>0];
            $groups[$sku]['paid_units']+=(int)$item->quantity;$groups[$sku]['paid_lines']++;
            $d=$latest->get($item->id);
            if($d&&$d->responsibility==='factory'&&in_array($d->category,['charging','function','structure','appearance','packaging'],true)){
                $groups[$sku]['factory_issue_lines']++;
                if($d->verified_defective_units===null||(int)$d->verified_defective_units>(int)$item->quantity)$groups[$sku]['unknown_defect_lines']++;
                else $groups[$sku]['verified_defective_units']+=(int)$d->verified_defective_units;
            }
        }
        foreach($groups as &$g){
            $g['affected_line_pct']=round($g['factory_issue_lines']*100/$g['paid_lines'],2);
            $g['verified_defect_pct']=round($g['verified_defective_units']*100/$g['paid_units'],2);
        }
        unset($g);
        return array_values($groups);
    }
}
