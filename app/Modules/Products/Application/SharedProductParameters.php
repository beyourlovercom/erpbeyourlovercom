<?php

namespace App\Modules\Products\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use App\Modules\Products\Infrastructure\Models\ProductParameterTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * One logical current parameter record per canonical product ID.
 * Product-native fields remain in products; supplemental values use immutable
 * revisions in the existing parameter register, not a second product table.
 * Evidence and historical shipment documents are never rewritten.
 */
final class SharedProductParameters
{
    public const STATUS = 'parameter_master';
    public const NATIVE_FIELDS = [
        'product_length_cm'=>'length_cm','product_width_cm'=>'width_cm','product_height_cm'=>'height_cm',
        'barcode_69'=>'barcode_69','weight_kg'=>'weight_kg','shipping_weight_kg'=>'shipping_weight_kg',
    ];
    public const SUPPLEMENTAL_FIELDS = [
        'material','weight_composition','net_weight_kg','color_box_gross_kg','courier_gross_kg',
        'package_length_cm','package_width_cm','package_height_cm',
        'carton_length_cm','carton_width_cm','carton_height_cm','units_per_carton','carton_gross_weight_kg',
        'layout_length','layout_width','layout_height','flat_card_length_mm','flat_card_width_mm',
        'flat_card_material','flat_card_top','flat_card_bottom','estimated_contents_kg','carton_auxiliary_kg','design_note','restock_code',
    ];
    private const TEXT_FIELDS = ['material','weight_composition','flat_card_material','design_note','restock_code'];
    private const INTEGER = ['units_per_carton','layout_length','layout_width','layout_height','flat_card_top','flat_card_bottom'];

    public function __construct(
        private readonly ProductRestockParameters $legacy,
        private readonly ProductDesignData $design,
        private readonly ProductWeightEvidenceService $weights,
        private readonly AuditRecorder $audit,
    ) {}

    /** Internal batched projection; controllers must enforce per-product scope. */
    public function forProductIds(array $ids): array
    {
        $ids=array_values(array_unique(array_map('intval',$ids)));
        if (!$ids) return [];
        $products=Product::query()->businessCatalog()->whereIn('id',$ids)->get(['id',...array_values(self::NATIVE_FIELDS),'weight_evidence_id','shipping_weight_evidence_id','shipping_weight_standard_candidate_id']);
        $ids=$products->modelKeys();
        $latest=ProductParameterSubmission::query()->whereIn('product_id',$ids)->where('status',self::STATUS)
            ->selectRaw('MAX(id) as id')->groupBy('product_id');
        $revisions=ProductParameterSubmission::query()->whereIn('id',$latest)->get()->keyBy('product_id');
        $history=ProductParameterSubmission::query()->whereIn('product_id',$ids)->whereIn('status',['approved',ProductRestockParameters::STATUS,ProductRestockParameters::ACTUAL])->orderByDesc('id')->toBase()->get(['id','product_id','status','measurements','created_by','reviewed_at']);
        foreach($history as $record)if(is_string($record->measurements))$record->measurements=json_decode($record->measurements,true,512,JSON_THROW_ON_ERROR);
        $history=$history->groupBy('product_id');
        $approved=$history->map(fn($rows)=>$rows->where('status','approved')->sortByDesc('reviewed_at'));
        $legacy=$this->legacy->legacyForProductIds($ids,false,$history);
        $design=$this->design->forProductIds($ids,true);
        $out=[];
        foreach ($products as $product) {
            $id=(int)$product->id;
            [$values,$sources]=$this->nativeValues($product);
            $put=function(string $key,mixed $v,array $source)use(&$values,&$sources):void {
                if (!array_key_exists($key,$values)||isset($sources[$key])||$v===null||$v==='') return;
                if (!in_array($key,self::TEXT_FIELDS,true)&&$key!=='barcode_69') {
                    if (!is_numeric($v)||!is_finite((float)$v)||(float)$v<0) return;
                    if ((float)$v===0.0&&!in_array($key,['flat_card_top','flat_card_bottom','estimated_contents_kg','carton_auxiliary_kg'],true)) return;
                    if (in_array($key,self::INTEGER,true)&&floor((float)$v)!==(float)$v) return;
                }
                $values[$key]=$this->cast($key,$v);
                $sources[$key]=$source;
            };
            // Existing coherent carton generations win over old design estimates.
            foreach (ProductRestockParameters::FIELDS as $key) {
                $source=$legacy[$id]['sources'][$key]??null;
                // Parcel shipping standards are not sale-box measurements.
                if (!$source||$source==='approved_shipping') continue;
                $put(ProductRestockParameters::MEASUREMENT_KEYS[$key]??$key,$legacy[$id][$key]??null,['source'=>$source]);
            }
            $put('restock_code',$legacy[$id]['code']??null,['source'=>'restock_actual']);
            foreach ($approved->get($id,collect()) as $record) {
                foreach ($record->measurements??[] as $key=>$value) {
                    if (in_array($key,self::SUPPLEMENTAL_FIELDS,true)) {
                        // Do not mix a carton from a different historical case count.
                        if (str_starts_with($key,'carton_') && $values['units_per_carton']!==null
                            && (int)($record->measurements['units_per_carton']??0)!==(int)$values['units_per_carton']) continue;
                        $put($key,$value,['source'=>'approved','actor_id'=>$record->created_by,'record_id'=>$record->id]);
                    }
                }
            }
            $published=$design[$id]['published']??null;
            if ($published) {
                $source=['source'=>'legacy_design_estimate','actor_id'=>$published['created_by'],'record_id'=>$published['revision']];
                foreach ($published['input'] as $key=>$value) {
                    if (isset(ProductDesignData::MM_FIELDS[$key])) {
                        $target=ProductDesignData::MM_FIELDS[$key];
                        if (str_starts_with($target,'design_product_')) continue; // never override native dimensions with old estimates
                        $key=$target; $value=(float)$value/10;
                    }
                    if (in_array($key,self::SUPPLEMENTAL_FIELDS,true) && !str_starts_with($key,'carton_')) $put($key,$value,$source);
                }
                // Old design carton data is eligible only when no competing carton generation exists.
                if ($values['units_per_carton']===null && !array_filter(array_intersect_key($sources,array_flip(['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'])))) {
                    foreach (['length','width','height'] as $axis) {
                        $v=$published['input']['carton_'.$axis.'_mm']??null;
                        if ($v!==null) $put('carton_'.$axis.'_cm',(float)$v/10,$source);
                    }
                    $put('units_per_carton',$published['derived']['units_per_carton']??null,$source);
                    $put('carton_gross_weight_kg',$published['derived']['carton_gross_weight_kg']??null,$source);
                }
            }
            $record=$revisions->get($id);
            $this->applyStored($product,$record,$values,$sources);
            $out[$id]=[
                'product_id'=>$id,'revision'=>$this->revision($id,$record?->id,$values,$sources),
                'values'=>$values,'sources'=>$sources,
                'derived'=>[
                    'carton_cbm'=>ProductDesignCalculations::cubicMetres($values['carton_length_cm'],$values['carton_width_cm'],$values['carton_height_cm']),
                ],
            ];
        }
        return $out;
    }

    private function nativeValues(object $product): array
    {
        $values=array_fill_keys([...array_keys(self::NATIVE_FIELDS),...self::SUPPLEMENTAL_FIELDS],null);
        $sources=[];
        foreach (self::NATIVE_FIELDS as $key=>$column) {
            $v=$product instanceof Product?$product->getAttribute($column):$product->{$column};
            $values[$key]=$v===null?null:($key==='barcode_69'?(string)$v:(float)$v);
            if ($v!==null) $sources[$key]=['source'=>'product_master'];
        }
        return [$values,$sources];
    }

    private function applyStored(object $product,?object $record,array &$values,array &$sources): void
    {
        $stored=$record?->measurements??[];
        if(is_string($stored))$stored=json_decode($stored,true,512,JSON_THROW_ON_ERROR)??[];
        foreach ($stored['values']??[] as $key=>$value) {
            if (!in_array($key,self::SUPPLEMENTAL_FIELDS,true)) continue;
            $values[$key]=$this->cast($key,$value); // explicit null prevents historical fallback
            $sources[$key]=$stored['sources'][$key]??['source'=>'shared_edit','actor_id'=>$record->created_by,'record_id'=>$record->id];
        }
        foreach (array_keys(self::NATIVE_FIELDS) as $key) {
            if (isset($stored['native_sources'][$key]) && $this->cast($key,$stored['native_sources'][$key]['value']??null)===$values[$key])
                $sources[$key]=$stored['native_sources'][$key];
        }
        foreach(['weight_kg'=>'weight_evidence_id','shipping_weight_kg'=>'shipping_weight_evidence_id'] as $key=>$column){
            $evidence=$product instanceof Product?$product->getAttribute($column):$product->{$column};
            $candidate=$key==='shipping_weight_kg'?$product->shipping_weight_standard_candidate_id:null;
            if(isset($stored['native_sources'][$key]['evidence_id'])&&$stored['native_sources'][$key]['evidence_id']!=$evidence){
                if($values[$key]!==null)$sources[$key]=['source'=>'product_master'];
                else unset($sources[$key]);
            }
            if(isset($sources[$key])&&$evidence!==null)$sources[$key]['evidence_id']=(int)$evidence;
            if(isset($sources[$key])&&$candidate!==null)$sources[$key]['candidate_id']=(int)$candidate;
        }
    }

    /** Fast positive proof for maintained current values; unresolved candidates use the exact projection.
     * No status cache/table, and never infer "unfilled" from the mere absence of a shared revision.
     * Returns only in-scope canonical IDs.
     */
    public function filledForProductIds(array $ids): array
    {
        if(!$ids)return [];
        $products=Product::query()->businessCatalog()->whereIntegerInRaw('id',$ids)->toBase()->get(['id',...array_values(self::NATIVE_FIELDS),'weight_evidence_id','shipping_weight_evidence_id','shipping_weight_standard_candidate_id']);
        $ids=$products->pluck('id')->all();
        $latest=ProductParameterSubmission::query()->whereIntegerInRaw('product_id',$ids)->where('status',self::STATUS)
            ->selectRaw('MAX(id) as id')->groupBy('product_id');
        $records=ProductParameterSubmission::query()->whereIn('id',$latest)->toBase()->get(['id','product_id','measurements','created_by'])->keyBy('product_id');
        foreach($records as $record)if(is_string($record->measurements))$record->measurements=json_decode($record->measurements,true,512,JSON_THROW_ON_ERROR);
        $filled=[];$unresolved=[];
        foreach($products as $product){
            [$values,$sources]=$this->nativeValues($product);
            $this->applyStored($product,$records->get($product->id),$values,$sources);
            if($this->isFilled(['values'=>$values,'sources'=>$sources]))$filled[$product->id]=true;
            else{$filled[$product->id]=false;$unresolved[]=$product->id;}
        }
        if(!$unresolved)return $filled;
        // A valid approved non-carton scalar is sufficient unless explicitly overridden.
        // Only prove positive; any ambiguous, missing or overridden candidate uses the full resolver.
        $latest=ProductParameterSubmission::query()->whereIntegerInRaw('product_id',$unresolved)->where('status','approved')
            ->selectRaw('MAX(id) as id')->groupBy('product_id');
        $approvals=ProductParameterSubmission::query()->whereIn('id',$latest)->toBase()->get(['id','product_id','measurements'])->keyBy('product_id');
        $remaining=[];
        foreach($unresolved as $id){
            $stored=$records->get($id)?->measurements['values']??[];
            $approved=$approvals->get($id)?->measurements??[];
            if(is_string($approved))$approved=json_decode($approved,true,512,JSON_THROW_ON_ERROR)??[];
            // A positive approved net weight cannot be masked by another approval.
            // Text values and other ambiguous cases are deliberately delegated to the exact resolver.
            $v=$approved['net_weight_kg']??null;
            $proof=!array_key_exists('net_weight_kg',$stored)&&is_numeric($v)&&is_finite((float)$v)&&(float)$v>0;
            if($proof)$filled[$id]=true;else $remaining[]=$id;
        }
        if(!$remaining)return $filled;
        // Absence of all fallback sources proves unfilled. All possible legacy values use the exact resolver.
        $candidates=ProductParameterSubmission::query()->whereIntegerInRaw('product_id',$remaining)
            ->whereIn('status',['approved',ProductRestockParameters::STATUS,ProductRestockParameters::ACTUAL,ProductDesignData::PUBLISHED])
            ->distinct()->pluck('product_id')->all();
        $profiles=DB::table('product_packaging_profiles')->where('is_active',true)->whereIntegerInRaw('product_id',$remaining)->where('units_per_carton','>',0)->distinct()->pluck('product_id')->all();
        $fallback=array_values(array_unique([...$candidates,...$profiles]));
        foreach(array_chunk($fallback,100) as $chunk)foreach($this->forProductIds($chunk) as $id=>$row)$filled[$id]=$this->isFilled($row);
        return $filled;
    }

    public function isFilled(array $row): bool
    {
        foreach($row['sources'] as $key=>$source){
            $value=$row['values'][$key]??null;
            if($key==='restock_code'||$value===null||$value==='')continue;
            if(in_array($source['source']??null,['shared_edit','restock_actual','restock_reference','approved','legacy_design_estimate','calculated_layout','calculated_estimate','profile'],true))return true;
            if(in_array($key,['weight_kg','shipping_weight_kg'],true)&&(!empty($source['evidence_id'])||!empty($source['candidate_id'])))return true;
        }
        return false;
    }

    private function cast(string $key,mixed $v): mixed
    {
        if ($v===null) return null;
        if ($key==='barcode_69'||in_array($key,self::TEXT_FIELDS,true)) return (string)$v;
        return in_array($key,self::INTEGER,true)?(int)$v:(float)$v;
    }

    private function revision(int $id,?int $record,array $values,array $sources): string
    {
        ksort($values); ksort($sources);
        return hash('sha256',json_encode([$id,$record,$values,$sources],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    }

    public function recordEffectiveChange(int $id,array $before,?\Illuminate\Contracts\Auth\Authenticatable $actor,string $reason): array
    {
        $after=$this->forProductIds([$id])[$id]??null;
        abort_unless($after,404);
        $fields=[];
        foreach($after['values'] as $key=>$value) {
            if(($before['values'][$key]??null)!==$value||($before['sources'][$key]??null)!==($after['sources'][$key]??null))$fields[$key]=true;
        }
        if($fields){
            $sku=Product::query()->whereKey($id)->value('sku');
            $this->audit->record(($actor?AuditActor::user($actor,AuditSource::Web):AuditActor::system(AuditSource::InternalSystem)),'product.shared_parameters.effective_changed',Product::class,$id,
                before:['product_id'=>$id,'sku'=>$sku,'revision'=>$before['revision'],'fields'=>array_intersect_key($before['values'],$fields),'sources'=>array_intersect_key($before['sources'],$fields)],
                after:['product_id'=>$id,'sku'=>$sku,'revision'=>$after['revision'],'fields'=>array_intersect_key($after['values'],$fields),'sources'=>array_intersect_key($after['sources'],$fields)],reason:$reason);
        }
        return $after;
    }

    /** Explicit field patch; missing keys are unchanged, null explicitly clears. */
    public function save(int $id,string $expectedRevision,array $patch,User $actor): array
    {
        abort_if(array_key_exists('restock_code',$patch),403);
        return $this->saveInternal($id,$expectedRevision,$patch,$actor,false);
    }

    /** Existing operator-only routes keep their authorization without broadening the shared grid scope. */
    public function saveOperatorPatch(int $id,string $expectedRevision,array $patch,User $actor): array
    {
        abort_unless($actor->is_active && $actor->can('products.operate'),403);
        abort_if(array_key_exists('restock_code',$patch),403);
        return $this->saveInternal($id,$expectedRevision,$patch,$actor,false,true);
    }

    /** Preserve existing logistics authorization and restrict this adapter to packaging fields. */
    public function saveRestockPatch(int $id,string $expectedRevision,array $patch,\Illuminate\Contracts\Auth\Authenticatable $actor): array
    {
        abort_unless($actor instanceof User && $actor->is_active && $actor->can('logistics.operate'),403);
        $allowed=array_map(fn($k)=>ProductRestockParameters::MEASUREMENT_KEYS[$k]??$k,ProductRestockParameters::FIELDS);
        abort_if(array_diff(array_keys($patch),[...$allowed,'restock_code']),403);
        return $this->saveInternal($id,$expectedRevision,$patch,$actor,true);
    }

    private function saveInternal(int $id,string $expectedRevision,array $patch,User $actor,bool $restock,bool $operator=false): array
    {
        $fields=[...array_keys(self::NATIVE_FIELDS),...self::SUPPLEMENTAL_FIELDS];
        $rules=['patch'=>['required','array:'.implode(',',$fields),'min:1']];
        foreach ($fields as $key) {
            $rules['patch.'.$key]=['sometimes','nullable',...match(true) {
                $key==='barcode_69'=>['string','regex:/^[0-9]{8,14}$/'],
                $key==='restock_code'=>['string','max:191'],
                in_array($key,self::TEXT_FIELDS,true)=>['string','max:2000'],
                in_array($key,self::INTEGER,true)=>['integer',in_array($key,['flat_card_top','flat_card_bottom'],true)?'min:0':'min:1','max:1000000'],
                default=>['numeric',in_array($key,['estimated_contents_kg','carton_auxiliary_kg'],true)?'min:0':'gt:0','max:1000000'],
            }];
        }
        $patch=Validator::make(['patch'=>$patch],$rules)->validate()['patch'];
        foreach ($patch as $key=>$value) $patch[$key]=$this->cast($key,$value);
        return DB::transaction(function () use ($id,$expectedRevision,$patch,$actor,$restock,$operator) {
            $product=Product::query()->businessCatalog()->whereKey($id)->lockForUpdate()->firstOrFail();
            $global=$actor->can('products.design.operate')||($actor->can('products.view')&&$actor->can('products.operate'));
            $assigned=$actor->can('products.parameters.submit')&&ProductParameterTask::query()->where('product_id',$id)
                ->where('assigned_user_id',$actor->id)->where('enabled',true)->lockForUpdate()->first(['id'])!==null;
            abort_unless($actor->is_active&&($global||$assigned||($restock&&$actor->can('logistics.operate'))||($operator&&$actor->can('products.operate'))),403);
            // Formal logistics weight adoption remains under existing product-edit authorization.
            if (array_intersect(['weight_kg','shipping_weight_kg'],array_keys($patch))) {
                abort_unless($actor->can('products.operate')&&(int)\Illuminate\Support\Facades\Auth::id()===(int)$actor->id,403);
            }
            $current=$this->forProductIds([$id])[$id];
            if (!hash_equals($current['revision'],$expectedRevision))
                throw ValidationException::withMessages(['revision'=>'该 SKU 参数已被其他员工修改，请重新加载核对。']);
            $merged=array_replace($current['values'],$patch);
            $generated=[];
            if (array_intersect(['layout_length','layout_width','layout_height'],array_keys($patch))) {
                $qty=ProductDesignCalculations::unitsPerCarton($merged['layout_length'],$merged['layout_width'],$merged['layout_height']);
                if (($qty??0)>1000000) throw ValidationException::withMessages(['patch.layout_length'=>'装箱数量超过允许范围。']);
                if (!array_key_exists('units_per_carton',$patch)
                    && (!isset($current['sources']['units_per_carton'])||in_array($current['sources']['units_per_carton']['source'],['legacy_design_estimate','calculated_layout'],true))) {
                    $patch['units_per_carton']=$qty; $generated['units_per_carton']='calculated_layout';
                }
            }
            if (array_intersect(['estimated_contents_kg','carton_auxiliary_kg'],array_keys($patch))) {
                $gross=ProductDesignCalculations::estimatedGrossKg($merged['estimated_contents_kg'],$merged['carton_auxiliary_kg']);
                if (!array_key_exists('carton_gross_weight_kg',$patch)
                    && (!isset($current['sources']['carton_gross_weight_kg'])||in_array($current['sources']['carton_gross_weight_kg']['source'],['legacy_design_estimate','calculated_estimate'],true))) {
                    $patch['carton_gross_weight_kg']=$gross!==null&&$gross>0?$gross:null; $generated['carton_gross_weight_kg']='calculated_estimate';
                }
            }
            $changes=array_filter($patch,fn($v,$key)=>$v!==$current['values'][$key]
                ||($v===null&&!isset($current['sources'][$key]))
                ||(isset($current['sources'][$key])&&in_array($current['sources'][$key]['source'],['legacy_design_estimate','calculated_layout','calculated_estimate'],true)&&!isset($generated[$key])),
                ARRAY_FILTER_USE_BOTH);
            if (!$changes) return $current;
            // Carton quantities, dimensions and weight describe one packaging generation.
            if (array_key_exists('units_per_carton',$changes)&&$current['values']['units_per_carton']!==null) {
                foreach (['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'] as $key)
                    if ($current['values'][$key]!==null&&!array_key_exists($key,$patch))
                        throw ValidationException::withMessages(['patch.units_per_carton'=>'调整装箱数量时，请同时确认或清除原外箱尺寸和毛重。']);
            }
            $geometry=['package_length_cm','package_width_cm','package_height_cm','carton_length_cm','carton_width_cm','carton_height_cm','units_per_carton'];
            if (array_intersect($geometry,array_keys($changes))) {
                $next=array_replace($current['values'],$patch);
                if (collect($geometry)->every(fn($key)=>($next[$key]??0)>0)) {
                    $needed=$next['package_length_cm']*$next['package_width_cm']*$next['package_height_cm']*$next['units_per_carton'];
                    $available=$next['carton_length_cm']*$next['carton_width_cm']*$next['carton_height_cm'];
                    if ($needed>$available+0.000001)
                        throw ValidationException::withMessages(['patch.units_per_carton'=>'单件包装体积 × 装箱数量超过外箱容积，请核实。']);
                }
            }
            $prior=ProductParameterSubmission::query()->where('product_id',$id)->where('status',self::STATUS)->latest('id')->first();
            $snapshot=$prior?->measurements??[];
            $snapshot['values']??=[]; $snapshot['sources']??=[]; $snapshot['native_sources']??=[];
            $source=['source'=>$restock?'restock_actual':'shared_edit','actor_id'=>$actor->id,'updated_at'=>now()->toIso8601String()];
            foreach ($changes as $key=>$value) {
                if (isset(self::NATIVE_FIELDS[$key])) {
                    $column=self::NATIVE_FIELDS[$key];
                    if (in_array($key,['weight_kg','shipping_weight_kg'],true)) {
                        $kind=$key==='weight_kg'?'product_weight':'shipping_reference_weight';
                        if ($value===null) $this->weights->clearWeight($product,$kind,$actor->id);
                        else $this->weights->createAndAdoptManualEntry($product,$kind,$value,$actor->id,confirmed:true);
                    } else {
                        $product->setAttribute($column,$value); $product->save();
                    }
                    $snapshot['native_sources'][$key]=$source+['value'=>$value];
                    if(in_array($key,['weight_kg','shipping_weight_kg'],true)){
                        $product->refresh();
                        $snapshot['native_sources'][$key]['evidence_id']=$product->getAttribute($key==='weight_kg'?'weight_evidence_id':'shipping_weight_evidence_id');
                    }
                } else {
                    $snapshot['values'][$key]=$value; $snapshot['sources'][$key]=array_replace($source,['source'=>$generated[$key]??($restock?'restock_actual':'shared_edit')]);
                }
            }
            // Reconfirmed unchanged carton fields must be bound to the new count.
            if (array_key_exists('units_per_carton',$changes)) {
                foreach (['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'] as $key) {
                    if (array_key_exists($key,$patch)) {
                        $snapshot['values'][$key]=$patch[$key]; $snapshot['sources'][$key]=array_replace($source,['source'=>$generated[$key]??($restock?'restock_actual':'shared_edit')]);
                    }
                }
            }
            $record=ProductParameterSubmission::create(['product_id'=>$id,'task_id'=>null,'created_by'=>$actor->id,
                'status'=>self::STATUS,'measurements'=>$snapshot,'accessories'=>[],'notes'=>'共享产品参数版本','submitted_at'=>now()]);
            $next=$this->forProductIds([$id])[$id];
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'product.shared_parameters.updated',ProductParameterSubmission::class,$record->id,
                before:['product_id'=>$id,'sku'=>$product->sku,'revision'=>$current['revision'],'fields'=>array_intersect_key($current['values'],$changes),'sources'=>array_intersect_key($current['sources'],$changes)],
                after:['product_id'=>$id,'sku'=>$product->sku,'revision'=>$next['revision'],'fields'=>array_intersect_key($next['values'],$changes),'sources'=>array_intersect_key($next['sources'],$changes)],reason:'shared_product_parameter_edit');
            return $next;
        });
    }
}
