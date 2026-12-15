<?php

namespace App\Modules\Finance\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use App\Modules\Orders\Infrastructure\Models\Order;
use InvalidArgumentException;

final class LogisticsCostSnapshots
{
    public function __construct(private readonly LogisticsCostBillReader $reader,private readonly LogisticsCostErpReader $erp) {}

    public function latest(string $month,string $source): ?array
    {
        $row=DB::table('logistics_cost_snapshots')->where(compact('month','source'))->where('state','published')->latest('id')->first();
        return $row?['id'=>$row->id,'observed_at'=>$row->published_at,'payload'=>json_decode($row->payload,true,512,JSON_THROW_ON_ERROR),'name'=>$row->original_name]:null;
    }

    public function upload(string $month,UploadedFile $file,int $actor): array
    {
        BillingManagerLegacyGuard::domestic();

        $path=$file->getRealPath();$checksum=hash_file('sha256',$path);
        if(DB::table('logistics_cost_snapshots')->where(['source'=>'bill','checksum'=>$checksum])->where('month','!=',$month)->exists())throw new InvalidArgumentException('同一原始账单已归档至其他结算月，请勿重复上传。');
        $existing=DB::table('logistics_cost_snapshots')->where(['month'=>$month,'source'=>'bill','checksum'=>$checksum])->first();
        if($existing) return ['id'=>$existing->id,'state'=>$existing->state,'summary'=>$this->preview(json_decode($existing->payload,true,512,JSON_THROW_ON_ERROR))];
        if(DB::table('logistics_cost_snapshots')->where(['month'=>$month,'source'=>'bill'])->count()>=30)throw new InvalidArgumentException('本月账单版本上限已到，请财务检查历史版本。');
        $parsed=$this->reader->read($path);
        foreach($parsed['declared_months'] as $declared)if($declared!==$month)throw new InvalidArgumentException('原始账单注明的结算月份与所选月份不一致。');
        foreach($parsed['declared_month_numbers'] as $declared)if($declared!==(int)substr($month,5,2))throw new InvalidArgumentException('原始账单表头月份与所选月份不一致。');
        $payload=json_encode($parsed,JSON_THROW_ON_ERROR);
        if(strlen($payload)>16*1024*1024)throw new InvalidArgumentException('账单明细容量超限。');
        $storage='finance/logistics-cost/'.$checksum.'.xlsx';
        $disk=Storage::disk('local');
        $stream=fopen($path,'rb');
        try{if(!$disk->put($storage,$stream))throw new InvalidArgumentException('原始文件归档失败。');}finally{fclose($stream);}
        DB::table('logistics_cost_snapshots')->insertOrIgnore(['month'=>$month,'source'=>'bill','state'=>'draft','checksum'=>$checksum,'original_name'=>mb_substr(basename($file->getClientOriginalName()),0,250),'storage_path'=>$storage,'payload'=>$payload,'actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
        $saved=DB::table('logistics_cost_snapshots')->where(['month'=>$month,'source'=>'bill','checksum'=>$checksum])->first();
        return ['id'=>$saved->id,'state'=>$saved->state,'summary'=>$this->preview($parsed)];
    }

    private function preview(array $p):array{return ['sheets'=>$p['sheets'],'issues'=>$p['issues'],'warnings'=>$p['warnings']??[],'row_count'=>count($p['rows']),'total_fen'=>array_sum(array_column($p['rows'],'amount_fen')),'excluded_fen'=>array_sum(array_column(array_filter($p['rows'],fn($r)=>!$r['in_scope']),'amount_fen'))];}

    public function publish(string $month,int $id,int $actor):void
    {
        BillingManagerLegacyGuard::domestic();

        DB::transaction(function()use($month,$id,$actor){
            $row=DB::table('logistics_cost_snapshots')->where(['id'=>$id,'month'=>$month,'source'=>'bill'])->lockForUpdate()->first();
            abort_unless($row,404);
            if($row->state==='published')return;
            abort_unless($row->state==='draft',409);
            $p=json_decode($row->payload,true,512,JSON_THROW_ON_ERROR);
            abort_if($p['issues']!==[],422,'存在工作表结构或金额校验异常，不能发布。');
            abort_if(DB::table('logistics_cost_snapshots')->where(['month'=>$month,'source'=>'bill','state'=>'published'])->where('id','>',$id)->exists(),409,'已有更新账单版本。');
            DB::table('logistics_cost_snapshots')->where('id',$id)->update(['state'=>'published','published_by'=>$actor,'published_at'=>now(),'updated_at'=>now()]);
        });
    }

    public function sales(string $month,array $data,int $actor):void
    {
        $payload=json_encode($data,JSON_THROW_ON_ERROR);
        if(strlen($payload)>16*1024*1024||DB::table('logistics_cost_snapshots')->where(['month'=>$month,'source'=>'website'])->count()>=90)throw new InvalidArgumentException('本月官网快照上限已到，保留原始记录。');
        DB::table('logistics_cost_snapshots')->insertOrIgnore(['month'=>$month,'source'=>'website','state'=>'published','checksum'=>hash('sha256',$payload),'payload'=>$payload,'actor_id'=>$actor,'published_by'=>$actor,'published_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
    }

    public function billProjection(?array $snapshot,string $month):array
    {
        $fees=[];$details=[];$issues=[];$seen=[];$crossMonth=0;
        if(!$snapshot)return ['fees'=>[],'details'=>[],'issues'=>[],'cross_month_fen'=>0,'known_total_fen'=>null];
        $history=[];
        $versions=DB::table('logistics_cost_snapshots')->where('source','bill')->where('state','published')->where('month','<',$month)->selectRaw('MAX(id) as id')->groupBy('month')->pluck('id');
        foreach(DB::table('logistics_cost_snapshots')->whereIn('id',$versions)->cursor() as $old){
            foreach(json_decode($old->payload,true,512,JSON_THROW_ON_ERROR)['rows'] as $r){
                if(!$r['in_scope']||empty($r['tracking'])||empty($r['date']))continue;
                $identity=hash('sha256',json_encode([$r['tracking'],$r['fee_type'],$r['amount_fen'],$r['date']]));
                $history[$identity]=$old->month;
            }
        }
        foreach($snapshot['payload']['rows'] as $r){
            $r['type']='other';$r['source']='uploaded_bill';
            if(!$r['in_scope']){$r['source']='excluded_department';$details[]=$r;continue;}
            if(substr($r['date'],0,7)!==$month)$crossMonth+=$r['amount_fen'];
            $key=hash('sha256',json_encode([$r['tracking'],$r['fee_type'],$r['amount_fen'],$r['date']]));
            if(!empty($r['tracking'])&&isset($history[$key])){$issues[]=['id'=>$r['id'],'code'=>'PRIOR_MONTH_DUPLICATE_REVIEW','prior_month'=>$history[$key]];$r['source']='duplicate_review';$details[]=$r;continue;}
            if(!empty($r['tracking'])&&isset($seen[$key])){$issues[]=['id'=>$r['id'],'code'=>'POSSIBLE_DUPLICATE'];$r['source']='duplicate_review';$details[]=$r;continue;}$seen[$key]=true;
            if(empty($r['tracking'])||empty($r['date'])){$issues[]=['id'=>$r['id'],'code'=>'MISSING_IDENTITY'];$r['source']='identity_review';}
            if($r['kind']==='fulfillment'){
                $orders=Order::withTrashed()->where(fn($q)=>$q->where('erp_order_id',$r['order'])->orWhere('internal_order_number',$r['order'])->orWhere('external_order_number',$r['order']))->limit(2)->get();
                $matched=$orders->count()===1?$orders->first():null;
                $owner=$this->erp->owner($matched);
                $r['owner_id']=$owner==='kol'?$matched?->owner_id:null;
                $r['type']=$owner??'unknown';
                if(!$owner)$issues[]=['id'=>$r['id'],'code'=>'ORDER_MATCH_REQUIRED'];
            }
            $fees[]=['id'=>$r['id'],'type'=>$r['type'],'kind'=>$r['kind'],'channel'=>$r['channel'],'amount_fen'=>$r['amount_fen']];
            $details[]=$r;
        }
        // Bills are settlement-month; not yet complete overseas coverage or comparable to shipped-month ERP.
        return ['fees'=>$fees,'details'=>$details,'issues'=>$issues,'cross_month_fen'=>$crossMonth,'known_total_fen'=>array_sum(array_column($fees,'amount_fen'))];
    }
}
