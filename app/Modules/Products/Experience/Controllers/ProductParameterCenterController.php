<?php

namespace App\Modules\Products\Experience\Controllers;

use App\Modules\Products\Application\ProductDesignData;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use App\Modules\Products\Infrastructure\Models\ProductParameterTask;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class ProductParameterCenterController
{
    /** Keep legacy URLs and their existing authorization contracts. */
    public static function tabs($user): array
    {
        $items = [];
        if ($user->can('products.view')) $items[] = ['key'=>'overview','label'=>'参数总览','href'=>'/products/parameter-center'];
        if ($user->can('products.design.operate') || ($user->can('products.operate') && $user->can('products.view'))) $items[] = ['key'=>'design','label'=>'产品参数','href'=>'/products/weight-evidence?tab=design'];
        if ($user->can('products.view') && $user->can('products.operate')) $items[] = ['key'=>'factory','label'=>'工厂填报','href'=>'/products/parameter-center?view=factory'];
        elseif ($user->can('products.parameters.submit')) $items[] = ['key'=>'factory','label'=>'工厂填报','href'=>'/products/factory-parameters'];
        if ($user->can('inventory.packaging.submit') || $user->can('inventory.packaging.review') || $user->can('inventory.view')) $items[] = ['key'=>'packaging','label'=>'包装与测量','href'=>'/inventory/packaging'];
        if ($user->can('products.view')) $items[] = ['key'=>'evidence','label'=>'重量证据','href'=>'/products/weight-evidence'];
        return $items;
    }

    public function index(Request $request, ProductDesignData $design): Response|RedirectResponse
    {
        $user=$request->user();
        $tabs=self::tabs($user);
        abort_if(!$tabs,403);
        if (!$user->can('products.view')) return redirect($tabs[0]['href']);
        $data=$request->validate(['q'=>'nullable|string|max:200','per_page'=>'nullable|integer|in:20,50,100','view'=>'nullable|in:factory']);
        $factory=($data['view']??'')==='factory';
        if ($factory) abort_unless($user->can('products.operate'),403);
        $base=Product::query()->businessCatalog()->whereNotNull('sku')->where('sku','!=','');
        $total=(clone $base)->count();
        $allIds=(clone $base)->select('id');
        $published=ProductParameterSubmission::query()->whereIn('product_id',$allIds)->where('status',\App\Modules\Products\Application\SharedProductParameters::STATUS)->distinct()->count('product_id');
        $enabled=ProductParameterTask::query()->whereIn('product_id',$allIds)->where('enabled',true);
        $factoryTotal=(clone $enabled)->count();
        // Exact current assignment, not a previous assignee's or another product's records.
        $latest=ProductParameterSubmission::query()
            ->join('product_parameter_tasks as task','task.id','=','product_parameter_submissions.task_id')
            ->whereColumn('task.product_id','product_parameter_submissions.product_id')
            ->whereColumn('task.assigned_user_id','product_parameter_submissions.created_by')
            ->where('task.enabled',true)->whereIn('task.product_id',$allIds)
            ->whereIn('product_parameter_submissions.status',['draft','submitted','approved','rejected'])
            ->selectRaw('MAX(product_parameter_submissions.id) as id')->groupBy('task.id');
        $finished=ProductParameterSubmission::query()->whereIn('id',clone $latest)->whereIn('status',['submitted','approved'])->count();
        $pending=ProductParameterSubmission::query()->whereIn('product_id',$allIds)->where('status','submitted')->count();
        $q=trim($data['q']??'');
        if($q!=='') $base->where(fn($query)=>$query->where('sku','like','%'.$q.'%')->orWhere('name','like','%'.$q.'%'));
        $page=$base->orderBy('sku')->orderBy('id')->paginate((int)($data['per_page']??50),['id','sku','name','weight_kg','shipping_weight_kg','barcode_69'])->withQueryString();
        $ids=$page->getCollection()->pluck('id')->all();
        $refs=ProductParameterSubmission::query()->whereIn('product_id',$ids)->where('status',\App\Modules\Products\Application\SharedProductParameters::STATUS)->distinct()->pluck('product_id')->flip();
        $tasks=ProductParameterTask::query()->whereIn('product_id',$ids)->where('enabled',true)->get()->keyBy('product_id');
        $pageLatest=(clone $latest)->whereIn('task.product_id',$ids);
        $records=ProductParameterSubmission::query()->whereIn('id',$pageLatest)->get()->keyBy('task_id');
        $page->through(function($p)use($refs,$tasks,$records){
            $task=$tasks->get($p->id);$record=$task?$records->get($task->id):null;
            return ['id'=>$p->id,'sku'=>$p->sku,'name'=>$p->name,'design_status'=>$refs->has($p->id)?'parameter_master':null,'design_published'=>$refs->has($p->id),
                'factory_status'=>$task?($record?->status??'not_started'):'unassigned','weight_kg'=>$p->weight_kg,'shipping_weight_kg'=>$p->shipping_weight_kg,'barcode_69'=>$p->barcode_69];
        });
        return Inertia::render('Products/ParameterCenter',['parameterCenterTabs'=>$tabs,'page'=>$page,'q'=>$q,'factory'=>$factory,'canManage'=>$user->can('products.operate'),'summary'=>['total'=>$total,'design_missing'=>$total-$published,'factory_assigned'=>$factoryTotal,'factory_missing'=>$factoryTotal-$finished,'factory_pending_review'=>$pending]]);
    }
}
