<?php
namespace App\Modules\Logistics\Application\Restock;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

final class TrackingActivity
{
    public function append(string $batch,string $action,?int $actor,string $note): void {
        $name=$actor===null?'系统':(DB::table('users')->where('id',$actor)->value('name')?:'账号 #'.$actor);
        DB::table('scm_tracking_activity')->insert(['batch_id'=>$batch,'action'=>$action,'actor_id'=>$actor,'actor'=>$name,'note'=>$note,'created_at'=>now()]);
    }
    public function projections(): array {
        $users=DB::table('users')->pluck('name','id');
        $actor=fn($id)=>$id===null?'系统':($users[$id]??'账号 #'.$id);
        $out=[];$skuEvents=[];
        $add=function($batch,$key,$action,$name,$note,$date)use(&$out){
            $out[$batch][]=['id'=>$key,'action'=>$action,'actor'=>$name,'note'=>$note??'','createdAt'=>Carbon::parse($date,'UTC')->utc()->toIso8601String()];
        };
        $labels=['note'=>'添加运输备注','import_new'=>'导入备货运单','import_update'=>'更新备货运单','link'=>'关联仓库入库号'];
        foreach(DB::table('scm_tracking_activity')->orderBy('id')->get() as $r)
            $add($r->batch_id,'activity-'.$r->id,$labels[$r->action]??$r->action,$r->actor,$r->note,$r->created_at);
        $nodes=['demand'=>'缺货预警','purchase'=>'采购确认','label'=>'蓝标箱唛','pack'=>'工厂装箱','pickup'=>'物流提货','depart'=>'实际发运','port'=>'抵达目的港','customs'=>'清关完成','delivered'=>'送达海外仓','received'=>'仓库收货','putaway'=>'全部上架','closed'=>'备货结案'];
        foreach(DB::table('scm_tracking_milestones')->get() as $r)
            $add($r->batch_id,'milestone-'.$r->id,'确认'.$nodes[$r->node],$r->actor,($r->actual_on?'实际日期：'.$r->actual_on.'；':'').$r->note,$r->created_at);
        foreach(DB::table('scm_inbound_read_jobs')->get() as $r){
            $states=['done'=>'查询成功','failed'=>'查询失败','queued'=>'待查询','running'=>'查询中'];
            $add($r->batch_id,'job-'.$r->id,'仓库 OpenAPI · '.($states[$r->status]??$r->status),$actor($r->requested_by),$r->reference.($r->message?' · '.$r->message:''),$r->finished_at??$r->created_at);
        }
        foreach(DB::table('scm_tracking_sku_match_audits as a')->leftJoin('products as p','p.id','=','a.product_id')->get(['a.*','p.sku']) as $r)$skuEvents[$r->name_key][]=$r;
        foreach(DB::table('scm_tracking_batches as b')->join('scm_tracking_imports as i','i.id','=','b.import_id')->get(['b.id','b.evidence','i.id as import_id','i.filename','i.uploaded_by','i.created_at']) as $b){
            $existing=$out[$b->id]??[];
            if(!collect($existing)->contains(fn($e)=>in_array($e['action'],['导入备货运单','更新备货运单'],true)))
                $add($b->id,'import-'.$b->import_id,'最近一次运单导入',$actor($b->uploaded_by),$b->filename,$b->created_at);
            $names=[];
            foreach(json_decode($b->evidence,true,512,JSON_THROW_ON_ERROR)['items'] as $item)$names[TrackingSkuMatcher::key($item['name'])]=$item['name'];
            foreach($names as $key=>$name)foreach($skuEvents[$key]??[] as $r)
                $add($b->id,'sku-'.$r->id,'确认 SKU 关联（共享品名）',$actor($r->confirmed_by),$name.' → '.($r->sku??'产品 #'.$r->product_id).'；'.$r->note,$r->created_at);
        }
        foreach(DB::table('scm_inbound_read_links')->get() as $r){
            if(!collect($out[$r->batch_id]??[])->contains(fn($e)=>$e['action']==='关联仓库入库号'))
                $add($r->batch_id,'link-'.$r->batch_id,'现有入库号关联',$actor($r->confirmed_by),$r->warehouse_code.' · '.$r->reference.'；'.$r->note,$r->updated_at);
        }
        foreach($out as &$events)usort($events,fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt'])?:strnatcmp($b['id'],$a['id']));
        unset($events);
        return $out;
    }
}
