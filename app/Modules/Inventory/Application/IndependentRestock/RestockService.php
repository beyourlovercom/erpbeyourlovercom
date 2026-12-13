<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class RestockService
{
    public function __construct(private readonly AuditRecorder $audit, private readonly DocumentSnapshot $documents, private readonly Shortfalls $shortfalls, private readonly Reconciliation $reconciliation, private readonly \App\Modules\Products\Application\ProductRestockParameters $parameters) {}

    public function newReference(): string
    {
        do {
            $reference = '007-BH-'.now('Asia/Shanghai')->format('Ymd').'-'.strtoupper(bin2hex(random_bytes(5)));
        } while (DB::table('independent_restock_orders')->where('reference', $reference)->exists());
        return $reference;
    }

    public function save(array $input, Authenticatable $actor, ?int $id = null, string $action = 'save'): int
    {
        return DB::transaction(function () use ($input, $actor, $id, $action): int {
            $order = $id ? DB::table('independent_restock_orders')->where('id', $id)->lockForUpdate()->first() : null;
            if ($id && ! $order) abort(404);
            if ($order && ((int) ($input['revision'] ?? -1) !== (int) $order->current_revision || in_array($order->status, ['final', 'cancelled'], true))) {
                abort(409, '订单已更新或已完成，请刷新后重试。');
            }
            if (! in_array($action, ['save', 'arrange', 'revise_v1', 'finalize'], true) || ($action === 'arrange' && (! $order || $order->status !== 'draft')) || (in_array($action, ['revise_v1','finalize'],true) && (! $order || $order->status !== 'arranged'))) {
                abort(409, '当前状态不允许此操作。');
            }
            if($order && in_array($action,['arrange','revise_v1','finalize'],true)) $this->shortfalls->lock((int)($action==='arrange'?($input['warehouse_id']??$order->warehouse_id):$order->warehouse_id));
            $syncInput=$input['lines']??[];
            if(!is_array($syncInput)||count($syncInput)>500)throw ValidationException::withMessages(['lines'=>'商品清单格式错误或超过 500 行。']);
            $syncIds=collect($syncInput)->filter(fn($line)=>is_array($line)&&in_array($line['sync_parameters']??false,[true,1,'1'],true))
                ->pluck('product_id')->filter(fn($id)=>is_numeric($id)&&(int)$id>0)->map(fn($id)=>(int)$id)->unique()->sort()->values()->all();
            if($syncIds) DB::table('products')->whereIn('id',$syncIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $review=null;
            // The ERP reference is not the carrier tracking number. Empty input never forces manual numbering.
            if (!isset($input['reference']) || (is_string($input['reference']) && trim($input['reference']) === '')) {
                $input['reference'] = $order->reference ?? $this->newReference();
            }
            $planning = in_array($action,['arrange','revise_v1'],true) || !$order || $order->status==='draft';
            $priorV1 = $action==='revise_v1' ? DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->lockForUpdate()->first() : null;
            if ($action==='revise_v1') abort_unless($priorV1,409,'缺少 V1 版本，请刷新。');
            $cartonFirst = !$planning;
            if ($cartonFirst) {
                $v1=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->lockForUpdate()->first();
                abort_unless($v1,409,'缺少 V1 版本。');
                $original=json_decode($v1->payload,true,512,JSON_THROW_ON_ERROR);
                $input=app(ActualCartons::class)->derive($input,$original,$action==='finalize',$action==='finalize');
                if($action==='finalize')$review=$this->reconciliation->requireConfirmation($id,$input,$actor);
            }
            $data = Validator::make($input, [
                'reference' => ['required', 'string', 'max:96', 'unique:independent_restock_orders,reference'.($id ? ','.$id : '')],
                'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
                'transport_mode' => ['nullable', 'in:sea,air,other'],
                'lines' => [$cartonFirst ? 'present' : 'required', 'array', $cartonFirst ? 'min:0' : 'min:1', 'max:500'],
                'lines.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
                'lines.*.requested_qty' => ['required', 'integer', 'min:0', 'max:1000000'],
                'lines.*.units_per_carton' => ['nullable', 'integer', 'min:1', 'max:1000000'],
                'lines.*.rounding' => ['required', 'in:up,down,exact'],
                'lines.*.actual_qty' => [!$planning ? 'required' : 'nullable', 'integer', 'min:0', 'max:1000000'],
                'lines.*.reference_parameters' => ['nullable','array:units_per_carton,unit_length_cm,unit_width_cm,unit_height_cm,unit_weight_kg,carton_length_cm,carton_width_cm,carton_height_cm,carton_gross_weight_kg'],
                'lines.*.reference_parameters.*' => ['nullable','numeric','gt:0','max:1000000'],
                'lines.*.carryover_requested_qty'=>['nullable','integer','min:0','max:1000000'],
                'lines.*.carryover_warehouse_id'=>['nullable','integer','exists:warehouses,id'],
                'lines.*.suggested_qty' => ['nullable','integer','min:0','max:1000000'],
                'lines.*.sync_parameters' => ['sometimes','boolean'],
                'lines.*.parameter_revision' => ['sometimes','nullable','string','size:64'],
                'lines.*.parameter_edits' => ['sometimes','array:units_per_carton,code'],
                'lines.*.parameter_edits.units_per_carton' => ['nullable','integer','min:1','max:1000000'],
                'lines.*.parameter_edits.code' => ['nullable','string','max:191'],
                'lines.*.code' => ['nullable', 'string', 'max:191'],
                'cartons' => ['present', 'array', 'max:10000'],
                'cartons.*.carton_no' => ['required', 'integer', 'min:1', 'distinct'],
                'cartons.*.lines' => ['required', 'array', 'min:1'],
                'cartons.*.lines.*.product_id' => ['required', 'integer'],
                'cartons.*.lines.*.qty' => ['required', 'integer', 'min:1', 'max:1000000'],
                'cartons.*.weight_kg' => ['nullable', 'numeric', 'gt:0'],
                'cartons.*.length_cm' => ['nullable', 'numeric', 'gt:0'],
                'cartons.*.width_cm' => ['nullable', 'numeric', 'gt:0'],
                'cartons.*.height_cm' => ['nullable', 'numeric', 'gt:0'],
            ])->validate();
            if ($order && $order->status === 'arranged' && ((int)$order->warehouse_id !== (int)$data['warehouse_id'] || $order->reference !== $data['reference'])) {
                throw ValidationException::withMessages(['warehouse_id'=>'V1 已确认，不能修改备货单号或目标仓库。']);
            }
            $products = DB::table('products')->whereIn('id', array_column($data['lines'], 'product_id'))->pluck('sku', 'id');
            $known=$this->parameters->forProductIds(array_column($data['lines'],'product_id'));
            $lines = [];
            foreach ($data['lines'] as $line) {
                $productId = (int) $line['product_id'];
                $pack = isset($line['units_per_carton']) ? (int) $line['units_per_carton'] : ($known[$productId]['units_per_carton']??null);
                if (\App\Modules\Products\Application\ProductTagPolicy::isMultiProductSku($products[$productId])) {
                    // Existing confirmed V1 remains valid for physical reconciliation, not new replenishment.
                    $prior = $cartonFirst ? collect($original['lines']??[])->firstWhere('product_id',$productId) : ($priorV1 ? collect(json_decode($priorV1->payload,true,512,JSON_THROW_ON_ERROR)['lines']??[])->firstWhere('product_id',$productId) : null);
                    if (!$prior || (!$cartonFirst && ((int)$line['requested_qty']>(int)$prior['requested_qty'] || Packing::actual((int)$line['requested_qty'],$pack,$line['rounding'])>(int)$prior['actual_qty']))) {
                        throw ValidationException::withMessages(['lines'=>'组合 SKU '.$products[$productId].' 不参与备货，请选择独立 SKU。']);
                    }
                }
                $lines[] = ['product_id' => $productId, 'sku' => $products[$productId], 'requested_qty' => (int) $line['requested_qty'], 'units_per_carton' => $pack, 'rounding' => $line['rounding'], 'actual_qty' => !$planning ? (int) $line['actual_qty'] : Packing::actual((int) $line['requested_qty'], $pack, $line['rounding']), 'code' => $line['code'] ?? null, 'reference_parameters'=>$line['reference_parameters']??[], 'suggested_qty'=>$line['suggested_qty']??null,'carryover_requested_qty'=>$line['carryover_requested_qty']??null,'carryover_warehouse_id'=>$line['carryover_warehouse_id']??null];
            }
            $cartons = $data['cartons'];
            if (in_array($action,['arrange','revise_v1'],true) && $cartons === []) {
                $count = array_sum(array_map(fn ($line) => $line['units_per_carton'] ? (int) ceil($line['actual_qty'] / $line['units_per_carton']) : 0, $lines));
                if ($count > 10000) throw ValidationException::withMessages(['cartons' => '自动装箱超过10000箱，请拆分备货单。']);
                $cartons = Packing::generate($lines);
            }
            foreach ($cartons as $index => &$carton) {
                if (!$cartonFirst && (int) $carton['carton_no'] !== $index + 1) throw ValidationException::withMessages(['cartons' => '箱号必须从 1 开始连续排列。']);
                $carton['carton_no'] = (int) $carton['carton_no'];
                foreach ($carton['lines'] as &$item) { $item['product_id'] = (int) $item['product_id']; $item['qty'] = (int) $item['qty']; }
                unset($item);
            }
            unset($carton);
            try { $mismatches = Packing::mismatches($lines, $cartons); } catch (\InvalidArgumentException $e) { throw ValidationException::withMessages(['cartons' => $e->getMessage()]); }
            if ($action==='revise_v1' && $mismatches) {
                // Rebuild only affected ordinary cartons; do not silently destroy manual mixed cartons.
                foreach($cartons as $box) if(count($box['lines'])>1 && array_intersect(array_column($box['lines'],'product_id'),array_keys($mismatches)))
                    throw ValidationException::withMessages(['cartons'=>'修订涉及拼箱，请先调整对应箱内数量或重新生成装箱明细。']);
                $cartons=array_values(array_filter($cartons,fn($box)=>!array_intersect(array_column($box['lines'],'product_id'),array_keys($mismatches))));
                $affected=array_values(array_filter($lines,fn($line)=>isset($mismatches[$line['product_id']])));
                $count=array_sum(array_map(fn($line)=>$line['units_per_carton']?(int)ceil($line['actual_qty']/$line['units_per_carton']):0,$affected));
                if(count($cartons)+$count>10000)throw ValidationException::withMessages(['cartons'=>'自动装箱超过10000箱，请拆分备货单。']);
                $cartons=array_merge($cartons,Packing::generate($affected));
                foreach($cartons as $i=>&$box)$box['carton_no']=$i+1;
                unset($box);
            }
            if ($action === 'finalize' && $mismatches) throw ValidationException::withMessages(['cartons' => '箱内数量与商品实际数量不一致，请核对。']);
            if ($action==='revise_v1') {
                $packed=[];
                foreach($cartons as $box)foreach($box['lines'] as $entry)$packed[$entry['product_id']]=true;
                $unpacked=array_values(array_filter($lines,fn($line)=>!isset($packed[$line['product_id']])));
                $count=array_sum(array_map(fn($line)=>$line['units_per_carton']?(int)ceil($line['actual_qty']/$line['units_per_carton']):0,$unpacked));
                if(count($cartons)+$count>10000)throw ValidationException::withMessages(['cartons'=>'自动装箱超过10000箱，请拆分备货单。']);
                $cartons=array_merge($cartons,Packing::generate($unpacked));
                foreach($cartons as $i=>&$box)$box['carton_no']=$i+1;
                unset($box);
            }
            $payload = ['lines' => $lines, 'cartons' => $cartons, 'reference' => $data['reference'], 'warehouse_id' => (int) $data['warehouse_id'], 'transport_mode' => $data['transport_mode'] ?? null];
            if ($cartonFirst) {
                $payload['v2_carton_first']=true;
                $payload['uncertain_fields']=$input['uncertain_fields']??[];
            }
            // Only explicitly edited list fields are promoted, not stale prefills or historical V1 snapshots.
            if($planning){
                $editsByProduct=array_column($data['lines'],null,'product_id');
                $sortedLines=$payload['lines'];usort($sortedLines,fn($a,$b)=>$a['product_id']<=>$b['product_id']);
                foreach($sortedLines as $line){
                    $requested=$editsByProduct[$line['product_id']];
                    if(!($requested['sync_parameters']??false))continue;
                    if(!empty($requested['parameter_edits']['units_per_carton']) && (int)$requested['parameter_edits']['units_per_carton']!==(int)$line['units_per_carton'])
                        throw ValidationException::withMessages(['lines'=>'同步箱数与本单箱数不一致，请核对。']);
                    $edits=array_intersect_key($line,$requested['parameter_edits']??[]);
                    if(!$edits||empty($requested['parameter_revision']))
                        throw ValidationException::withMessages(['lines'=>'同步 SKU 参数必须明确选择改动字段，并携带原始参数版本；请重新打开核对。']);
                    foreach($edits as $key=>$value)if($value===null||$value==='')throw ValidationException::withMessages(['lines'=>'列表不能清空 SKU 主档参数；请在产品参数弹窗中明确处理。']);
                    $this->parameters->rememberActual($line['product_id'],$edits,$data['reference'],$actor,['revision'=>$requested['parameter_revision']]);
                }
            }
            $payload = $this->documents->enrich($payload,$action==='finalize');
            if($action==='arrange') $payload['v1_revision']=1;
            if($priorV1){
                $previous=json_decode($priorV1->payload,true,512,JSON_THROW_ON_ERROR);
                $payload['document_date']=$previous['document_date']??substr((string)$priorV1->created_at,0,10);
                $payload['v1_revision']=(int)($previous['v1_revision']??1)+1;
                $payload['v1_updated_at']=now()->toIso8601String();
            }
            if ($action === 'finalize') {
                $payload['reconciliation']=[...$review,'confirmed_by'=>$actor->getAuthIdentifier(),'confirmed_at'=>now()->toIso8601String()];
                $payload['reconciliation']['carryover']=$this->shortfalls->reconcile((int)$order->warehouse_id,$id,Supply::quantities($original),Supply::quantities($payload));
                $payload['original_v1_revision']=$original['v1_revision']??1;
                foreach ($payload['lines'] as $line) {
                    $candidate=$line['reference_parameters'];
                    // Only use unanimously recorded full, single-SKU carton values as standard references.
                    $full=array_filter($payload['cartons'],fn($b)=>count($b['lines'])===1 && (int)$b['lines'][0]['product_id']===$line['product_id'] && $line['units_per_carton']!==null && (int)$b['lines'][0]['qty']===$line['units_per_carton']);
                    foreach(['weight_kg'=>'carton_gross_weight_kg','length_cm'=>'carton_length_cm','width_cm'=>'carton_width_cm','height_cm'=>'carton_height_cm'] as $field=>$key){
                        if(!empty($candidate[$key]))continue;
                        $values=array_unique(array_map('strval',array_filter(array_column($full,$field),fn($v)=>is_numeric($v)&&(float)$v>0)));
                        if(count($values)===1)$candidate[$key]=(float)reset($values);
                    }
                    $this->parameters->remember($line['product_id'],$candidate,$data['reference'].'-V2',$actor);
                }
            }
            $status = $action === 'arrange' ? 'arranged' : ($action === 'finalize' ? 'final' : ($order->status ?? 'draft'));
            $values = ['reference' => $data['reference'], 'warehouse_id' => $data['warehouse_id'], 'transport_mode' => $data['transport_mode'] ?? null, 'status' => $status, 'draft_payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'updated_by' => $actor->getAuthIdentifier(), 'updated_at' => now()];
            if ($order) {
                $values['current_revision'] = $order->current_revision + 1;
                $updated = DB::table('independent_restock_orders')->where('id', $id)->where('current_revision', $order->current_revision)->update($values);
                if ($updated !== 1) abort(409, '订单已更新，请刷新后重试。');
            } else {
                $values += ['current_revision' => 0, 'created_by' => $actor->getAuthIdentifier(), 'created_at' => now()];
                $id = DB::table('independent_restock_orders')->insertGetId($values);
            }
            if(in_array($action,['arrange','revise_v1'],true)){
                $requested=[];
                foreach($payload['lines'] as $line)if(!empty($line['carryover_requested_qty'])){
                    if((int)($line['carryover_warehouse_id']??0)!==(int)$data['warehouse_id'])
                        throw ValidationException::withMessages(['carryover'=>'结转需求属于原目标仓库，请重新读取当前仓库待补需求。']);
                    $requested[$line['product_id']]=$line['carryover_requested_qty'];
                }
                $this->shortfalls->reserve((int)$data['warehouse_id'],$id,Supply::quantities($payload),$requested);
            }
            if ($action==='revise_v1') {
                DB::table('independent_restock_versions')->where('id',$priorV1->id)->update(['payload'=>$values['draft_payload'],'actor_id'=>$actor->getAuthIdentifier()]);
            } elseif ($action !== 'save') DB::table('independent_restock_versions')->insert(['order_id' => $id, 'version' => $action === 'arrange' ? 1 : 2, 'payload' => $values['draft_payload'], 'actor_id' => $actor->getAuthIdentifier(), 'created_at' => now()]);
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'inventory.independent_restock.'.$action, 'independent_restock_order', $id, $order ? [...(array) $order,...($priorV1?['previous_v1'=>$priorV1->payload]:[])] : null, $values);
            return $id;
        });
    }
}
