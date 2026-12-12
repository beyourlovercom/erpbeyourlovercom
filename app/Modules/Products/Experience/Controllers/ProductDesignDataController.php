<?php

namespace App\Modules\Products\Experience\Controllers;

use App\Modules\Products\Application\ProductDesignData;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProductDesignDataController
{
    public function __construct(private readonly ProductDesignData $design) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['q'=>'nullable|string|max:200','status'=>'nullable|in:empty,design_draft,design_ref','page'=>'nullable|integer|min:1','per_page'=>'nullable|integer|in:20,50,100']);
        $latest = ProductParameterSubmission::query()->whereIn('status',[ProductDesignData::DRAFT,ProductDesignData::PUBLISHED])
            ->selectRaw('product_id, MAX(id) AS revision')->groupBy('product_id');
        $base = Product::query()->businessCatalog()->whereNotNull('products.sku')->where('products.sku','!=','')
            ->leftJoinSub($latest,'design_latest','products.id','=','design_latest.product_id')
            ->leftJoin('product_parameter_submissions as design_status','design_status.id','=','design_latest.revision');
        $counts = (clone $base)->selectRaw('design_status.status AS design_status, COUNT(*) AS total')->groupBy('design_status.status')->toBase()->get()->keyBy('design_status');
        $q = trim($data['q'] ?? '');
        if ($q !== '') $base->where(fn($sub)=>$sub->where('products.sku','like','%'.$q.'%')->orWhere('products.name','like','%'.$q.'%'));
        if (($data['status'] ?? '')==='empty') $base->whereNull('design_status.id');
        elseif (!empty($data['status'])) $base->where('design_status.status',$data['status']);
        $page = $base->orderBy('products.sku')->orderBy('products.id')->paginate((int)($data['per_page']??50),[
            'products.id','products.sku','products.name','products.barcode_69','products.length_cm','products.width_cm','products.height_cm','products.weight_kg',
        ]);
        $snapshots = $this->design->forProductIds($page->getCollection()->pluck('id')->all());
        return response()->json(['page'=>$page->through(fn($product)=>[
            'id'=>(int)$product->id,'sku'=>$product->sku,'name'=>$product->name,'barcode_69'=>$product->barcode_69,
            'master_dimensions_cm'=>[$product->length_cm,$product->width_cm,$product->height_cm],
            'master_weight_kg'=>$product->weight_kg,
            ...$snapshots[$product->id],
        ]),'summary'=>['empty'=>(int)($counts->get('')?->total??0),'draft'=>(int)($counts->get(ProductDesignData::DRAFT)?->total??0),'published'=>(int)($counts->get(ProductDesignData::PUBLISHED)?->total??0)]]);
    }

    public function store(Request $request, int $product): JsonResponse
    {
        $data = $request->validate(['revision'=>'present|nullable|integer|min:1','input'=>'present|array','publish'=>'required|boolean']);
        return response()->json($this->design->save($product,$data['revision']??null,$data['input'],(bool)$data['publish'],$request->user()));
    }
}
