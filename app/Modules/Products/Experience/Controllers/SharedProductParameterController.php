<?php

namespace App\Modules\Products\Experience\Controllers;

use App\Modules\Products\Application\SharedProductParameters;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterTask;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class SharedProductParameterController
{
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

    public function index(Request $request, SharedProductParameters $master): JsonResponse
    {
        $data=$request->validate(['q'=>'nullable|string|max:200','brand'=>'nullable|string|max:255','product_id'=>'nullable|integer|min:1','page'=>'nullable|integer|min:1','per_page'=>'nullable|integer|in:20,50,100']);
        $base=$this->scope($request);
        if (!empty($data['product_id'])) {
            abort_unless((clone $base)->whereKey($data['product_id'])->exists(),403);
            $base->whereKey($data['product_id']);
        }
        $brands=(clone $base)->whereNotNull('brand')->where('brand','!=','')->distinct()->orderBy('brand')->pluck('brand')->values();
        if (isset($data['brand']) && $data['brand']!=='') $base->where('brand',$data['brand']);
        $q=trim($data['q']??'');
        if($q!=='') $base->where(fn($sub)=>$sub->where('sku','like','%'.$q.'%')->orWhere('name','like','%'.$q.'%'));
        $page=$base->orderBy('sku')->orderBy('id')->paginate((int)($data['per_page']??50),['id','sku','name','brand']);
        $rows=$master->forProductIds($page->getCollection()->modelKeys());
        $actors=collect($rows)->flatMap(fn($r)=>collect($r['sources'])->pluck('actor_id'))->filter()->unique()->values();
        $names=DB::table('users')->whereIn('id',$actors)->pluck('name','id');
        return response()->json(['page'=>$page->through(function($p)use($rows,$names){
            $row=$rows[$p->id];
            foreach($row['sources'] as &$source) if(isset($source['actor_id'])) $source['actor_name']=$names->get($source['actor_id']);
            unset($source);
            return ['id'=>$p->id,'sku'=>$p->sku,'name'=>$p->name,'brand'=>$p->brand,...$row];
        }),'brands'=>$brands,'can_adopt_weight'=>$request->user()->can('products.operate')]);
    }

    public function store(Request $request,int $product,SharedProductParameters $master): JsonResponse
    {
        abort_unless($this->scope($request)->whereKey($product)->exists(),403);
        $data=$request->validate(['revision'=>'required|string|size:64','patch'=>'required|array|min:1']);
        $row=$master->save($product,$data['revision'],$data['patch'],$request->user());
        $names=DB::table('users')->whereIn('id',collect($row['sources'])->pluck('actor_id')->filter()->unique())->pluck('name','id');
        foreach($row['sources'] as &$source) if(isset($source['actor_id'])) $source['actor_name']=$names->get($source['actor_id']);
        unset($source);
        return response()->json($row);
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
