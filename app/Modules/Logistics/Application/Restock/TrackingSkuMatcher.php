<?php
namespace App\Modules\Logistics\Application\Restock;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TrackingSkuMatcher
{
    public static function key(string $name): string {return hash('sha256',trim($name));}
    private function norm(?string $s): string {
        return mb_strtoupper(preg_replace('/\s+/u','',mb_convert_kana(trim($s??''),'as','UTF-8')),'UTF-8');
    }
    private function prefix(string $name): string {
        preg_match('/^[A-Z0-9]+(?:-[A-Z0-9]+)*/u',mb_strtoupper(mb_convert_kana(trim($name),'as','UTF-8'),'UTF-8'),$m);
        return $m[0]??'';
    }
    private function similarMaterialPrefix(string $a,string $b): bool {
        $n=min(mb_strlen($a),mb_strlen($b));
        if($n<12||$a===$b)return false;
        $length=0;while($length<$n&&mb_substr($a,$length,1)===mb_substr($b,$length,1))$length++;
        return ($length>=12&&$length/$n>=0.80)||($length>=20&&$length/$n>=0.65);
    }
    public function catalogue(): array {
        return DB::table('products')->whereNotNull('sku')->where('sku','<>','')->orderBy('sku')->get(['id','sku','name','material_full_name','label_sku','is_active'])->keyBy('id')->all();
    }
    public function options(): array {
        return array_values(array_map(fn($p)=>['id'=>$p->id,'sku'=>$p->sku,'name'=>$p->name,'active'=>(bool)$p->is_active],$this->catalogue()));
    }
    public function names(): array {
        $names=[];
        foreach(DB::table('scm_tracking_batches')->get(['evidence']) as $r){
            foreach(json_decode($r->evidence,true,512,JSON_THROW_ON_ERROR)['items'] as $item)$names[self::key($item['name'])]=$item['name'];
        }
        return $names;
    }
    public function resolve(string $name,array $products,array $materials,array $aliases): array {
        $full=$this->norm($name);$prefix=$this->prefix($name);$strong=[];$suggest=[];$excluded=false;$unbound=false;
        $add=function(&$set,$id,$reason)use($products){if($id&&isset($products[$id]))$set[$id][$reason]=true;};
        foreach($products as $id=>$p){
            if($full===$this->norm($p->name)||$full===$this->norm($p->material_full_name))$add($strong,$id,'产品完整品名');
            foreach([$p->sku,$p->label_sku] as $code){
                $c=$this->norm($code);
                if($c!==''&&($full===$c||$prefix===$c))$add($strong,$id,'明确 SKU');
                elseif($prefix!==''&&$c!==''&&strlen($prefix)>=4&&!str_contains($c,'&')&&(str_starts_with($c,$prefix.'-')||str_starts_with(mb_strtoupper(trim($code??'')),$prefix.' ')))$add($suggest,$id,'同型号变体');
            }
            $material=$this->norm($p->material_full_name);
            if(mb_strlen($full)>=12&&$material!==''&&$material!==$full&&$this->similarMaterialPrefix($full,$material))$add($suggest,$id,'相近物料品名');
        }
        foreach($aliases as $a){
            $k=$this->norm($a->alias_sku);
            if($k!==''&&($full===$k||$prefix===$k))$add($strong,$a->product_id,'有效 SKU 别名');
        }
        foreach($materials as $m){
            $k=$this->norm($m->material_name);$code=$this->norm($m->material_code);
            if($full!==$k&&$full!==$code)continue;
            if($m->binding_source==='manual_excluded'){$excluded=true;continue;}
            if($m->product_id&&$m->verified_at&&in_array($m->binding_source,['manual_verified','material_name_sku_exact','confirmed_cost_code','confirmed_factory_history'],true))$add($strong,$m->product_id,'已核验物料绑定');
            else $unbound=true;
        }
        // Color-specific factory pillow names are useful candidates, not a global alias.
        if(str_starts_with($full,'BEYOURLOVER-0002')&&str_contains($full,'枕头')){
            foreach(['灰色'=>'PILLOW-GREY','果绿色'=>'PILLOW-GREEN','蓝色'=>'PILLOW-BLUE'] as $color=>$sku){
                if(str_contains($full,$color))foreach($products as $id=>$p)if($this->norm($p->sku)===$sku)$add($suggest,$id,'颜色候选（待人工确认）');
            }
        }
        if(str_contains($full,'牌匾')&&str_contains($full,'LOGO'))foreach($products as $id=>$p)if($this->norm($p->sku)==='LOGOSIGN')$add($suggest,$id,'名称语义候选（待人工确认）');
        if($prefix==='HSF030C'||$prefix==='VA643A')foreach($products as $id=>$p)if(in_array($this->norm($p->sku),$prefix==='HSF030C'?['SF030C']:['VF643A'],true))$add($suggest,$id,'相似型号（待人工确认）');
        $combined=$strong;
        foreach($suggest as $id=>$reasons)foreach($reasons as $reason=>$v)$combined[$id][$reason]=true;
        $candidates=[];
        foreach($combined as $id=>$reasons){$p=$products[$id];$candidates[]=['id'=>$id,'sku'=>$p->sku,'name'=>$p->name,'active'=>(bool)$p->is_active,'reason'=>implode(' / ',array_keys($reasons))];}
        $id=count($strong)===1?array_key_first($strong):null;
        // An explicit exclusion or conflicting verified identity must never be silently bypassed.
        // Variant suggestions only block a code-only match when an actual material-name prefix supports another variant.
        $variantConflict=false;
        if($id)foreach($suggest as $other=>$reasons)if($other!==$id&&isset($reasons['相近物料品名'])&&!isset($strong[$id]['产品完整品名'])&&!isset($strong[$id]['已核验物料绑定']))$variantConflict=true;
        $status='unmatched';$method='没有可靠的 SKU 证据';$product=null;
        if($excluded){$status='review';$method='物料版本已明确排除，须人工复核';}
        elseif(count($strong)>1||$variantConflict){$status='review';$method='SKU 与品名/物料证据存在歧义';}
        elseif($id&&!$products[$id]->is_active){$status='review';$method='历史停用 SKU，须复核';}
        elseif($id){$status='matched';$product=$id;$method=implode(' / ',array_keys($strong[$id]));}
        elseif($combined||$unbound){$status='review';$method=$unbound?'工厂物料未建立正式绑定，须复核':'仅候选，须复核';}
        return ['status'=>$status,'product_id'=>$product,'method'=>$method,'candidates'=>$candidates];
    }
    public function refresh(): void {
        $p=$this->catalogue();$m=DB::table('product_material_versions')->get(['product_id','material_code','material_name','binding_source','verified_at'])->all();
        $a=DB::table('product_sku_aliases')->where('is_active',true)->get(['product_id','alias_sku'])->all();
        $existing=DB::table('scm_tracking_sku_matches')->get()->keyBy('name_key');
        foreach($this->names() as $key=>$name){
            if(($existing[$key]->status??null)==='manual')continue;
            $r=$this->resolve($name,$p,$m,$a);
            DB::table('scm_tracking_sku_matches')->upsert([['name_key'=>$key,'source_name'=>$name,'product_id'=>$r['product_id'],'status'=>$r['status'],'method'=>$r['method'],'candidates'=>json_encode($r['candidates'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]],['name_key'],['product_id','status','method','candidates','updated_at']);
        }
    }
    public function projections(): array {
        $p=$this->catalogue();$out=[];
        foreach(DB::table('scm_tracking_sku_matches')->get() as $r){
            $product=$p[$r->product_id]??null;
            $status=$r->status;
            if(in_array($status,['matched','manual'],true)&&!$product)$status='review';
            $out[$r->name_key]=['key'=>$r->name_key,'status'=>$status,'sku'=>$product?->sku,'productId'=>$product?->id,'productName'=>$product?->name,'method'=>$r->method,'candidates'=>json_decode($r->candidates,true,512,JSON_THROW_ON_ERROR),'note'=>$r->note,'confirmedBy'=>$r->confirmed_by,'confirmedAt'=>$r->status==='manual'?(string)$r->updated_at:null];
        }
        return $out;
    }
    public function confirm(string $key,int $id,string $note,int $user): void {
        $names=$this->names();$p=$this->catalogue();
        if(trim($note)==='')throw ValidationException::withMessages(['note'=>'请填写确认依据']);
        if(!isset($names[$key],$p[$id]))throw ValidationException::withMessages(['product_id'=>'产品或源品名已不存在，请刷新后重试']);
        DB::transaction(function()use($key,$id,$note,$user,$names){
            $row=DB::table('scm_tracking_sku_matches')->where('name_key',$key)->lockForUpdate()->first();
            if(!$row)throw ValidationException::withMessages(['product_id'=>'匹配记录已变化，请刷新后重试']);
            // Keep prior review evidence; SCM confirmation does not modify the product master or global alias.
            DB::table('scm_tracking_sku_match_audits')->insert(['name_key'=>$key,'before_product_id'=>$row->product_id,'before_status'=>$row->status,'product_id'=>$id,'note'=>$note,'confirmed_by'=>$user,'created_at'=>now()]);
            DB::table('scm_tracking_sku_matches')->where('name_key',$key)->update(['product_id'=>$id,'status'=>'manual','method'=>'人工确认（仅 SCM）','note'=>$note,'confirmed_by'=>$user,'updated_at'=>now()]);
        });
    }
}
