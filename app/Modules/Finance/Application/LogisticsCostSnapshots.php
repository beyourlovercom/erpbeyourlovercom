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
        $path=$file->getRealPath();$checksum=hash_file('sha256',$path);
        $existing=DB::table('logistics_cost_snapshots')->where(['month'=>$month,'source'=>'bill','checksum'=>$checksum])->first();
        if($existing) return ['id'=>$existing->id,'state'=>$existing->state,'summary'=>$this->preview(json_decode($existing->payload,true,512,JSON_THROW_ON_ERROR))];
        $parsed=$this->reader->read($path);
        $storage='finance/logistics-cost/'.$checksum.'.xlsx';
        $disk=Storage::disk('local');
        $stream=fopen($path,'rb');
        try{if(!$disk->put($storage,$stream))throw new InvalidArgumentException('原始文件归档失败。');}finally{fclose($stream);}
        DB::table('logistics_cost_snapshots')->insertOrIgnore(['month'=>$month,'source'=>'bill','state'=>'draft','checksum'=>$checksum,'original_name'=>mb_substr(basename($file->getClientOriginalName()),0,250),'storage_path'=>$storage,'payload'=>json_encode($parsed,JSON_THROW_ON_ERROR),'actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
        $saved=DB::table('logistics_cost_snapshots')->where(['month'=>$month,'source'=>'bill','checksum'=>$checksum])->first();
        return ['id'=>$saved->id,'state'=>$saved->state,'summary'=>$this->preview($parsed)];
    }

    private function preview(array $p):array{return ['sheets'=>$p['sheets'],'issues'=>$p['issues'],'row_count'=>count($p['rows']),'total_fen'=>array_sum(array_column($p['rows'],'amount_fen')),'excluded_fen'=>array_sum(array_column(array_filter($p['rows'],fn($r)=>!$r['in_scope']),'amount_fen'))];}

    public function publish(string $month,int $id,int $actor):void
    {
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
                if(!$r['in_scope'])continue;
                $identity=hash('sha256',json_encode([$r['tracking'],$r['fee_type'],$r['amount_fen'],$r['date']]));
                $history[$identity]=$old->month;
            }
        }
        foreach($snapshot['payload']['rows'] as $r){
            $r['type']='other';$r['source']='uploaded_bill';
            if(!$r['in_scope']){$r['source']='excluded_department';$details[]=$r;continue;}
            if(substr($r['date'],0,7)!==$month)$crossMonth+=$r['amount_fen'];
            $key=hash('sha256',json_encode([$r['tracking'],$r['fee_type'],$r['amount_fen'],$r['date']]));
            if(isset($history[$key])){$issues[]=['id'=>$r['id'],'code'=>'PRIOR_MONTH_DUPLICATE_REVIEW','prior_month'=>$history[$key]];$r['source']='duplicate_review';$details[]=$r;continue;}
            if(isset($seen[$key])){$issues[]=['id'=>$r['id'],'code'=>'POSSIBLE_DUPLICATE'];$r['source']='duplicate_review';$details[]=$r;continue;}$seen[$key]=true;
            if($r['kind']==='fulfillment'){
                $orders=Order::withTrashed()->where(fn($q)=>$q->where('erp_order_id',$r['order'])->orWhere('internal_order_number',$r['order'])->orWhere('external_order_number',$r['order']))->limit(2)->get();
                $owner=$orders->count()===1?$this->erp->owner($orders->first()):null;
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
