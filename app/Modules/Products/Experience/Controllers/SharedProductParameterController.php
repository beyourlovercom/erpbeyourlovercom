<?php

namespace App\Modules\Products\Experience\Controllers;

use App\Modules\Products\Application\SharedProductParameters;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterTask;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use App\Modules\Shell\Application\UserUiPreferenceService;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class SharedProductParameterController
{
    private const HIDDEN_NAMESPACE='products.parameter-master.hidden.v1';

    private function hiddenIds(Request $request): array
    {
        $raw=app(UserUiPreferenceService::class)->get($request->user(),self::HIDDEN_NAMESPACE)['ids']??[];
        return is_array($raw)?array_values(array_unique(array_filter($raw,fn($id)=>is_int($id)&&$id>0))):[];
    }

    private function filled(array $row): bool
    {
        foreach ($row['sources'] as $key=>$source) {
            if (in_array($source['source']??null,['shared_edit','restock_actual','restock_reference','approved','legacy_design_estimate','calculated_layout','calculated_estimate','profile'],true)
                && ($row['values'][$key]??null)!==null && $row['values'][$key]!=='') return true;
        }
        return false;
    }

    public function visibility(Request $request,int $product): JsonResponse
    {
        abort_unless($this->scope($request)->whereKey($product)->exists(),403);
        $data=$request->validate(['hidden'=>'required|boolean']);
        return DB::transaction(function () use ($request,$product,$data) {
            User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $ids=$this->hiddenIds($request);
            if ($data['hidden']) $ids=array_values(array_unique([...$ids,$product]));
            else $ids=array_values(array_diff($ids,[$product]));
            abort_if(count($ids)>10000,422,'屏蔽数量超过上限');
            app(UserUiPreferenceService::class)->put($request->user(),self::HIDDEN_NAMESPACE,['ids'=>$ids]);
            return response()->json(['hidden'=>$data['hidden']]);
        });
    }

    private function scope(Request $request)
    {
        $user=$request->user();
        abort_unless($user->is_active,403);
        $global=$user->can('products.design.operate')||($user->can('products.view')&&$user->can('products.operate'));
        $query=Product::query()->businessCatalog()->whereNotNull('sku')->where('sku','!=','');
        if (!$global) {
            abort_unless($user->can('products.parameters.submit'),403);
            $query->whereIn('id',ProductParameterTask::query()->where('assigned_user_id',$user->id)->where('enabled',true)->select('product_id'));
        }
        return $query;
    }

    /** Evaluate current displayed values, never the presence of a history record. */
    private function matchesFields(array $values,array $filters): bool
    {
        $present=static fn($key)=>isset($values[$key])&&$values[$key]!=='';
        $dimensions=count(array_filter(['product_length_cm','product_width_cm','product_height_cm'],$present));
        if(!empty($filters['product_size'])&&$filters['product_size']!==match($dimensions){0=>'empty',3=>'complete',default=>'partial'})return false;
        foreach(['net_weight_kg','weight_kg','shipping_weight_kg'] as $key){
            if(!empty($filters[$key])&&$filters[$key]!==($present($key)?'filled':'empty'))return false;
        }
        return true;
    }

    public function index(Request $request, SharedProductParameters $master): JsonResponse
    {
        $data=$request->validate(['field_filters'=>'sometimes|array:product_size,net_weight_kg,weight_kg,shipping_weight_kg','field_filters.product_size'=>'nullable|in:empty,partial,complete','field_filters.net_weight_kg'=>'nullable|in:empty,filled','field_filters.weight_kg'=>'nullable|in:empty,filled','field_filters.shipping_weight_kg'=>'nullable|in:empty,filled','q'=>'nullable|string|max:200','brand'=>'nullable|string|max:255','status'=>'nullable|in:filled,unfilled','visibility'=>'nullable|in:visible,hidden,all','product_id'=>'nullable|integer|min:1','page'=>'nullable|integer|min:1','per_page'=>'nullable|integer|in:20,50,100']);
        $base=$this->scope($request);
        if (!empty($data['product_id'])) {
            abort_unless((clone $base)->whereKey($data['product_id'])->exists(),403);
            $base->whereKey($data['product_id']);
        }
        $brands=(clone $base)->whereNotNull('brand')->where('brand','!=','')->distinct()->orderBy('brand')->pluck('brand')->values();
        if (isset($data['brand']) && $data['brand']!=='') $base->where('brand',$data['brand']);
        $q=trim($data['q']??'');
        $hidden=$this->hiddenIds($request);
        $hiddenCount=(clone $this->scope($request))->whereIn('id',$hidden)->count();
        if (empty($data['product_id'])) {
            $visibility=$data['visibility']??'visible';
            if ($visibility==='hidden') $base->whereIn('id',$hidden);
            elseif ($visibility==='visible') $base->whereNotIn('id',$hidden);
        }

        if($q!=='') $base->where(fn($sub)=>$sub->where('sku','like','%'.$q.'%')->orWhere('name','like','%'.$q.'%'));
        $fieldFilters=array_filter($data['field_filters']??[]);
        if (!empty($data['status'])||$fieldFilters) {
            $matches=[];
            (clone $base)->select('id')->chunkById(100,function($products)use($master,$data,$fieldFilters,&$matches){
                foreach($master->forProductIds($products->modelKeys()) as $id=>$row)
                    if ((empty($data['status'])||$this->filled($row)===($data['status']==='filled'))&&$this->matchesFields($row['values'],$fieldFilters)) $matches[]=$id;
            });
            $base->whereIn('id',$matches);
        }
        $page=$base->orderBy('sku')->orderBy('id')->paginate((int)($data['per_page']??50),['id','sku','name','brand']);
        $rows=$master->forProductIds($page->getCollection()->modelKeys());
        $actors=collect($rows)->flatMap(fn($r)=>collect($r['sources'])->pluck('actor_id'))->filter()->unique()->values();
        $names=DB::table('users')->whereIn('id',$actors)->pluck('name','id');
        return response()->json(['page'=>$page->through(function($p)use($rows,$names,$hidden){
            $row=$rows[$p->id];
            foreach($row['sources'] as &$source) if(isset($source['actor_id'])) $source['actor_name']=$names->get($source['actor_id']);
            unset($source);
            return ['id'=>$p->id,'sku'=>$p->sku,'name'=>$p->name,'brand'=>$p->brand,'filled'=>$this->filled($row),'hidden'=>in_array((int)$p->id,$hidden,true),...$row];
        }),'brands'=>$brands,'hidden_count'=>$hiddenCount,'can_adopt_weight'=>$request->user()->can('products.operate')]);
    }

    public function store(Request $request,int $product,SharedProductParameters $master): JsonResponse
    {
        abort_unless($this->scope($request)->whereKey($product)->exists(),403);
        $data=$request->validate(['revision'=>'required|string|size:64','patch'=>'required|array|min:1']);
        $row=$master->save($product,$data['revision'],$data['patch'],$request->user());
        $names=DB::table('users')->whereIn('id',collect($row['sources'])->pluck('actor_id')->filter()->unique())->pluck('name','id');
        foreach($row['sources'] as &$source) if(isset($source['actor_id'])) $source['actor_name']=$names->get($source['actor_id']);
        unset($source);
        return response()->json($row+['filled'=>$this->filled($row)]);
    }

    public function history(Request $request,int $product): JsonResponse
    {
        abort_unless($this->scope($request)->whereKey($product)->exists(),403);
        $ids=ProductParameterSubmission::query()->where('product_id',$product)->where('status',SharedProductParameters::STATUS)->select('id');
        $page=DB::table('audit_records')->where('action','product.shared_parameters.updated')
            ->where('entity_type',ProductParameterSubmission::class)->whereIn('entity_id',$ids)
            ->orderByDesc('id')->paginate(20);
        $names=DB::table('users')->whereIn('id',$page->getCollection()->pluck('actor_id')->filter()->unique())->pluck('name','id');
        return response()->json($page->through(fn($r)=>[
            'id'=>$r->id,'actor'=>$names->get($r->actor_id),'at'=>$r->created_at,
            'before'=>json_decode($r->before??'null',true),'after'=>json_decode($r->after??'null',true),
        ]));
    }
}
