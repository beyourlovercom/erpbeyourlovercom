<?php

namespace App\Modules\Products\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Application\ProductPackagingStandardReader;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/** Effective restock facts and historical references in the existing product parameter register. */
final class ProductRestockParameters
{
    public const STATUS = 'restock_ref';
    public const ACTUAL = 'restock_actual';
    public const FIELDS = ['units_per_carton','unit_length_cm','unit_width_cm','unit_height_cm','unit_weight_kg','carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'];

    public const MEASUREMENT_KEYS = ['unit_length_cm'=>'package_length_cm','unit_width_cm'=>'package_width_cm','unit_height_cm'=>'package_height_cm','unit_weight_kg'=>'color_box_gross_kg'];

    /** Product detail and restock use the same effective packaging facts. */
    public function productMeasurements(int $id): array
    {
        $row=app(SharedProductParameters::class)->forProductIds([$id])[$id]??null;
        if ($row) return $row['values'];
        $facts=$this->legacyForProductIds([$id])[$id];
        $values=[];
        foreach(self::FIELDS as $key) if($facts[$key]!==null) $values[self::MEASUREMENT_KEYS[$key]??$key]=$facts[$key];
        return $values;
    }

    public function shared(int $id): array
    {
        $master=DB::table('products')->where('id',$id)->first(['length_cm','width_cm','height_cm','weight_kg','shipping_weight_kg']);
        abort_unless($master,404);
        $facts=$this->forProductIds([$id],true)[$id];
        $revision=$facts['parameter_revision']??null;
        unset($facts['parameter_revision']);
        return ['parameters'=>$facts, 'master'=>$master, 'revision'=>$revision,'design_reference'=>null];
    }

    public function __construct(private readonly ProductPackagingStandardReader $standards, private readonly AuditRecorder $audit) {}

    /** Separate published engineering references; never merged into actual document defaults. */
    public function designReferenceForProductIds(array $ids): array
    {
        $records=app(ProductDesignData::class)->forProductIds($ids);
        $out=[];
        foreach($records as $id=>$row)$out[$id]=$row['published'];
        return $out;
    }

    /** Unified planning projection; legacy actual records remain immutable evidence. */
    public function forProductIds(array $ids,bool $includeRevision=false): array
    {
        $out=$this->legacyForProductIds($ids);
        $rows=app(SharedProductParameters::class)->forProductIds($ids);
        foreach ($rows as $id=>$row) {
            if($includeRevision) $out[$id]['parameter_revision']=$row['revision'];
            if(isset($row['sources']['restock_code']))$out[$id]['code']=$row['values']['restock_code'];
            foreach(self::FIELDS as $key) {
                $canonical=self::MEASUREMENT_KEYS[$key]??$key;
                // Keep legacy parcel defaults only if a sale-box value was never maintained.
                if (!isset($row['sources'][$canonical])) continue;
                $out[$id][$key]=$row['values'][$canonical];
                $out[$id]['sources'][$key]=$row['sources'][$canonical]['source'];
            }
        }
        return $out;
    }

    /** Existing physical evidence projection used as initial master baseline. */
    public function legacyForProductIds(array $ids,bool $includeParcelDefaults=true,?\Illuminate\Support\Collection $history=null): array
    {
        $ids=array_values(array_unique(array_map('intval',$ids)));
        if (!$ids) return [];
        $profiles=DB::table('product_packaging_profiles')->where('is_active',true)->whereIn('product_id',$ids)->orderByDesc('id')->get()->unique('product_id')->keyBy('product_id');
        $history??=ProductParameterSubmission::query()->whereIn('product_id',$ids)->whereIn('status',['approved',self::STATUS,self::ACTUAL])->orderByDesc('id')->get()->groupBy('product_id');
        $standards=$includeParcelDefaults?$this->standards->forProductIds($ids):[];
        $out=[];
        foreach($ids as $id){
            $records=$history->get($id,collect());
            $approved=$records->where('status','approved')->sortByDesc('reviewed_at');
            $references=$records->where('status',self::STATUS);
            $actual=$records->where('status',self::ACTUAL)->filter(fn($r)=>!isset($r->measurements['_shared_revision']));
            $result=array_fill_keys(self::FIELDS,null);
            $sources=[];
            $put=function(string $key,mixed $v,string $source)use(&$result,&$sources){
                if($result[$key]!==null||!is_numeric($v)||!is_finite((float)$v)||(float)$v<=0)return;
                if($key==='units_per_carton'&&floor((float)$v)!==(float)$v)return;
                $result[$key]=$key==='units_per_carton'?(int)$v:(float)$v;
                $sources[$key]=$source;
            };
            foreach($actual as $r)$put('units_per_carton',$r->measurements['units_per_carton']??null,'restock_actual');
            foreach($approved as $r)$put('units_per_carton',$r->measurements['units_per_carton']??null,'approved');
            $put('units_per_carton',$profiles->get($id)?->units_per_carton,'profile');
            foreach($references as $r)$put('units_per_carton',$r->measurements['units_per_carton']??null,'restock_reference');
            $result['code']=null;
            $cartonGenerationOpen=true;
            foreach($actual as $r){
                $m=$r->measurements??[];
                if($result['code']===null && filled($m['restock_code']??null))$result['code']=$m['restock_code'];
                foreach(['unit_length_cm','unit_width_cm','unit_height_cm','unit_weight_kg'] as $key)$put($key,$m[self::MEASUREMENT_KEYS[$key]]??null,'restock_actual');
                if(isset($m['units_per_carton'])&&(int)$m['units_per_carton']!==$result['units_per_carton'])$cartonGenerationOpen=false;
                if($cartonGenerationOpen&&$result['units_per_carton']!==null&&(int)($m['units_per_carton']??0)===$result['units_per_carton']){
                    foreach(['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'] as $key)$put($key,$m[$key]??null,'restock_actual');
                }
            }
            $standard=$standards[$id]??[];
            if($includeParcelDefaults) {
                foreach(['length','width','height'] as $axis)$put('unit_'.$axis.'_cm',$standard['packaging_'.$axis.'_cm']??null,'approved_shipping');
                $put('unit_weight_kg',$standard['packaged_weight_kg']??null,'approved_shipping');
            }
            foreach($approved as $r){
                $m=$r->measurements??[];
                foreach(['length','width','height'] as $axis)$put('unit_'.$axis.'_cm',$m['package_'.$axis.'_cm']??null,'approved');
                $put('unit_weight_kg',$m['color_box_gross_kg']??null,'approved');
                if($result['units_per_carton']!==null&&(int)($m['units_per_carton']??0)===$result['units_per_carton']){
                    foreach(['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'] as $key)$put($key,$m[$key]??null,'approved');
                }
            }
            foreach($references as $r){
                $m=$r->measurements??[];
                foreach(['unit_length_cm','unit_width_cm','unit_height_cm','unit_weight_kg'] as $key)$put($key,$m[self::MEASUREMENT_KEYS[$key]??$key]??$m[$key]??null,'restock_reference');
                if($result['units_per_carton']!==null&&(int)($m['units_per_carton']??0)===$result['units_per_carton']){
                    foreach(['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'] as $key)$put($key,$m[self::MEASUREMENT_KEYS[$key]??$key]??$m[$key]??null,'restock_reference');
                }
            }
            $result['sources']=$sources;
            $out[$id]=$result;
        }
        return $out;
    }

    /** Explicit SKU synchronization. The caller must send the original displayed revision. */
    public function rememberActual(int $productId,array $candidate,string $reference,Authenticatable $actor,?array $expected=null): void
    {
        DB::transaction(function()use($productId,$candidate,$reference,$actor,$expected){
            $product=DB::table('products')->where('id',$productId)->lockForUpdate()->first();
            abort_unless($product,404);
            $shared=app(SharedProductParameters::class);
            $row=$shared->forProductIds([$productId])[$productId]??null;
            if (!$row||!is_string($expected['revision']??null)||!hash_equals($row['revision'],$expected['revision']))
                throw \Illuminate\Validation\ValidationException::withMessages(['parameters'=>'产品参数版本缺失或已被其他员工修改，请重新打开核对。']);
            $current=$row['values'];
            if(array_key_exists('units_per_carton',$expected)&&(int)($expected['units_per_carton']??0)!==(int)($current['units_per_carton']??0))
                throw \Illuminate\Validation\ValidationException::withMessages(['parameters.units_per_carton'=>'每箱数量已变化，请重新打开核对。']);
            $patch=[];
            foreach(self::FIELDS as $key){
                if(!array_key_exists($key,$candidate))continue;
                $patch[self::MEASUREMENT_KEYS[$key]??$key]=$candidate[$key];
            }
            if(array_key_exists('code',$candidate))$patch['restock_code']=$candidate['code'];
            if(array_key_exists('units_per_carton',$patch)&&(int)$patch['units_per_carton']!==(int)($current['units_per_carton']??0)){
                foreach(['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'] as $key)
                    if(!array_key_exists($key,$patch))$patch[$key]=null;
            }
            if(!$patch)return;
            $merged=array_replace($current,$patch);
            foreach(['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'] as $key)
                if(array_key_exists($key,$patch)&&$patch[$key]!==null&&!$merged['units_per_carton'])
                    throw \Illuminate\Validation\ValidationException::withMessages(['parameters.units_per_carton'=>'请填写整箱对应的每箱数量。']);
            // Persist shared changes BEFORE evidence; first effective write and later writes have identical history.
            $next=$shared->saveRestockPatch($productId,$expected['revision'],$patch,$actor);
            if($next['revision']===$row['revision'])return;
            $changes=array_filter(array_intersect_key($next['values'],$patch),fn($v,$key)=>$v!==$current[$key]||($next['sources'][$key]??null)!==($row['sources'][$key]??null),ARRAY_FILTER_USE_BOTH);
            $evidence=$changes+['_shared_revision'=>$next['revision']];
            if(array_intersect(array_keys($changes),['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg']))$evidence['units_per_carton']=$next['values']['units_per_carton'];
            $record=ProductParameterSubmission::query()->create(['product_id'=>$productId,'task_id'=>null,'created_by'=>$actor->getAuthIdentifier(),'status'=>self::ACTUAL,'measurements'=>$evidence,'accessories'=>[],'notes'=>'备货人工确认实际参数：'.$reference,'submitted_at'=>now()]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'product.restock_parameters.actual_saved',ProductParameterSubmission::class,$record->id,
                ['product_id'=>$productId,'measurements'=>array_intersect_key($current,$changes),'revision'=>$row['revision']],
                ['product_id'=>$productId,'measurements'=>$changes,'reference'=>$reference,'revision'=>$next['revision']]);
        });
    }

    /** Fill missing fields only. An ordinary restock never creates approved measurements. */
    public function remember(int $productId,array $candidate,string $reference,Authenticatable $actor,bool $replaceReferences=false): void
    {
        DB::transaction(function()use($productId,$candidate,$reference,$actor,$replaceReferences){
            if(!DB::table('products')->where('id',$productId)->lockForUpdate()->first())return;
            $master=app(SharedProductParameters::class);
            $before=$master->forProductIds([$productId])[$productId]??null;
            $current=$this->forProductIds([$productId])[$productId];
            $new=[];
            foreach(self::FIELDS as $key){
                $canonicalKey=self::MEASUREMENT_KEYS[$key]??$key;
                if(isset($before['sources'][$canonicalKey])&&$before['values'][$canonicalKey]===null)continue;
                $value=$candidate[$key]??null;
                if(!is_numeric($value)||!is_finite((float)$value)||(float)$value<=0)continue;
                if($current[$key]!==null && (!$replaceReferences || ($current['sources'][$key]??null)!=='restock_reference' || (float)$current[$key]===(float)$value))continue;
                // A reference case-count change must not invalidate previously recorded carton dimensions.
                if($key==='units_per_carton' && $current[$key]!==null)continue;
                if($key==='units_per_carton'&&floor((float)$value)!==(float)$value)continue;
                if(str_starts_with($key,'carton_')&&((int)($candidate['units_per_carton']??0)!==(int)($current['units_per_carton']??$new['units_per_carton']??0)||empty($candidate['units_per_carton'])))continue;
                $new[$key]=$key==='units_per_carton'?(int)$value:(float)$value;
            }
            if(!$new)return;
            if(array_filter(array_keys($new),fn($key)=>str_starts_with($key,'carton_')))$new['units_per_carton']=(int)$candidate['units_per_carton'];
            $canonical=[]; foreach($new as $key=>$value)$canonical[self::MEASUREMENT_KEYS[$key]??$key]=$value;
            $record=ProductParameterSubmission::query()->create(['product_id'=>$productId,'task_id'=>null,'created_by'=>$actor->getAuthIdentifier(),'status'=>self::STATUS,'measurements'=>$canonical,'accessories'=>[],'notes'=>'备货实测参考（未审核）：'.$reference,'submitted_at'=>now()]);
            if($before)$master->recordEffectiveChange($productId,$before,$actor,'restock_reference_added');
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'product.restock_parameters.reference_added',ProductParameterSubmission::class,$record->id,null,['product_id'=>$productId,'measurements'=>$new,'reference'=>$reference]);
        });
    }
}
