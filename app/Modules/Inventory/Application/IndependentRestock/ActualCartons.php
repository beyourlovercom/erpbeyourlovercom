<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** V2 physical cartons are the only source of shipped quantities. No AI service calls. */
final class ActualCartons
{
    public function derive(array $input,array $v1,bool $final=false,bool $lockProducts=false): array
    {
        $data=Validator::make($input,[
            'cartons'=>['present','array','max:10000'],
            'cartons.*'=>['required','array:carton_no,lines,weight_kg,length_cm,width_cm,height_cm'],
            'cartons.*.carton_no'=>['required','integer','min:1','max:1000000','distinct'],
            'cartons.*.lines'=>['required','array','min:1','max:500'],
            'cartons.*.lines.*'=>['required','array:product_id,qty'],
            'cartons.*.lines.*.product_id'=>['required','integer'],
            'cartons.*.lines.*.qty'=>['required','integer','min:1','max:1000000'],
            'cartons.*.weight_kg'=>['nullable','numeric','gt:0','max:1000000'],
            'cartons.*.length_cm'=>['nullable','numeric','gt:0','max:1000000'],
            'cartons.*.width_cm'=>['nullable','numeric','gt:0','max:1000000'],
            'cartons.*.height_cm'=>['nullable','numeric','gt:0','max:1000000'],
            'uncertain_fields'=>['sometimes','array','max:500'],
            'uncertain_fields.*'=>['string','max:500'],
        ])->validate();
        $boxes=$data['cartons'];
        usort($boxes,fn($a,$b)=>(int)$a['carton_no']<=>(int)$b['carton_no']);
        $qty=[];
        foreach($boxes as $i=>&$box){
            $box['carton_no']=(int)$box['carton_no'];
            if($final && $box['carton_no']!==$i+1) $this->fail('箱号缺失，请按实际箱号核对后确认。');
            $seen=[];
            foreach($box['lines'] as &$item){
                $id=(int)$item['product_id'];$n=(int)$item['qty'];
                if(isset($seen[$id])) $this->fail('第'.$box['carton_no'].'箱存在重复 SKU，请合并数量。');
                $seen[$id]=true;$qty[$id]=($qty[$id]??0)+$n;
                if($qty[$id]>1000000) $this->fail('单个 SKU 累计数量超过上限。');
                $item=['product_id'=>$id,'qty'=>$n];
            }unset($item);
            foreach(['weight_kg','length_cm','width_cm','height_cm'] as $field)
                $box[$field]=isset($box[$field])?(float)$box[$field]:null;
        }unset($box);
        if($final && !$boxes && ($input['allow_empty_actual']??false)!==true) $this->fail('没有实际箱子；若全部缺货，请明确确认全部结转。');
        if($final && !empty($data['uncertain_fields']) && ($input['uncertainties_reviewed']??false)!==true)
            $this->fail('请先人工核实 AI 待确认事项。');
        if(count($qty)>500) $this->fail('实际 SKU 数量超过500。');
        $query=DB::table('products')->whereIn('id',array_keys($qty))->orderBy('id');
        if($lockProducts)$query->lockForUpdate();
        $products=$query->pluck('sku','id');
        $original=array_column($v1['lines'],null,'product_id');
        $lines=[];
        // Preserve V1 SKU ordering; add new products after original ones. Zero shipments stay only in the comparison.
        foreach(array_unique(array_merge(array_keys($original),array_keys($qty))) as $id){
            if(!isset($qty[$id]))continue;
            if(!$products->has($id)||!filled($products[$id]))$this->fail('存在无法识别的产品，请选择 ERP SKU。');
            $old=$original[$id]??[];
            $lines[]=['product_id'=>(int)$id,'sku'=>$products[$id],'requested_qty'=>(int)($old['requested_qty']??0),
                'rounding'=>$old['rounding']??'exact','units_per_carton'=>$old['units_per_carton']??null,
                'code'=>$old['code']??null,'reference_parameters'=>$old['reference_parameters']??[],'actual_qty'=>$qty[$id]];
        }
        $input['lines']=$lines;$input['cartons']=$boxes;$input['uncertain_fields']=$data['uncertain_fields']??[];
        return $input;
    }

    /** Parse a portable JSON result, without interpreting prose or guessing SKU or units. */
    public function parse(string $text,array $v1): array
    {
        $text=trim($text);
        if(preg_match('/^\x60{3}(?:json)?\s*(.*?)\s*\x60{3}$/is',$text,$m))$text=$m[1];
        elseif(preg_match_all('/\x60{3}(?:json)?\s*(\{.*?\})\s*\x60{3}/is',$text,$blocks)===1)$text=$blocks[1][0];
        try{$json=json_decode($text,true,512,JSON_THROW_ON_ERROR);}catch(\JsonException){$this->fail('无法读取 JSON，请复制 AI 的完整标准数据。');}
        if(!is_array($json)||($json['schema_version']??null)!=='1.0'||($json['reference']??null)!==$v1['reference'])
            $this->fail('数据标准版本或备货单号不一致。请重新复制当前备货单的 AI 指令。');
        $data=Validator::make($json,[
            'cartons'=>['required','array','min:1','max:10000'],
            'cartons.*'=>['required','array:carton_no,items,weight_kg,length_cm,width_cm,height_cm'],
            'cartons.*.carton_no'=>['required','integer','min:1','max:1000000','distinct'],
            'cartons.*.items'=>['present','array','max:500'],
            'cartons.*.items.*'=>['required','array:sku,qty,raw_text'],
            'cartons.*.items.*.sku'=>['nullable','string','max:191'],
            'cartons.*.items.*.raw_text'=>['nullable','string','max:500'],
            'cartons.*.items.*.qty'=>['nullable','integer','min:0','max:1000000'],
            'cartons.*.weight_kg'=>['nullable','numeric','gt:0','max:1000000'],
            'cartons.*.length_cm'=>['nullable','numeric','gt:0','max:1000000'],
            'cartons.*.width_cm'=>['nullable','numeric','gt:0','max:1000000'],
            'cartons.*.height_cm'=>['nullable','numeric','gt:0','max:1000000'],
            'uncertain_fields'=>['sometimes','array','max:500'],
            'uncertain_fields.*'=>['string','max:500'],
        ])->validate();
        $keys=[];
        foreach($data['cartons'] as $box)foreach($box['items'] as $item)if(filled($item['sku']??null))$keys[]=mb_strtoupper(trim($item['sku']));
        $keys=array_values(array_unique($keys));
        if(count($keys)>500)$this->fail('SKU 数量超过500。');
        $matches=[];
        foreach(DB::table('products')->whereIn(DB::raw('UPPER(sku)'),$keys)->get(['id','sku']) as $p)
            $matches[mb_strtoupper($p->sku)][(int)$p->id]=true;
        foreach(DB::table('product_warehouse_skus')->where('warehouse_id',$v1['warehouse_id'])->where('is_active',true)->whereNotNull('verified_at')->whereIn(DB::raw('UPPER(sku)'),$keys)->get(['product_id','sku']) as $p)
            $matches[mb_strtoupper($p->sku)][(int)$p->product_id]=true;
        $boxes=[];$review=[];$needsReview=false;
        $catalog=DB::table('products')->whereIn('id',array_unique(array_merge(...array_values(array_map('array_keys',$matches?:[[]])))))->pluck('sku','id');
        foreach($data['cartons'] as $box){
            $entries=[];$reviewItems=[];$seen=[];
            foreach($box['items'] as $item){
                $raw=trim((string)($item['sku']??''));
                $ids=array_keys($matches[mb_strtoupper($raw)]??[]);
                $id=count($ids)===1?(int)$ids[0]:null;
                $qty=isset($item['qty'])?(int)$item['qty']:null;
                $issue=(!$id?'SKU 未匹配':(!$qty?'数量待确认':(isset($seen[$id])?'同箱重复 SKU，请合并或修正':'')));
                if($issue)$needsReview=true;
                $reviewItems[]=['sku'=>$id?$catalog[$id]:$raw,'raw_text'=>$item['raw_text']??$raw,'qty'=>$qty,'product_id'=>$id,'issue'=>$issue];
                if(!$issue){$entries[]=['product_id'=>$id,'qty'=>$qty];$seen[$id]=true;}
            }
            if(!$reviewItems){$needsReview=true;$reviewItems[]=['sku'=>'','raw_text'=>'本箱商品待补录','qty'=>null,'product_id'=>null,'issue'=>'请补录箱内商品'];}
            $review[]=[...$box,'items'=>$reviewItems];
            unset($box['items']);$box['lines']=$entries;$boxes[]=$box;
        }
        // Keep every physical carton and raw item in a non-persistent correction preview.
        // Never silently omit an unknown item or allow it into a frozen V2.
        if($needsReview)return ['needs_review'=>true,'review_cartons'=>$review,'uncertain_fields'=>$data['uncertain_fields']??[]];
        $payload=$this->derive(['reference'=>$v1['reference'],'warehouse_id'=>$v1['warehouse_id'],'cartons'=>$boxes,'uncertain_fields'=>$data['uncertain_fields']??[]],$v1);
        $payload['v2_carton_first']=true;
        return app(DocumentSnapshot::class)->enrich($payload);
    }
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['cartons'=>$message]);
    }
}
