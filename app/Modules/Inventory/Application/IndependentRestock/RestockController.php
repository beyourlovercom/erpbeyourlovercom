<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

final class RestockController
{
    public function index(Request $request)
    {
        $orders = DB::table('independent_restock_orders as r')
            ->join('warehouses as w', 'w.id', '=', 'r.warehouse_id')
            ->select('r.id', 'r.reference', 'r.status', 'r.current_revision', 'r.updated_at', 'w.name as warehouse_name')
            ->orderByDesc('r.id')->paginate(50);
        if ($request->expectsJson()) return response()->json($orders);
        return Inertia::render('Inventory/IndependentRestock', ['orders' => $orders, 'detail' => null, 'warehouses' => $this->warehouses(), 'canOperate' => Gate::allows('logistics.operate')]);
    }

    public function show(Request $request, int $id)
    {
        $order = DB::table('independent_restock_orders')->where('id', $id)->first();
        abort_unless($order, 404);
        $order->draft_payload = json_decode($order->draft_payload, true, 512, JSON_THROW_ON_ERROR);
        $versions = DB::table('independent_restock_versions')->where('order_id', $id)->orderBy('version')->get();
        foreach ($versions as $version) { $version->payload = json_decode($version->payload, true, 512, JSON_THROW_ON_ERROR); $version->pl_rows = PackingListRows::from($version->payload); }
        $detail = ['order' => $order, 'versions' => $versions];
        if($order->status==='final'){
            $detail['effective_pi']=$versions->firstWhere('version',2)?->payload;
            $detail['de_inbound_available']=config('xlwms.de_restock_workspace_enabled',false)&&DB::table('warehouses')->where('id',$order->warehouse_id)->where('code','DE')->exists()&&!empty($detail['effective_pi']['cartons']);
            $detail['moreplus_inbound_available']=config('shipout.production_restock_workspace_enabled',false)&&DB::table('warehouses')->where('id',$order->warehouse_id)->where('code','US-LA')->exists()&&!empty($detail['effective_pi']['cartons']);
            $detail['ca_inbound_available']=DB::table('warehouse_openapi_connections')->where('warehouse_id',$order->warehouse_id)->where('provider','wlwy')->where('oms_warehouse_code','CA02')->exists()&&!empty($detail['effective_pi']['cartons']);
        }
        $detail['ca_test_download_available']=($detail['ca_inbound_available']??false)&&\App\Modules\Logistics\Application\Wlwy\CanadaRestockPrintTest::available($request->user(),$id);
        if ($order->status==='arranged') {
            $v1=$versions->firstWhere('version',1);
            $ids=array_unique(array_merge(array_column($order->draft_payload['lines']??[],'product_id'),array_column($v1?->payload['lines']??[],'product_id')));
            $detail['inventory_names']=DB::table('products')->whereIn('id',$ids)->get(['id','material_full_name','name'])
                ->mapWithKeys(fn($p)=>[$p->id=>DocumentSnapshot::inventoryName($p)])->all();
        }
        if ($request->expectsJson()) return response()->json($detail);
        return Inertia::render('Inventory/IndependentRestock', ['orders' => null, 'detail' => $detail, 'warehouses' => $this->warehouses(), 'canOperate' => Gate::allows('logistics.operate')]);
    }

    public function download(Request $request,int $id, int $version, RestockWorkbook $workbook)
    {
        abort_unless(in_array($version, [1, 2], true), 404);
        $snapshot = DB::table('independent_restock_versions')->where('order_id', $id)->where('version', $version)->first();
        abort_unless($snapshot, 404);
        $payload = json_decode($snapshot->payload, true, 512, JSON_THROW_ON_ERROR);
        $order=DB::table('independent_restock_orders')->find($id);
        $reconciled=false;
        if($version===1 && !$request->boolean('original') && $order?->status==='final'){
            $final=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->first();
            if($final){
                $actual=json_decode($final->payload,true,512,JSON_THROW_ON_ERROR);
                if(isset($actual['reconciliation'])){
                    $payload=$actual;
                    $payload['v1_reconciled']=true;
                    $reconciled=true;
                }
            }
        }
        $payload=DocumentSnapshot::completeMissingAddress($payload,$order);
        $payload['document_date'] ??= substr((string) $snapshot->created_at, 0, 10);
        $reference = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($payload['reference'] ?? ''));
        $reference = trim($reference, '.-') ?: 'restock-'.$id;
        return response()->streamDownload(fn () => $workbook->output($payload, $version), $reference.'-V'.$version.($reconciled?'-RECONCILED':($version===1&&($payload['v1_revision']??1)>1?'-R'.$payload['v1_revision']:'' )).'-PI-PL.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function reconciliation(Request $request,int $id,Reconciliation $service)
    {
        return response()->json($service->review($id,$request->all(),$request->user()));
    }

    public function shortfalls(Request $request,Shortfalls $service)
    {
        $v=$request->validate(['warehouse_id'=>'required|integer|exists:warehouses,id']);
        return response()->json($service->rows((int)$v['warehouse_id']));
    }

    public function cancelShortfall(Request $request,int $id,Shortfalls $service)
    {
        $v=$request->validate(['warehouse_id'=>'required|integer|exists:warehouses,id','available'=>'required|integer|min:1','acknowledged'=>'accepted']);
        $service->cancelAvailable($id,(int)$v['warehouse_id'],(int)$v['available'],$request->user());
        return response()->json(['id'=>$id]);
    }

    public function previewActual(Request $request,int $id,ActualCartons $cartons)
    {
        $input=$request->validate(['revision'=>'required|integer|min:0','result'=>'required|string|max:2000000']);
        $order=DB::table('independent_restock_orders')->find($id);
        abort_unless($order,404);
        abort_unless($order->status==='arranged' && (int)$order->current_revision===(int)$input['revision'],409,'备货单已更新，请刷新。');
        $v1=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->first();
        abort_unless($v1,409);
        return response()->json($cartons->parse($input['result'],json_decode($v1->payload,true,512,JSON_THROW_ON_ERROR)));
    }

    public function downloadActualDraft(int $id,RestockWorkbook $workbook)
    {
        $order=DB::table('independent_restock_orders')->find($id);
        abort_unless($order && $order->status==='arranged',404);
        $payload=json_decode($order->draft_payload,true,512,JSON_THROW_ON_ERROR);
        abort_unless(($payload['v2_carton_first']??false)&&count($payload['cartons']??[])>0,409,'请先保存实际装箱草稿。');
        $payload=DocumentSnapshot::completeMissingAddress($payload,$order);
        $payload['v2_draft_export']=true;
        $reference=trim(preg_replace('/[^A-Za-z0-9._-]+/','-',$order->reference),'.-')?:'restock-'.$id;
        return response()->streamDownload(fn()=>$workbook->output($payload,2),$reference.'-V2-DRAFT-PI-PL.xlsx',[
            'Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Cache-Control'=>'private, no-store']);
    }

    public function scm(int $id, Supply $supply)
    {
        return response()->json($supply->detail($id));
    }

    public function bindScm(Request $request, int $id, Supply $supply)
    {
        $v=$request->validate(['batch_id'=>'required|uuid']);
        $supply->bind($id,$v['batch_id'],$request->user());
        return response()->json($supply->detail($id));
    }

    public function cancel(Request $request, int $id, Supply $supply)
    {
        $v=$request->validate(['revision'=>'required|integer|min:0','acknowledged'=>'accepted']);
        $supply->cancel($id,(int)$v['revision'],$request->user());
        return response()->json(['id'=>$id]);
    }

    public function suggestions(Request $request, \App\Modules\Inventory\Application\WarehouseRestockProjection $projection, DocumentSnapshot $documents)
    {
        $data = $request->validate(['warehouse_id' => 'required|integer|exists:warehouses,id']);
        $warehouse = \App\Modules\Inventory\Infrastructure\Models\Warehouse::findOrFail($data['warehouse_id']);
        $rows = collect($projection->forWarehouse($warehouse)['rows'])->filter(fn ($row) => $row['final_restock_qty'] > 0)->values();
        $facts=collect($documents->enrich(['warehouse_id'=>$warehouse->id,'cartons'=>[],'lines'=>$rows->map(fn($r)=>['product_id'=>$r['product_id'],'sku'=>$r['sku']])->all()],false,true)['lines'])->keyBy('product_id');
        return response()->json($rows->map(function($row)use($facts){
            $fact=$facts->get($row['product_id'],[]);
            $row['reference_parameters']=$fact['reference_parameters']??[];
            $row['parameter_revision']=$fact['parameter_revision']??null;
            $row['units_per_carton']=$row['reference_parameters']['units_per_carton']??$row['units_per_carton'];
            foreach(['warehouse_sku','description','code'] as $key)$row[$key]=$fact[$key]??null;
            return $row;
        }));
    }

    public function products(Request $request, DocumentSnapshot $documents)
    {
        $input=$request->validate(['warehouse_id'=>'nullable|integer|exists:warehouses,id','ids'=>'nullable|array|max:500','ids.*'=>'integer|distinct']);
        $query = trim((string) $request->query('q', ''));
        if (mb_strlen($query) < 1 && empty($input['ids'])) return response()->json([]);
        $products = DB::table('products')->when(empty($input['ids']),fn($q)=>$q->where(fn($s)=>$s->whereNull('sku')->orWhere('sku','not like','%&%')))->when(!empty($input['ids']),fn($q)=>$q->whereIn('id',$input['ids']),fn($q)=>$q->where(function ($q) use ($query) {
            $q->where('sku', 'like', '%'.$query.'%')->orWhere('name', 'like', '%'.$query.'%')->orWhere('material_full_name','like','%'.$query.'%');
        }))->orderBy('sku')->limit(!empty($input['ids'])?500:30)->get(['id', 'sku', 'name','material_full_name','lifecycle_status']);
        $facts=collect($documents->enrich(['warehouse_id'=>$input['warehouse_id']??null,'cartons'=>[],'lines'=>$products->map(fn($p)=>['product_id'=>$p->id,'sku'=>$p->sku])->all()],false,true)['lines'])->keyBy('product_id');
        foreach ($products as $product) {
            $fact=$facts->get($product->id,[]);
            $product->inventory_description=DocumentSnapshot::inventoryName($product);
            $product->restock_warning=\App\Modules\Products\Application\ProductTagPolicy::excludesRestockSuggestions($product->lifecycle_status)
                ? '产品已停售或清仓，请确认人工备货需求。' : null;
            $product->reference_parameters=$fact['reference_parameters']??[];
            $product->parameter_revision=$fact['parameter_revision']??null;
            $product->units_per_carton=$product->reference_parameters['units_per_carton']??null;
            foreach(['warehouse_sku','description','code'] as $key)$product->$key=$fact[$key]??null;
        }
        return response()->json($products);
    }

    public function sharedParameters(int $product, \App\Modules\Products\Application\ProductRestockParameters $parameters)
    {
        return response()->json($parameters->shared($product));
    }

    public function saveSharedParameters(Request $request,int $product, \App\Modules\Products\Application\ProductRestockParameters $parameters)
    {
        $fields=\App\Modules\Products\Application\ProductRestockParameters::FIELDS;
        $rules=['parameters'=>['present','array:'.implode(',',$fields)],'expected_units_per_carton'=>['sometimes','nullable','integer','min:1','max:1000000'],'expected_revision'=>['required','string','size:64']];
        foreach($fields as $field)$rules['parameters.'.$field]=['sometimes','nullable',$field==='units_per_carton'?'integer':'numeric','gt:0','max:1000000'];
        $validated=$request->validate($rules);
        $expected=array_key_exists('expected_units_per_carton',$validated)?['units_per_carton'=>$validated['expected_units_per_carton']]:null;
        if(!empty($validated['expected_revision'])) $expected=array_merge($expected??[],['revision'=>$validated['expected_revision']]);
        $parameters->rememberActual($product,$validated['parameters'],'产品参数弹窗',$request->user(),$expected);
        return response()->json($parameters->shared($product));
    }

    private function warehouses()
    {
        return DB::table('warehouses')->orderBy('name')->get(['id', 'name']);
    }

    public function store(Request $request, RestockService $service)
    {
        return response()->json(['id' => $service->save($request->all(), $request->user())], 201);
    }

    public function update(Request $request, int $id, RestockService $service)
    {
        $action = $request->validate(['action' => 'required|in:save,arrange,revise_v1,finalize'])['action'];
        return response()->json(['id' => $service->save($request->all(), $request->user(), $id, $action)]);
    }
}
