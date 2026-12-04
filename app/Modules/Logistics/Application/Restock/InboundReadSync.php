<?php
namespace App\Modules\Logistics\Application\Restock;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class InboundReadSync
{
    public const WAREHOUSES=['US-LA'=>'MOREPLUS','US-SM'=>'Yangfan','DE'=>'Hannover','US-NY'=>'US01'];
    public function warehouseOptions(array $batch): array {
        $raw=$batch['warehouse'];$out=[];
        if(str_contains(strtolower($raw),'moreplus'))$out[]='US-LA';
        if(str_contains($raw,'世迈')){$out[]='US-SM';if(str_contains(strtolower($batch['remark']),'moreplus'))$out[]='US-LA';}
        if(str_contains($raw,'德国')&&!str_contains($raw,'新欧达'))$out[]='DE';
        if(str_contains($raw,'美东'))$out[]='US-NY';
        return $out;
    }
    public function links(): array {
        return DB::table('scm_inbound_read_links')->get()->keyBy('batch_id')->map(fn($r)=>['warehouse'=>$r->warehouse_code,'reference'=>$r->reference,'source'=>$r->source,'note'=>$r->note])->all();
    }
    public function bind(array $batch,string $warehouse,string $reference,string $note,?int $actor,string $source='manual'): void {
        if(!in_array($warehouse,$this->warehouseOptions($batch),true)||!preg_match('/^[A-Za-z0-9-]{1,80}$/D',$reference)||trim($note)==='')
            throw ValidationException::withMessages(['reference'=>'仓库、入库号或确认依据无效']);
        if($source==='exact'&&!in_array(strtoupper($reference),WarehouseReceiptEvidence::tokens($batch['tracking']),true))
            throw new RuntimeException('SCM_NOT_EXACT_REFERENCE');
        DB::transaction(function()use($batch,$warehouse,$reference,$note,$actor,$source){
            $old=DB::table('scm_inbound_read_links')->where('warehouse_code',$warehouse)->where('reference',$reference)->first();
            if($old&&$old->batch_id!==$batch['id'])throw ValidationException::withMessages(['reference'=>'此仓库入库号已经关联其他备货批次']);
            $prior=DB::table('scm_inbound_read_links')->where('batch_id',$batch['id'])->first();
            DB::table('scm_inbound_read_links')->upsert([['batch_id'=>$batch['id'],'warehouse_code'=>$warehouse,'reference'=>$reference,'source'=>$source,'note'=>$note,'confirmed_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]],['batch_id'],['warehouse_code','reference','source','note','confirmed_by','updated_at']);
            app(TrackingActivity::class)->append($batch['id'],'link',$actor,($prior?$prior->warehouse_code.' · '.$prior->reference.' → ':'').$warehouse.' · '.$reference.'；'.$note);
        });
    }
    public function enabled(): bool {
        return app()->environment('production') || (app()->environment(['local','testing'])&&preg_match('/^[a-f0-9]{64}$/D',config('scm.read_worker_token_hash',''))===1&&config('scm.read_worker_ip','')!=='');
    }
    public function authorizeWorker(\Illuminate\Http\Request $r): void {
        abort_unless(app()->environment(['local','testing'])&&$this->enabled()&&$r->ip()===config('scm.read_worker_ip')&&hash_equals(config('scm.read_worker_token_hash'),hash('sha256',(string)$r->bearerToken())),403);
    }
    private function expire(): void {
        DB::table('scm_inbound_read_jobs')->whereIn('status',['queued','running'])->where('created_at','<',now()->subSeconds(90))->update(['status'=>'failed','message'=>'实时查询超时；保留上次凭证，请重新查询。','finished_at'=>now(),'updated_at'=>now()]);
    }
    public function enqueue(array $batch,int $actor): string {
        if(!$this->enabled())throw ValidationException::withMessages(['reference'=>'实时只读通道未启用']);
        return Cache::lock('scm-inbound-read-jobs',10)->block(3,function()use($batch,$actor){
            $this->expire();
            $link=DB::table('scm_inbound_read_links')->where('batch_id',$batch['id'])->first();
            if(!$link||!in_array($link->warehouse_code,$this->warehouseOptions($batch),true))throw ValidationException::withMessages(['reference'=>'请先关联真实仓库入库单号']);
            $existing=DB::table('scm_inbound_read_jobs')->where('batch_id',$batch['id'])->where('warehouse_code',$link->warehouse_code)->where('reference',$link->reference)->whereIn('status',['queued','running'])->first();
            if($existing)return $existing->id;
            $id=(string)Str::uuid();
            DB::table('scm_inbound_read_jobs')->insert(['id'=>$id,'batch_id'=>$batch['id'],'warehouse_code'=>$link->warehouse_code,'reference'=>$link->reference,'requested_by'=>$actor,'status'=>'queued','created_at'=>now(),'updated_at'=>now()]);
            return $id;
        });
    }
    public function claim(?string $jobId=null): ?array {
        return Cache::lock('scm-inbound-read-jobs',10)->block(3,function()use($jobId){
            $this->expire();
            $r=DB::table('scm_inbound_read_jobs')->where('status','queued')->when($jobId,fn($q)=>$q->where('id',$jobId))->orderBy('created_at')->first();
            if(!$r)return null;
            $claim=bin2hex(random_bytes(24));
            DB::table('scm_inbound_read_jobs')->where('id',$r->id)->update(['status'=>'running','claim_hash'=>hash('sha256',$claim),'claimed_at'=>now(),'updated_at'=>now()]);
            return ['id'=>$r->id,'warehouse'=>$r->warehouse_code,'reference'=>$r->reference,'claim'=>$claim];
        });
    }
    public function finish(string $id,string $claim,?array $row,bool $ok,TrackingImport $imports,WarehouseReceiptEvidence $evidence): void {
        Cache::lock('scm-inbound-read-jobs',15)->block(3,function()use($id,$claim,$row,$ok,$imports,$evidence){
            $this->expire();
            DB::transaction(function()use($id,$claim,$row,$ok,$imports,$evidence){
                $job=DB::table('scm_inbound_read_jobs')->where('id',$id)->lockForUpdate()->first();
                abort_unless($job&&$job->status==='running'&&hash_equals((string)$job->claim_hash,hash('sha256',$claim)),409);
                $link=DB::table('scm_inbound_read_links')->where('batch_id',$job->batch_id)->first();
                $batch=collect($imports->records())->firstWhere('id',$job->batch_id);
                $message='仓库接口请求失败，保留上次凭证';$status='failed';
                if($ok&&$batch&&$link&&$link->warehouse_code===$job->warehouse_code&&$link->reference===$job->reference&&in_array($job->warehouse_code,$this->warehouseOptions($batch),true)){
                    try{
                        $source=$job->warehouse_code==='US-LA'?'shipout':'xlwms';
                        if($row===null){
                            $payload=['kind'=>'not_found','provider'=>$source==='shipout'?'ShipOut / MorePlus':'XLWMS / '.self::WAREHOUSES[$job->warehouse_code],'reference'=>$job->reference,'status'=>'未找到精确入库单','received'=>null,'putaway'=>null,'warning'=>'未找到记录不等于实收为零','basis'=>'本次真实只读查询'];
                        }elseif($source==='shipout'){
                            $payload=$evidence->shipout($batch,$row,'1265864414750314497',$job->reference);
                        }else{
                            $payload=$evidence->xlwms($batch,$row,self::WAREHOUSES[$job->warehouse_code],$job->reference);
                        }
                        $payload['linkedWarehouse']=$job->warehouse_code;
                        $evidence->store($job->batch_id,$source,$job->reference,$payload,now()->toIso8601String());
                        $status='done';$message='已完成本次真实仓库只读查询；未修改库存。';
                    }catch(RuntimeException){$message='仓库单据身份不一致，本次未覆盖原凭证。';}
                }
                DB::table('scm_inbound_read_jobs')->where('id',$id)->update(['status'=>$status,'message'=>$message,'finished_at'=>now(),'updated_at'=>now()]);
            });
        });
    }
    public function state(string $id,string $batch): array {
        $this->expire();$r=DB::table('scm_inbound_read_jobs')->where('id',$id)->where('batch_id',$batch)->first();
        abort_unless($r,404);
        return ['status'=>$r->status,'message'=>$r->message,'live'=>$r->status==='done'];
    }
}
