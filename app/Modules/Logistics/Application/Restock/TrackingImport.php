<?php
namespace App\Modules\Logistics\Application\Restock;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

final class TrackingImport
{
    public function records(): array
    {
        $manual=DB::table('scm_tracking_milestones')->orderBy('id')->get()->groupBy('batch_id');
        $skuMatches=app(TrackingSkuMatcher::class)->projections();
        $warehouseEvidence=app(WarehouseReceiptEvidence::class)->projections();
        $inboundLinks=app(InboundReadSync::class)->links();
        $activityLog=app(TrackingActivity::class)->projections();
        $restockLinks=DB::table('independent_restock_scm_links as l')->join('independent_restock_orders as o','o.id','=','l.order_id')->get(['l.batch_id','o.id','o.reference'])->keyBy('batch_id');
        return DB::table('scm_tracking_batches as b')->join('scm_tracking_imports as i','i.id','=','b.import_id')->orderBy('b.created_at')->orderBy('b.id')->get(['b.id','b.evidence','i.filename','i.id as version_id'])->map(function($r) use ($manual,$skuMatches,$warehouseEvidence,$inboundLinks,$activityLog,$restockLinks){
            $evidence=json_decode($r->evidence,true,512,JSON_THROW_ON_ERROR);
            foreach($evidence['items'] as &$item)$item['skuMatch']=$skuMatches[TrackingSkuMatcher::key($item['name'])]??null;
            unset($item);
            $activity=$evidence['lastActivityOn']??max($evidence['ship'],$evidence['arrived']??'');
            $events=[];
            foreach($manual->get($r->id,collect()) as $event){
                $events[$event->node]=['date'=>$event->actual_on??'','actor'=>$event->actor,'note'=>$event->note,'source'=>'人工确认','recordedAt'=>(string)$event->created_at];
            }
            $lastManual=$manual->get($r->id,collect())->max('created_at');
            $activity=max($activity,$lastManual?substr((string)$lastManual,0,10):'');
            $link=$inboundLinks[$r->id]??null;
            $observations=app(WarehouseReceiptEvidence::class)->forBatch($evidence,$warehouseEvidence[$r->id]??[],$link);
            $matches=array_values(array_filter($observations,fn($e)=>$e['kind']==='provider_match'));
            $verified=count($matches)===1?$matches[0]:null;
            $canClose=$link!==null&&$verified!==null&&$evidence['qty']>0&&$verified['received']===$evidence['qty']&&$verified['putaway']===$evidence['qty']&&($verified['damaged']??null)===0&&$verified['reference']===$link['reference'];
            $historical=$activity < now()->subMonthsNoOverflow(3)->toDateString();
            return ['id'=>$r->id,...$evidence,'filename'=>$r->filename,'versionId'=>$r->version_id,'activityLog'=>$activityLog[$r->id]??[],
                'restockLink'=>isset($restockLinks[$r->id])?['id'=>$restockLinks[$r->id]->id,'reference'=>$restockLinks[$r->id]->reference]:null,'inboundLink'=>$inboundLinks[$r->id]??null,'inboundWarehouseOptions'=>app(InboundReadSync::class)->warehouseOptions($evidence),'warehouseEvidence'=>$observations,'canClose'=>$canClose&&!$historical&&!isset($events['closed']),'manualEvents'=>$events,'sourceActivityOn'=>$evidence['lastActivityOn']??max($evidence['ship'],$evidence['arrived']??''),'lastActivityOn'=>$activity,'historicallyCompleted'=>$historical];
        })->all();
    }
    private function tokens(string $s): array {
        return array_values(array_unique(array_filter(preg_split('/\s+/u',strtoupper(trim($s))),fn($x)=>strlen($x)>=6)));
    }
    public function plan(array $incoming,array $existing): array
    {
        $out=[];$seen=[];$matched=[];
        foreach($incoming as $b){
            $tokens=$this->tokens($b['tracking']);$hits=[];$near=[];
            foreach($existing as $old){
                if(array_intersect($tokens,$this->tokens($old['tracking'])))$hits[]=$old;
                elseif($b['ship']===$old['ship']&&$b['warehouse']===$old['warehouse'])$near[]=$old;
            }
            $action='new';$reason='';$id=null;$previous=null;
            if(!$tokens||array_intersect($tokens,$seen)){$action='conflict';$reason='追踪号缺失或在本文件多个批次重复';}
            elseif(count($hits)>1){$action='conflict';$reason='追踪号匹配多个既有批次';}
            elseif(count($hits)===1){
                $old=$hits[0];$id=$old['id'];$previous=['arrived'=>$old['arrived'],'remark'=>$old['remark'],'tracking'=>$old['tracking'],'filename'=>$old['filename']??''];
                $identity=fn($v)=>array_map(fn($i)=>[$i['name'],$i['qty'],$i['boxes']],$v['items']);
                $a=$identity($b);$c=$identity($old);sort($a);sort($c);
                if(isset($matched[$id])||$b['ship']!==$old['ship']||$b['warehouse']!==$old['warehouse']||$b['qty']!==$old['qty']||$b['boxes']!==$old['boxes']||$a!==$c||($old['arrived']!==''&&$b['arrived']!==''&&$old['arrived']!==$b['arrived'])){
                    $action='conflict';$reason='批次仓库、日期或数量有变更，须人工复核';
                }else{
                    if($b['arrived']==='')$b['arrived']=$old['arrived'];
                    if($b['remark']==='')$b['remark']=$old['remark'];
                    $b['tracking']=implode("\n",array_values(array_unique(array_merge(preg_split('/\R/u',$old['tracking']),preg_split('/\R/u',$b['tracking'])))));
                    // A full workbook re-upload is not a new business event. Only changed evidence resets the inactivity clock.
                    $changed=false;
                    foreach(['arrived','remark','tracking','channelRaw','country','site','department'] as $field){
                        if(($b[$field]??'')!==($old[$field]??''))$changed=true;
                    }
                    $b['lastActivityOn']=$changed?now()->toDateString():($old['sourceActivityOn']??max($old['ship'],$old['arrived']??''));

                    $action='update';$matched[$id]=true;
                }
            }elseif($near){$action='conflict';$reason='同日同仓存在其他批次但追踪号不同，须人工复核';}
            $seen=array_merge($seen,$tokens);
            $out[]=['action'=>$action,'reason'=>$reason,'id'=>$id,'batch'=>$b,'previous'=>$previous];
        }
        return $out;
    }
    public function preview(array $incoming,string $hash): array
    {
        $duplicate=DB::table('scm_tracking_imports')->where('sha256',$hash)->exists();
        $plan=$duplicate?[]:$this->plan($incoming,$this->records());
        return ['duplicate'=>$duplicate,'plan'=>$plan,'revision'=>(int)DB::table('scm_tracking_imports')->max('id')];
    }
    public function apply(array $incoming,string $hash,string $name,string $original,int $user,int $revision): array
    {
        return Cache::lock('scm-tracking-import',30)->block(5,fn()=>DB::transaction(function()use($incoming,$hash,$name,$original,$user,$revision){
            $p=$this->preview($incoming,$hash);
            if($p['duplicate'])return ['duplicate'=>true,'count'=>0];
            if($p['revision']!==$revision)throw new RuntimeException('已有新版本导入，请重新预览');
            if(collect($p['plan'])->contains(fn($x)=>$x['action']==='conflict'))throw new RuntimeException('存在冲突，未保存任何记录');
            $now=now();
            $version=DB::table('scm_tracking_imports')->insertGetId(['sha256'=>$hash,'filename'=>$name,'uploaded_by'=>$user,'original_base64'=>$original,'snapshot'=>json_encode($incoming,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'created_at'=>$now,'updated_at'=>$now]);
            $batchIds=[];
            foreach($p['plan'] as $x){
                $values=['evidence'=>json_encode($x['batch'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'import_id'=>$version,'updated_at'=>$now];
                $batchId=$x['id']??(string)Str::uuid();$batchIds[]=$batchId;
                if($x['action']==='new')DB::table('scm_tracking_batches')->insert(['id'=>$batchId,'created_at'=>$now,...$values]);
                else DB::table('scm_tracking_batches')->where('id',$batchId)->update($values);
                app(TrackingActivity::class)->append($batchId,$x['action']==='new'?'import_new':'import_update',$user,$name);
            }
            app(TrackingSkuMatcher::class)->refresh();
            $actor=\App\Modules\Identity\Infrastructure\Models\User::findOrFail($user);
            $association=app(\App\Modules\Inventory\Application\IndependentRestock\Supply::class)->autoLinkImported($batchIds,$actor);
            return ['duplicate'=>false,'count'=>count($p['plan']),...$association];
        }));
    }
}
