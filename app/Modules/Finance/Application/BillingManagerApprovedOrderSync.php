<?php
namespace App\Modules\Finance\Application;

use App\Modules\Inventory\Infrastructure\Models\{Warehouse,WarehouseBillImportBatch};
use App\Modules\Inventory\Infrastructure\WarehouseCost\{ExactShipmentBillBridgeService,HistoricalWarehouseBillOrderPreview};
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use Illuminate\Contracts\Auth\Authenticatable;
use RuntimeException;

final class BillingManagerApprovedOrderSync
{
    public function __construct(private readonly BillingManagerArchive $archive,private readonly HistoricalWarehouseBillOrderPreview $matcher,private readonly ExactShipmentBillBridgeService $bridge,private readonly LogisticsCostErpReader $owners){}
    public function run(string $code,string $month,Authenticatable $actor,bool $apply=false,?int $version=null,?string $plan=null):array
    {
        $archive=$this->archive;$matcher=$this->matcher;$bridge=$this->bridge;$owners=$this->owners;
            $provider=['US-NY'=>'speeda-us-ny','US-LA'=>'moreplus'][$code]??null;
            if(!$provider||!preg_match('/^2026-(0[1-9]|1[0-2])$/D',$month)||!config('billing_manager.enabled')||!config('billing_manager.finance_enabled')||!$actor->is_active||!$actor->can('billing.review')||!$actor->can('accounting.view')||!$actor->can('analysis.view'))throw new RuntimeException('approved_bill_sync_scope_denied');
            $w=Warehouse::query()->where('code',$code)->sole();$v=$archive->current($w->id,$month);
            if(!$v||!$v->approved_at||!$v->approved_by)throw new RuntimeException('approved_bill_sync_requires_current_approval');
            $archive->verify($v);
            $batch=WarehouseBillImportBatch::query()->where('warehouse_id',$w->id)->where('provider',$provider)->where('source_checksum',$v->sha256)->where('status','applied')->get();
            if($batch->count()!==1)throw new RuntimeException('approved_bill_sync_legacy_source_pending');
            $batch=$batch->first();
            $groups=collect($matcher->applied()['groups'])->filter(fn($g)=>$g['source_checksum']===$v->sha256&&$g['warehouse_id']===$w->id);
            $candidates=$groups->where('match_status','shipment_match')->pluck('shipment_id')->filter()->unique()->values()->all();
            $ids=Shipment::query()->whereKey($candidates)->with('order')->get()->filter(fn($s)=>$s->shipped_at&&$s->shipped_at->timezone('Asia/Shanghai')->year===2026&&in_array($owners->owner($s->order),['customer','kol'],true))->pluck('id')->all();
            if(!$ids)throw new RuntimeException('approved_bill_sync_no_exact_shipment');
            $p=$bridge->preview($batch->id,$ids);
            $blocked=collect(array_merge($p['groups']['shipping'],$p['groups']['parcel_outbound'],$p['groups']['other']))->where('decision','review')->pluck('shipment_id')->filter()->unique()->all();
            $ids=array_values(array_diff($ids,$blocked));sort($ids);
            if(!$ids)throw new RuntimeException('approved_bill_sync_no_conflict_free_shipment');
            $p=$bridge->preview($batch->id,$ids);
            $matched='0.0000';
            foreach(array_merge($p['groups']['shipping'],$p['groups']['parcel_outbound']) as $row)if(in_array($row['decision'],['ready','skip'],true))$matched=bcadd($matched,$row['amount'],4);
            $fulfillment=bcadd((string)$batch->shipping_total,(string)$batch->parcel_outbound_total,4);
            $report=['matched_native'=>$matched,'remaining_native'=>bcsub($fulfillment,$matched,4),'currency'=>$v->currency,'warehouse'=>$code,'month'=>$month,'version_id'=>(int)$v->id,'batch_id'=>$batch->id,'source_checksum'=>$v->sha256,'plan_checksum'=>$p['plan_checksum'],'selected_shipments'=>count($ids),'groups_total'=>$groups->count(),'groups_not_selected'=>$groups->count()-count($ids),'shipping'=>$p['shipping'],'handling'=>$p['parcel_outbound'],'other'=>$p['other']];
            if($apply){
                if((string)$v->id!==(string)$version||!hash_equals($p['plan_checksum'],(string)$plan))throw new RuntimeException('approved_bill_sync_explicit_plan_required');
                $r=$bridge->applyApprovedCurrent($w->id,$month,(int)$v->id,$batch->id,$v->sha256,$p['plan_checksum'],$actor,$ids);
                $report+=['shipping_created'=>$r['shipping_created'],'handling_created'=>$r['handling_created']];
            }
        return $report;
    }
}
