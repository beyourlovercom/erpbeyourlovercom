<?php

namespace App\Modules\Products\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductCostSource;
use App\Modules\Products\Infrastructure\Models\ProductMaterialVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProductMaterialVersionController
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function upsert(Request $request, int $productId): JsonResponse
    {
        $data=$request->validate([
            'material_code'=>['required','string','max:128'],
            'material_name'=>['required','string','max:10000'],
            'same_physical_product_confirmed'=>['accepted'],
            'binding_evidence'=>['required','string','min:20','max:1000'],
            'factory_stock_approved'=>['required','boolean'],
        ]);
        return $this->applyVerified($request, $productId, $data);
    }

    /** Owner choice is a durable identity decision, not destruction of source evidence. */
    public function selectVersion(Request $request, int $productId): JsonResponse
    {
        $data=$request->validate([
            'material_id'=>['required','integer'],
            'expected_ids'=>['required','array','min:2'],
            'expected_ids.*'=>['required','integer','distinct'],
        ]);
        return DB::transaction(function() use($request,$productId,$data): JsonResponse {
            $factory=Warehouse::query()->whereRaw('UPPER(code) = ?', ['FACTORY'])->lockForUpdate()->firstOrFail();
            $product=Product::query()->businessCatalog()->where('is_active',true)->lockForUpdate()->findOrFail($productId);
            abort_if(!$product->sku || strcasecmp($product->sku,'gift')===0,422,'占位商品不能确认物料');
            $versions=$product->materialVersions()->orderBy('id')->lockForUpdate()->get();
            $expected=collect($data['expected_ids'])->map(fn($id)=>(int)$id)->sort()->values()->all();
            abort_unless($versions->pluck('id')->map(fn($id)=>(int)$id)->all()===$expected,409,'物料列表已变化，请刷新后重新选择');
            $chosen=$versions->firstWhere('id',(int)$data['material_id']);
            abort_unless($chosen,422,'只能选择当前商品已关联的物料版本');
            abort_if(trim($chosen->material_name)==='',422,'选中版本缺少原始名称');
            $others=$versions->reject(fn($v)=>$v->id===$chosen->id);
            $stockChanged=$others->contains(fn($v)=>$v->factory_stock_approved);
            abort_if($stockChanged&&!$request->user()->can('inventory.operate'),403,'移除已核准库存版本需要库存操作权限');
            $before=['material_full_name'=>$product->material_full_name,'selected_material_code_key'=>$product->selected_material_code_key,'versions'=>$versions->map(fn($v)=>$v->only(['id','material_code','material_name','factory_stock_approved','binding_source','binding_evidence','factory_stock_evidence','verified_by','verified_at']))->all()];
            foreach($others as $v) {
                $v->forceFill(['product_id'=>null,'binding_source'=>'manual_excluded',
                    'binding_evidence'=>'人工选择唯一版本，原关联商品 ID: '.$productId,
                    'factory_stock_approved'=>false,'factory_stock_evidence'=>'manual_excluded: '.$productId,
                    'verified_by'=>$request->user()->getAuthIdentifier(),'verified_at'=>now()])->save();
            }
            $chosen->forceFill(['binding_source'=>'manual_verified','verified_by'=>$request->user()->getAuthIdentifier(),'verified_at'=>now()])->save();
            $product->forceFill(['selected_material_code_key'=>$chosen->code_key,'material_full_name'=>$product->material_name_manual_override ? $product->material_full_name : $chosen->material_name])->save();
            // Do not change quantities or reservations; stale approved aggregate must not remain sellable.
            if($stockChanged) WarehouseInventory::query()->where('warehouse_id',$factory->id)->where('product_id',$productId)->update(['factory_native_status'=>'held']);
            $this->audit->record(AuditActor::user($request->user(),AuditSource::Web),'product.material_version_selected',Product::class,$productId,$before,
                ['selected_material_code_key'=>$chosen->code_key,'material_full_name'=>$chosen->material_name,'excluded_codes'=>$others->pluck('material_code')->all(),'factory_availability_held'=>$stockChanged],
                'manual_unique_material_version');
            return response()->json(['message'=>'已确认唯一物料版本；原始记录保留','removed'=>$others->count(),'factory_availability_held'=>$stockChanged]);
        });
    }

    /** Matrix editor V2.1: name-only saves never touch material identities or stock. */
    public function updateInfo(Request $request, int $productId): JsonResponse
    {
        $data=$request->validate([
            'material_code'=>['nullable','string','max:128'],
            'material_name'=>['present','nullable','string','max:10000'],
            'binding_evidence'=>['nullable','string'],
            'factory_stock_approved'=>['sometimes','boolean'],
            'manual_material_edit'=>['sometimes','boolean'],
            'material_id'=>['nullable','integer'],
            'expected_material_code'=>['nullable','string','max:128'],
            'expected_display_name'=>['nullable','string','max:10000'],
        ]);
        if ($data['manual_material_edit']??false) {
            return $this->correctMatrixInfo($request,$productId,$data);
        }
        $note=trim((string)($data['binding_evidence']??''));
        abort_if(strlen($note)>60000,422,'备注超出数据库存储容量');
        $code=trim((string)($data['material_code']??''));
        if ($code==='') {
            abort_if(array_key_exists('factory_stock_approved',$data),422,'仅保存名称时不能修改库存范围');
            return DB::transaction(function() use($request,$productId,$data,$note): JsonResponse {
                $product=Product::query()->businessCatalog()->lockForUpdate()->findOrFail($productId);
                abort_if(!$product->sku || strcasecmp($product->sku,'gift')===0,422,'占位商品不能维护实际物料名称');
                $before=$product->material_full_name;
                $product->forceFill(['material_full_name'=>$data['material_name'], 'material_name_manual_override'=>true])->save();
                $product->refresh();
                abort_unless($product->material_full_name === $data['material_name'], 409, '库存表名称未实际保存，请重试');
                $this->audit->record(AuditActor::user($request->user(),AuditSource::Web),
                    'product.material_display_name_updated',Product::class,$productId,
                    ['material_full_name'=>$before],['material_full_name'=>$product->material_full_name,'note'=>$note],
                    'matrix_name_only_save');
                return response()->json(['message'=>'库存表名称已保存；库存及映射未改变']);
            });
        }
        abort_if(trim((string)$data['material_name']) === '',422,'原表物料名称不能为空');
        $data['material_code']=$code;
        $data['binding_evidence']=$note;
        return $this->applyVerified($request,$productId,$data,true);
    }

    /** Explicit employee correction: preserve native rows, replace a binding rather than renaming raw evidence. */
    private function correctMatrixInfo(Request $request, int $productId, array $data): JsonResponse
    {
        abort_unless(array_key_exists('expected_display_name',$data) && array_key_exists('expected_material_code',$data),422,'缺少编辑版本，请刷新后重试');
        $note=trim((string)($data['binding_evidence']??''));
        abort_if(strlen($note)>60000,422,'备注超出数据库存储容量');
        return DB::transaction(function () use ($request,$productId,$data,$note): JsonResponse {
            $factory=Warehouse::query()->whereRaw('UPPER(code) = ?', ['FACTORY'])->lockForUpdate()->firstOrFail();
            $product=Product::query()->businessCatalog()->lockForUpdate()->findOrFail($productId);
            abort_if(!$product->sku || strcasecmp($product->sku,'gift')===0,422,'占位商品不能维护实际物料');
            abort_unless((string)$product->material_full_name===(string)$data['expected_display_name'],409,'库存表名称已被其他操作更新，请刷新后重试');
            $old=null;
            if (isset($data['material_id'])) {
                $old=$product->materialVersions()->whereKey($data['material_id'])->lockForUpdate()->first();
                abort_unless($old && $old->material_code===$data['expected_material_code'],409,'物料关联已变化，请刷新后重试');
            } else {
                abort_if($data['expected_material_code']!==null,409,'物料关联已变化，请刷新后重试');
            }
            $code=trim((string)($data['material_code']??''));
            $key=ProductMaterialVersion::keyFor($code);
            abort_if($old && $key==='',422,'已有物料版本须填写正确的库存表代码');
            $replace=$old && $old->code_key!==$key;
            $before=[
                'material_full_name'=>$product->material_full_name,
                'selected_material_code_key'=>$product->selected_material_code_key,
                'material'=>$old?->only(['id','material_code','material_name','product_id','binding_source','binding_evidence','factory_stock_approved','factory_stock_evidence']),
            ];
            $target=$old;
            $held=false;
            if ($key!=='' && (!$old || $replace || array_key_exists('factory_stock_approved',$data))) {
                abort_unless($product->is_active,422,'停用商品只能维护库存表名称');
                $target=ProductMaterialVersion::query()->where('code_key',$key)->lockForUpdate()->first();
                abort_if($replace && $target && (int)$target->product_id===$productId,409,'目标代码已关联本商品，请使用已有物料版本选择入口');
                abort_if($target?->product_id && (int)$target->product_id!==$productId,409,'物料代码已经归属其他 ERP 商品，请先核对其关联');
                $rawName=$target?->material_name??$data['material_name'];
                abort_if(trim((string)$rawName)==='',422,'新登记物料需要库存表名称');
                $selected=$replace && $product->selected_material_code_key===$old->code_key;
                if ($replace) {
                    abort_if(array_key_exists('factory_stock_approved',$data),422,'变更代码后请单独核准新物料库存范围');
                    $held=(bool)$old->factory_stock_approved;
                    abort_if($held && !$request->user()->can('inventory.operate'),403,'修正已核准库存物料的代码需要库存操作权限');
                    $old->forceFill(['product_id'=>null,'binding_source'=>'manual_excluded',
                        'binding_evidence'=>'人工修正库存表代码，原关联商品 ID: '.$productId.'；'.$note,
                        'factory_stock_approved'=>false,'factory_stock_evidence'=>'manual_excluded: '.$productId,
                        'verified_by'=>$request->user()->getAuthIdentifier(),'verified_at'=>now()])->save();
                    if ($selected) $product->forceFill(['selected_material_code_key'=>null])->save();
                }
                $payload=['material_code'=>$code,'material_name'=>$rawName,'binding_evidence'=>$note];
                if (array_key_exists('factory_stock_approved',$data)) $payload['factory_stock_approved']=$data['factory_stock_approved'];
                // A correction must not inherit stock approval from a previously unbound target.
                if ($replace && $target?->factory_stock_approved) $payload['factory_stock_approved']=false;
                $this->applyVerified($request,$productId,$payload,true);
                $target=ProductMaterialVersion::query()->where('code_key',$key)->firstOrFail();
                if ($selected) $product->forceFill(['selected_material_code_key'=>$target->code_key])->save();
                if ($held) WarehouseInventory::query()->where('warehouse_id',$factory->id)->where('product_id',$productId)->update(['factory_native_status'=>'held']);
            }
            abort_if($key==='' && array_key_exists('factory_stock_approved',$data),422,'仅保存名称时不能修改库存范围');
            $product->refresh();
            $product->forceFill(['material_full_name'=>$data['material_name'],'material_name_manual_override'=>true])->save();
            $product->refresh();
            abort_unless($product->material_full_name===$data['material_name'],409,'库存表名称未实际保存，请重试');
            $this->audit->record(AuditActor::user($request->user(),AuditSource::Web),'product.material_info_corrected',Product::class,$productId,$before,
                ['material_full_name'=>$product->material_full_name,'selected_material_code_key'=>$product->selected_material_code_key,
                    'material'=>$target?->only(['id','material_code','material_name','product_id','factory_stock_approved']),
                    'factory_availability_held'=>$held,'note'=>$note],'manual_matrix_material_correction');
            return response()->json(['material'=>$target,'material_name'=>$product->material_full_name,'factory_availability_held'=>$held,
                'message'=>$held?'库存表信息已保存；原库存数量及预留保留，工厂可用库存待重新核准和同步':'库存表信息已保存；工厂原始物料记录保留']);
        });
    }

    /** Same validated mutation contract for single and batch maintenance. */
    public function applyVerified(Request $request, int $productId, array $data, bool $matrixEditor=false): JsonResponse
    {
        if (!$matrixEditor && $data['factory_stock_approved']) {
            abort_unless($request->user()->can('inventory.operate'),403,'没有工厂库存范围核实权限');
        }
        return DB::transaction(function () use($request,$productId,$data,$matrixEditor): JsonResponse {
            Warehouse::query()->whereRaw('UPPER(code) = ?', ['FACTORY'])->lockForUpdate()->firstOrFail();
            $productQuery=Product::query()->where('is_active',true);
            if ($matrixEditor) $productQuery->businessCatalog();
            $product=$productQuery->lockForUpdate()->findOrFail($productId);
            abort_if(!$product->sku || strcasecmp($product->sku,'gift')===0,422,'占位商品不能绑定实际物料');
            $key=ProductMaterialVersion::keyFor($data['material_code']);
            abort_if($key==='' || $key==='GIFT' || mb_strlen($key)>128 || trim($data['material_name'])==='',422,'库存代码和名称不能为空');
            abort_if($product->selected_material_code_key && $product->selected_material_code_key!==$key,409,'已确认唯一物料版本，不可添加其他物料');
            $version=ProductMaterialVersion::query()->where('code_key',$key)->lockForUpdate()->first();
            abort_if($version?->product_id && (int)$version->product_id!==$productId,409,'物料代码已经归属其他 ERP 商品');
            $owners=ProductCostSource::query()->where('status','confirmed')->where('source_type','inventory_cost_book')
                ->whereRaw('UPPER(TRIM(source_key)) = ?',[$key])->distinct()->pluck('product_id')->map(fn($id)=>(int)$id)->all();
            abort_if(count($owners)>1 || ($owners!==[] && $owners!==[$productId]),409,'物料代码与已确认成本档案冲突');
            if ($product->selected_material_code_key) {
                abort_unless($version && $version->product_id===$productId && $version->material_name===$data['material_name'],422,'已确认唯一版本，原表名称仅随库存表同步');
            }
            if ($matrixEditor) {
                // Existing imported names remain the original evidence; edit the business name independently.
                abort_if($version && $version->material_name!==$data['material_name'],422,'原表物料名称必须与已有记录一致；如需改显示名称，请点击库存表名称单独编辑');
                $oldApproval=(bool)($version?->factory_stock_approved??false);
                $approved=array_key_exists('factory_stock_approved',$data)?(bool)$data['factory_stock_approved']:$oldApproval;
                abort_if($approved!==$oldApproval && !$request->user()->can('inventory.operate'),403,'没有修改工厂库存范围权限');
                $data['factory_stock_approved']=$approved;
            }
            abort_if($version && $version->factory_stock_approved !== (bool)$data['factory_stock_approved'] && !$request->user()->can('inventory.operate'),403,'没有修改工厂库存范围权限');
            $version??=new ProductMaterialVersion(['material_code'=>trim($data['material_code']),'code_key'=>$key]);
            $before=$version->exists?$version->only(['product_id','material_name','binding_source','factory_stock_approved']):null;
            if ($data['factory_stock_approved'] && (!$matrixEditor || !$version->factory_stock_approved)) {
                $version->factory_stock_evidence='manual_verified: '.trim($data['binding_evidence']);
            } elseif (!$data['factory_stock_approved'] && $version->factory_stock_approved) {
                $version->factory_stock_evidence='manual_revoked: '.trim($data['binding_evidence']);
            }
            $version->fill(['material_name'=>$data['material_name'],'product_id'=>$productId,'binding_source'=>'manual_verified',
                'binding_evidence'=>$matrixEditor && $data['binding_evidence']===''?$version->binding_evidence:trim($data['binding_evidence']),'factory_stock_approved'=>(bool)$data['factory_stock_approved'],
                'verified_by'=>$request->user()->getAuthIdentifier(),'verified_at'=>now()])->save();
            if (!$product->material_name_manual_override && $product->materialVersions()->count()===1 && (!$matrixEditor || trim((string)$product->material_full_name)==='')) {
                $product->forceFill(['material_full_name'=>$version->material_name])->save();
            }
            $this->audit->record(AuditActor::user($request->user(),AuditSource::Web),
                'product.material_version_verified',Product::class,$productId,$before,
                ['material_code'=>$version->material_code,'material_name'=>$version->material_name,'factory_stock_approved'=>$version->factory_stock_approved,'note'=>$matrixEditor?$data['binding_evidence']:null],
                'factory_material_identity_verified');
            return response()->json(['material'=>$version,'message'=>'物料映射已核实；下次有效工厂库存快照将按核准范围同步']);
        });
    }
}
